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

use Cacti\Csrf\SessionSecretStore;
use Cacti\Csrf\TokenManager;

require_once CACTI_PATH_LIBRARY . '/csrf.php';

/*
 * Feature: signing in, or any other change of identity, retires the tokens of
 * the previous identity.
 */

test('a form rendered before signing in is refused after signing in', function () {
	// Given the login page rendered a token for the anonymous session
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	$before   = $guard->token();

	// When the session signs in
	$guard->rotate();

	// Then the earlier token is refused
	expect($guard->validate($before))->toBeFalse();
});

test('pages rendered after signing in work normally', function () {
	// Given a session that has just signed in
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	$guard->token();
	$guard->rotate();

	// When a page is rendered and its form submitted
	$token = $guard->token();

	// Then it is accepted
	expect($guard->validate($token))->toBeTrue();
});

test('a page opened before the upgrade is refused after signing in again', function () {
	// Given a session that holds a token from before the upgrade
	$_SESSION = [SessionSecretStore::PRE_UPGRADE_KEY => ['cacti' => 'AEXyxw4I0mea587gJxpo6xQq8Gf5by7a9FncKvRDLCs']];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	$old      = '457.IvDW6QvALinnbSa5LP6SZVhkhxO9u5-gtYKf3zt0D7k.Y7WOkHO3GmDXAEPYGcalAhIc93yLw87RjcX56lkNONgbtriKQLZ8basuVQ';

	// And the old page is accepted before signing in again
	expect($guard->validate($old))->toBeTrue();

	// When the session signs in again
	$guard->rotate();

	// Then the old page is refused
	expect($guard->validate('457.IvDW6QvALinnbSa5LP6SZVhkhxO9u5-gtYKf3zt0D7k.Y7WOkHO3GmDXAEPYGcalAhIc93yLw87RjcX56lkNONgbtriKQLZ8basuVQ'))->toBeFalse();
});
