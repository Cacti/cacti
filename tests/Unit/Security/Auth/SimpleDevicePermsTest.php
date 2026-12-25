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

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';

/*
 * The simple permission checks let the get_allowed_*() functions skip
 * get_policy_where(). They run their real SQL against an in-memory database.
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

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->previous_config  = $config;
	$this->previous_session = $_SESSION ?? null;

	$this->conn = new FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, policy_graphs INTEGER, policy_trees INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');

	$this->previous_db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$config = $this->previous_config;

	if ($this->previous_session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->previous_session;
	}

	if ($this->previous_db === null) {
		unset($database_sessions["$database_hostname:$database_port:$database_default"]);
	} else {
		$database_sessions["$database_hostname:$database_port:$database_default"] = $this->previous_db;
	}
});

/**
 * Store user 7's policies and exceptions, and the groups user 7 belongs to.
 *
 * @param int[] $policies   The Graph, Tree, Device and Graph Template policies: 1 allow, 2 deny.
 * @param int[] $user_perms The types of the user's exceptions.
 * @param array $groups     Each group's 'enabled' value, 'policies' and exception types in 'perms'.
 *
 * @return void
 */
function simple_perms_fixture(array $policies, array $user_perms = [], array $groups = []) : void {
	$db = test()->conn;

	$db->prepare('INSERT INTO user_auth VALUES (7, ?, ?, ?, ?)')->execute($policies);

	foreach ($user_perms as $item => $type) {
		$db->prepare('INSERT INTO user_auth_perms VALUES (7, ?, ?)')->execute([$item, $type]);
	}

	foreach ($groups as $index => $group) {
		$id = $index + 1;

		$db->prepare('INSERT INTO user_auth_group VALUES (?, ?, ?, ?, ?, ?)')->execute(array_merge([$id, $group['enabled']], $group['policies']));
		$db->prepare('INSERT INTO user_auth_group_members VALUES (?, 7)')->execute([$id]);

		foreach ($group['perms'] as $item => $type) {
			$db->prepare('INSERT INTO user_auth_group_perms VALUES (?, ?, ?)')->execute([$id, $item, $type]);
		}
	}
}

/**
 * Return get_simple_device_perms() for user 7 under a graph permission method.
 *
 * @param int $method The graph_auth_method setting: 1 to 4.
 *
 * @return bool The function's answer.
 */
function simple_device_perms_for_method(int $method) : bool {
	global $config;

	$config[OPTIONS_CLI]['graph_auth_method'] = (string) $method;

	return get_simple_device_perms(7);
}

/**
 * Return get_simple_graph_perms() for user 7 without the session cache.
 *
 * @return bool The function's answer.
 */
function simple_graph_perms_uncached() : bool {
	unset($_SESSION[SESS_SIMPLE_PERMS]);

	return get_simple_graph_perms(7);
}

/**
 * Return get_simple_graph_template_perms() for user 7 without the session cache.
 *
 * @return bool The function's answer.
 */
function simple_graph_template_perms_uncached() : bool {
	unset($_SESSION[SESS_SIMPLE_TEMPLATE_PERMS]);

	return get_simple_graph_template_perms(7);
}

test('#9454: a Device policy of Allow with a Device deny exception is not full access', function (int $method) {
	simple_perms_fixture([2, 2, 1, 2], [5 => 3]);

	expect(simple_device_perms_for_method($method))->toBeFalse();
})->with([1, 3]);

test('#9454: tree exceptions alone leave full Device access under Permissive and Device Based', function (int $method) {
	simple_perms_fixture([2, 2, 1, 2], [5 => 2, 6 => 2]);

	expect(simple_device_perms_for_method($method))->toBeTrue();
})->with([1, 3]);

test('a Device policy of Deny is not full Device access', function (int $method) {
	simple_perms_fixture([1, 1, 2, 1]);

	expect(simple_device_perms_for_method($method))->toBeFalse()
		->and(get_fully_simple_perms(7))->toBeFalse();
})->with([1, 2, 3, 4]);

test('Restrictive and Graph Template Based take the shortcut for a user with every policy Allow and no exceptions', function (int $method) {
	simple_perms_fixture([1, 1, 1, 1]);

	expect(get_fully_simple_perms(7))->toBeTrue()
		->and(simple_device_perms_for_method($method))->toBeTrue();
})->with([2, 4]);

test('Restrictive and Graph Template Based need more than Device access for the shortcut', function (int $method) {
	simple_perms_fixture([2, 1, 1, 2], [5 => 4]);

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method($method))->toBeFalse();
})->with([2, 4]);

test('an exception of any type means the user was restricted', function (int $type) {
	simple_perms_fixture([1, 1, 1, 1], [5 => $type]);

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method(2))->toBeFalse()
		->and(simple_device_perms_for_method(4))->toBeFalse();
})->with([1, 2, 3, 4]);

test('an enabled group with every policy Allow and no exceptions takes the shortcut', function (int $method) {
	simple_perms_fixture([2, 2, 2, 2], [], [['enabled' => 'on', 'policies' => [1, 1, 1, 1], 'perms' => []]]);

	expect(get_fully_simple_perms(7))->toBeTrue()
		->and(simple_device_perms_for_method($method))->toBeTrue()
		->and(simple_graph_perms_uncached())->toBeTrue();
})->with([1, 2, 3, 4]);

test('a disabled group with every policy Allow and no exceptions is ignored', function (int $method) {
	simple_perms_fixture([2, 2, 2, 2], [], [['enabled' => '', 'policies' => [1, 1, 1, 1], 'perms' => []]]);

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method($method))->toBeFalse()
		->and(simple_graph_perms_uncached())->toBeFalse();
})->with([1, 2, 3, 4]);

test('#9454: a group with a Device deny exception is not full Device access', function () {
	simple_perms_fixture([2, 2, 2, 2], [], [['enabled' => 'on', 'policies' => [1, 1, 1, 1], 'perms' => [5 => 3]]]);

	expect(simple_device_perms_for_method(1))->toBeFalse()
		->and(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_graph_perms_uncached())->toBeTrue();
});

test('a group with a Graph deny exception is not full Graph access', function () {
	simple_perms_fixture([2, 2, 2, 2], [], [['enabled' => 'on', 'policies' => [1, 1, 1, 1], 'perms' => [5 => 1]]]);

	expect(simple_graph_perms_uncached())->toBeFalse()
		->and(simple_device_perms_for_method(1))->toBeTrue()
		->and(get_fully_simple_perms(7))->toBeFalse();
});

test('a group with a Tree or Graph Template exception is not fully simple', function (int $type) {
	simple_perms_fixture([2, 2, 2, 2], [], [['enabled' => 'on', 'policies' => [1, 1, 1, 1], 'perms' => [5 => $type]]]);

	expect(get_fully_simple_perms(7))->toBeFalse()
		->and(simple_device_perms_for_method(2))->toBeFalse()
		->and(simple_device_perms_for_method(4))->toBeFalse();
})->with([2, 4]);

test('one fully simple enabled group is enough when another group is restricted', function () {
	simple_perms_fixture([2, 2, 2, 2], [], [
		['enabled' => 'on', 'policies' => [1, 1, 1, 1], 'perms' => [5 => 2]],
		['enabled' => 'on', 'policies' => [1, 1, 1, 1], 'perms' => []],
	]);

	expect(get_fully_simple_perms(7))->toBeTrue()
		->and(simple_device_perms_for_method(2))->toBeTrue()
		->and(simple_device_perms_for_method(4))->toBeTrue();
});

test('the Graph and Graph Template caches answer each user separately within one session', function () {
	simple_perms_fixture([1, 1, 1, 1]);
	test()->conn->exec('INSERT INTO user_auth VALUES (8, 2, 2, 2, 2)');

	unset($_SESSION[SESS_SIMPLE_PERMS], $_SESSION[SESS_SIMPLE_TEMPLATE_PERMS]);

	expect(get_simple_graph_perms(7))->toBeTrue()
		->and(get_simple_graph_perms(8))->toBeFalse()
		->and(get_simple_graph_template_perms(7))->toBeTrue()
		->and(get_simple_graph_template_perms(8))->toBeFalse()
		->and($_SESSION[SESS_SIMPLE_PERMS])->toBe([7 => true, 8 => false])
		->and($_SESSION[SESS_SIMPLE_TEMPLATE_PERMS])->toBe([7 => true, 8 => false]);
});

test('a failed count of the exceptions is not full access and is not cached', function () {
	simple_perms_fixture([1, 1, 1, 1]);

	/* reading this view fails when the query runs, as a lost connection does */
	test()->conn->exec('ALTER TABLE user_auth_perms RENAME TO moved');
	test()->conn->exec('CREATE VIEW user_auth_perms AS SELECT 7 AS user_id, 0 AS item_id, abs(-9223372036854775807 - 1) AS type');

	expect(simple_graph_perms_uncached())->toBeFalse()
		->and(simple_device_perms_for_method(1))->toBeFalse()
		->and(simple_graph_template_perms_uncached())->toBeFalse();

	test()->conn->exec('DROP VIEW user_auth_perms');
	test()->conn->exec('ALTER TABLE moved RENAME TO user_auth_perms');

	expect(get_simple_graph_perms(7))->toBeTrue()
		->and(get_simple_graph_template_perms(7))->toBeTrue();
});

test('a cached answer stored without a user is not reused', function () {
	simple_perms_fixture([2, 2, 2, 2]);

	$_SESSION[SESS_SIMPLE_PERMS]          = true;
	$_SESSION[SESS_SIMPLE_TEMPLATE_PERMS] = true;

	expect(get_simple_graph_perms(7))->toBeFalse()
		->and(get_simple_graph_template_perms(7))->toBeFalse();
});

test('the Graph Template check counts an enabled group without exceptions and ignores a disabled one', function (string $enabled, array $perms, bool $simple) {
	simple_perms_fixture([2, 2, 2, 2], [], [['enabled' => $enabled, 'policies' => [1, 1, 1, 1], 'perms' => $perms]]);

	expect(simple_graph_template_perms_uncached())->toBe($simple);
})->with([
	'enabled without exceptions'              => ['on', [], true],
	'disabled without exceptions'             => ['', [], false],
	'enabled with a Graph Template exception' => ['on', [5 => 4], false],
]);
