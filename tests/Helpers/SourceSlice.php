<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once __DIR__ . '/PhpSource.php';

/**
 * Load an unchanged production function into a fixture namespace, avoiding a
 * web entry point's auth/dispatch side effects and process-global fake APIs.
 * Retain original line numbers so Xdebug results can be mapped to the source.
 * Only checked-in source may be passed; never request data or remote content.
 */
function cacti_fixture_source_function(string $file, string $function, string $namespace) : void {
	require_once __DIR__ . '/PhpSource.php';
	$source = file_get_contents($file);

	if ($source === false || realpath($file) === false) {
		throw new RuntimeException('Cannot read source file ' . $file);
	}
	$definition = \Cacti\Tests\Helpers\PhpSource::functionDefinition($source, $function);

	if ($namespace !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $namespace)) {
		throw new InvalidArgumentException('Invalid fixture namespace');
	}
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-source-slice-');

	if ($temporary === false) {
		throw new RuntimeException('Cannot create source fixture');
	}
	// Global production code names these classes unqualified; keep them resolving in a fixture namespace.
	$code = '<?php ' . ($namespace === '' ? '' : 'namespace ' . $namespace . '; use \\RuntimeException; use \\Throwable;') . str_repeat("\n", $definition['line'] - 1) . $definition['code'];

	if (file_put_contents($temporary, $code) !== strlen($code)) {
		unlink($temporary);

		throw new RuntimeException('Cannot write complete source fixture');
	}
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

/** Run a checked-in controller block with its original line numbers and fixture inputs. */
function cacti_fixture_source_block(string $file, string $namespace, string $pattern, array $locals = []) : array {
	$text = file_get_contents($file);

	if (preg_match($pattern, $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new RuntimeException('Cannot locate controller block in ' . $file);
	}
	[$code, $offset]                                 = $matches[1];
	$temporary                                       = tempnam(sys_get_temp_dir(), 'cacti-startup-');
	$GLOBALS['cacti_fixture_source_map'][$temporary] = $file;
	file_put_contents($temporary, '<?php namespace ' . $namespace . ';' . str_repeat("\n", substr_count(substr($text, 0, $offset), "\n")) . $code);
	register_shutdown_function(static function () use ($temporary) : void {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	});
	extract($locals, EXTR_SKIP);
	require $temporary;

	return get_defined_vars();
}

/**
 * Run an unchanged top-level region of a production file in the caller's
 * scope, for document shells that live outside any function. Group 1 of
 * $pattern selects the region; it must match exactly once so a reshaped shell
 * fails the fixture instead of silently testing nothing. The same line-number
 * mapping as cacti_fixture_source_function() credits the original file.
 */
function cacti_fixture_source_region(string $file, string $pattern, string $namespace) : string {
	$source = file_get_contents($file);

	if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new RuntimeException('Cannot locate a unique source region in ' . basename($file));
	}
	$line      = substr_count(substr($source, 0, $matches[1][0][1]), "\n") + 1;
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-source-region-');
	file_put_contents($temporary, '<?php ' . ($namespace !== '' ? 'namespace ' . $namespace . ';' : '') . str_repeat("\n", $line - 1) . $matches[1][0][0]);
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);
	register_shutdown_function(static function () use ($temporary) : void {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	});

	return $temporary;
}
