<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) {
	http_response_code(404);
	exit;
}

$find = static fn(string $selector) => $wire->pages->findIDs("id=$id, $selector");
foreach([
	'flex_test.name="Hanna <Flex>"',
	'flex_test.name*=anna',
	'flex_test.name^=Hanna',
	'flex_test.name$="<Flex>"',
	'flex_test.age>10',
	'flex_test.age<100',
	'flex_test.price>=2.5',
	'flex_test.country=DE',
	'flex_test.tags=a',
	'flex_test.category=1',
	'flex_test.categories=2',
	'flex_test.date>2020-09-01',
	'flex_test*=Berlin',
	'flex_test.name~=Hanna',
	'flex_test.default_text=',
	'flex_test.email!=other@example.test',
] as $selector) {
	$same([$id], $find($selector), "selector: $selector");
}
$same([], $find('flex_test.tags!=a'), 'array inequality means non-membership');
$same([], $find('flex_test.country!=DE'), 'scalar inequality excludes matching row');
$same([], $find('flex_test.country='), 'empty selector excludes populated property');
$same([], $find('flex_test.default_text!='), 'non-empty selector excludes blank property');
$same([], $find('flex_test.name*=100%'), 'literal LIKE percent');
$same([], $find('flex_test.age>100'), 'numeric SQL comparison');
$throws(fn() => $find('flex_test.unknown=x'), 'unknown selector property rejected');
$info = $type->getSelectorInfo($field);
$same('number', $info['subfields']['age']['input'], 'Lister numeric discovery');
$same('page', $info['subfields']['category']['input'], 'Lister page discovery');
$assert(isset($info['subfields']['city']) && !isset($info['subfields']['group']), 'Lister sees flattened properties');

$same([$second->id], $wire->pages->findIDs("id=$ids, flex_test.tags="), 'array blank matches only empty array');
$same([$id], $wire->pages->findIDs("id=$ids, flex_test.tags!="), 'array non-blank excludes empty array');
$same([$second->id], $wire->pages->findIDs("id=$ids, flex_test.category="), 'blank Page reference');
$same([$second->id], $wire->pages->findIDs("id=$ids, flex_test.age=0"), 'zero is numerically queryable');
$same([$second->id, $id], $wire->pages->findIDs("id=$ids, sort=flex_test.age"), 'numeric subproperty sorting');
$same([$id], $wire->pages->findIDs("id=$id, flex_test.country=DE|US"), 'selector OR values');
$same([], $wire->pages->findIDs("id=$id, flex_test.country!=DE|US"), 'inequality OR excludes either value');
$same([], $wire->pages->findIDs("id=$id, flex_test*=default_text"), 'whole-field search ignores JSON key names');
$same([], $wire->pages->findIDs("id=$id, !flex_test.country=DE"), 'native negated equality excludes matching values');

$delete = $wire->database->prepare('DELETE FROM `' . $field->table . '` WHERE pages_id=:id');
$delete->execute(['id' => $second->id]);
$same([$second->id], $wire->pages->findIDs("id=$second->id, flex_test.country="), 'empty matches absent field row');
$same([$second->id], $wire->pages->findIDs("id=$second->id, flex_test.country!=DE"), 'inequality matches absent field row');
$same([], $wire->pages->findIDs("id=$second->id, flex_test.country!="), 'non-blank excludes absent row');
$second->flex_test = $page->flex_test;
$second->resetTrackChanges();
$page->resetTrackChanges();
$second->flex_test->name = 'Rebound owner';
$assert($second->isChanged('flex_test') && !$page->isChanged('flex_test'), 'assigning FlexValue rebinds the owning page');
$same('Hanna <Flex>', $page->flex_test->name, 'cross-page value assignment keeps source independent');
$selectorInput = $wire->modules->get('InputfieldSelector');
$selectorInput->name = 'flex_selector';
$selectorInput->value = 'flex_test.category=2, flex_test.age>0';
$selectorHtml = $selectorInput->render();
$assert(str_contains($selectorHtml, 'category') && str_contains($selectorHtml, 'age'), 'real InputfieldSelector renders logical Page and numeric properties');

// Each query predicate and sort expression evaluates definitions once instead of repeatedly.
$defFile = $wire->config->paths->templates . 'flex-query-count-' . bin2hex(random_bytes(4)) . '.php';
$trackFile($defFile);
file_put_contents($defFile, '<?php namespace ProcessWire;
$GLOBALS["__flex_query_def_loads"] = ($GLOBALS["__flex_query_def_loads"] ?? 0) + 1;
return [
	"name" => ["type" => "text"],
	"meta" => ["type" => "object", "children" => ["note" => ["type" => "text"]]],
	"photo" => ["type" => "image"],
	"blocks" => ["type" => "rows", "types" => ["text" => ["children" => ["heading" => ["type" => "text"]]]]],
];');
$countedField = $createField('flex_qcount', []);
$countedField->flexDefinition = '';
$countedField->flexDefinitionFile = basename($defFile);
$countedField->save();
try {
	foreach([
		[$countedField->name . '.name=Alpha', 1, 'scalar equality evaluates definitions once'],
		[$countedField->name . '.name!=Alpha', 1, 'scalar inequality with inner recursion evaluates definitions once'],
		[$countedField->name . '.name=', 1, 'scalar blank check with inner recursion evaluates definitions once'],
		// Multi-dot selectors also trigger one PageFinder::isPageField() getBlankValue() probe outside FlexQuery.
		[$countedField->name . '.meta.note!=Alpha', 2, 'nested object inequality evaluates definitions once in FlexQuery'],
		[$countedField->name . '.photo.count>0', 2, 'media count evaluates definitions once in FlexQuery'],
		[$countedField->name . '.blocks.text.heading=Alpha', 2, 'rows predicate evaluates definitions once in FlexQuery'],
		// PageFinder::getQuerySort() also calls getBlankValue() once before getMatchQuerySort().
		['sort=' . $countedField->name . '.name', 2, 'scalar sort evaluates definitions once in FlexQuery'],
		['sort=' . $countedField->name . '.meta.note', 3, 'nested object sort evaluates once in path validation and once in FlexQuery::sort'],
	] as [$expr, $expected, $label]) {
		$GLOBALS['__flex_query_def_loads'] = 0;
		$wire->pages->findIDs("id=$id, $expr");
		$same($expected, $GLOBALS['__flex_query_def_loads'], $label);
	}
	// C-13: Non-numeric values and invalid dates return no matches (or match for !=) instead of throwing.
	$same([], $wire->pages->findIDs("id=$id, flex_test.age=abc"), 'non-numeric integer equality returns no matches');
	$same([$id], $wire->pages->findIDs("id=$id, flex_test.age!=abc"), 'non-numeric integer inequality matches page');
	$same([], $wire->pages->findIDs("id=$id, flex_test.age>abc"), 'non-numeric integer range returns no matches');
	$same([], $wire->pages->findIDs("id=$id, flex_test.date=not-a-date"), 'invalid date equality returns no matches');
	$same([$id], $wire->pages->findIDs("id=$id, flex_test.date!=not-a-date"), 'invalid date inequality matches page');
	$same([], $wire->pages->findIDs("id=$id, {$countedField->name}.photo.count=abc"), 'non-numeric media count returns no matches');
	$same([$id], $wire->pages->findIDs("id=$id, {$countedField->name}.photo.count!=abc"), 'non-numeric media count inequality matches page');
	$same([], $wire->pages->findIDs("id=$id, {$countedField->name}.blocks.count=abc"), 'non-numeric rows count returns no matches');
	$same([$id], $wire->pages->findIDs("id=$id, {$countedField->name}.blocks.count!=abc"), 'non-numeric rows count inequality matches page');
	$throws(fn() => $wire->pages->findIDs("id=$id, flex_test.age*=abc"), 'unsupported numeric operator still throws', PageFinderSyntaxException::class);
	$throws(fn() => $wire->pages->findIDs("id=$id, flex_test.unknown_prop=abc"), 'unknown property path still throws', PageFinderSyntaxException::class);
} finally {
	unset($GLOBALS['__flex_query_def_loads']);
}

// json_extract() returns native SQL scalars on SQLite. A stored string that
// happens to look like JSON must not be decoded a second time.
$page->of(false);
$page->flex_test->name = '"Quoted"';
$page->save($field->name);
$same([], $find('flex_test.name=Quoted'), 'literal quotation marks survive JSON scalar extraction');
$same([$id], $wire->pages->findIDs(['id' => $id, 'flex_test.name' => '"Quoted"']), 'quoted text matches its exact stored value');

// PDO binds a fractional threshold as text; count expressions must compare it numerically.
$same([$id], $find("{$countedField->name}.blocks.count>-0.5"), 'row count compares above a fractional threshold');
$same([], $find("{$countedField->name}.photo.count<-0.5"), 'media count compares below a fractional threshold');

$page->set($countedField->name, ['name' => 'MixedCase']);
$page->save($countedField->name);
$same([$id], $find("{$countedField->name}=mixedcase"), 'whole-field equality uses the search column collation');
$page->get($countedField->name)->blocks->addRow('text');
$page->save($countedField->name);
$same([$id], $find("{$countedField->name}.blocks._type=text"), 'row type selector matches the exact key');
$same([], $find("{$countedField->name}.blocks._type=TEXT"), 'row type identifiers are case-sensitive');

// A blank whole-field selector includes both physical blank rows and absent rows.
foreach(['saved' => 'Blank Flex value','missing' => 'No Flex row'] as $kind => $label) {
	$blank = $wire->pages->newPage([
		'template' => $template, 'parent' => 1,
		'name' => 'flex-blank-' . bin2hex(random_bytes(5)), 'title' => $label,
	]);
	$pages[] = $blank;
	$blank->save();
	$blankIds[$kind] = (int) $blank->id;
}
$searchTable = $wire->database->escapeTable($countedField->table);
$wire->database->prepare("DELETE FROM `$searchTable` WHERE pages_id IN (?,?)")->execute(array_values($blankIds));
$wire->database->prepare("INSERT INTO `$searchTable` (pages_id,data,search) VALUES (?, '{}', '')")->execute([$blankIds['saved']]);
$present = $wire->database->query("SELECT pages_id FROM `$searchTable` WHERE pages_id IN (" . implode(',', $blankIds) . ')')->fetchAll(\PDO::FETCH_COLUMN);
$same([$blankIds['saved']], array_map('intval', $present), 'fixture distinguishes stored and absent whole-field rows');
$all = "id=$id|" . implode('|', $blankIds) . ', sort=id';
$same(array_values($blankIds), $wire->pages->findIDs("$all, {$countedField->name}="), 'whole-field blank matches both stored and absent rows');
$same([$id], $wire->pages->findIDs("$all, {$countedField->name}!="), 'whole-field nonblank excludes both stored and absent blanks');

// The whole-field SQL predicate must also treat a non-matching LEFT JOIN as blank.
$join = $wire->wire(new DatabaseQuerySelect());
$join->set('field', $countedField);
$join->select('pages.id')->from('pages')
	->leftjoin("`$searchTable` AS flex_blank ON flex_blank.pages_id=pages.id")
	->where('pages.id IN (' . implode(',', [$id, ...$blankIds]) . ')')->orderby('pages.id');
(new FlexQuery($type))->match($join, 'flex_blank', 'data', '=', '', true);
$same(array_values($blankIds), array_map('intval', $join->execute()->fetchAll(\PDO::FETCH_COLUMN)), 'whole-field blank SQL predicate handles NULL from a left join');

// Native derefAsPage=1 encodes an empty single reference as JSON false.
$single = $createField('flex_single_reference_blank', ['link' => ['type' => 'page', 'derefAsPage' => 1]]);
$page->set($single->name, ['link' => 0]);
$page->save($single->name);
$same(false, $type->storage()->persisted($page, $single)['link'], 'fixture persists the native false single-reference sentinel');
$same([$id], $find("{$single->name}.link="), 'false single reference is blank');
$same([], $find("{$single->name}.link=$second->id"), 'false single reference does not match an ID');
$same([$id], $find("{$single->name}.link!=$second->id"), 'false single reference matches unequal ID');
