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
 * Resolving a reference and testing a provider each look the driver up twice:
 * once to read the provider configuration and once to use it.  A driver that
 * is no longer registered by the second lookup must fail closed, never reach
 * the store and never be cached as a value.
 */

use Cacti\Credentials\Providers\AbstractProvider;

require_once dirname(__DIR__, 2) . '/Helpers/CredentialsTestStore.php';

class CredentialsVanishingProvider extends AbstractProvider {
	public int $calls = 0;

	public function type() : string {
		return 'vanishing';
	}

	public function label() : string {
		return 'Vanishing';
	}

	public function description() : string {
		return '';
	}

	public function referenceHint() : string {
		return '';
	}

	// Reading the configuration unregisters the driver, as a registry rebuilt
	// between the two lookups would.
	public function configFields() : array {
		unset($GLOBALS['__credentials_provider_registry']['vanishing']);

		return [];
	}

	public function test(array $config) : array {
		$this->calls++;

		return [true, 'reached'];
	}

	public function resolve(array $config, string $reference) : array {
		$this->calls++;

		return [true, 'reached', ''];
	}
}

beforeEach(function () {
	$this->store  = credentials_test_open_store();
	$this->driver = new CredentialsVanishingProvider();

	$GLOBALS['__credentials_test_drivers'] = [$this->driver];
	unset($GLOBALS['__credentials_provider_registry']);

	credentials_test_insert($this->store, 'credential_providers', ['id' => 1, 'name' => 'Gone', 'type' => 'vanishing', 'enabled' => 'on']);
});

afterEach(function () {
	credentials_test_close_store();
});

it('fails a reference whose driver is unregistered during the lookup', function () {
	expect(credentials_provider_resolve_reference(1, 'ref'))->toBeFalse()
		->and($this->driver->calls)->toBe(0)
		->and($GLOBALS['__credentials_resolve_cache']['values'])->toBe([])
		->and($GLOBALS['__credentials_resolve_cache']['providers'])->toHaveKey(1);
});

it('fails a self-test whose driver is unregistered during the lookup', function () {
	expect(credentials_provider_test(1))->toBe([false, 'The provider could not be found or its type is unknown.'])
		->and($this->driver->calls)->toBe(0);
});
