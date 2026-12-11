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
 * The real function runs against an in-memory SQLite database installed as
 * the default connection.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default];

	static $conn = null;

	// one connection for the file, so the per-connection table cache stays valid
	if ($conn === null) {
		$conn = new FakeMySQLPDO();
		$conn->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, login_opts INTEGER)');
		$conn->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	}

	$conn->exec('DELETE FROM user_auth_group');
	$conn->exec('DELETE FROM user_auth_group_members');

	$this->conn = $conn;

	$database_hostname                                                        = 'group-login-options';
	$database_port                                                            = '0';
	$database_default                                                         = 'unit_test_db';
	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->saved;
});

// Each group is [enabled, login_opts]; user 7 belongs to every group listed.
function group_login_options_for(PDO $conn, array $groups) : string {
	foreach ($groups as $id => $group) {
		$conn->prepare('INSERT INTO user_auth_group (id, enabled, login_opts) VALUES (?, ?, ?)')->execute([$id, $group[0], $group[1]]);
		$conn->prepare('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (?, 7)')->execute([$id]);
	}

	$user = auth_apply_group_login_opts(['id' => 7, 'login_opts' => '2']);

	return (string) $user['login_opts'];
}

test('an enabled group sets the login option', function () {
	expect(group_login_options_for($this->conn, [1 => ['on', 3]]))->toBe('3');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a disabled group does not set the login option', function () {
	expect(group_login_options_for($this->conn, [1 => ['', 3]]))->toBe('2');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('an enabled group applies when a disabled group has a higher login option', function () {
	expect(group_login_options_for($this->conn, [1 => ['', 3], 2 => ['on', 1]]))->toBe('1');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

test('a group that defers to the user keeps the user login option', function () {
	expect(group_login_options_for($this->conn, [1 => ['on', 4]]))->toBe('2');
})->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');

// #9421: auth_2fa.php runs as a child process with its user in a group whose Login Option is 3
test('two-factor sign-in applies the group login option (#9421)', function (string $mode, int $login_opts) {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/AuthSecondFactorProbe.php', [$mode]);

	expect($r['authenticated'])->toBeTrue()->and($r['login_opts'])->toBe($login_opts);
})->with([
	'token accepted'          => ['group', 3],
	'2FA off for the user'    => ['group-tfa-off', 3],
	'no group keeps the user' => ['valid', 1],
])->skip(!extension_loaded('pdo_sqlite'), 'pdo_sqlite is not available');
