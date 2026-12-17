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

namespace Cacti\Tests\CsrfAuthTransition;

use Cacti\Csrf\SessionSecretStore;
use Cacti\Csrf\TokenManager;

/*
 * A session that logs in, or changes identity through a remember-me cookie or
 * Basic auth, must stop accepting tokens rendered before the change.  The
 * production cacti_auth_transition() runs here unchanged against stubs for
 * the database and logging it calls.
 */

require_once CACTI_PATH_LIBRARY . '/csrf.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'cacti_auth_transition', __NAMESPACE__);

function db_fetch_row_prepared(string $sql, array $params = []) : array|false {
	return $GLOBALS['csrf_transition_account'];
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
}

function csrf_guard() : \CactiCsrfGuard {
	return $GLOBALS['csrf_transition_guard'];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('csrf_transition_account', 'csrf_transition_guard');
});

beforeEach(function () {
	$_SESSION = [];

	$GLOBALS['csrf_transition_guard']   = new \CactiCsrfGuard(new TokenManager(new SessionSecretStore()), true);
	$GLOBALS['csrf_transition_account'] = ['locked' => '', 'enabled' => 'on'];
});

test('a completed auth transition invalidates tokens rendered before it', function () {
	$guard  = csrf_guard();
	$before = $guard->token();

	expect(cacti_auth_transition(7, 'login'))->toBeTrue()
		->and($guard->validate($before))->toBeFalse()
		->and($guard->validate($guard->token()))->toBeTrue();
});

test('a refused auth transition leaves the session tokens alone', function (array|false $account) {
	$GLOBALS['csrf_transition_account'] = $account;

	$guard  = csrf_guard();
	$before = $guard->token();

	expect(cacti_auth_transition(7, 'login'))->toBeFalse()
		->and($guard->validate($before))->toBeTrue();
})->with([
	'locked account'   => [['locked' => 'on', 'enabled' => 'on']],
	'disabled account' => [['locked' => '', 'enabled' => '']],
	'missing account'  => [false],
]);

afterEach(function () : void {
	$this->restoreGlobals();
});
