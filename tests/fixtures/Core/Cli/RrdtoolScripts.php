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

// Runs a command line script, or the RRDtool version check, as a whole with a stubbed database. The
// arguments are the file to run, a JSON scenario and the arguments of the script.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$fixture_root = dirname(__DIR__, 4);
$fixture_file = $argv[1];
$fixture      = json_decode($argv[2], true, 8, JSON_THROW_ON_ERROR);

require $fixture_root . '/include/global_constants.php';

define('CACTI_SERVER_OS', $fixture['os'] ?? 'unix');
define('CACTI_PATH_RRA', $fixture['directory'] . '/rra');
define('POLLER_ID', 1);

function read_config_option(string $name) : string {
	return ['path_rrdtool' => $GLOBALS['fixture']['rrdtool'], 'poller_interval' => '300'][$name] ?? '';
}

function cacti_log(string $message, bool $output = false, string $environ = '', int $level = 0) : bool {
	return fwrite(STDERR, $message . PHP_EOL) !== false;
}

function get_cacti_cli_version() : string {
	return '1.3.0';
}

/** The rows of the first table in the scenario that the query reads from. */
function fixture_rows(string $sql) : array {
	preg_match('/\bFROM\s+`?(\w+)/', $sql, $matches);

	return $GLOBALS['fixture']['tables'][$matches[1]] ?? [];
}

function db_fetch_cell(string $sql) : mixed {
	return null;
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return $params[0];
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return fixture_rows($sql)[0] ?? [];
}

function db_fetch_assoc(string $sql) : array {
	return fixture_rows($sql);
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return fixture_rows(str_contains($sql, 'DISTINCT dsp.id') ? 'FROM data_source_profiles' : $sql);
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	print 'SQL ' . preg_replace('/\s+/', ' ', $sql) . ' ' . json_encode($params) . PHP_EOL;

	return true;
}

foreach (['cacti_sizeof', 'cacti_escapeshellarg', 'cacti_escapeshellcmd', 'cacti_rrdtool_read_answer', 'cacti_version_compare', 'version_to_bits', 'format_cacti_version', 'get_supported_rrdtool_version', 'is_resource_writable', 'array_rekey', 'read_poller_interval'] as $function) {
	cacti_fixture_source_function($fixture_root . '/lib/functions.php', $function, '');
}

if ($fixture_file === 'lib/functions.php') {
	$rrdtool_versions = ['1.3' => '1.3+', '1.7.2' => '1.7.2+', '1.8' => '1.8+'];

	cacti_fixture_source_function($fixture_root . '/lib/functions.php', 'get_installed_rrdtool_version', '');

	print json_encode(get_installed_rrdtool_version());

	exit(0);
}

if ($fixture['closed_pipe'] ?? false) {
	$fixture_pipe = fopen('php://memory', 'r+');
	fclose($fixture_pipe);

	cacti_fixture_source_function($fixture_root . '/' . $fixture_file, 'rrdtool_pipe_execute', '');

	print rrdtool_pipe_execute("info a.rrd\r\n", [$fixture_pipe, $fixture_pipe]);

	exit(0);
}

$heartbeats      = [600 => '10 Minutes', 900 => '15 Minutes'];
$_SERVER['argv'] = array_merge([$fixture_file], array_slice($argv, 3));

// the stubs above replace the Cacti environment, and the scenario brings its own rra folder
$fixture_source = preg_replace(
	['/^chdir\(.+\);$/m', '/^require(?:_once)?\(.*cli_check\.php\'\);$/m'],
	['chdir($fixture[\'directory\']);', ''],
	file_get_contents($fixture_root . '/' . $fixture_file), -1, $fixture_count
);

// rrdresize changes its folder and loads Cacti, update_heartbeat only loads Cacti
if ($fixture_count !== (['cli/rrdresize.php' => 2][$fixture_file] ?? 1)) {
	throw new RuntimeException('The script no longer loads Cacti as expected');
}

$fixture_script = tempnam(sys_get_temp_dir(), 'cacti-source-map-');
file_put_contents($fixture_script, $fixture_source);
$GLOBALS['cacti_fixture_source_map'][$fixture_script] = $fixture_root . '/' . $fixture_file;

// the scripts end with exit(), so the copies are removed here
register_shutdown_function(static function () : void {
	array_map(unlink(...), array_filter(array_keys($GLOBALS['cacti_fixture_source_map']), is_file(...)));
});

// loaded in the global scope, because the functions of the scripts use its variables
require $fixture_script;
