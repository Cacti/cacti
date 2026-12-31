<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The CSRF secret stored at first need and the row of a session that gave up
 * its user, with the statements of include/csrf.php and include/session.php
 * run by MariaDB.  The unit tests of both run the same probes against an
 * array that only mirrors those statements.
 *
 * SIGNIN_DB_HOST/PORT/USER/PASSWORD select a disposable MariaDB server.  The
 * account needs CREATE DATABASE and TRIGGER; each probe removes its unique
 * database.
 */

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

function signin_secret_on_mariadb(array $options) : array {
	return cacti_test_isolated_probe(dirname(__DIR__) . '/fixtures/Core/CsrfBootstrapSecretProbe.php', array(json_encode($options)));
}

test('MariaDB keeps a stored CSRF secret exactly when PHP accepts it, by its length in bytes', function () {
	$short    = signin_secret_on_mariadb(array('stored' => 'short'));
	$shortest = signin_secret_on_mariadb(array('stored' => 'shortest'));
	$longest  = signin_secret_on_mariadb(array('stored' => 'longest'));
	$long     = signin_secret_on_mariadb(array('stored' => 'long'));

	expect($short['backend'])->toBe('MariaDB')
		->and(array($short['kept_stored'], $short['stored_valid'], $short['valid'], $short['writes']))->toBe(array(false, true, true, 1))
		->and(array($shortest['kept_stored'], $shortest['stored_used'], $shortest['valid'], $shortest['writes']))->toBe(array(true, true, true, 0))
		->and(array($longest['kept_stored'], $longest['stored_used'], $longest['valid'], $longest['writes']))->toBe(array(true, true, true, 0))
		->and(array($long['kept_stored'], $long['stored_valid'], $long['valid'], $long['writes']))->toBe(array(false, true, true, 1));
})->skip(!getenv('SIGNIN_DB_HOST'), 'Set SIGNIN_DB_HOST to a disposable MariaDB server');

test('MariaDB stores the CSRF secret once, keeps the one stored first, and a refused write falls back to the session', function () {
	$none    = signin_secret_on_mariadb(array());
	$race    = signin_secret_on_mariadb(array('race' => true));
	$refused = signin_secret_on_mariadb(array('writable' => false, 'session' => 'kept'));
	$lost    = signin_secret_on_mariadb(array('writable' => false, 'session' => 'lost', 'post' => 'own'));

	expect($none['backend'])->toBe('MariaDB')
		->and(array($none['stored_valid'], $none['stored_used'], $none['valid'], $none['writes']))->toBe(array(true, true, true, 1))
		->and(array($race['kept_stored'], $race['stored_used'], $race['valid']))->toBe(array(true, true, true))
		->and(array($refused['stored'], $refused['in_session'], $refused['valid'], $refused['writes'], $refused['log']))->toBe(array(false, true, true, 0, array()))
		->and(array($lost['stored'], $lost['timeout'], $lost['writes']))->toBe(array(false, true, 0))
		->and($lost['log'])->toHaveCount(1);
})->skip(!getenv('SIGNIN_DB_HOST'), 'Set SIGNIN_DB_HOST to a disposable MariaDB server');

test('MariaDB removes the row of a session that gave up its user and keeps every other row', function () {
	$report = cacti_test_isolated_probe(dirname(__DIR__) . '/fixtures/Core/SessionSignedOutRowProbe.php');

	expect($report['backend'])->toBe('MariaDB');

	foreach (array('forced_change', 'own_change', 'user_withdrawn', 'held_request') as $scenario) {
		expect(array($report[$scenario]['row'], $report[$scenario]['resumes_as'], $report[$scenario]['rows']))->toBe(array(false, 0, 0), $scenario);
	}

	expect(array($report['other_user']['row_user'], $report['other_user']['resumes_as']))->toBe(array(9, 9))
		->and(array($report['other_session']['row_user'], $report['other_session']['rows']))->toBe(array(7, 1))
		->and(array($report['sign_in']['row_user'], $report['sign_in']['old']))->toBe(array(7, false))
		->and(array($report['refused_token']['row_user'], $report['refused_token']['old']))->toBe(array(7, false))
		->and(array($report['signed_in']['row_user'], $report['signed_in']['transactions']))->toBe(array(7, 2))
		->and($report['anonymous']['rows'])->toBe(0);
})->skip(!getenv('SIGNIN_DB_HOST'), 'Set SIGNIN_DB_HOST to a disposable MariaDB server');
