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
 * A secret store that answers 200 with a value of the wrong JSON type must
 * fail the resolve.  Casting it instead produced the literal credential
 * 'Array', or bytes decoded from a number, and reported success.
 */

use Cacti\Credentials\Providers\AzureKeyVaultProvider;
use Cacti\Credentials\Providers\GcpSecretManagerProvider;

require_once dirname(__DIR__, 3) . '/lib/credentials.php';

class CredentialsQueuedAzureProvider extends AzureKeyVaultProvider {
	/** @var list<array{0: int, 1: string, 2: string}> */
	public array $responses = [];

	protected function http(array $config, string $method, string $url, array $headers = [], ?string $body = null) : array {
		return array_shift($this->responses) ?? [500, '', 'no response queued'];
	}
}

class CredentialsQueuedGcpProvider extends GcpSecretManagerProvider {
	/** @var list<array{0: int, 1: string, 2: string}> */
	public array $responses = [];

	protected function http(array $config, string $method, string $url, array $headers = [], ?string $body = null) : array {
		return array_shift($this->responses) ?? [500, '', 'no response queued'];
	}
}

function credentials_test_azure(string $token, string $secret) : array {
	$azure            = new CredentialsQueuedAzureProvider();
	$azure->responses = [[200, $token, ''], [200, $secret, '']];

	return $azure->resolve([
		'vault_url'     => 'https://example.vault.azure.net',
		'tenant_id'     => 'tenant',
		'client_id'     => 'client',
		'client_secret' => 'secret',
	], 'snmp');
}

function credentials_test_gcp(string $token, string $secret) : array {
	$gcp            = new CredentialsQueuedGcpProvider();
	$gcp->responses = [[200, $token, ''], [200, $secret, '']];

	return $gcp->resolve(['project_id' => 'demo', 'use_instance_sa' => 'on'], 'snmp');
}

it('resolves a well-formed Azure secret and fails a malformed one', function () {
	$token = json_encode(['access_token' => 't0ken']);

	expect(credentials_test_azure($token, json_encode(['value' => 'public'])))->toBe([true, 'public', '']);

	foreach ([['value' => ['password' => 'secret']], ['value' => 1234], ['value' => true]] as $secret) {
		[$ok, $value] = credentials_test_azure($token, json_encode($secret));

		expect($ok)->toBeFalse()
			->and($value)->toBeNull();
	}

	[$ok] = credentials_test_azure(json_encode(['access_token' => ['t']]), json_encode(['value' => 'public']));

	expect($ok)->toBeFalse();
});

it('resolves a well-formed Secret Manager payload and fails a malformed one', function () {
	$token = json_encode(['access_token' => 't0ken']);

	expect(credentials_test_gcp($token, json_encode(['payload' => ['data' => base64_encode('public')]])))->toBe([true, 'public', '']);

	foreach ([['payload' => ['data' => 1234]], ['payload' => ['data' => ['x']]]] as $secret) {
		[$ok, $value] = credentials_test_gcp($token, json_encode($secret));

		expect($ok)->toBeFalse()
			->and($value)->toBeNull();
	}

	[$ok] = credentials_test_gcp(json_encode(['access_token' => 42]), json_encode(['payload' => ['data' => base64_encode('public')]]));

	expect($ok)->toBeFalse();
});
