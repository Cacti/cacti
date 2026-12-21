<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Forward-port of the 1.2.x hardening fixes. cacti_is_https() is exercised
 * directly (it has no DB dependency) and get_guest_account() runs against an
 * in-memory user table; the remaining two are source-scan guards because they
 * sit inside DB/shell code paths.
 */

$auth    = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
$dsstats   = file_get_contents(dirname(__DIR__, 4) . '/lib/dsstats.php');

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/functions.php';

beforeEach(function () {
	unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_SSL']);
	$GLOBALS['config']['proxy_headers'] = [];
});

test('cacti_is_https is true on direct TLS and false on plain http', function () {
	$_SERVER['HTTPS'] = 'on';
	expect(cacti_is_https())->toBeTrue();

	$_SERVER['HTTPS'] = 'off';
	expect(cacti_is_https())->toBeFalse();

	unset($_SERVER['HTTPS']);
	expect(cacti_is_https())->toBeFalse();
});

test('a forwarded proto is honoured only when proxy trust is enabled', function () {
	$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

	// proxy trust off: a client-supplied header must NOT force https
	$GLOBALS['config']['proxy_headers'] = [];
	expect(cacti_is_https())->toBeFalse();

	// proxy trust on: the forwarded proto is honoured
	$GLOBALS['config']['proxy_headers'] = ['REMOTE_ADDR'];
	expect(cacti_is_https())->toBeTrue();
});

test('X-Forwarded-SSL on is honoured under proxy trust', function () {
	$GLOBALS['config']['proxy_headers'] = true;
	$_SERVER['HTTP_X_FORWARDED_SSL']    = 'on';
	expect(cacti_is_https())->toBeTrue();
});

test('get_guest_account requires the guest user to be enabled', function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT)');
	$db->exec("INSERT INTO user_auth (id, username, enabled) VALUES (5, 'guest', ''), (6, 'visitor', 'on')");

	// CactiTestCase restores the connection and config this replaces
	$database_sessions["$database_hostname:$database_port:$database_default"] = $db;

	// a disabled guest, named by username or by id, is no guest account
	$config[OPTIONS_CLI]['guest_user'] = 'guest';
	expect(get_guest_account())->toBe(0);

	$config[OPTIONS_CLI]['guest_user'] = '5';
	expect(get_guest_account())->toBe(0);

	// an enabled guest is found by username and by id
	$config[OPTIONS_CLI]['guest_user'] = 'visitor';
	expect((int) get_guest_account())->toBe(6);

	$config[OPTIONS_CLI]['guest_user'] = '6';
	expect((int) get_guest_account())->toBe(6);

	// enabling the account is what makes it a guest
	$db->exec("UPDATE user_auth SET enabled = 'on' WHERE id = 5");
	$config[OPTIONS_CLI]['guest_user'] = 'guest';
	expect((int) get_guest_account())->toBe(5);

	// no configured guest, or one that does not exist, gives none
	$config[OPTIONS_CLI]['guest_user'] = 'nobody';
	expect(get_guest_account())->toBe(0);
});

test('permission where-clauses bind the graph and device ids', function () use ($auth) {
	expect($auth)->not->toContain('" gl.id = $graph_id"');
	expect($auth)->not->toContain('" h.id = $device_id"');
	expect($auth)->toContain("' gl.id = ?';\n\t\t\$sql_params[] = \$graph_id;");
	expect($auth)->toContain("' AND h.id = ?';\n\t\t\$sql_params[] = \$device_id;");
});

test('path_dsstats_log is escaped in the shell redirect', function () use ($dsstats) {
	expect(substr_count($dsstats, "cacti_escapeshellarg(read_config_option('path_dsstats_log'))"))->toBe(2);
});
