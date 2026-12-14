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

/*
 * Feature: pages opened before the upgrade keep working until the window
 * closes.  The session value and the token below were captured from the
 * implementation this one replaced.
 */

const CSRF_BDD_UPGRADE_STORED = 'AEXyxw4I0mea587gJxpo6xQq8Gf5by7a9FncKvRDLCs';
const CSRF_BDD_UPGRADE_TOKEN  = 'e8f2d84492f85a158dd77f0ee57a.m8fvmDoXC4pODLjr6evQ7L7NJHlmZPSEAgq4mkeluCA.2oK34UJgP8N-Yd2K3NPni_S1VBZQHKX1Ok3eryXcj0GigYH7cWFZzgJPyw';

function csrf_bdd_upgrade_clock() : Clock {
	return new class() implements Clock {
		public int $now = 2_000_000_000;

		public function now() : int {
			return $this->now;
		}
	};
}

test('a form submitted from a page opened before the upgrade is still accepted', function () {
	// Given a session that holds a token from before the upgrade
	$_SESSION = [SessionSecretStore::PRE_UPGRADE_KEY => ['cacti' => CSRF_BDD_UPGRADE_STORED]];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), null, csrf_bdd_upgrade_clock()));

	// When the first request after the upgrade submits the old page's form
	$accepted = $guard->validate(CSRF_BDD_UPGRADE_TOKEN);

	// Then the submission is accepted
	expect($accepted)->toBeTrue();
});

test('a form submitted over HTTPS from a page opened before the upgrade is still accepted', function () {
	// Given a session on an HTTPS site that holds a token from before the upgrade
	$_SERVER['HTTPS'] = 'on';
	$_SESSION         = [SessionSecretStore::PRE_UPGRADE_KEY => ['https-cacti' => CSRF_BDD_UPGRADE_STORED]];
	$guard            = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), null, csrf_bdd_upgrade_clock()));

	// When the first request after the upgrade submits the old page's form
	$accepted = $guard->validate(CSRF_BDD_UPGRADE_TOKEN);

	unset($_SERVER['HTTPS']);

	// Then the submission is accepted
	expect($accepted)->toBeTrue();
});

test('a page opened before the upgrade is refused once the upgrade window has closed', function () {
	// Given a session that holds a token from before the upgrade
	$_SESSION = [SessionSecretStore::PRE_UPGRADE_KEY => ['cacti' => CSRF_BDD_UPGRADE_STORED]];
	$clock    = csrf_bdd_upgrade_clock();
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), null, $clock));

	// And the user loaded a page after the upgrade
	$guard->token();

	// When the old page is submitted two hours later
	$clock->now += 7200;

	// Then the old page is refused and the old session value is gone
	expect($guard->validate(CSRF_BDD_UPGRADE_TOKEN))->toBeFalse()
		->and($_SESSION)->not->toHaveKey(SessionSecretStore::PRE_UPGRADE_KEY)
		// But a page rendered now still works
		->and($guard->validate($guard->token()))->toBeTrue();
});

test('a session that started after the upgrade never accepts the old token format', function () {
	// Given a session created after the upgrade
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore(), null, csrf_bdd_upgrade_clock()));
	$guard->token();

	// When a value in the old format is submitted
	$accepted = $guard->validate(CSRF_BDD_UPGRADE_TOKEN);

	// Then it is refused
	expect($accepted)->toBeFalse();
});
