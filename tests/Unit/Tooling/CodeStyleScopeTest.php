<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * npm packages under node_modules are not Cacti's code; some, such as ESLint's
 * flatted dependency, ship PHP files. PHP CS Fixer must not check them.
 */

test('PHP CS Fixer checks Cacti code but no npm package', function () {
	$root  = dirname(__DIR__, 3);
	$probe = $root . '/node_modules/cacti-code-style-probe';

	if (!is_dir($probe)) {
		mkdir($probe, 0700, true);
	}
	file_put_contents($probe . '/probe.php', "<?php\n");

	try {
		$config = require $root . '/.php-cs-fixer.php';
		$files  = array_map(static fn (SplFileInfo $file) : string => $file->getPathname(), iterator_to_array($config->getFinder(), false));
	} finally {
		unlink($probe . '/probe.php');
		rmdir($probe);
	}

	expect($files)->toContain($root . '/lib/functions.php')
		->and(array_filter($files, static fn (string $file) : bool => str_contains($file, '/node_modules/')))->toBe([]);
});
