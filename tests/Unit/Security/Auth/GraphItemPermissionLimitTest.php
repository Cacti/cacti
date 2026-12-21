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
 * The graph item lookup returns at most a set number of rows. The limit must
 * count only items on devices the user may view, or a restricted user whose
 * items sort late in the list is shown few or none of them.
 */

namespace GraphItemPermissionLimitTest;

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'get_allowed_graph_items', __NAMESPACE__);

function auth_valid_user(int $user_id) : bool {
	return true;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function get_simple_device_perms(int $user) : bool {
	return $GLOBALS['item_limit_simple'];
}

function read_user_setting(string $name, mixed $default = false, bool $force = false, int $user = 0) : string {
	return $name === 'hide_disabled' && $user === 5 ? $GLOBALS['item_limit_hide_disabled'] : '';
}

function get_allowed_devices(string $sql_where = '', string $sql_order = 'description', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $device_id = 0) : array {
	throw new \LogicException('the item lookup must not read the whole list of permitted devices');
}

// the device policy as the real helper words it: a WHERE clause over host AS h
function get_allowed_devices_where(int $user_id, string $sql_where = '') : string {
	return $GLOBALS['item_limit_devices'] === [] ? 'WHERE 1 = 0' : 'WHERE h.id IN (' . implode(', ', $GLOBALS['item_limit_devices']) . ')';
}

function is_device_allowed(int $device_id, int $user_id = 0) : bool {
	if (in_array($device_id, $GLOBALS['item_limit_deleted'], true) || ($GLOBALS['item_limit_hide_disabled'] === 'on' && in_array($device_id, $GLOBALS['item_limit_disabled'], true))) {
		return false;
	}

	// a device id of 0 asks whether the user may view any device
	return $GLOBALS['item_limit_simple'] || ($device_id == 0 ? $GLOBALS['item_limit_devices'] !== [] : in_array($device_id, $GLOBALS['item_limit_devices'], true));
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

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['item_limit_sql'][] = bound_sql($sql, $params);

	$db = new \PDO('sqlite::memory:');
	$db->sqliteCreateFunction('CONCAT_WS', fn (string $glue, string ...$parts) : string => implode($glue, $parts));
	$db->exec('CREATE TABLE data_local (id INTEGER, host_id INTEGER)');
	$db->exec('CREATE TABLE data_template_data (local_data_id INTEGER, name_cache TEXT)');
	$db->exec('CREATE TABLE data_template_rrd (id INTEGER, local_data_id INTEGER, data_source_name TEXT)');
	$db->exec('CREATE TABLE host (id INTEGER, deleted TEXT, disabled TEXT, host_template_id INTEGER DEFAULT 0)');
	$db->exec('CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER)');
	$db->exec('CREATE TABLE graph_templates (id INTEGER)');
	$db->exec('CREATE TABLE host_template (id INTEGER)');

	foreach ([10, 20] as $id) {
		$db->exec("INSERT INTO host VALUES ($id, '" . (in_array($id, $GLOBALS['item_limit_deleted'], true) ? 'on' : '') . "', '" . (in_array($id, $GLOBALS['item_limit_disabled'], true) ? 'on' : '') . "', 0)");
	}

	foreach ([[1, 10, 'alpha'], [2, 10, 'bravo'], [3, 20, 'charlie'], [4, 0, 'delta'], [5, 20, 'echo']] as [$id, $host, $name]) {
		$db->exec("INSERT INTO data_local VALUES ($id, $host)");
		$db->exec("INSERT INTO data_template_data VALUES ($id, '$name')");
		$db->exec("INSERT INTO data_template_rrd VALUES ($id, $id, 'ds')");
	}

	$statement = $db->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

beforeEach(function () : void {
	$GLOBALS['item_limit_simple']        = false;
	$GLOBALS['item_limit_devices']       = [20];
	$GLOBALS['item_limit_deleted']       = [];
	$GLOBALS['item_limit_disabled']      = [];
	$GLOBALS['item_limit_hide_disabled'] = '';
	$GLOBALS['item_limit_sql']           = [];
});

test('the limit counts only items the user may view', function () : void {
	expect(array_column(get_allowed_graph_items('', 'name_cache', 2, 5), 'id'))->toBe([3, 4])
		->and(array_column(get_allowed_graph_items('', 'name_cache', 3, 5), 'id'))->toBe([3, 4, 5]);
});

test('the device permission is part of the item query', function () : void {
	get_allowed_graph_items('', 'name_cache', 2, 5);

	// one statement, with the permitted devices as a subquery rather than an id list
	expect($GLOBALS['item_limit_sql'])->toHaveCount(1)
		->and($GLOBALS['item_limit_sql'][0])->toContain('FROM host AS h')
		->and($GLOBALS['item_limit_sql'][0])->not->toContain('IN (0, 20)');
});

test('a filter with alternatives stays inside the device permission', function () : void {
	expect(array_column(get_allowed_graph_items("dtd.name_cache = 'alpha' OR dtd.name_cache = 'echo'", 'name_cache', 1, 5), 'id'))->toBe([5]);
});

test('a user without a permitted device gets no items', function () : void {
	$GLOBALS['item_limit_devices'] = [];

	expect(get_allowed_graph_items('', 'name_cache', 5, 5))->toBe([]);
});

test('a user who may view every device is not limited by device', function () : void {
	$GLOBALS['item_limit_simple'] = true;

	expect(array_column(get_allowed_graph_items('', 'name_cache', 2, 5), 'id'))->toBe([1, 2])
		->and($GLOBALS['item_limit_sql'][0])->not->toContain('dl.host_id IN');
});

test('items on deleted devices do not use up the limit of a user who may view every device', function () : void {
	$GLOBALS['item_limit_simple']  = true;
	$GLOBALS['item_limit_deleted'] = [10];

	expect(array_column(get_allowed_graph_items('', 'name_cache', 2, 5), 'id'))->toBe([3, 4])
		->and(array_column(get_allowed_graph_items("dtd.name_cache = 'alpha' OR dtd.name_cache = 'echo'", 'name_cache', 1, 5), 'id'))->toBe([5]);
});

test('items on hidden disabled devices do not use up the limit of a user who may view every device', function () : void {
	$GLOBALS['item_limit_simple']   = true;
	$GLOBALS['item_limit_disabled'] = [10];

	expect(array_column(get_allowed_graph_items('', 'name_cache', 2, 5), 'id'))->toBe([1, 2]);

	$GLOBALS['item_limit_hide_disabled'] = 'on';

	expect(array_column(get_allowed_graph_items('', 'name_cache', 2, 5), 'id'))->toBe([3, 4]);
});
