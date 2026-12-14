<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiBindSqlValuesUnit;

/*
 * Runs statements that moved to *_prepared() calls against recording database
 * stubs, without a database. Each statement is cut out of its real source file
 * and run unchanged at its own path and line numbers, so coverage is credited
 * to the production file and the page or CLI script does not have to run.
 * tests/integration/BindSqlValuesMariaDbTest.php runs the library statements
 * against MariaDB.
 */

/** Serves registered source text in place of a file for one include. */
final class ServedSource {
	/** @var array<string, string> */
	public static array $files = [];

	public mixed $context;

	private string $data = '';

	private int $position = 0;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path) : bool {
		if (!isset(self::$files[$path])) {
			return false;
		}
		$this->data  = self::$files[$path];
		$opened_path = $path;

		return true;
	}

	public function stream_read(int $count) : string {
		$chunk = substr($this->data, $this->position, $count);
		$this->position += strlen($chunk);

		return $chunk;
	}

	public function stream_eof() : bool {
		return $this->position >= strlen($this->data);
	}

	/** @return array<string, int> */
	public function stream_stat() : array {
		return ['size' => strlen($this->data)];
	}

	/** @return array<string, int>|false */
	public function url_stat(string $path, int $flags) : array|false {
		return isset(self::$files[$path]) ? ['size' => strlen(self::$files[$path])] : false;
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2) : bool {
		return false;
	}

	public function stream_close() : void {
	}
}

/** Everything the stubs below were asked to run, in order. */
final class Recorder {
	/** @var array<int, array{0: string, 1: string, 2: array<int, mixed>, 3: mixed}> function, SQL, values, connection */
	public static array $queries = [];

	/** @var array<int, mixed> results handed to the next fetch calls */
	public static array $results = [];

	/** @var array<int, string> */
	public static array $headers = [];

	/** @var array<string, mixed> */
	public static array $request = [];

	public static function reset() : void {
		self::$queries = [];
		self::$results = [];
		self::$headers = [];
		self::$request = [];
	}

	public static function record(string $function, string $sql, array $params, mixed $default, mixed $connection = false) : mixed {
		self::$queries[] = [$function, $sql, $params, $connection];

		// only fetches consume queued results; a write always succeeds
		return $function === 'db_execute_prepared' || self::$results === [] ? $default : array_shift(self::$results);
	}
}

/**
 * Reads a production file once per process. Reading it again after the file
 * stream wrapper was swapped and restored would bypass any tool that serves
 * altered source through its own wrapper.
 */
function source_of(string $path) : string {
	static $sources = [];

	return $sources[$path] ??= (string) file_get_contents($path);
}

/**
 * Finds the statement that starts at the nth occurrence of $needle in $source.
 * The statement ends at the first semicolon outside brackets and strings, or
 * where the enclosing expression closes (a call inside if () or while ()).
 *
 * @return array{0: string, 1: int} the code with a closing semicolon and its offset
 */
function cut_statement(string $source, string $needle, int $nth) : array {
	$offset = -1;

	for ($i = 0; $i <= $nth; $i++) {
		$offset = strpos($source, $needle, $offset + 1);

		if ($offset === false) {
			throw new \RuntimeException('Cannot find ' . $needle);
		}
	}

	$depth  = 0;
	$length = strlen($source);

	for ($end = $offset; $end < $length; $end++) {
		$char = $source[$end];

		if ($char === "'" || $char === '"') {
			for ($end++; $end < $length && $source[$end] !== $char; $end++) {
				if ($source[$end] === '\\') {
					$end++;
				}
			}
		} elseif ($char === '(' || $char === '[' || $char === '{') {
			$depth++;
		} elseif ($char === ')' || $char === ']' || $char === '}') {
			if (--$depth < 0) {
				break;
			}
		} elseif (($char === ';' || $char === ',') && $depth === 0) {
			break;
		}
	}

	return [rtrim(substr($source, $offset, $end - $offset), ';') . ';', $offset];
}

/**
 * Runs the statements that start at $needles (each [needle] or [needle, nth])
 * from $file, in this namespace, with $locals in scope.
 *
 * @param  array<int, array{0: string, 1?: int}> $needles in source order
 * @param  array<string, mixed>                  $locals
 * @return array<string, mixed> the locals after the statements ran
 */
function run_statements(string $file, array $needles, array $locals = []) : array {
	$path   = dirname(__DIR__, 2) . '/' . $file;
	$source = source_of($path);
	$served = '<?php namespace ' . __NAMESPACE__ . ';';
	$line   = 1;

	foreach ($needles as $entry) {
		[$code, $offset] = cut_statement($source, $entry[0], $entry[1] ?? 0);
		$start           = substr_count(substr($source, 0, $offset), "\n") + 1;
		$served         .= str_repeat("\n", $start - $line) . $code;
		$line            = $start + substr_count($code, "\n");
	}

	return include_served($path, $served, $locals);
}

/**
 * Includes $served as if it were the contents of $path.
 *
 * @param  array<string, mixed> $locals
 * @return array<string, mixed> the locals after the code ran
 */
function include_served(string $path, string $served, array $locals) : array {
	ServedSource::$files[$path] = $served;

	extract($locals, EXTR_SKIP);
	stream_wrapper_unregister('file');
	stream_wrapper_register('file', ServedSource::class);

	try {
		include $path;
	} finally {
		stream_wrapper_restore('file');
		unset(ServedSource::$files[$path]);
	}

	return get_defined_vars();
}

/**
 * Runs the if or while condition on the line that holds $anchor, with $body
 * as its body, so the whole condition is exercised and not only its query.
 *
 * @param  array<string, mixed> $locals
 * @return array<string, mixed> the locals after the code ran
 */
function run_condition(string $file, string $anchor, string $body, array $locals = []) : array {
	$path   = dirname(__DIR__, 2) . '/' . $file;
	$source = source_of($path);
	$offset = strpos($source, $anchor);

	if ($offset === false) {
		throw new \RuntimeException('Cannot find ' . $anchor);
	}

	$line_start = strrpos(substr($source, 0, $offset), "\n") + 1;

	if (!preg_match('/\b(if|while) *\(/', substr($source, $line_start, $offset - $line_start), $match, PREG_OFFSET_CAPTURE)) {
		throw new \RuntimeException('No condition before ' . $anchor);
	}

	$start = $line_start + $match[0][1];
	$depth = 0;

	for ($end = $start + strlen($match[0][0]) - 1; $end < strlen($source); $end++) {
		$depth += $source[$end] === '(' ? 1 : ($source[$end] === ')' ? -1 : 0);

		if ($depth === 0) {
			break;
		}
	}

	$line = substr_count(substr($source, 0, $start), "\n") + 1;

	return include_served($path, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", $line - 1) . substr($source, $start, $end - $start + 1) . ' ' . $body, $locals);
}

/**
 * Defines the named function from its real file in this namespace, keeping its
 * line numbers, so a function body can run against the stubs below.
 */
function load_function(string $file, string $name) : void {
	if (function_exists(__NAMESPACE__ . '\\' . $name)) {
		return;
	}

	$path   = dirname(__DIR__, 2) . '/' . $file;
	$source = source_of($path);

	if (preg_match_all('/^function ' . preg_quote($name, '/') . '\(.*?^\}/ms', $source, $match, PREG_OFFSET_CAPTURE) !== 1) {
		throw new \RuntimeException('Cannot locate function ' . $name);
	}

	[$code, $offset] = $match[0][0];
	ServedSource::$files[$path] = '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($source, 0, $offset), "\n")) . $code;

	stream_wrapper_unregister('file');
	stream_wrapper_register('file', ServedSource::class);

	try {
		include $path;
	} finally {
		stream_wrapper_restore('file');
		unset(ServedSource::$files[$path]);
	}
}

// The production constant is empty when the test bootstrap runs without a database type.
define(__NAMESPACE__ . '\\SQL_NO_CACHE', 'SQL_NO_CACHE');

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false, $execute_name = 'Exec', $default_value = true, $return_func = 'no_return_function', $return_params = [], $redact = false) {
	return Recorder::record('db_execute_prepared', $sql, $params, true, $db_conn);
}

function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false) {
	return Recorder::record('db_fetch_cell_prepared', $sql, $params, 1, $db_conn);
}

function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
	return Recorder::record('db_fetch_row_prepared', $sql, $params, [], $db_conn);
}

function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	return Recorder::record('db_fetch_assoc_prepared', $sql, $params, [], $db_conn);
}

function header($header) {
	Recorder::$headers[] = $header;
}

function get_nfilter_request_var($name, $default = '') {
	return Recorder::$request[$name] ?? $default;
}

function read_config_option($config_name, $force = false) {
	return Recorder::$request['config'][$config_name] ?? '';
}

function api_plugin_hook_function($name, $parm = null) {
	return $parm;
}

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
}

function poller_push_to_remote_db_connect($device_or_poller, $is_poller = false) {
	return Recorder::$request['remote'] ?? false;
}

function api_data_source_cache_crc_update($poller_id, $variable = 'poller_replicate_data_source_cache_crc') {
	Recorder::$request['crc'][] = $poller_id;
}
