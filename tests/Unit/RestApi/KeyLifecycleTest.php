<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

beforeEach(function (): void {
	rest_api_test_reset();
});

/**
 * Stub answers for the queries key authentication runs.
 *
 * @param array<string,mixed> $key  Key row.
 * @param array<string,mixed> $user User row.
 *
 * @return void
 */
function key_lifecycle_db(array $key, array $user) : void {
	$GLOBALS['rest_api_test_db']['row'] = function (string $sql) use ($key, $user): array {
		return str_contains($sql, 'FROM user_auth') ? $user : $key;
	};

	$GLOBALS['rest_api_test_db']['cell'] = function (string $sql): string {
		return str_contains($sql, 'plugin_realms') ? '7' : '';
	};
}

/**
 * The INSERT of the new key: its allowed networks, the expiry clause and its parameters.
 *
 * @return array{cidrs:string,sql:string,params:array<int,mixed>}
 */
function key_lifecycle_insert() : array {
	foreach ($GLOBALS['rest_api_test_sql'] as [$sql, $params]) {
		if (str_contains($sql, 'INSERT INTO rest_api_keys')) {
			return ['cidrs' => $params[5], 'sql' => $sql, 'params' => $params];
		}
	}

	throw new RuntimeException('no key was inserted');
}

describe('key authentication', function () {
	it('accepts a valid key of an enabled user with API access', function () {
		$new   = rest_api_key_generate();
		$key   = ['id' => 5, 'user_id' => 3, 'secret_hash' => rest_api_key_hash($new['secret']), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];
		$user  = ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => ''];

		key_lifecycle_db($key, $user);

		$result = rest_api_key_authenticate($new['token'], '192.0.2.1');

		expect($result)->toBeArray();
		expect($result['user']['username'])->toBe('api');
	});

	it('refuses a wrong secret, a disabled user and a blocked address', function () {
		$new  = rest_api_key_generate();
		$key  = ['id' => 5, 'user_id' => 3, 'secret_hash' => rest_api_key_hash($new['secret']), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		key_lifecycle_db(['secret_hash' => str_repeat('0', 64)] + $key, ['id' => 3, 'enabled' => 'on', 'locked' => '']);
		expect(rest_api_key_authenticate($new['token'], '192.0.2.1'))->toBe('invalid');

		key_lifecycle_db($key, ['id' => 3, 'enabled' => '', 'locked' => '']);
		expect(rest_api_key_authenticate($new['token'], '192.0.2.1'))->toBe('user_disabled');

		key_lifecycle_db(['allowed_cidrs' => '10.0.0.0/8'] + $key, ['id' => 3, 'enabled' => 'on', 'locked' => '']);
		expect(rest_api_key_authenticate($new['token'], '192.0.2.1'))->toBe('cidr');
	});

	it('refuses a key while the account that owns it is locked', function () {
		$new = rest_api_key_generate();
		$key = ['id' => 5, 'user_id' => 3, 'secret_hash' => rest_api_key_hash($new['secret']), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		key_lifecycle_db($key, ['id' => 3, 'enabled' => 'on', 'locked' => 'on', 'failed_attempts' => '0', 'lastfail' => '0']);
		expect(rest_api_key_authenticate($new['token'], '192.0.2.1'))->toBe('user_disabled');

		key_lifecycle_db($key, ['id' => 3, 'enabled' => 'on', 'locked' => '']);
		expect(rest_api_key_authenticate($new['token'], '192.0.2.1'))->toBeArray();

		$selects = array_filter(array_column($GLOBALS['rest_api_test_sql'], 0), fn (string $sql): bool => str_contains($sql, 'FROM user_auth'));
		expect(implode("\n", $selects))->toContain('locked');
	});

	it('accepts the owner of a key again once a lock from failed sign-ins has expired', function (array $account, array $settings, bool $accepted) {
		$new = rest_api_key_generate();
		$key = ['id' => 5, 'user_id' => 3, 'secret_hash' => rest_api_key_hash($new['secret']), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		// seconds since the last failed sign-in, or null when none is on record
		$account['lastfail'] = $account['lastfail'] === null ? 0 : time() - $account['lastfail'];

		$GLOBALS['rest_api_test_settings'] = $settings + ['secpass_lockfailed' => '3', 'secpass_unlocktime' => '10'];
		key_lifecycle_db($key, $account + ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => 'on', 'failed_attempts' => '3']);

		$result = rest_api_key_authenticate($new['token'], '192.0.2.1');

		expect(is_array($result) ? 'accepted' : $result)->toBe($accepted ? 'accepted' : 'user_disabled');

		// the account itself stays as it is: only a sign-in or an administrator unlocks it
		expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->not->toContain('UPDATE');
	})->with([
		'unlock time passed'                      => [['lastfail' => 660], [], true],
		'unlock time not reached'                 => [['lastfail' => 540], [], false],
		'last failure in the future'              => [['lastfail' => -86400], [], false],
		'unlock time above one day, day passed'   => [['lastfail' => 86460], ['secpass_unlocktime' => '99999'], true],
		'unlock time above one day, not passed'   => [['lastfail' => 86340], ['secpass_unlocktime' => '99999'], false],
		'automatic unlock disabled'               => [['lastfail' => 660], ['secpass_unlocktime' => '0'], false],
		'account locking disabled'                => [['lastfail' => 660, 'failed_attempts' => '0'], ['secpass_lockfailed' => '0'], false],
		'settings missing'                        => [['lastfail' => 660, 'failed_attempts' => '0'], ['secpass_lockfailed' => '', 'secpass_unlocktime' => ''], false],
		'administrator, no failure'               => [['lastfail' => null, 'failed_attempts' => '0'], [], false],
		'administrator, count reached, no time'   => [['lastfail' => null], [], false],
		'administrator, after a few failures'     => [['lastfail' => 660, 'failed_attempts' => '2'], [], false],
		'more failures than the limit'            => [['lastfail' => 660, 'failed_attempts' => '4'], [], true],
		'more failures, unlock time not reached'  => [['lastfail' => 540, 'failed_attempts' => '4'], [], false],
		'more failures than the limit, no time'   => [['lastfail' => null, 'failed_attempts' => '4'], [], false],
		'disabled account'                        => [['lastfail' => 660, 'enabled' => ''], [], false],
	]);

	it('reports a wrong secret, a revoked key or a denied address before it looks at the lock', function (array $change, string $reason) {
		$new = rest_api_key_generate();
		$key = ['id' => 5, 'user_id' => 3, 'secret_hash' => rest_api_key_hash($new['secret']), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		$GLOBALS['rest_api_test_settings'] = ['secpass_lockfailed' => '3', 'secpass_unlocktime' => '10'];
		key_lifecycle_db($change + $key, ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => 'on', 'failed_attempts' => '3', 'lastfail' => time() - 660]);

		expect(rest_api_key_authenticate($new['token'], '192.0.2.1'))->toBe($reason);
		expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->not->toContain('user_auth')->not->toContain('UPDATE');
	})->with([
		'wrong secret'   => [['secret_hash' => str_repeat('0', 64)], 'invalid'],
		'revoked'        => [['revoked' => 'on'], 'revoked'],
		'denied address' => [['allowed_cidrs' => '10.0.0.0/8'], 'cidr'],
	]);

	it('reports an unknown prefix as invalid without revealing it', function () {
		key_lifecycle_db([], []);

		expect(rest_api_key_authenticate(rest_api_key_generate()['token'], '192.0.2.1'))->toBe('invalid');
	});
});

describe('keys created by a key', function () {
	it('gives the new key the networks of the calling key and caps its expiry at that key\'s', function () {
		$ctx = ['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '10.0.0.0/8', 'expires' => '2027-01-01 00:00:00', 'grace_until' => null];

		rest_api_key_create_api(['display_name' => 'child', 'lifetime_days' => 3650], $ctx);

		$insert = key_lifecycle_insert();

		expect($insert['cidrs'])->toBe('10.0.0.0/8');
		expect($insert['sql'])->toContain('LEAST(DATE_ADD(NOW(), INTERVAL ? DAY), CAST(? AS DATETIME))');
		// the administrator maximum (365 days by default) applies first, then the calling key's expiry
		expect(array_slice($insert['params'], -3))->toBe([365, '2027-01-01 00:00:00', 0]);
	});

	it('accepts networks within the calling key\'s and refuses wider ones', function (string $cidrs, ?string $reason) {
		$ctx = ['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '10.0.0.0/8', 'expires' => '2027-01-01 00:00:00', 'grace_until' => null];

		if ($reason === null) {
			rest_api_key_create_api(['display_name' => 'child', 'allowed_cidrs' => $cidrs], $ctx);

			expect(key_lifecycle_insert()['cidrs'])->toBe($cidrs);

			return;
		}

		try {
			rest_api_key_create_api(['display_name' => 'child', 'allowed_cidrs' => $cidrs], $ctx);
		} catch (Rest_Api_Error $e) {
			expect([$e->status, $e->reason, $e->field])->toBe([403, $reason, 'allowedCidrs']);
			expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->not->toContain('INSERT INTO rest_api_keys');

			return;
		}

		throw new RuntimeException('expected CIDR_ESCALATION');
	})->with([
		'narrower'   => ['10.1.0.0/16', null],
		'everywhere' => ['0.0.0.0/0', 'CIDR_ESCALATION'],
		'elsewhere'  => ['192.168.0.0/24', 'CIDR_ESCALATION'],
	]);

	it('ends the new key with the grace period of a renewed calling key', function () {
		$ctx = ['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '', 'expires' => '2027-01-01 00:00:00', 'grace_until' => '2026-12-15 00:00:00'];

		rest_api_key_create_api(['display_name' => 'child'], $ctx);

		$insert = key_lifecycle_insert();

		expect($insert['cidrs'])->toBe('');
		expect($insert['params'][count($insert['params']) - 2])->toBe('2026-12-15 00:00:00');
	});

	it('leaves a key made without a calling key, or by one without limits, as asked', function (array $ctx) {
		rest_api_key_create_api(['display_name' => 'ui', 'allowed_cidrs' => '192.168.0.0/24'], $ctx);

		$insert = key_lifecycle_insert();

		expect($insert['cidrs'])->toBe('192.168.0.0/24');
		expect($insert['sql'])->not->toContain('LEAST(');
	})->with([
		'session'        => [['user_id' => 3]],
		'unlimited key'  => [['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '', 'expires' => null, 'grace_until' => null]],
	]);
});

describe('key renewal', function () {
	it('issues a replacement and keeps the old key for the grace period', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_key_grace_days'] = '7';
		$GLOBALS['rest_api_test_db']['row']                           = ['id' => 9, 'user_id' => 3, 'name' => 'Grafana', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];

		$new = rest_api_key_rotate(9, 3);

		expect($new)->toBeArray();
		expect($new['id'])->toBe(42);
		expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->toContain('SET rotated_to = ?, grace_until');
	});

	it('does not renew a key while its owner holds more than the limit allows', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_key_max_per_user'] = '2';
		$GLOBALS['rest_api_test_db']['row']                             = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];
		$GLOBALS['rest_api_test_db']['cell']                            = '2';

		expect(rest_api_key_rotate(9, 3))->toBeFalse();
	});

	it('revokes the old key at once without a grace period, and keeps it when the renewal fails', function () {
		$GLOBALS['rest_api_test_settings']['rest_api_key_grace_days'] = '0';

		$GLOBALS['rest_api_test_db']['row'] = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];

		$GLOBALS['rest_api_test_insert_id'] = 0;

		try {
			expect(rest_api_key_rotate(9, 3))->toBeFalse();
			expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->not->toContain('SET rotated_to = ?');
		} finally {
			unset($GLOBALS['rest_api_test_insert_id']);
		}

		expect(rest_api_key_rotate(9, 3))->toBeArray();
		expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->toContain('SET rotated_to = ?, revoked = "on"');
	});

	it('does not renew a key while another change to the owner\'s keys holds the lock', function () {
		$GLOBALS['rest_api_test_db']['row']  = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];
		$GLOBALS['rest_api_test_affected']   = 0;

		expect(rest_api_key_rotate(9, 3))->toBeFalse();
	});

	it('does not renew a key that is gone or already renewed', function () {
		expect(rest_api_key_rotate(9, 3))->toBeFalse();

		$GLOBALS['rest_api_test_db']['row'] = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 10];

		expect(rest_api_key_rotate(9, 3))->toBeFalse();
	});
});

describe('expiry reminders', function () {
	it('emails each owner once and marks the key', function () {
		$GLOBALS['rest_api_test_db']['assoc'] = [['id' => 4, 'name' => 'Grafana', 'prefix' => 'abcd1234', 'expires' => '2027-01-01 00:00:00', 'email_address' => 'ops@example.com']];

		rest_api_send_reminders();

		expect($GLOBALS['rest_api_test_mail'])->toBe([['ops@example.com', 'Cacti API key "Grafana" expires on 2027-01-01 00:00:00']]);
		expect(implode("\n", array_column($GLOBALS['rest_api_test_sql'], 0)))->toContain('SET reminded = 1');
	});
});

describe('scopes of a key made through the API', function () {
	it('refuses a scope list it cannot read before anything is stored', function () {
		$GLOBALS['rest_api_test_db']['cell'] = '0';

		try {
			rest_api_key_create_api(['display_name' => 'child', 'scopes' => 'graphs;trees'], ['user_id' => 3]);
		} catch (Rest_Api_Error $e) {
			expect([$e->status, $e->reason, $e->field])->toBe([400, 'INVALID_VALUE', 'scopes']);
			expect(array_filter($GLOBALS['rest_api_test_sql'], fn (array $q): bool => str_contains($q[0], 'INSERT')))->toBe([]);

			return;
		}

		throw new RuntimeException('expected a Rest_Api_Error');
	});
});

describe('key revocation', function () {
	it('revokes a key once and logs it', function () {
		$GLOBALS['rest_api_test_db']['cell'] = '3';

		expect(rest_api_key_revoke(9, 1, str_repeat('x', 300)))->toBeTrue();
		expect($GLOBALS['rest_api_test_sql'])->not->toBeEmpty();
		expect(end($GLOBALS['rest_api_test_sql'])[1])->toBe([1, str_repeat('x', 255), 9]);
		expect($GLOBALS['rest_api_test_log'])->toHaveCount(1);

		$GLOBALS['rest_api_test_db']['cell'] = false;

		expect(rest_api_key_revoke(9, 1))->toBeFalse();
		expect($GLOBALS['rest_api_test_log'])->toHaveCount(1);
	});
});
