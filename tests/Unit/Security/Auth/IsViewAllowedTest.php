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

require_once __DIR__ . '/../../../../lib/functions.php';
require_once __DIR__ . '/../../../../lib/auth.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';

/*
 * is_view_allowed() puts the view name into SQL as a column, so only the four
 * view columns may get that far. A SQLite user table stands in for the
 * database: each view column is 'on' for the signed-in user, and no group
 * overrides it.
 */

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default, $_SESSION ?? null];

	$database_hostname = 'is-view-allowed';
	$database_port     = 0;
	$database_default  = 'is-view-allowed';

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, show_tree TEXT, show_list TEXT, show_preview TEXT, graph_settings TEXT, password TEXT, username TEXT, enabled TEXT, realm TEXT, show_console TEXT)');
	// db_table_exists() caches its answer for the life of the process, so an
	// earlier test may already have decided whether the group tables exist.
	// Empty group tables give the same result either way: no group decides,
	// and the user's own column does.
	$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, show_tree TEXT, show_list TEXT, show_preview TEXT, graph_settings TEXT)');
	$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');

	// A refused view is logged, and logging reads its settings.
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$db->exec("INSERT INTO user_auth VALUES (7, 'on', 'on', 'on', 'on', 'on', 'on', 'on', 'on', 'on')");

	$this->db = $db;

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $db];
	$_SESSION          = [SESS_USER_ID => 7];
});

afterEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default, $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

test('allows a view that is switched on for the user', function (string $view) {
	expect(is_view_allowed($view))->toBeTrue();
})->with(['show_tree', 'show_list', 'show_preview', 'graph_settings']);

test('refuses a name outside the list of views, even when its column is on', function (string $view) {
	expect(is_view_allowed($view))->toBeFalse();
})->with([
	'statement separator' => ['1; DROP TABLE user_auth; --'],
	'empty'               => [''],
	'backtick'            => ['show_tree` FROM user_auth; --'],
	'password'            => ['password'],
	'username'            => ['username'],
	'enabled'             => ['enabled'],
	'realm'               => ['realm'],
	'show_console'        => ['show_console'],
]);

test('refuses a view that is switched off for the user', function () {
	$this->db->exec("UPDATE user_auth SET show_list = '' WHERE id = 7");

	expect(is_view_allowed('show_list'))->toBeFalse()
		->and(is_view_allowed('show_tree'))->toBeTrue();
});

test('refuses every view without a signed-in user', function () {
	unset($_SESSION);

	expect(is_view_allowed('show_tree'))->toBeFalse();
});
