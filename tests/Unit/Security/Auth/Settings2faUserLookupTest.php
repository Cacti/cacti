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

namespace CactiTests\Settings2faUserLookup;

use Cacti\Auth\FreshAuthentication as Fresh;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
// The slice drops the file's own use statements, so alias the imported class.
class_alias(Fresh::class, __NAMESPACE__ . '\FreshAuthentication');
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/auth_profile.php', 'auth_profile_current_user', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/auth_profile.php', 'settings_2fa', __NAMESPACE__);

/**
 * Returns the simulated authentication method.
 *
 * @param string $name The setting name.
 *
 * @return int A method other than none, so per-user settings are available.
 */
function read_config_option(string $name) : int {
	return 1;
}

/**
 * Returns the simulated user row.
 *
 * @param string $sql    The statement.
 * @param array  $params The bound values.
 *
 * @return array The row, empty when the user cannot be read.
 */
function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['settings_2fa_row'];
}

/**
 * Prints a marker for an opened form.
 *
 * @param string $action The form action.
 * @param string $name   The form name.
 */
function form_start(string $action, string $name = '') : void {
	print '<form>';
}

/**
 * Prints a marker for an opened box.
 */
function html_start_box(string ...$args) : void {
	print '<box>';
}

test('an unreadable user row opens no form or box', function () {
	$_SESSION[SESS_USER_ID]      = 999;
	$_SESSION['profile_referer'] = 'graph_view.php';
	$GLOBALS['settings_2fa_row'] = [];
	Fresh::record(999, time());

	ob_start();
	$result = settings_2fa();
	$output = ob_get_clean();

	expect($result)->toBeFalse()->and($output)->toBe('');
});
