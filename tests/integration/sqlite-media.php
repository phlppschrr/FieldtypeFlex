<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// A separate, killable PHP request. Bootstrap only the guarded repository fixture.
if(realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
	if(($argv[1] ?? '') !== 'writer' || count($argv) !== 5) exit(2);
	require dirname(__DIR__, 2) . '/scripts/bootstrap.php';
	[$id, $name, $source] = array_slice($argv, 2);
	$page = wire()->pages->get((int) $id);
	$page->of(false);
	echo "ready\n"; fflush(STDOUT);
	$mode = trim((string) fgets(STDIN));
	if(!in_array($mode, ['commit', 'hold'], true)) exit(2);
	wire()->database->beginTransaction();
	$files = $page->getUnformatted($name)->docs;
	$files->add($source);
	$file = $files->last();
	$page->save($name);
	if($mode === 'commit') wire()->database->commit();
	echo json_encode([$file->assetId(), $file->basename()], JSON_THROW_ON_ERROR) . "\n";
	fflush(STDOUT);
	fgets(STDIN); // parent kills this process; never run finished hooks
	exit(3);
}

if(!isset($wire, $type, $assert, $createField) || !$type->storage()->isSQLite()) return;
$field = $createField('sqlite_crash_media', ['docs' => ['type' => 'file', 'extensions' => 'txt']]);
$source = $trackFile(dirname(__DIR__, 2) . '/.dev/sqlite-journal-' . bin2hex(random_bytes(6)) . '.txt');
file_put_contents($source, 'staged bytes');
$workers = [];
$start = static function() use (&$workers, $id, $field, $source): array {
	$p = proc_open([PHP_BINARY, __FILE__, 'writer', $id, $field->name, $source],
		[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
	if(!is_resource($p)) throw new \RuntimeException('Cannot start SQLite journal fixture process');
	$workers[] = [$p, $pipes];
	stream_set_timeout($pipes[1], 20);
	if(trim((string) fgets($pipes[1])) !== 'ready') throw new \RuntimeException('SQLite journal fixture did not boot');
	return [$p, $pipes];
};
$stop = static function($p, $pipes) {
	if(!is_resource($p)) return;
	proc_terminate($p, 9);
	foreach($pipes as $pipe) if(is_resource($pipe)) fclose($pipe);
	proc_close($p);
};
try {
	[$one, $a] = $start();
	[$two, $b] = $start();
	fwrite($a[0], "hold\n"); fflush($a[0]);
	[$idA, $nameA] = json_decode((string) fgets($a[1]), true, 8, JSON_THROW_ON_ERROR);
	fwrite($b[0], "commit\n"); fflush($b[0]);
	$read = [$b[1]];
	$write = $except = null;
	$same(0, stream_select($read, $write, $except, 0, 100000), 'second writer cannot finish while the first site transaction is held');
	$stop($one, $a);
	[$idB, $nameB] = json_decode((string) fgets($b[1]), true, 8, JSON_THROW_ON_ERROR);
	$stop($two, $b); // receipt committed, but sidecar pruning has not run
	$same('staged', $type->media()->asset($idA, true)['state'], 'rollback after hard-kill recovers only staged ownership');
	$same('committed', $type->media()->asset($idB, true)['state'], 'commit before hard-kill is acknowledged without replay');
	$assert($nameA !== $nameB, 'competing upload has a different physical basename');
	$path = $page->filesManager()->path();
	$same('staged bytes', file_get_contents($path . $nameA), 'abandoned stage bytes remain registered');
	$same('staged bytes', file_get_contents($path . $nameB), 'committed upload survives journal recovery');
	$same([$idB], array_column($wire->pages->getFresh($id)->getUnformatted($field->name)->docs->rawArray()['items'], 'id'), 'canonical field contains exactly the committed upload');
	$wire->database->prepare('UPDATE fieldtype_flex_assets SET expires=1 WHERE asset_id=?')->execute([$idA]);
	$type->media()->collect(100, $page, $field);
	$type->media()->collect(100, $page, $field);
	$assert(!is_file($path . $nameA) && is_file($path . $nameB), 'repeat cleanup removes only the abandoned upload');
	$same(null, $type->media()->asset($idA, true), 'retired intents cannot resurrect a collected reservation');

	$db = $wire->database;
	$db->beginTransaction();
	try {
		$db->exec('SAVEPOINT before_flex_stage');
		$fresh = $wire->pages->getFresh($id);
		$fresh->of(false);
		$files = $fresh->getUnformatted($field->name)->docs;
		$files->add($source);
		$draft = $files->last();
		$db->exec('ROLLBACK TO SAVEPOINT before_flex_stage');
		$same('staged', $type->media()->asset($draft->assetId(), true)['state'], 'staging survives rollback to a user savepoint inside the still-active transaction');
	} finally {
		$db->rollBack();
	}
	$type->media()->abandon($draft->assetId());
	$assert(!is_file($draft->filename()) && is_file($path . $nameB), 'savepoint recovery does not claim another original');
} finally {
	foreach($workers as [$p, $pipes]) $stop($p, $pipes);
}
