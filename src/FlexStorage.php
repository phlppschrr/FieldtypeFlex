<?php namespace ProcessWire;

/** Canonical field persistence and rebuildable, portable row projection. * @internal
 */
class FlexStorage extends Wire {
	public const ROWS_FORMAT = 'rows:1';
	public const OBJECT_FORMAT = 'object:1';
	public const FILES_FORMAT = 'files:1';
	public const IMAGES_FORMAT = 'images:1';
	private static int $savepoint = 0;
	private FieldtypeFlex $type;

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

	/** Whether the installed ProcessWire site uses its SQLite dialect. */
	public function isSQLite(): bool {
		return $this->wire()->config->dbType === 'sqlite';
	}

	/** Whether the installed ProcessWire site uses its PostgreSQL dialect. */
	public function isPostgreSQL(): bool {
		return $this->wire()->config->dbType === 'pgsql';
	}

	/** Require the supported Core database dialects and baseline. */
	public function requireSupportedDatabase(): void {
		$config = $this->wire()->config;
		if($config->dbType && !in_array($config->dbType, ['mysql', 'sqlite', 'pgsql'], true)) {
			throw new WireException($this->_('FieldtypeFlex requires MySQL, MariaDB, SQLite or PostgreSQL'));
		}
		if(($this->isSQLite() || $this->isPostgreSQL()) && version_compare($config->version, '3.0.278', '<')) {
			throw new WireException($this->_('FieldtypeFlex on SQLite or PostgreSQL requires ProcessWire 3.0.278 or newer'));
		}
	}

	/** SQLite's Core-managed BEGIN IMMEDIATE already holds the database write lock. */
	public function lockSuffix(bool $lock = true): string {
		if(!$lock) return '';
		if(!$this->isSQLite()) return ' FOR UPDATE';
		if(!$this->wire()->database->inTransaction()) {
			throw new WireException($this->_('A Flex locking read requires an active write transaction'));
		}
		return '';
	}

	/**
	 * Module installation/upgrade only: never run DDL inside a field-save transaction.
	 *
	 * @return void
	 */
	public function install(): void {
		$this->requireSupportedDatabase();
		$db = $this->wire()->database;
		if($db->inTransaction()) {
			throw new WireException($this->_('Install Flex storage outside a database transaction'));
		}
		// PostgreSQL's Core translator creates indexes as separate statements.
		// Skip translated DDL for existing tables when installing/upgrading again.
		if(!$db->tableExists('fieldtype_flex_rows')) {
			$db->exec('CREATE TABLE IF NOT EXISTS fieldtype_flex_rows (
            fields_id INT UNSIGNED NOT NULL, pages_id INT UNSIGNED NOT NULL,
            set_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            set_name LONGTEXT NOT NULL, row_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            row_type VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            schema_path LONGTEXT NOT NULL, schema_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            row_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            parent_row_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            ordinal INT UNSIGNED NOT NULL, data LONGTEXT NOT NULL,
            PRIMARY KEY(fields_id,pages_id,set_key,row_id), KEY page_owner(pages_id,fields_id),
            KEY row_type_owner(fields_id,pages_id,set_key,row_type),
            UNIQUE KEY row_identity(fields_id,pages_id,row_key),
            KEY schema_owner(fields_id,pages_id,schema_key,row_type),
            KEY parent_owner(fields_id,pages_id,parent_row_key,schema_key,row_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
		}
		if(!$db->tableExists('fieldtype_flex_assets')) {
			$db->exec('CREATE TABLE IF NOT EXISTS fieldtype_flex_assets (
            asset_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            fields_id INT UNSIGNED NOT NULL, pages_id INT UNSIGNED NOT NULL,
            address LONGTEXT NOT NULL, basename VARCHAR(255) NOT NULL,
            state VARCHAR(16) CHARACTER SET ascii NOT NULL,
            draft CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
            expires INT UNSIGNED NOT NULL DEFAULT 0, data LONGTEXT NOT NULL,
            PRIMARY KEY(asset_id), UNIQUE KEY page_basename(pages_id,basename),
            KEY owner_state(fields_id,pages_id,state), KEY expiry(state,expires)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
		}
		if($this->isSQLite()) {
			$db->exec('CREATE TABLE IF NOT EXISTS fieldtype_flex_receipts (token CHAR(32) NOT NULL PRIMARY KEY)');
		}
	}

	/**
	 * Run an operation in an owned transaction or a nested savepoint.
	 *
	 * @template T
	 * @param callable(): T $operation Operation performed in the transaction or savepoint.
	 * @return T
	 * @throws WireException
	 */
	public function atomic(callable $operation) {
		$db = $this->wire()->database;
		$own = !$db->inTransaction();
		$point = 'flex_' . ++self::$savepoint;
		// In PostgreSQL even ROLLBACK TO must bypass the dialect's per-statement savepoint.
		$coreSavepoints = $this->isPostgreSQL();
		if($own) {
			$db->beginTransaction();
		} else if($coreSavepoints) {
			$db->savepointCreate($point);
		} else {
			$db->exec("SAVEPOINT $point");
		}
		try {
			$result = $operation();
			if($own) {
				$db->commit();
			} else if($coreSavepoints) {
				if(!$db->savepointRelease($point)) throw new WireException($this->_('Unable to release the Flex savepoint'));
			} else {
				$db->exec("RELEASE SAVEPOINT $point");
			}
			return $result;
		} catch(\Throwable $error) {
			if($db->inTransaction()) {
				if($own) {
					$db->rollBack();
				} else if($coreSavepoints) {
					$db->savepointRollback($point); // Core also releases the savepoint
				} else {
					$db->exec("ROLLBACK TO SAVEPOINT $point");
					$db->exec("RELEASE SAVEPOINT $point");
				}
			}
			throw $error;
		}
	}

	/**
	 * Require a transactional table for atomic structured field persistence.
	 *
	 * @param Field $field Owning Flex field.
	 * @return void
	 * @throws WireException
	 */
	public function requireTransactional(Field $field): void {
		$this->requireRowSchema();
		$db = $this->wire()->database;
		$this->requireSupportedDatabase();
		$embeddedOrPg = $this->isSQLite() || $this->isPostgreSQL();
		$transactional = $db->supportsTransaction($field->table) && (!$embeddedOrPg || $db->tableExists($field->table));
		// Core 3.0.259 reads only lowercase 'engine', although PDO normally
		// returns 'Engine'. Keep the pre-dialect InnoDB check exact.
		if(!$transactional && !method_exists($db, 'dialect')) {
			$query = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table');
			$query->execute(['table' => $field->table]);
			$transactional = strcasecmp((string) $query->fetchColumn(), 'InnoDB') === 0;
		}
		if(!$transactional) {
			throw new WireException($embeddedOrPg
				? $this->_('The Flex field table is missing')
				: $this->_('Structured Flex values require an InnoDB field table'));
		}
	}

	/**
	 * Read canonical field JSON, optionally locking the field row.
	 *
	 * @param Page $page Owning page.
	 * @param Field $field Owning Flex field.
	 * @param bool $lock Lock the record within the current transaction.
	 * @return array
	 */
	public function persisted(Page $page, Field $field, bool $lock = false): array {
		$data = $this->readDocument($page, $field, $lock);
		if($data === false || $data === '') {
			return [];
		}
		$raw = json_decode($data, true, FlexPath::JSON_DEPTH, JSON_THROW_ON_ERROR);
		if(!is_array($raw)) {
			throw new WireException($this->_('Invalid canonical Flex JSON'));
		}
		return $raw;
	}

	/** Read exact stored JSON shape, optionally locking the field row in the caller’s transaction. @internal */
	public function document(Page $page, Field $field, bool $lock = false): \stdClass {
		$json = $this->readDocument($page, $field, $lock);
		$document = json_decode($json === false || $json === '' ? '{}' : $json, false, FlexPath::JSON_DEPTH, JSON_THROW_ON_ERROR);
		if(!$document instanceof \stdClass) throw new WireException('Stored Flex data must be a JSON object');
		return $document;
	}

	/** Fetch the canonical bytes and serialize concurrent first writes on PostgreSQL. */
	private function readDocument(Page $page, Field $field, bool $lock): string|false {
		$db = $this->wire()->database;
		$table = $db->escapeTable($field->table);
		$query = $db->prepare("SELECT data FROM `$table` WHERE pages_id=:page" . $this->lockSuffix($lock));
		$args = ['page' => $page->id];
		$query->execute($args);
		$data = $query->fetchColumn();
		$query->closeCursor();
		if($data === false && $lock && $this->isPostgreSQL()) {
			// FOR UPDATE on a missing field row holds no lock. Use the existing owner
			// row to serialize first inserts; another writer may have inserted while we waited.
			$owner = $db->prepare('SELECT id FROM pages WHERE id=:page FOR UPDATE');
			$owner->execute($args);
			$owner->closeCursor();
			$query->execute($args);
			$data = $query->fetchColumn();
			$query->closeCursor();
		}
		return $data;
	}

	/**
	 * Replace searchable row projections from canonical values in the same transaction.
	 *
	 * @param Page $page Owning page.
	 * @param Field $field Owning Flex field.
	 * @param array $raw Unformatted persisted values.
	 * @return void
	 */
	public function projectRows(Page $page, Field $field, array $raw): void {
		$this->requireRowSchema();
		$db = $this->wire()->database;
		$delete = $db->prepare("DELETE FROM fieldtype_flex_rows WHERE fields_id=:field AND pages_id=:page");
		$delete->execute(['field' => $field->id, 'page' => $page->id]);
		$insert = $db->prepare("INSERT INTO fieldtype_flex_rows (fields_id,pages_id,set_key,set_name,schema_key,schema_path,row_key,parent_row_key,row_id,row_type,ordinal,data) VALUES (:field,:page,:key,:name,:schema_key,:schema,:row_key,:parent,:id,:type,:sort,:data)");
		foreach(self::projection($raw) as $row) {
			$insert->execute(['field' => $field->id, 'page' => $page->id] + $row);
		}
	}

	/** The single derivation used by writes and read-only consistency checks. @internal */
	public static function projection(array $raw): \Generator {
		$visible = ['' => true];
		foreach(FlexPath::rows($raw) as $entry) {
			$visible[$entry['address']] = $visible[$entry['parent']] && !FlexPath::rowHidden($entry['row']);
			if(!$visible[$entry['address']]) continue;
			yield [
				'key' => hash('sha256', $entry['set']), 'name' => $entry['set'],
				'schema_key' => hash('sha256', $entry['schema']), 'schema' => $entry['schema'],
				'row_key' => hash('sha256', $entry['address']),
				'parent' => $entry['parent'] === '' ? '' : hash('sha256', $entry['parent']),
				'id' => $entry['row']['id'], 'type' => $entry['row']['type'],
				'sort' => $entry['ordinal'], 'data' => self::encode($entry['data']),
			];
		}
	}

	/**
	 * Validate the installed row schema before indexed queries and writes.
	 *
	 * @return void
	 */
	public function requireRowSchema(): void {
		$columns = $this->wire()->database->getColumns('fieldtype_flex_rows');
		foreach(['row_type', 'schema_path', 'schema_key', 'row_key', 'parent_row_key'] as $column) {
			if(!in_array($column, $columns, true)) {
				throw new WireException($this->_('The Flex row index schema is invalid. Repair the module installation before saving or querying Flex fields.'));
			}
		}
	}

	/**
	 * Remove searchable row projections for one page and field.
	 *
	 * @param Page $page Owning page.
	 * @param Field $field Owning Flex field.
	 * @return void
	 */
	public function deleteProjection(Page $page, Field $field): void {
		$q = $this->wire()->database->prepare('DELETE FROM fieldtype_flex_rows WHERE fields_id=:field AND pages_id=:page');
		$q->execute([
			'field' => $field->id,
			'page'  => $page->id,
		]);
	}

	/**
	 * Rebuild row and search projections atomically for a bounded batch of saved pages.
	 *
	 * @param Field $field Owning Flex field.
	 * @param int $after Resume after this page ID.
	 * @param int $limit Maximum number of records to process.
	 * @return array
	 */
	public function rebuildRows(Field $field, int $after = 0, int $limit = 100): array {
		if(!$field->id || !$field->type instanceof FieldtypeFlex || $limit < 1 || $limit > 1000) {
			throw new WireException($this->_('Invalid Flex repair request'));
		}
		$table = $this->wire()->database->escapeTable($field->table);
		$q = $this->wire()->database->prepare("SELECT pages_id FROM `$table` WHERE pages_id>:after ORDER BY pages_id LIMIT $limit");
		$q->execute(['after' => $after]);
		$count = 0;
		$last = $after;
		foreach($q->fetchAll(\PDO::FETCH_COLUMN) as $id) {
			$page = $this->wire()->pages->get((int) $id);
			if(!$page->id) {
				continue;
			}
			$this->atomic(function() use ($page, $field) {
				$raw = $this->persisted($page, $field, true);
				$this->projectRows($page, $field, $raw);
				$table = $this->wire()->database->escapeTable($field->table);
				$update = $this->wire()->database->prepare("UPDATE `$table` SET search=:search WHERE pages_id=:page");
				$update->execute(['search' => self::search($raw), 'page' => $page->id]);
			});
			$last = (int) $id;
			++$count;
		}
		return [
			'count'      => $count,
			'lastPageId' => $last,
		];
	}

	/**
	 * Encode canonical JSON while retaining object-shaped property maps.
	 *
	 * @param array $raw Unformatted persisted values.
	 * @return string
	 */
	public static function encode(array $raw): string {
		$convert = static function($value, int $depth = 0) use (&$convert) {
			if($depth > FlexPath::MAX_JSON_DEPTH) {
				throw new WireException(__('Flex JSON tree is cyclic or exceeds the platform depth budget'));
			}
			if(!is_array($value)) {
				return $value;
			}
			// Rebuild rather than mutate copies: rawProperty() can leave PHP
			// references inside a nested envelope during a selective file save.
			$result = [];
			$envelope = in_array($value['_flex'] ?? '', [self::ROWS_FORMAT, self::FILES_FORMAT, self::IMAGES_FORMAT], true);
			foreach($value as $key => $item) {
				if(($value['_flex'] ?? '') === self::OBJECT_FORMAT && $key === 'values') {
					$result[$key] = (object) $convert($item, $depth + 1);
				} else if($envelope && $key === 'items') {
					$items = [];
					foreach($item as $index => $entry) {
						$map = [];
						foreach($entry as $name => $leaf) {
							$map[$name] = $name === 'values' ? (object) $convert($leaf, $depth + 3) : $convert($leaf, $depth + 3);
						}
						$items[$index] = $map;
					}
					$result[$key] = $items;
				} else {
					$result[$key] = $convert($item, $depth + 1);
				}
			}
			return $result;
		};
		return json_encode((object) array_map($convert, $raw), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, FlexPath::JSON_DEPTH);
	}

	/** Sort decoded JSON object keys recursively while preserving list order and value types. */
	public static function sortJson(mixed $value): mixed {
		if($value instanceof \stdClass) {
			$properties = get_object_vars($value);
			ksort($properties, SORT_STRING);
			return (object) array_map([self::class, 'sortJson'], $properties);
		}
		return is_array($value) ? array_map([self::class, 'sortJson'], $value) : $value;
	}

	/**
	 * Object key order is insignificant; collection order and JSON value types are not.
	 *
	 * @param array $raw Unformatted persisted values.
	 * @return string
	 */
	public static function revision(array $raw): string {
		$document = json_decode(self::encode($raw), false, FlexPath::JSON_DEPTH, JSON_THROW_ON_ERROR);
		return hash('sha256', json_encode(self::sortJson($document), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	/**
	 * Collect logical content for whole-field text search without including schema keys.
	 *
	 * @param array $raw Unformatted persisted values.
	 * @return string
	 */
	public static function search(array $raw): string {
		$terms = [];
		$walk = static function($value) use (&$walk, &$terms): void {
			if(is_array($value)) {
				if(($value['_flex'] ?? '') === self::OBJECT_FORMAT) {
					$walk($value['values']);
					return;
				}
				if(($value['_flex'] ?? '') === FlexStorage::ROWS_FORMAT) {
					foreach($value['items'] as $row) {
						if(!FlexPath::rowHidden($row)) $walk($row['values']);
					}
					return;
				}
				if(in_array($value['_flex'] ?? '', [FlexStorage::FILES_FORMAT, FlexStorage::IMAGES_FORMAT], true)) {
					foreach($value['items'] as $item) {
						foreach(['basename', 'description', 'tags'] as $key) {
							$walk($item[$key] ?? '');
						}
					}
					return;
				}
				foreach($value as $item) {
					$walk($item);
				}
			} else if(is_scalar($value) && (string) $value !== '') {
				$terms[] = (string) $value;
			}
		};
		$walk($raw);
		return implode(' ', $terms);
	}
}
