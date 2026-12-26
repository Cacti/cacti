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
 * tests/Fixtures/Core/GroupUserSettings.php, which also covers the refresh
 * branches of is_realm_allowed() that end the request.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default, $config, $settings_user;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default, $config, $_SESSION ?? null, $settings_user ?? null];

	// the parts of the user settings schema these tests use
	$settings_user = [
		'general' => [
			'selected_theme' => ['method' => 'drop_array', 'array' => ['modern' => 'Modern', 'dark' => 'Dark']],
			'user_language'  => ['method' => 'drop_language', 'array' => ['en-US' => 'English', 'de-DE' => 'Deutsch']],
		],
		'tree' => ['default_tree_id' => ['method' => 'drop_sql']],
	];

	static $conn = null;

	// one connection for the file, so the per-connection table cache stays valid
	if ($conn === null) {
		$conn = new FakeMySQLPDO();

		foreach ([
			'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, graph_settings TEXT, locked TEXT DEFAULT \'\', enabled TEXT DEFAULT \'on\')',
			'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, graph_settings TEXT)',
			'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
			'CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)',
			'CREATE TABLE settings_user_group (group_id INTEGER, name TEXT, value TEXT)',
			'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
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
	global $database_sessions, $database_hostname, $database_port, $database_default, $config, $settings_user;

	[$database_sessions, $database_hostname, $database_port, $database_default, $config, $session, $settings_user] = $this->saved;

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
	group_user_settings_seed($this->conn, 9101, 'on', '11', [1 => ['on', '', '22']]);
	group_user_settings_seed($this->conn, 9102, '', '11', [1 => ['on', 'on', null], 2 => ['on', '', '22']]);

	// no group value applies, so read_user_setting() reads the user's own row; the probe checks that row is returned
	expect(read_user_group_setting('default_tree_id', 9101))->toBeFalse()
		->and(read_user_group_setting('default_tree_id', 9102))->toBeFalse();
});

test('the group value applies to a user who may not keep custom settings', function () {
	group_user_settings_seed($this->conn, 9103, '', '11', [1 => ['on', '', '22']]);

	expect(read_user_setting('default_tree_id', 'fallback', true, 9103))->toBe('22');
});

test('a disabled group neither supplies values nor allows custom settings', function () {
	group_user_settings_seed($this->conn, 9104, '', '11', [1 => ['', '', '22']]);
	group_user_settings_seed($this->conn, 9105, '', '11', [1 => ['', 'on', null], 2 => ['on', '', '22']]);

	expect(read_user_group_setting('default_tree_id', 9104))->toBeFalse()
		->and(read_user_setting('default_tree_id', 'fallback', true, 9105))->toBe('22');
});

test('a group value that fails validation does not apply', function () {
	group_user_settings_seed($this->conn, 9111, '', null, [1 => ['on', '', '22" onmouseover="x']]);

	expect(read_user_group_setting('default_tree_id', 9111))->toBeFalse();
});

test('an invalid group value gives way to the next enabled group', function () {
	group_user_settings_seed($this->conn, 9131, '', '11', [1 => ['on', '', '22" onmouseover="x'], 2 => ['', '', '33'], 3 => ['on', '', '44']]);
	group_user_settings_seed($this->conn, 9132, '', '11', [1 => ['on', '', 'not-a-tree'], 2 => ['on', '', 'also-bad']]);

	// group 1 fails validation and group 2 is disabled, so group 3 applies; with no valid group value read_user_setting() reads the user's own row
	expect(read_user_group_setting('default_tree_id', 9131))->toBe('44')
		->and(read_user_group_setting('default_tree_id', 9132))->toBeFalse();
});

test('the lowest group id applies, and the default applies without any value', function () {
	group_user_settings_seed($this->conn, 9106, '', null, [2 => ['on', '', '33'], 1 => ['on', '', '44']]);
	group_user_settings_seed($this->conn, 9107, '', null, [1 => ['on', '', null]]);

	expect(read_user_setting('default_tree_id', 'fallback', true, 9106))->toBe('44')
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

test('a user who may keep custom settings keeps their own theme', function () {
	group_user_settings_seed($this->conn, 9112, 'on', 'dark', [1 => ['on', '', 'modern']], 'selected_theme');

	$_SESSION = [SESS_USER_ID => 9112];

	expect(get_selected_theme())->toBe('dark');
});

test('the settings schema finds fields, checkbox group items and nothing else', function () {
	global $settings_user;

	$settings_user['general']['options'] = ['method' => 'checkbox_group', 'items' => ['hide_disabled' => ['friendly_name' => 'Hide']]];

	expect(cacti_user_setting_field('default_tree_id'))->toBe(['method' => 'drop_sql'])
		->and(cacti_user_setting_field('hide_disabled'))->toBe(['method' => 'checkbox', 'friendly_name' => 'Hide'])
		->and(cacti_user_setting_field('not_a_user_setting'))->toBeNull();
});

test('the group language applies before the settings schema is defined', function () {
	global $settings_user;

	group_user_settings_seed($this->conn, 9113, '', null, [1 => ['on', '', 'de-DE']], 'user_language');

	unset($settings_user);
	unset($GLOBALS['settings_user']);

	group_user_settings_seed($this->conn, 9115, '', null, [1 => ['on', '', 'xx-XX']], 'user_language');

	expect(read_user_group_setting('user_language', 9113))->toBe('de-DE')
		->and(read_user_group_setting('user_language', 9115))->toBeFalse();
});

test('a sign-in drops the theme and language cached before it', function () {
	group_user_settings_seed($this->conn, 9114, '', null, []);

	$_SESSION = ['selected_theme' => 'dark', SESS_USER_LANGUAGE => 'de-DE'];

	expect(cacti_auth_transition(9114, 'login'))->toBeTrue()
		->and($_SESSION)->toBe([]);
});

test('the newtheme=1 sign-in redirect keeps the user\'s own theme, and a named theme still applies', function () {
	group_user_settings_seed($this->conn, 9116, 'on', 'dark', [], 'selected_theme');

	$request = $_REQUEST;

	try {
		// auth_login_redirect() sends newtheme=1 when the user's theme differs from the global 'modern'
		$_SESSION             = [SESS_USER_ID => 9116, 'selected_theme' => 'modern'];
		$_REQUEST['newtheme'] = '1';
		cacti_apply_newtheme_request();
		$after_sign_in = $_SESSION['selected_theme'];

		$_REQUEST['newtheme'] = 'modern';
		cacti_apply_newtheme_request();

		expect($after_sign_in)->toBe('dark')
			->and($_SESSION['selected_theme'])->toBe('modern');
	} finally {
		$_REQUEST = $request;
	}
});

test('clearing the session caches also clears the cached theme and language', function () {
	$_SESSION = [SESS_USER_ID => 9110, OPTIONS_USER => ['a' => 'b'], 'selected_theme' => 'dark', SESS_USER_LANGUAGE => 'de-DE'];

	auth_clear_session_caches();

	expect($_SESSION)->toBe([SESS_USER_ID => 9110]);
});

test('the probe applies group settings and clears the caches on every refresh path', function (string $mode, int $passed) {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/Core/GroupUserSettings.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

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
	'settings'         => ['settings', 17],
	'language-request' => ['language-request', 5],
	'sign-in'          => ['sign-in', 8],
	'refresh-reload'   => ['refresh-reload', 5],
	'refresh-redirect' => ['refresh-redirect', 4],
	'refresh-suspend'  => ['refresh-suspend', 4],
])->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');
