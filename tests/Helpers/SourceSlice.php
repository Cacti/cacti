<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once __DIR__ . '/PhpSource.php';

/**
 * Open a slice namespace on one line. Production code runs in the global
 * namespace, so import the global classes a slice names unqualified; without
 * the import, catch (Throwable) and new RuntimeException() would resolve to
 * missing namespaced classes and change the control flow under test.
 */
function cacti_fixture_namespace_header(string $namespace, string $code) : string {
	if ($namespace === '') {
		return '';
	}
	$imports = [];

	preg_match_all('/\b(?:new|instanceof)\s+([A-Z]\w*)\b|\bcatch\s*\(([^)$]+)|\b([A-Z]\w*)::/', $code, $matches, PREG_SET_ORDER);

	foreach ($matches as $match) {
		foreach (preg_split('/\s*\|\s*/', trim(($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? ''))) as $name) {
			if (preg_match('/^[A-Z]\w*$/', $name) && (class_exists($name) || interface_exists($name)) && !class_exists($namespace . '\\' . $name, false)) {
				$imports[$name] = 'use ' . $name . ';';
			}
		}
	}

	return 'namespace ' . $namespace . '; ' . implode(' ', $imports);
}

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
	$code = '<?php ' . cacti_fixture_namespace_header($namespace, $definition['code']) . str_repeat("\n", $definition['line'] - 1) . $definition['code'];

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

/**
 * Find the lines of one top-level block in an unchanged production file.
 *
 * Script entry points such as cmd.php run most of their work outside any
 * function, so cacti_fixture_source_function() cannot reach it.  The block is
 * located by its content rather than by line number so the fixture follows
 * the code when unrelated lines move.
 *
 * @param string $file  checked-in source file
 * @param string $start pattern that matches exactly one line, the block's first
 * @param string $end   pattern for the block's last line, searched from $start on
 *
 * @return array{0: int, 1: int} the first and last line numbers, counted from 1
 */
function cacti_fixture_source_range(string $file, string $start, string $end) : array {
	$lines = file($file, FILE_IGNORE_NEW_LINES);
	$first = array_keys(preg_grep($start, $lines));

	if (count($first) !== 1) {
		throw new RuntimeException('Expected one line matching ' . $start . ' in ' . $file . ', found ' . count($first));
	}

	for ($index = $first[0]; $index < count($lines); $index++) {
		if (preg_match($end, $lines[$index])) {
			return [$first[0] + 1, $index + 1];
		}
	}

	throw new RuntimeException('Cannot find the end of the block at ' . $start . ' in ' . $file);
}

/**
 * Compile verbatim line ranges of an unchanged production file into a fixture
 * namespace, every line kept at its original number so Xdebug results can be
 * mapped back to the source.  Lines outside the ranges are left blank.
 *
 * Top-level script code shares variables with whoever includes it, so the
 * caller requires the returned file in the scope those lines expect and then
 * unlinks it.  Only checked-in source may be passed; never request data or
 * remote content.
 *
 * @param string                      $file      checked-in source file
 * @param list<array{0: int, 1: int}> $ranges    ascending, non-overlapping line ranges, none on line 1
 * @param string                      $namespace fixture namespace the lines are compiled into
 *
 * @return string path of the temporary file to require
 */
function cacti_fixture_source_lines(string $file, array $ranges, string $namespace) : string {
	$lines  = file($file, FILE_IGNORE_NEW_LINES);
	$output = array_fill(0, count($lines), '');
	$last   = 1;

	foreach ($ranges as [$first, $final]) {
		if ($first <= $last || $final < $first || $final > count($lines)) {
			throw new RuntimeException('Line ranges must ascend, must not overlap and must not touch line 1');
		}

		for ($line = $first; $line <= $final; $line++) {
			$output[$line - 1] = $lines[$line - 1];
		}

		$last = $final;
	}

	$output[0] = '<?php ' . ($namespace !== '' ? 'namespace ' . $namespace . ';' : '');
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-source-lines-');

	file_put_contents($temporary, implode("\n", array_slice($output, 0, $last)) . "\n");
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	return $temporary;
}

/**
 * Load one production method into a disposable class at the original line
 * numbers so Xdebug maps hits back to the checked-in file.
 */
function cacti_fixture_source_method(string $file, string $method, string $namespace, string $class = 'FixtureHost', string $extra = '') : void {
	$source = file_get_contents($file);

	if (!preg_match('/^[ \t]*(?:public|private|protected)(?: static)? function ' . preg_quote($method, '/') . '\([^\n]*.*?^\t\}/ms', $source, $match, PREG_OFFSET_CAPTURE)) {
		throw new RuntimeException('Cannot locate source method ' . $method);
	}
	$line        = substr_count(substr($source, 0, $match[0][1]), "\n") + 1;
	$temporary   = tempnam(sys_get_temp_dir(), 'cacti-source-slice-');
	$method      = preg_replace('/\bprivate /', 'public ', $match[0][0], 1);
	$namespaced  = cacti_fixture_namespace_header($namespace, $method);
	// Fixture-only members live in an unmapped parent so their unexecuted
	// lines cannot be credited to, or counted against, the production file.
	$base        = tempnam(sys_get_temp_dir(), 'cacti-source-base-');
	file_put_contents($base, '<?php ' . $namespaced . "\n#[\\AllowDynamicProperties]\nclass " . $class . "Base { public \$old_cacti_version; public \$runReport; public \$mode; public \$stepCurrent; public \$buttonNext;\n" . $extra . "\n}\n");
	$header      = '<?php ' . $namespaced . "\nclass " . $class . ' extends ' . $class . "Base {\n";
	$headerLines = substr_count($header, "\n");
	file_put_contents($temporary, $header . str_repeat("\n", max(0, $line - 1 - $headerLines)) . $method . "\n}\n");
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	try {
		require $base;
		require $temporary;
	} finally {
		unlink($base);
		unlink($temporary);
	}
}

/**
 * Require a production file at its original line numbers after replacing
 * individual lines. Mapped hits count against the checked-in path.
 *
 * @param array<int, string> $replacements 1-based line replacements
 */
function cacti_fixture_map_require(string $file, array $replacements = []) : mixed {
	$lines = file($file);

	if ($lines === false) {
		throw new RuntimeException('Cannot read ' . $file);
	}

	foreach ($replacements as $number => $text) {
		$lines[$number - 1] = str_ends_with($text, "\n") ? $text : $text . "\n";
	}
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-source-map-');
	file_put_contents($temporary, implode('', $lines));
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	try {
		return require $temporary;
	} finally {
		unlink($temporary);
	}
}

/** Record Xdebug evidence for a file that has no executable added lines. */
function cacti_fixture_instrument_file(string $file) : void {
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-source-map-');
	file_put_contents($temporary, "<?php\n");
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

/**
 * Execute a line range from a production file at those original numbers.
 */
function cacti_fixture_map_fragment(string $file, int $from, int $to, string $prefix, array $replacements = []) : void {
	$lines = file($file);

	if ($lines === false) {
		throw new RuntimeException('Cannot read ' . $file);
	}

	foreach ($replacements as $number => $text) {
		$lines[$number - 1] = str_ends_with($text, "\n") ? $text : $text . "\n";
	}

	$fragment  = implode('', array_slice($lines, $from - 1, $to - $from + 1));
	// The prefix runs from an unmapped file so its skipped stub lines are not
	// attributed to the production file. Both files share this function scope.
	$setup     = tempnam(sys_get_temp_dir(), 'cacti-source-setup-');
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-source-map-');
	file_put_contents($setup, "<?php\n" . $prefix . "\n");
	file_put_contents($temporary, "<?php\n" . str_repeat("\n", max(0, $from - 2)) . $fragment);
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	try {
		require $setup;
		require $temporary;
	} finally {
		unlink($setup);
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

/**
 * Return a production function's text, from $signature up to the next
 * top-level function, or '' when $signature is not in $contents. Matching the
 * whole signature, not just the name, keeps a changed signature from passing.
 */
function cacti_source_function_text(string $contents, string $signature) : string {
	$func_pos = strpos($contents, $signature);

	if ($func_pos === false) {
		return '';
	}

	$func_end = strpos($contents, "\nfunction ", $func_pos + 1);

	if ($func_end === false) {
		$func_end = strlen($contents);
	}

	return substr($contents, $func_pos, $func_end - $func_pos);
}
