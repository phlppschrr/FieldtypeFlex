<?php namespace ProcessWire;

/**
 * Preserve staged filesystem ownership across a caller's SQLite rollback.
 *
 * SQLite cannot commit a second writer to the site database. Before touching bytes, persist
 * the staging command in a small independent database beside it. Apply the same command and
 * its random receipt together in the site transaction. A rollback (including to a savepoint)
 * drops both; the next access replays it. Only a receipt already committed BEFORE recovery
 * permits removing the command. No scanning page files or guessing their owners.
 *
 * The ProcessWire SQLite writer transaction is always acquired before modifying the sidecar.
 * Normal autocommit staging needs neither a sidecar write nor a receipt.
 * @internal
 */
final class FlexSQLiteMediaJournal {
	private ?\PDO $side = null;
	private string $path;

	public function __construct(private FieldtypeFlex $type) {
		$this->path = WireDatabaseDialectSQLite::databaseFile($type->wire()->config) . '.flex-staging.sqlite';
	}

	private function side(): \PDO {
		if($this->side) return $this->side;
		$pdo = new \PDO('sqlite:' . $this->path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
		if(!chmod($this->path, 0600)) throw new WireException('Cannot protect SQLite media staging journal');
		$pdo->exec('PRAGMA synchronous=FULL');
		$pdo->exec('CREATE TABLE IF NOT EXISTS intents (seq INTEGER PRIMARY KEY, token TEXT NOT NULL UNIQUE, command TEXT NOT NULL, args TEXT NOT NULL)');
		return $this->side = $pdo;
	}

	/** Replay in order; an active caller transaction may itself be rolled back again. */
	public function recover(): bool {
		if(!$this->side && !is_file($this->path)) return false;
		$side = $this->side();
		$last = $side->query('SELECT token FROM intents ORDER BY seq DESC LIMIT 1')->fetchColumn();
		if(!$last) return false;
		$db = $this->type->wire()->database;
		$owned = !$db->inTransaction();
		if(!$owned) {
			// Commands are applied in order. A savepoint rollback rewinds receipts as well.
			$lastReceipt = $db->pdo('writer')->prepare('SELECT 1 FROM fieldtype_flex_receipts WHERE token=?');
			$lastReceipt->execute([$last]);
			if($lastReceipt->fetchColumn()) return false;
		}
		return $this->type->storage()->atomic(function() use ($db, $side, $owned) {
			$changed = false;
			$pdo = $db->pdo('writer');
			$receipt = $pdo->prepare('SELECT 1 FROM fieldtype_flex_receipts WHERE token=?');
			$ack = $pdo->prepare('INSERT INTO fieldtype_flex_receipts (token) VALUES (?)');
			$prune = $side->prepare('DELETE FROM intents WHERE token=?');
			$forget = $pdo->prepare('DELETE FROM fieldtype_flex_receipts WHERE token=?');
			$rows = $side->query('SELECT * FROM intents ORDER BY seq')->fetchAll(\PDO::FETCH_ASSOC);
			foreach($rows as $row) {
				$key = [$row['token']];
				$receipt->execute($key);
				$done = $receipt->fetchColumn();
				$receipt->closeCursor();
				if(!$done) {
					FlexMedia::writeJournalRecord($db, $row['command'], json_decode($row['args'], true, 64, JSON_THROW_ON_ERROR));
					$ack->execute($key);
					$changed = true;
				} else if($owned) {
					// Receipt was durable before our transaction. Forget the sidecar FIRST so a crash
					// cannot replay an already consumed reservation (e.g. after a rename).
					$prune->execute($key);
					$forget->execute($key);
				}
			}
			// A crash just after pruning may strand a harmless receipt, never an unapplied
			// command. Reclaim such receipts when the sidecar has drained.
			if($owned && !$side->query('SELECT 1 FROM intents LIMIT 1')->fetchColumn()) {
				$pdo->exec('DELETE FROM fieldtype_flex_receipts');
			}
			return $changed;
		});
	}

	public function write(string $command, array $args): void {
		$db = $this->type->wire()->database;
		$outer = $db->inTransaction();
		$this->type->storage()->atomic(function() use ($db, $command, $args, $outer) {
			// Recovery and reservation share the site writer lock; another process cannot leave
			// an uncommitted reservation between the two, even for an ordinary autocommit upload.
			$this->recover();
			FlexMedia::writeJournalRecord($db, $command, $args);
			if(!$outer) return;
			$token = bin2hex(random_bytes(16));
			$db->pdo('writer')->prepare('INSERT INTO fieldtype_flex_receipts (token) VALUES (?)')->execute([$token]);
			$this->side()->prepare('INSERT INTO intents (token,command,args) VALUES (?,?,?)')
				->execute([$token, $command, json_encode($args, JSON_THROW_ON_ERROR)]);
		});
	}
}
