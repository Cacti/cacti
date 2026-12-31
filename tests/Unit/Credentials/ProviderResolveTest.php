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
use Cacti\Credentials\Providers\DocumentProvider;

require_once dirname(__DIR__, 2) . '/Helpers/CredentialsTestStore.php';

class CredentialsInMemoryProvider extends AbstractProvider {
	public int $resolveCalls = 0;

	/** When set, each lookup first fails to connect, as an unreachable store would. */
	public bool $unreachable = false;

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

		if ($this->unreachable) {
			[, , $error] = $this->http(['timeout' => '1'], 'GET', 'http://127.0.0.1:1/');

			return [false, null, $error];
		}

		return $this->resolveReturn;
	}
}

/** An in-memory two-step driver: documents by locator, selected by '#key'. */
class CredentialsInMemoryDocuments extends DocumentProvider {
	public int $fetches = 0;

	public bool $unreachable = false;

	/** @var array<string, array{0: bool, 1: ?string, 2: string}> */
	public array $documents = [];

	public function type() : string {
		return 'fakedocs';
	}

	public function label() : string {
		return 'Fake Documents';
	}

	public function description() : string {
		return '';
	}

	public function referenceHint() : string {
		return '';
	}

	public function configFields() : array {
		return [];
	}

	public function test(array $config) : array {
		return [true, 'ok'];
	}

	public function fetchPayload(array $config, string $locator) : array {
		$this->fetches++;

		if ($this->unreachable) {
			[, , $error] = $this->http(['timeout' => '1'], 'GET', 'http://127.0.0.1:1/');

			return [false, null, $error];
		}

		return $this->documents[$locator] ?? [false, null, 'no such document'];
	}
}

/**
 * Run $callback with cacti_log() writing to a scratch log, and return the log.
 */
function credentials_test_capture_log(callable $callback) : string {
	global $config;

	$file  = dirname(__DIR__, 3) . '/log/credentials-unit-' . getmypid() . '.log';
	$saved = $config[OPTIONS_CLI];

	$config[OPTIONS_CLI]['path_cactilog']          = $file;
	$config[OPTIONS_CLI]['log_destination']        = 1;
	$config[OPTIONS_CLI]['selective_debug']        = '';
	$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
	$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;

	try {
		$callback();

		return is_file($file) ? (string) file_get_contents($file) : '';
	} finally {
		$config[OPTIONS_CLI] = $saved;

		if (is_file($file)) {
			unlink($file);
		}
	}
}

function credentials_test_use_documents(CredentialsInMemoryDocuments $driver) : CredentialsInMemoryDocuments {
	$GLOBALS['__credentials_test_drivers'] = [$driver];
	unset($GLOBALS['__credentials_provider_registry']);

	return $driver;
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

it('logs a setting that cannot be decrypted, without the secret, and fails the provider', function () {
	global $config;

	$driver = credentials_test_use_driver(new CredentialsInMemoryProvider());
	$stored = credentials_encrypt('super-token');

	credentials_test_add_provider($this->store, ['id' => 50, 'properties' => json_encode(['token' => $stored])]);

	// the encryption key changed after the setting was saved
	$config[OPTIONS_CLI]['secret_encryption_key'] = base64_encode(str_repeat('w', 32));

	$log = credentials_test_capture_log(function () use (&$provider, &$resolved, &$tested) {
		$provider = credentials_provider_get(50);
		$resolved = credentials_provider_resolve_reference(50, 'ref');
		$tested   = credentials_provider_test(50);
	});

	$message = 'The Token setting of this provider could not be decrypted. The Cacti secret encryption key may have changed; enter the setting again.';

	expect($provider['config']['token'])->toBe('')
		->and($provider['config_error'])->toBe($message)
		->and($resolved)->toBeFalse()
		->and($tested)->toBe([false, $message])
		->and($driver->resolveCalls)->toBe(0)
		->and($log)->toContain("CREDENTIALS - could not decrypt the 'token' setting of secret provider 'Fake'. The secret encryption key may have changed")
		->and($log)->toContain("provider 'Fake' cannot resolve secrets: " . $message)
		->and($log)->not->toContain($stored)
		->and($log)->not->toContain('super-token')
		->and($GLOBALS['__credentials_resolve_cache']['providers'])->toHaveKey(50);
});

it('logs a local credential secret that cannot be decrypted', function () {
	credentials_test_insert($this->store, 'credentials', [
		'id'         => 6,
		'name'       => 'Router',
		'type'       => 'userpass',
		'properties' => json_encode(['username' => 'bob', 'password' => base64_encode(random_bytes(48))]),
	]);

	$log = credentials_test_capture_log(function () use (&$credential) {
		$credential = credentials_get(6);
	});

	expect($credential['fields']['password'])->toBeFalse()
		->and($log)->toContain("could not decrypt the 'password' field of credential 'Router'");
});

it('remembers a failed lookup for a short time instead of for the life of the process', function () {
	$driver                = credentials_test_use_driver(new CredentialsInMemoryProvider());
	$driver->resolveReturn = [false, null, 'not found'];
	credentials_test_add_provider($this->store, ['id' => 12]);

	expect(credentials_provider_resolve_reference(12, 'ref'))->toBeFalse()
		->and(credentials_provider_resolve_reference(12, 'ref'))->toBeFalse()
		->and($driver->resolveCalls)->toBe(1)
		->and($GLOBALS['__credentials_resolve_cache']['failures']['12|ref'])->toBeGreaterThan(time() + CREDENTIALS_PROVIDER_FAILURE_TTL - 5)
		->and($GLOBALS['__credentials_resolve_cache']['providers'])->toBe([]);

	// once the failure expires the reference is looked up again, and recovers
	$GLOBALS['__credentials_resolve_cache']['failures']['12|ref'] = time() - 1;
	$driver->resolveReturn                                       = [true, 'back', ''];

	expect(credentials_provider_resolve_reference(12, 'ref'))->toBe('back')
		->and($driver->resolveCalls)->toBe(2)
		->and($GLOBALS['__credentials_resolve_cache']['failures'])->toBe([]);
});

it('fails every reference of an unreachable provider after one attempt', function () {
	$driver              = credentials_test_use_driver(new CredentialsInMemoryProvider());
	$driver->unreachable = true;
	credentials_test_add_provider($this->store, ['id' => 14]);

	// a process that never flushed starts from an empty cache
	unset($GLOBALS['__credentials_resolve_cache']);

	expect(credentials_provider_resolve_reference(14, 'a'))->toBeFalse()
		->and(credentials_provider_resolve_reference(14, 'b'))->toBeFalse()
		->and($driver->resolveCalls)->toBe(1)
		->and($GLOBALS['__credentials_resolve_cache']['providers'])->toHaveKey(14);

	credentials_provider_flush_cache();

	expect(credentials_provider_resolve_reference(14, 'b'))->toBeFalse()
		->and($driver->resolveCalls)->toBe(2);

	// a missing provider is remembered the same way
	expect(credentials_provider_resolve_reference(900, 'ref'))->toBeFalse()
		->and($GLOBALS['__credentials_resolve_cache']['providers'])->toHaveKey(900);
});

it('fetches a secret document once for every field that names it', function () {
	$driver                  = credentials_test_use_documents(new CredentialsInMemoryDocuments());
	$driver->documents['db'] = [true, '{"user":"svc","pass":"s3cret"}', ''];
	credentials_test_add_provider($this->store, ['id' => 40, 'type' => 'fakedocs']);

	expect(credentials_provider_resolve_reference(40, 'db#user'))->toBe('svc')
		->and(credentials_provider_resolve_reference(40, 'db#pass'))->toBe('s3cret')
		->and(credentials_provider_resolve_reference(40, 'db#user'))->toBe('svc')
		->and($driver->fetches)->toBe(1)
		->and(credentials_provider_resolve_reference(40, 'db#missing'))->toBeFalse()
		->and(credentials_provider_resolve_reference(40, 'db#missing'))->toBeFalse()
		->and($driver->fetches)->toBe(1)
		->and($GLOBALS['__credentials_resolve_cache']['failures'])->toHaveKey('40|db#missing');

	// a document that cannot be fetched fails each of its fields without a new request
	expect(credentials_provider_resolve_reference(40, 'gone#a'))->toBeFalse()
		->and(credentials_provider_resolve_reference(40, 'gone#b'))->toBeFalse()
		->and($driver->fetches)->toBe(2)
		->and($GLOBALS['__credentials_resolve_cache']['fetch_failures'])->toHaveKey('40|gone');

	credentials_provider_flush_cache();

	expect(credentials_provider_resolve_reference(40, 'db#pass'))->toBe('s3cret')
		->and($driver->fetches)->toBe(3);
});

it('stops fetching documents from an unreachable provider', function () {
	$driver              = credentials_test_use_documents(new CredentialsInMemoryDocuments());
	$driver->unreachable = true;
	credentials_test_add_provider($this->store, ['id' => 41, 'type' => 'fakedocs']);

	expect(credentials_provider_resolve_reference(41, 'x#a'))->toBeFalse()
		->and(credentials_provider_resolve_reference(41, 'y#a'))->toBeFalse()
		->and($driver->fetches)->toBe(1)
		->and($GLOBALS['__credentials_resolve_cache']['providers'])->toHaveKey(41)
		->and($GLOBALS['__credentials_resolve_cache']['fetch_failures'])->toBe([]);
});