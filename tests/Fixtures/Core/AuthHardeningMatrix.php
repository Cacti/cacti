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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
require dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';
require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
$root       = dirname(__DIR__, 3);

// local logins check one hash at the cost new local passwords are written with
cacti_fixture_source_function($root . '/lib/auth.php', 'cacti_password_algorithm', '');
$assertions = 0;
$cases      = [['valid', true, 1, '', 1], ['invalid', false, 1, 'on', 2], ['locked', false, 0, 'on', 1], ['expired', true, 1, '', 0], ['external-valid', true, 1, '', 1], ['external-invalid', false, 1, 'on', 2], ['external-locked', false, 0, 'on', 1], ['external-expired', true, 1, '', 0], ['missing', false, 0, false, 0], ['get', false, 0, '', 1], ['tokenless', false, 0, '', 1], ['throttled', false, 0, '', 1], ['throttled-anywhere', false, 0, '', 1], ['cookie', true, 0, '', 1], ['unenrolled', false, 0, 'on', 2], ['unenrolled-cookie', false, 0, '', 1]];
$scenarios  = [];

foreach ($cases as $case) {
	$scenarios[] = ['AuthSecondFactorProbe.php', $case[0], $case];
}

foreach (['disabled', 'missing', 'wrong', 'empty', 'empty-missing', 'rules-change', 'rules-refused', 'saml-default', 'saml-assertion', 'saml-message'] as $mode) {
	$scenarios[] = ['AuthProviderHardeningProbe.php', $mode, null];
}

foreach ($scenarios as [$fixture, $mode, $expected]) {
	$result = cacti_test_isolated_probe($root . '/tests/Fixtures/' . $fixture, [$mode], true);

	if ($expected !== null) {
		[, $authenticated,$checks,$locked,$attempts] = $expected;

		if ($result['authenticated'] !== $authenticated || $result['token_checks'] !== $checks || ($result['user']['locked'] ?? false) !== $locked || ($result['user']['failed_attempts'] ?? 0) !== $attempts) {
			throw new RuntimeException('Second-factor contract mismatch');
		}
	} elseif (str_starts_with($mode,'rules')) {
		if ($result['signed_in'] !== ($mode === 'rules-change')) {
			throw new RuntimeException('Password rules contract mismatch');
		}
	} elseif (str_starts_with($mode,'saml')) {
		if ($result['wantAssertionsSigned'] !== ($mode !== 'saml-message') || ($result['wantMessagesSigned'] ?? false) !== false) {
			throw new RuntimeException('SAML settings mismatch');
		}
	} elseif ($result !== ['result'=>[], 'message'=>'Access Denied!  Login Failed.', 'verifications'=>str_starts_with($mode,'empty') ? 0 : 1, 'costs'=>str_starts_with($mode,'empty') ? [] : [cacti_password_algorithm()[1]['cost']]]) {
		throw new RuntimeException('Generic local failure mismatch');
	}
	$assertions++;
}

foreach (['enroll-valid' => 200, 'enroll-invalid' => 301, 'enroll-locked' => 429, 'enroll-throttled' => 429] as $mode => $status) {
	$result = cacti_test_isolated_probe($root . '/tests/Fixtures/AuthSecondFactorProbe.php', [$mode], true);

	if ($result['enrollment']['status'] !== $status) {
		throw new RuntimeException('Enrollment retry policy mismatch');
	}
	$assertions++;
}

// Both routes to the redirect, token accepted and 2FA off for the user, apply the User Group Login Option
foreach (['group' => 1, 'group-tfa-off' => 0] as $mode => $checks) {
	$result = cacti_test_isolated_probe($root . '/tests/Fixtures/AuthSecondFactorProbe.php', [$mode], true);

	if ($result['authenticated'] !== true || $result['token_checks'] !== $checks || $result['login_opts'] !== 3) {
		throw new RuntimeException('Group login option mismatch');
	}
	$assertions++;
}
print json_encode(['passed' => $assertions], JSON_THROW_ON_ERROR) . "\n";
