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

/*
 * Core function stubs for plugin unit tests, read from a Cacti checkout so
 * that their signatures are the checkout's own.
 *
 *   php cacti-stubs.php generate <cacti-dir> [<output-file>]
 *   php cacti-stubs.php check <cacti-dir> <stub-file>...
 *
 * generate writes one stub for every function that lib/ and include/ declare
 * outside a class or function, with the declared parameters, defaults and
 * return type, each guarded with function_exists() so that a test may load the
 * real file first. A stub returns what the test configured:
 *
 *   cacti_stub_set('read_config_option', 'on');
 *   cacti_stub_set('html_escape', fn ($string) => htmlspecialchars($string));
 *   cacti_stub_queue('db_fetch_cell_prepared', 3, 0);
 *   cacti_stub_calls('cacti_log');      // the arguments of each call
 *   cacti_stub_reset();
 *
 * An unconfigured stub returns null when its return type allows it and throws
 * a LogicException naming the function otherwise.
 *
 * check compares the functions a plugin's own stub files declare with the
 * checkout and lists every parameter that differs in name, position, by
 * reference, variadic or optional. It exits 1 when one differs. Parameter
 * types are not compared, because a plugin supports branches that declare
 * different types.
 *
 * The script reads the source with the tokenizer and runs none of it.
 */

/**
 * Lists the functions a PHP file declares outside a class or function body.
 *
 * @return array<string, array{params: string, return: string}> keyed by lower case name
 */
function cacti_stubs_declarations(string $source) : array {
	$tokens    = token_get_all($source);
	$count     = count($tokens);
	$stack     = [];
	$pending   = null;
	$functions = [];
	$imports   = [];
	$namespace = false;

	for ($i = 0; $i < $count; $i++) {
		$token = $tokens[$i];
		$id    = is_array($token) ? $token[0] : null;
		$text  = is_array($token) ? $token[1] : $token;

		if ($id === T_NAMESPACE && cacti_stubs_previous($tokens, $i) !== T_NS_SEPARATOR) {
			// a stub in the global namespace would not stand in for a namespaced function
			$namespace = true;
		} elseif ($id === T_USE && $stack === []) {
			$i = cacti_stubs_imports($tokens, $i, $imports);
		} elseif ($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT || (defined('T_ENUM') && $id === T_ENUM)) {
			$previous = cacti_stubs_previous($tokens, $i);

			// Foo::class and new class are not declarations; an anonymous class still has a body
			if ($previous !== T_DOUBLE_COLON) {
				$pending = 'class';
			}
		} elseif ($id === T_FUNCTION || $id === T_FN) {
			if (cacti_stubs_previous($tokens, $i) === T_USE) {
				continue;
			}

			$next = cacti_stubs_next($tokens, $i);

			if ($next !== null && $tokens[$next] === '&') {
				$next = cacti_stubs_next($tokens, $next);
			}

			$named = $next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING;

			if ($named && !$namespace && !in_array('class', $stack, true) && !in_array('function', $stack, true)) {
				$signature = cacti_stubs_signature($tokens, $next, $imports);
				$key       = strtolower($tokens[$next][1]);

				if (!isset($functions[$key])) {
					$functions[$key] = ['name' => $tokens[$next][1]] + $signature;
				}
			}

			// an arrow function has no braces of its own
			if ($id === T_FUNCTION) {
				$pending = 'function';
			}
		} elseif ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
			$stack[] = ($text === '{' && $pending !== null) ? $pending : 'block';
			$pending = null;
		} elseif ($text === '}') {
			array_pop($stack);
		} elseif ($text === ';' && $pending === 'function') {
			// an abstract or interface method has no body
			$pending = null;
		}
	}

	return $functions;
}

function cacti_stubs_next(array $tokens, int $i) : ?int {
	for ($i++; $i < count($tokens); $i++) {
		if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
			return $i;
		}
	}

	return null;
}

function cacti_stubs_previous(array $tokens, int $i) : mixed {
	for ($i--; $i >= 0; $i--) {
		if (!is_array($tokens[$i])) {
			return $tokens[$i];
		}

		if (!in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
			return $tokens[$i][0];
		}
	}

	return null;
}

/**
 * Reads a top level use statement into $imports, alias => fully qualified name.
 *
 * @return int The index of the statement's last token
 */
function cacti_stubs_imports(array $tokens, int $i, array &$imports) : int {
	$next = cacti_stubs_next($tokens, $i);

	// use function and use const import no class names
	$skip   = $next !== null && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_FUNCTION, T_CONST], true);
	$prefix = '';
	$name   = '';
	$alias  = null;

	for ($i++; $i < count($tokens); $i++) {
		$token = $tokens[$i];
		$text  = is_array($token) ? $token[1] : $token;

		if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
			continue;
		}

		if ($text === '{') {
			$prefix = $name;
			$name   = '';
		} elseif ($text === ',' || $text === '}' || $text === ';') {
			if ($name !== '' && !$skip) {
				$full = ltrim($prefix . $name, '\\');

				$imports[strtolower($alias ?? substr(strrchr('\\' . $full, '\\'), 1))] = $full;
			}

			$name  = '';
			$alias = null;

			if ($text === ';') {
				return $i;
			}
		} elseif (is_array($token) && $token[0] === T_AS) {
			$alias = '';
		} elseif ($alias === '') {
			$alias = $text;
		} else {
			$name .= $text;
		}
	}

	return $i;
}

/** Writes an imported class name in a signature fully qualified. */
function cacti_stubs_resolve(mixed $token, array $imports) : string {
	if (!is_array($token)) {
		return $token;
	}

	if ($token[0] === T_STRING && isset($imports[strtolower($token[1])])) {
		return '\\' . $imports[strtolower($token[1])];
	}

	if ($token[0] === T_NAME_QUALIFIED) {
		[$first, $rest] = explode('\\', $token[1], 2);

		if (isset($imports[strtolower($first)])) {
			return '\\' . $imports[strtolower($first)] . '\\' . $rest;
		}
	}

	return $token[1];
}

/**
 * Reads the parameter list and return type that follow a function name.
 *
 * @return array{params: string, return: string}
 */
function cacti_stubs_signature(array $tokens, int $name, array $imports = []) : array {
	$i      = cacti_stubs_next($tokens, $name);
	$depth  = 0;
	$params = '';

	for (; $i < count($tokens); $i++) {
		$token = $tokens[$i];
		$text  = cacti_stubs_resolve($token, $imports);

		if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
			continue;
		}

		if ($text === '(') {
			$depth++;
		} elseif ($text === ')') {
			$depth--;
		}

		$params .= $text;

		if ($depth === 0) {
			break;
		}
	}

	$return = '';

	for ($i++; $i < count($tokens) && $tokens[$i] !== '{' && $tokens[$i] !== ';'; $i++) {
		if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_COMMENT, T_DOC_COMMENT], true)) {
			$return .= cacti_stubs_resolve($tokens[$i], $imports);
		}
	}

	$params = preg_replace('/\s+/', ' ', substr(trim($params), 1, -1));
	$return = trim(preg_replace('/\s+/', ' ', $return));
	$return = trim(ltrim($return, ':'));

	return ['params' => trim($params), 'return' => $return];
}

/**
 * Splits a parameter list into the facts check compares.
 *
 * @return list<array{name: string, reference: bool, variadic: bool, optional: bool}>
 */
function cacti_stubs_parameters(string $params) : array {
	$list    = [];
	$current = '';
	$depth   = 0;

	foreach (token_get_all('<?php ' . $params) as $index => $token) {
		if ($index === 0) {
			continue;
		}

		$text = is_array($token) ? $token[1] : $token;

		if ($text === '(' || $text === '[' || $text === '{') {
			$depth++;
		} elseif ($text === ')' || $text === ']' || $text === '}') {
			$depth--;
		}

		if ($text === ',' && $depth === 0) {
			$list[]  = $current;
			$current = '';
		} else {
			$current .= $text;
		}
	}

	if (trim($current) !== '') {
		$list[] = $current;
	}

	$facts = [];

	foreach ($list as $param) {
		// attributes do not change the parameter
		$param  = preg_replace('/#\[.*?\]/s', '', $param);
		[$head] = explode('=', $param, 2);

		preg_match('/\$(\w+)/', $head, $name);

		$facts[] = [
			'name'      => $name[1] ?? '',
			'reference' => str_contains($head, '&'),
			'variadic'  => str_contains($head, '...'),
			'optional'  => str_contains($param, '=') || str_contains($head, '...')
		];
	}

	return $facts;
}

/**
 * Reads every function the checkout's lib/ and include/ trees declare.
 *
 * @return array<string, array{name: string, params: string, return: string, file: string}>
 */
function cacti_stubs_core(string $cacti) : array {
	$functions = [];
	$files     = [];

	foreach (['lib', 'include'] as $tree) {
		$iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator($cacti . '/' . $tree, FilesystemIterator::SKIP_DOTS),
			static fn (SplFileInfo $file) => !($file->isDir() && in_array($file->getFilename(), ['vendor', 'fa', 'js', 'themes'], true))
		));

		foreach ($iterator as $file) {
			if ($file->getExtension() === 'php') {
				$files[] = $file->getPathname();
			}
		}
	}

	sort($files);

	foreach ($files as $file) {
		$relative = substr($file, strlen($cacti) + 1);

		foreach (cacti_stubs_declarations(file_get_contents($file)) as $key => $function) {
			if (!isset($functions[$key])) {
				$functions[$key] = $function + ['file' => $relative];
			}
		}
	}

	ksort($functions);

	return $functions;
}

function cacti_stubs_nullable(string $return) : bool {
	$type = strtolower(ltrim($return, '\\'));

	if (in_array($type, ['', 'mixed', 'null', 'void'], true) || str_starts_with($type, '?')) {
		return true;
	}

	return preg_match('/(^|\|)\s*null\s*(\||$)/', $type) === 1;
}

function cacti_stubs_generate(string $cacti) : string {
	$version = is_file($cacti . '/include/cacti_version') ? trim(file_get_contents($cacti . '/include/cacti_version')) : 'unknown';
	$output  = "<?php\n";
	$output .= "/*\n * Cacti core function stubs for plugin unit tests, generated from Cacti " . $version . "\n";
	$output .= " * by tests/tools/plugin-harness/cacti-stubs.php. Do not edit; regenerate it.\n */\n\n";
	$output .= cacti_stubs_runtime();

	foreach (cacti_stubs_core($cacti) as $function) {
		$name = $function['name'];

		// a polyfill of a function this PHP provides
		if (function_exists($name) && (new ReflectionFunction($name))->isInternal()) {
			continue;
		}

		$return = $function['return'] === '' ? '' : ' : ' . $function['return'];
		$call   = 'cacti_stub_result(' . var_export($name, true) . ', func_get_args(), ' . (cacti_stubs_nullable($function['return']) ? 'true' : 'false') . ')';
		$type   = strtolower($function['return']);

		if ($type === 'void') {
			$body = "\t\t" . $call . ";\n";
		} elseif ($type === 'never') {
			$body = "\t\t" . $call . ";\n\n\t\tthrow new LogicException(" . var_export($name . '() returned', true) . ");\n";
		} else {
			$body = "\t\treturn " . $call . ";\n";
		}

		$output .= '// ' . $function['file'] . "\n";
		$output .= 'if (!function_exists(' . var_export($name, true) . ")) {\n";
		$output .= "\tfunction " . $name . '(' . $function['params'] . ')' . $return . " {\n" . $body . "\t}\n}\n\n";
	}

	return $output;
}

function cacti_stubs_runtime() : string {
	return <<<'PHP'
		if (!function_exists('cacti_stub_set')) {
			/** Sets what a stub returns: a value, or a Closure that receives the call's arguments. */
			function cacti_stub_set(string $function, mixed $result) : void {
				$GLOBALS['cacti_stubs']['set'][strtolower($function)] = $result;
			}

			/** Queues results that successive calls take before the set result applies. */
			function cacti_stub_queue(string $function, mixed ...$results) : void {
				$key = strtolower($function);

				if (!isset($GLOBALS['cacti_stubs']['queue'][$key])) {
					$GLOBALS['cacti_stubs']['queue'][$key] = [];
				}

				array_push($GLOBALS['cacti_stubs']['queue'][$key], ...$results);
			}

			/** @return list<array<int, mixed>> the arguments of each call */
			function cacti_stub_calls(string $function) : array {
				return $GLOBALS['cacti_stubs']['calls'][strtolower($function)] ?? [];
			}

			function cacti_stub_reset() : void {
				$GLOBALS['cacti_stubs'] = ['set' => [], 'queue' => [], 'calls' => []];
			}

			function cacti_stub_result(string $function, array $args, bool $nullable) : mixed {
				$key = strtolower($function);

				$GLOBALS['cacti_stubs']['calls'][$key][] = $args;

				if (!empty($GLOBALS['cacti_stubs']['queue'][$key])) {
					$result = array_shift($GLOBALS['cacti_stubs']['queue'][$key]);
				} elseif (array_key_exists($key, $GLOBALS['cacti_stubs']['set'])) {
					$result = $GLOBALS['cacti_stubs']['set'][$key];
				} elseif ($nullable) {
					return null;
				} else {
					throw new LogicException('The Cacti stub ' . $function . '() has no configured result');
				}

				return $result instanceof Closure ? $result(...$args) : $result;
			}

			cacti_stub_reset();
		}


		PHP;
}

/**
 * @return list<string> one line for each parameter that differs
 */
function cacti_stubs_check(string $cacti, array $stub_files) : array {
	$core     = cacti_stubs_core($cacti);
	$problems = [];

	foreach ($stub_files as $file) {
		$source = @file_get_contents($file);

		if ($source === false) {
			throw new RuntimeException('Cannot read ' . $file);
		}

		foreach (cacti_stubs_declarations($source) as $key => $stub) {
			if (!isset($core[$key])) {
				continue;
			}

			$expected = cacti_stubs_parameters($core[$key]['params']);
			$actual   = cacti_stubs_parameters($stub['params']);
			$label    = $file . ': ' . $stub['name'] . '(' . $stub['params'] . ') differs from ' . $core[$key]['file'] . ': ' . $core[$key]['name'] . '(' . $core[$key]['params'] . ')';

			for ($position = 0; $position < max(count($expected), count($actual)); $position++) {
				if (!isset($actual[$position])) {
					$problems[] = $label . ': parameter $' . $expected[$position]['name'] . ' is missing';
				} elseif (!isset($expected[$position])) {
					$problems[] = $label . ': parameter $' . $actual[$position]['name'] . ' is not in core';
				} else {
					foreach (['name', 'reference', 'variadic', 'optional'] as $fact) {
						if ($expected[$position][$fact] !== $actual[$position][$fact]) {
							$problems[] = $label . ': parameter ' . ($position + 1) . ' ' . $fact . ' is ' . var_export($actual[$position][$fact], true) . ', core has ' . var_export($expected[$position][$fact], true);
						}
					}
				}
			}
		}
	}

	return $problems;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	$mode  = $argv[1] ?? '';
	$cacti = isset($argv[2]) ? rtrim($argv[2], '/') : '';

	if (!in_array($mode, ['generate', 'check'], true) || !is_dir($cacti . '/lib') || ($mode === 'check' && $argc < 4)) {
		fwrite(STDERR, "usage: cacti-stubs.php generate <cacti-dir> [<output-file>]\n       cacti-stubs.php check <cacti-dir> <stub-file>...\n");

		exit(2);
	}

	try {
		if ($mode === 'generate') {
			$stubs = cacti_stubs_generate($cacti);

			if (isset($argv[3])) {
				if (file_put_contents($argv[3], $stubs) === false) {
					throw new RuntimeException('Cannot write ' . $argv[3]);
				}
			} else {
				print $stubs;
			}

			exit(0);
		}

		$problems = cacti_stubs_check($cacti, array_slice($argv, 3));
	} catch (Throwable $e) {
		fwrite(STDERR, $e->getMessage() . "\n");

		exit(2);
	}

	foreach ($problems as $problem) {
		print $problem . "\n";
	}

	print count($problems) ? 'FAIL: ' . count($problems) . " stub parameters differ from Cacti\n" : "Stub signatures match Cacti\n";

	exit(count($problems) ? 1 : 0);
}
