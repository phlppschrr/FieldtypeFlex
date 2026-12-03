<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) {
	http_response_code(404);
	exit;
}

$media = $createField('flex_variations', [
	'heading' => ['type' => 'text'],
	'hero' => ['type' => 'image'],
	'blocks' => [
		'type' => 'rows',
		'types' => ['image' => ['children' => ['photo' => ['type' => 'image', 'maxFiles' => 1]]]],
	],
]);
$page = $wire->pages->getFresh($id);
$page->of(false);
$value = $page->getUnformatted($media->name);
$fixture = $trackFile(dirname(__DIR__, 2) . '/.dev/flex-variation-fixture.png');
$image = imagecreatetruecolor(80, 60);
imagepng($image, $fixture);
imagedestroy($image);
$value->hero->add($fixture);
$row = $value->blocks->addRow('image');
$row->photo->add($fixture);
$page->save($media->name);
// Compare unrelated filedata against a real native Image field and an existing crop.
$native = $wire->wire(new Field());
$native->name = 'flex_native_crop_' . bin2hex(random_bytes(4));
$native->type = $wire->modules->get('FieldtypeImage');
$temporaryFields[] = $native;
$wire->fields->save($native);
$template->fieldgroup->add($native);
$template->fieldgroup->save();
$page->getUnformatted($native->name)->add($fixture);
$page->save($native->name);
$flexImage = $value->hero->first();
$nativeImage = $page->getUnformatted($native->name)->first();
$nativePath = $nativeImage->size(17, 15)->filename();
$flexPath = $flexImage->size(17, 15)->filename();
$assert($nativePath !== $flexPath && is_file($nativePath) && is_file($flexPath), 'metadata comparison starts with two separate real variations');
$nativeImage->filedata('editorNote', 'Credit pending');
$flexImage->filedata('editorNote', 'Credit pending');
$nativeImage->save();
$flexImage->save();
$assert(is_file($nativePath) && is_file($flexPath), 'unrelated filedata save retains existing native and Flex variations');
$same('Credit pending', $wire->pages->getFresh($id)->getUnformatted($media->name)->hero->first()->filedata('editorNote'), 'targeted file save really committed the unrelated filedata');
$flexImage->focus(25, 75);
$assert(is_file($flexPath), 'editing focus does not invalidate before commit');
$page->save($media->name);
$assert(!is_file($flexPath), 'saving changed crop focus invalidates the old variation');
$assert(is_file($flexImage->size(17, 15)->filename()), 'cropped variation can be rebuilt with new focus');
$flexImage->filedata(false, 'editorNote');
$page->save($media->name);
$assert(is_file($flexPath), 'removing unrelated filedata keeps variations with an existing focus');
$beforeFocus = $flexImage->focus()['str'];
$testImage = $wire->pages->getFresh($id)->getUnformatted($media->name)->hero->first();
$wire->database->beginTransaction();
try {
	$testImage->focus(false);
	$testImage->save();
	$assert(is_file($flexPath), 'focus save inside an open outer transaction preserves the variation');
} finally {
	$wire->database->rollBack();
}
$type->media()->collect();
$same($beforeFocus, $wire->pages->getFresh($id)->getUnformatted($media->name)->hero->first()->focus()['str'], 'rollback restores the original focus');
$assert(is_file($flexPath), 'rolled-back focus change does not schedule variation removal');
$flexImage->focus(false);
$flexImage->save();
$assert(!is_file($flexPath), 'targeted file save invalidates variations when resetting focus');
// New pixels still replace the old derivatives, irrespective of matching filedata.
$oldDerivative = $flexImage->size(20, 0)->filename();
$portrait = $trackFile(dirname(__DIR__, 2) . '/.dev/flex-variation-portrait.png');
$im = imagecreatetruecolor(60, 90);
imagepng($im, $portrait);
imagedestroy($im);
$flexImage->replaceFile($portrait);
$assert(is_file($oldDerivative), 'staging replacement pixels leaves the committed derivative intact');
$page->save($media->name);
$newImage = $wire->pages->getFresh($id)->getUnformatted($media->name)->hero->first();
$newDerivative = $newImage->size(20, 0);
$same(30, $newDerivative->height(), 'after replacement a variation renders from the new pixels');
$assert(!is_file($oldDerivative) || $oldDerivative === $newDerivative->filename(), 'replacement leaves no stale derivative from the old pixels');
$baseline = $type->storage()->persisted($page, $media);
$value->heading = 'Unsaved heading';
$token = $type->admin()->open($value, $media->name);
$draftFiles = $value->blocks->addRow('image')->photo;
$type->admin()->registerRow($token, 'blocks', $value->blocks->last());
$draftFiles->draft($token);
$draftFiles->add($fixture);
$type->admin()->stageMedia($token, $draftFiles->address(), $draftFiles);
$get = $wire->input->get;
$post = $wire->input->post;
$savedGet = $get->getArray();
$savedPost = $post->getArray();
$redirectHook = null;
try {
	foreach([$value->hero, $row->photo, $draftFiles] as $files) {
		$file = $files->first();
		$variation = $file->size(31, 23);
		$variationPath = $variation->filename();
		$get->removeAll()->setArray([
			'id' => $page->id,
			'file' => $file->basename(),
			'flex_draft' => $token,
			'varcnt' => 'varcnt_fixture',
			'modal' => 1,
		]);
		$post->removeAll();
		$wire->modules->get('ProcessPageEditImageSelect');
		$process = $wire->wire(new ProcessPageEditImageSelect());
		$process->init();
		$html = $process->executeVariations();
		$assert(str_contains($html, $variation->basename()), 'native variations dialog lists root, nested and draft-only derivatives');
		$assert(str_contains($html, 'flex_draft=' . $token), 'native variations form preserves the authenticated Flex draft');
		$post->setArray(['delete' => [$variation->basename(), $file->basename(), '../unowned.png']]);
		$post->{$wire->session->CSRF->getTokenName()} = $wire->session->CSRF->getTokenValue();
		$redirectUrl = '';
		$redirectHook = $wire->session->addHookBefore('redirect', function(HookEvent $event) use (&$redirectUrl) {
			$redirectUrl = $event->arguments(0);
			$event->replace = true;
		}, ['priority' => 200]);
		$process->executeVariations();
		$wire->session->removeHook($redirectHook);
		$redirectHook = null;
		$assert(!is_file($variationPath), 'native dialog immediately deletes a selected variation without a field save');
		$assert(is_file($file->filename()), 'native variation deletion cannot delete the original');
		parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
		$same($token, $query['flex_draft'] ?? null, 'native deletion redirect preserves draft-only image discovery');
		$same('varcnt_fixture', $query['varcnt'] ?? null, 'native deletion redirect preserves the parent variation counter');
		$assert(is_file($file->size(31, 23)->filename()), 'deleted variation can be regenerated through the native Pageimage API');
		$same($baseline, $type->storage()->persisted($page, $media), 'variation management leaves canonical Flex data unchanged');
	}
	$file = $row->photo->first();
	$get->removeAll()->setArray([
		'id' => $page->id,
		'file' => $page->id . ',' . $file->basename(),
		'field' => $media->name,
		'flex_draft' => $token,
		'rte' => 0,
		'modal' => 1,
	]);
	$post->removeAll();
	$process = $wire->wire(new ProcessPageEditImageSelect());
	$process->init();
	$html = $process->executeEdit();
	$assert(str_contains($html, 'submit_save_replace') && !str_contains($html, 'submit_save_copy'), 'native crop dialog only offers replacement for a full nested image property');

	$post->setArray(['submit_crop' => 1, 'crop_x' => 5, 'crop_y' => 3, 'crop_w' => 30, 'crop_h' => 20]);
	$post->{$wire->session->CSRF->getTokenName()} = $wire->session->CSRF->getTokenValue();
	$redirectUrl = '';
	$redirectHook = $wire->session->addHookBefore('redirect', function(HookEvent $event) use (&$redirectUrl) {
		$redirectUrl = $event->arguments(0);
		$event->replace = true;
	});
	$process->executeEdit();
	$wire->session->removeHook($redirectHook);
	$redirectHook = null;
	parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
	$same($token, $query['flex_draft'] ?? null, 'crop preview retains the Flex draft');
	$assert(str_contains($query['file'] ?? '', '.30x20-cropx5y3.'), 'crop preview uses a native derivative');
	$same($file->assetId(), $type->admin()->overlay($token, $value)->blocks->first()->photo->first()->assetId(), 'preview leaves the draft original in place');

	$get->setArray($query);
	$post->removeAll()->setArray(['submit_save_copy' => 1]);
	$post->{$wire->session->CSRF->getTokenName()} = $wire->session->CSRF->getTokenValue();
	$assert(str_contains($process->executeEdit(), 'NoticeError'), 'direct copy submission to a full property returns an editor error');

	$post->removeAll()->setArray(['submit_save_replace' => 1]);
	$post->{$wire->session->CSRF->getTokenName()} = $wire->session->CSRF->getTokenValue();
	$assert(str_contains($process->executeEdit(), 'flexMediaRefresh'), 'successful crop replacement requests a parent input refresh');
	$replacement = $type->admin()->overlay($token, $value)->blocks->first()->photo->first();
	$same([30, 20], [$replacement->width(), $replacement->height()], 'replacement stages cropped bytes for the nested image');
	$same($baseline, $type->storage()->persisted($page, $media), 'staged crop replacement leaves canonical Flex data unchanged until Page Edit saves');

	$editor = $media->getInputfield($page);
	$editor->value = $value;
	$prefix = FlexPath::inputPrefix($media->name, $row->address());
	$editorPost = [
		$media->name . '__0draft' => $token,
		$media->name . '__0complete' => $token,
		FlexPath::controlName($media->name, 'blocks', 'present') => '1',
		FlexPath::controlName($media->name, 'blocks', 'order') => $row->rowId(),
		FlexPath::controlName($media->name, $row->photo->address(), 'present') => '1',
		'sort_' . $prefix . 'photo_' . $replacement->hash => '0',
	];
	$editor->processInput($wire->wire(new WireInputData($editorPost)));
	$same([], $editor->getErrors(), 'Page Edit accepts the refreshed nested image input');
	$same($replacement->assetId(), $editor->value->blocks->first()->photo->first()->assetId(), 'Page Edit publishes the cropped image from the draft');

	$same('Unsaved heading', $value->heading, 'variation management preserves unrelated pending scalar edits');
	$post->removeAll();
	$get->file = $value->hero->first()->basename();
	$get->flex_draft = $type->admin()->open($second->getUnformatted($media->name), $media->name);
	$process = $wire->wire(new ProcessPageEditImageSelect());
	$process->init();
	$throws(fn() => $process->executeVariations(), 'variation dialog rejects a draft belonging to another page', WirePermissionException::class);
	$get->flex_draft = $token;
	$post->removeAll()->setArray(['delete' => ['anything.png']]);
	$process = $wire->wire(new ProcessPageEditImageSelect());
	$process->init();
	$throws(fn() => $process->executeVariations(), 'variation deletion requires a valid CSRF token', WireCSRFException::class);
} finally {
	if($redirectHook) $wire->session->removeHook($redirectHook);
	$get->removeAll()->setArray($savedGet);
	$post->removeAll()->setArray($savedPost);
}
