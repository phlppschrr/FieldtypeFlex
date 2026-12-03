<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) {
	http_response_code(404);
	exit;
}

$field = $createField('flex_overwrite', [
	'ordinary' => ['type' => 'file', 'extensions' => 'txt'],
	'photo' => ['type' => 'image', 'overwrite' => true, 'customFields' => ['credit' => ['type' => 'text']]],
	'rows' => ['type' => 'rows', 'types' => ['article' => ['children' => ['docs' => ['type' => 'file', 'extensions' => 'txt', 'overwrite' => true]]]]],
	'note' => ['type' => 'text'],
]);
$page = $wire->pages->getFresh($id);
$page->of(false);
$root = $page->getUnformatted($field->name);
$doc = $trackFile(dirname(__DIR__, 2) . '/.dev/Release Notes.txt');
file_put_contents($doc, 'original');
$replacement = $trackFile(dirname(__DIR__, 2) . '/.dev/Replacement.txt');
file_put_contents($replacement, 'validated replacement bytes');
$pic = $trackFile(dirname(__DIR__, 2) . '/.dev/Panel.png');
$pic2 = $trackFile(dirname(__DIR__, 2) . '/.dev/Panel-2.png');
foreach([[$pic, 90], [$pic2, 45]] as [$f, $width]) {
	$gd = imagecreatetruecolor($width, 60);
	imagefill($gd, 0, 0, imagecolorallocate($gd, $width, 20, 20));
	imagepng($gd, $f);
}
$root->ordinary->add($replacement);
$one = $root->rows->addRow('article');
$two = $root->rows->addRow('article');
$one->docs->add($doc);
$one->docs->first()->description = 'Keep description';
$root->photo->add($pic);
$root->photo->first()->credit = 'Keep credit';
$page->save($field->name);
$page = $wire->pages->getFresh($id);
$page->of(false);
$root = $page->getUnformatted($field->name);
$root->note = 'unpublished';
$token = $type->admin()->open($root, $field->name);
$docs = $root->rows->first()->docs;
$docs->draft($token);
$file = $docs->first();
$fileId = $file->assetId();
$capped = $docs->definition();
$capped['settings']['maxFiles'] = 2;
$atCapacity = new FlexFiles($page, $field, $docs->address(), $capped);
$atCapacity->add($replacement); $atCapacity->add($replacement);
$throws(fn() => FlexMediaOverwrite::target($atCapacity, $atCapacity->first()->basename()), 'full native multi-file input rejects a further upload before reading the body', WireException::class, 'Max file upload limit');
$same('release_notes.txt', $file->basename(), 'new local originals keep the Core-normalized basename');
$same($file, FlexMediaOverwrite::target($docs, 'release_notes.txt'), 'exact saved nested target is eligible for overwrite');
$throws(fn() => FlexMediaOverwrite::target($root->rows->last()->docs, 'release_notes.txt'), 'same property name in another row cannot claim the original');
$throws(fn() => FlexMediaOverwrite::target($root->photo, $root->ordinary->first()->basename()), 'foreign Flex property cannot be overwritten');
$staged = static function($files, $source, $name) use ($type, $token): Pagefile {
	$copy = $files->makeNew();
	$copy->draft($token);
	$id = bin2hex(random_bytes(16));
	$record = $type->media()->copy($copy, $source, $id, $name, false, 'uploading');
	$copy->add($record['basename']);
	$type->media()->finishUpload($copy->first());
	return $copy->first();
};
$stage = $staged($docs, $replacement, $file->basename());
$revision = $type->admin()->draft($token)['hash'];
$wire->database->beginTransaction();
try {
	$throws(fn() => FlexMediaOverwrite::publish($file, $stage, $revision, fn() => []), 'caller-owned transaction cannot publish immediate filesystem mutations');
} finally {
	$wire->database->rollBack();
}
$throws(fn() => FlexMediaOverwrite::publish($file, $stage, str_repeat('0', 64), fn() => []), 'stale editor revision is rechecked under lock');
$same('original', file_get_contents($file->filename()), 'stale or transactional calls leave original bytes untouched');
$wrong = $root->rows->last()->docs; $wrong->draft($token);
$foreignStage = $staged($wrong, $replacement, $file->basename());
$throws(fn() => FlexMediaOverwrite::publish($file, $foreignStage, $revision, fn() => []), 'validated stage cannot cross row boundaries');
$trigger = 'flex_ow_' . bin2hex(random_bytes(3));
$wire->database->exec("CREATE TRIGGER $trigger BEFORE UPDATE ON fieldtype_flex_assets FOR EACH ROW BEGIN IF NEW.asset_id='$fileId' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected'; END IF; END");
try {
	$throws(fn() => FlexMediaOverwrite::publish($file, $stage, $revision, fn() => []), 'injected database error aborts before changing live filesystem', \PDOException::class);
} finally {
	$wire->database->exec("DROP TRIGGER $trigger");
}
$same('original', file_get_contents($file->filename()), 'SQL rollback retains original bytes');
$same($revision, FlexStorage::revision($type->storage()->persisted($page, $field)), 'SQL rollback retains original metadata');
$result = FlexMediaOverwrite::publish($file, $stage, $revision, fn($item) => ['url' => $item->url()]);
$fresh = $wire->pages->getFresh($id)->getUnformatted($field->name);
$freshFile = $fresh->rows->first()->docs->first();
$same('validated replacement bytes', file_get_contents($freshFile->filename()), 'nested overwrite is visible from a fresh read without saving the page');
$same([$fileId, $file->url(), 'Keep description'], [$freshFile->assetId(), $freshFile->url(), $freshFile->description], 'immediate overwrite retains ID, URL and human metadata');
$same('', (string) $fresh->note, 'immediate write does not persist another dirty property');
$same('unpublished', $root->note, 'immediate write leaves an unrelated pending value intact');
$cachedMeta = json_decode($type->media()->asset($fileId)['data'], true, 64, JSON_THROW_ON_ERROR)['meta'];
$same(filesize($replacement), $cachedMeta['filesize'], 'ownership cache sees overwritten size in the same request');
$same($result['hash'], FlexStorage::revision($type->storage()->persisted($page, $field)), 'success returns precisely the new draft revision');
$type->media()->abandon($stage->assetId(), $page, $field, $token);

$images = $root->photo; $images->draft($token);
$image = $images->first();
$stage = $staged($images, $pic2, $image->basename());
$thumb = $image->size(20, 16)->filename();
$thumbHash = hash_file('sha256', $thumb);
$imageHash = hash_file('sha256', $image->filename());
$revision = $result['hash'];
$throws(fn() => FlexMediaOverwrite::publish($image, $stage, $revision, function($item) {
	$item->size(12, 12);
	throw new WireException('Injected render error');
}), 'late native markup error triggers compensating filesystem rollback');
$same($imageHash, hash_file('sha256', $image->filename()), 'post-swap failure restores the original image bytes');
$same($thumbHash, hash_file('sha256', $thumb), 'post-swap failure restores the original derivative');
$same($revision, FlexStorage::revision($type->storage()->persisted($page, $field)), 'late failure rolls technical metadata back');
$type->media()->abandon($stage->assetId(), $page, $field, $token);
$stage = $staged($images, $pic2, $image->basename());
FlexMediaOverwrite::publish($image, $stage, $revision, fn() => []);
$updated = $wire->pages->getFresh($id)->getUnformatted($field->name)->photo->first();
$same([45, 'Keep credit', $image->assetId(), $image->url()], [$updated->width, $updated->credit, $updated->assetId(), $updated->url()], 'new image dimensions, existing custom metadata and identity are visible immediately');
$assert(!is_file($thumb), 'successful overwrite invalidates old derivatives');
$assert(hash_file('sha256', $updated->size(20, 16)->filename()) !== $thumbHash, 'regenerated thumbnail comes from replacement pixels');
$type->media()->abandon($stage->assetId(), $page, $field, $token);

// Two extensions may still collide: core's default WebP extra for panel.png and panel.jpg would be panel.webp.
$type->media()->sweep($page, $field);
$jpeg = $trackFile(dirname(__DIR__, 2) . '/.dev/Panel.jpg');
$gd = imagecreatetruecolor(60, 45); imagejpeg($gd, $jpeg);
$images->add($jpeg);
$same(empty($wire->config->webpOptions['useSrcExt']) ? 'panel-1.jpg' : 'panel.jpg', $images->last()->basename(), 'same stem is numbered only when two image extras would share a path');
