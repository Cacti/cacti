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

namespace UserSettingScopeTest;

use FakeMySQLPDO;

/*
 * The session keeps one user's settings, those of the signed-in user. Reading
 * or saving a setting for another account must neither take that copy nor
 * replace it, and a lookup must answer for the user and the setting it was
 * asked about, including after a save in the same request.
 *
 * The bootstrap leaves db_table_exists() remembering that there is no
 * settings_user table, so the production functions run unchanged in this
 * namespace, where the table exists. Keep the group lookup here too so it
 * does not cache the absence of settings_user_group for later tests.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';

function db_table_exists(string $table) : bool {
	return $table === 'settings_user' && empty($GLOBALS['user_setting_scope_no_table']);
}

beforeAll(function () : void {
	require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

	foreach (['read_user_group_setting', 'read_user_setting', 'set_user_setting', 'user_setting_exists', 'clear_user_setting'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/functions.php', $function, __NAMESPACE__);
	}
});

beforeEach(function () : void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default, $settings_user;

	$this->saved = [$config, $database_sessions, $database_hostname, $database_port, $database_default, $settings_user ?? null, $_SESSION ?? null];

	$conn = new FakeMySQLPDO();
	$conn->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT, PRIMARY KEY (user_id, name))');
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT)');
	$conn->exec("INSERT INTO settings_user VALUES (7, 'num_columns', '1'), (8, 'num_columns', '2')");

	$database_hostname = 'user-setting-scope';
	$database_port     = '0';
	$database_default  = 'unit_test_db';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

	$settings_user = ['general' => ['num_columns' => ['method' => 'drop_array', 'default' => '3']]];
	$_SESSION      = [SESS_USER_ID => '7'];
});

afterEach(function () : void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default, $settings_user;

	[$config, $database_sessions, $database_hostname, $database_port, $database_default, $settings_user, $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

test('a setting read for another user is that user\'s value', function (mixed $user, string $expected) : void {
	$_SESSION[OPTIONS_USER] = ['num_columns' => '1'];

	expect(read_user_setting('num_columns', false, false, $user))->toBe($expected)
		->and($_SESSION[OPTIONS_USER])->toBe(['num_columns' => '1'])
		->and(read_user_setting('num_columns'))->toBe('1');
})->with([
	'stored value'            => [8, '2'],
	'stored value, string id' => ['8', '2'],
	'default'                 => [9, '3'],
]);

test('the signed-in user reads the session copy, named or not, unless forced', function (mixed $user) : void {
	$_SESSION[OPTIONS_USER] = ['num_columns' => '6'];

	expect(read_user_setting('num_columns', false, false, $user))->toBe('6')
		->and(read_user_setting('num_columns', false, true, $user))->toBe('1');
})->with([0, '0', '', 7, '7']);

test('without a signed-in user the session copy serves only unnamed reads', function () : void {
	$_SESSION = [OPTIONS_USER => ['num_columns' => '6']];

	set_user_setting('num_columns', '4', 7);

	expect(read_user_setting('num_columns', false, false, 8))->toBe('2')
		->and(read_user_setting('num_columns', false, false, 7))->toBe('4')
		->and(read_user_setting('num_columns'))->toBe('6')
		->and(read_user_setting('num_columns', false, false, ''))->toBe('6')
		->and(read_user_setting('num_columns', false, true))->toBe('3');
});

test('a setting saved for another user leaves the session user alone', function () : void {
	$_SESSION[OPTIONS_USER] = ['num_columns' => '1'];

	set_user_setting('num_columns', '5', '8');

	expect($_SESSION[OPTIONS_USER])->toBe(['num_columns' => '1'])
		->and(read_user_setting('num_columns'))->toBe('1')
		->and(read_user_setting('num_columns', false, true))->toBe('1')
		->and(read_user_setting('num_columns', false, false, 8))->toBe('5');
});

test('a setting saved for the signed-in user is read back', function (mixed $user) : void {
	$_SESSION[OPTIONS_USER] = ['num_columns' => '1'];

	set_user_setting('num_columns', '4', $user);

	expect(read_user_setting('num_columns'))->toBe('4')
		->and(read_user_setting('num_columns', false, true))->toBe('4')
		->and(read_user_setting('num_columns', false, false, 8))->toBe('2');
})->with([null, 7, '7']);

test('user_setting_exists answers for the user and setting it was asked about', function () : void {
	expect(user_setting_exists('num_columns', 7))->toBeTrue()
		->and(user_setting_exists('num_columns', 9))->toBeFalse()
		->and(user_setting_exists('page_refresh', 7))->toBeFalse();

	set_user_setting('num_columns', '2', 9);
	clear_user_setting('num_columns', 7);

	expect(user_setting_exists('num_columns', 9))->toBeTrue()
		->and(user_setting_exists('num_columns', 7))->toBeFalse()
		->and(user_setting_exists('num_columns', 8))->toBeTrue();
});

test('user_setting_exists is false while the settings table does not exist', function () : void {
	$GLOBALS['user_setting_scope_no_table'] = true;

	try {
		expect(user_setting_exists('num_columns', 7))->toBeFalse();
	} finally {
		unset($GLOBALS['user_setting_scope_no_table']);
	}
});
