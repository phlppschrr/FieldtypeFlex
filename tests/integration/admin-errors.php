<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) {
	http_response_code(404);
	exit;
}

$selectorErrorField = clone $field;
$selectorErrorField->name = 'flex_native_selector_error';
$selectorErrorField->flexDefinition = json_encode([
	'category' => [
		'type'              => 'page',
		'inputfield'        => 'InputfieldSelect',
		'derefAsPage'       => 2,
		'findPagesSelector' => 'flex_probe_unknown_property=1',
	],
]);
$selectorPage = $wire->pages->newNullPage();
$selectorInput = $wire->modules->get('InputfieldFlex');
$selectorInput->name = $selectorErrorField->name;
$selectorInput->hasPage = $selectorPage;
$selectorInput->hasField = $selectorErrorField;
$selectorInput->value = $type->getBlankValue($selectorPage, $selectorErrorField);
$previousProcess = $wire->process;
try {
	$wire->set('process', 'ProcessPageEdit');
	$selectorInput->renderReady();
	$selectorHtml = $selectorInput->render();
	$assert(str_contains($selectorHtml, 'Editing is disabled'), 'native Page selector configuration error shows a locked field instead of failing the editor');
	$same(1, count($selectorInput->getErrors()), 'preloading and rendering report one native configuration error');
	$selectorInput->renderValue();
	$same(1, count($selectorInput->getErrors()), 'read-only rendering does not repeat the same configuration error');
} finally {
	$wire->set('process', $previousProcess);
}
$notice = ['children' => ['caption' => ['type' => 'text'], 'file' => ['type' => 'file', 'extensions' => 'txt']]];
$collection = ['type' => 'rows', 'rowCollapse' => 3, 'types' => [
	'text' => ['children' => ['caption' => ['type' => 'text']]],
	'notice' => $notice,
]];
$retiredSchema = ['blocks' => $collection];
$retiredSchema['blocks']['types']['text']['children']['children'] = $collection;
$retiredField = $createField('flex_retired_row_editor', $retiredSchema);
$retiredName = $retiredField->name;
$owner = $wire->pages->getFresh($id);
$owner->of(false);
$initial = $owner->getUnformatted($retiredName);
$first = $initial->blocks->addRow('text', ['caption' => 'Editable']);
$nested = $first->children->addRow('notice', ['caption' => 'Retained nested row']);
$retired = $initial->blocks->addRow('notice', ['caption' => 'Retained root row']);
$retired->setHidden(true);
$last = $initial->blocks->addRow('text', ['caption' => 'Last']);
$upload = $trackFile(sys_get_temp_dir() . '/flex-editor-' . bin2hex(random_bytes(8)) . '.txt');
file_put_contents($upload, 'Keep retired row bytes');
$retired->file->add($upload);
$owner->save($retiredName);
$asset = $retired->file->first();
$retiredAssetId = $asset->assetId();
$retiredFile = $asset->filename();
$before = $type->storage()->document($owner, $retiredField);
$originalRetiredSchema = $retiredSchema;
unset($retiredSchema['blocks']['types']['notice'], $retiredSchema['blocks']['types']['text']['children']['children']['types']['notice']);
$retiredField->flexDefinition = json_encode($retiredSchema);
$retiredField->save();
$throws(fn() => $wire->pages->getFresh($id)->getUnformatted($retiredName), 'outside PageEdit a removed type is still a schema error', FlexDefinitionException::class);

try {
	$wire->set('process', 'ProcessPageEdit');
	$owner = $wire->pages->getFresh($id);
	$owner->of(false);
	$editor = $retiredField->getInputfield($owner);
	$editor->value = $owner->getUnformatted($retiredName);
	$html = $editor->render();
	$same([], $editor->getErrors(), 'removed row types no longer lock the editor');
	$assert(str_contains($html, 'Editable') && !str_contains($html, $retired->rowId()) && !str_contains($html, $nested->rowId()), 'editor renders defined rows and skips unavailable rows');
	$warning = (string) $editor->warnings()->last();
	$assert(str_contains($warning, 'blocks.notice') && str_contains($warning, 'blocks.text.children.notice'), 'native warning identifies both paths');
	$dom = new \DOMDocument();
	$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
	$post = [];
	foreach((new \DOMXPath($dom))->query('//input[@name]') as $input) {
		$post[$input->getAttribute('name')] = $input->getAttribute('value');
	}
	$post[FlexPath::inputPrefix($retiredName, $first->address()) . 'caption'] = 'Changed in editor';
	$editor->processInput($wire->wire(new WireInputData($post)));
	$same([], $editor->getErrors(), 'ordinary editor submission validates with unavailable rows');
	$owner->set($retiredName, $editor->value);
	$owner->save($retiredName);
	$after = $type->storage()->document($owner, $retiredField);
	$same('Changed in editor', $after->blocks->items[0]->values->caption, 'editor saves a defined row');
	$same([$first->rowId(), $retired->rowId(), $last->rowId()], array_column($after->blocks->items, 'id'), 'save retains all row IDs and stored order');
	$same(json_encode($before->blocks->items[1]), json_encode($after->blocks->items[1]), 'save preserves exact unavailable root row including media and visibility');
	$same(json_encode($before->blocks->items[0]->values->children), json_encode($after->blocks->items[0]->values->children), 'save preserves exact unavailable nested row');
	$same('committed', $type->media()->asset($retiredAssetId, true)['state'], 'retained row still owns its media');
	$same('Keep retired row bytes', file_get_contents($retiredFile), 'retained row media bytes survive');
	$assert($wire->pages->count("id=$id, $retiredName.blocks.text.caption=Changed in editor, include=all") === 1, 'edited rows update their selector projection');

	$hiddenDraft = $type->admin()->open($wire->pages->getFresh($id)->getUnformatted($retiredName), $retiredName);
	$retiredField->flexDefinition = json_encode($originalRetiredSchema);
	$retiredField->save();
} finally {
	$wire->set('process', $previousProcess);
}

// Central recovery must not turn operational failures or unrelated bugs into definitions.
foreach([new \PDOException('Database unavailable'), new WirePermissionException('Permission denied'), new \TypeError('Unrelated input bug')] as $failure) {
	$operationalInput = $field->getInputfield($page);
	$operationalInput->value = $page->getUnformatted($field->name);
	$operationalInput->inputs()->addHookBefore('render', static function() use ($failure): void {
		throw $failure;
	});
	$previousProcess = $wire->process;
	try {
		$wire->set('process', 'ProcessPageEdit');
		$throws(fn() => $operationalInput->render(), 'editor recovery propagates ' . get_class($failure), get_class($failure), $failure->getMessage());
		$same([], $operationalInput->getErrors(), 'operational failures are not reported as definition errors');
	} finally {
		$wire->set('process', $previousProcess);
	}
}
$configErrorField = clone $field;
$configErrorField->name = 'flex_config_error_overview';
$configErrorField->flexDefinition = '{';
$configInputs = $type->getConfigInputfields($configErrorField);
$configPreview = $configInputs->getChildByName('flexDefinitionStatus');
$assert($configPreview instanceof InputfieldMarkup && str_contains($configPreview->value, 'Technical cause') &&
	str_contains($configPreview->value, 'JsonException'), 'field configuration shows the technical cause behind a definition error');

$validConfig = $type->getConfigInputfields($field);
$assert($validConfig->getChildByName('flexSource') instanceof InputfieldFieldset, 'definition settings use a native fieldset');
$same(Inputfield::collapsedBlank, $validConfig->getChildByName('flexDefinition')->collapsed, 'inline JSON uses native blank collapse behavior');
$same(Inputfield::collapsedYes, $validConfig->getChildByName('flexPhpDoc')->collapsed, 'PHPDoc is optional and collapsed');
$assert(!str_contains($validConfig->render(), 'FieldtypeFlex-example'), 'field settings render without embedded example source');
$assert(!str_contains($validConfig->getChildByName('flexDefinitionStatus')->value, 'flex-fields/flex_test.php'), 'inline definitions do not list unused automatic search paths');

$pageSelectorSchema = [
	'items' => [
		'type'       => 'rows',
		'types'      => [
			'item' => [
				'label'    => 'Item',
				'children' => [
					'target' => [
						'type'           => 'page',
						'inputfield'     => 'InputfieldSelect',
						'derefAsPage'    => 2,
						'parent_id'      => 1,
						'labelFieldName' => 'title',
					],
				],
			],
		],
	],
];
$repeatableSelectorField = $createField('flex_repeatable_native_selector_error', $pageSelectorSchema);
$repeatableSelectorPageId = $second->id;
$repeatableSelectorPage = $wire->pages->getFresh($repeatableSelectorPageId);
$repeatableSelectorPage->of(false);
$repeatableRowId = bin2hex(random_bytes(16));
$repeatableSelectorPage->set($repeatableSelectorField->name, [
	'items' => [
		'_flex' => 'rows:1',
		'items' => [
			[
				'id'     => $repeatableRowId,
				'type'   => 'item',
				'values' => ['target' => 1],
			],
		],
	],
]);
$repeatableSelectorPage->save($repeatableSelectorField->name);
$repeatableSelectorBaseline = $wire->pages->getFresh($repeatableSelectorPageId)->getUnformatted($repeatableSelectorField->name)->rawArray();
$pageSelectorSchema['items']['types']['item']['children']['target']['findPagesSelector'] = ['bad'];
$repeatableSelectorField->flexDefinition = json_encode($pageSelectorSchema);
$wire->fields->save($repeatableSelectorField);
$repeatableSelectorPage = $wire->pages->getFresh($repeatableSelectorPageId);
$repeatableSelectorPage->of(false);
$repeatableSelectorInput = $repeatableSelectorField->getInputfield($repeatableSelectorPage);
$repeatableSelectorInput->value = $repeatableSelectorPage->getUnformatted($repeatableSelectorField->name);
$repeatableSelectorDraft = $type->admin()->open($repeatableSelectorInput->value, $repeatableSelectorInput->name);
$repeatableSelectorPrefix = FlexPath::inputPrefix($repeatableSelectorInput->name, 'items.' . $repeatableRowId);
$repeatableSelectorPost = [
	$repeatableSelectorInput->name . '__0draft'          => $repeatableSelectorDraft,
	$repeatableSelectorInput->name . '__0complete'          => $repeatableSelectorDraft,
	FlexPath::controlName($repeatableSelectorInput->name, 'items', 'present') => '1',
	FlexPath::controlName($repeatableSelectorInput->name, 'items', 'order')   => $repeatableRowId,
	$repeatableSelectorPrefix . 'target'                => '1',
];
$previousProcess = $wire->process;
$repeatableSelectorTitle = $repeatableSelectorPage->title;
try {
	$wire->set('process', 'ProcessPageEdit');
	$repeatableSelectorInput->processInput($wire->wire(new WireInputData($repeatableSelectorPost)));
	$assert(count($repeatableSelectorInput->getErrors()) > 0, 'repeatable native Page configuration error reaches the containing field error path');
	$same($repeatableSelectorBaseline, $repeatableSelectorInput->value->rawArray(), 'repeatable native configuration POST preserves raw rows');
	$repeatableSelectorPage->title = 'Must not save after repeatable configuration error';
	try {
		$wire->pages->save($repeatableSelectorPage);
		$assert(false, 'repeatable native configuration error blocks the ProcessPageEdit save');
	} catch(WireException $error) {
		$same($repeatableSelectorInput->getErrors()[0], $error->getMessage(), 'repeatable configuration save reuses the editor definition error');
	}
	$savedRepeatableSelectorPage = $wire->pages->getFresh($repeatableSelectorPageId);
	$same($repeatableSelectorTitle, $savedRepeatableSelectorPage->title, 'repeatable native configuration error blocks unrelated page changes');
	$same(
		$repeatableSelectorBaseline,
		$savedRepeatableSelectorPage->getUnformatted($repeatableSelectorField->name)->rawArray(),
		'repeatable native configuration error leaves persisted JSON untouched'
	);
} finally {
	$wire->set('process', $previousProcess);
	$template->fieldgroup->remove($repeatableSelectorField);
	$template->fieldgroup->save();
}
$autoField = clone $field;
$autoField->name = 'flex_auto_symlink_' . bin2hex(random_bytes(3));
$autoField->flexDefinition = '';
$autoField->flexDefinitionFile = '';
$autoPath = $wire->config->paths->templates . 'flex-fields/' . $autoField->name . '.php';
$outsidePath = $wire->config->paths->site . 'assets/flex-auto-symlink-' . bin2hex(random_bytes(3)) . '.php';
file_put_contents($outsidePath, '<?php namespace ProcessWire; return ["outside" => ["type" => "text"]];');
if(!symlink($outsidePath, $autoPath)) {
	throw new \RuntimeException('Unable to create definition symlink test fixture');
}
try {
	$source = FlexFieldDefs::inspectSource($autoField, $wire);
	$same('file', $source['kind'], 'automatic lookup selects an existing symlink before path validation');
	$assert(str_contains($source['error'], 'inside site/templates'), 'automatic definition symlink outside templates is rejected');
	$throws(fn() => $type->getDefinitions($autoField, $page), 'automatic definition symlink cannot become an empty schema');
} finally {
	unlink($autoPath);
	unlink($outsidePath);
}
$guardField = $createField('flex_invalid_save', ['stored' => ['type' => 'text']]);
$guardField->flexDefinition = '{';
$guardPage = $wire->pages->getFresh($id);
$guardPage->of(false);
$previousProcess = $wire->process;
$originalTitle = $guardPage->title;
try {
	$wire->set('process', 'ProcessPageEdit');
	$invalid = $type->getBlankValue($guardPage, $guardField);
	$assert($invalid instanceof FlexInvalidValue, 'ProcessPageEdit retains a read-only invalid value');
	$guardPage->set($guardField->name, $invalid);
	$guardPage->title = 'Must not persist while Flex is invalid';
	try {
		$wire->pages->save($guardPage);
		$assert(false, 'invalid Flex definition blocks the page-level ProcessPageEdit save');
	} catch(WireException $error) {
		$same($invalid->definitionError()->getMessage(), $error->getMessage(), 'page save surfaces the same field error without a success path');
	}
	$same($originalTitle, $wire->pages->getFresh($id)->title, 'invalid Flex definition prevents unrelated page values from being saved');
} finally {
	$wire->set('process', $previousProcess);
}
$template->fieldgroup->remove($guardField);
$template->fieldgroup->save();

// Restoring a type invalidates the form that previously omitted its stored rows.
try {
	$wire->set('process', 'ProcessPageEdit');
	$owner = $wire->pages->getFresh($id);
	$owner->of(false);
	$stale = $retiredField->getInputfield($owner);
	$stale->value = $owner->getUnformatted($retiredName);
	$post[$retiredName . '__0draft'] = $post[$retiredName . '__0complete'] = $hiddenDraft;
	$stale->processInput($wire->wire(new WireInputData($post)));
	$assert(str_contains(implode(' ', $stale->getErrors()), 'definition changed'), 'restoring a type invalidates drafts that did not render its rows');
	$same([$first->rowId(), $retired->rowId(), $last->rowId()], array_column($stale->value->rawArray()['blocks']['items'], 'id'), 'stale submission keeps all restored rows');
} finally {
	$wire->set('process', $previousProcess);
}
