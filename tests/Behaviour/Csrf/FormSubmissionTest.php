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

// Feature: a form is accepted only with a token rendered for the same session.

function csrf_bdd_render(CactiCsrfGuard $guard) : string {
	$html = $guard->rewriteBuffer("<html><head></head><body><form method='post' action='host.php'></form></body></html>");

	preg_match('#name=\'__csrf_magic\' value="([^"]+)"#', $html, $field);

	return $field[1];
}

test('a form submitted with the token from its own page is accepted', function () {
	// Given a signed-in session viewing a page with a form
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	$token    = csrf_bdd_render($guard);

	// When the form is submitted
	$accepted = $guard->validate($token);

	// Then it is accepted
	expect($accepted)->toBeTrue();
});

test('a form submitted without a token is refused', function () {
	// Given a session with a guard
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	csrf_bdd_render($guard);

	// When a form arrives without the token field
	$accepted = $guard->validate('');

	// Then it is refused
	expect($accepted)->toBeFalse();
});

test('a form carrying a token from another browser session is refused', function () {
	// Given a page rendered for one browser session
	$_SESSION = [];
	$token    = csrf_bdd_render(new CactiCsrfGuard(new TokenManager(new SessionSecretStore())));

	// And a different browser session
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	csrf_bdd_render($guard);

	// When the first session's token is submitted in the second
	$accepted = $guard->validate($token);

	// Then it is refused
	expect($accepted)->toBeFalse();
});

test('a token with one character changed is refused', function () {
	// Given a page with a form
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	$token    = csrf_bdd_render($guard);

	// When the submitted token differs by one character in the middle
	$changed = substr_replace($token, $token[50] === 'A' ? 'B' : 'A', 50, 1);

	// Then it is refused
	expect($guard->validate($changed))->toBeFalse();
});

test('the same token string never appears twice on one page', function () {
	// Given a page with two forms and the script global
	$_SESSION = [];
	$guard    = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()));
	$guard->setScriptUrl('/cacti/include/js/csrf.js');

	// When the page is rendered
	$html = $guard->rewriteBuffer("<html><head></head><body><form method='post'></form><form method='post'></form></body></html>");

	preg_match_all('#ct1\.[A-Za-z0-9_-]+#', $html, $tokens);

	// Then three tokens appear, all different and all valid
	expect($tokens[0])->toHaveCount(3)
		->and(array_unique($tokens[0]))->toHaveCount(3);

	foreach ($tokens[0] as $token) {
		expect($guard->validate($token))->toBeTrue();
	}
});
