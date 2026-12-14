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
 * nor supplies values.
 *
 * read_user_group_setting() and read_user_setting() are taken from
 * lib/functions.php and loaded into this namespace, whose db_*() functions run
 * their real SQL against an in-memory SQLite database.
 */

namespace GroupUserSettingsTest;

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

if (!defined('OPTIONS_USER')) {
	define('OPTIONS_USER', 'sess_user_config_array');
}

if (!defined('CACTI_WEB')) {
	define('CACTI_WEB', false);
}

function db() {
	static $db = null;

	if ($db === null) {
		$db = new \PDO('sqlite::memory:');
		$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, graph_settings TEXT)');
		$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, graph_settings TEXT)');
		$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
		$db->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
		$db->exec('CREATE TABLE settings_user_group (group_id INTEGER, name TEXT, value TEXT)');
	}

	return $db;
}

function db_table_exists($table, $log = true, $db_conn = false) {
	return true;
}

function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);
	$row = $stmt->fetch(\PDO::FETCH_ASSOC);

	return $row === false ? array() : $row;
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

function read_config_option($name, $force = false) {
	return '1';
}

function read_default_user_setting($name) {
	return 'default';
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

require_once dirname(__DIR__, 4) . '/lib/user_setting_validation.php';

/* the part of the user settings schema these tests use */
$GLOBALS['settings_user'] = array('tree' => array('default_tree_id' => array('method' => 'drop_sql')), 'general' => array('enable_hscroll' => array('method' => 'checkbox')));

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');
$code   = '';

foreach (array('read_user_group_setting', 'read_user_setting') as $name) {
	if ($source === false || preg_match('/^function ' . $name . '\(.*?^}\R/ms', $source, $match) !== 1) {
		throw new \RuntimeException("Unable to extract $name()");
	}

	$code .= $match[0];
}

$temporary = tempnam(sys_get_temp_dir(), 'group-user-settings-');
file_put_contents($temporary, '<?php namespace GroupUserSettingsTest;' . $code);

try {
	require $temporary;
} finally {
	unlink($temporary);
}

/*
 * Seeds one User, whose own custom-settings option is $user_custom, with an
 * optional stored value, and groups given as id => array(enabled, custom, value).
 * Each test uses its own user id, because the custom-settings result is cached
 * per user for the request.
 */
function group_settings_seed($user_id, $user_custom, $user_value, array $groups) {
	$db = db();

	$db->prepare('INSERT INTO user_auth (id, graph_settings) VALUES (?, ?)')->execute(array($user_id, $user_custom));

	if ($user_value !== null) {
		$db->prepare("INSERT INTO settings_user (user_id, name, value) VALUES (?, 'default_tree_id', ?)")->execute(array($user_id, $user_value));
	}

	foreach ($groups as $id => $group) {
		$group_id = $user_id * 100 + $id;

		$db->prepare('INSERT INTO user_auth_group (id, enabled, graph_settings) VALUES (?, ?, ?)')->execute(array($group_id, $group[0], $group[1]));
		$db->prepare('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (?, ?)')->execute(array($group_id, $user_id));

		if ($group[2] !== null) {
			$db->prepare("INSERT INTO settings_user_group (group_id, name, value) VALUES (?, 'default_tree_id', ?)")->execute(array($group_id, $group[2]));
		}
	}

	return read_user_setting('default_tree_id', false, true, $user_id);
}

/**
 * Seeds a User who may not keep custom User Settings, in one enabled User Group, where
 * the User stores 'on' and '11' and the User Group stores '' and '22' for
 * enable_hscroll and default_tree_id.
 *
 * @param int $user_id The User to seed.
 *
 * @return void
 */
function group_hscroll_seed($user_id) {
	$db       = db();
	$group_id = $user_id * 100;

	$db->prepare("INSERT INTO user_auth (id, graph_settings) VALUES (?, '')")->execute(array($user_id));
	$db->prepare("INSERT INTO user_auth_group (id, enabled, graph_settings) VALUES (?, 'on', '')")->execute(array($group_id));
	$db->prepare('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (?, ?)')->execute(array($group_id, $user_id));

	foreach (array('enable_hscroll' => array('on', ''), 'default_tree_id' => array('11', '22')) as $name => $values) {
		$db->prepare('INSERT INTO settings_user (user_id, name, value) VALUES (?, ?, ?)')->execute(array($user_id, $name, $values[0]));
		$db->prepare('INSERT INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)')->execute(array($group_id, $name, $values[1]));
	}
}

test('a user who may keep custom settings keeps their own value', function () {
	expect(group_settings_seed(1, 'on', '11', array(1 => array('on', '', '22'))))->toBe('11');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a group that allows custom settings lets the user keep their own value', function () {
	expect(group_settings_seed(2, '', '11', array(1 => array('on', 'on', null), 2 => array('on', '', '22'))))->toBe('11');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('the group value applies to a user who may not keep custom settings', function () {
	expect(group_settings_seed(3, '', '11', array(1 => array('on', '', '22'))))->toBe('22');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a disabled group supplies no value', function () {
	expect(group_settings_seed(4, '', '11', array(1 => array('', '', '22'))))->toBe('11');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a disabled group does not allow custom settings', function () {
	expect(group_settings_seed(5, '', '11', array(1 => array('', 'on', null), 2 => array('on', '', '22'))))->toBe('22');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('the lowest group id applies when several groups set the value', function () {
	expect(group_settings_seed(6, '', null, array(2 => array('on', '', '33'), 1 => array('on', '', '44'))))->toBe('44');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a group value that fails validation does not apply', function () {
	expect(group_settings_seed(9, '', '11', array(1 => array('on', '', '22" onmouseover="x'))))->toBe('11');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('an invalid group value gives way to the next enabled group', function () {
	expect(group_settings_seed(31, '', '11', array(1 => array('on', '', '22" onmouseover="x'), 2 => array('', '', '33'), 3 => array('on', '', '44'))))->toBe('44')
		->and(group_settings_seed(32, '', '11', array(1 => array('on', '', 'not-a-tree'), 2 => array('on', '', 'also-bad'))))->toBe('11');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('without a group value the user value and then the default apply', function () {
	expect(group_settings_seed(7, '', '11', array(1 => array('on', '', null))))->toBe('11')
		->and(group_settings_seed(8, '', null, array(1 => array('on', '', null))))->toBe('default');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('the user keeps their own horizontal scroll setting while other settings come from the group (#9422)', function () {
	group_hscroll_seed(10);

	expect(read_user_setting('enable_hscroll', '', true, 10))->toBe('on')
		->and(read_user_setting('default_tree_id', false, true, 10))->toBe('22');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('the signed-in user keeps their own horizontal scroll setting while other settings come from the group (#9422)', function () {
	group_hscroll_seed(11);

	$saved    = $_SESSION ?? null;
	$_SESSION = array('sess_user_id' => 11);

	$hscroll = read_user_setting('enable_hscroll', '');
	$tree    = read_user_setting('default_tree_id');

	if ($saved === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $saved;
	}

	expect($hscroll)->toBe('on')->and($tree)->toBe('22');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('clearing the session caches also clears the cached theme and language', function () {
	require_once dirname(__DIR__, 4) . '/lib/auth.php';

	$saved    = $_SESSION ?? null;
	$_SESSION = array('sess_user_id' => 7, 'sess_user_config_array' => array('a' => 'b'), 'selected_theme' => 'dark', 'sess_user_language' => 'de-DE');

	auth_clear_session_caches();

	$after = $_SESSION;

	if ($saved === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $saved;
	}

	expect($after)->toBe(array('sess_user_id' => 7));
});
