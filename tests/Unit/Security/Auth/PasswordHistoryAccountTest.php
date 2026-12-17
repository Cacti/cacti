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

/*
 * The password history is read from the enabled local account. An account
 * that has none, because it was disabled or is not local, has no history to
 * compare with, and the check and the history update must not fail on it.
 */

namespace PasswordHistoryAccountTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['secpass_check_history', 'compat_password_verify', 'compat_hash_equals'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

function read_config_option(string $name) : string {
	return $name == 'secpass_history' ? '3' : '';
}

function cacti_count(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}

function cacti_sizeof(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}

function db_fetch_row_prepared(string $sql, array $params = []) : mixed {
	return $GLOBALS['history_row'];
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['history_writes'][] = $params;

	return true;
}

function history_warnings(callable $call) : array {
	$warnings = [];

	set_error_handler(function (int $severity, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		$result = $call();
	} finally {
		restore_error_handler();
	}

	return [$result, $warnings];
}

beforeEach(function () : void {
	$GLOBALS['history_writes'] = [];
});

test('the history check compares with the current and previous passwords', function () : void {
	$GLOBALS['history_row'] = ['password' => password_hash('current', PASSWORD_DEFAULT), 'password_history' => password_hash('older', PASSWORD_DEFAULT)];

	expect(history_warnings(fn () => secpass_check_history(7, 'current')))->toBe([false, []])
		->and(history_warnings(fn () => secpass_check_history(7, 'older')))->toBe([false, []])
		->and(history_warnings(fn () => secpass_check_history(7, 'new')))->toBe([true, []]);
});

test('an account without a local history passes the history check without warnings', function () : void {
	$GLOBALS['history_row'] = [];

	expect(history_warnings(fn () => secpass_check_history(7, 'new')))->toBe([true, []]);
});

/* the password change in auth_changepassword.php keeps the history of the account it changes */
function history_update(array|false $row) : array {
	$GLOBALS['history_row'] = $row;

	return history_warnings(function () : bool {
		\cacti_fixture_source_block(
			dirname(__DIR__, 4) . '/auth_changepassword.php',
			__NAMESPACE__,
			'~\n\t\t(\$history = intval\(read_config_option\(\'secpass_history\'\)\);.*?\n\t\t\})\n~s',
			['user_id' => 7]
		);

		return true;
	});
}

test('a password change adds the old password to the history', function () : void {
	expect(history_update(['password' => 'h3', 'password_history' => 'h1|h2']))->toBe([true, []])
		->and($GLOBALS['history_writes'])->toBe([['h1|h2|h3', 7]]);
});

test('a password change drops the oldest password once the history is full', function () : void {
	// secpass_history is 3, so the history keeps the two previous passwords and the old current one
	expect(history_update(['password' => 'h3', 'password_history' => 'h0|h1|h2']))->toBe([true, []])
		->and($GLOBALS['history_writes'])->toBe([['h1|h2|h3', 7]]);
});

test('a password change of an account without a local history writes none', function () : void {
	expect(history_update([]))->toBe([true, []])
		->and($GLOBALS['history_writes'])->toBe([]);
});
