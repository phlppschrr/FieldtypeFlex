<?php namespace ProcessWire;

/** Immediate editor overwrite for one saved, exclusively owned original. @internal */
final class FlexMediaOverwrite {

	/** Return the exact saved target, or null if this is an ordinary new upload. */
	public static function target(Pagefiles $files, string $name): ?Pagefile {
		$limit = (int) ($files->definition()['settings']['maxFiles'] ?? 0);
		// Native multi-file inputs refuse uploads when full. A single-file input supports replacement.
		if(($limit > 1 && count($files) >= $limit) || ($limit === 1 && count($files) > 1)) throw new WireException(__('Max file upload limit reached'));
		$media = $files->field->type->media();
		$owner = $media->assetByName($files->page, $name);
		$item = $files->getFile($name);
		if($item && $owner && self::matches($owner, $files, $item, 'committed')) return $item;
		if($item || $owner || $media->nameInUse($files, $name)) throw new WireException(__('This filename is already in use outside the saved media property'));
		return null;
	}

	private static function matches(array $record, Pagefiles $files, Pagefile $item, string $state): bool {
		return $record['state'] === $state && $record['asset_id'] === $item->assetId() && $record['basename'] === $item->basename()
			&& (int) $record['pages_id'] === (int) $files->page->id && (int) $record['fields_id'] === (int) $files->field->id
			&& $record['address'] === $files->address();
	}

	/** Discover derivatives without retaining Pageimage's per-object variation cache. */
	private static function derivatives(Pagefile $item): array {
		if(!$item instanceof Pageimage) return [];
		$page = $item->page;
		$native = $page->wire(new Pageimage($page->wire(new Pageimages($page)), $item->basename()));
		return array_values(array_unique(array_filter($native->getFiles(), static fn($path) => $path !== $native->filename() && is_file($path))));
	}

	/**
	 * Native validation/resizing must already have succeeded on a separately staged upload.
	 * Never save the editor overlay: lock the saved field, patch only this item's technical
	 * metadata, and swap the bytes by a same-filesystem rename. Reject outer transactions
	 * since their eventual commit/rollback would escape the lifetime of the backups.
	 *
	 * @return array{hash:string,response:array}
	 */
	public static function publish(Pagefile $item, Pagefile $stage, string $hash, callable $render): array {
		$files = $item->pagefiles;
		$page = $files->page;
		$field = $files->field;
		$media = $field->type->media();
		$db = $page->wire()->database;
		$storage = $field->type->storage();
		if(empty($files->definition()['settings']['overwrite']) || $db->inTransaction() || $page->get('_version') || $page->of()) {
			throw new WireException(__('Immediate overwrite requires an editable live page outside an existing transaction'));
		}
		$storage->requireTransactional($field);
		$backup = $page->wire()->files->tempDir('FlexOverwrite-' . bin2hex(random_bytes(16)));
		$dir = $backup->get();
		$original = $item->filename();
		$incoming = $stage->filename();
		if(stat($dir)['dev'] !== stat($files->path())['dev']) throw new WireException(__('Overwrite requires temporary files and page assets on the same filesystem'));
		$moved = [];
		$swapped = false;
		$recoveryAttempted = false;
		$recover = function(\Throwable $error) use (&$swapped, &$moved, &$recoveryAttempted, $item, $dir, $backup, $original) {
			$recoveryAttempted = true;
			// Keep the backup until every path has actually been restored.
			$backup->setRemove(false);
			// A DB, filesystem, native renderer or commit error must not consume the saved bytes.
			if($swapped) {
				foreach(self::derivatives($item) as $part) if(!isset($moved[$part])) unlink($part);
				if(!rename($dir . 'original', $original)) {
					throw new WireException(__('Unable to restore overwritten original; retained recovery copy'), 0, $error);
				}
			}
			foreach($moved as $part => $from) {
				if(!rename($from, $part)) {
					throw new WireException(__('Unable to restore image variation; retained recovery copy'), 0, $error);
				}
			}
			clearstatcache();
			$swapped = false;
			$moved = [];
			$backup->setRemove(true);
		};
		try {
			$result = $storage->atomic(function() use ($files, $page, $field, $media, $db, $storage, $item, $stage, $hash, $render, $dir, $original, $incoming, $recover, &$moved, &$swapped) {
				$raw = $storage->persisted($page, $field, true);
				if(FlexStorage::revision($raw) !== $hash) throw new WireException(__('This Flex field changed in another request. Reload before saving.'));
				$collection =& FlexPath::rawProperty($raw, $files->address());
				$n = array_search($item->assetId(), array_column($collection['items'] ?? [], 'id'), true);
				$owner = $media->asset($item->assetId(), true);
				$staged = $media->asset($stage->assetId(), true);
				if($n === false || $collection['items'][$n]['basename'] !== $item->basename() || !$owner || !self::matches($owner, $files, $item, 'committed')
					|| !$staged || !self::matches($staged, $files, $stage, 'staged') || $staged['draft'] !== $files->draft()
					|| $item->assetId() === $stage->assetId() || $page->filesManager()->getFile($item->basename()) || $media->sharesImageExtra($files, $item->basename())
					|| !is_file($original) || is_link($original) || !is_file($incoming) || is_link($incoming)) {
					throw new WireException(__('Overwrite target is not an exclusively owned saved original'));
				}
				$parts = self::derivatives($item);
				foreach($parts as $part) {
					if(is_link($part) || $page->filesManager()->getFile(basename($part)) || $media->assetByName($page, basename($part))) {
						throw new WireException(__('Cannot overwrite an image with a derivative owned by another field'));
					}
				}
				$meta =& $collection['items'][$n];
				$meta['filesize'] = filesize($incoming);
				$meta['modified'] = time();
				$meta['modified_users_id'] = (int) $page->wire()->user->id;
				// Search text does not depend on these technical columns. Nested projections do include the envelope.
				$table = $db->escapeTable($field->table);
				$db->prepare("UPDATE `$table` SET data=? WHERE pages_id=?")->execute([FlexStorage::encode($raw), $page->id]);
				$storage->projectRows($page, $field, $raw);
				$data = json_decode($owner['data'], true, 64, JSON_THROW_ON_ERROR);
				$data['meta'] = $meta;
				unset($data['cleanupVariations']);
				$db->prepare('UPDATE fieldtype_flex_assets SET data=? WHERE asset_id=?')->execute([json_encode($data, JSON_THROW_ON_ERROR), $item->assetId()]);
				$db->prepare("UPDATE fieldtype_flex_assets SET state='pending_delete' WHERE asset_id=?")->execute([$stage->assetId()]);
				try {
					// Never expose a partly written original. Keep an independent rollback handle until commit.
					$old = $dir . 'original';
					if(!@link($original, $old) && (!copy($original, $old) || !chmod($old, fileperms($original) & 0777) || !touch($old, filemtime($original)))) {
						throw new WireException(__('Unable to back up original before overwrite'));
					}
					foreach($parts as $part) {
						$to = $dir . 'variation-' . count($moved);
						if(!rename($part, $to)) throw new WireException(__('Unable to move old image variation'));
						$moved[$part] = $to;
					}
					// Cache-busted native image/file URLs distinguish same-second consecutive overwrites.
					if(!touch($incoming, max(time(), filemtime($original) + 1)) || !rename($incoming, $original)) throw new WireException(__('Unable to replace original file'));
					$swapped = true;
					clearstatcache();
					$item->modified = $meta['modified'];
					$item->modified_users_id = $meta['modified_users_id'];
					if($item instanceof Pageimage) $item->getImageInfo(true);
					$response = $render($item);
					return ['hash' => FlexStorage::revision($raw), 'response' => $response];
				} catch(\Throwable $error) {
					// Restore under the canonical field lock before another writer can proceed.
					$recover($error);
					throw $error;
				}
			});
			$media->forgetAsset($stage->assetId());
			$media->forgetAsset($item->assetId());
			return $result;
		} catch(\Throwable $error) {
			// In particular, a failed database COMMIT can happen after the callback completed.
			if(!$recoveryAttempted && ($swapped || $moved)) $recover($error);
			throw $error;
		}
	}
}
