<?php namespace ProcessWire;

/** Portable original-file descriptors and bounded staging for Pages Export/Import. @internal */
final class FlexPagesMedia extends Wire {
	private const MAX_FILES = 64;
	private const MAX_FILE_BYTES = 33554432;
	private const MAX_DOWNLOAD_BYTES = 134217728;
	private const TRANSFER_SECONDS = 60;
	private const REQUEST_MILLISECONDS = 15000;

	private array $staged = [];
	private int $previewFiles = 0;
	private int $commitFiles = 0;
	private int $remainingBytes = self::MAX_DOWNLOAD_BYTES;
	private float $deadline = 0;

	public function exportFile(Pagefile $file, bool $comparing): ?array {
		// Native comparison cannot ask for a live URL. Let importFiles validate and compare the target instead.
		if($comparing) return null;
		$filename = $this->localOriginal($file, false);
		$hash = $filename !== null ? @hash_file('sha256', $filename) : false;
		if($hash === false) {
			throw $this->failure($file->pagefiles->address() . '.' . $file->basename(), $this->_('The Flex media original is unavailable.'));
		}
		$descriptions = $file->description(true, true);
		if($file->field->noLang) $descriptions = ['default' => $descriptions['default']];
		ksort($descriptions, SORT_STRING);
		$focus = $file instanceof Pageimage && $file->focus(true) ? $file->focus() : null;
		if($focus !== null) $focus = array_intersect_key($focus, array_flip(['top', 'left', 'zoom']));
		return [
			'name' => $file->basename(),
			'url' => $file->httpUrl(),
			'sha256' => $hash,
			'descriptions' => $descriptions,
			'tags' => (string) $file->tags,
			'hidden' => $file->hidden(),
			'focus' => $focus,
		];
	}

	/** Validate each descriptor before any downloads, then return a target-owned media envelope. */
	public function importFiles(FlexFiles|FlexImages $files, array $items, bool $commit, bool $readOnly, string $path, callable $importValues): array {
		if(!array_is_list($items)) throw $this->failure($path, $this->_('Expected a list of files.'));
		$count = count($items);
		if($commit) $this->commitFiles += $count;
		else $this->previewFiles += $count;
		if(($commit ? $this->commitFiles : $this->previewFiles) > self::MAX_FILES) {
			throw $this->failure($path, $this->_('Too many files in the Flex field import.'));
		}

		$settings = $files->definition()['settings'];
		$maxFiles = (int) ($settings['maxFiles'] ?? 0);
		$maxBytes = min(self::MAX_FILE_BYTES, (int) ($settings['maxFilesize'] ?? 0) ?: self::MAX_FILE_BYTES);
		$matches = $items ? $this->matchingFiles($files, $items, $maxBytes, $readOnly) : [];
		$schema = $files->metadataSchema();
		$planned = [];
		$used = [];
		foreach($items as $index => $item) {
			$filePath = $path . '.' . ($index + 1);
			if(!is_array($item) || !is_string($item['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $item['sha256'])
				|| !is_string($item['tags'] ?? null) || str_contains($item['tags'], "\0")
				|| !is_array($item['values'] ?? null) || array_intersect_key($item['values'], ['description' => true, 'tags' => true])
				|| !is_bool($item['hidden'] ?? null) || !array_key_exists('focus', $item)) {
				throw $this->failure($filePath, $this->_('Invalid Flex file descriptor.'));
			}
			$name = $this->filename($files, $item['name'] ?? null, $filePath);
			$host = $this->approvedHost($item['url'] ?? null, $filePath);
			$existing = $matches[$index] ?? null;
			$meta = $existing ? $existing->baseline() : [];
			if($existing) $used[$existing->assetId()] = true;
			$meta['description'] = $this->descriptions($item['descriptions'] ?? null, $meta['description'] ?? [], (bool) $files->field->noLang, $filePath);
			$meta['tags'] = $item['tags'];
			if($item['hidden']) $meta['filedata']['_hide'] = true;
			else unset($meta['filedata']['_hide']);
			$focus = $this->focus($files, $item['focus'], $filePath);
			if($focus !== null) $meta['filedata']['focus'] = $focus;
			else unset($meta['filedata']['focus']);
			$values = $importValues($item['values'], $meta['values'] ?? [], $schema, $filePath);
			if($values || isset($meta['values'])) $meta['values'] = $values;
			$planned[] = [$meta, $name, $host, $item['url'], $item['sha256'], $filePath];
		}
		if($maxFiles && $count > $maxFiles && count($used) < $count) {
			throw $this->failure($path, $this->_('Maximum Flex file count reached.'));
		}
		foreach($files as $old) {
			if(isset($used[$old->assetId()])) continue;
			if(array_diff_key($old->rawCustomValues() ?? [], $schema->properties())) {
				throw $this->failure($path, $this->_('Replacing these files would discard unknown Flex metadata.'));
			}
		}

		$imported = [];
		foreach($planned as [$meta, $name, $host, $url, $hash, $filePath]) {
			if(!isset($meta['id'])) {
				$meta['id'] = bin2hex(random_bytes(16));
				$meta['basename'] = $commit
					? $this->stage($files, $meta['id'], $name, $host, $url, $hash, $maxBytes, $filePath)
					: 'flex-preview-' . $meta['id'] . '.' . pathinfo($name, PATHINFO_EXTENSION);
			}
			FlexMedia::validateMeta($meta);
			$imported[] = $meta;
		}
		return ['_flex' => $files->marker(), 'items' => $imported];
	}

	/** @return list<string> */
	public function stagedIds(): array {
		return $this->staged;
	}

	public function abandon(Page $page, Field $field): void {
		foreach($this->staged as $id) $field->type->media()->abandon($id, $page, $field);
		$this->staged = [];
	}

	private function failure(string $path, string $message): WireException {
		return new WireException("$path: $message");
	}

	private function localOriginal(Pagefile $file, bool $readOnly): ?string {
		$media = $file->field->type->media();
		$record = $media->asset($file->assetId());
		if(!$record || $record['state'] !== 'committed' || $record['address'] !== $file->pagefiles->address()
			|| (int) $record['pages_id'] !== (int) $file->page->id || (int) $record['fields_id'] !== (int) $file->field->id
			|| $record['basename'] !== $file->basename()) return null;
		$path = $media->originalPath($file->page, $record);
		if($path === false) return null;
		if($readOnly) return is_string($path) && !is_link($path) ? $path : null;
		$native = $file->filename();
		return is_file($native) && !is_link($native) ? $native : null;
	}

	private function filename(FlexFiles|FlexImages $files, mixed $name, string $path): string {
		if(!is_string($name) || $name === '' || strlen($name) > 255 || $name !== basename($name)
			|| preg_match('~[\\\\/\x00-\x1f]~', $name)) {
			throw $this->failure($path, $this->_('Invalid Flex filename.'));
		}
		$settings = $files->definition()['settings'];
		$extensions = preg_split('/[\s,]+/', strtolower((string) ($settings['extensions'] ?? ($files instanceof FlexImages
			? 'jpg jpeg gif png' : 'pdf doc docx xls xlsx gif jpg jpeg png'))), -1, PREG_SPLIT_NO_EMPTY);
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		$blocked = preg_split('/\s+/', strtolower((string) $this->wire()->config->uploadBadExtensions));
		$upload = $this->wire(new WireUpload('flex_pages_import'));
		if(str_starts_with($extension, 'php') || in_array($extension, ['phar', 'pht', 'phtm', 'phtml'], true) || in_array($extension, $blocked, true)
			|| !($filename = $upload->validateFilename($name, $extensions))) {
			throw $this->failure($path, $this->_('The file extension is not allowed.'));
		}
		return $filename;
	}

	private function approvedHost(mixed $url, string $path): string {
		if(!is_string($url) || strlen($url) > 2048 || preg_match('/[\\\\\x00-\x20]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
			throw $this->failure($path, $this->_('Invalid Flex file URL.'));
		}
		$parts = parse_url($url);
		$host = strtolower($parts['host'] ?? '');
		if(strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['port'] ?? 443) !== 443
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
			|| !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/D', $host)) {
			throw $this->failure($path, $this->_('Flex files require a public HTTPS hostname.'));
		}
		$allowed = $this->wire()->config->fieldtypeFlexPagesImportHosts;
		foreach(is_array($allowed) ? $allowed : [] as $entry) {
			if(is_string($entry) && $host === strtolower($entry)) return $host;
		}
		throw $this->failure($path, $this->_('The Flex file source host is not approved on this installation.'));
	}

	/** Reserve every exact name/checksum match before assigning identical-content fallbacks in target order. */
	private function matchingFiles(FlexFiles|FlexImages $files, array $items, int $maxBytes, bool $readOnly): array {
		$pool = [];
		foreach($files as $file) {
			$filename = $this->localOriginal($file, $readOnly);
			if($filename === null) continue;
			$size = @filesize($filename);
			if(!$size || $size > $maxBytes) continue;
			$hash = @hash_file('sha256', $filename);
			if($hash !== false) $pool[$hash][$file->basename()] = $file;
		}
		$matches = [];
		foreach($items as $index => $item) {
			$hash = $item['sha256'] ?? null;
			$name = $item['name'] ?? null;
			if(!is_string($hash) || !is_string($name) || !isset($pool[$hash][$name])) continue;
			$matches[$index] = $pool[$hash][$name];
			unset($pool[$hash][$name]);
		}
		foreach($items as $index => $item) {
			$hash = $item['sha256'] ?? null;
			if(isset($matches[$index]) || !is_string($hash) || empty($pool[$hash])) continue;
			$name = array_key_first($pool[$hash]);
			$matches[$index] = $pool[$hash][$name];
			unset($pool[$hash][$name]);
		}
		return $matches;
	}

	private function descriptions(mixed $data, array $existing, bool $noLang, string $path): array {
		if(!is_array($data) || !array_key_exists('default', $data)) {
			throw $this->failure($path, $this->_('Invalid Flex file descriptions.'));
		}
		$languages = $this->wire()->languages;
		foreach($data as $name => $description) {
			if(!is_string($description) || str_contains($description, "\0") || !is_string($name) || !preg_match('/^[a-z0-9_-]+$/D', $name)) {
				throw $this->failure($path, $this->_('Invalid Flex file description.'));
			}
			if($name === 'default') continue;
			if($noLang) throw $this->failure("$path.descriptions.$name", $this->_('The target field does not support translated descriptions.'));
			$language = $languages ? $languages->get('name=' . $name) : null;
			if(!$language || !$language->id || $language->isDefault()) {
				throw $this->failure("$path.descriptions.$name", $this->_('The target language does not exist.'));
			}
			$existing[$language->id] = $description;
		}
		return [0 => $data['default']] + $existing;
	}

	private function focus(FlexFiles|FlexImages $files, mixed $focus, string $path): ?array {
		if($focus === null) return null;
		if(!$files instanceof FlexImages || !is_array($focus) || !is_int($focus['zoom'] ?? null) || $focus['zoom'] < 0 || $focus['zoom'] > 100) {
			throw $this->failure($path, $this->_('Invalid Flex image focus.'));
		}
		foreach(['top', 'left'] as $axis) {
			$value = $focus[$axis] ?? null;
			if((!is_int($value) && (!is_float($value) || !is_finite($value))) || $value < 0 || $value > 100) {
				throw $this->failure($path, $this->_('Invalid Flex image focus.'));
			}
		}
		return ['top' => $focus['top'], 'left' => $focus['left'], 'zoom' => $focus['zoom']];
	}

	private function stage(FlexFiles|FlexImages $files, string $id, string $name, string $host, string $url, string $hash, int $maxBytes, string $path): string {
		$tempDir = $this->wire()->files->tempDir('FlexPagesImport-' . $id);
		try {
			$filename = $tempDir->get() . $name;
			$size = $this->download($host, $url, $filename, min($maxBytes, $this->remainingBytes), $path);
			if(!hash_equals($hash, (string) @hash_file('sha256', $filename))) {
				throw $this->failure($path, $this->_('The downloaded file checksum does not match the export.'));
			}
			if($this->wire()->sanitizer->validateFile($filename, ['page' => $files->page, 'field' => $files->field]) === false) {
				throw $this->failure($path, $this->_('Flex file validation failed.'));
			}
			clearstatcache(true, $filename);
			$finalSize = @filesize($filename);
			if(!$finalSize || $finalSize > min($maxBytes, $this->remainingBytes) || is_link($filename)
				|| ($files instanceof FlexImages && !@getimagesize($filename))) {
				throw $this->failure($path, $this->_('The downloaded file is invalid or too large.'));
			}
			if($finalSize !== $size || !hash_equals($hash, (string) @hash_file('sha256', $filename))) {
				throw $this->failure($path, $this->_('Target file validation changed the exported original.'));
			}
			$this->remainingBytes -= $size;
			$this->staged[] = $id;
			try {
				return $files->field->type->media()->copy($files, $filename, $id, $name)['basename'];
			} catch(WireException $error) {
				throw $this->failure($path, $error->getMessage());
			}
		} finally {
			$tempDir->remove();
		}
	}

	private function download(string $host, string $url, string $filename, int $limit, string $path): int {
		if(!function_exists('curl_init')) throw $this->failure($path, $this->_('Flex media import requires PHP cURL.'));
		if($limit <= 0) throw $this->failure($path, $this->_('The Flex media download budget is exhausted.'));
		$now = hrtime(true) / 1000000000;
		if(!$this->deadline) $this->deadline = $now + self::TRANSFER_SECONDS;
		if($now >= $this->deadline) throw $this->failure($path, $this->_('The Flex media download timed out.'));
		$address = $this->resolvePublicAddress($host, $path);
		$timeout = min(self::REQUEST_MILLISECONDS, (int) (($this->deadline - hrtime(true) / 1000000000) * 1000));
		if($timeout <= 0) throw $this->failure($path, $this->_('The Flex media download timed out.'));
		if(str_contains($address, ':')) $address = "[$address]";
		$stream = @fopen($filename, 'xb');
		if(!$stream) throw $this->failure($path, $this->_('Unable to stage a Flex download.'));
		try {
			$curl = curl_init($url);
			$bytes = 0;
			$tooLarge = false;
			$options = [
				CURLOPT_PROXY => '',
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_RESOLVE => ["$host:443:$address"],
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeout),
				CURLOPT_TIMEOUT_MS => $timeout,
				CURLOPT_NOSIGNAL => true,
				CURLOPT_WRITEFUNCTION => static function($handle, string $data) use ($stream, $limit, &$bytes, &$tooLarge): int {
					$length = strlen($data);
					if($bytes + $length > $limit) {
						$tooLarge = true;
						return 0;
					}
					$written = fwrite($stream, $data);
					if($written === false) return 0;
					$bytes += $written;
					return $written;
				},
			];
			if(defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR] = 'https';
			else $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
			if(!$curl || !curl_setopt_array($curl, $options) || curl_exec($curl) === false
				|| curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || $bytes === 0) {
				$message = $tooLarge
					? $this->_('The downloaded file is too large.')
					: $this->_('Unable to download the Flex media original.');
				throw $this->failure($path, $message);
			}
			return $bytes;
		} finally {
			fclose($stream);
		}
	}

	private function resolvePublicAddress(string $host, string $path): string {
		$records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
		$ipv6 = null;
		foreach($records ?: [] as $record) {
			$address = $record['ip'] ?? $record['ipv6'] ?? '';
			if(!$this->publicAddress($address)) continue;
			if(isset($record['ip'])) return $address;
			$ipv6 ??= $address;
		}
		if($ipv6 !== null) return $ipv6;
		throw $this->failure($path, $this->_('The Flex file source has no public IP address.'));
	}

	private function publicAddress(string $address): bool {
		$packed = @inet_pton($address);
		if($packed === false) return false;
		if(defined('FILTER_FLAG_GLOBAL_RANGE') && !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) return false;
		if(strlen($packed) === 16) {
			// Use only global unicast, excluding special-purpose, documentation and transition ranges.
			return (ord($packed[0]) & 0xe0) === 0x20
				&& !($packed[0] === "\x20" && $packed[1] === "\x01" && ord($packed[2]) < 2)
				&& !str_starts_with($packed, "\x20\x01\x0d\xb8") && !str_starts_with($packed, "\x20\x02")
				&& !str_starts_with($packed, "\x3f\xff");
		}
		if(!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
		[$first, $second, $third] = array_map('ord', str_split($packed));
		return $first !== 0 && $first < 224
			&& !($first === 100 && $second >= 64 && $second <= 127)
			&& !($first === 192 && (($second === 0 && in_array($third, [0, 2], true)) || ($second === 88 && $third === 99)))
			&& !($first === 198 && (in_array($second, [18, 19], true) || ($second === 51 && $third === 100)))
			&& !($first === 203 && $second === 0 && $third === 113);
	}
}
