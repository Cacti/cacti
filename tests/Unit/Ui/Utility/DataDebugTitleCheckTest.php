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

namespace Cacti\Test\DataDebugTitle;

/*
 * The data source check reports whether every variable in the title was
 * replaced. A title that still has a pipe has a variable left in it.
 */

require_once dirname(__DIR__, 4) . '/lib/dsdebug.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function db_table_exists(string $table) : bool {
	return true;
}

function db_fetch_assoc(string $sql) : array {
	return [['id' => 1, 'datasource' => 7, 'done' => 0, 'started' => time(), 'issue' => '', 'info' => serialize(['last_result' => '', 'valid_data' => ''])]];
}

function cacti_unserialize(string $value) : mixed {
	return unserialize($value, ['allowed_classes' => false]);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['local_data_id' => 7, 'active' => 'on', 'rrd_step' => 300];
}

function read_config_option(string $name) : string {
	return '';
}

function get_data_source_path(int $id, bool $expand) : string {
	return sys_get_temp_dir() . '/cacti-data-debug-missing-' . getmypid() . '/7.rrd';
}

function is_resource_writable(string $path) : bool {
	return false;
}

function get_running_user() : string {
	return 'cacti';
}

function get_data_source_title(int $id) : string {
	return $GLOBALS['data_debug_title'];
}

function rrdtool_function_info(int $id) : array {
	return [];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function __(string $text, mixed ...$args) : string {
	return $text;
}

function db_execute_prepared(string $sql, array $params) : bool {
	$GLOBALS['data_debug_saved'] = $params;

	return true;
}

function log_dsdebug_statistics(string $type, int $checks, int $issues) : void {
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/dsdebug.php', 'dsdebug_poller_bottom', __NAMESPACE__);

afterEach(function () {
	unset($GLOBALS['data_debug_title'], $GLOBALS['data_debug_saved']);
});

test('the check reports whether the title still has a variable in it', function (string $title, int $converted) {
	$GLOBALS['data_debug_title'] = $title;

	expect(dsdebug_poller_bottom())->toBeTrue();

	$info = unserialize($GLOBALS['data_debug_saved'][1], ['allowed_classes' => false]);

	expect($info['convert_name'])->toBe($converted);
})->with([
	'every variable is replaced' => ['Router - Traffic - eth0', 1],
	'a variable is left'         => ['Router - Traffic - |query_ifName|', 0],
	'no title'                   => ['', 1],
	'only a pipe'                => ['|', 0],
]);
