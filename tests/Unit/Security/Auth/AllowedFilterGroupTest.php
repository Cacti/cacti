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

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['get_policy_where', 'get_allowed_devices_where', 'get_allowed_devices', 'get_allowed_site_devices', 'get_allowed_graphs', 'get_allowed_aggregate_graphs', 'get_allowed_graph_templates'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

function auth_valid_user(int $user_id) : bool {
	return true;
}

function read_config_option(string $name) : mixed {
	return $name == 'auth_method' ? $GLOBALS['filter_group_auth'] : 1;
}

function read_user_setting(string $name, mixed $default = false, bool $force = false, int $user_id = 0) : string {
	return $GLOBALS['filter_group_hide'];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function get_simple_device_perms(int $user_id) : bool {
	return false;
}

function get_simple_graph_perms(int $user_id) : bool {
	return false;
}

function get_policies(int $user_id) : array {
	return [['id' => $user_id, 'type' => 'user', 'policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2]];
}

function get_total_row_data(int $user_id, string $sql, array $params, string $type) : int {
	return 0;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['filter_group_sql'][] = (string) preg_replace('/\s+/', ' ', bound_sql($sql, $params));

	return [];
}

/**
 * Put the bound values back into a prepared statement, so an assertion can
 * read the statement the server would run.
 *
 * @param string $sql    The statement with ? placeholders.
 * @param array  $params The values bound to the placeholders, in order.
 *
 * @return string The statement with each placeholder replaced by its value.
 *
 * @throws \LogicException When the placeholders and values differ in number.
 */
function bound_sql(string $sql, array $params) : string {
	if (substr_count($sql, '?') !== count($params)) {
		throw new \LogicException(sprintf('%d placeholders but %d bound values in: %s', substr_count($sql, '?'), count($params), $sql));
	}

	return (string) preg_replace_callback('/\?/', function () use (&$params) : string {
		$value = array_shift($params);

		return is_int($value) || is_float($value) ? (string) $value : "'" . $value . "'";
	}, $sql);
}

beforeEach(function () : void {
	$GLOBALS['filter_group_sql']  = [];
	$GLOBALS['filter_group_hide'] = '';
	$GLOBALS['filter_group_auth'] = 1;
	$_SESSION[SESS_USER_ID]       = 5;
});

test('a filter with alternatives is grouped before the permission conditions', function (string $function, string $hide) : void {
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
})->with([
	'get_allowed_devices',
	'get_allowed_site_devices',
	'get_allowed_graphs',
	'get_allowed_aggregate_graphs',
	'get_allowed_graph_templates',
])->with(['all devices' => '', 'disabled devices hidden' => 'on']);

test('an empty filter adds no empty group', function (string $function) : void {
	$total = 0;

	if ($function == 'get_allowed_site_devices') {
		get_allowed_site_devices(3, '', 'description', '', $total);
	} else {
		(__NAMESPACE__ . '\\' . $function)('', '', '', $total);
	}

	expect($GLOBALS['filter_group_sql'][0])->not->toContain('()')
		->toContain('user_id = 5');
})->with([
	'get_allowed_devices',
	'get_allowed_site_devices',
	'get_allowed_graphs',
	'get_allowed_aggregate_graphs',
	'get_allowed_graph_templates',
]);
