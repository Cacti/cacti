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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeEach(function () {
	$this->result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/LoginThrottleFunctionsProbe.php');
});

test('throttling counts IPv4 addresses singly and IPv6 addresses per /64 network', function () {
	expect($this->result['addresses'])->toBe([
		'192.0.2.1'            => '192.0.2.1',
		'::ffff:192.0.2.1'     => '192.0.2.1',
		'2001:db8:1:2:3:4:5:6' => '2001:db8:1:2::/64',
		'2001:db8:1:2::9'      => '2001:db8:1:2::/64',
		'2001:db8:1:3::9'      => '2001:db8:1:3::/64',
		'::1'                  => '::/64',
		'not-an-address'       => 'not-an-address',
		''                     => '',
	]);
});

test('throttling uses the shared database connection and does nothing without one', function () {
	expect($this->result['storage_without_connection'])->toBeNull()
		->and($this->result['attempt_without_storage'])->toBeNull()
		->and($this->result['purge_without_storage'])->toBe(0)
		->and($this->result['storage_with_connection'])->toBe('Cacti\RateLimiter\DatabaseStorage');
});

test('throttling fails open and logs the problem once per request when its table cannot be used', function () {
	expect($this->result['attempt_when_unavailable'])->toBeNull()
		->and($this->result['purge_when_unavailable'])->toBe(0)
		->and($this->result['unavailable_log'])->toHaveCount(2)
		->and($this->result['unavailable_log'][0])->toStartWith('AUTH ERROR: Sign-in throttling is unavailable, the attempt was not counted: Limiter storage failed:')
		->and($this->result['unavailable_log'][1])->toStartWith('MAINT WARNING: Expired sign-in throttling counts were not removed: ')
		->and($this->result['attempt_when_broken'])->toBeNull()
		->and($this->result['broken_log'])->toBe([]);
});

test('a limit of zero disables that count', function () {
	expect($this->result['attempt_when_disabled'])->toBeNull()
		->and($this->result['limiters_when_disabled'])->toBe(['address' => true, 'account' => true]);
});

test('account names are compared without case, accents or surrounding spaces, per address and per kind of attempt', function () {
	expect($this->result['first_attempt'])->toBeNull()
		->and($this->result['second_attempt_retry'])->toBe(1200)
		->and($this->result['throttled_log'])->toBe([
			"AUTH LOGIN FAILED: Too many login attempts from IP address '198.51.100.4' for user 'ÁLICE', throttled for 1200 seconds.",
			'AUTH AUTH FAILURE user="ÁLICE" realm="local" ip="198.51.100.4" reason="rate_limited"',
		])
		->and($this->result['other_address'])->toBeNull()
		->and($this->result['other_action'])->toBeNull();
});

test('clearing forgets the account count but an address-only limit still applies', function () {
	expect($this->result['after_clear'])->toBeNull()
		->and($this->result['address_only_first'])->toBeNull()
		->and($this->result['address_only_second'])->toBe(1);
});

test('retries an account count refuses do not use up the shared address count', function () {
	// five tries for dave, four refused by his account count, leave the address count at one of three
	expect($this->result['shared_address'])->toBe(['other account' => null, 'retried name' => true]);
});

test('the 1.3.0 upgrade creates the counts table once', function () {
	expect($this->result['upgrade_sql'])->toHaveCount(1)
		->and($this->result['upgrade_sql'][0])->toStartWith('CREATE TABLE IF NOT EXISTS rate_limiter_state (');
});

test('poller maintenance purges expired counts', function () {
	expect($this->result['purge'])->toBe(1)
		->and($this->result['maintenance'])->toBe('ran');
});

test('an attempt that meets a busy throttling record is refused, not let through', function () {
	expect($this->result['attempt_when_busy'])->toBe([false, 2])
		->and($this->result['busy_log'])->toBe([
			"AUTH LOGIN FAILED: Busy record for login attempts from IP address '198.51.100.4' for user 'alice', throttled for 2 seconds.",
			'AUTH AUTH FAILURE user="alice" realm="local" ip="198.51.100.4" reason="rate_limited"',
		]);
});

test('an account name cannot forge the address in throttling log lines', function () {
	$filter = (string) file_get_contents(dirname(__DIR__, 4) . '/misc/fail2ban/cacti.conf');

	expect(preg_match('/^failregex\s*=\s*(.+)$/m', $filter, $rule))->toBe(1);

	$regex                = '/' . str_replace('<HOST>', '(?P<host>[0-9]{1,3}(?:\.[0-9]{1,3}){3}|[0-9A-Fa-f:]+)', trim($rule[1])) . '/';
	[$human, $structured] = $this->result['forged_log'];

	expect($human)->toStartWith("AUTH LOGIN FAILED: Too many login attempts from IP address '198.51.100.4' for user 'x from IP address 203.0.113.66   ip=203.0.113.66 reason=bad_password")
		->and(substr_count($human, "'"))->toBe(4)
		->and($structured)->not->toContain('\\')
		->and(preg_match($regex, '2026-12-05 10:00:00 - ' . substr($structured, 5), $match))->toBe(1)
		->and($match['host'])->toBe('198.51.100.4')
		->and(preg_match('/user="([^"]*)"/', $structured, $user))->toBe(1)
		->and(mb_strlen($user[1]))->toBe(100);
});

test('account names with surrounding whitespace or control characters are not accepted', function () {
	expect($this->result['well_formed'])->toBe(['alice' => true, 'inner space' => true, 'leading' => false, 'trailing' => false, 'nbsp' => false, 'tab' => false, 'invalid utf-8' => false]);
});

test('each realm counts the spellings, accents and case its backend resolves to one account together', function () {
	expect($this->result['identities'])->toBe([
		'directory' => ['dtjohn smith'],
		'domain'    => 'dteve',
		'local'     => 'tadmin',
		'record'    => 'id:7',
	]);
});

test('second factor counts follow the account record, so two accounts with one name stay apart', function () {
	expect($this->result['second_factor'])->toBe(['same record' => true, 'other record' => false]);
});

test('each attempt is charged to its resolved account before the credential check, and refused once the count is full', function () {
	expect($this->result['resolved'])->toBe([
		'first charge'          => ['refused' => false, 'id' => 7],
		'second charge'         => ['refused' => false, 'id' => 7],
		'full'                  => ['refused' => true, 'id' => 7],
		'other account'         => ['refused' => false, 'id' => 8],
		'unknown name'          => ['refused' => false, 'id' => null],
		'busy'                  => ['refused' => true, 'id' => 7],
		'broken'                => ['refused' => false, 'id' => null],
		'after clear'           => ['refused' => false, 'id' => 7],
		'disabled'              => ['refused' => false, 'id' => null],
	])->and($this->result['resolved_log'])->toContain("AUTH LOGIN FAILED: Too many failed login attempts from IP address '198.51.100.4' for user 'alice', refused before the credential check.");
});

test('every dropdown value maps to the realm the sign-in actually uses', function () {
	expect($this->result['realms'])->toBe([0, 0, 0, 0, 0, null, null, null, 1001, null, 1001]);
});
