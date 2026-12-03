<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) { http_response_code(404); exit; }

$f = $createField('flex_actions', ['gallery' => [
	'type' => 'image', 'maxFiles' => 2, 'customFields' => ['credit' => ['type' => 'text']],
]]);
$fixture = $trackFile(dirname(__DIR__, 2) . '/.dev/flex-actions.png');
$im = imagecreatetruecolor(60, 40);
imagefilledrectangle($im, 2, 4, 20, 33, imagecolorallocate($im, 230, 93, 12));
imagepng($im, $fixture);
$page = $wire->pages->getFresh($id); $page->of(false);
$value = $page->getUnformatted($f->name);
$value->gallery->add($fixture);
$source = $value->gallery->first();
$source->credit = 'Photo credit';
$page->save($f->name);
$url = $source->url();
$asset = $source->assetId();
$path = $source->filename();

// Exercise the normal native input/action dispatch, not the protected handler in isolation.
$submit = static function(string $action, bool $omitSort = false) use ($f, $wire, $id): array {
	$p = $wire->pages->getFresh($id); $p->of(false);
	$v = $p->getUnformatted($f->name);
	$input = $v->definitions()->getInputfields($v, $f->name . '__', '', $v, null, $f->name)->getChildByName($f->name . '__gallery');
	$post = [FlexPath::controlName($f->name, 'gallery', 'present') => 1];
	foreach(array_values($v->gallery->getArray()) as $index => $file) {
		$key = $input->name . '_' . $file->hash;
		$address = 'gallery.' . $file->assetId();
		if(!$omitSort || $index !== 0) $post['sort_' . $key] = $index;
		$post[FlexPath::controlName($f->name, $address, 'metadata')] = 1;
		$post[FlexPath::inputPrefix($f->name, $address) . 'credit'] = $file->credit;
		if($index === 0) $post['act_' . $key] = $action;
	}
	$input->processInput($wire->wire(new WireInputData($post)));
	return [$p, $input];
};

[$page, $input] = $submit('dup');
$same([], $input->getErrors(), 'Duplicate does not require posted metadata controls for the newly created image');
$copies = $input->value;
$same(2, count($copies), 'native Duplicate appends one owned image');
$assert($copies->last()->assetId() !== $asset && $copies->last()->url() !== $url, 'duplicate owns a distinct file and asset');
$page->save($f->name);
$page = $wire->pages->getFresh($id); $page->of(false);
$same('Photo credit', $page->getUnformatted($f->name)->gallery->last()->credit, 'Duplicate copies custom metadata through the native input pipeline');
[$page, $input] = $submit('dup');
$same(2, count($input->value), 'a submitted Duplicate at capacity is ignored by Core');
[, $incomplete] = $submit('', true);
$assert((bool) $incomplete->getErrors(true), 'missing controls for an existing image still reject incomplete metadata');
$stored = $type->storage()->persisted($page, $f);
$originalHash = hash_file('sha256', $path);

[$page, $input] = $submit('r90');
$same([], $input->getErrors(), 'native rotate executes with custom metadata');
$rotatedHash = hash_file('sha256', $path);
$assert($rotatedHash !== $originalHash, 'rotate edits the original bytes during form processing, before field save');
$same([40, 60], array_slice(getimagesize($path), 0, 2), 'rotation swaps the original dimensions in place');
$trigger = 'flex_action_failure_' . bin2hex(random_bytes(3));
$wire->database->exec("CREATE TRIGGER $trigger BEFORE UPDATE ON fieldtype_flex_assets FOR EACH ROW BEGIN IF NEW.fields_id=" . (int) $f->id . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'; END IF; END");
try {
	$throws(fn() => $page->save($f->name), 'subsequent field save can fail independently of image transformation', \PDOException::class);
} finally {
	$wire->database->exec("DROP TRIGGER $trigger");
}
$same($stored, $type->storage()->persisted($page, $f), 'failed save leaves canonical metadata at its last successful revision');
$same($rotatedHash, hash_file('sha256', $path), 'failed save does not revert the native in-place edit');
[$page, $input] = $submit('');
$original = $input->value->first();
$same([$asset, $url, $path, 'Photo credit'], [$original->assetId(), $original->url(), $original->filename(), $original->credit], 'fresh editor preserves original identity, URL, path and custom metadata');
$record = $type->media()->asset($asset, true);
$same([(int) $page->id, (int) $f->id, 'gallery', 'committed'], [(int) $record['pages_id'], (int) $record['fields_id'], $record['address'], $record['state']], 'native actions retain original page, field and property ownership');
$page->save($f->name);
$actualSize = strlen(file_get_contents($path));
$same($actualSize, $type->storage()->persisted($page, $f)['gallery']['items'][0]['filesize'], 'the next ordinary save records the actual size without reapplying the rotation');
$same($actualSize, json_decode($type->media()->asset($asset, true)['data'], true)['meta']['filesize'], 'ownership metadata follows the same successful save');
