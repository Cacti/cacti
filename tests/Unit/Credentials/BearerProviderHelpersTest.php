<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

use Cacti\Credentials\Providers\AzureKeyVaultProvider;
use Cacti\Credentials\Providers\VaultProvider;

/*
 * The Azure and Google Cloud drivers share their fetch preamble and bearer
 * probe/read steps in AbstractProvider; the driver paths themselves are covered
 * in ProviderRequestPathsTest.
 */

require_once dirname(__DIR__, 3) . '/lib/credentials.php';
require_once dirname(__DIR__, 3) . '/lib/credential_providers.php';

class CredentialsBearerHelpersAzure extends AzureKeyVaultProvider {
	public function prepare(array $config, string $locator, callable $get_token): array {
		return $this->prepareFetch($config, $locator, 'a name is required', $get_token);
	}
}

it('stops prepareFetch() before asking for a token when the locator or configuration is unusable', function () {
	$azure  = new CredentialsBearerHelpersAzure();
	$called = 0;
	$token  = function () use (&$called) {
		$called++;

		return ['t', ''];
	};

	expect($azure->prepare(['vault_url' => 'https://v.vault.azure.net'], '', $token))->toBe([null, 'a name is required'])
		->and($azure->prepare(['vault_url' => 'https://v.vault.azure.net'], 'a/../b', $token)[0])->toBeNull()
		->and($azure->prepare(['vault_url' => 'http://v.vault.azure.net'], 'name', $token)[0])->toBeNull()
		->and($called)->toBe(0);
});

it('returns the token from prepareFetch() or the token error', function () {
	$azure  = new CredentialsBearerHelpersAzure();
	$config = ['vault_url' => 'https://v.vault.azure.net'];

	expect($azure->prepare($config, 'name', fn () => [null, 'no token']))->toBe([null, 'no token'])
		->and($azure->prepare($config, 'name', fn () => ['t', '']))->toBe(['t', null]);
});

it('names only the HTTP status when a driver does not override bearerError()', function () {
	$method = new ReflectionMethod(VaultProvider::class, 'bearerError');

	expect($method->invoke(new VaultProvider(), 503, 'body'))->toBe('HTTP 503');
});
