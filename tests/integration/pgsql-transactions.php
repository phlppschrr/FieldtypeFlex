<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// A second editor on a separate ProcessWire session and PostgreSQL connection.
if(realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
	if(($argv[1] ?? '') !== 'editor' || count($argv) !== 4) exit(2);
	require dirname(__DIR__, 2) . '/scripts/bootstrap.php';
	[$id, $name] = array_slice($argv, 2);
	$page = wire()->pages->get((int) $id);
	$page->of(false);
	$flex = $page->getUnformatted($name);
	$field = wire()->fields->get($name);
	$flex->expectedRevision(FlexStorage::revision($field->type->storage()->persisted($page, $field)));
	$flex->headline = 'Second editor';
	echo (int) wire()->database->pdo('writer')->query('SELECT pg_backend_pid()')->fetchColumn() . "\n";
	fflush(STDOUT);
	if(trim((string) fgets(STDIN)) !== 'save') exit(2);
	try {
		$page->save($name);
		echo "saved\n";
	} catch(WireException $error) {
		echo $error->getMessage() . "\n";
	}
	exit(0);
}

if(!isset($wire, $type, $assert, $createField) || !$type->storage()->isPostgreSQL()) return;
$field = $createField('pgsql_first_save', ['headline' => ['type' => 'text']]);
$store = $type->storage();
$name = $field->name;
$same([], $store->persisted($page, $field), 'editors begin with no persisted Flex document');
$db = $wire->database;
$pdo = $db->pdo('writer');
$pid = (int) $pdo->query('SELECT pg_backend_pid()')->fetchColumn();
$editor = proc_open([PHP_BINARY, __FILE__, 'editor', $page->id, $name],
	[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
if(!is_resource($editor)) throw new \RuntimeException('Cannot start the second PostgreSQL editor');
try {
	stream_set_timeout($pipes[1], 20);
	$otherPID = (int) fgets($pipes[1]);
	$assert($otherPID > 0 && $otherPID !== $pid, 'second editor read the blank revision through a separate connection');
	$first = $page->getUnformatted($name);
	$first->expectedRevision(FlexStorage::revision($store->persisted($page, $field)));
	$first->headline = 'First editor';
	$db->beginTransaction();
	$page->save($name);
	fwrite($pipes[0], "save\n");
	fflush($pipes[0]);
	$stmt = $pdo->prepare('SELECT CAST(? AS integer) = ANY(pg_blocking_pids(?))');
	$blocked = false;
	for($attempt = 0; $attempt < 120; $attempt++) {
		$stmt->execute([$pid, $otherPID]);
		if($stmt->fetchColumn()) {
			$blocked = true;
			break;
		}
		usleep(25000);
	}
	$assert($blocked, 'second initial save waits on the first transaction in PostgreSQL');
	$db->commit();

	$answer = trim((string) fgets($pipes[1]));
	$assert(str_contains($answer, 'changed before the save completed'), 'stale initial edit reports a revision conflict: ' . $answer);
	$same('First editor', $wire->pages->getFresh($page->id)->getUnformatted($name)->headline, 'the first committed content survives the waiting save');
} finally {
	if($db->inTransaction()) $db->rollBack();
	if(proc_get_status($editor)['running']) proc_terminate($editor);
	foreach($pipes as $pipe) fclose($pipe);
	proc_close($editor);
}
