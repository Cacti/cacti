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

namespace SetUserSettingCacheTest;

/*
 * The session settings cache holds the signed-in user's settings. When an
 * administrator sets another user's preference, set_user_setting() stores it
 * for that user and leaves the administrator's cache alone. The production
 * function runs unchanged in this namespace; the stubs record the writes.
 */

require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

function db_table_exists(string $table, bool $log = true, mixed $db_conn = false) : bool {
	return true;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['set_user_setting_rows'][] = $params;

	return true;
}

function cacti_log(mixed ...$args) : bool {
	return true;
}

function cacti_debug_backtrace(mixed ...$args) : string {
	return '';
}

\cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/functions.php', 'set_user_setting', __NAMESPACE__);

beforeEach(function () : void {
	$this->session                    = $_SESSION ?? null;
	$GLOBALS['set_user_setting_rows'] = [];
	$_SESSION                         = [SESS_USER_ID => 8, OPTIONS_USER => ['hide_disabled' => '']];
});

afterEach(function () : void {
	$_SESSION = $this->session;
	unset($GLOBALS['set_user_setting_rows']);
});

test('setting another user\'s preference leaves the signed-in user\'s cache alone', function () : void {
	set_user_setting('hide_disabled', 'on', 7);

	expect($GLOBALS['set_user_setting_rows'])->toBe([[7, 'hide_disabled', 'on']])
		->and($_SESSION[OPTIONS_USER])->toBe(['hide_disabled' => '']);
});

test('the signed-in user\'s own preference updates the cache', function () : void {
	set_user_setting('hide_disabled', 'on');
	set_user_setting('default_view_mode', '2', 8);
	set_user_setting('num_rows_table', '50', '8');

	expect($GLOBALS['set_user_setting_rows'])->toBe([[8, 'hide_disabled', 'on'], [8, 'default_view_mode', '2'], ['8', 'num_rows_table', '50']])
		->and($_SESSION[OPTIONS_USER])->toBe(['hide_disabled' => 'on', 'default_view_mode' => '2', 'num_rows_table' => '50']);
});
