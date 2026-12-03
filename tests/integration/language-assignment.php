<?php namespace ProcessWire;

if(PHP_SAPI !== 'cli' || !isset($same, $createField)) {
	http_response_code(404);
	exit;
}

// FieldtypeTextLanguage imports arrays into a loaded value, not into a fresh object.
$french = $wire->languages->get('fr');
$addFrench = !$french || !$french->id;
if($addFrench) $french = $wire->languages->add('fr');
try {
	$languages = [$defaultLanguage, $language, $french];
	$slots = static fn(LanguagesPageFieldValue $v) => array_map(static fn($lang) => $v->getLanguageValue($lang), $languages);
	$n = $wire->wire(new Field());
	$n->name = 'flex_native_lang_' . bin2hex(random_bytes(4));
	$n->type = $wire->modules->get('FieldtypeTextLanguage');
	$temporaryFields[] = $n;
	$wire->fields->save($n);
	$template->fieldgroup->add($n)->save();
	$f = $createField('flex_direct_language', ['text' => ['type' => 'text', 'useLanguages' => true]]);
	$seed = ['default' => 'Welcome', 'de' => 'Willkommen', 'fr' => 'Bienvenue'];
	foreach([
		'German only' => [['de' => 'Hallo'], ['Welcome', 'Hallo', '']],
		'default only' => [['default' => 'Hello'], ['Hello', '', '']],
		'empty map' => [[], array_values($seed)],
		'explicit empty German' => [['de' => ''], ['Welcome', '', '']],
		'explicit empty default' => [['default' => '', 'fr' => 'Bonjour'], ['', '', 'Bonjour']],
	] as $case => [$input, $expected]) {
		$p = $wire->pages->getFresh($id);
		$p->of(false);
		$source = new LanguagesPageFieldValue($p, $n, $seed);
		$p->set($n->name, $source);
		$p->get($f->name)->text = $source;
		$p->save($n->name);
		$p->save($f->name);
		$p = $wire->pages->getFresh($id);
		$p->of(false);
		$same(array_values($seed), $slots($p->get($n->name)), "$case native field loaded with all three translations");
		$previous = $p->get($f->name)->text;
		$p->set($n->name, $input);
		$p->get($f->name)->text = $input;
		if($input === []) $assert(!$p->get($f->name)->isChanged('text'), 'empty map is a no-op for a loaded Flex property');
		$same(array_values($seed), $slots($previous), "$case leaves previous Flex/editor value intact");
		$same($expected, $slots($p->get($n->name)), "$case native raw slots");
		$same($slots($p->get($n->name)), $slots($p->get($f->name)->text), "$case Flex raw slots match native");
		$p->save($n->name);
		$p->save($f->name);
		$p = $wire->pages->getFresh($id);
		$same($expected, $slots($p->getUnformatted($f->name)->text), "$case persists without formatted fallback");
	}
	$v = $p->getUnformatted($f->name)->text;
	$v->setLanguageValues($seed, true);
	$v->setLanguageValues(['de' => 'Hallo']);
	$same(['Welcome', 'Hallo', 'Bienvenue'], $slots($v), 'native setLanguageValues patches only supplied slots');
	$v->setLanguageValues(['de' => 'Hallo'], true);
	$same(['', 'Hallo', ''], $slots($v), 'native setLanguageValues reset replaces all slots');
} finally {
	if($addFrench) $wire->languages->delete($french);
}
