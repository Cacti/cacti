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

/*
 * The provider orchestration in lib/credential_providers.php and the
 * provider-aware branch of credentials_get(): configuration decryption, option
 * building, resolution, missing and disabled providers, driver failures and
 * the per-cycle cache.  An in-memory driver stands in for the network.
 */

use Cacti\Credentials\Providers\AbstractProvider;

require_once dirname(__DIR__, 2) . '/Helpers/CredentialsTestStore.php';

class CredentialsInMemoryProvider extends AbstractProvider {
	public int $resolveCalls = 0;

	/** @var array{0: bool, 1: ?string, 2: string} */
	public array $resolveReturn = [true, 'resolved-secret', ''];

	/** @var array{0: bool, 1: string} */
	public array $testReturn = [true, 'ok'];

	public function type() : string {
		return 'faketest';
	}

	public function label() : string {
		return 'Fake Store';
	}

	public function description() : string {
		return 'In-memory driver for tests.';
	}

	public function referenceHint() : string {
		return 'A fake reference.';
	}

	public function configFields() : array {
		return [
			'endpoint' => ['friendly_name' => 'Endpoint', 'method' => 'textbox', 'description' => 'd'],
			'region'   => ['friendly_name' => 'Region', 'method' => 'textbox', 'description' => 'd', 'default' => 'us'],
			'token'    => ['friendly_name' => 'Token', 'method' => 'textbox_password', 'description' => 'd', 'secret' => true],
			'token2'   => ['friendly_name' => 'Token 2', 'method' => 'textbox_password', 'description' => 'd', 'secret' => true],
		];
	}

	public function test(array $config) : array {
		return $this->testReturn;
	}

	public function resolve(array $config, string $reference) : array {
		$this->resolveCalls++;

		return $this->resolveReturn;
	}
}

function credentials_test_use_driver(CredentialsInMemoryProvider $driver) : CredentialsInMemoryProvider {
	$GLOBALS['__credentials_test_drivers'] = [$driver];
	unset($GLOBALS['__credentials_provider_registry']);

	return $driver;
}

/**
 * @param array<string, mixed> $overrides
 */
function credentials_test_add_provider(FakeMySQLPDO $store, array $overrides = []) : void {
	credentials_test_insert($store, 'credential_providers', array_merge([
		'id'      => 1,
		'name'    => 'Fake',
		'type'    => 'faketest',
		'enabled' => 'on',
	], $overrides));
}

beforeEach(function () {
	$this->store = credentials_test_open_store();
});

afterEach(function () {
	credentials_test_close_store();
});

it('decodes provider properties and tolerates empty or non-object JSON', function () {
	expect(credentials_provider_properties([]))->toBe([])
		->and(credentials_provider_properties(['properties' => '']))->toBe([])
		->and(credentials_provider_properties(['properties' => '"scalar"']))->toBe([])
		->and(credentials_provider_properties(['properties' => json_encode(['a' => 1])]))->toBe(['a' => 1]);
});

it('returns false for a missing provider or one of an unknown type', function () {
	credentials_test_add_provider($this->store, ['type' => 'bogus']);

	expect(credentials_provider_get(404))->toBeFalse()
		->and(credentials_provider_get(1))->toBeFalse();
});

it('decrypts secret config fields and applies non-secret defaults', function () {
	credentials_test_use_driver(new CredentialsInMemoryProvider());
	credentials_test_add_provider($this->store, [
		'properties' => json_encode(['endpoint' => 'https://x', 'token' => credentials_encrypt('super-token')]),
	]);

	$provider = credentials_provider_get(1);

	expect($provider)->toBeArray()
		->and($provider['type'])->toBe('faketest')
		->and($provider['config']['endpoint'])->toBe('https://x')
		->and($provider['config']['region'])->toBe('us')
		->and($provider['config']['token'])->toBe('super-token')
		->and($provider['config']['token2'])->toBe('');
});

it('builds provider options with the local default, labels and a disabled marker', function () {
	credentials_test_use_driver(new CredentialsInMemoryProvider());
	credentials_test_add_provider($this->store, ['id' => 1, 'name' => 'Prod']);
	credentials_test_add_provider($this->store, ['id' => 2, 'name' => 'Legacy', 'type' => 'unknowntype', 'enabled' => '']);
	credentials_test_add_provider($this->store, ['id' => 3, 'name' => 'Hidden', 'enabled' => '']);

	$options = credentials_provider_options(2);

	expect($options)->toHaveCount(3)
		->and($options[0])->toContain('Local')
		->and($options[1])->toContain('Prod')->toContain('Fake Store')
		->and($options[2])->toContain('Legacy')->toContain('(disabled)');
});

it('fails closed when resolving against a missing or disabled provider', function () {
	credentials_test_use_driver(new CredentialsInMemoryProvider());
	credentials_test_add_provider($this->store, ['id' => 10, 'enabled' => '']);

	expect(credentials_provider_resolve_reference(900, 'ref'))->toBeFalse()
		->and(credentials_provider_resolve_reference(10, 'ref'))->toBeFalse();
});

it('fails closed when the driver cannot resolve a reference', function () {
	$driver                = credentials_test_use_driver(new CredentialsInMemoryProvider());
	$driver->resolveReturn = [false, null, 'boom'];
	credentials_test_add_provider($this->store, ['id' => 12]);

	expect(credentials_provider_resolve_reference(12, 'ref'))->toBeFalse();
});

it('caches a resolved reference until the cache is flushed for a new polling cycle', function () {
	$driver                = credentials_test_use_driver(new CredentialsInMemoryProvider());
	$driver->resolveReturn = [true, 'v1', ''];
	credentials_test_add_provider($this->store, ['id' => 13]);

	expect(credentials_provider_resolve_reference(13, 'ref'))->toBe('v1')
		->and(credentials_provider_resolve_reference(13, 'ref'))->toBe('v1')
		->and($driver->resolveCalls)->toBe(1);

	credentials_provider_flush_cache();

	expect(credentials_provider_resolve_reference(13, 'ref'))->toBe('v1')
		->and($driver->resolveCalls)->toBe(2);
});

it('runs a provider self-test and reports a missing provider', function () {
	$driver             = credentials_test_use_driver(new CredentialsInMemoryProvider());
	$driver->testReturn = [true, 'Great'];
	credentials_test_add_provider($this->store, ['id' => 20]);

	expect(credentials_provider_test(20))->toBe([true, 'Great'])
		->and(credentials_provider_test(999)[0])->toBeFalse();
});

it('resolves provider-backed secret fields through credentials_get', function () {
	$driver                = credentials_test_use_driver(new CredentialsInMemoryProvider());
	$driver->resolveReturn = [true, 'resolved-pw', ''];
	credentials_test_add_provider($this->store, ['id' => 30]);

	credentials_test_insert($this->store, 'credentials', [
		'id'          => 5,
		'name'        => 'C',
		'type'        => 'userpass',
		'provider_id' => 30,
		'properties'  => json_encode(['username' => 'bob', 'password' => 'kv/app#pw']),
	]);

	$credential = credentials_get(5);

	expect($credential['provider_id'])->toBe(30)
		->and($credential['fields']['username'])->toBe('bob')
		->and($credential['fields']['password'])->toBe('resolved-pw');
});
