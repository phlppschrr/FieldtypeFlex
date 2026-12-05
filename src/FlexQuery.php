<?php namespace ProcessWire;

/** JSON selector adapter. Names and operators are validated, values are bound. */
class FlexQuery extends Wire {
	private FieldtypeFlex $type;
	private int $rowAlias = 0;
	private const TEXT_OPERATORS = ['=', '!=', '*=', '%=', '^=', '$=', '%^=', '%$=', '~=', '~|='];
	private const NUMBER_OPERATORS = ['=', '!=', '>', '>=', '<', '<='];
	private const PAGE_TARGET_TYPES = [
		'FieldtypeText',
		'FieldtypeTextLanguage',
		'FieldtypeTextarea',
		'FieldtypeTextareaLanguage',
		'FieldtypePageTitle',
		'FieldtypePageTitleLanguage',
		'FieldtypeEmail',
		'FieldtypeURL',
		'FieldtypeInteger',
		'FieldtypeFloat',
		'FieldtypeCheckbox',
		'FieldtypeToggle',
		'FieldtypeDatetime',
		'FieldtypeOptions',
		'FieldtypePage',
	];

	/**
	 * Initialize the object with its owning ProcessWire context.
	 *
	 * @param FieldtypeFlex $type Owning fieldtype service.
	 */
	public function __construct(FieldtypeFlex $type) {
		parent::__construct();
		$type->wire($this);
		$this->type = $type;
	}

	private function property(Field $field, string $name, FlexFieldDefs $defs): array {
		if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*$/D', $name)) {
			throw new PageFinderSyntaxException($this->_('Invalid Flex selector property'));
		}
		$def = $defs->property($name);
		if(!$def) {
			throw new PageFinderSyntaxException(sprintf($this->_('Unknown Flex selector property: %1$s.%2$s. Page-dependent schemas must expose queryable properties without a page context.'), $field->name, $name));
		}
		$def['jsonPath'] = $this->objectPath($defs, $name);
		return $def;
	}

	/** Peel leading fixed object scopes and return [schema, remainingParts, objectNames]. */
	private function peelObjects(FlexFieldDefs $schema, array $parts, bool $keepLeaf = true): array {
		$objects = [];
		$min = $keepLeaf ? 1 : 0;
		while(count($parts) > $min && ($schema->property($parts[0])['kind'] ?? '') === 'object') {
			$part = array_shift($parts);
			$objects[] = $part;
			$schema = $schema->property($part)['schema'];
		}
		return [$schema, $parts, $objects];
	}

	/** Translate declared object scopes to canonical JSON keys. */
	private function objectPath(FlexFieldDefs $schema, string $name): string {
		[, $rest, $objects] = $this->peelObjects($schema, explode('.', $name), false);
		$path = [];
		foreach($objects as $part) {
			$path[] = $part;
			$path[] = 'values';
		}
		return implode('.', array_merge($path, $rest));
	}

	/** SQLite json_extract() already decodes scalar strings, including literal double quotes. */
	private function jsonText(string $json): string {
		return $this->type->storage()->isSQLite() ? "CAST($json AS TEXT)" : "JSON_UNQUOTE($json)";
	}

	/** Definitions can change without rewriting stored values; validate syntax and range before casting. */
	private function pgCheckedCast(string $text, string $type): string {
		return "(CASE WHEN pg_input_is_valid($text, '$type') THEN ($text)::$type END)";
	}

	private function expression(Field $field, string $table, string $name, array $def): array {
		$table = $this->wire()->database->escapeTable($table);
		$name = str_replace('.', '"."', $def['jsonPath'] ?? $name);
		$path = '$."' . $name . '"';
		if($def['languages']) {
			$language = $this->wire()->user->language ?: $this->wire()->languages->getDefault();
			$path .= '."' . $language->id . '"';
		}
		$path = $this->wire()->database->quote($path);
		$json = "JSON_EXTRACT(`$table`.`data`, $path)";
		$text = "COALESCE(NULLIF(" . $this->jsonText($json) . ", 'null'), '')";
		if($def['languages'] && !$language->isDefault() && !(int) $def['input']->langBlankInherit) {
			$defaultPath = '$."' . $name . '"."' . $this->wire()->languages->getDefault()->id . '"';
			$fallback = $this->jsonText("JSON_EXTRACT(`$table`.`data`, " . $this->wire()->database->quote($defaultPath) . ')');
			$text = "COALESCE(NULLIF($text, ''), $fallback, '')";
		}
		$typed = $text;
		if(in_array($def['kind'], ['integer', 'float'], true)) {
			if($this->type->storage()->isPostgreSQL()) {
				// PostgreSQL accepts numeric NaN, but it is not a sortable Flex number.
				$typed = "NULLIF(" . $this->pgCheckedCast($text, 'numeric(65, 15)') . ", 'NaN'::numeric)";
			} else {
				$typed = "CAST(NULLIF($text, '') AS DECIMAL(65, 15))";
			}
		} else if($def['kind'] === 'date') {
			$typed = "NULLIF($text, '')";
		} else if($def['kind'] === 'page' && !$def['multiple']) {
			$typed = $this->type->storage()->isPostgreSQL()
				? "(CASE WHEN $text IN ('', 'false') THEN 0 ELSE " . $this->pgCheckedCast($text, 'bigint') . " END)"
				: "CAST($text AS UNSIGNED)";
		}
		return [$json, $text, $typed, $path];
	}

	/**
	 * Add a validated scalar, media or repeatable selector predicate to the query.
	 *
	 * @param DatabaseQuerySelect $query
	 * @param string $table
	 * @param string $subfield
	 * @param string $operator
	 * @param mixed $value
	 * @param bool $inner
	 * @param FlexFieldDefs|null $defs Already-evaluated definitions reused across recursive predicates.
	 * @return DatabaseQuerySelect
	 */
	public function match($query, string $table, string $subfield, string $operator, $value, bool $inner = false, ?FlexFieldDefs $defs = null) {
		$field = $query->field;
		if(!$inner) {
			$subfield = $this->selectorPath($query, $subfield);
		}
		$defs = $defs ?? $this->type->getDefinitions($field);
		[, $remaining, $objects] = $this->peelObjects($defs, explode('.', $subfield), true);
		$root = implode('.', array_merge($objects, [$remaining[0]]));
		$rootDef = $subfield === 'data' ? null : $this->property($field, $root, $defs);
		if($rootDef && $rootDef['kind'] === 'page' && $subfield !== $root) {
			return $this->matchPage($query, $subfield, $operator, $value, $rootDef, $root);
		}
		if($rootDef && $rootDef['kind'] === 'rows') {
			return $this->matchRows($query, $subfield, $operator, $value, $defs);
		}
		if($rootDef && in_array($rootDef['kind'], ['file', 'image'], true)) {
			$count = $this->mediaCount($field, $root, $defs);
			if($subfield === $root && $value === '' && in_array($operator, ['=', '!='], true)) {
				$query->where("$count" . ($operator === '=' ? '=0' : '>0'));
			} else if($subfield === $root . '.count') {
				$this->assertOperator($operator, self::NUMBER_OPERATORS);
				$query->where(is_numeric($value)
					? $this->compare($query, $count, $operator, 0 + $value, self::NUMBER_OPERATORS)
					: ($operator === '!=' ? '1=1' : '1=0'));
			} else {
				throw new PageFinderSyntaxException($this->_('Use a Flex media count or blank selector'));
			}
			$query->set('joinType', 'leftjoin');
			return $query;
		}
		// PageFinder repeats predicates in a LEFT JOIN's ON and WHERE clauses.
		// A null-tolerant JSON predicate there would accidentally match every row
		// whose join was filtered out. Correlated predicates retain actual presence.
		if(!$inner && ($operator === '!=' || ($operator === '=' && $value === ''))) {
			$child = $this->wire(new DatabaseQuerySelect());
			$child->set('field', $field);
			$child->bindOption('global', true);
			$blank = $value === '';
			$this->match($child, 'flex_match', $subfield, $blank ? '!=' : '=', $value, true, $defs);
			$actualTable = $this->wire()->database->escapeTable($field->table);
			$predicate = '(' . implode(' AND ', $child->where) . ')';
			$negate = ($operator === '=' && $blank) || ($operator === '!=' && !$blank);
			$query->where(($negate ? 'NOT ' : '') . "EXISTS (SELECT 1 FROM `$actualTable` AS `flex_match` WHERE flex_match.pages_id=pages.id AND $predicate)");
			$child->copyBindValuesTo($query);
			$query->set('joinType', 'leftjoin');
			return $query;
		}
		if($subfield === 'data') {
			$table = $this->wire()->database->escapeTable($table);
			// A missing LEFT JOIN row is NULL; nonblank comparisons retain the column collation.
			$expression = "`$table`.`search`";
			if($value === '') {
				$expression = "COALESCE($expression, '')";
			} else if($this->type->storage()->isSQLite() && ($operator === '=' || $operator === '!=')) {
				$collation = $this->wire()->database->dialect()->compareCollation($value);
				if($collation !== '') $expression .= " COLLATE $collation";
			}
			if($value === '' && $operator === '=') {
				$query->set('joinType', 'leftjoin');
			}
			$query->where($this->compare($query, $expression, $operator, (string) $value, self::TEXT_OPERATORS));
			return $query;
		}
		$def = $subfield === $root ? $rootDef : $this->property($field, $subfield, $defs);
		[$json, $text, $typed] = $this->expression($field, $table, $subfield, $def);
		if($value === '' && $operator === '=') {
			$query->set('joinType', 'leftjoin');
		}
		$query->where($this->scalarPredicate($query, $json, $text, $typed, $def, $operator, $value));
		return $query;
	}

	/** Only terminal native Fields: no aliases, metadata columns or recursive traversal. */
	private function pageTarget(string $name): ?Field {
		if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) {
			return null;
		}
		$field = $this->wire()->fields->get($name);
		return $field && $field->type && in_array($field->type->className(), self::PAGE_TARGET_TYPES, true) ? $field : null;
	}

	/** Discover terminal target Fields without inspecting selected pages or recursing. */
	private function pageTargetInfo(array $def, array &$cache): array {
		$input = $def['input'];
		$templateIds = FieldtypePage::getTemplateIDs([$input->template_id, $input->template_ids]);
		$result = [];
		foreach($this->wire()->fields as $candidate) {
			if(!$this->pageTarget($candidate->name)) {
				continue;
			}
			if($templateIds) {
				$allowed = false;
				foreach($templateIds as $id) {
					$template = $this->wire()->templates->get($id);
					if($template && $template->fieldgroup->has($candidate)) {
						$allowed = true;
					}
				}
				if(!$allowed) {
					continue;
				}
			}
			if(!isset($cache[$candidate->id])) {
				$info = $candidate->type->getSelectorInfo($candidate, ['level' => 1]);
				$info['subfields'] = [];
				$info['operators'] = array_values(array_filter($info['operators'], static fn($op) => !str_starts_with($op, '!') || in_array($op, ['!=', '!=""'], true)));
				if($candidate->type->className() === 'FieldtypePage') {
					// This is an ID comparison, not another virtual Page picker/dereference.
					$info['input'] = 'number';
					$info['operators'] = self::NUMBER_OPERATORS;
					$info['options'] = [];
				}
				$cache[$candidate->id] = $info;
			}
			$result[$candidate->name] = $cache[$candidate->id];
		}
		return $result;
	}

	/** Delegate target semantics to PageFinder, retaining native custom-subfield inclusion. */
	private function matchPage($query, string $path, string $operator, $value, array $def, string $property) {
		$target = substr($path, strlen($property) + 1);
		if(!$this->pageTarget($target)) {
			throw new PageFinderSyntaxException($this->_('Unsupported Flex Page-reference target field'));
		}
		if($query->group !== null || ($query->selector instanceof Selector && $query->selector->not)) {
			throw new PageFinderSyntaxException($this->_('Flex Page-reference traversal does not support selector negation or grouping'));
		}
		$input = $def['input'];
		$pf = $query->pageFinder;
		$include = 'hidden';
		if($pf) {
			$all = !empty($pf->getOptions()['findAll']);
			// FieldtypePage corrected its inverted findAll check in 3.0.276 (fe1d7ba).
			if(version_compare($this->wire()->config->version, '3.0.276', '<')) $all = !$all;
			$include = $all ? 'all' : ($pf->includeMode ?: 'hidden');
		}
		$configured = (string) ($input->findPagesSelector ?: $input->findPagesSelect);
		if(str_contains($configured, 'page.')) {
			$configured = preg_replace('/\bpage\.[a-zA-Z0-9_]+\s*[=!]+\s*[^,]*,?/', '', $configured);
			$configured = preg_replace('/[a-zA-Z0-9_.]+\s*[=!]+\s*page\.[a-zA-Z0-9_.]+\s*,?/', '', $configured);
		}
		$selectors = $this->wire(new Selectors(str_contains($configured, 'include=') ? '' : "include=$include"));
		if($pf && $pf->checkAccess === false) {
			$selectors->add($selectors->create('check_access', '=', 0));
		}
		if(trim($configured, ', ') !== '') {
			$selectors->import(trim($configured, ', '));
		}
		if($input->parent_id) {
			$selectors->add($selectors->create('parent_id', '=', (int) $input->parent_id));
		}
		$templateIds = FieldtypePage::getTemplateIDs([$input->template_id, $input->template_ids]);
		if($templateIds) {
			$selectors->add($selectors->create('templates_id', '=', $templateIds));
		}
		$selectors->add($selectors->create($target, $operator === '!=' ? '=' : $operator, $value));
		$finder = $this->wire(new PageFinder());
		$matches = $finder->find($selectors, ['getTotal' => false, 'returnVerbose' => false]);
		// These are database IDs, not selector text. Integer literals avoid a bind per ID,
		// as native FieldtypePage does, and there is no editor-option limit on matching.
		$ids = implode(',', array_map('intval', $matches));
		$predicate = '1=0';
		if($ids !== '') {
			[$json, , $typed, $pathKey] = $this->expression($query->field, 'flex_reference', $property, $def);
			$member = "$typed IN($ids)";
			if($def['multiple']) {
				if($this->type->storage()->isSQLite()) {
					$member = "EXISTS (SELECT 1 FROM json_each(flex_reference.data, $pathKey) AS ref WHERE typeof(ref.key)='integer' AND ref.type='integer' AND ref.value IN($ids))";
				} else if($this->type->storage()->isPostgreSQL()) {
					// PostgreSQL 16 has no JSON_TABLE. Examine only numeric values in a JSON array.
					$member = "EXISTS (SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof($json)='array' THEN $json ELSE '[]' END) AS ref(value) " .
						"WHERE (CASE WHEN jsonb_typeof(ref.value)='number' THEN CAST(ref.value AS DECIMAL) END) IN($ids))";
				} else {
					$member = "EXISTS (SELECT 1 FROM JSON_TABLE(COALESCE($json, '[]'), '$[*]' COLUMNS(id INT UNSIGNED PATH '$')) AS flex_reference_id WHERE flex_reference_id.id IN($ids))";
				}
			}
			$table = $this->wire()->database->escapeTable($query->field->table);
			$predicate = "EXISTS (SELECT 1 FROM `$table` AS flex_reference WHERE flex_reference.pages_id=pages.id AND $member)";
		}
		$query->where(($operator === '!=' ? 'NOT ' : '') . "($predicate)");
		$query->set('joinType', 'leftjoin');
		return $query;
	}

	private function scalarPredicate($query, string $json, string $text, string $typed, array $def, string $operator, $value): string {
		if($value === '' && in_array($operator, ['=', '!='], true)) {
			$empty = $def['multiple'] ? "($json IS NULL OR JSON_LENGTH($json)=0)" : "($text='')";
			if($def['kind'] === 'page' && !$def['multiple']) {
				$empty = "($text IN ('', '0', 'false'))";
			}
			return $operator === '=' ? $empty : "NOT $empty";
		}
		if($def['kind'] === 'date') {
			$this->assertOperator($operator, self::NUMBER_OPERATORS);
			$timestamp = strtotime((string) $value);
			if($timestamp === false) {
				return '1=0';
			}
			$value = date(preg_match('/\d{2}:\d{2}/', (string) $value) ? 'Y-m-d H:i:s' : 'Y-m-d', $timestamp);
		}
		if($def['multiple']) {
			if(!in_array($operator, ['=', '!='], true)) {
				throw new PageFinderSyntaxException($this->_('Multi-selection Flex properties support = and != membership'));
			}
			$value = $def['kind'] === 'page' ? (int) $value : (string) $value;
			$key = $query->bindValueGetKey(json_encode($value, JSON_THROW_ON_ERROR));
			$contains = "COALESCE(JSON_CONTAINS($json, $key), 0)";
			return $operator === '=' ? "$contains=1" : "$contains=0";
		} else {
			$numeric = in_array($def['kind'], ['integer', 'float', 'page'], true);
			if($numeric) {
				$this->assertOperator($operator, self::NUMBER_OPERATORS);
				if(!is_numeric($value)) {
					return '1=0';
				}
			}
			return $this->compare(
				$query,
				$typed,
				$operator,
				$numeric ? 0 + $value : (string) $value,
				$numeric || $def['kind'] === 'date' ? self::NUMBER_OPERATORS : self::TEXT_OPERATORS
			);
		}
	}

	private function selectorPath($query, string $subfield): string {
		if(!$query->selector instanceof Selector) {
			return $subfield;
		}
		$paths = [];
		foreach($query->selector->fields() as $fieldName) {
			$prefix = $query->field->name . '.';
			if(!str_starts_with($fieldName, $prefix)) {
				continue;
			}
			$path = substr($fieldName, strlen($prefix));
			if(explode('.', $path, 2)[0] === $subfield) {
				$paths[$path] = true;
			}
		}
		if(count($paths) > 1) {
			throw new PageFinderSyntaxException($this->_('OR between nested Flex paths is not supported'));
		}
		$path = $paths ? array_key_first($paths) : $subfield;
		if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*$/D', $path)) {
			throw new PageFinderSyntaxException($this->_('Invalid Flex selector path'));
		}
		return $path;
	}

	private function rowScope($query, Field $field, string $set): string {
		$fieldKey = $query->bindValueGetKey((int) $field->id);
		$setKey = $query->bindValueGetKey(hash('sha256', $set));
		return "flex_row.pages_id=pages.id AND flex_row.fields_id=$fieldKey AND flex_row.set_key=$setKey";
	}

	private function rowLeaf($query, string $name, FlexFieldDefs $schema, string $operator, $value, string $alias = 'flex_row'): string {
		$parts = explode('.', $name);
		if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $parts[0]) || !$schema->property($parts[0])) {
			throw new PageFinderSyntaxException(sprintf($this->_('Unknown row property: %s'), $name));
		}
		[$leafSchema, $parts, $objects] = $this->peelObjects($schema, $parts, true);
		$def = $leafSchema->property($parts[0]);
		if(!$def) throw new PageFinderSyntaxException(__('Unknown object property'));
		$jsonParts = [];
		foreach($objects as $part) {
			$jsonParts[] = $part;
			$jsonParts[] = 'values';
		}
		$def['jsonPath'] = implode('.', array_merge($jsonParts, [$parts[0]]));
		if(in_array($def['kind'], ['file', 'image'], true)) {
			$path = $this->wire()->database->quote('$."' . str_replace('.', '"."', $def['jsonPath']) . '"."items"');
			$count = "COALESCE(JSON_LENGTH(JSON_EXTRACT($alias.data,$path)),0)";
			if(count($parts) === 1 && $value === '' && in_array($operator, ['=', '!='], true)) {
				return "$count" . ($operator === '=' ? '=0' : '>0');
			}
			if($parts !== [$parts[0], 'count']) {
				throw new PageFinderSyntaxException($this->_('Use a row media count or blank selector'));
			}
			$this->assertOperator($operator, self::NUMBER_OPERATORS);
			return is_numeric($value)
				? $this->compare($query, $count, $operator, 0 + $value, self::NUMBER_OPERATORS)
				: ($operator === '!=' ? '1=1' : '1=0');
		}
		if(count($parts) !== 1) {
			throw new PageFinderSyntaxException(sprintf($this->_('Invalid row property path: %s'), $name));
		}
		[$json, $text, $typed] = $this->expression($query->field, $alias, $name, $def);
		if($operator === '!=' && $value !== '') {
			return 'NOT COALESCE((' . $this->scalarPredicate($query, $json, $text, $typed, $def, '=', $value) . '),FALSE)';
		}
		return $this->scalarPredicate($query, $json, $text, $typed, $def, $operator, $value);
	}

	private function mediaCount(Field $field, string $name, FlexFieldDefs $defs): string {
		$table = $this->wire()->database->escapeTable($field->table);
		$path = $this->wire()->database->quote('$."' . str_replace('.', '"."', $this->objectPath($defs, $name)) . '"."items"');
		return "COALESCE((SELECT JSON_LENGTH(JSON_EXTRACT(flex_media.data,$path)) FROM `$table` AS flex_media WHERE flex_media.pages_id=pages.id),0)";
	}

	private function matchRows($query, string $path, string $operator, $value, FlexFieldDefs $defs) {
		if($query->group !== null) throw new PageFinderSyntaxException('Flex @ group was not normalized by PageFinder');
		$this->type->storage()->requireRowSchema();
		$query->set('joinType', 'leftjoin');
		$query->where($this->rowsPredicate($query, $path, $operator, $value, $defs));
		return $query;
	}

	/**
	 * Normalize @ groups before PageFinder applies per-selector negation/OR values.
	 * This also compiles each group once, independently of its number of clauses.
	 * @internal
	 */
	public function prepareRowGroups(Selectors $selectors): void {
		$groups = [];
		foreach($selectors as $selector) {
			if($selector->group === null || $selector->quote === '(') continue;
			foreach($selector->fields() as $path) {
				$field = $this->wire()->fields->get(explode('.', $path, 2)[0]);
				if(!$field || !$field->type instanceof FieldtypeFlex) continue;
				$key = $field->name . '@' . $selector->group;
				if(!isset($groups[$key])) $groups[$key] = ['field' => $field, 'selectors' => $this->wire(new Selectors())];
				$groups[$key]['selectors']->add($selector);
			}
		}
		$replacements = [];
		foreach($groups as $group) {
			$replacements[] = [$group['selectors'], $this->groupRowConditions($group['selectors'], $this->type->getDefinitions($group['field']), $group['field']->name . '.')];
		}
		foreach($replacements as [$originals, $replacement]) {
			foreach($originals as $selector) $selectors->remove($selector);
			foreach($replacement as $selector) $selectors->add($selector);
		}
	}

	/** Group direct row conditions at each SQL recursion level, using native Selectors only. */
	private function groupRowConditions(Selectors $selectors, FlexFieldDefs $defs, string $prefix = ''): Selectors {
		$result = $this->wire(new Selectors());
		$groups = [];
		foreach($selectors as $selector) {
			$fields = $selector->fields();
			if(count($fields) !== 1 || ($prefix === '' && $selector->group !== null) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*$/D', $fields[0]) || in_array($selector->quote, ['[', '(', '{'], true) || $selector->altOperators) {
				throw new PageFinderSyntaxException('Unsupported Flex @ selector path or grouping');
			}
			$parts = explode('.', $prefix === '' ? $fields[0] : substr($fields[0], strlen($prefix)));
			[$leafSchema, $parts, $objects] = $this->peelObjects($defs, $parts, true);
			$leafName = array_shift($parts);
			$name = implode('.', array_merge($objects, [$leafName]));
			$def = $leafSchema->property($leafName);
			$rows = ($def['kind'] ?? '') === 'rows';
			if($rows && ($parts[0] ?? '') === '_type') throw new PageFinderSyntaxException('Flex @ selectors use explicit row types, not collection _type predicates');
			// Child counts/blank checks belong to the current parent, not a child
			// that would itself have to exist. Only leaf paths introduce a scope.
			if(!$rows || count($parts) < 2 || (count($parts) === 2 && $parts[1] === 'count')) {
				if($prefix !== '') throw new PageFinderSyntaxException('Flex @ selectors require a type-qualified row property path');
				$result->add($selector);
				continue;
			}
			$type = array_shift($parts);
			if(!isset($def['types'][$type])) throw new PageFinderSyntaxException('Unknown Flex @ row type: ' . $type);
			$scope = $prefix . $name . '.' . $type;
			if(isset($groups[$name]) && $groups[$name]->field !== $scope) {
				throw new PageFinderSyntaxException('One Flex @ group cannot require different types of the same row; use named groups');
			}
			if(!isset($groups[$name])) {
				$groups[$name] = $this->wire(new SelectorEqual($scope, [$this->wire(new Selectors())]));
				$groups[$name]->quote = '"'; // Internal AST, not a native Page sub-selector.
				$result->add($groups[$name]);
			}
			$condition = clone $selector;
			$condition->field = implode('.', $parts);
			$condition->not = $selector->not; // Native setField() resets prefix negation.
			$condition->group = null;
			$groups[$name]->values(true)[0]->add($condition);
		}
		return $result;
	}

	/** Compile a schema-qualified path with explicit ancestor correlation. */
	private function rowsPredicate($query, string $path, string $operator, $value, FlexFieldDefs $defs, string $prefix = '', ?string $parent = null): string {
		$parts = explode('.', $path);
		$nodes = [];
		$leaf = '';
		$mode = '';
		$schema = null;
		do {
			[$defs, $parts, $objects] = $this->peelObjects($defs, $parts, true);
			if($objects) $prefix .= implode('.', $objects) . '.';
			$name = array_shift($parts);
			$definition = $defs->property($name);
			if(!$definition || $definition['kind'] !== 'rows') {
				throw new PageFinderSyntaxException(sprintf($this->_('Unknown repeatable path: %s'), $path));
			}
			$schemaPath = $prefix . $name;
			$branch = $parts ? array_shift($parts) : '';
			$type = '';
			$schema = null;
			if(!in_array($branch, ['', 'count', '_type'], true)) {
				if(!isset($definition['types'][$branch])) {
					throw new PageFinderSyntaxException(sprintf($this->_('Unknown Flex row type: %s'), $branch));
				}
				$type = $branch;
				$schema = $definition['types'][$type]['schema'];
			}
			$alias = 'flex_row_' . ++$this->rowAlias;
			$nodes[] = ['alias' => $alias, 'path' => $schemaPath, 'type' => $type];
			if($type !== '' && $parts && $this->pathKind($schema, $parts) === 'rows') {
				$defs = $schema;
				$prefix = $schemaPath . '.' . $type . '.';
				continue;
			}
			$mode = $type === '' ? $branch : ($parts === ['count'] ? 'count' : '');
			$leaf = $mode === 'count' && $type !== '' ? '' : implode('.', $parts);
			if($type === '' && $parts) {
				throw new PageFinderSyntaxException($this->_('Invalid Flex collection path'));
			}
			break;
		} while(true);
		if($mode === 'count') {
			$this->assertOperator($operator, self::NUMBER_OPERATORS);
			if(!is_numeric($value)) {
				return $operator === '!=' ? '1=1' : '1=0';
			}
		}
		$from = 'FROM fieldtype_flex_rows AS ' . $nodes[0]['alias'];
		$conditions = [];
		$fieldKey = $query->bindValueGetKey((int) $query->field->id);
		foreach($nodes as $i => $node) {
			$a = $node['alias'];
			if($i > 0) {
				$previous = $nodes[$i - 1]['alias'];
				$from .= " JOIN fieldtype_flex_rows AS $a ON $a.parent_row_key=$previous.row_key AND $a.fields_id=$previous.fields_id AND $a.pages_id=$previous.pages_id";
			}
			$key = $query->bindValueGetKey(hash('sha256', $node['path']));
			$conditions[] = "$a.pages_id=pages.id AND $a.fields_id=$fieldKey AND $a.schema_key=$key";
			if($node['type'] !== '') {
				$typeKey = $query->bindValueGetKey($node['type']);
				$conditions[] = "$a.row_type=$typeKey";
			}
		}
		$first = $nodes[0]['alias'];
		$conditions[] = $parent === null ? "$first.parent_row_key=''" : "$first.parent_row_key=$parent.row_key";
		$from .= ' WHERE ' . implode(' AND ', $conditions);
		if($mode === 'count') {
			return $this->compare($query, "(SELECT COUNT(*) $from)", $operator, 0 + $value, self::NUMBER_OPERATORS);
		}
		if($mode === '_type') {
			if(!in_array($operator, ['=', '!='], true) || !is_string($value)) {
				throw new PageFinderSyntaxException($this->_('Flex row type selectors require = or != and a type string or blank'));
			}
			if($value !== '') {
				$key = $query->bindValueGetKey($value);
				// Type identifiers are exact keys, not editor-facing case-insensitive text.
				$column = "$alias.row_type";
				if($this->type->storage()->isSQLite()) $column .= ' COLLATE BINARY';
				// A cast keeps the PostgreSQL dialect from folding the comparison as column text.
				if($this->type->storage()->isPostgreSQL()) $column = "CAST($column AS CHAR)";
				$from .= " AND $column=$key";
			}
			$negate = $value === '' ? $operator === '=' : $operator === '!=';
			return ($negate ? 'NOT ' : '') . "EXISTS (SELECT 1 $from)";
		}
		$negate = false;
		$predicate = '1=1';
		if($leaf !== '') {
			$blank = $value === '';
			$negate = ($blank && $operator === '=') || (!$blank && $operator === '!=');
			$op = $negate ? ($blank ? '!=' : '=') : $operator;
			$predicate = $this->rowLeaf($query, $leaf, $schema, $op, $value, $alias);
		} else if($value === '') {
			if(!in_array($operator, ['=', '!='], true)) {
				throw new PageFinderSyntaxException($this->_('Use blank collection checks or type-qualified @ selectors'));
			}
			$negate = $operator === '=';
		} else {
			if(!$schema || $operator !== '=' || !$value instanceof Selectors) {
				throw new PageFinderSyntaxException($this->_('Use type-qualified @ selectors for same-row conditions'));
			}
			$selectors = $this->groupRowConditions($value, $schema);
			if(!count($selectors)) {
				throw new PageFinderSyntaxException($this->_('Empty same-row selector'));
			}
			$conditions = [];
			foreach($selectors as $selector) {
				$fields = $selector->fields();
				$choices = [];
				foreach($selector->values(true) as $choice) {
					if($this->pathKind($schema, explode('.', $fields[0])) === 'rows') {
						$choices[] = $this->rowsPredicate($query, $fields[0], $selector->operator, $choice, $schema, $schemaPath . '.' . $type . '.', $alias);
					} else {
						$choices[] = $this->rowLeaf($query, $fields[0], $schema, $selector->operator, $choice, $alias);
					}
				}
				$condition = '(' . implode($selector->operator === '!=' ? ' AND ' : ' OR ', $choices) . ')';
				$conditions[] = $selector->not ? "NOT $condition" : $condition;
			}
			$predicate = implode(' AND ', $conditions);
		}
		return ($negate ? 'NOT ' : '') . "EXISTS (SELECT 1 $from AND ($predicate))";
	}

	/** Find the next structural node after fixed object scopes. */
	private function pathKind(FlexFieldDefs $schema, array $parts): string {
		[$leafSchema, $rest] = $this->peelObjects($schema, $parts, false);
		return $rest ? ($leafSchema->property($rest[0])['kind'] ?? '') : 'object';
	}

	private function assertOperator(string $operator, array $allowed): void {
		if(!in_array($operator, $allowed, true)) {
			throw new PageFinderSyntaxException(sprintf($this->_('Unsupported Flex selector operator: %s'), $operator));
		}
	}

	private function compare($query, string $expression, string $operator, $value, array $allowed): string {
		$this->assertOperator($operator, $allowed);
		if(in_array($operator, self::NUMBER_OPERATORS, true)) {
			$key = $query->bindValueGetKey($value);
			// PDO binds fractional values as text. Aggregates have no SQLite affinity and PostgreSQL integer columns reject fractional binds.
			if(is_float($value)) {
				if($this->type->storage()->isSQLite()) $key = "CAST($key AS REAL)";
				if($this->type->storage()->isPostgreSQL()) $key = "CAST($key AS DECIMAL)";
			}
			return "$expression $operator $key";
		}
		if($operator === '~=' || $operator === '~|=') {
			$words = preg_split('/\s+/u', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
			if(!$words) {
				return '1=0';
			}
			$conditions = [];
			foreach($words as $word) {
				$key = $query->bindValueGetKey('(^|[^[:alnum:]_])' . preg_quote($word, '/') . '([^[:alnum:]_]|$)');
				$conditions[] = "$expression REGEXP $key";
			}
			return '(' . implode($operator === '~=' ? ' AND ' : ' OR ', $conditions) . ')';
		}
		// Escape LIKE metacharacters; '=' values never become SQL fragments.
		$literal = strtr((string) $value, [
			'=' => '==',
			'%' => '=%',
			'_' => '=_',
		]);
		$pattern = match($operator) {
			'^=', '%^=' => $literal . '%', '$=', '%$=' => '%' . $literal, default => '%' . $literal . '%',
		};
		$key = $query->bindValueGetKey($pattern);
		return "$expression LIKE $key ESCAPE '='";
	}

	/**
	 * Build a validated SQL sort expression for a scalar or collection count.
	 *
	 * @param Field $field Owning Flex field.
	 * @param DatabaseQuerySelect $query
	 * @param string $table
	 * @param string $subfield
	 * @param bool $desc
	 * @return string
	 */
	public function sort(Field $field, $query, string $table, string $subfield, bool $desc) {
		if($subfield === 'data') {
			$order = '`' . $this->wire()->database->escapeTable($table) . '`.`search`';
			if($this->type->storage()->isSQLite()) {
				$collation = $this->wire()->database->dialect()->sortCollation();
				if($collation !== '') $order .= " COLLATE $collation";
			}
			return $order . ($desc ? ' DESC' : ' ASC');
		}
		$defs = $this->type->getDefinitions($field);
		[$leafSchema, $parts] = $this->peelObjects($defs, explode('.', $subfield), true);
		$def = $leafSchema->property($parts[0]);
		if(count($parts) > 1) {
			if($parts !== [$parts[0], 'count'] || !$def || !in_array($def['kind'], ['rows', 'file', 'image'], true)) {
				throw new PageFinderSyntaxException($this->_('Repeated leaf sorting is ambiguous; sort the set count'));
			}
			$subfield = substr($subfield, 0, -6);
		}
		$def = $this->property($field, $subfield, $defs);
		if($def['kind'] === 'object') throw new PageFinderSyntaxException($this->_('Sorting multi-selection Flex properties is ambiguous'));
		if(in_array($def['kind'], ['file', 'image'], true)) {
			return $this->mediaCount($field, $subfield, $defs) . ($desc ? ' DESC' : ' ASC');
		}
		if($def['kind'] === 'rows') {
			$this->type->storage()->requireRowSchema();
			$scope = $this->rowScope($query, $field, $subfield);
			return "(SELECT COUNT(*) FROM fieldtype_flex_rows AS flex_row WHERE $scope)" . ($desc ? ' DESC' : ' ASC');
		}
		if($def['multiple']) {
			throw new PageFinderSyntaxException($this->_('Sorting multi-selection Flex properties is ambiguous'));
		}
		[, , $typed] = $this->expression($field, $table, $subfield, $def);
		// PageFinder groups by pages.id. The joined Flex table has at most one value per page.
		if($this->type->storage()->isPostgreSQL()) $typed = "any_value($typed)";
		return $typed . ($desc ? ' DESC' : ' ASC');
	}

	/**
	 * Describe searchable properties for the native selector interface.
	 *
	 * @param Field $field Owning Flex field.
	 * @param array $data
	 * @return array
	 */
	public function info(Field $field, array $data = [], ?FlexFieldDefs $definitions = null): array {
		$info = [
			'name'      => $field->name,
			'label'     => $field->label ?: $field->name,
			'input'     => 'text',
			'operators' => self::TEXT_OPERATORS,
			'options'   => [],
			'subfields' => [],
		];
		$page = isset($data['page']) && $data['page'] instanceof Page ? $data['page'] : null;
		$targetInfo = [];
		$inspection = !empty($data['inspection']);
		$discover = function(FlexFieldDefs $defs, bool $root = true) use (&$discover, $page, &$targetInfo, $inspection): array {
			$subfields = [];
			foreach($defs->properties() as $name => $def) {
				if($def['kind'] === 'object') {
					$subfields[$name] = ['name' => $name, 'label' => $def['input']->label ?: $name, 'input' => 'text', 'operators' => [], 'options' => [], 'subfields' => $discover($def['schema'], $root)];
					continue;
				}
				if($def['kind'] === 'rows') {
					$children = [];
					$typeOptions = ['""' => $this->_('No rows')];
					foreach($def['types'] as $type => $typeDefinition) {
						// Native InputfieldSelector inserts option labels without escaping.
						$typeOptions[$type] = $this->wire()->sanitizer->entities($typeDefinition['label']);
						$typeFields = $discover($typeDefinition['schema'], false);
						$typeFields['count'] = [
							'name'      => 'count',
							'label'     => $this->_('Item count'),
							'input'     => 'number',
							'operators' => self::NUMBER_OPERATORS,
							'options'   => [],
							'subfields' => [],
						];
						$children[$type] = [
							'name'      => $type,
							'label'     => $typeDefinition['label'],
							'input'     => 'text',
							'operators' => ['=""', '!=""'],
							'options'   => [],
							'subfields' => $typeFields,
						];
					}
					$children['_type'] = [
						'name'      => '_type',
						'label'     => $this->_('Item type'),
						'input'     => 'select',
						'operators' => ['=', '!='],
						'options'   => $typeOptions,
						'subfields' => [],
					];
					$children['count'] = [
						'name'      => 'count',
						'label'     => $this->_('Item count'),
						'input'     => 'number',
						'operators' => self::NUMBER_OPERATORS,
						'options'   => [],
						'subfields' => [],
					];
					$subfields[$name] = [
						'name'      => $name,
						'label'     => $def['input']->label ?: $name,
						'input'     => 'select',
						'operators' => ['=', '!='],
						'options'   => ['""' => $this->_('No rows')],
						'subfields' => $children,
					];
					continue;
				}
				if(in_array($def['kind'], ['file', 'image'], true)) {
					$subfields[$name] = [
						'name'      => $name,
						'label'     => $def['input']->label ?: $name,
						'input'     => 'select',
						'operators' => ['=', '!='],
						'options'   => ['""' => $this->_('No media')],
						'subfields' => [
							'count' => [
								'name'      => 'count',
								'label'     => $this->_('File count'),
								'input'     => 'number',
								'operators' => self::NUMBER_OPERATORS,
								'options'   => [],
								'subfields' => [],
							],
						],
					];
					continue;
				}
				$numeric = in_array($def['kind'], ['integer', 'float'], true);
				$input = $def['kind'] === 'page' ? 'page' : ($def['kind'] === 'date' ? 'date' : ($numeric ? 'number' : 'text'));
				$options = method_exists($def['input'], 'getOptions') ? $def['input']->getOptions() : [];
				if($def['kind'] === 'page') {
					// InputfieldSelector assumes page subfields are real Field objects
					// unless selector metadata supplies its own selectable options.
					$options = [0 => $this->_('None')];
					foreach($inspection ? [] : $def['input']->getSelectablePages($page ?: $this->wire()->pages->newNullPage(), 'limit=500') as $item) {
						$options[$item->id] = $def['input']->getPageLabel($item);
					}
				} else if($options) {
					$input = 'select';
				}
				$operators = $def['multiple'] || $input === 'select' || $input === 'page' ? ['=', '!='] : ($numeric || $input === 'date' ? self::NUMBER_OPERATORS : self::TEXT_OPERATORS);
				$subfields[$name] = [
					'name'      => $name,
					'label'     => $def['input']->label ?: $name,
					'input'     => $input,
					'operators' => $operators,
					'options'   => $options,
					'subfields' => $root && $def['kind'] === 'page' ? $this->pageTargetInfo($def, $targetInfo) : [],
				];
			}
			return $subfields;
		};
		$tree = $discover($definitions ?? $this->type->getDefinitions($field, $page));
		$flat = [];
		$flatten = function(array $branch, string $prefix = '', string $labelPrefix = '') use (&$flatten, &$flat): void {
			foreach($branch as $name => $descriptor) {
				$path = $prefix === '' ? (string) $name : "$prefix.$name";
				$direct = $descriptor;
				$direct['name'] = $path;
				$localLabel = $descriptor['label'] ?? (string) $name;
				$direct['label'] = $labelPrefix === '' ? $localLabel : "$labelPrefix / $localLabel";
				$direct['subfields'] = [];
				$flat[$path] = $direct;
				if(!empty($descriptor['subfields'])) {
					$flatten($descriptor['subfields'], $path, $direct['label']);
				}
			}
		};
		$flatten($tree);
		// InputfieldSelector renders only this one-level map and looks up a
		// selected dotted suffix directly. Keep the navigable shape separately;
		// nested descriptors here would make core offer unsupported `.id` paths.
		$info['flexTree'] = $tree;
		$info['subfields'] = $flat;
		return $info;
	}
}
