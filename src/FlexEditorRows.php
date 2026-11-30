<?php namespace ProcessWire;

/** Keep stored rows with unavailable types outside the editable PageEdit value. @internal */
final class FlexEditorRows {
	public static function editable(array $raw, FlexFieldDefs $defs, array &$unavailable, string $prefix = ''): array {
		$raw = $defs->migrate($raw);
		foreach($defs->properties() as $name => $def) {
			$value = $raw[$name] ?? null;
			if(!is_array($value)) continue;
			$path = $prefix . $name;
			if($def['kind'] === 'object' && is_array($value['values'] ?? null)) {
				$raw[$name]['values'] = self::editable($value['values'], $def['schema'], $unavailable, "$path.");
			}
			if($def['kind'] !== 'rows' || ($value['_flex'] ?? '') !== FlexStorage::ROWS_FORMAT
				|| !is_array($value['items'] ?? null) || !array_is_list($value['items'])) continue;
			foreach($value['items'] as $ordinal => $row) {
				$type = $row['type'] ?? null;
				if(!is_string($type) || !is_array($row['values'] ?? null)) continue;
				if(!isset($def['types'][$type])) {
					$unavailable["$path.$type"] = true;
					unset($raw[$name]['items'][$ordinal]);
					continue;
				}
				$raw[$name]['items'][$ordinal]['values'] = self::editable($row['values'], $def['types'][$type]['schema'], $unavailable, "$path.$type.");
			}
			$raw[$name]['items'] = array_values($raw[$name]['items']);
		}
		return $raw;
	}

	/** Restore unavailable rows from the stored document without re-encoding their contents as arrays. */
	public static function merge(string $data, \stdClass $stored, FlexFieldDefs $defs): string {
		$edited = json_decode($data, false, FlexPath::JSON_DEPTH, JSON_THROW_ON_ERROR);
		if(!self::restore($edited, $stored, $defs)) return $data;
		return json_encode($edited, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, FlexPath::JSON_DEPTH);
	}

	private static function restore(\stdClass $edited, \stdClass $stored, FlexFieldDefs $defs): bool {
		$restored = false;
		foreach($defs->properties() as $name => $def) {
			$before = $stored->$name ?? null;
			foreach($def['renamedFrom'] as $old) $before ??= $stored->$old ?? null;
			$after = $edited->$name ?? null;
			if(!$before instanceof \stdClass || !$after instanceof \stdClass) continue;
			if($def['kind'] === 'object' && ($before->_flex ?? '') === FlexStorage::OBJECT_FORMAT
				&& ($before->values ?? null) instanceof \stdClass && ($after->values ?? null) instanceof \stdClass) {
				$restored = self::restore($after->values, $before->values, $def['schema']) || $restored;
			}
			if($def['kind'] !== 'rows' || ($before->_flex ?? '') !== FlexStorage::ROWS_FORMAT
				|| ($after->_flex ?? '') !== FlexStorage::ROWS_FORMAT || !is_array($before->items ?? null)) continue;
			$previous = array_column($before->items, null, 'id');
			$editedIds = array_fill_keys(array_column($after->items, 'id'), true);
			foreach($after->items as $row) {
				$baseline = $previous[$row->id] ?? null;
				if(isset($def['types'][$row->type]) && $baseline && $baseline->type === $row->type
					&& ($baseline->values ?? null) instanceof \stdClass) {
					$restored = self::restore($row->values, $baseline->values, $def['types'][$row->type]['schema']) || $restored;
				}
			}
			// Keep unavailable rows at their stored positions when possible.
			$items = [];
			$editable = 0;
			foreach($before->items as $row) {
				if(!isset($def['types'][$row->type])) {
					if(!isset($editedIds[$row->id])) {
						$items[] = $row;
						$restored = true;
					}
				} else if(isset($after->items[$editable])) {
					$items[] = $after->items[$editable++];
				}
			}
			$after->items = array_merge($items, array_slice($after->items, $editable));
		}
		return $restored;
	}
}
