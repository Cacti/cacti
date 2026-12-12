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
 * Changed-line evidence for Sign-in Throttling: runs the sign-in and password
 * reset page probes and the lib/auth.php helper probe in child processes,
 * collects their coverage, and checks the decisions they report.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';
require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';

$root       = dirname(__DIR__, 3);
$assertions = 0;
$expected   = [
	'login-throttled'              => ['credential_checks' => 0, 'redirected' => false],
	'login-success'                => ['credential_checks' => 1, 'redirected' => true],
	'login-basic'                  => ['credential_checks' => 0, 'redirected' => true],
	'login-wrong'                  => ['credential_checks' => 1, 'redirected' => false],
	'login-malformed'              => ['credential_checks' => 0, 'redirected' => false],
	'login-resolved'               => ['credential_checks' => 0, 'redirected' => false],
	'login-held-wrong'             => ['credential_checks' => 0, 'redirected' => false],
	'login-provider-wrong'         => ['credential_checks' => 1, 'redirected' => false],
	'login-dropdown-local'         => ['credential_checks' => 1, 'redirected' => false],
	'login-dropdown-unknown'       => ['credential_checks' => 0, 'redirected' => false],
	'login-success-after-failures' => ['credential_checks' => 1, 'redirected' => true],
	'login-held-empty'             => ['credential_checks' => 0, 'redirected' => false],
	'login-held-provider-wrong'    => ['credential_checks' => 0, 'redirected' => false],
	'login-provider-alias'         => ['credential_checks' => 1, 'redirected' => true],
	'reset-throttled'              => ['lookups' => 0],
	'reset-allowed'                => ['lookups' => 1],
];

foreach ($expected as $mode => $decision) {
	$result = cacti_test_isolated_probe($root . '/tests/fixtures/LoginThrottleProbe.php', [$mode], true);

	if (array_intersect_key($result, $decision) !== $decision) {
		throw new RuntimeException('Sign-in throttling decision mismatch for ' . $mode);
	}

	$assertions++;
}

$helpers = cacti_test_isolated_probe($root . '/tests/fixtures/LoginThrottleFunctionsProbe.php', [], true);

if ($helpers['second_attempt_retry'] !== 1200 || $helpers['attempt_when_unavailable'] !== null || $helpers['purge'] !== 1 || $helpers['maintenance'] !== 'ran') {
	throw new RuntimeException('Sign-in throttling helper mismatch');
}

$assertions++;

print json_encode(['passed' => $assertions], JSON_THROW_ON_ERROR) . "\n";
