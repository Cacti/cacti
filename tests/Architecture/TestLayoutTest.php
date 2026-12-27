<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/**
 * Paths of every file below one test directory, relative to tests/.
 *
 * @return list<string>
 */
function cacti_test_layout_files(string $directory): array {
	$tests = dirname(__DIR__);
	$paths = [];

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tests . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
		$paths[] = substr($file->getPathname(), strlen($tests) + 1);
	}

	return $paths;
}

// Pest collects only *Test.php, so a test file with another name never runs.
test('every PHP file in a suite directory is named like a test', function (string $directory) {
	$php = array_filter(cacti_test_layout_files($directory), fn (string $path): bool => str_ends_with($path, '.php'));

	expect($php)->not->toBeEmpty()
		->each->toEndWith('Test.php');
})->with(['Architecture', 'Behaviour', 'Coverage', 'integration', 'Unit']);

test('suite folders use PascalCase below the existing integration root', function (string $directory) {
	expect(cacti_test_layout_files($directory))
		->each->toMatch('#^(?:integration/|[A-Z][A-Za-z0-9]*/)(?:[A-Z][A-Za-z0-9]*/)*[^/]+$#');
})->with(['Architecture', 'Behaviour', 'Coverage', 'integration', 'Unit']);

test('unit tests sit in a category folder', function () {
	expect(cacti_test_layout_files('Unit'))
		->each->toMatch('#^Unit/[^/]+/#');
});

/**
 * Global functions declared by the test files tests/phpunit.xml runs in one
 * process, with whether each sits behind a function_exists() guard.
 * Namespaced functions and class methods are left out: they cannot collide.
 *
 * @return list<array{name: string, file: string, guarded: bool}>
 */
function cacti_test_layout_global_functions(): array {
	$tests  = dirname(__DIR__);
	$config = simplexml_load_file($tests . '/phpunit.xml');
	$found  = [];

	foreach ($config->testsuites->testsuite as $suite) {
		$excluded = array_map(fn ($path): string => (string) $path, iterator_to_array($suite->exclude ?? [], false));

		foreach ($suite->directory as $directory) {
			foreach (cacti_test_layout_files((string) $directory) as $path) {
				if (!str_ends_with($path, 'Test.php') || in_array($path, $excluded, true)) {
					continue;
				}

				$tokens    = PhpToken::tokenize((string) file_get_contents($tests . '/' . $path));
				$namespace = '';
				$opened    = [];
				$pending   = 'block';

				foreach ($tokens as $index => $token) {
					if ($token->is(T_NAMESPACE)) {
						$namespace = '';

						for ($next = $index + 1; isset($tokens[$next]) && !in_array($tokens[$next]->text, [';', '{'], true); $next++) {
							$namespace .= $tokens[$next]->is([T_STRING, T_NAME_QUALIFIED]) ? $tokens[$next]->text : '';
						}
					} elseif ($token->is([T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM])) {
						$pending = 'class';
					} elseif ($token->is(T_IF)) {
						$pending = 'if';
						$guard   = '';
					} elseif ($pending === 'if' && $token->text !== '{') {
						$guard .= $token->text;
					} elseif ($token->is(T_FUNCTION) && $namespace === '' && !in_array('class', $opened, true)) {
						$next = $index + 1;

						while (isset($tokens[$next]) && ($tokens[$next]->isIgnorable() || $tokens[$next]->text === '&')) {
							$next++;
						}

						if (isset($tokens[$next]) && $tokens[$next]->is(T_STRING)) {
							$found[] = [
								'name'    => strtolower($tokens[$next]->text),
								'file'    => $path,
								'guarded' => in_array('guard', $opened, true),
							];
						}
					}

					if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
						$opened[] = match (true) {
							$pending === 'class'                                                => 'class',
							$pending === 'if' && str_contains($guard ?? '', 'function_exists')  => 'guard',
							default                                                             => 'block',
						};
						$pending = 'block';
					} elseif ($token->text === '}') {
						array_pop($opened);
					} elseif ($token->text === ';' && $pending === 'if') {
						$pending = 'block';
					}
				}
			}
		}
	}

	return $found;
}

/* The suite runs every test file in one process, so a global function name can
   be declared once. A second file that declares it either stops the run with a
   redeclaration error or, behind a function_exists() guard, silently gets the
   first file's version. The one shared shape allowed is a guarded stand-in for
   a production function, which yields to the real one the bootstrap loads. */
test('no global function is declared in two test files', function () {
	$files = [];

	foreach (cacti_test_layout_global_functions() as $declaration) {
		$files[$declaration['name']][] = $declaration;
	}

	$shared = [];

	foreach ($files as $name => $declarations) {
		if (count(array_unique(array_column($declarations, 'file'))) < 2) {
			continue;
		}

		$production = function_exists($name)
			&& !str_starts_with((string) (new ReflectionFunction($name))->getFileName(), dirname(__DIR__) . '/');

		if (!$production || in_array(false, array_column($declarations, 'guarded'), true)) {
			$shared[$name] = array_column($declarations, 'file');
		}
	}

	expect($shared)->toBe([], 'Move shared helpers to tests/Helpers, or give each file its own prefix');
});
