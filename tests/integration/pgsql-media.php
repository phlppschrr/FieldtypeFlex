<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($wire, $type, $assert, $createField)) { http_response_code(404); exit; }
if(!$type->storage()->isPostgreSQL()) return;
$type->storage()->install();
$assert($wire->database->tableExists('fieldtype_flex_assets'), 're-running storage setup preserves the PostgreSQL registry and its indexes');

$field = $createField('pgsql_media_journal', ['docs' => ['type' => 'file', 'extensions' => 'txt']]);
$source = $trackFile(dirname(__DIR__, 2) . '/.dev/pgsql-media-' . bin2hex(random_bytes(6)) . '.txt');
file_put_contents($source, 'PostgreSQL staged bytes');
$db = $wire->database;
$media = $type->media();
$options = $wire->config->dbOptions;
$optionsWithPersistent = $options;
$optionsWithPersistent['pgsql'][\PDO::ATTR_PERSISTENT] = true;
$main = $db->pdo('writer');
$mainPID = (int) $main->query('SELECT pg_backend_pid()')->fetchColumn();
$wire->config->dbOptions = $optionsWithPersistent;
$db->beginTransaction();
try {
	$page->of(false);
	$files = $page->getUnformatted($field->name)->docs;
	$files->add($source);
	$file = $files->last();
	$stage = (new \ReflectionClass($media))->getProperty('stagingDatabase')->getValue($media)->pdo('writer');
	$assert($stage !== $main && (int) $stage->query('SELECT pg_backend_pid()')->fetchColumn() !== $mainPID, 'journal uses a separate PostgreSQL session');
	$assert(!$stage->getAttribute(\PDO::ATTR_PERSISTENT), 'dialect-specific PDO options cannot make journal persistent');
	$throws(fn() => $media->reserve($files, bin2hex(random_bytes(16)), $file->basename()),
		'PostgreSQL rejects a second reservation for the same page/basename', \PDOException::class, '1062');
	$same('staged', $media->assetByName($page, $file->basename())['state'], 'failed staging statement leaves the journal usable');
	$assert($db->inTransaction() && (int) $main->query('SELECT 1')->fetchColumn() === 1,
		'journal constraint failure leaves the outer PostgreSQL transaction usable');

	$throws(fn() => $type->storage()->atomic(static fn() => $main->exec('SELECT 1/0')),
		'nested Flex transaction preserves the original statement error after PostgreSQL aborts a savepoint',
		\PDOException::class, 'division by zero');
	$same(1, (int) $main->query('SELECT 1')->fetchColumn(), 'caller can continue after native PostgreSQL statement abort');
	$page->save($field->name);
} finally {
	$db->rollBack();
	$wire->config->dbOptions = $options;
}
$same(0, count($wire->pages->getFresh($page->id)->getUnformatted($field->name)->docs), 'outer rollback keeps canonical media empty');
$same('staged', $media->asset($file->assetId(), true)['state'], 'journal ownership survives an outer rollback');
$same('PostgreSQL staged bytes', file_get_contents($file->filename()), 'staged bytes survive an outer rollback');
$media->abandon($file->assetId());
$assert(!is_file($file->filename()), 'normal collector removes the rolled-back staged original');
