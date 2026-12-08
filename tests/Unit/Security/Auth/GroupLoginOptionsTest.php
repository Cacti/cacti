<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * auth_apply_group_login_opts() picks the page a user lands on after login
 * from the Login Options of their User Groups. A disabled group grants
 * nothing, so its Login Option must not apply, and a group set to Defer to
 * the Users Setting (4) leaves the user's own choice in place.
 *
 * The function is taken from lib/auth.php and loaded into this namespace,
 * whose db_*() functions run its real SQL against an in-memory SQLite
 * database, so the query is executed rather than pattern matched.
 */

namespace GroupLoginOptionsTest;

function db() {
	static $db = null;

	if ($db === null) {
		$db = new \PDO('sqlite::memory:');
		$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, login_opts INTEGER)');
		$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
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

$authSource = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');

if ($authSource === false || preg_match('/^function auth_apply_group_login_opts\(.*?^}\R/ms', $authSource, $match) !== 1) {
	throw new \RuntimeException('Unable to extract auth_apply_group_login_opts()');
}

$temporary = tempnam(sys_get_temp_dir(), 'auth-login-opts-');
file_put_contents($temporary, '<?php namespace GroupLoginOptionsTest;' . $match[0]);

try {
	require $temporary;
} finally {
	unlink($temporary);
}

/* each group is array(enabled, login_opts); user 7 belongs to every group listed */
function group_login_options_seed(array $groups) {
	$db = db();

	$db->exec('DELETE FROM user_auth_group');
	$db->exec('DELETE FROM user_auth_group_members');

	foreach ($groups as $id => $group) {
		$db->prepare('INSERT INTO user_auth_group (id, enabled, login_opts) VALUES (?, ?, ?)')->execute(array($id, $group[0], $group[1]));
		$db->prepare('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (?, 7)')->execute(array($id));
	}
}

function group_login_options_for(array $groups) {
	group_login_options_seed($groups);

	$user = auth_apply_group_login_opts(array('id' => 7, 'login_opts' => '2'));

	return (string) $user['login_opts'];
}

test('an enabled group sets the login option', function () {
	expect(group_login_options_for(array(1 => array('on', 3))))->toBe('3');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a disabled group does not set the login option', function () {
	expect(group_login_options_for(array(1 => array('', 3))))->toBe('2');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('an enabled group applies when a disabled group has a higher login option', function () {
	expect(group_login_options_for(array(1 => array('', 3), 2 => array('on', 1))))->toBe('1');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a group that defers to the user keeps the user login option', function () {
	expect(group_login_options_for(array(1 => array('on', 4))))->toBe('2');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');