<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) { http_response_code(404); exit; }

$settings = ['type' => 'image', 'extensions' => 'svg', 'okExtensions' => ['svg']];
$f = $createField('flex_svg', ['art' => $settings, 'other' => $settings]);
$fixture = $trackFile(dirname(__DIR__, 2) . '/.dev/flex-sample.svg');
$bytes = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="24"><rect width="32" height="24" fill="green"/></svg>';
file_put_contents($fixture, $bytes);
$load = static function() use ($wire, $id, $f) {
	$page = $wire->pages->getFresh($id); $page->of(false);
	$value = $page->getUnformatted($f->name);
	$input = $value->definitions()->getInputfields($value, $f->name . '__', '', $value, null, $f->name)->getChildByName($f->name . '__art');
	return [$page, $value, $input];
};
[$page, $value, $input] = $load();
$throws(fn() => $value->art->add($fixture), 'raw path remains subject to ordinary image admission', WireException::class, 'Invalid image file');

// Start at the native post-upload file handler, after WireUpload has received the temp file.
$assert(isset($wire->fieldtypes->FieldtypeFile->getValidFileExtensions($input)['whitelist']['svg']), 'Core explicitly allows SVG for this input');
$input->value->draft(bin2hex(random_bytes(16)));
$input->destinationPath = dirname($fixture) . '/';
$input->flexUploadId = $asset = bin2hex(random_bytes(16));
$validated = null;
$hook = $input->addHookAfter('fileAdded', static function(HookEvent $event) use (&$validated) { $validated = $event->arguments(0); });
try { $file = $input->processInputAddFile(basename($fixture)); } finally { $input->removeHook($hook); }
$assert($file instanceof FlexPageimage && $validated === $file, 'native fileAdded returned successfully for this actual SVG');
$same('uploading', $type->media()->asset($asset)['state'], 'native fileAdded has not yet been published');
$throws(fn() => $input->value->clone($file), 'incomplete upload cannot be duplicated', WireException::class, 'Invalid image file');
$type->media()->finishUpload($file);
$draft = $input->value->draft();
$input->value->draft(bin2hex(random_bytes(16)));
$throws(fn() => $input->value->clone($file), 'another draft cannot reuse the staged upload', WireException::class, 'Invalid image file');
$input->value->draft($draft);
$draftCopy = $input->value->clone($file);
$assert($draftCopy->assetId() !== $asset && $draftCopy->basename() !== $file->basename(), 'same-draft Duplicate after native SVG acceptance creates an independent copy');
$input->value->remove($draftCopy);
$value->set('art', $input->value->rawArray());
$page->save($f->name);
[$page, $value, $input] = $load();
$bareName = 'reserved-only.svg';
$bareId = bin2hex(random_bytes(16));
$type->media()->reserve($value->other, $bareId, $bareName);
file_put_contents($trackFile($page->filesManager()->path() . $bareName), $bytes);
$bare = new FlexImages($page, $f, 'other', $value->other->definition(), [
	'_flex' => FlexStorage::IMAGES_FORMAT, 'items' => [['id' => $bareId, 'basename' => $bareName]],
]);
$throws(fn() => $bare->clone($bare->first()), 'a matching staged reservation without accepted provenance is not enough', WireException::class, 'Invalid image file');
$file = $value->art->first();
$oldPath = $file->filename();
$same([$asset, $bytes], [$file->assetId(), file_get_contents($oldPath)], 'read back the accepted original before editing');
$throws(fn() => $value->other->clone($file), 'different property is an import, not an internal duplicate', WireException::class, 'Invalid image file');
$throws(fn() => $value->art->add($oldPath), 'even the registered pathname is not a trusted file identity', WireException::class, 'Invalid image file');

// Exercise the same native form controls as the editor, not private rename/clone helpers.
$submit = static function($input, string $control, string $setting) use ($f, $wire) {
	$key = $input->name . '_' . $input->value->first()->hash;
	$post = [
		FlexPath::controlName($f->name, 'art', 'present') => 1,
		'sort_' . $key => 0, $control . '_' . $key => $setting,
	];
	$input->processInput($wire->wire(new WireInputData($post)));
};
$submit($input, 'rename', 'field-illustration');
$same([], $input->getErrors(), 'native rename form accepts the registered SVG');
$same('field-illustration.svg', $input->value->first()->basename(), 'SVG rename stages the requested name');
$assert(is_file($oldPath), 'unsaved SVG rename keeps the saved original');
$value->set('art', $input->value->rawArray());
$page->save($f->name);
[$page, $value, $input] = $load();
$file = $value->art->first();
$renamed = $file->filename();
$same([$asset, 'field-illustration.svg', $bytes], [$file->assetId(), $file->basename(), file_get_contents($renamed)], 'independent read after rename preserves ID and bytes');
$assert(!is_file($oldPath), 'the former SVG basename is released after commit');
$submit($input, 'act', 'dup');
$same([], $input->getErrors(), 'native Duplicate form accepts the registered SVG');
$same(2, count($input->value), 'exactly one SVG duplicate was added');
$copyId = $input->value->last()->assetId();
$value->set('art', $input->value->rawArray());
$page->save($f->name);
[$page, $value] = $load();
[$first, $duplicate] = array_values($value->art->getArray());
$assert($first->assetId() === $asset && $duplicate->assetId() === $copyId && $copyId !== $asset, 'independent read after duplication retains two distinct asset IDs');
$assert($duplicate->filename() !== $renamed && $first->filename() === $renamed && fileinode($renamed) !== fileinode($duplicate->filename()), 'SVG duplicate has its own physical file');
foreach([$first, $duplicate] as $item) {
	$owner = $type->media()->assetByName($page, $item->basename());
	$same([$item->assetId(), (int) $page->id, (int) $f->id, 'art', 'committed', $bytes],
		[$owner['asset_id'], (int) $owner['pages_id'], (int) $owner['fields_id'], $owner['address'], $owner['state'], file_get_contents($item->filename())],
		'registered original and duplicate retain their own matching owner and bytes');
}

// The same logical original may be renamed again before save; it must not claim another asset's bytes.
$first->rename('svg-intermediate.svg');
$first->rename('svg-final.svg');
$page->save($f->name);
[, $value] = $load();
$same([$asset, 'svg-final.svg', $bytes, $copyId], [$value->art->first()->assetId(), $value->art->first()->basename(), file_get_contents($value->art->first()->filename()), $value->art->last()->assetId()], 'chained staged rename stays attached to the original and does not change the duplicate');
