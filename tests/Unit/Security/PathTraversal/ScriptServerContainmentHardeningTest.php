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

/**
 * Tests for the script-server path containment hardening.
 *
 * The script server validates the include file against the configured Cacti
 * script roots (CACTI_PATH_SCRIPTS and CACTI_PATH_PLUGINS) via
 * script_server_path_is_allowed(), and only dispatches a user function defined
 * by that resolved include file.
 *
 * get_script_query_path() sanitizes the base script path to block command
 * injection from malicious templates. It must NOT run the path through
 * cacti_escapeshellcmd() on Windows, which replaces every backslash (the path
 * separator) with a space and corrupts 'C:\path\script.php' into
 * 'C: path script.php'; the script server then truncates the include file at
 * the first space to 'C:' and the containment check rejects it. On Windows a
 * path carrying a shell metacharacter is refused and any other path is kept
 * intact, backslash separators included.
 *
 * The suites call the unchanged production functions: the containment helper
 * and request validation against a real temporary directory tree, and
 * get_script_query_path() in a child process per platform. Only the order of
 * calls inside the script_server.php entry point, which loops on stdin, is
 * checked as source text.
 */

namespace CactiScriptServerContainmentTests;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

if (!function_exists(__NAMESPACE__ . '\\script_server_path_is_allowed')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/script_server.php', 'script_server_path_is_allowed', __NAMESPACE__);
}

// ---------------------------------------------------------------------------
// Source-scan suite (secondary lint — does NOT substitute for runtime tests)
// ---------------------------------------------------------------------------

require_once dirname(__DIR__, 4) . '/lib/poller.php';
require_once dirname(__DIR__, 4) . '/lib/script_server.php';

$ss = file_get_contents(__DIR__ . '/../../../../script_server.php');
$dq = file_get_contents(__DIR__ . '/../../../../lib/data_query.php');

test('script_server defines the path containment helper', function () {
	// a sibling directory that merely shares the root's name prefix is outside it
	$base    = sys_get_temp_dir() . '/ss_helper_' . getmypid();
	$sibling = $base . '_evil';

	mkdir($base);
	mkdir($sibling);
	touch($base . '/ok.php');
	touch($sibling . '/x.php');

	expect(function_exists('script_server_path_is_allowed'))->toBeTrue()
		->and(\script_server_path_is_allowed(realpath($base . '/ok.php'), [$base]))->toBeTrue()
		->and(\script_server_path_is_allowed(realpath($sibling . '/x.php'), [$base]))->toBeFalse();

	unlink($base . '/ok.php');
	unlink($sibling . '/x.php');
	rmdir($base);
	rmdir($sibling);
});

test('script_server builds the allowed roots from the scripts and plugins paths', function () use ($ss) {
	$roots = \script_server_allowed_roots();

	expect($roots)->toBe(array_values(array_unique([CACTI_PATH_SCRIPTS, CACTI_PATH_PLUGINS])))
		->and($roots)->toContain(CACTI_PATH_SCRIPTS)
		->and($roots)->toContain(CACTI_PATH_PLUGINS)
		->and($roots)->not->toContain(CACTI_PATH_BASE);

	// script_server.php is an entry point that loops on stdin, so only its
	// wiring can be checked as text: it must take its roots from this function
	expect($ss)->toContain('$allowed_roots     = script_server_allowed_roots();');
});

test('script_server validates the include file against the allowed roots before loading', function () use ($ss) {
	$base = sys_get_temp_dir() . '/ss_validate_' . getmypid();
	$out  = $base . '_outside';

	mkdir($base . '/scripts', 0700, true);
	mkdir($out);
	touch($base . '/scripts/ss_ok.php');
	touch($base . '/scripts/notes.txt');
	touch($out . '/ss_evil.php');

	$roots = [$base];
	$ok    = realpath($base . '/scripts/ss_ok.php');

	// a script inside a root is resolved to its canonical path and its arguments parsed
	expect(\script_server_validate_request($ok . " ss_ok 'a' 'b'", $roots))->toBe([$ok, 'ss_ok', ['a', 'b']]);

	// a script outside every root, a traversal back out of one, a non-PHP file,
	// a missing file and a malformed function name are all refused before any load
	expect(\script_server_validate_request(realpath($out . '/ss_evil.php') . ' ss_evil', $roots))->toBeFalse()
		->and(\script_server_validate_request($base . '/scripts/../../' . basename($out) . '/ss_evil.php ss_evil', $roots))->toBeFalse()
		->and(\script_server_validate_request($base . '/scripts/notes.txt ss_ok', $roots))->toBeFalse()
		->and(\script_server_validate_request($base . '/scripts/missing.php ss_ok', $roots))->toBeFalse()
		->and(\script_server_validate_request($ok . ' ss_ok;id', $roots))->toBeFalse();

	// the real roots do not include the install base
	expect(\script_server_validate_request(CACTI_PATH_BASE . '/include/config.php ss_ok', \script_server_allowed_roots()))->toBeFalse();

	unlink($base . '/scripts/ss_ok.php');
	unlink($base . '/scripts/notes.txt');
	unlink($out . '/ss_evil.php');
	rmdir($base . '/scripts');
	rmdir($base);
	rmdir($out);

	// the entry point must validate before it loads the file; the loop cannot run here
	$guard = strpos($ss, 'script_server_validate_request($input_string, $allowed_roots)');
	$load  = strpos($ss, 'require_once($include_file)');

	expect($guard)->not->toBeFalse()
		->and($load)->not->toBeFalse()
		->and($guard)->toBeLessThan($load);
});

test('script_server refuses PHP internal functions and validates the function source file', function () {
	$file = dirname(__DIR__, 3) . '/Fixtures/script_server_functions.php';

	require_once $file;

	expect(\script_server_function_rejection('strlen', $file))->toBe('is a PHP internal function')
		->and(\script_server_function_rejection('shell_exec', $file))->toBe('is a PHP internal function')
		->and(\script_server_function_rejection('get_cacti_version', $file))->toBe('is not defined by the requested script file')
		->and(\script_server_function_rejection('ss_fixture_echo', $file))->toBe('');
});

test('get_script_query_path preserves Windows path separators while rejecting cmd.exe metacharacters', function () use ($dq) {
	$start = strpos($dq, 'function get_script_query_path(');
	$body  = substr($dq, $start, 3200);

	expect($body)->toContain("CACTI_SERVER_OS == 'win32'")
		->and($body)->toContain("preg_match('/[&|<>^%;$`#*?\\[\\]{}]/', \$base_command)")
		->and($body)->toContain('$base_command = $parsed_script_path;')
		->and($body)->toContain('cacti_escapeshellcmd($parsed_script_path)');
});

test('get_script_query_path checks for traversal after sanitizing', function () use ($dq) {
	$start = strpos($dq, 'function get_script_query_path(');
	$body  = substr($dq, $start, 3200);

	$check = strpos($body, "str_contains(str_replace(['\"', \"'\"], '', \$base_command), '..')");
	$build = strpos($body, '$base_command = cacti_escapeshellcmd($parsed_script_path);');

	expect($build)->not->toBeFalse()
		->and($check)->not->toBeFalse()
		->and($check)->toBeGreaterThan($build)
		->and($body)->not->toContain("strpos(\$parsed_script_path, '..')");
});

// ---------------------------------------------------------------------------
// Runtime suite — exercises the unchanged production functions
// ---------------------------------------------------------------------------

test('containment accepts a file inside the configured root', function () {
	$base = sys_get_temp_dir() . '/ss_contain_' . uniqid();
	mkdir($base . '/scripts', 0700, true);
	$script = $base . '/scripts/ss_host_disk.php';
	file_put_contents($script, "<?php\n");

	expect(script_server_path_is_allowed(realpath($script), [$base]))->toBeTrue();

	unlink($script);
	rmdir($base . '/scripts');
	rmdir($base);
});

test('containment rejects a file outside every configured root', function () {
	$base = sys_get_temp_dir() . '/ss_contain_' . uniqid();
	mkdir($base, 0700, true);

	$outside = tempnam(sys_get_temp_dir(), 'ss_outside_');

	expect(script_server_path_is_allowed(realpath($outside), [$base]))->toBeFalse();

	unlink($outside);
	rmdir($base);
});

test('containment rejects an unresolved path', function () {
	expect(script_server_path_is_allowed(false, [sys_get_temp_dir()]))->toBeFalse();
});

/* get_script_query_path() reads CACTI_SERVER_OS, a constant, so each case
 * runs the production function in its own process. */
test('get_script_query_path builds the command and rejects traversal', function (string $os, string $path, string $args, string $expected) {
	$result = \cacti_test_isolated_probe(dirname(__DIR__, 4) . '/tests/Fixtures/Core/ScriptQueryPath.php', [$os, $path, $args]);

	expect($result['command'])->toBe($expected)
		->and($result['rejected'])->toBe($expected === '');
})->with([
	'win32 backslash path is kept'        => ['win32', 'C:\\Apache24\\htdocs\\cacti\\scripts\\ss_host_disk.php ss_host_disk', 'get total 2', 'C:\\Apache24\\htdocs\\cacti\\scripts\\ss_host_disk.php ss_host_disk "get" "total" "2"'],
	'win32 placeholder path'              => ['win32', '|path_cacti|/scripts/ss_host_cpu.php ss_host_cpu', '', 'C:\\Apache24\\htdocs\\cacti\\scripts\\ss_host_cpu.php ss_host_cpu '],
	'win32 Program Files (x86) is kept'   => ['win32', '"C:\\Program Files (x86)\\cacti\\scripts\\ss_host_disk.php" ss_host_disk', '', '"C:\\Program Files (x86)\\cacti\\scripts\\ss_host_disk.php" ss_host_disk '],
	'win32 command chaining rejected'     => ['win32', 'C:\\x\\ss.php & calc.exe', '', ''],
	'win32 percent rejected'              => ['win32', 'C:\\x\\%COMSPEC%ss.php', '', ''],
	'win32 caret rejected'                => ['win32', 'C:\\x\\a^b.php', '', ''],
	'win32 POSIX shell syntax rejected'   => ['win32', 'C:\\x\\ss.php;id', '', ''],
	'win32 dollar rejected'               => ['win32', 'C:\\x\\$x.php', '', ''],
	'win32 unpaired quote rejected'       => ['win32', 'C:\\x\\ss.php" x', '', ''],
	'win32 line break rejected'           => ['win32', "C:\\x\\ss.php\ncalc.exe", '', ''],
	'win32 quoted path with spaces'       => ['win32', '"C:\\Program Files\\Cacti\\scripts\\test.php" test', '"two words"', '"C:\\Program Files\\Cacti\\scripts\\test.php" test "two words"'],
	'win32 traversal'                     => ['win32', 'C:\\x\\scripts\\..\\ss.php', '', ''],
	'win32 dots split by ;'               => ['win32', 'C:\\x\\scripts\\.;.\\ss.php', '', ''],
	'win32 dots split by %'               => ['win32', 'C:\\x\\scripts\\.%.\\ss.php', '', ''],
	'win32 traversal split by quotes'     => ['win32', '/cacti/scripts/."."/x.php', '', ''],
	'win32 nested split dots'             => ['win32', 'C:\\x\\scripts\\.^.\\.#.\\ss.php', '', ''],
	'win32 drive relative traversal'      => ['win32', 'C:..\\ss.php', '', ''],
	'win32 dots inside a name'            => ['win32', 'C:\\x\\scripts..old\\ss.php', '', ''],
	'unix placeholder path'               => ['unix', '|path_cacti|/scripts/ss_host_disk.php ss_host_disk', 'get total 2', "/srv/cacti/scripts/ss_host_disk.php ss_host_disk 'get' 'total' '2'"],
	'unix metacharacters are escaped'     => ['unix', '/srv/cacti/scripts/label;literal', '', '/srv/cacti/scripts/label\\;literal '],
	'unix traversal split by quotes'      => ['unix', '/srv/cacti/scripts/."."/x.php', '', ''],
	'unix traversal split by apostrophes' => ['unix', "/srv/cacti/scripts/.'.'/x.php", '', ''],
	'unix line break rejected'            => ['unix', "/srv/cacti/scripts/x.php\nid", '', ''],
	'unix traversal'                      => ['unix', '/srv/cacti/scripts/../ss.php', '', ''],
]);
