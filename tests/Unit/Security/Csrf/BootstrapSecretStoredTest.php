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

function csrf_bootstrap_secret_probe(array $options) : array {
	$probe  = dirname(__DIR__, 3) . '/fixtures/CsrfBootstrapSecretProbe.php';
	$output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg(dirname(__DIR__, 4)) . ' ' . escapeshellarg(json_encode($options)) . ' 2>&1');
	$report = json_decode(trim((string) $output), true);

	expect($report)->toBeArray((string) $output);

	return $report;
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

test('a stored value that is too short to be a secret is replaced', function () {
	$report = csrf_bootstrap_secret_probe(array('stored' => 'short'));

	expect($report['stored_valid'])->toBeTrue()
		->and($report['kept_stored'])->toBeFalse()
		->and($report['valid'])->toBeTrue();
});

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
		->and($running)->toBe(array('refused' => true, 'writes' => 0, 'stored' => false));
});
