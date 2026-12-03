<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) { http_response_code(404); exit; }

$field = $createField('flex_pages_media', [
	'heading' => ['type' => 'text'],
	'documents' => ['type' => 'file', 'extensions' => 'txt', 'customFields' => ['credit' => ['type' => 'text']]],
	'images' => ['type' => 'image', 'extensions' => 'png', 'customFields' => ['credit' => ['type' => 'text', 'useLanguages' => true]]],
]);
$name = $field->name;
$original = static function(string $suffix, string $extension) use ($trackFile): string {
	return $trackFile(dirname(__DIR__, 2) . '/.dev/pages-transfer-' . $suffix . '-' . bin2hex(random_bytes(5)) . '.' . $extension);
};
$firstDoc = $original('first', 'txt');
$secondDoc = $original('second', 'txt');
$renamedDoc = $original('renamed-first', 'txt');
$otherRenamedDoc = $original('renamed-second', 'txt');
foreach([$firstDoc, $secondDoc, $renamedDoc, $otherRenamedDoc] as $document) {
	file_put_contents($document, 'Different filenames, same original content');
}
$imagePath = $original('image', 'png');
$image = imagecreatetruecolor(8, 8);
imagepng($image, $imagePath);
imagedestroy($image);

$source = $page->getUnformatted($name);
$source->heading = 'Imported title';
$source->documents->add($firstDoc);
$source->documents->add($secondDoc);
$source->documents->first()->description(null, 'First description');
$source->documents->first()->hidden(true);
$source->documents->first()->setFieldValue('credit', 'First author');
$source->documents->last()->description(null, 'Second description');
$source->documents->last()->setFieldValue('credit', 'Second author');
$source->images->add($imagePath);
$sourceImage = $source->images->first();
$sourceImage->description(null, 'Source image');
$sourceImage->description($language, 'Bildbeschreibung');
$sourceImage->tags = 'hero';
$sourceImage->hidden(true);
$sourceImage->focus(25.5, 70.25, 0);
$sourceImage->setFieldValue('credit', [$defaultLanguage->name => 'Photographer', $language->name => 'Fotografin']);
$page->save($name);

$target = $second->getUnformatted($name);
$target->heading = 'Existing title';
$target->documents->add($renamedDoc);
$target->documents->add($otherRenamedDoc);
$target->documents->first()->hidden(true);
$target->images->add($imagePath);
$second->save($name);
// The first incoming file only matches by content. The second has the first target's exact basename.
$target->documents->first()->rename($source->documents->last()->basename());
$second->save($name);
$target = $wire->pages->getFresh($second->id)->getUnformatted($name);
$same($source->documents->last()->basename(), $target->documents->first()->basename(), 'fixture contains a later exact name and checksum match');

$originalIds = static fn(Pagefiles $files): array => array_values(array_map(static fn(Pagefile $file): string => $file->assetId(), $files->getArray()));
$docIds = $originalIds($target->documents);
$imageId = $target->images->first()->assetId();
$read = static fn(): FlexValue => $wire->pages->getFresh($second->id)->getUnformatted($name);
$before = $read()->rawArray();
$assetCount = static function() use ($wire, $field): int {
	$query = $wire->database->prepare('SELECT COUNT(*) FROM fieldtype_flex_assets WHERE fields_id = ?');
	$query->execute([$field->id]);
	return (int) $query->fetchColumn();
};
$assetDirectories = static fn(): array => glob($wire->config->paths->files . '*', GLOB_ONLYDIR) ?: [];
$beforeCount = $assetCount();
$beforeDirectories = $assetDirectories();

$importer = $wire->wire(new PagesExportImport());
$items = $wire->pages->newPageArray();
$items->add($wire->pages->getFresh($id));
$export = json_decode($importer->exportJSON($items, ['fieldNames' => ['title', $name]]), true, 512, JSON_THROW_ON_ERROR);
$data = json_decode($export['pages'][0]['data'][$name], true, 512, JSON_THROW_ON_ERROR);
$same(hash_file('sha256', $firstDoc), $data['values']['documents']['value'][0]['sha256'], 'native export describes the original by checksum');
$same([true, false], array_column($data['values']['documents']['value'], 'hidden'), 'export distinguishes hidden and visible files');
$same(true, $data['values']['images']['value'][0]['hidden'], 'export preserves hidden images');
$sourceUrl = $data['values']['images']['value'][0]['url'];
$assert(str_ends_with($sourceUrl, '/' . $sourceImage->basename()), 'native export includes the original image URL');
$same('Bildbeschreibung', $data['values']['images']['value'][0]['descriptions'][$language->name], 'native export keeps media descriptions by language name');
$assert(!str_contains($export['pages'][0]['data'][$name], $sourceImage->assetId()), 'native export does not leak a local asset ID');

// Reuse makes the confirmed round trip independent of a public test server.
$host = 'source.example.test';
foreach(['documents', 'images'] as $property) {
	foreach($data['values'][$property]['value'] as &$item) {
		$item['url'] = 'https://' . $host . '/' . rawurlencode($item['name']);
	}
	unset($item);
}
$import = static function(array $data, string $path, bool $commit) use ($assert, $export, $importer, $name): PageArray {
	$export['pages'][0]['path'] = $path;
	$export['pages'][0]['settings']['name'] = basename($path);
	$export['pages'][0]['data'][$name] = json_encode($data, JSON_THROW_ON_ERROR);
	$result = $importer->importJSON(json_encode($export, JSON_THROW_ON_ERROR), ['commit' => $commit]);
	$assert($result instanceof PageArray && $result->count() === 1, 'native Pages importer returns exactly one media result');
	return $result;
};

$previousHosts = $wire->config->fieldtypeFlexPagesImportHosts;
try {
	$wire->config->fieldtypeFlexPagesImportHosts = [];
	$blocked = $import($data, $second->path(), false);
	$assert(str_contains($blocked->warnings('string'), 'documents.1'), 'test import reports the location of an unapproved host');
	$wire->config->fieldtypeFlexPagesImportHosts = [$host];
	$unsafe = $data;
	$unsafe['values']['documents']['value'][0]['url'] = 'http://' . $host . '/document.txt';
	$blocked = $import($unsafe, $second->path(), false);
	$assert(str_contains($blocked->warnings('string'), 'documents.1'), 'an approved host still requires HTTPS');
	$excessive = $data;
	$excessive['values']['documents']['value'] = array_fill(0, 65, $data['values']['documents']['value'][0]);
	$blocked = $import($excessive, $second->path(), false);
	$assert(str_contains($blocked->warnings('string'), 'Too many files'), 'native test import reports the field-wide media limit');
	$newPath = '/flex-transfer-media-' . bin2hex(random_bytes(5)) . '/';
	$preview = $import($data, $newPath, false);
	$same([], $preview->warnings('array'), 'new media preview validates without requesting the unreachable source');
	$same(0, (int) $wire->pages->get($newPath)->id, 'new media preview does not create a Page');
	$same($beforeDirectories, $assetDirectories(), 'new media preview does not create any page files directory');
	$same($beforeCount, $assetCount(), 'new media preview does not register assets');
	$liveFileCalls = [];
	$observe = static function(HookEvent $event) use (&$liveFileCalls): void {
		if($event->object instanceof FlexPagefile || $event->object instanceof FlexPageimage) $liveFileCalls[] = $event->method;
	};
	$filenameHook = $wire->addHookBefore('Pagefile::filename', $observe);
	$urlHook = $wire->addHookBefore('Pagefile::httpUrl', $observe);
	try {
		$same([], $import($data, $second->path(), false)->warnings('array'), 'existing media preview succeeds');
		$same([], $liveFileCalls, 'comparison and preview never ask native files for a live path or URL');
	} finally {
		$wire->removeHook($filenameHook);
		$wire->removeHook($urlHook);
	}
	$same($before, $read()->rawArray(), 'preview does not persist media metadata or replace existing values');

	$same([], $import($data, $second->path(), true)->warnings('array'), 'confirmed media import reuses destination originals');
	$imported = $read();
	$same('Imported title', $imported->heading, 'confirmed media import persists the whole field');
	$same(array_reverse($docIds), $originalIds($imported->documents), 'later exact match keeps its own asset; earlier hash-only match uses the other asset');
	$same('First author', $imported->documents->first()->getFieldValue('credit', false), 'first identical file retains its own custom metadata');
	$same('Second author', $imported->documents->last()->getFieldValue('credit', false), 'second identical file retains its own custom metadata');
	$same('Second description', $imported->documents->last()->rawDescription(), 'ordinary file description survives');
	$same(true, $imported->documents->first()->hidden(), 'import hides a previously visible file');
	$same(false, $imported->documents->last()->hidden(), 'import unhides a previously hidden file');
	$importedImage = $imported->images->first();
	$same(true, $importedImage->hidden(), 'import preserves the hidden image flag');
	$same($imageId, $importedImage->assetId(), 'existing Image retains destination asset identity');
	$same(hash_file('sha256', $imagePath), hash_file('sha256', $importedImage->filename()), 'image bytes agree with the source checksum');
	$same('Bildbeschreibung', $importedImage->rawDescription($language), 'image alternate description persists');
	$same('hero', (string) $importedImage->tags, 'image tags persist');
	$same($sourceImage->focus(), $importedImage->focus(), 'image focus values persist');
	$same('Fotografin', $importedImage->getFieldValue('credit', false)->getLanguageValue($language), 'image custom language value persists');
	$asset = $type->media()->asset($imageId);
	$same([(int) $second->id, (int) $field->id, 'images'], [(int) $asset['pages_id'], (int) $asset['fields_id'], $asset['address']], 'file remains owned by the destination page, field and property');
	$same($beforeCount, $assetCount(), 'confirmed reuse does not create asset records');
	$expected = $imported->rawArray();
	$repeat = $import($data, $second->path(), false);
	$same([], $repeat->warnings('array'), 'unchanged approved media descriptors validate');
	$assert(!in_array($name, $repeat->first()->get('_importChanges') ?: [], true), 'unchanged target media are not reported as edited');
	$same([], $import($data, $second->path(), true)->warnings('array'), 'confirmed media reimport succeeds');
	$same($expected, $read()->rawArray(), 'confirmed reimport is idempotent');

	foreach([null, 'false'] as $hidden) {
		$bad = $data;
		if($hidden === null) unset($bad['values']['images']['value'][0]['hidden']);
		else $bad['values']['images']['value'][0]['hidden'] = $hidden;
		$rejected = $import($bad, $second->path(), true);
		$assert(str_contains($rejected->warnings('string'), 'images.1'), 'missing or non-boolean hidden flag is rejected');
		$same($expected, $read()->rawArray(), 'invalid visibility leaves existing media unchanged');
	}

	$bad = $data;
	$bad['values']['heading']['value'] = 'Rejected change';
	$bad['values']['images']['value'][0]['sha256'] = 'invalid';
	$rejected = $import($bad, $second->path(), true);
	$assert(str_contains($rejected->warnings('string'), 'images.1'), 'invalid original descriptor is mentioned in the native report');
	$same($expected, $read()->rawArray(), 'invalid image leaves the entire existing field unchanged');

	$missingSource = $data;
	$missingSource['values']['heading']['value'] = 'Rejected change';
	$missingSource['values']['images']['value'][0]['sha256'] = str_repeat('0', 64);
	$failedDownload = $import($missingSource, $second->path(), true);
	$assert(str_contains($failedDownload->warnings('string'), 'images.1'), 'unreachable approved source is reported at its property');
	$same($expected, $read()->rawArray(), 'download failure leaves the entire existing field unchanged');
	$same($beforeCount, $assetCount(), 'failed import leaves no new asset records');
	$same($beforeDirectories, $assetDirectories(), 'preview, reuse and failure add no page files directories');

	$missingOriginal = $read()->images->first()->filename();
	$assert(unlink($missingOriginal), 'target fixture has an unavailable registered original');
	$same([], $import($data, $second->path(), false)->warnings('array'), 'a missing target original does not prevent test import');
	$assert(!is_file($missingOriginal), 'preview does not restore an unavailable target original');
	$emptyImages = $data;
	$emptyImages['values']['images']['value'] = [];
	$same([], $import($emptyImages, $second->path(), true)->warnings('array'), 'confirmed import can replace a collection with an unavailable target original');
	$same(0, $read()->images->count(), 'missing target original was removed from the collection');

	// Custom layouts may not be resolvable read-only. The module must not call the path hook to find out.
	$probePage = $wire->pages->getFresh($second->id);
	$pathCalls = 0;
	$pathHook = $wire->addHookBefore('PagefilesManager::path', static function() use (&$pathCalls): void { ++$pathCalls; });
	try {
		$options = ['caller' => $importer, 'importType' => 'update', 'commit' => false];
		$type->exportValue($probePage, $field, $target, $options);
		$type->importValue($probePage, $field, json_encode($data, JSON_THROW_ON_ERROR), $options);
		$same(0, $pathCalls, 'comparison and preview also leave custom PagefilesManager paths alone');
	} finally {
		$wire->removeHook($pathHook);
	}
} finally {
	$wire->config->fieldtypeFlexPagesImportHosts = $previousHosts;
}
