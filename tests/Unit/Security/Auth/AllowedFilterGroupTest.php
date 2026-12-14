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
 * The device, graph and graph template lists accept a filter from the caller
 * and add the permission conditions to it. A filter with alternatives must be
 * judged as a whole, or only its last alternative is limited to what the user
 * may view.
 */

namespace AllowedFilterGroupTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (array('get_policy_where', 'get_allowed_devices', 'get_allowed_site_devices', 'get_allowed_graphs', 'get_allowed_aggregate_graphs', 'get_allowed_graph_templates', 'get_allowed_trees') as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

function auth_valid_user($user_id) {
	return true;
}

function read_config_option($name) {
	return $name == 'auth_method' ? $GLOBALS['filter_group_auth'] : 1;
}

function read_user_setting($name, $default = false, $force = false, $user_id = 0) {
	return $GLOBALS['filter_group_hide'];
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function get_simple_device_perms($user_id) {
	return false;
}

function get_simple_graph_perms($user_id) {
	return false;
}

function get_policies($user_id) {
	return array(array('id' => $user_id, 'type' => 'user', 'policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2));
}

function get_total_row_data($user_id, $sql, $params, $type) {
	return 0;
}

function db_fetch_cell($sql) {
	return 7;
}

function db_fetch_assoc($sql) {
	$GLOBALS['filter_group_sql'][] = (string) preg_replace('/\s+/', ' ', $sql);

	return array();
}

beforeEach(function () {
	$GLOBALS['filter_group_sql']  = array();
	$GLOBALS['filter_group_hide'] = '';
	$GLOBALS['filter_group_auth'] = 1;
	$_SESSION['sess_user_id'] = 5;
});

test('a filter with alternatives is grouped before the permission conditions', function ($function, $hide) {
	$total                        = 0;
	$GLOBALS['filter_group_hide'] = $hide;

	if ($function == 'get_allowed_site_devices') {
		get_allowed_site_devices(3, 'h.id = 1 OR h.id = 2', 'description', '', $total);
	} else {
		(__NAMESPACE__ . '\\' . $function)('h.id = 1 OR h.id = 2', '', '', $total, 0, 7);
	}

	expect($GLOBALS['filter_group_sql'][0])->toContain('(h.id = 1 OR h.id = 2) AND ')
		->toContain('user_id = 5')
		->and(substr_count($GLOBALS['filter_group_sql'][0], '('))->toBe(substr_count($GLOBALS['filter_group_sql'][0], ')'));
})->with(array(
	'get_allowed_devices',
	'get_allowed_site_devices',
	'get_allowed_graphs',
	'get_allowed_aggregate_graphs',
	'get_allowed_graph_templates',
))->with(array('all devices' => '', 'disabled devices hidden' => 'on'));

test('an empty filter adds no empty group', function ($function) {
	$total = 0;

	if ($function == 'get_allowed_site_devices') {
		get_allowed_site_devices(3, '', 'description', '', $total);
	} else {
		(__NAMESPACE__ . '\\' . $function)('', '', '', $total);
	}

	expect($GLOBALS['filter_group_sql'][0])->not->toContain('()')
		->toContain('user_id = 5');
})->with(array(
	'get_allowed_devices',
	'get_allowed_site_devices',
	'get_allowed_graphs',
	'get_allowed_aggregate_graphs',
	'get_allowed_graph_templates',
));

test('a tree filter with alternatives lists only published trees when authentication is off', function () {
	$GLOBALS['filter_group_auth'] = 0;

	$sql = preg_replace('/\s+/', ' ', get_allowed_trees(false, true, 'id = 1 OR id = 2'));

	expect($sql)->toContain("WHERE enabled='on' AND (id = 1 OR id = 2)");
});
