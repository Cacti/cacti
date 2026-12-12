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

use Cacti\Csrf\Clock;
use Cacti\Csrf\SessionSecretStore;
use Cacti\Csrf\TokenManager;

require_once CACTI_PATH_LIBRARY . '/csrf.php';

// Feature: a token lasts as long as the session, until the user signs in again.

function csrf_bdd_lifetime_clock() : Clock {
	return new class() implements Clock {
		public int $now = 2_000_000_000;

		public function now() : int {
			return $this->now;
		}
	};
}

test('a token stays valid for the whole session', function () {
	// Given a page loaded in a session that stays open
	$_SESSION = [];
	$clock    = csrf_bdd_lifetime_clock();
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), null, $clock));
	$token    = $guard->token();

	// When the form is submitted three days later
	$clock->now += 3 * 86400;

	// Then it is accepted
	expect($guard->validate($token))->toBeTrue();
});

test('a tab that navigates only by AJAX keeps the token it loaded', function () {
	// Given a tab that loaded its token once
	$_SESSION = [];
	$clock    = csrf_bdd_lifetime_clock();
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), null, $clock));
	$loaded   = $guard->token();

	// And the session renders many other pages over the following day
	for ($hour = 0; $hour < 24; $hour++) {
		$clock->now += 3600;
		$guard->token();
	}

	// When the tab posts with the token it loaded
	$accepted = $guard->validate($loaded);

	// Then it is accepted
	expect($accepted)->toBeTrue();
});

test('a token stops being valid after the user signs in again', function () {
	// Given a page loaded in the session
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), null, csrf_bdd_lifetime_clock()));
	$token    = $guard->token();

	// When the user signs in again
	$guard->rotate();

	// Then the old page is refused
	expect($guard->validate($token))->toBeFalse();
});

test('a configured maximum age is honoured', function () {
	// Given a guard configured with a five minute maximum age
	$_SESSION = [];
	$clock    = csrf_bdd_lifetime_clock();
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), 300, $clock));
	$token    = $guard->token();

	// When the form is submitted five minutes later
	$clock->now += 300;

	// Then it is refused
	expect($guard->validate($token))->toBeFalse();
});
