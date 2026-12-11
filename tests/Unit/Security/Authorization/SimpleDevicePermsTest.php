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
 * The simple permission checks let the get_allowed_*() functions skip
 * get_policy_where(). The functions are taken from lib/auth.php and loaded
 * into this namespace, whose db_*() functions run their real SQL against an
 * in-memory SQLite database.
 *
 * #9454: get_simple_device_perms() counts Device exceptions (type 3), the ones
 * get_policy_where() applies, not tree exceptions (type 2).
 *
 * Under Permissive and Device Based graph permissions a Device policy of Allow
 * with no Device exceptions grants every Device. Under Restrictive and Graph
 * Template Based permissions only a user who was never restricted, with every
 * policy Allow and no exceptions, takes the shortcut. A group counts only when
 * it is enabled, and a group with no exceptions has no user_auth_group_perms
 * rows at all.
 */

namespace SimpleDevicePermsFixture;

require_once dirname(__DIR__, 4) . '/tests/Helpers/SourceSlice.php';

/** Return the in-memory database the current test fills. */
function db() {
	return $GLOBALS['simple_perms_db'];
}

function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll();
}

function read_config_option($name, $force = false) {
	return $name === 'graph_auth_method' ? (string) $GLOBALS['simple_perms_method'] : '';
}

foreach (array('get_fully_simple_perms', 'get_simple_device_perms', 'get_simple_graph_perms', 'get_simple_graph_template_perms') as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

/**
 * Create an empty database and store user 7's policies, exceptions and groups.
 *
 * @param int[] $policies   The Graph, Tree, Device and Graph Template policies: 1 allow, 2 deny.
 * @param int[] $user_perms The types of the user's exceptions, keyed by item id.
 * @param array $groups     Each group's 'enabled' value, 'policies' and exception types in 'perms'.
 *
 * @return void
 */
function simple_perms_fixture(array $policies, array $user_perms = array(), array $groups = array()) {
	$db = new \PDO('sqlite::memory:');
	$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
	$db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
	$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');

	$db->prepare('INSERT INTO user_auth VALUES (7, ?, ?, ?, ?)')->execute($policies);

	foreach ($user_perms as $item => $type) {
		$db->prepare('INSERT INTO user_auth_perms VALUES (7, ?, ?)')->execute(array($item, $type));
	}

	foreach ($groups as $index => $group) {
		$id = $index + 1;

		$db->prepare('INSERT INTO user_auth_group VALUES (?, ?, ?, ?, ?, ?)')->execute(array_merge(array($id, $group['enabled']), $group['policies']));
		$db->prepare('INSERT INTO user_auth_group_members VALUES (?, 7)')->execute(array($id));

		foreach ($group['perms'] as $item => $type) {
			$db->prepare('INSERT INTO user_auth_group_perms VALUES (?, ?, ?)')->execute(array($id, $item, $type));
		}
	}

	$GLOBALS['simple_perms_db'] = $db;
}

/**
 * Return get_simple_device_perms() for user 7 under a graph permission method.
 *
 * @param int $method The graph_auth_method setting: 1 to 4.
 *
 * @return bool The function's answer.
 */
function simple_device_perms_for_method($method) {
	$GLOBALS['simple_perms_method'] = $method;

	return get_simple_device_perms(7);
}

/**
 * Return get_simple_graph_perms() for user 7 without the session cache.
 *
 * @return bool The function's answer.
 */
function simple_graph_perms_uncached() {
	unset($_SESSION['sess_simple_perms']);

	return get_simple_graph_perms(7);
}

/**
 * Return get_simple_graph_template_perms() for user 7 without the session cache.
 *
 * @return bool The function's answer.
 */
function simple_graph_template_perms_uncached() {
	unset($_SESSION['sess_simple_template_perms']);

	return get_simple_graph_template_perms(7);
}

beforeEach(function () {
	$this->previous_session = $_SESSION ?? null;
});

afterEach(function () {
	if ($this->previous_session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->previous_session;
	}
});

test('#9454: a Device policy of Allow with a Device deny exception is not full access', function ($method) {
	simple_perms_fixture(array(2, 2, 1, 2), array(5 => 3));

	expect(simple_device_perms_for_method($method))->toBeFalse();
})->with(array(1, 3));

test('#9454: tree exceptions alone leave full Device access under Permissive and Device Based', function ($method) {
	simple_perms_fixture(array(2, 2, 1, 2), array(5 => 2, 6 => 2));

	expect(simple_device_perms_for_method($method))->toBeTrue();
})->with(array(1, 3));

test('a Device policy of Deny is not full Device access', function ($method) {
	simple_perms_fixture(array(1, 1, 2, 1));

	expect(simple_device_perms_for_method($method))->toBeFalse()
		->and(get_fully_simple_perms(7))->toBeFalse();
})->with(array(1, 2, 3, 4));

test('Restrictive and Graph Template Based take the shortcut for a user with every policy Allow and no exceptions', function ($method) {
	simple_perms_fixture(array(1, 1, 1, 1));

	expect(get_fully_simple_perms(7))->toBeTrue()
		->and(simple_device_perms_for_method($method))->toBeTrue();
})->with(array(2, 4));

test('Restrictive and Graph Template Based need more than Device access for the shortcut', function ($method) {
	simple_perms_fixture(array(2, 1, 1, 2), array(5 => 4));

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method($method))->toBeFalse();
})->with(array(2, 4));

test('an exception of any type means the user was restricted', function ($type) {
	simple_perms_fixture(array(1, 1, 1, 1), array(5 => $type));

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method(2))->toBeFalse()
		->and(simple_device_perms_for_method(4))->toBeFalse();
})->with(array(1, 2, 3, 4));

test('an enabled group with every policy Allow and no exceptions takes the shortcut', function ($method) {
	simple_perms_fixture(array(2, 2, 2, 2), array(), array(array('enabled' => 'on', 'policies' => array(1, 1, 1, 1), 'perms' => array())));

	expect(get_fully_simple_perms(7))->toBeTrue()
		->and(simple_device_perms_for_method($method))->toBeTrue()
		->and(simple_graph_perms_uncached())->toBeTrue();
})->with(array(1, 2, 3, 4));

test('a disabled group with every policy Allow and no exceptions is ignored', function ($method) {
	simple_perms_fixture(array(2, 2, 2, 2), array(), array(array('enabled' => '', 'policies' => array(1, 1, 1, 1), 'perms' => array())));

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method($method))->toBeFalse()
		->and(simple_graph_perms_uncached())->toBeFalse();
})->with(array(1, 2, 3, 4));

test('#9454: a group with a Device deny exception is not full Device access', function () {
	simple_perms_fixture(array(2, 2, 2, 2), array(), array(array('enabled' => 'on', 'policies' => array(1, 1, 1, 1), 'perms' => array(5 => 3))));

	expect(simple_device_perms_for_method(1))->toBeFalse()
		->and(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_graph_perms_uncached())->toBeTrue();
});

test('a group with a Graph deny exception is not full Graph access', function () {
	simple_perms_fixture(array(2, 2, 2, 2), array(), array(array('enabled' => 'on', 'policies' => array(1, 1, 1, 1), 'perms' => array(5 => 1))));

	expect(simple_graph_perms_uncached())->toBeFalse()
		->and(simple_device_perms_for_method(1))->toBeTrue()
		->and(get_fully_simple_perms(7))->toBeFalse();
});

test('a group with a Tree or Graph Template exception is not fully simple', function ($type) {
	simple_perms_fixture(array(2, 2, 2, 2), array(), array(array('enabled' => 'on', 'policies' => array(1, 1, 1, 1), 'perms' => array(5 => $type))));

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method(2))->toBeFalse()
		->and(simple_device_perms_for_method(4))->toBeFalse();
})->with(array(2, 4));

test('one fully simple enabled group is enough when another group is restricted', function () {
	simple_perms_fixture(array(2, 2, 2, 2), array(), array(
		array('enabled' => 'on', 'policies' => array(1, 1, 1, 1), 'perms' => array(5 => 2)),
		array('enabled' => 'on', 'policies' => array(1, 1, 1, 1), 'perms' => array()),
	));

	expect(get_fully_simple_perms(7))->toBeTrue()
		->and(simple_device_perms_for_method(2))->toBeTrue()
		->and(simple_device_perms_for_method(4))->toBeTrue();
});

test('the Graph and Graph Template caches answer each user separately within one session', function () {
	simple_perms_fixture(array(1, 1, 1, 1));
	db()->exec('INSERT INTO user_auth VALUES (8, 2, 2, 2, 2)');

	unset($_SESSION['sess_simple_perms'], $_SESSION['sess_simple_template_perms']);

	expect(get_simple_graph_perms(7))->toBeTrue()
		->and(get_simple_graph_perms(8))->toBeFalse()
		->and(get_simple_graph_template_perms(7))->toBeTrue()
		->and(get_simple_graph_template_perms(8))->toBeFalse()
		->and($_SESSION['sess_simple_perms'])->toBe(array(7 => true, 8 => false))
		->and($_SESSION['sess_simple_template_perms'])->toBe(array(7 => true, 8 => false));
});

test('a cached answer stored without a user is not reused', function () {
	simple_perms_fixture(array(2, 2, 2, 2));

	$_SESSION['sess_simple_perms']          = true;
	$_SESSION['sess_simple_template_perms'] = true;

	expect(get_simple_graph_perms(7))->toBeFalse()
		->and(get_simple_graph_template_perms(7))->toBeFalse();
});

test('the Graph Template check counts an enabled group without exceptions and ignores a disabled one', function ($enabled, $perms, $simple) {
	simple_perms_fixture(array(2, 2, 2, 2), array(), array(array('enabled' => $enabled, 'policies' => array(1, 1, 1, 1), 'perms' => $perms)));

	expect(simple_graph_template_perms_uncached())->toBe($simple);
})->with(array(
	'enabled without exceptions'              => array('on', array(), true),
	'disabled without exceptions'             => array('', array(), false),
	'enabled with a Graph Template exception' => array('on', array(5 => 4), false),
));
