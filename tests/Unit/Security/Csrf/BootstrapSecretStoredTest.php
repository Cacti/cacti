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
 * A site has no stored CSRF secret until the installer's last step stores
 * one: a new installation, and every site upgraded from a release that kept
 * the secret in a file.  Until then the secret must still reach the request
 * that posts a form.  With database sessions it cannot travel in the
 * session, because a session without a signed-in user has no row, so it is
 * stored in the settings table at first need.  The probe runs the unchanged
 * include/csrf.php over two requests.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function csrf_bootstrap_secret_probe(array $options) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/CsrfBootstrapSecretProbe.php', array(json_encode($options)));
}

test('a form token is accepted on the next request when no secret is stored and the session is not kept', function (bool $pending) {
	$report = csrf_bootstrap_secret_probe(array('pending' => $pending));

	expect($report['valid'])->toBeTrue()
		->and($report['same_secret'])->toBeTrue()
		->and($report['stored_used'])->toBeTrue();
})->with(array(
	'upgrade or installation pending' => array(true),
	'installer not run'               => array(false),
));

test('the secret stored at first need is random and written once', function () {
	$one = csrf_bootstrap_secret_probe(array());
	$two = csrf_bootstrap_secret_probe(array());

	expect($one['stored_valid'])->toBeTrue()
		->and($two['stored_valid'])->toBeTrue()
		->and($one['fingerprint'])->not->toBe($two['fingerprint'])
		->and($one['writes'])->toBe(1)
		->and($one['in_session'])->toBeFalse();
});

test('a secret that another request stored first is kept and used', function () {
	$report = csrf_bootstrap_secret_probe(array('race' => true));

	expect($report['kept_stored'])->toBeTrue()
		->and($report['stored_used'])->toBeTrue()
		->and($report['valid'])->toBeTrue();
});

test('a stored value that is not a secret is replaced', function (string $stored) {
	$report = csrf_bootstrap_secret_probe(array('stored' => $stored));

	expect($report['stored_valid'])->toBeTrue()
		->and($report['kept_stored'])->toBeFalse()
		->and($report['writes'])->toBe(1)
		->and($report['valid'])->toBeTrue();
})->with(array(
	'31 bytes'   => array('short'),
	'4097 bytes' => array('long'),
));

test('a stored secret of the shortest and of the longest length is kept', function (string $stored) {
	$report = csrf_bootstrap_secret_probe(array('stored' => $stored));

	expect($report['kept_stored'])->toBeTrue()
		->and($report['stored_used'])->toBeTrue()
		->and($report['writes'])->toBe(0)
		->and($report['valid'])->toBeTrue();
})->with(array(
	'32 bytes in 16 characters'     => array('shortest'),
	'4096 bytes in 1024 characters' => array('longest'),
));

test('a stored secret is used as it is and nothing is written', function () {
	$report = csrf_bootstrap_secret_probe(array('stored' => 'valid'));

	expect($report['writes'])->toBe(0)
		->and($report['kept_stored'])->toBeTrue()
		->and($report['stored_used'])->toBeTrue()
		->and($report['valid'])->toBeTrue();
});

test('a settings table that cannot be written falls back to a secret kept in the session', function () {
	$kept = csrf_bootstrap_secret_probe(array('writable' => false, 'session' => 'kept'));
	$lost = csrf_bootstrap_secret_probe(array('writable' => false, 'session' => 'lost'));

	expect($kept['stored'])->toBeFalse()
		->and($kept['in_session'])->toBeTrue()
		->and($kept['valid'])->toBeTrue()
		->and($lost['valid'])->toBeFalse();
});

test('a token stays bound to the session of the visitor it was issued to', function () {
	$report = csrf_bootstrap_secret_probe(array('visitor' => 'other'));

	expect($report['same_secret'])->toBeTrue()
		->and($report['valid'])->toBeFalse();
});

test('a missing external secret is bridged by the stored secret only while an installation is pending', function () {
	$pending = csrf_bootstrap_secret_probe(array('external' => 'missing', 'pending' => true));
	$running = csrf_bootstrap_secret_probe(array('external' => 'missing', 'pending' => false));

	expect($pending['valid'])->toBeTrue()
		->and($pending['stored_used'])->toBeTrue()
		->and($pending['writes'])->toBe(1)
		->and($running['refused'])->toBeTrue()
		->and($running['writes'])->toBe(0)
		->and($running['stored'])->toBeFalse();
});

test('a form post refused while the secret could not be stored is reported once for a session that is kept', function () {
	$first = csrf_bootstrap_secret_probe(array('writable' => false, 'session' => 'kept', 'post' => 'invalid'));
	$again = csrf_bootstrap_secret_probe(array('writable' => false, 'session' => 'kept', 'post' => 'invalid', 'carried' => $first['session']));

	expect($first['timeout'])->toBeTrue()
		->and($first['log'])->toHaveCount(1)
		->and($first['log'][0])->toContain('WARNING: The CSRF secret could not be stored')
		->and($first['log'][0])->toContain('cli/refresh_csrf.php')
		->and($first['log'][0])->not->toContain($first['session']['cacti_bootstrap_csrf_secret'])
		->and($again['timeout'])->toBeTrue()
		->and($again['log'])->toBe(array());
});

test('the sign-in post that is refused because the session secret did not reach it is reported', function () {
	$report = csrf_bootstrap_secret_probe(array('writable' => false, 'session' => 'lost', 'post' => 'own'));

	expect($report['timeout'])->toBeTrue()
		->and($report['log'])->toHaveCount(1)
		->and($report['log'][0])->toContain('WARNING: The CSRF secret could not be stored');
});

test('nothing is reported for a page request, an accepted form post, or a refused form post of a site with a stored secret', function () {
	$page     = csrf_bootstrap_secret_probe(array('writable' => false, 'session' => 'kept'));
	$accepted = csrf_bootstrap_secret_probe(array('writable' => false, 'session' => 'kept', 'post' => 'own'));
	$stored   = csrf_bootstrap_secret_probe(array('stored' => 'valid', 'post' => 'invalid'));
	$first    = csrf_bootstrap_secret_probe(array('post' => 'invalid'));

	expect($page['log'])->toBe(array())
		->and($accepted['valid'])->toBeTrue()
		->and($accepted['log'])->toBe(array())
		->and($stored['timeout'])->toBeTrue()
		->and($stored['log'])->toBe(array())
		->and($first['timeout'])->toBeTrue()
		->and($first['log'])->toBe(array());
});
