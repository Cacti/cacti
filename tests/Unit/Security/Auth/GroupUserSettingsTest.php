<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The User Settings tab of a User Group applies to a member who may not keep
 * custom User Settings, ahead of the member's own stored values. A member who
 * may keep custom settings, through their own account or any enabled group,
 * keeps their own values, and a disabled group neither allows custom settings
 * nor supplies values. A permission refresh clears the cached theme and
 * language so a change to the group reaches members who are signed in.
 *
 * The first tests run the real functions against an in-memory SQLite
 * database installed as the default connection. The last runs
 * tests/fixtures/Core/GroupUserSettings.php, which also covers the refresh
 * branches of is_realm_allowed() that end the request.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default, $config;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default, $config, $_SESSION ?? null];

	static $conn = null;

	// one connection for the file, so the per-connection table cache stays valid
	if ($conn === null) {
		$conn = new FakeMySQLPDO();

		foreach ([
			'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, graph_settings TEXT)',
			'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, graph_settings TEXT)',
			'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
			'CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)',
			'CREATE TABLE settings_user_group (group_id INTEGER, name TEXT, value TEXT)',
		] as $sql) {
			$conn->exec($sql);
		}
	}

	$this->conn = $conn;

	$database_hostname                                                        = 'group-user-settings';
	$database_port                                                            = '0';
	$database_default                                                         = 'unit_test_db';
	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

	$config['config_options_array']['selected_theme'] = 'modern';
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default, $config;

	[$database_sessions, $database_hostname, $database_port, $database_default, $config, $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

// A User with their own custom-settings option, an optional stored value, and groups of [enabled, custom, value]. Ids are unique per test, as the custom-settings result is cached per user.
function group_user_settings_seed(PDO $conn, int $user_id, string $custom, ?string $value, array $groups, string $name = 'default_tree_id') : void {
	$conn->prepare('INSERT INTO user_auth (id, graph_settings) VALUES (?, ?)')->execute([$user_id, $custom]);

	if ($value !== null) {
		$conn->prepare('INSERT INTO settings_user (user_id, name, value) VALUES (?, ?, ?)')->execute([$user_id, $name, $value]);
	}

	foreach ($groups as $id => $group) {
		$group_id = $user_id * 100 + $id;

		$conn->prepare('INSERT INTO user_auth_group (id, enabled, graph_settings) VALUES (?, ?, ?)')->execute([$group_id, $group[0], $group[1]]);
		$conn->prepare('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (?, ?)')->execute([$group_id, $user_id]);

		if ($group[2] !== null) {
			$conn->prepare('INSERT INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)')->execute([$group_id, $name, $group[2]]);
		}
	}
}

test('a user who may keep custom settings keeps their own value', function () {
	group_user_settings_seed($this->conn, 9101, 'on', 'user', [1 => ['on', '', 'group']]);
	group_user_settings_seed($this->conn, 9102, '', 'user', [1 => ['on', 'on', null], 2 => ['on', '', 'group']]);

	// no group value applies, so read_user_setting() reads the user's own row; the probe checks that row is returned
	expect(read_user_group_setting('default_tree_id', 9101))->toBeFalse()
		->and(read_user_group_setting('default_tree_id', 9102))->toBeFalse();
});

test('the group value applies to a user who may not keep custom settings', function () {
	group_user_settings_seed($this->conn, 9103, '', 'user', [1 => ['on', '', 'group']]);

	expect(read_user_setting('default_tree_id', 'fallback', true, 9103))->toBe('group')
		->and(user_setting_exists('default_tree_id', 9103))->toBeTrue();
});

test('a disabled group neither supplies values nor allows custom settings', function () {
	group_user_settings_seed($this->conn, 9104, '', 'user', [1 => ['', '', 'group']]);
	group_user_settings_seed($this->conn, 9105, '', 'user', [1 => ['', 'on', null], 2 => ['on', '', 'group']]);

	expect(read_user_group_setting('default_tree_id', 9104))->toBeFalse()
		->and(read_user_setting('default_tree_id', 'fallback', true, 9105))->toBe('group');
});

test('the lowest group id applies, and the default applies without any value', function () {
	group_user_settings_seed($this->conn, 9106, '', null, [2 => ['on', '', 'second'], 1 => ['on', '', 'first']]);
	group_user_settings_seed($this->conn, 9107, '', null, [1 => ['on', '', null]]);

	expect(read_user_setting('default_tree_id', 'fallback', true, 9106))->toBe('first')
		->and(read_user_setting('default_tree_id', 'fallback', true, 9107))->toBe('fallback')
		->and(read_user_group_setting('default_tree_id', 0))->toBeFalse();
});

test('the group theme and language apply to a signed-in user who may not keep custom settings', function () {
	group_user_settings_seed($this->conn, 9108, '', 'modern', [1 => ['on', '', 'dark']], 'selected_theme');
	group_user_settings_seed($this->conn, 9109, '', 'en-US', [1 => ['on', '', 'de-DE']], 'user_language');

	$_SESSION = [SESS_USER_ID => 9108];
	$theme    = get_selected_theme();

	$_SESSION = [SESS_USER_ID => 9109];

	expect($theme)->toBe('dark')
		->and(read_user_i18n_setting('user_language'))->toBe('de-DE');
});

test('clearing the session caches also clears the cached theme and language', function () {
	$_SESSION = [SESS_USER_ID => 9110, OPTIONS_USER => ['a' => 'b'], 'selected_theme' => 'dark', SESS_USER_LANGUAGE => 'de-DE'];

	auth_clear_session_caches();

	expect($_SESSION)->toBe([SESS_USER_ID => 9110]);
});

test('the probe applies group settings and clears the caches on every refresh path', function (string $mode, int $passed) {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/GroupUserSettings.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect(is_resource($process))->toBeTrue();

	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	$lines = explode("\n", trim($output));

	expect(proc_close($process))->toBe(0)
		->and($errors)->toBe('')
		->and(json_decode(end($lines), true, 512, JSON_THROW_ON_ERROR))->toBe(['mode' => $mode, 'passed' => $passed]);
})->with([
	'settings'         => ['settings', 13],
	'refresh-reload'   => ['refresh-reload', 5],
	'refresh-redirect' => ['refresh-redirect', 4],
	'refresh-suspend'  => ['refresh-suspend', 4],
])->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');
