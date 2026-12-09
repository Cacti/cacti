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
 * GHSA-rjvj-r52f-8v5q (data-query script sink). On Windows the data-query
 * script runs through cmd.exe, which ignores \" and toggles quote-state on
 * every ", so cacti_escapeshellarg cannot stop & | ^ < > ( ). A rogue
 * monitored device supplies an SNMP index / system field (sysName etc.) that
 * is substituted into the argument list by get_script_query_path(); those must
 * be stripped before the argument is quoted. The real function is driven here
 * with a benign device-supplied marker on the win32 branch.
 */

namespace ScriptQueryWin32MetacharTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('CACTI_ESCAPE_CHARACTER')) {
	define('CACTI_ESCAPE_CHARACTER', '"');
}

$root = dirname(__DIR__, 4);
\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_escapeshellarg', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/data_query.php', 'get_script_query_path', __NAMESPACE__);

/* Stub the collaborators get_script_query_path() calls so the device-supplied
 * value reaches the escaping sink unchanged (identity substitution), modelling
 * an SNMP index/field value that a rogue device returned. */
function substitute_host_data($value, $l, $r, $host_id) {
	return $value;
}

function substitute_script_query_path($path) {
	return $path;
}

function cacti_escapeshellcmd($string) {
	return $string;
}

function cacti_log($string, $output = false, $environ = '', $level = '') {
	return true;
}

/* library_path points at a directory holding an empty variables.php so the
 * function's include_once() is satisfied without the full bootstrap. */
$GLOBALS['cacti_test_libdir'] = sys_get_temp_dir() . '/cacti-sq-' . getmypid();
@mkdir($GLOBALS['cacti_test_libdir']);
file_put_contents($GLOBALS['cacti_test_libdir'] . '/variables.php', "<?php\n");

test('get_script_query_path neutralises an injected device value on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';
	$config['library_path']    = $GLOBALS['cacti_test_libdir'];

	/* a single-quoted token so the value survives arg splitting as one part */
	$args = "'idx\" & calc.exe & '";
	$out  = get_script_query_path($args, 'script.pl', 1);

	expect($out)->not->toBeFalse();

	/* the device value is quoted with no surviving cmd.exe operator */
	expect(strpos($out, '&'))->toBeFalse();
	expect($out)->toContain('calc.exe');
	/* only the wrapping quote pair that cacti_escapeshellarg adds remains */
	expect(substr_count($out, '"'))->toBe(2);
});

test('get_script_query_path strips %VAR% from every device value on win32, not only hostnames', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';
	$config['library_path']    = $GLOBALS['cacti_test_libdir'];

	/* hostname placeholder: percent is stripped */
	$host = get_script_query_path("'|host_hostname|%USERNAME%'", 'script.pl', 1);
	expect(strpos($host, '%'))->toBeFalse();

	/* a non-hostname device value (e.g. an SNMP system field) is equally
	 * exposed to cmd.exe %VAR% expansion, so its percent is stripped too */
	$other = get_script_query_path("'sys%USERNAME%name'", 'script.pl', 1);
	expect(strpos($other, '%'))->toBeFalse();
	expect($other)->toContain('sys');
	expect($other)->toContain('name');
});

test('get_script_query_path strips !VAR! delayed-expansion markers on win32', function () : void {
	global $config;
	$config['cacti_server_os'] = 'win32';
	$config['library_path']    = $GLOBALS['cacti_test_libdir'];

	$out = get_script_query_path("'sys^!USERNAME!name'", 'script.pl', 1);
	expect(strpos($out, '!'))->toBeFalse();
	expect(strpos($out, '^'))->toBeFalse();
});
