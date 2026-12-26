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

require_once dirname(__DIR__,3) . '/Helpers/IsolatedProbe.php';
test('disabled, missing and wrong-password local logins have the same generic failure and one verification of the same cost',function () {
	$probe    = dirname(__DIR__,3) . '/Fixtures/AuthProviderHardeningProbe.php';
	$disabled = cacti_test_isolated_probe($probe,['disabled']);
	$missing  = cacti_test_isolated_probe($probe,['missing']);
	$wrong    = cacti_test_isolated_probe($probe,['wrong']);
	expect($disabled)->toBe($missing)->and($wrong)->toBe($missing)->and($disabled['result'])->toBe([])->and($disabled['message'])->toBe('Access Denied!  Login Failed.')->and($disabled['verifications'])->toBe(1)->and($wrong['costs'])->toBe([password_get_info(compat_password_hash('x', PASSWORD_DEFAULT))['options']['cost']]);
});
test('an empty password reveals nothing about whether the local username exists',function () {
	$probe   = dirname(__DIR__,3) . '/Fixtures/AuthProviderHardeningProbe.php';
	$known   = cacti_test_isolated_probe($probe,['empty']);
	$missing = cacti_test_isolated_probe($probe,['empty-missing']);
	expect($known)->toBe($missing)->and($known['result'])->toBe([])->and($known['message'])->toBe('Access Denied!  Login Failed.')->and($known['verifications'])->toBe(0);
});
test('SAML settings never require a signed outer message, so assertion-only IdPs keep working',function ($mode,$assertion) {
	// php-saml rejects a Response with neither signature regardless of these flags
	// (NO_SIGNATURE_FOUND); wantMessagesSigned would only reject IdPs that sign
	// the assertion alone.
	$r = cacti_test_isolated_probe(dirname(__DIR__,3) . '/Fixtures/AuthProviderHardeningProbe.php',[$mode]);
	expect($r['wantAssertionsSigned'])->toBe($assertion)->and($r['wantMessagesSigned'] ?? false)->toBeFalse();
})->with([['saml-default', true], ['saml-assertion', true], ['saml-message', false]]);
test('a password below the rules signs the user in to change it, or is refused when the user may not change it',function () {
	$probe   = dirname(__DIR__,3) . '/Fixtures/AuthProviderHardeningProbe.php';
	$change  = cacti_test_isolated_probe($probe,['rules-change']);
	$refused = cacti_test_isolated_probe($probe,['rules-refused']);

	expect($change)->toBe(['signed_in'=>true, 'message'=>null, 'writes'=>['UPDATE fixture'], 'raised'=>['forced_password']])
		->and($refused['signed_in'])->toBeFalse()
		->and($refused['message'])->toContain('not allowed to change it')
		->and($refused['writes'])->toBe(['UPDATE fixture', 'DELETE 1'])
		->and($refused['raised'])->toBe([])
		->and(cacti_test_isolated_probe($probe,['rules-null']))->toBe($refused);
});
