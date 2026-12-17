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
 * Feature: Password reset request throttling
 *
 * Requests go through the unchanged password reset page, one PHP process
 * per request, with the counts in the MariaDB test database and the
 * default settings.
 */

use Cacti\Tests\Helpers\RateLimiter\TestDatabase;

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__, 2) . '/Helpers/RateLimiter/TestDatabase.php';

beforeEach(function () {
	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (!TestDatabase::configured()) {
		return;
	}

	TestDatabase::createTable(TestDatabase::connect());
})->skip(fn () => !TestDatabase::configured(), 'Set CACTI_RATELIMIT_DB_HOST to run the rate limiter scenarios.');

it('answers a flood of reset requests for one account identically but stops looking the account up', function () {
	// Given ten reset requests for alice from 192.0.2.30
	for ($request = 1; $request <= 10; $request++) {
		expect(cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/LoginThrottleProbe.php', ['reset-allowed', '192.0.2.30', '', 'database'])['lookups'])->toBe(1);
	}

	// When an eleventh request arrives from the same address
	$throttled = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/LoginThrottleProbe.php', ['reset-throttled', '192.0.2.30', '', 'database']);

	// Then the reply is the usual one, but no account lookup or mail happens
	expect($throttled['message'])->toContain('Reset password token was sent. Check your mailbox')
		->and($throttled['lookups'])->toBe(0)
		->and($throttled['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.30" reason="rate_limited"');
});
