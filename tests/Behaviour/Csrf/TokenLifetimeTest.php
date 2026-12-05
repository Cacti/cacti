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

// Feature: a token expires after the configured lifetime, two hours by default.

function csrf_bdd_lifetime_clock() : Clock {
	return new class() implements Clock {
		public int $now = 2_000_000_000;

		public function now() : int {
			return $this->now;
		}
	};
}

test('a form submitted within two hours of loading the page is accepted', function () {
	// Given a page loaded now
	$_SESSION = [];
	$clock    = csrf_bdd_lifetime_clock();
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), clock: $clock));
	$token    = $guard->token();

	// When the form is submitted one second before two hours have passed
	$clock->now += 7199;

	// Then it is accepted
	expect($guard->validate($token))->toBeTrue();
});

test('a form left open for two hours is refused', function () {
	// Given a page loaded now
	$_SESSION = [];
	$clock    = csrf_bdd_lifetime_clock();
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), clock: $clock));
	$token    = $guard->token();

	// When the form is submitted two hours later
	$clock->now += 7200;

	// Then it is refused
	expect($guard->validate($token))->toBeFalse();
});

test('a shorter configured lifetime is honoured', function () {
	// Given a guard configured for a five minute lifetime
	$_SESSION = [];
	$clock    = csrf_bdd_lifetime_clock();
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), 300, $clock));
	$token    = $guard->token();

	// When the form is submitted five minutes later
	$clock->now += 300;

	// Then it is refused
	expect($guard->validate($token))->toBeFalse();
});
