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
 * The include files cli_check.php pulls in from include/, found by following
 * their own include statements; a checkout has config.php.dist, not config.php.
 *
 * @return list<string>
 */
function console_boot_include_files(string $dir, string $name = 'cli_check.php', array &$seen = []): array {
	if (isset($seen[$name]) || !is_file($dir . '/' . $name)) {
		return [];
	}

	$seen[$name] = true;
	$files       = [$dir . '/' . $name];

	preg_match_all('/^\s*(?:include|require)(?:_once)?\s*\(\s*(?:__DIR__|CACTI_PATH_INCLUDE)\s*\.\s*\'\/([\w.]+)\'/m', file_get_contents($dir . '/' . $name), $found);

	foreach ($found[1] as $included) {
		$files = array_merge($files, console_boot_include_files($dir, $included, $seen));
	}

	return $files;
}

/**
 * The variables a file assigns outside any function or class body: the ones
 * that are globals when the file is included at file scope.
 *
 * @return list<string>
 */
function console_file_scope_variables(string $source): array {
	$tokens  = token_get_all($source);
	$count   = count($tokens);
	$names   = [];
	$body    = 0;
	$pending = false;
	$loop    = false;
	$before  = null;
	$assigns = [T_PLUS_EQUAL, T_MINUS_EQUAL, T_CONCAT_EQUAL, T_COALESCE_EQUAL, T_INC, T_DEC];

	for ($i = 0; $i < $count; $i++) {
		$token = $tokens[$i];
		$id    = is_array($token) ? $token[0] : $token;

		if ($body === 0 && in_array($id, [T_FUNCTION, T_CLASS], true) && $before !== T_DOUBLE_COLON) {
			// not the "class" of Name::class
			$pending = true;
		} elseif ($id === T_FOREACH) {
			$loop = true;
		} elseif ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
			$body    += ($pending || $body > 0) ? 1 : 0;
			$pending = false;
		} elseif ($id === '}') {
			$body -= $body > 0 ? 1 : 0;
		} elseif ($body === 0 && !$pending && $id === T_AS && $loop) {
			// foreach (... as $key => $value); "use Name as Alias" has no loop before it
			$loop = false;

			for ($i++; $tokens[$i] !== ')'; $i++) {
				if (is_array($tokens[$i]) && $tokens[$i][0] === T_VARIABLE) {
					$names[substr($tokens[$i][1], 1)] = true;
				}
			}
		} elseif ($body === 0 && !$pending && $id === T_VARIABLE) {
			// skip whitespace and any subscripts to reach the operator
			$depth = 0;

			for ($next = $i + 1; $next < $count; $next++) {
				$ahead = is_array($tokens[$next]) ? $tokens[$next][0] : $tokens[$next];
				$depth += $ahead === '[' ? 1 : ($ahead === ']' ? -1 : 0);

				if ($depth === 0 && $ahead !== ']' && $ahead !== T_WHITESPACE) {
					break;
				}
			}

			if ($ahead === '=' || in_array($ahead, $assigns, true)) {
				$names[substr($token[1], 1)] = true;
			}
		}

		if ($id !== T_WHITESPACE) {
			$before = $id;
		}
	}

	return array_keys($names);
}

describe('CactiBootstrap', function (): void {
	it('reads only file-scope assignments', function (): void {
		$source = '<?php use A\\B as C; $one = C::class; $two[] = 1; foreach ($list as $key => $value) { $three .= "x"; }'
			. ' function f() { $inner = 1; } class D { public $prop = 1; } $read == $other; $four++;';

		expect(console_file_scope_variables($source))->toBe(['one', 'two', 'key', 'value', 'three', 'four']);
	});

	it('binds every variable the includes define at file scope', function (): void {
		$root    = dirname(__DIR__, 3);
		$defined = [];

		foreach (console_boot_include_files($root . '/include') as $file) {
			$source = file_get_contents($file);

			if (basename($file) === 'config.php.dist') {
				// the optional settings a site enables by removing the comment marker
				$source = preg_replace('/^(?:#|\/\/)(\$\w+\s*=)/m', '$1', $source);
			}

			$defined = array_merge($defined, console_file_scope_variables($source));
		}

		// superglobals are never rebound
		$defined = array_filter(array_unique($defined), static fn (string $name): bool => $name[0] !== '_');

		// a statement, not the word in a comment
		preg_match_all('/^\s*global\s+([^;]+);/m', file_get_contents($root . '/lib/Console/CactiBootstrap.php'), $statements);
		preg_match_all('/\$(\w+)/', implode(' ', $statements[1]), $bound);

		expect($defined)->toContain('database_default', 'user_auth_realms', 'messages', 'input_whitelist', 'no_http_headers')
			->and($bound[1])->not->toContain('root')
			->and(array_values(array_diff($defined, $bound[1])))->toBe([]);
	});
});
