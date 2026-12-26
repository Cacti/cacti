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

// Runs cli/add_device.php as a whole with stubbed library functions. The arguments are the script
// arguments; the device 'Existing' is the one that already exists.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$fixture_root = dirname(__DIR__, 4);
$fixture_args = array_slice($argv, 1);

require $fixture_root . '/include/global_constants.php';

define('POLLER_ID', 1);

function read_config_option(string $name) : string {
	return '';
}

function getHostTemplates() : array {
	return [0 => 'None', 1 => 'Generic'];
}

function getHostsByDescription() : array {
	return ['Existing' => 7];
}

function getAddresses() : array {
	return [];
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	print 'WRITE ' . preg_replace('/\s+/', ' ', $sql) . ' ' . json_encode($params) . PHP_EOL;

	return true;
}

function api_device_save() : int {
	print 'SAVE ' . json_encode(array_slice(func_get_args(), 2, 2)) . PHP_EOL;

	return 9;
}

function is_error_message() : bool {
	return false;
}

foreach (['cacti_sizeof', 'cacti_hostname_is_command_safe'] as $function) {
	cacti_fixture_source_function($fixture_root . '/lib/functions.php', $function, '');
}

$_SERVER['argv'] = array_merge(['cli/add_device.php'], $fixture_args);

// the stubs above replace the libraries the script loads
$fixture_source = preg_replace('/^require(?:_once)?\(.*\);$/m', '', file_get_contents($fixture_root . '/cli/add_device.php'));

$fixture_script = tempnam(sys_get_temp_dir(), 'cacti-source-map-');
file_put_contents($fixture_script, $fixture_source);
$GLOBALS['cacti_fixture_source_map'][$fixture_script] = $fixture_root . '/cli/add_device.php';

// the script ends with exit(), so the copy is removed here
register_shutdown_function(static function () : void {
	array_map(unlink(...), array_filter(array_keys($GLOBALS['cacti_fixture_source_map']), is_file(...)));
});

// loaded in the global scope, because the functions of the script use its variables
require $fixture_script;
