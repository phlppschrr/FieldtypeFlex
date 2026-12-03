<?php namespace ProcessWire;

/** Portable values for the native Pages Export/Import lifecycle. @internal */
final class FlexPagesTransfer extends Wire {
	private const VERSION = 1;
	private const MAX_BYTES = 33554432;

	private array $omitted = [];
	private ?FlexPagesMedia $media = null;
	private bool $comparing = false;
	private bool $readOnlyImport = true;

	public function export(FlexValue $value, bool $comparing): string {
		$this->comparing = $comparing;
		$values = $this->exportValues($value, $value->address());
		$data = ['version' => self::VERSION, 'values' => $values];
		if($this->omitted) $data['unavailable'] = $this->omitted;
		$json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION, FlexPath::JSON_DEPTH);
		if(strlen($json) > self::MAX_BYTES) throw $this->invalid('', $this->_('The Flex export exceeds its byte limit'));
		return $json;
	}

	public function import(Page $page, Field $field, mixed $payload, bool $commit): ?FlexValue {
		$this->readOnlyImport = !$commit;
		if(!is_string($payload) || strlen($payload) > self::MAX_BYTES) throw $this->invalid('', $this->_('Invalid Flex export'));
		try {
			$data = json_decode($payload, true, FlexPath::JSON_DEPTH, JSON_THROW_ON_ERROR);
		} catch(\JsonException) {
			throw $this->invalid('', $this->_('Invalid Flex export'));
		}
		if(($data['version'] ?? null) !== self::VERSION || !$this->isMap($data['values'] ?? null)) {
			throw $this->invalid('', $this->_('Unsupported Flex export format'));
		}
		if(array_key_exists('unavailable', $data)) {
			$path = $data['unavailable'][0] ?? '';
			throw $this->invalid(is_string($path) ? $path : '', $this->_('The source contains Flex values without a definition'));
		}
		$context = $page->getField($field->name);
		if(!$context || !$context->type instanceof FieldtypeFlex) throw $this->invalid('', $this->_('The target template does not have this Flex field'));
		$field = $context;
		$schema = $field->type->getDefinitions($field, $page);
		$stored = $page->id ? $field->type->storage()->persisted($page, $field) : [];
		$baseline = $stored ? new FlexValue($page, $field, $schema, $stored) : null;
		$revision = $page->id ? FlexStorage::revision($stored) : '';

		try {
			$preview = $this->importValues($page, $field, $schema, $data['values'], $stored, '', false);
			$value = $this->candidate($page, $field, $schema, $preview, $baseline);
			// Media comparisons defer to this validated, destination-owned representation (URLs are transport only).
			if($this->media !== null && $stored && FlexStorage::revision($preview) === $revision) return null;
			if(!$commit) {
				$page->trackChange($field->name);
				return null;
			}
			if($this->media !== null) {
				$raw = $this->importValues($page, $field, $schema, $data['values'], $stored, '', true);
				$value = $this->candidate($page, $field, $schema, $raw, $baseline);
			}
			$value->expectedRevision($revision);
			return $value;
		} catch(\Throwable $error) {
			$this->media?->abandon($page, $field);
			throw $error;
		}
	}

	public function stagedIds(): array {
		return $this->media?->stagedIds() ?? [];
	}

	private function candidate(Page $page, Field $field, FlexFieldDefs $schema, array $raw, ?FlexValue $baseline): FlexValue {
		FlexPath::validate($raw, $field);
		$value = new FlexValue($page, $field, $schema, $raw);
		$value->checkMaxLimits($baseline);
		return $value;
	}

	private function exportValues(FlexValue $owner, string $address, array $skip = []): object {
		$properties = $owner->transferProperties();
		$definitions = $owner->definitions()->properties();
		foreach(array_diff_key($properties, $definitions) as $name => $unused) $this->omitted[] = $this->path($address, $name);
		$values = [];
		foreach(array_diff_key($definitions, $skip) as $name => $definition) {
			$path = $this->path($address, $name);
			$typed = $owner->getUnformatted($name);
			$value = $properties[$name];
			if($typed instanceof FlexRows) {
				$value = [];
				foreach($typed as $row) {
					$value[] = ['id' => $row->rowId(), 'type' => $row->rowType(), 'hidden' => $row->isHidden(),
						'values' => $this->exportValues($row, $this->path($path, $row->rowId()))];
				}
			} else if($typed instanceof FlexValue) {
				$value = $this->exportValues($typed, $path);
			} else if($typed instanceof FlexFiles || $typed instanceof FlexImages) {
				$value = [];
				foreach($typed as $file) {
					$filePath = $this->path($path, $file->basename());
					$data = $this->media()->exportFile($file, $this->comparing);
					if($data === null) {
						$this->omitted[] = $filePath;
						continue;
					}
					$data['values'] = $this->exportValues($file->metadataInputValue(), $filePath, ['description' => true, 'tags' => true]);
					$value[] = $data;
				}
			} else if($typed instanceof LanguagesPageFieldValue) {
				$value = [];
				foreach($this->wire()->languages as $language) $value[$language->name] = $typed->getLanguageValue($language);
				ksort($value, SORT_STRING);
				$value = (object) $value;
			} else if($definition['kind'] === 'page') {
				$value = $this->exportReferences($definition, $owner->encodeProperty($name, $value), $path);
			} else if($definition['kind'] === 'checkbox') {
				$value = $owner->hasValue($name);
			}
			$values[$name] = ['kind' => $this->kind($definition), 'value' => $value];
		}
		ksort($values, SORT_STRING);
		return (object) $values;
	}

	private function importValues(Page $page, Field $field, FlexFieldDefs $schema, array $values, array $existing, string $address, bool $commit): array {
		$existing = $schema->migrate($existing);
		foreach($values as $name => $entry) {
			$path = $this->path($address, $name);
			$definition = $schema->property((string) $name);
			if(!$definition || !is_array($entry) || !array_key_exists('value', $entry)) {
				throw $this->invalid($path, $this->_('Unknown or invalid Flex property'));
			}
			if(($entry['kind'] ?? null) !== $this->kind($definition)) throw $this->invalid($path, $this->_('Incompatible Flex property or language mode'));
			$value = $entry['value'];
			$prior = $existing[$name] ?? [];
			switch($definition['kind']) {
				case 'object':
					if(!$this->isMap($value)) throw $this->invalid($path, $this->_('Invalid Flex object'));
					$existing[$name] = ['_flex' => FlexStorage::OBJECT_FORMAT, 'values' =>
						$this->importValues($page, $field, $definition['schema'], $value, $this->objectValues($prior), $path, $commit)];
					break;
				case 'rows':
					$existing[$name] = $this->importRows($page, $field, $definition, $value, $prior, $path, $commit);
					break;
				case 'file':
				case 'image':
					if(!is_array($value) || !array_is_list($value)) throw $this->invalid($path, $this->_('Invalid Flex media list'));
					$class = $definition['kind'] === 'file' ? FlexFiles::class : FlexImages::class;
					$files = new $class($page, $field, $path, $definition, $prior);
					$existing[$name] = $this->media()->importFiles($files, $value, $commit, $this->readOnlyImport, $path,
						function(array $items, array $baseline, FlexFieldDefs $definitions, string $itemPath) use ($page, $field, $commit): array {
							return $this->importValues($page, $field, $definitions, $items, $baseline, $itemPath, $commit);
						});
					break;
				case 'page':
					$existing[$name] = $this->importReferences($page, $definition, $value, $path);
					break;
				default:
					$existing[$name] = $definition['languages']
						? $this->importLanguages($value, $prior, $path)
						: $this->importScalar($definition, $value, $path);
			}
		}
		return $existing;
	}

	private function importRows(Page $page, Field $field, array $definition, mixed $value, array $prior, string $path, bool $commit): array {
		if(!is_array($value) || !array_is_list($value)) throw $this->invalid($path, $this->_('Invalid Flex row list'));
		$previous = array_column($prior['items'] ?? [], null, 'id');
		$rows = [];
		foreach($value as $item) {
			$id = $item['id'] ?? null;
			$type = $item['type'] ?? null;
			if(!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id) || isset($rows[$id]) || !is_string($type)
				|| !is_bool($item['hidden'] ?? null) || !$this->isMap($item['values'] ?? null)) {
				throw $this->invalid($path, $this->_('Invalid or duplicate Flex row'));
			}
			$address = $this->path($path, $id);
			$schema = $definition['types'][$type]['schema'] ?? null;
			if(!$schema) throw $this->invalid($address, sprintf($this->_('Unknown Flex row type %s'), $type));
			$old = $previous[$id] ?? [];
			if(isset($old['type']) && $old['type'] !== $type) throw $this->invalid($address, $this->_('An existing Flex row cannot change type'));
			$rows[$id] = ['id' => $id, 'type' => $type, 'values' =>
				$this->importValues($page, $field, $schema, $item['values'], $old['values'] ?? [], $address, $commit)];
			if($item['hidden']) $rows[$id]['hidden'] = true;
		}
		foreach(array_diff_key($previous, $rows) as $id => $removed) {
			$schema = $definition['types'][$removed['type']]['schema'] ?? null;
			if(!$schema || $this->hasUnknownValues($schema, $removed['values'])) {
				throw $this->invalid($this->path($path, $id), $this->_('Deleting this Flex row would lose values without a definition'));
			}
		}
		return ['_flex' => FlexStorage::ROWS_FORMAT, 'items' => array_values($rows)];
	}

	private function hasUnknownValues(FlexFieldDefs $schema, array $raw): bool {
		$raw = $schema->migrate($raw);
		$definitions = $schema->properties();
		if(array_diff_key($raw, $definitions)) return true;
		foreach($raw as $name => $value) {
			$definition = $definitions[$name];
			if($definition['kind'] === 'object' && $this->hasUnknownValues($definition['schema'], $this->objectValues($value))) return true;
			if($definition['kind'] === 'rows') {
				foreach($value['items'] ?? [] as $row) {
					$children = $definition['types'][$row['type']]['schema'] ?? null;
					if(!$children || $this->hasUnknownValues($children, $row['values'])) return true;
				}
			}
			if($definition['kind'] === 'file' || $definition['kind'] === 'image') {
				foreach($value['items'] ?? [] as $file) {
					if($this->hasUnknownValues($definition['customFields'], $file['values'] ?? [])) return true;
				}
			}
		}
		return false;
	}

	private function exportReferences(array $definition, mixed $value, string $path): array|string|null {
		$paths = [];
		foreach($definition['multiple'] ? $value : [$value] as $id) {
			if(!$id) continue;
			$target = $this->wire()->pages->get((int) $id);
			if(!$target->id) throw $this->invalid($path, $this->_('The source Page reference no longer exists'));
			$paths[] = $target->path();
		}
		return $definition['multiple'] ? $paths : ($paths[0] ?? null);
	}

	private function importReferences(Page $owner, array $definition, mixed $value, string $path): array|int {
		$multiple = $definition['multiple'];
		if(!$multiple && $value === null) return 0;
		$paths = $multiple ? $value : [$value];
		if(!is_array($paths) || !array_is_list($paths)) throw $this->invalid($path, $this->_('Invalid Page reference list'));
		$input = $definition['input'];
		$templates = $input->getTemplateIDs();
		$ids = [];
		foreach($paths as $targetPath) {
			if(!is_string($targetPath) || strlen($targetPath) > 2048 || !preg_match('~^/(?:[^/\s?#]+/)*$~uD', $targetPath)) {
				throw $this->invalid($path, $this->_('Invalid Page reference path'));
			}
			$target = $this->wire()->pages->getByPath($targetPath, [
				'allowPartial' => false, 'allowUrl' => false, 'allowUrlSegments' => false, 'useHistory' => false, 'useLanguages' => false,
			]);
			if(!$target->id || $target->path() !== $targetPath || isset($ids[$target->id])) {
				throw $this->invalid($path, sprintf($this->_('Missing or duplicate reference to %s'), $targetPath));
			}
			if(!$target->viewable(false) || ($target->isUnpublished() && !$input->allowUnpub)
				|| ($templates && !in_array((int) $target->template->id, $templates, true))
				|| $input->findPagesCode || !InputfieldPage::isValidPage($target, $input, $owner)) {
				throw $this->invalid($path, sprintf($this->_('Reference to %s is not allowed by the target field'), $targetPath));
			}
			$ids[$target->id] = (int) $target->id;
		}
		return $multiple ? array_values($ids) : reset($ids);
	}

	private function importLanguages(mixed $value, mixed $prior, string $path): array {
		if(!$this->isMap($value)) throw $this->invalid($path, $this->_('Invalid language map'));
		$names = [];
		foreach($this->wire()->languages ?: [] as $language) $names[$language->name] = $language->id;
		$result = is_array($prior) ? $prior : [];
		foreach($value as $name => $text) {
			if(!isset($names[$name])) throw $this->invalid($path, sprintf($this->_('The target is missing language %s'), $name));
			if(!is_string($text) || str_contains($text, "\0")) throw $this->invalid($path, sprintf($this->_('Invalid text for language %s'), $name));
			$result[$names[$name]] = $text;
		}
		return $result;
	}

	private function importScalar(array $definition, mixed $value, string $path): string|int|float|array {
		$kind = $this->kind($definition);
		$valid = match($kind) {
			'checkbox' => is_bool($value),
			'integer', 'toggle' => $value === '' || is_int($value),
			'float' => $value === '' || ((is_int($value) || is_float($value)) && is_finite($value)),
			'array' => is_array($value) && array_is_list($value),
			'date' => $value === '' || (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$/D', $value, $date) && checkdate((int) $date[2], (int) $date[3], (int) $date[1])),
			default => is_string($value) && !str_contains($value, "\0"),
		};
		if(!$valid) throw $this->invalid($path, $this->_('Invalid Flex value'));
		$input = $definition['input'];
		if($kind === 'checkbox') return $value ? $input->checkedValue : ($input->uncheckedValue === '' ? 0 : $input->uncheckedValue);
		if(in_array($kind, ['select', 'array', 'toggle'], true)) {
			$toggleOptions = $kind === 'toggle' ? $input->getOptions() : [];
			foreach($kind === 'array' ? $value : ($value === '' ? [] : [$value]) as $key) {
				if((!is_string($key) && !is_int($key)) || ($kind === 'toggle' ? !array_key_exists($key, $toggleOptions) : !$input->isOption($key))) {
					throw $this->invalid($path, $this->_('Unknown Flex option'));
				}
			}
		}
		if($input instanceof InputfieldEmail || $input instanceof InputfieldURL) {
			$sanitized = $input instanceof InputfieldEmail
				? $this->wire()->sanitizer->email($value, ['allowIDN' => (int) $input->allowIDN])
				: $this->wire()->sanitizer->url($value, ['allowRelative' => !$input->noRelative, 'allowIDN' => (bool) $input->allowIDN, 'stripQuotes' => !$input->allowQuotes]);
			if($value !== $sanitized) throw $this->invalid($path, $this->_('Invalid email address or URL'));
		}
		return $value;
	}

	private function kind(array $definition): string {
		$input = $definition['input'];
		$kind = match(true) {
			$input instanceof InputfieldToggle => 'toggle',
			$input instanceof InputfieldEmail => 'email',
			$input instanceof InputfieldURL => 'url',
			$input instanceof InputfieldTinyMCE || (int) $input->contentType >= FieldtypeTextarea::contentTypeHTML => 'html',
			default => $definition['kind'],
		};
		if($kind === 'page' && $definition['multiple']) return 'pages';
		return $kind . ($definition['languages'] ? ':languages' : '');
	}

	private function media(): FlexPagesMedia {
		return $this->media ??= $this->wire(new FlexPagesMedia());
	}

	private function invalid(string $path, string $message): WireException {
		return new WireException($path === '' ? $message : "$path: $message");
	}

	private function isMap(mixed $value): bool {
		return is_array($value) && (!$value || !array_is_list($value));
	}

	private function objectValues(mixed $raw): array {
		if(!is_array($raw)) return [];
		return ($raw['_flex'] ?? null) === FlexStorage::OBJECT_FORMAT ? $raw['values'] : $raw;
	}

	private function path(string $prefix, string|int $name): string {
		return $prefix === '' ? (string) $name : "$prefix.$name";
	}
}
