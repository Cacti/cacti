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
 * original line numbers against an in-memory request stream (#8643), with the
 * request helpers of lib/script_server.php loaded at their original lines.
 *
 *   work       a request for a script outside the allowed roots, then a
 *              request for a function that is already loaded, then quit
 *   standalone quit without any request
 *
 * The Script Server serves only scripts below scripts/ and plugins/, so the
 * served function lives in a temporary plugin directory that stands in for
 * plugins/, and the same request for a function in this file, under tests/,
 * is refused with U. The poller reads one reply line per request, so once it
 * has sent work the quit request must stay silent; a stand-alone session
 * still announces the shutdown. Prints the loop output as JSON and exits
 * non-zero when it differs.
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
	'work'       => "U\nvalue:42\n",
	'standalone' => 'PHP Script Server Shutdown request received, exiting' . PHP_EOL,
];

if (!isset($expected[$mode])) {
	fwrite(\STDERR, "Usage: ScriptServerRequestLoop.php work|standalone\n");

	exit(2);
}

// A temporary plugin directory stands in for plugins/, so no script is added to the tree.
$plugins = sys_get_temp_dir() . '/cacti-loop-probe-' . bin2hex(random_bytes(6));
mkdir($plugins . '/loopprobe', 0700, true);
$plugins = realpath($plugins);
$served  = $plugins . '/loopprobe/ss_loop_probe.php';
file_put_contents($served, "<?php\nnamespace " . __NAMESPACE__ . ";\nfunction ss_loop_probe_value(\$value) {\n\treturn \"value:\$value\";\n}\n");

$requests = fopen('php://memory', 'w+');
fwrite($requests, ($mode === 'work'
	? __FILE__ . ' ' . __NAMESPACE__ . '\\ss_loop_value 42' . "\n" . $served . ' ' . __NAMESPACE__ . '\\ss_loop_probe_value 42' . "\n"
	: '') . "quit\n");
rewind($requests);

// The loop names these unqualified, so the fixture namespace supplies them.
define(__NAMESPACE__ . '\STDIN', $requests);
define(__NAMESPACE__ . '\STDOUT', fopen('php://memory', 'w+'));
define(__NAMESPACE__ . '\CACTI_PATH_BASE', $root);
define(__NAMESPACE__ . '\CACTI_PATH_SCRIPTS', $root . '/scripts');
define(__NAMESPACE__ . '\CACTI_PATH_PLUGINS', $plugins);
define(__NAMESPACE__ . '\CACTI_SERVER_OS', 'unix');
define(__NAMESPACE__ . '\MAX_POLLER_RUNTIME', 300);
class_alias(\ReflectionFunction::class, __NAMESPACE__ . '\ReflectionFunction');
class_alias(\ReflectionException::class, __NAMESPACE__ . '\ReflectionException');

function ss_loop_value($value) {
	return "value:$value";
}

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
}

function db_close($db_conn = false) {
	return true;
}

function script_server_log_request($pid, $ctr, $include_file, $function, $parameter_array, $enabled = null, $request = '') {
}

function script_server_log_response($pid, $ctr, $result, $enabled = null, $request = '') {
}

function script_server_redact_params($params, $secrets = null) {
	return $params;
}

function cacti_count($array) {
	return is_countable($array) ? count($array) : 0;
}

function cacti_strtoupper($string) {
	return strtoupper((string) $string);
}

// The request loop calls the helpers in lib/script_server.php.
preg_match_all('/^function (\w+)\(/m', (string) file_get_contents($root . '/lib/script_server.php'), $helpers);

foreach ($helpers[1] as $function) {
	\cacti_fixture_source_function($root . '/lib/script_server.php', $function, __NAMESPACE__);
}

// The function is already loaded when the request arrives, as in a worker that served it before.
require_once $served;

// The loop ends the process on quit, so the result is checked at shutdown.
register_shutdown_function(static function () use ($mode, $expected, $plugins, $served) : void {
	@unlink($served);
	@rmdir($plugins . '/loopprobe');
	@rmdir($plugins);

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
$allowed_roots           = script_server_allowed_roots();
$failed_includes         = [];
$input_nonblocking       = @stream_set_blocking(STDIN, false);
$debug_logging           = false;
$output_guard_level      = script_server_start_output_guard();

require \cacti_fixture_source_region($root . '/script_server.php', '/^(while \(1\) \{\n.*?^\}\n)/ms', __NAMESPACE__);
