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

namespace Cacti\Test\TestDataSourceDelta;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (array('SQL_NO_CACHE' => '', 'DATA_INPUT_TYPE_SCRIPT' => 1, 'DATA_INPUT_TYPE_SNMP' => 2, 'DATA_INPUT_TYPE_SNMP_QUERY' => 3,
	'DATA_INPUT_TYPE_SCRIPT_QUERY' => 4, 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER' => 5, 'DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER' => 6,
	'POLLER_ACTION_SCRIPT' => 1, 'POLLER_ACTION_SCRIPT_PHP' => 2) as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', 'test_data_source', __NAMESPACE__);

function db_fetch_row_prepared($sql, $params = array()) {
	return str_contains($sql, 'FROM host') ? array('id' => 1) : array('id' => 7, 'type_id' => $GLOBALS['tds_type'],
		'data_template_data_id' => 3, 'data_template_id' => 2, 'active' => 'on', 'rrd_step' => 300, 'name' => 'fixture');
}
function db_fetch_assoc_prepared($sql, $params = array()) { return array(array('id' => 1), array('id' => 2)); }
function db_fetch_cell_prepared($sql, $params = array()) { return 0; }
function get_full_test_script_path($data_template_id, $host_id) { return '/cacti/scripts/ss_delta.php ss_delta 1'; }
function read_config_option($name) { return '/usr/bin/php'; }
function cacti_escapeshellcmd($value) { return $value; }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function dsv_log($label, $value, $level = 0) {}
function file_exists($path) { return true; }
function prepare_validate_result(&$result) { return (bool) preg_match('/^(\w+:-?[\d.]+\s*)+$/', $result); }
function shell_exec($command) {
	$GLOBALS['tds_commands'][] = $command;

	return array_shift($GLOBALS['tds_outputs']);
}

beforeEach(function () {
	$GLOBALS['tds_commands'] = array();
});

test('a script without a sample on its first run is run once more', function ($type, $first, $command) {
	$GLOBALS['tds_type']    = $type;
	$GLOBALS['tds_outputs'] = array($first, 'reads:0 writes:12');

	expect(test_data_source(2, 1))->toBeTrue()
		->and($GLOBALS['tds_commands'])->toBe(array($command, $command));
})->with(array(
	'script server' => array(DATA_INPUT_TYPE_PHP_SCRIPT_SERVER, 'reads:U writes:U', '/usr/bin/php -q /cacti/scripts/ss_delta.php 1'),
	'script'        => array(DATA_INPUT_TYPE_SCRIPT, 'U', '/cacti/scripts/ss_delta.php ss_delta 1'),
));

test('a valid first sample is not taken twice, and a second U still fails', function () {
	$GLOBALS['tds_type']    = DATA_INPUT_TYPE_PHP_SCRIPT_SERVER;
	$GLOBALS['tds_outputs'] = array('reads:3 writes:4');

	expect(test_data_source(2, 1))->toBeTrue()
		->and($GLOBALS['tds_commands'])->toHaveCount(1);

	$GLOBALS['tds_commands'] = array();
	$GLOBALS['tds_outputs']  = array('reads:U writes:U', 'reads:U writes:U', 'reads:1 writes:1');

	expect(test_data_source(2, 1))->toBeFalse()
		->and($GLOBALS['tds_commands'])->toHaveCount(2);
});
