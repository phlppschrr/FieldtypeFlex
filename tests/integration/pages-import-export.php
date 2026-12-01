<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) { http_response_code(404); exit; }

$newReference = static function(string $name) use ($wire, $template, $page, &$pages): Page {
	$reference = $wire->pages->newPage(['template' => $template, 'parent' => $page, 'name' => $name, 'title' => $name]);
	$reference->save();
	$pages[] = $reference;
	return $reference;
};
$sourceReference = $newReference('first-reference');
$anotherReference = $newReference('second-reference');
$referencePath = $sourceReference->path();
$languageName = 'flex-transfer-' . bin2hex(random_bytes(5));
$sourceLanguage = $wire->languages->add($languageName);
$assert($sourceLanguage instanceof Language && $sourceLanguage->id > 0, 'test source language exists');
$pages[] = $sourceLanguage;
$field = $createField('flex_pages_transfer', [
	'code' => ['type' => 'text'],
	'amount' => ['type' => 'integer', 'zeroNotEmpty' => 1],
	'enabled' => ['type' => 'checkbox'],
	'choice' => ['type' => 'select', 'options' => ['a' => 'First', 'Group' => ['b' => 'Second']]],
	'choices' => ['type' => 'asmSelect', 'options' => ['a' => 'First', 'b' => 'Second']],
	'emptyText' => ['type' => 'text'],
	'publication' => ['type' => 'datetime'],
	'body' => ['type' => 'textarea', 'contentType' => FieldtypeTextarea::contentTypeHTML],
	'object' => ['type' => 'object', 'children' => [
		'localized' => ['type' => 'text', 'useLanguages' => true],
		'reference' => ['type' => 'page', 'derefAsPage' => 2, 'parent_id' => $page->id],
		'references' => ['type' => 'page', 'inputfield' => 'InputfieldAsmSelect', 'parent_id' => $page->id],
	]],
	'blocks' => ['type' => 'rows', 'types' => [
		'card' => ['children' => [
			'heading' => ['type' => 'text'],
			'notes' => ['type' => 'rows', 'types' => ['note' => ['children' => ['text' => ['type' => 'text']]]]],
		]],
		'banner' => ['children' => ['heading' => ['type' => 'text']]],
	]],
	'prices' => ['type' => 'table', 'editableHeaders' => true, 'rowLabels' => true, 'columns' => [
		'price' => ['type' => 'float'],
	]],
	'emptyRows' => ['type' => 'rows', 'types' => ['row' => ['children' => ['text' => ['type' => 'text']]]]],
]);
$name = $field->name;
$source = $type->getBlankValue($page, $field);
$source->code = '001';
$source->amount = 0;
$source->enabled = 1;
$source->choice = 'b';
$source->choices = ['b', 'a'];
$source->emptyText = '';
$source->publication = '2026-10-17';
$source->body = '<p>Source <strong>markup</strong></p>';
$source->object->localized = [$defaultLanguage->name => 'Default text', $languageName => 'Übersetzung'];
$source->object->reference = $sourceReference;
$source->object->references = [$anotherReference, $sourceReference];
$card = $source->blocks->addRow('card', ['heading' => 'Hidden card']);
$card->setHidden(true);
$note = $card->notes->addRow('note', ['text' => 'Nested note']);
$banner = $source->blocks->addRow('banner', ['heading' => 'Visible banner']);
$price = $source->prices->rows->addRow('row', ['row_label' => 'Consulting', 'price' => 31.5]);
$source->prices->headers->price = 'Cost';
$page->set($name, $source);
$page->save($name);

$second->set($name, ['code' => 'Target before import', 'retained' => 'Local unknown value']);
$discarded = $second->getUnformatted($name)->emptyRows->addRow('row', ['text' => 'Explicitly removed']);
$second->save($name);

$importer = $wire->wire(new PagesExportImport());
$export = static function() use ($wire, $id, $importer, $name): array {
	$items = $wire->pages->newPageArray();
	$items->add($wire->pages->getFresh($id));
	return json_decode($importer->exportJSON($items, ['fieldNames' => ['title', $name]]), true, 512, JSON_THROW_ON_ERROR);
};
$import = static function(array $export, string $targetPath, array $options = []) use ($importer, $assert): PageArray {
	$export['pages'][0]['path'] = $targetPath;
	$export['pages'][0]['settings']['name'] = basename($targetPath);
	$imported = $importer->importJSON(json_encode($export, JSON_THROW_ON_ERROR), $options);
	$assert($imported instanceof PageArray && $imported->count() === 1, 'native Pages importer returns exactly one result');
	return $imported;
};
$targetPath = $second->path();
$sourceData = $export();
$payload = $sourceData['pages'][0]['data'][$name] ?? null;
$assert(is_string($payload), 'native Pages export contains a strict-comparison JSON string for Flex');
$assert(str_contains($payload, json_encode($languageName)), 'native Pages export represents the alternate language by name');
$assert(str_contains(str_replace('\\/', '/', $payload), $referencePath), 'native Pages export represents the reference by path');
$assert(!str_contains($payload, json_encode((string) $sourceLanguage->id)), 'alternate language ID is absent from portable keys');
$same([], $importer->warnings('array'), 'source export produces no warnings');

// Recreate the same path under a different local ID, as on a separate installation.
$sourceReference->name = 'retired-reference';
$sourceReference->save();
$targetReference = $newReference('first-reference');
$assert((int) $targetReference->id !== (int) $sourceReference->id, 'target reference has a different local ID');
$same($referencePath, $targetReference->path(), 'replacement reference uses the exact source path');
$sourceLanguage->name = $languageName . '-retired';
$wire->languages->save($sourceLanguage);
$wire->languages->reloadLanguages();
$language = $wire->languages->add($languageName);
$assert($language instanceof Language && $language->id > 0, 'test destination language exists');
$pages[] = $language;
$assert((int) $sourceLanguage->id !== (int) $language->id, 'target language has a different local ID');

$read = static fn(int $ownerId): FlexValue => $wire->pages->getFresh($ownerId)->getUnformatted($name);
$assetCount = static function() use ($wire, $field): int {
	$query = $wire->database->prepare('SELECT COUNT(*) FROM fieldtype_flex_assets WHERE fields_id = ?');
	$query->execute([$field->id]);
	return (int) $query->fetchColumn();
};
$initial = $read($second->id)->rawArray();
$initialAssets = $assetCount();
$preview = $import($sourceData, $targetPath, ['commit' => false]);
$same([], $preview->warnings('array'), 'test import of an existing page reports no validation issues');
$assert(in_array($name, $preview->first()->get('_importChanges'), true), 'test import shows the changed Flex field');
$same($initial, $read($second->id)->rawArray(), 'test import leaves existing Flex storage untouched');

$newPath = '/flex-transfer-' . bin2hex(random_bytes(5)) . '/';
$preview = $import($sourceData, $newPath, ['commit' => false]);
$same([], $preview->warnings('array'), 'test import can validate a new page without an ID');
$same(0, (int) $wire->pages->get($newPath)->id, 'test import leaves a new page uncreated');
$same($initialAssets, $assetCount(), 'previews do not add Flex asset records');

$skipped = $import($sourceData, $targetPath, ['fieldNames' => ['title'], 'changeName' => false]);
$same([], $skipped->warnings('array'), 'native field exclusion reports no validation issues');
$same($initial, $read($second->id)->rawArray(), 'native field exclusion leaves the Flex field untouched');

$updated = $import($sourceData, $targetPath);
$same([], $updated->warnings('array'), 'confirmed update reports no validation issues');
$checkValue = static function(FlexValue $value) use ($same, $card, $note, $banner, $price, $language, $defaultLanguage, $targetReference, $anotherReference): void {
	$same('001', $value->code, 'numeric-looking text round trips exactly');
	$same(0, $value->amount, 'integer zero survives');
	$same(1, (int) $value->enabled, 'checked checkbox survives');
	$same('b', $value->choice, 'single choice in a native optgroup survives');
	$same(['b', 'a'], $value->choices, 'multiple choices retain order');
	$same('', $value->emptyText, 'empty text survives');
	$same('2026-10-17', $value->rawArray()['publication'], 'date retains its unformatted value');
	$same('<p>Source <strong>markup</strong></p>', $value->body, 'HTML remains unformatted');
	$same('Default text', $value->object->localized->getLanguageValue($defaultLanguage), 'default language is resolved by name');
	$same('Übersetzung', $value->object->localized->getLanguageValue($language), 'alternate language is resolved by name');
	$same((int) $targetReference->id, (int) $value->object->reference->id, 'single Page reference uses the destination ID');
	$same([(int) $anotherReference->id, (int) $targetReference->id], array_map('intval', $value->object->references->explode('id')), 'multiple Page references retain order and use local IDs');
	$same([$card->rowId(), $banner->rowId()], array_column($value->blocks->rawArray()['items'], 'id'), 'Rows retain order and stable identity');
	$same(true, $value->blocks->first()->isHidden(), 'hidden Row remains hidden');
	$same('Nested note', $value->blocks->first()->notes->getById($note->rowId())->text, 'nested Row retains identity and content');
	$same('Cost', $value->prices->headers->price, 'Table header survives');
	$same($price->rowId(), $value->prices->rows->first()->rowId(), 'Table row retains identity');
	$same('Consulting', $value->prices->rows->first()->row_label, 'Table row label survives');
	$same(31.5, $value->prices->rows->first()->price, 'Table numeric cell survives');
	$same(0, $value->emptyRows->count(), 'explicitly empty collection replaces existing membership');
};
$target = $read($second->id);
$checkValue($target);
$same('Local unknown value', $target->rawArray()['retained'], 'updates preserve the target’s retained data');
$same(null, $target->emptyRows->getById($discarded->rowId()), 'obsolete Row no longer belongs to the collection');
$saved = $target->rawArray();
$same([], $import($sourceData, $targetPath)->warnings('array'), 'reimport reports no warnings');
$same($saved, $read($second->id)->rawArray(), 'reimport is idempotent including nested IDs and local retained data');

$created = $import($sourceData, $newPath);
$createdPage = $created->first();
$pages[] = $createdPage;
$assert($createdPage->id > 0, 'native confirmed import creates the destination page');
$same([], $created->warnings('array'), 'confirmed creation reports no validation issues');
$checkValue($read($createdPage->id));

// Change persisted data behind a Page already cached by the native importer.
$cached = $wire->pages->get($newPath);
$cachedItems = $wire->pages->newPageArray();
$cachedItems->add($cached);
$cachedSource = json_decode($importer->exportJSON($cachedItems, ['fieldNames' => ['title', $name]]), true, 512, JSON_THROW_ON_ERROR);
$current = $type->storage()->persisted($cached, $field);
$current['code'] = 'Newer persisted text';
$table = $wire->database->escapeTable($field->table);
$change = $wire->database->prepare("UPDATE `$table` SET data = ? WHERE pages_id = ?");
$change->execute([FlexStorage::encode($current), $cached->id]);
$same('001', $cached->getUnformatted($name)->code, 'native Page instance still has the old cached text');
$same([], $import($cachedSource, $newPath)->warnings('array'), 'import can replace a newer persisted value behind a cached Page');
$same('001', $read($createdPage->id)->code, 'native equality check compares the actual persisted Flex value');

$concurrent = $type->storage()->persisted($createdPage, $field);
$concurrent['code'] = 'Concurrent update';
$conflict = $cachedSource;
$conflict['pages'][0]['data'][$name] = str_replace('"001"', '"Conflicting import"', $cachedSource['pages'][0]['data'][$name]);
$hook = $wire->addHookBefore('FieldtypeFlex::savePageField', static function(HookEvent $event) use ($createdPage, $name, $change, $concurrent): void {
	if($event->arguments(0)->id === $createdPage->id && $event->arguments(1)->name === $name) {
		$change->execute([FlexStorage::encode($concurrent), $createdPage->id]);
	}
});
try {
	$saveFailure = $import($conflict, $newPath);
	$assert(str_contains($saveFailure->warnings('string'), 'changed before the save completed'), 'native report includes a concurrent field save failure');
	$same('Concurrent update', $read($createdPage->id)->code, 'a concurrent field save preserves the newer value');
} finally {
	$wire->removeHook($hook);
}

// Rewrite only one text value. Loose array equality treats these strings as equal.
$sourceData['pages'][0]['data'][$name] = str_replace('"001"', '"1"', $payload);
$import($sourceData, $targetPath);
$same('1', $read($second->id)->code, 'native update does not confuse distinct numeric-looking strings');
$beforeInvalid = $read($second->id)->rawArray();

$badLanguage = $sourceData;
$badLanguage['pages'][0]['data'][$name] = str_replace(json_encode($languageName), '"missing-language"', $payload);
$languageFailure = $import($badLanguage, $targetPath);
$assert(str_contains($languageFailure->warnings('string'), 'missing-language'), 'unknown language is visible in the native report');
$same($beforeInvalid, $read($second->id)->rawArray(), 'unknown language preserves the entire existing field');

$badType = $sourceData;
$badType['pages'][0]['data'][$name] = str_replace('"card"', '"missing_card"', $payload);
$typeFailure = $import($badType, $targetPath, ['commit' => false]);
$assert(str_contains($typeFailure->warnings('string'), 'blocks'), 'invalid Row type is visible in the native preview');
$same($beforeInvalid, $read($second->id)->rawArray(), 'invalid Row type preview leaves storage intact');

$targetReference->name = 'moved-reference';
$targetReference->save();
$referenceFailure = $import($sourceData, $targetPath);
$assert(str_contains($referenceFailure->warnings('string'), $referencePath), 'missing reference path is visible in the native report');
$same($beforeInvalid, $read($second->id)->rawArray(), 'missing reference preserves the entire existing field');
$targetReference->name = 'first-reference';
$targetReference->save();
$same([], $import($sourceData, $targetPath)->warnings('array'), 'repeat import succeeds after restoring the reference path');

$badReference = $sourceData;
$badReference['pages'][0]['data'][$name] = str_replace($referencePath, $targetPath, $badReference['pages'][0]['data'][$name]);
$ruleFailure = $import($badReference, $targetPath);
$assert(str_contains($ruleFailure->warnings('string'), $targetPath), 'reference outside the allowed parent is reported');
$same($beforeInvalid, $read($second->id)->rawArray(), 'invalid target reference preserves the entire existing field');

$local = $wire->pages->getFresh($second->id);
$local->of(false);
$local->get($name)->emptyRows->addRow('row', ['text' => 'Existing row', 'retained' => 'Unknown nested value']);
$local->save($name);
$localValue = $read($second->id)->rawArray();
$same('Unknown nested value', $localValue['emptyRows']['items'][0]['values']['retained'] ?? null, 'target fixture has a persisted Row with retained data');
$wire->pages->uncache((int) $second->id);
$lossFailure = $import($sourceData, $targetPath);
$lossNotice = $lossFailure->warnings('string');
$assert(str_contains($lossNotice, 'emptyRows'), 'deleting a Row with retained data is reported: ' . $lossNotice);
$same($localValue, $read($second->id)->rawArray(), 'rejected Row removal preserves the entire existing field');
