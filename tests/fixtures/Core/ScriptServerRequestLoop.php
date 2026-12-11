<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the unchanged Script Server request loop of script_server.php at its
 * original line numbers against an in-memory request stream (#8643).
 *
 *   work       a request for a function that is already loaded, then quit
 *   standalone quit without any request
 *
 * The poller reads one reply line per request, so once it has sent work the
 * quit request must stay silent; a stand-alone session still announces the
 * shutdown. Prints the loop output as JSON and exits non-zero when it differs.
 */

namespace Cacti\Test\ScriptServerLoop;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';

$mode     = $argv[1] ?? 'work';
$expected = [
	'work'       => "value:42\n",
	'standalone' => 'PHP Script Server Shutdown request received, exiting' . PHP_EOL,
];

if (!isset($expected[$mode])) {
	fwrite(\STDERR, "Usage: ScriptServerRequestLoop.php work|standalone\n");

	exit(2);
}

$requests = fopen('php://memory', 'w+');
fwrite($requests, ($mode === 'work' ? __FILE__ . ' ' . __NAMESPACE__ . '\\ss_loop_value 42' . "\n" : '') . "quit\n");
rewind($requests);

// The loop names these unqualified, so the fixture namespace supplies them.
define(__NAMESPACE__ . '\STDIN', $requests);
define(__NAMESPACE__ . '\STDOUT', fopen('php://memory', 'w+'));
define(__NAMESPACE__ . '\CACTI_PATH_BASE', $root);
define(__NAMESPACE__ . '\CACTI_SERVER_OS', 'unix');
define(__NAMESPACE__ . '\MAX_POLLER_RUNTIME', 300);
class_alias(\ReflectionFunction::class, __NAMESPACE__ . '\ReflectionFunction');
class_alias(\ReflectionException::class, __NAMESPACE__ . '\ReflectionException');

function ss_loop_value($value) {
	return "value:$value";
}

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = ''): void {
}

function db_close($db_conn = false) {
	return true;
}

function script_server_log_request($pid, $ctr, $include_file, $function, $parameter_array): void {
}

function script_server_log_response($pid, $ctr, $result): void {
}

function script_server_redact_params($params, $secrets = null) {
	return $params;
}

function cacti_count($array): int {
	return is_countable($array) ? count($array) : 0;
}

function cacti_strtoupper($string): string {
	return strtoupper((string) $string);
}

foreach (['parseArgs', 'script_server_log_parse_failure', 'script_server_log_missing_function', 'script_server_call', 'script_server_response', 'script_server_path_is_allowed'] as $function) {
	\cacti_fixture_source_function($root . '/script_server.php', $function, __NAMESPACE__);
}

// The loop ends the process on quit, so the result is checked at shutdown.
register_shutdown_function(static function () use ($mode, $expected) : void {
	rewind(STDOUT);
	$output = (string) stream_get_contents(STDOUT);

	fwrite(\STDOUT, json_encode(['mode' => $mode, 'output' => $output], JSON_THROW_ON_ERROR) . "\n");

	if ($output !== $expected[$mode]) {
		exit(1);
	}
});

$pid                     = getmypid();
$ctr                     = 0;
$parent_pid              = '';
$include_file            = '';
$start                   = time();
$called_by_script_server = false;

require \cacti_fixture_source_region($root . '/script_server.php', '/^(while \(1\) \{\n.*?^\}\n)/ms', __NAMESPACE__);
