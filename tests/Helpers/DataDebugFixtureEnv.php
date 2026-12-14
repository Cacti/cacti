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
*/

namespace Cacti\Test\DataDebug;

use DataDebugSqliteRuntime;

require_once __DIR__ . '/SourceSlice.php';
require_once __DIR__ . '/DataDebugSqliteRuntime.php';

/*
 * Shared isolated-process stubs for data_debug.php and lib/dsdebug.php probes.
 * Both the CLI fixture probe and the built-in HTTP router run in their own
 * child PHP processes and share this namespace without duplicating stub code.
 */

class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return isset($GLOBALS['cacti_test_nonce']) ? (string) $GLOBALS['cacti_test_nonce'] : '';
	}
}

function __(string $text) : string {
	$args = func_get_args();
	array_shift($args);

	return DataDebugSqliteRuntime::translate($text, $args);
}

function __esc(string $text) : string {
	$args = func_get_args();
	array_shift($args);

	return html_escape(DataDebugSqliteRuntime::translate($text, $args));
}

function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_unserialize($value) {
	return DataDebugSqliteRuntime::safeUnserialize($value);
}

function read_config_option(string $name) : string {
	if ($name === 'graph_auth_method' && isset($GLOBALS['graph_auth_method'])) {
		return (string) $GLOBALS['graph_auth_method'];
	}

	return $name === 'path_rrdtool' ? '/usr/bin/rrdtool' : '';
}

function read_user_setting(string $name, $default = false) {
	return $default;
}

function db_table_exists(string $table) : bool {
	return DataDebugSqliteRuntime::tableExists($table);
}

function db_fetch_assoc(string $sql) : array {
	return DataDebugSqliteRuntime::fetchAll($sql);
}

function db_fetch_assoc_prepared(string $sql, array $params = array()) : array {
	return DataDebugSqliteRuntime::fetchAssocPrepared($sql, $params);
}

function db_fetch_row_prepared(string $sql, array $params = array()) : array {
	return DataDebugSqliteRuntime::fetchRowPrepared($sql, $params);
}

function db_execute_prepared(string $sql, array $params = array()) : bool {
	return DataDebugSqliteRuntime::executePrepared($sql, $params);
}

function set_error_handler($callback) {
	return DataDebugSqliteRuntime::installNamespaceErrorHandler($callback, __NAMESPACE__);
}

function dsdebug_error_handler($errno, $errmsg, $filename, $linenum, $vars = array()) : bool {
	return false;
}

function is_resource_writable(string $path) : bool {
	return is_writable($path);
}

function get_running_user() : string {
	return 'poller';
}

function rrdtool_function_info($id) : array {
	return array('last_update' => 2000);
}

function rrdtool_cacti_compare($id, array $rrdinfo) : array {
	return array();
}

function log_dsdebug_statistics(string $type, int $checks, int $issues) : void {
}

function cacti_log(string $message, bool $output = false, string $environ = 'SYSTEM') : void {
}

$cactiTestRoot = dirname(__DIR__, 2);
\cacti_fixture_source_function($cactiTestRoot . '/lib/html.php', 'html_escape', __NAMESPACE__);
\cacti_fixture_source_function($cactiTestRoot . '/lib/dsdebug.php', 'dsdebug_format_value', __NAMESPACE__);
\cacti_fixture_source_function($cactiTestRoot . '/lib/dsdebug.php', 'dsdebug_repair_status', __NAMESPACE__);
\cacti_fixture_source_function($cactiTestRoot . '/lib/dsdebug.php', 'dsdebug_poller_bottom', __NAMESPACE__);
\cacti_fixture_source_function($cactiTestRoot . '/data_debug.php', 'debug_view', __NAMESPACE__);
