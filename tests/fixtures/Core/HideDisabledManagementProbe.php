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
 * Runs the unchanged is_graph_allowed(), is_device_allowed(),
 * get_allowed_graphs() and get_allowed_devices() of lib/auth.php and
 * data_source_authorized() of data_sources.php for an administrator whose
 * "Hide Disabled Devices" setting is on, and asks whether graph 921 and
 * device 79, which is disabled, are allowed. The database is a stub that
 * finds the device only when the query does not hide disabled devices.
 *
 * With the argument denied it instead runs ds_edit() of data_sources.php for
 * a data source the user may not manage and prints the message and redirect.
 */

namespace CactiHideDisabledManagementProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$_SESSION = array('sess_user_id' => 1);

if (($argv[1] ?? '') == 'denied') {
	$GLOBALS['probe'] = array('messages' => array(), 'location' => '');

	define('MESSAGE_LEVEL_ERROR', 3);
	register_shutdown_function(function () {
		print json_encode($GLOBALS['probe'], JSON_THROW_ON_ERROR);
	});

	function get_filter_request_var($name) {
		return $name == 'id' ? 1449 : 0;
	}

	function get_request_var($name) {
		return get_filter_request_var($name);
	}

	function isempty_request_var($name) {
		return empty(get_filter_request_var($name));
	}

	function api_plugin_hook($name) {
	}

	function __($text) {
		return $text;
	}

	function data_source_authorized($local_data_id) {
		return false;
	}

	function raise_message($id, $message = '', $level = 0) {
		$GLOBALS['probe']['messages'][] = $id;
	}

	function header($location) {
		$GLOBALS['probe']['location'] = $location;
	}

	\cacti_fixture_source_function($root . '/data_sources.php', 'ds_edit', __NAMESPACE__);

	ds_edit();
}

function auth_valid_user($user_id) {
	return true;
}

function read_config_option($name) {
	return $name == 'auth_method' ? 1 : 0;
}

function read_user_setting($name, $default = false, $force = false, $user = 0) {
	return $name == 'hide_disabled' ? 'on' : $default;
}

function get_simple_graph_perms($user_id) {
	return true;
}

function get_simple_device_perms($user_id) {
	return true;
}

function get_policies($user_id) {
	return array();
}

function get_policy_where($method, $policies, $sql_where) {
	return $sql_where;
}

function get_total_row_data($user_id, $sql, $params, $type) {
	return db_fetch_cell($sql);
}

function db_fetch_assoc($sql) {
	return array();
}

/* device 79 is disabled, so a query hiding disabled devices finds nothing */
function db_fetch_cell($sql) {
	return strpos($sql, 'h.disabled = ""') !== false ? 0 : 1;
}

/* data source 1449 belongs to device 79 */
function db_fetch_cell_prepared($sql, $params = array()) {
	return 79;
}

foreach (array('is_graph_allowed', 'is_device_allowed', 'get_allowed_graphs', 'get_allowed_devices') as $function) {
	\cacti_fixture_source_function($root . '/lib/auth.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/data_sources.php', 'data_source_authorized', __NAMESPACE__);

print json_encode(array(
	'graph_view'             => is_graph_allowed(921),
	'graph_manage'           => is_graph_allowed(921, 0, false),
	'device_view'            => is_device_allowed(79),
	'device_manage'          => is_device_allowed(79, 0, false),
	'data_source_authorized' => data_source_authorized(1449),
), JSON_THROW_ON_ERROR);
