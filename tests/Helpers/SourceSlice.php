<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/**
 * Load an unchanged production function into a fixture namespace, avoiding a
 * web entry point's auth/dispatch side effects and process-global fake APIs.
 * Retain original line numbers so Xdebug results can be mapped to the source.
 * Only checked-in source may be passed; never request data or remote content.
 */
function cacti_fixture_source_function(string $file, string $function, string $namespace) : void {
	$source = file_get_contents($file);

	if (!preg_match('/^function ' . preg_quote($function, '/') . '\([^\n]*.*?^\}/ms', $source, $match, PREG_OFFSET_CAPTURE)) {
		throw new RuntimeException('Cannot locate source function ' . $function);
	}
	$line      = substr_count(substr($source, 0, $match[0][1]), "\n") + 1;
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-source-slice-');
	$header = '<?php ' . ($namespace === '' ? '' : 'namespace ' . $namespace . '; use \\RuntimeException; use \\Throwable;');
	file_put_contents($temporary, $header . str_repeat("\n", $line - 1) . $match[0][0]);
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

/**
 * Run a checked-in top-level controller block with its original line numbers
 * and fixture inputs, returning the variables it leaves defined. Group 1 of
 * $pattern selects the block.
 */
function cacti_fixture_source_block(string $file, string $namespace, string $pattern, array $locals = []) : array {
	$text = file_get_contents($file);

	if (preg_match($pattern, $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new RuntimeException('Cannot locate controller block in ' . $file);
	}
	[$code, $offset]                                 = $matches[1];
	$temporary                                       = tempnam(sys_get_temp_dir(), 'cacti-source-block-');
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);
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
 * Serves the fixture source of one script while cacti_fixture_source_functions_in_place()
 * includes it, so the engine compiles that source under the script's own path.
 */
final class CactiFixtureSourceStream {
	/** @var array<string, string> */
	public static array $sources = [];

	/** @var resource|null */
	public $context;

	private string $data = '';

	private int $position = 0;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path) : bool {
		if (!isset(self::$sources[$path]) || $mode[0] !== 'r') {
			return false;
		}
		$this->data = self::$sources[$path];

		return true;
	}

	public function stream_read(int $count) : string {
		$chunk           = substr($this->data, $this->position, $count);
		$this->position += strlen($chunk);

		return $chunk;
	}

	public function stream_eof() : bool {
		return $this->position >= strlen($this->data);
	}

	public function stream_stat() : array {
		return ['size' => strlen($this->data)];
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2) : bool {
		return false;
	}

	public function stream_close() : void {
	}
}

/**
 * Load every top-level function of an unchanged production script into a
 * fixture namespace from the script's own path, so in-process code coverage is
 * recorded against the script. The script's top-level statements are left out
 * and line numbers are kept. Only checked-in source may be passed; never
 * request data or remote content.
 */
function cacti_fixture_source_functions_in_place(string $file, string $namespace) : void {
	$file   = realpath($file);
	$source = file_get_contents($file);

	if (!preg_match_all('/^function \w+\([^\n]*.*?^\}/ms', $source, $matches, PREG_OFFSET_CAPTURE)) {
		throw new RuntimeException('Cannot locate source functions in ' . $file);
	}
	$code = '<?php namespace ' . $namespace . ';';
	$line = 1;

	foreach ($matches[0] as [$text, $offset]) {
		$start = substr_count($source, "\n", 0, $offset) + 1;
		$code .= str_repeat("\n", $start - $line) . $text;
		$line  = $start + substr_count($text, "\n");
	}
	CactiFixtureSourceStream::$sources[$file] = $code;
	stream_wrapper_unregister('file');
	stream_wrapper_register('file', CactiFixtureSourceStream::class);

	try {
		require $file;
	} finally {
		stream_wrapper_restore('file');
		unset(CactiFixtureSourceStream::$sources[$file]);
	}
}
