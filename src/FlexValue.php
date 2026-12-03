<?php namespace ProcessWire;

/** Read-only raw value used only to keep ProcessPageEdit available during a bad definition. */
final class FlexInvalidValue {
	private Page $page;
	private Field $field;
	private array $raw;
	private FlexDefinitionException $error;

	/**
	 * Keep existing raw values and the error that blocks editing or saving.
	 *
	 * @param Page $page Owning page.
	 * @param Field $field Owning Flex field.
	 * @param array $raw Unformatted persisted values.
	 * @param FlexDefinitionException $error
	 */
	public function __construct(Page $page, Field $field, array $raw, FlexDefinitionException $error) {
		$this->page = $page;
		$this->field = $field;
		$this->raw = $raw;
		$this->error = $error;
	}

	/**
	 * Whether this value belongs to the supplied page and field context.
	 *
	 * @param Page $page Owning page.
	 * @param Field $field Owning Flex field.
	 * @return bool
	 * #pw-internal
	 * @internal
	 */
	public function belongsTo(Page $page, Field $field): bool {
		return $this->page === $page && (int) $this->field->id === (int) $field->id && $this->field->name === $field->name;
	}

	/**
	 * Export unformatted values in the canonical persistence shape.
	 *
	 * @return array
	 */
	public function rawArray(): array {
		return $this->raw;
	}

	/**
	 * Get the definition error that prevents this raw value from being edited.
	 *
	 * @return FlexDefinitionException
	 */
	public function definitionError(): FlexDefinitionException {
		return $this->error;
	}
}

/** Flat, typed page value. Formatting is a view and never changes persisted values. */
class FlexValue extends WireData implements \JsonSerializable {
	private Page $flexPage;
	private Field $flexField;
	private FlexFieldDefs $definitions;
	private bool $formatted = false;
	/** Bypass output conversion without releasing a formatted view's write guards. */
	private bool $rawRead = false;
	private array $unknown = [];
	private array $unknownMediaCopies = [];
	private string $flexAddress;
	private string $expectedRevision = '';

	/**
	 * Get or replace the revision expected when this value is saved.
	 *
	 * @param string|null $hash Expected revision, or null to read it.
	 * @return string
	 * #pw-internal
	 * @internal
	 */
	public function expectedRevision(?string $hash = null): string {
		if($hash !== null) {
			$this->expectedRevision = $hash;
		}
		return $this->expectedRevision;
	}

	/**
	 * Hydrate raw leaf values and bind changes to their owning page and field.
	 *
	 * @param Page $page Owning page.
	 * @param Field $field Owning Flex field.
	 * @param FlexFieldDefs $defs Schema used to hydrate the value.
	 * @param array $raw Unformatted persisted values.
	 * @param string $address Root or repeatable property address.
	 */
	public function __construct(Page $page, Field $field, FlexFieldDefs $defs, array $raw = [], string $address = '') {
		parent::__construct();
		$page->wire($this);
		$this->flexPage = $page;
		$this->flexField = $field;
		$this->definitions = $defs;
		$this->flexAddress = $address;
		$defs->assertSourceForValues($raw);
		$raw = $defs->migrate($raw);
		if($address === '') {
			$field->type->media()->prefetch($raw);
		}
		$this->unknown = array_diff_key($raw, $defs->properties());
		foreach($defs->properties() as $name => $def) {
			$default = $def['settings']['value'] ?? ($def['multiple'] ? [] : '');
			parent::set($name, $this->hydrate($name, array_key_exists($name, $raw) ? $raw[$name] : $default));
		}
		$this->resetTrackChanges();
	}

	/**
	 * Get the schema used to hydrate this value.
	 *
	 * @return FlexFieldDefs
	 */
	public function definitions(): FlexFieldDefs {
		return $this->definitions;
	}

	/**
	 * Get the page owning this typed value.
	 *
	 * @return Page
	 * #pw-internal
	 * @internal
	 */
	public function ownerPage(): Page {
		return $this->flexPage;
	}

	/**
	 * Get the Flex field owning this typed value.
	 *
	 * @return Field
	 * #pw-internal
	 * @internal
	 */
	public function ownerField(): Field {
		return $this->flexField;
	}

	/**
	 * Get the property address within the owning Flex field.
	 *
	 * @return string
	 * #pw-internal
	 * @internal
	 */
	public function address(): string {
		return $this->flexAddress;
	}

	/**
	 * Retained media also participates in owner reassignment, even without a schema leaf.
	 *
	 * @return void
	 * #pw-internal
	 * @internal
	 */
	public function prepareUnknownMedia(): void {
		$walk = function(array &$raw, string $prefix) use (&$walk): void {
			foreach($raw as $name => &$item) {
				if(!is_array($item)) {
					continue;
				}
				$address = $prefix === '' ? (string) $name : "$prefix.$name";
				if(($item['_flex'] ?? '') === FlexStorage::OBJECT_FORMAT) {
					$walk($item['values'], $address);
				} else if(($item['_flex'] ?? '') === FlexStorage::ROWS_FORMAT) {
					foreach($item['items'] as &$row) {
						$walk($row['values'], "$address.{$row['id']}");
					}
					unset($row);
				} else if(in_array($item['_flex'] ?? '', [FlexStorage::FILES_FORMAT, FlexStorage::IMAGES_FORMAT], true)) {
					$extensions = [];
					foreach($item['items'] as $meta) {
						$extensions[] = pathinfo($meta['basename'], PATHINFO_EXTENSION);
					}
					$definition = ['settings' => ['extensions' => implode(' ', array_unique($extensions))]];
					$class = $item['_flex'] === FlexStorage::IMAGES_FORMAT ? FlexImages::class : FlexFiles::class;
					$files = $this->unknownMediaCopies[$address] ?? new $class($this->flexPage, $this->flexField, $address, $definition, $item);
					$files->prepareCommit();
					$item = $files->rawArray();
				}
			}
			unset($item);
		};
		$walk($this->unknown, $this->flexAddress);
		$this->unknownMediaCopies = [];
	}

	/**
	 * Validate tree budgets and optionally collection min/max limits before persistence.
	 *
	 * @param bool $limits Also enforce collection minItems/maxItems (used for editor submissions).
	 * @param FlexValue|null $baseline Pre-submit value whose existing row IDs may stay above a lowered maxItems.
	 * @return void
	 * #pw-internal
	 * @internal
	 */
	public function validateTree(bool $limits = false, ?FlexValue $baseline = null): void {
		FlexPath::validate($this->rawArray(), $this->flexField);
		if(!$limits) return;
		foreach($this->definitions->properties() as $name => $definition) {
			$item = $this->getUnformatted($name);
			$base = $baseline && $baseline->definitions()->property($name) ? $baseline->getUnformatted($name) : null;
			if($item instanceof FlexValue) $item->validateTree(true, $base instanceof FlexValue ? $base : null);
			if($item instanceof FlexRows) {
				$existingIds = [];
				if($base instanceof FlexRows) {
					foreach($base as $existingRow) $existingIds[$existingRow->rowId()] = true;
				}
				$item->checkLimit(true, $existingIds);
				foreach($item as $row) {
					$baseRow = $base instanceof FlexRows ? $base->getById($row->rowId()) : null;
					$row->validateTree(true, $baseRow);
				}
			}
		}
	}

	/**
	 * Enforce maxItems and maxFiles for newly introduced entries during bulk API assignment.
	 *
	 * @param FlexValue|null $baseline Previously stored value whose existing IDs remain allowed.
	 * @return void
	 * #pw-internal
	 * @internal
	 */
	public function checkMaxLimits(?FlexValue $baseline = null): void {
		foreach($this->definitions->properties() as $name => $definition) {
			$item = $this->getUnformatted($name);
			$base = $baseline && $baseline->definitions()->property($name) ? $baseline->getUnformatted($name) : null;
			if($item instanceof FlexValue) {
				$item->checkMaxLimits($base instanceof FlexValue ? $base : null);
			} else if($item instanceof FlexRows) {
				$existingIds = [];
				if($base instanceof FlexRows) {
					foreach($base as $existingRow) $existingIds[$existingRow->rowId()] = true;
				}
				$item->checkLimit(false, $existingIds);
				foreach($item as $row) {
					$baseRow = $base instanceof FlexRows ? $base->getById($row->rowId()) : null;
					$row->checkMaxLimits($baseRow);
				}
			} else if($item instanceof Pagefiles) {
				$max = (int) ($definition['settings']['maxFiles'] ?? 0);
				if($max && count($item) > $max) {
					$existingIds = [];
					if($base instanceof Pagefiles) {
						foreach($base as $existingFile) $existingIds[$existingFile->assetId()] = true;
					}
					foreach($item as $file) {
						if(!isset($existingIds[$file->assetId()])) {
							throw new WireException($this->_('Maximum Flex file count reached'));
						}
					}
				}
			}
		}
	}

	/**
	 * Copy a subtree to a new instance, retaining unknown values and owned media.
	 * Reading or formatting never calls this operation; media copies remain staged.
	 *
	 * @param FlexValue $source Unformatted source subtree.
	 * @return void
	 * #pw-internal
	 * @internal
	 */
	public function copyValuesFrom(FlexValue $source): void {
		foreach($source->definitions()->properties() as $name => $definition) {
			$this->set($name, $source->getUnformatted($name));
		}
		$walk = function(array $raw, string $from, string $to) use (&$walk, $source): array {
			foreach($raw as $name => &$item) {
				if(!is_array($item)) {
					continue;
				}
				$sourceAddress = $from === '' ? (string) $name : "$from.$name";
				$targetAddress = $to === '' ? (string) $name : "$to.$name";
				if(($item['_flex'] ?? '') === FlexStorage::OBJECT_FORMAT) {
					$item['values'] = $walk($item['values'], $sourceAddress, $targetAddress);
				} else if(($item['_flex'] ?? '') === FlexStorage::ROWS_FORMAT) {
					foreach($item['items'] as &$row) {
						$oldId = $row['id'];
						$row['id'] = bin2hex(random_bytes(16));
						$row['values'] = $walk($row['values'], "$sourceAddress.$oldId", "$targetAddress.{$row['id']}");
					}
					unset($row);
				} else if(in_array($item['_flex'] ?? '', [FlexStorage::FILES_FORMAT, FlexStorage::IMAGES_FORMAT], true)) {
					$class = $item['_flex'] === FlexStorage::IMAGES_FORMAT ? FlexImages::class : FlexFiles::class;
					$extensions = array_map(static fn($meta) => pathinfo($meta['basename'], PATHINFO_EXTENSION), $item['items']);
					$definition = ['settings' => ['extensions' => implode(' ', array_unique($extensions))]];
					$files = $source->unknownMediaCopies[$sourceAddress] ?? new $class($source->ownerPage(), $source->ownerField(), $sourceAddress, $definition, $item);
					$copy = new $class($this->flexPage, $this->flexField, $targetAddress, $definition, $files);
					$this->unknownMediaCopies[$targetAddress] = $copy;
					$item = $copy->rawArray();
				}
			}
			unset($item);
			return $raw;
		};
		$this->unknown = $walk($source->unknown, $source->address(), $this->address());
	}

	/**
	 * Whether this value belongs to the supplied page and field context.
	 *
	 * @param Page $page Owning page.
	 * @param Field $field Owning Flex field.
	 * @return bool
	 * #pw-internal
	 * @internal
	 */
	public function belongsTo(Page $page, Field $field): bool {
		return $this->flexPage === $page && $this->flexField->name === $field->name;
	}

	/**
	 * Get or change output formatting and return its previous state.
	 *
	 * @param bool|null $formatted New formatting state, or null to read without changing it.
	 * @return bool
	 */
	public function of(?bool $formatted = null): bool {
		$previous = $this->formatted;
		if($formatted !== null) {
			$this->formatted = $formatted;
			$this->rawRead = false;
			foreach($this->data as $value) {
				if($value instanceof FlexRows || $value instanceof FlexValue) {
					$value->of($formatted);
				} else if($value instanceof Pagefiles) {
					$value->formatted($formatted);
				}
			}
		}
		return $previous;
	}

	/**
	 * Read one leaf property formatted without cloning the whole value container.
	 *
	 * @param string $name Property name.
	 * @return mixed
	 * #pw-internal
	 * @internal
	 */
	public function readFormatted(string $name) {
		$formatted = $this->formatted;
		$rawRead = $this->rawRead;
		$this->formatted = true;
		$this->rawRead = false;
		try {
			$value = $this->get($name);
		} finally {
			$this->formatted = $formatted;
			$this->rawRead = $rawRead;
		}
		return $value instanceof PageArray || $value instanceof LanguagesPageFieldValue ? clone $value : $value;
	}

	/**
	 * Read a native typed property without applying output formatting.
	 *
	 * @param string $name Property name.
	 * @return mixed
	 */
	public function getUnformatted(string $name) {
		$value = parent::get($name);
		if($this->formatted && $value instanceof FlexValue) return $value->unformattedView();
		if($this->formatted && $value instanceof FlexRows) return $value->unformattedCollection();
		if($this->formatted && $value instanceof Pagefiles) return $value->unformattedCollection();
		return ($this->definitions->property($name)['kind'] ?? '') === 'date' && $value !== '' ? strtotime($value) : $value;
	}

	/**
	 * Clone a row's native values while retaining its formatting-based write guards.
	 * Nested collections bypass output conversion when read, like native media views.
	 *
	 * @return static
	 * #pw-internal
	 * @internal
	 */
	public function unformattedView() {
		$view = clone $this;
		$view->rawRead = true;
		return $view;
	}

	/**
	 * Whether a known property contains logical content, independent of output formatting.
	 *
	 * @param string $name Property name.
	 * @return bool
	 */
	public function hasValue(string $name): bool {
		if(!array_key_exists($name, $this->definitions->properties())) {
			return false;
		}
		$value = parent::get($name);
		$def = $this->definitions->property($name);
		if($def['kind'] === 'checkbox') {
			$unchecked = $def['input']->uncheckedValue === '' ? 0 : $def['input']->uncheckedValue;
			return $value !== $unchecked;
		}
		return $this->containsContent($value);
	}

	/**
	 * Return available option keys and translated labels, without optgroup headings.
	 *
	 * @param string $name Property name.
	 * @return array
	 */
	public function getOptions(string $name): array {
		$definition = $this->definitions->property($name);
		if(!$definition) {
			return [];
		}
		$input = $definition['input'];
		if(!method_exists($input, 'getOptions')) {
			return [];
		}
		$options = $input->getOptions();
		if(!is_array($options) || !$options) {
			return [];
		}
		$language = $this->wire()->user->language;
		$suffix = $language && !$language->isDefault() ? (string) $language->id : '';
		// The core getter initializes a missing per-language map. Read a clone so
		// discovering labels never mutates the reusable Inputfield metadata.
		$translatedInput = clone $input;
		$translated = $language && method_exists($translatedInput, 'optionLanguageLabel')
			? $translatedInput->optionLanguageLabel($language)
			: [];
		if(!is_array($translated)) {
			$translated = [];
		}
		// Keep the old setting-based translation shape available for custom
		// Inputfields while preferring InputfieldSelect's native label API.
		$legacy = $suffix ? $input->get('options' . $suffix) : null;
		if(is_array($legacy)) {
			$translated += $legacy;
		}
		$labels = [];
		$flatten = function(array $items, array $translations = []) use (&$flatten, &$labels, $input): void {
			foreach($items as $key => $label) {
				$translatedLabel = array_key_exists($key, $translations) ? $translations[$key] : null;
				if(is_array($label)) {
					// Native InputfieldSelect stores optionLanguageLabel entries
					// by option key, including keys nested inside optgroups.
					$nestedTranslations = is_array($translatedLabel) ? $translatedLabel : $translations;
					$flatten($label, $nestedTranslations);
					continue;
				}
				if(method_exists($input, 'isOption') && !$input->isOption($key)) {
					continue;
				}
				if(is_array($translatedLabel)) {
					$translatedLabel = $translatedLabel['label'] ?? null;
				}
				// InputfieldSelect ignores blank language labels and displays the
				// default label. Preserve that native fallback for this API too.
				$labels[$key] = (string) ($translatedLabel !== null && $translatedLabel !== '' ? $translatedLabel : $label);
			}
		};
		$flatten($options, $translated);
		if($this->formatted && !$this->rawRead) {
			foreach($labels as $key => $label) {
				$labels[$key] = $this->wire()->sanitizer->entities($label);
			}
		}
		return $labels;
	}

	/**
	 * Return one translated option label using the current output-formatting state.
	 * Omit the key to read this value's current scalar selection. Arrays and
	 * unknown options return an empty string; explicit null resolves the empty key.
	 *
	 * @param string $name Property name.
	 * @param string|int|null $option Selected option key; defaults to this property's current value.
	 * @return string
	 */
	public function optionLabel(string $name, $option = null): string {
		// Omission reads the selection; explicit null preserves the empty-key lookup.
		if(func_num_args() < 2) {
			// A schema path can expose options without identifying a concrete row.
			if(!array_key_exists($name, $this->definitions->properties())) {
				return '';
			}
			$option = $this->getUnformatted($name);
		}
		if($option === null) {
			$option = '';
		} else if(!is_string($option) && !is_int($option)) {
			return '';
		}
		$labels = $this->getOptions($name);
		if(!array_key_exists($option, $labels)) {
			return '';
		}
		return $labels[$option];
	}

	/** Whether this value or its retained unknown data contains logical user content. @internal */
	public function hasContent(): bool {
		return $this->containsContent($this);
	}

	private function containsContent($value): bool {
		if($value === null || $value === '' || $value === false) {
			return false;
		}
		if($value instanceof Page) {
			return (int) $value->id > 0;
		}
		if($value instanceof PageArray) {
			foreach($value as $page) {
				if($page instanceof Page && (int) $page->id > 0) {
					return true;
				}
			}
			return false;
		}
		if($value instanceof LanguagesPageFieldValue) {
			foreach($this->wire()->languages as $language) {
				if($this->containsContent($value->getLanguageValue($language))) {
					return true;
				}
			}
			return false;
		}
		if($value instanceof FlexRows) {
			// Content checks describe canonical data, independent of output visibility.
			if($value->of()) {
				$value = clone $value;
				$value->of(false);
			}
			foreach($value as $row) {
				foreach($row->definitions()->properties() as $property => $_) {
					if($row->hasValue($property)) {
						return true;
					}
				}
				if($this->containsContent($row->unknown)) {
					return true;
				}
			}
			return false;
		}
		if($value instanceof FlexValue) {
			foreach($value->definitions()->properties() as $name => $definition) if($value->hasValue($name)) return true;
			return $this->containsContent($value->unknown);
		}
		if($value instanceof Pagefiles) {
			return count($value) > 0;
		}
		if($value instanceof WireArray) {
			return count($value) > 0;
		}
		if(is_array($value)) {
			// Retained containers count content, never structural metadata.
			if(($value['_flex'] ?? '') === FlexStorage::OBJECT_FORMAT) $value = $value['values'];
			else if(($value['_flex'] ?? '') === FlexStorage::ROWS_FORMAT) {
				$value = array_column($value['items'], 'values');
			} else if(in_array($value['_flex'] ?? '', [FlexStorage::FILES_FORMAT, FlexStorage::IMAGES_FORMAT], true)) {
				return !empty($value['items']);
			}
			foreach($value as $item) {
				if($this->containsContent($item)) {
					return true;
				}
			}
			return false;
		}
		return is_scalar($value) || $value instanceof \Stringable;
	}

	/**
	 * Read a typed property using the current output-formatting state.
	 *
	 * @param string|int $key
	 * @return mixed
	 */
	public function get($key) {
		if($this->rawRead) {
			return $this->getUnformatted((string) $key);
		}
		if($this->formatted && $this->definitions->property((string) $key)) {
			$alternate = $this->languageAlternate((string) $key);
			if($alternate !== null) {
				return $this->get($alternate);
			}
		}
		$value = parent::get($key);
		$def = $this->definitions->property((string) $key);
		if($def && $def['kind'] === 'page') {
			return $this->formatted
				? $this->wire()->modules->get('FieldtypePage')->formatValue($this->flexPage, $this->pageReferenceField((string) $key), $value instanceof PageArray ? clone $value : $value)
				: $value;
		}
		if($def && $def['kind'] === 'date') {
			$timestamp = $value === '' ? '' : strtotime($value);
			if(!$this->formatted) return $timestamp;
			if($timestamp === '' || $timestamp === false) return '';
			$language = $this->wire()->user->language;
			$format = $language && !$language->isDefault() ? $def['input']->get('dateOutputFormat' . $language->id) : '';
			$outputFormat = (string) ($format ?: $def['input']->dateOutputFormat);
			return $this->wire()->datetime->formatDate($timestamp, $outputFormat);
		}
		if($def && $def['input'] instanceof InputfieldToggle) {
			$format = $def['settings']['formatType'];
			if(!$this->formatted || $value === '' || $format === 0) return $value;
			if($format === 1) return $value === 0 ? false : ($value === 1 ? true : $value);
			// FieldtypeToggle::formatValue() sanitizes away custom numeric keys.
			// Use its native label pipeline directly, preserving all Inputfield options.
			$input = $def['input'];
			$label = $input->getValueLabel($value);
			return $format === 3 ? $input->formatLabel($label, false) : $label;
		}
		if($this->formatted && $def && $def['kind'] === 'text') {
			$field = FlexMarkup::field($this->flexPage, $this->flexField, (string) $key, $def);
			return $field->type->formatValue($this->flexPage, $field, (string) $value);
		}
		if($this->formatted && $value instanceof LanguagesPageFieldValue) {
			$value = (string) $value;
		}

		if(!$this->formatted || !$def) {
			return $value;
		}
		if(in_array($def['kind'], ['file', 'image'], true) && $value instanceof Pagefiles) {
			$format = $def['settings']['outputFormat'];
			$limit = $def['settings']['maxFiles'];
			if($format === 2 || ($format === 0 && $limit === 1)) {
				return $value->outputCollection(1)->first() ?: null;
			}
			return $value->outputCollection($limit);
		}

		return $value;
	}

	/** Resolve a populated sibling before formatting, like LanguageSupportFields. */
	private function languageAlternate(string $name): ?string {
		$wire = $this->wire();
		if(!$wire->languages || !$wire->modules->isInstalled('LanguageSupportFields')) return null;
		$language = $wire->user->language;
		if(!$language || !$language->id || $language->isDefault() || $name === 'language') return null;
		$alternate = $name . '_' . str_replace(['-', '.'], '_', $language->name);
		if(!$this->definitions->property($alternate)) return null;
		$value = $this->getUnformatted($alternate);
		if($value instanceof WireArray) return count($value) ? $alternate : null;
		if($value instanceof NullPage) return null;
		if($value instanceof FlexValue) return $this->containsContent($value) ? $alternate : null;
		if(is_array($value)) return count($value) ? $alternate : null;

		$definition = $this->definitions->property($name);
		$field = FlexMarkup::field($this->flexPage, $this->flexField, $name, $definition);
		$types = ['integer' => 'Integer', 'float' => 'Float', 'checkbox' => 'Checkbox', 'date' => 'Datetime', 'page' => 'Page'];
		$type = $definition['input'] instanceof InputfieldToggle ? 'Toggle' : ($types[$definition['kind']] ?? null);
		if($type !== null) $field->type = $wire->modules->get('Fieldtype' . $type);
		return $field->type->isEmptyValue($field, $value) ? null : $alternate;
	}

	/**
	 * Hydrate an unformatted property and mark its owning field changed.
	 *
	 * @param string|int $key
	 * @param mixed $value
	 * @return $this
	 */
	public function set($key, $value) {
		if(!isset($this->definitions) || !$this->definitions->property((string) $key)) {
			throw new WireException(sprintf($this->_('Unknown Flex property: %s'), $key));
		}
		if($this->formatted || $this->flexPage->of()) {
			throw new WireException($this->_('Disable page output formatting before changing Flex values'));
		}
		$value = $this->hydrate((string) $key, $value, true);
		$before = $this->encodeProperty((string) $key, parent::get($key));
		parent::set($key, $value);
		if($before !== $this->encodeProperty((string) $key, $value)) {
			$this->flexPage->trackChange($this->flexField->name);
		}
		return $this;
	}

	/**
	 * Check this value and its nested native objects for changes.
	 *
	 * @param string $what
	 * @return bool
	 */
	public function isChanged($what = '') {
		if(parent::isChanged($what)) {
			return true;
		}
		foreach(parent::getArray() as $name => $value) {
			if($what && $what !== $name) {
				continue;
			}
			if(
				($value instanceof LanguagesPageFieldValue || $value instanceof PageArray || $value instanceof FlexRows || $value instanceof FlexValue || $value instanceof Pagefiles)
				&& $value->isChanged()
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reset change tracking on this value and its nested native objects.
	 *
	 * @param bool|int $trackChanges
	 * @return $this
	 */
	public function resetTrackChanges($trackChanges = true) {
		foreach($this->data as $value) {
			if($value instanceof LanguagesPageFieldValue || $value instanceof PageArray || $value instanceof FlexRows || $value instanceof FlexValue || $value instanceof Pagefiles) {
				$value->resetTrackChanges($trackChanges);
			}
		}
		return parent::resetTrackChanges($trackChanges);
	}

	/**
	 * Clone nested objects so subsequent edits remain independent.
	 *
	 * @return void
	 */
	public function __clone() {
		foreach($this->data as $name => $value) {
			if($value instanceof LanguagesPageFieldValue || $value instanceof PageArray || $value instanceof FlexRows || $value instanceof FlexValue || $value instanceof Pagefiles) {
				$this->data[$name] = clone $value;
			}
		}
	}

	/**
	 * Get a translated property label using the current output-formatting state.
	 *
	 * @param string $property Property name.
	 * @return string
	 */
	public function label(string $property): string {
		$def = $this->definitions->property($property);
		if(!$def) {
			return '';
		}
		$input = $def['input'];
		$language = $this->wire()->user->language;
		$suffix = $language && !$language->isDefault() ? (string) $language->id : '';
		$label = (string) ($input->get('label' . $suffix) ?: $input->label);
		return $this->formatted && !$this->rawRead ? $this->wire()->sanitizer->entities($label) : $label;
	}

	/**
	 * Iterate known properties using the current output-formatting state.
	 *
	 * @return \ArrayObject
	 */
	public function getIterator(): \ArrayObject {
		return new \ArrayObject($this->getArray());
	}

	/**
	 * Export known properties using the current output-formatting state.
	 *
	 * @return array
	 */
	public function getArray() {
		$values = [];
		foreach($this->definitions->properties() as $name => $def) {
			$values[$name] = $this->get($name);
		}
		return $values;
	}

	/**
	 * Export canonical unformatted values for JSON serialization.
	 *
	 * @return array
	 */
	public function jsonSerialize(): array {
		return $this->rawArray();
	}

	/**
	 * Encode this value as canonical unformatted JSON.
	 *
	 * @return string
	 */
	public function __toString() {
		return json_encode($this->rawArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	/**
	 * Export unformatted values in the canonical persistence shape.
	 *
	 * @return array
	 */
	public function rawArray(): array {
		$raw = $this->unknown;
		foreach($this->definitions->properties() as $name => $def) {
			$raw[$name] = $this->encodeProperty($name, parent::get($name));
		}
		return $raw;
	}

	/** Read backing properties for a portable export without probing file stats. @internal */
	public function transferProperties(): array {
		return $this->unknown + $this->data;
	}

	/**
	 * Convert one native typed property to its unformatted persistence value.
	 *
	 * @param string $name Property name.
	 * @param mixed $value
	 * @return mixed
	 * #pw-internal
	 * @internal
	 */
	public function encodeProperty(string $name, $value) {
		$definition = $this->definitions->property($name);
		if($value instanceof FlexValue) return ['_flex' => FlexStorage::OBJECT_FORMAT, 'values' => $value->rawArray()];
		if($definition['kind'] === 'page' && $this->flexPage->template) {
			$field = $this->pageReferenceField($name);
			$ids = $this->wire()->modules->get('FieldtypePage')->sleepValue($this->flexPage, $field, $value);
			if($definition['multiple']) return array_values(array_map('intval', $ids));
			if($ids) return (int) reset($ids);
			return (int) $field->derefAsPage === 1 ? false : 0;
		}
		if($value instanceof FlexRows) {
			return $value->rawArray();
		}
		if($value instanceof FlexFiles || $value instanceof FlexImages) {
			return $value->rawArray();
		}
		if($value instanceof LanguagesPageFieldValue) {
			$raw = [];
			foreach($this->wire()->languages as $language) {
				$raw[(string) $language->id] = $value->getLanguageValue($language);
			}
			return $raw;
		}
		if($value instanceof Page) {
			return (int) $value->id;
		}
		if($value instanceof PageArray) {
			return array_map('intval', $value->explode('id'));
		}
		return $value;
	}

	/** Build native Page field settings without binding a second storage field. */
	private function pageReferenceField(string $name): Field {
		$field = $this->wire(new Field());
		$field->type = $this->wire()->modules->get('FieldtypePage');
		$field->name = $this->flexField->name . '_' . $name;
		foreach($this->definitions->property($name)['input']->getArray() as $key => $setting) {
			if(!in_array($key, ['id', 'name', 'type', 'value'], true)) $field->set($key, $setting);
		}
		return $field;
	}

	/**
	 * Wake stored Page references or apply native single/multiple assignment rules.
	 * Multiple assignments start from the previous owned selection; a PageArray
	 * replaces it. Caller-owned containers stay independent.
	 */
	private function hydratePageReference(string $name, $value, bool $assignment) {
		$type = $this->wire()->modules->get('FieldtypePage');
		$field = $this->pageReferenceField($name);
		if(!$assignment && $value instanceof PageArray) $value = clone $value;
		// Native field context requires a template; query discovery has only a NullPage.
		if(!$assignment) return $this->flexPage->template
			? $type->wakeupValue($this->flexPage, $field, $value) : $type->getBlankValue($this->flexPage, $field);
		if(!$this->definitions->property($name)['multiple']) return $type->sanitizeValue($this->flexPage, $field, $value);
		if($value instanceof PageArray) {
			$result = clone $value;
			$result->remove($this->flexPage);
			return $result;
		}
		$result = parent::get($name);
		$result = $result instanceof PageArray ? clone $result : $this->wire()->pages->newPageArray();
		if(!$value) return $result;
		$field->derefAsPage = 2;
		if(is_string($value) && Selectors::stringHasOperator($value)) {
			$items = $field->getInputfield($this->flexPage)->getSelectablePages($this->flexPage)->filter($value);
		} else {
			$split = is_string($value) && (strpbrk($value, "|\r\n") !== false || preg_match('/^\d+(?:[, ]+\d+)+$/D', $value));
			$items = is_array($value) ? $value : ($split ? preg_split('/[|,\r\n ]+/', $value, -1, PREG_SPLIT_NO_EMPTY) : [$value]);
		}
		foreach($items as $item) {
			if(is_string($item) && preg_match('/^-\d+$/D', $item)) {
				// Numeric remove() arguments are collection indexes, not Page IDs.
				$result->remove('id=' . substr($item, 1));
			} else {
				$target = $type->sanitizeValue($this->flexPage, $field, $item);
				if($target instanceof Page && $target->id) $result->add($target);
			}
		}
		return $result;
	}

	private function hydrate(string $name, $value, bool $assignment = false) {
		$def = $this->definitions->property($name);
		$input = $def['input'];
		if(in_array($def['kind'], ['file', 'image'], true)) {
			$class = $def['kind'] === 'image' ? FlexImages::class : FlexFiles::class;
			$files = new $class($this->flexPage, $this->flexField, $this->flexAddress === '' ? $name : "$this->flexAddress.$name", $def, $value);
			if($assignment) {
				$max = (int) ($def['settings']['maxFiles'] ?? 0);
				if($max && count($files) > $max) {
					$existingIds = [];
					$current = parent::get($name);
					if($current instanceof Pagefiles) {
						foreach($current as $existingFile) $existingIds[$existingFile->assetId()] = true;
					}
					foreach($files as $file) {
						if(!isset($existingIds[$file->assetId()])) {
							throw new WireException($this->_('Maximum Flex file count reached'));
						}
					}
				}
			}
			return $files;
		}
		if($def['kind'] === 'object') {
			$address = $this->flexAddress === '' ? $name : "$this->flexAddress.$name";
			$source = $value instanceof FlexValue ? $value : null;
			$raw = $source ? $source->rawArray() : $value;
			if(is_array($raw) && ($raw['_flex'] ?? '') === FlexStorage::OBJECT_FORMAT) {
				if(!isset($raw['values']) || !is_array($raw['values'])) throw new WireException(__('Invalid stored object envelope'));
				$raw = $raw['values'];
			}
			if($raw === '' || $raw === null) $raw = [];
			if(!is_array($raw) || ($raw && array_is_list($raw))) throw new WireException(__('Object value must be a property map'));
			$object = new self($this->flexPage, $this->flexField, $def['schema'], $raw, $address);
			if($source && ($source->ownerPage() !== $this->flexPage || $source->address() !== $address || !$source->belongsTo($this->flexPage, $this->flexField))) $object->copyValuesFrom($source);
			if($assignment) {
				$current = parent::get($name);
				$object->checkMaxLimits($current instanceof FlexValue ? $current : null);
			}
			return $object;
		}
		if($def['kind'] === 'rows') {
			$address = $this->flexAddress === '' ? $name : "$this->flexAddress.$name";
			$rows = ($value instanceof FlexRows && $value->belongsTo($this->flexPage, $this->flexField, $address))
				? clone $value
				: new FlexRows($this->flexPage, $this->flexField, $address, $def, $value);
			if($assignment) {
				$existingIds = [];
				$current = parent::get($name);
				if($current instanceof FlexRows) {
					foreach($current as $existingRow) $existingIds[$existingRow->rowId()] = true;
				}
				$rows->checkLimit(false, $existingIds);
				foreach($rows as $row) {
					$baseRow = $current instanceof FlexRows ? $current->getById($row->rowId()) : null;
					$row->checkMaxLimits($baseRow);
				}
			}
			return $rows;
		}
		// Hydrate known leaves after renames; runtime exports and assignments stay awake.
		$value = FlexMarkup::value($this->flexPage, $this->flexField, $name, $def, $value, false);
		if($def['languages']) {
			$synthetic = clone $this->flexField;
			$synthetic->langBlankInherit = $input->langBlankInherit;
			if($value instanceof LanguagesPageFieldValue) {
				$copy = clone $value;
				$copy->setPage($this->flexPage);
				$copy->setField($synthetic);
				return $copy;
			}
			if($assignment) {
				$current = parent::get($name);
				if($value === [] && $current instanceof LanguagesPageFieldValue) return $current;
				$copy = $current instanceof LanguagesPageFieldValue ? clone $current : new LanguagesPageFieldValue($this->flexPage, $synthetic);
				if(is_array($value)) {
					// Import into the loaded translations, without modifying the editor's comparison value.
					$copy->importArray($value);
					return $copy;
				}
				$languages = $this->wire()->languages;
				// Match the installed core: older versions use the Page's own template.
				$template = method_exists($languages, 'getPageTemplate')
					? $languages->getPageTemplate($this->flexPage) : $this->flexPage->template;
				$language = $template && $template->noLang ? $languages->getDefault() : $this->wire()->user->language;
				$copy->setLanguageValue($language, (string) $value);
				return $copy;
			}
			return new LanguagesPageFieldValue($this->flexPage, $synthetic, $value);
		}
		if($def['kind'] === 'page') {
			return $this->hydratePageReference($name, $value, $assignment);
		}
		if($def['multiple']) {
			if($value === '' || $value === null) {
				return [];
			}
			return array_values(array_map('strval', is_array($value) ? $value : [$value]));
		}
		if($input instanceof InputfieldToggle) {
			$value = $input->sanitizeValue($value);
			// Older cores retain negative custom keys submitted as strings.
			return $value === '' ? '' : (int) $value;
		}
		if($def['kind'] === 'tags' && is_array($value)) {
			return implode(' ', array_map('strval', $value));
		}
		if(($input instanceof InputfieldText || $input instanceof InputfieldTextarea)
			&& (is_array($value) || $value instanceof LanguagesPageFieldValue)) {
			// Resolve the installation's default, never the current user's language.
			$scope = $this->definitions->wire();
			$defaultId = $scope->languages ? (int) $scope->languages->getDefault()->id
				: (int) $scope->modules->getConfig('FieldtypeFlex', 'defaultLanguageId');
			$isLanguageMap = is_array($value) && !array_filter(array_keys($value),
				static fn($key) => !ctype_digit((string) $key) || (int) $key < 1);
			if($defaultId > 0 && ($isLanguageMap || $value instanceof LanguagesPageFieldValue)) {
				$value = $value instanceof LanguagesPageFieldValue
					? $value->getLanguageValue($defaultId) : ($value[$defaultId] ?? '');
			}
		}
		if($def['kind'] === 'date' && $value instanceof \DateTimeInterface) {
			$value = $value->getTimestamp();
		}
		if(is_array($value) || (is_object($value) && !$value instanceof \Stringable)) {
			throw new WireException(sprintf($this->_("Flex '%s' requires a scalar value"), $name));
		}
		if($def['kind'] === 'date') {
			if($value === '' || $value === null || $value === false || $value === 0 || $value === '0') {
				return '';
			}
			// Persisted ISO values must not be reinterpreted using the editor format.
			$canonical = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}(?::\d{2})?)?$/D', $value);
			$isTimestamp = is_int($value) || (is_string($value) && ctype_digit(ltrim($value, '-')));
			$timestamp = $isTimestamp ? (int) $value : ($canonical
				? strtotime($value)
				: $this->wire()->datetime->stringToTimestamp((string) $value, $input->dateInputFormat));
			if($timestamp === false || $timestamp === '' || $timestamp === null) {
				$timestamp = strtotime((string) $value);
			}
			// Match FieldtypeDatetime::sleepValue() / InputfieldDatetime, which treat Unix epoch 0 as blank.
			if($timestamp === false || $timestamp === 0) {
				return '';
			}
			$time = ($isTimestamp && date('His', $timestamp) !== '000000') || $input->timeInputFormat || in_array($input->htmlType, ['datetime', 'time'], true)
							|| preg_match('/[HGhis]/', (string) $input->dateInputFormat) || preg_match('/\d{2}:\d{2}/', (string) $value);
			return date($time ? 'Y-m-d H:i:s' : 'Y-m-d', $timestamp);
		}
		if($def['kind'] === 'checkbox') {
			$unchecked = $input->uncheckedValue === '' ? 0 : $input->uncheckedValue;
			$value = (string) $value;
			return $value === '' || $value === '0' || $value === (string) $unchecked ? $unchecked : $input->checkedValue;
		}
		if($def['kind'] === 'integer' || $def['kind'] === 'float') {
			if($assignment) {
				$field = $this->wire(new Field());
				$field->type = $this->wire()->modules->get($def['kind'] === 'integer' ? 'FieldtypeInteger' : 'FieldtypeFloat');
				$field->precision = $input->precision;
				return $field->type->sanitizeValue($this->flexPage, $field, $value);
			}
			// Stored JSON follows the existing normalization, not PHP assignment rules.
			if(is_bool($value)) $value = $value ? 1 : '';
			if($value === '' || !is_numeric($value)) return '';
			if($def['kind'] === 'integer') return (int) $value;
			$precision = $input->precision;
			return $precision === null || $precision === '' || $precision < 0 ? (float) $value : round((float) $value, (int) $precision);
		}
		if($value === '' || $value === null) {
			return '';
		}
		if($input instanceof InputfieldEmail) {
			$max = $this->wire()->database->getMaxIndexLength();
			if(strlen((string) $value) > $max && $this->wire()->sanitizer->getTextTools()->strlen((string) $value) > $max) return '';
			return $this->wire()->sanitizer->email((string) $value, ['allowIDN' => (int) $input->allowIDN]);
		}
		if($input instanceof InputfieldURL) {
			return $this->wire()->sanitizer->url((string) $value, [
				'allowRelative' => !$input->noRelative, 'allowIDN' => (bool) $input->allowIDN, 'stripQuotes' => !$input->allowQuotes,
			]);
		}
		return (string) $value;
	}
}
