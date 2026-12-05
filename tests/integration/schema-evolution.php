<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) {
	http_response_code(404);
	exit;
}

$renamed = clone $field;
$renamed->flexDefinition = json_encode([
	'new_name' => [
		'type'        => 'text',
		'renamedFrom' => 'old_name',
	],
]);
$renamedValue = $type->sanitizeValue($page, $renamed, [
	'old_name' => 'Preserved',
	'removed'  => 'Obsolete',
]);
$same(['removed' => 'Obsolete', 'new_name' => 'Preserved'], $renamedValue->rawArray(), 'rename and permanent unknown preservation');
$throws(fn() => $type->sanitizeValue($page, $renamed, [
	'old_name' => 'Old',
	'new_name' => 'New',
]), 'rename collision prevents data loss');
$renamed->flexPrune = 0;
$same('Keep', $type->sanitizeValue($page, $renamed, ['removed' => 'Keep'])->rawArray()['removed'], 'dynamic-schema preservation mode');

if($type->storage()->isPostgreSQL()) {
	$definition = static function(string $kind): array {
		return [
			'value' => ['type' => $kind],
			'legacy' => ['type' => $kind],
			'special' => ['type' => $kind],
			'overflow' => ['type' => $kind],
			'blocks' => ['type' => 'rows', 'types' => ['item' => ['children' => ['value' => ['type' => $kind]]]]],
		];
	};
	$changed = $createField('flex_numeric_evolution', $definition('text'));
	$name = $changed->name;
	$page->$name = ['value' => 'unknown', 'legacy' => '4.25', 'special' => 'NaN', 'overflow' => '1e100'];
	$page->$name->blocks->addRow('item', ['value' => 'unknown']);
	$assert($page->save($name), 'save old text values through the normal page API');

	$new = $definition('integer');
	$new['legacy']['type'] = 'float';
	$changed->flexDefinition = json_encode($new, JSON_THROW_ON_ERROR);
	$assert($changed->save(), 'change Flex definitions without rewriting old pages');
	$second->$name = ['value' => 42, 'legacy' => 0.5, 'special' => 3, 'overflow' => 7];
	$second->$name->blocks->addRow('item', ['value' => 42]);
	$assert($second->save($name), 'save new numeric values through the normal page API');

	$find = static fn(string $selector) => $wire->pages->findIDs("id=$ids, $selector", ['cache' => false]);
	$same([$second->id], $find("$name.value>0"), 'stale nonnumeric text does not abort a numeric selector');
	$same([], $find("$name.value=0"), 'stale nonnumeric text is not treated as zero');
	$same([$second->id], $find("$name.blocks.item.value>0"), 'same conversion for typed row selectors');
	$same([$page->id, $second->id], $find("sort=$name.value"), 'numeric sort tolerates stale nonnumeric text');
	$same([$page->id], $find("$name.legacy>4"), 'numeric text still matches after switching to float');
	$same([$second->id], $find("$name.special>0"), 'NaN text is not interpreted as a number');
	$same([$second->id], $find("$name.overflow>0"), 'numeric text outside the supported precision is ignored');
	$same('unknown', $type->storage()->persisted($page, $changed)['value'], 'selector leaves stored text unchanged');

	$referenceDefinition = static function(array $link): array {
		return [
			'link' => $link,
			'overflow' => $link,
			'blocks' => ['type' => 'rows', 'types' => ['item' => ['children' => ['link' => $link]]]],
		];
	};
	$reference = $createField('flex_reference_evolution', $referenceDefinition(['type' => 'text']));
	$refName = $reference->name;
	$page->$refName = ['link' => 'unknown', 'overflow' => '9223372036854775808'];
	$page->$refName->blocks->addRow('item', ['link' => 'unknown']);
	$assert($page->save($refName), 'save old text where single references will be used');
	$reference->flexDefinition = json_encode($referenceDefinition(['type' => 'page', 'derefAsPage' => 1]), JSON_THROW_ON_ERROR);
	$assert($reference->save(), 'switch the property to a single Page reference without rewriting old pages');
	$second->$refName = ['link' => $page->id, 'overflow' => $page->id];
	$second->$refName->blocks->addRow('item', ['link' => $page->id]);
	$assert($second->save($refName), 'save valid single references through the normal page API');

	$same([$second->id], $find("$refName.link=$page->id"), 'a stale non-ID does not abort direct reference lookup');
	$title = $wire->sanitizer->selectorValue($page->title);
	$same([$second->id], $find("$refName.link.title=$title"), 'a stale non-ID does not abort reference traversal');
	$same([$second->id], $find("$refName.blocks.item.link=$page->id"), 'a stale non-ID in a row does not abort reference lookup');
	$same([$second->id], $find("$refName.overflow=$page->id"), 'an out-of-range bigint does not abort reference lookup');
	$same([], $find("$refName.link=0"), 'stale non-ID text is not converted to zero');
	$same([$page->id, $second->id], $find("sort=$refName.link"), 'reference sorting tolerates stale non-ID text');
	$same('unknown', $type->storage()->persisted($page, $reference)['link'], 'reference lookup leaves stored text unchanged');
}

echo "\n$passed assertions passed on ProcessWire {$wire->config->version}, PHP " . PHP_VERSION . ".\n";
