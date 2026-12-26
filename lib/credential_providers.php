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
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Cacti\Credentials\Providers\AbstractProvider;
use Cacti\Credentials\Providers\AwsSecretsManagerProvider;
use Cacti\Credentials\Providers\AzureKeyVaultProvider;
use Cacti\Credentials\Providers\ConjurProvider;
use Cacti\Credentials\Providers\CredentialProvider;
use Cacti\Credentials\Providers\DocumentProvider;
use Cacti\Credentials\Providers\GcpSecretManagerProvider;
use Cacti\Credentials\Providers\OpenBaoProvider;
use Cacti\Credentials\Providers\VaultProvider;

/** Seconds a failed lookup, or an unreachable provider, is remembered before it is tried again. */
const CREDENTIALS_PROVIDER_FAILURE_TTL = 60;

/**
 * The secret-store drivers Cacti ships with, keyed by stable type code.
 * Each is a stateless strategy; a provider instance (a credential_providers
 * row) supplies the per-connection configuration at call time. New third-party
 * stores are added by implementing CredentialProvider and registering here -
 * nothing else in the storage or UI layer needs to change.
 *
 * @return array<string,CredentialProvider> The driver registry.
 */
function credentials_provider_registry(): array {
	if (!isset($GLOBALS['__credentials_provider_registry'])) {
		$drivers = [
			new VaultProvider(),
			new OpenBaoProvider(),
			new AwsSecretsManagerProvider(),
			new AzureKeyVaultProvider(),
			new GcpSecretManagerProvider(),
			new ConjurProvider(),
		];

		/* The unit suite may register an in-memory driver through this global so
		 * the resolution/orchestration paths can be exercised without a network.
		 * It is never populated in production. */
		if (isset($GLOBALS['__credentials_test_drivers']) && is_array($GLOBALS['__credentials_test_drivers'])) {
			$drivers = array_merge($drivers, $GLOBALS['__credentials_test_drivers']);
		}

		$registry = [];

		foreach ($drivers as $driver) {
			$registry[$driver->type()] = $driver;
		}

		$GLOBALS['__credentials_provider_registry'] = $registry;
	}

	return $GLOBALS['__credentials_provider_registry'];
}

/**
 * Fetch a single driver by type code.
 *
 * @param string $type The driver type code.
 *
 * @return CredentialProvider|null The driver, or null when the type is unknown.
 */
function credentials_provider_driver(string $type): ?CredentialProvider {
	$registry = credentials_provider_registry();

	return $registry[$type] ?? null;
}

/**
 * The provider type option map (type code => driver label) for the provider
 * edit form's type selector.
 *
 * @return array<string,string>
 */
function credentials_provider_type_options(): array {
	$options = [];

	foreach (credentials_provider_registry() as $type => $driver) {
		$options[$type] = $driver->label();
	}

	return $options;
}

/**
 * The configuration field definitions for a provider type.
 *
 * @param string $type The driver type code.
 *
 * @return array The config field map, or an empty array for an unknown type.
 */
function credentials_provider_config_fields(string $type): array {
	$driver = credentials_provider_driver($type);

	return $driver?->configFields() ?? [];
}

/**
 * Decode the JSON properties blob of a provider row.
 *
 * @param array $provider A credential_providers table row.
 *
 * @return array The decoded property map, or an empty array.
 */
function credentials_provider_properties(array $provider): array {
	if (!isset($provider['properties']) || $provider['properties'] === '') {
		return [];
	}

	$props = json_decode($provider['properties'], true);

	return is_array($props) ? $props : [];
}

/**
 * Fetch a provider instance and return its row together with a decrypted
 * configuration map. Secret config fields (tokens, keys, client secrets) are
 * decrypted with the Cacti core secret functions; non-secret fields pass
 * through unchanged.
 *
 * @param int $id The provider id.
 *
 * @return array|false The provider meta plus a decrypted 'config' map and a
 *                     'config_error' that is '' unless a secret setting could
 *                     not be decrypted, or false when the provider does not
 *                     exist or its type is unknown.
 */
function credentials_provider_get(int $id): array|false {
	$provider = db_fetch_row_prepared('SELECT * FROM credential_providers WHERE id = ?', [$id]);

	if (!is_array($provider) || cacti_sizeof($provider) == 0) {
		return false;
	}

	$driver = credentials_provider_driver($provider['type']);

	if ($driver === null) {
		return false;
	}

	$props  = credentials_provider_properties($provider);
	$fields = $driver->configFields();
	$config = [];
	$error  = '';

	foreach ($fields as $name => $def) {
		$value = $props[$name] ?? $def['default'] ?? '';

		if (!empty($def['secret']) && $value !== '') {
			$decrypted = credentials_decrypt($value, 'the \'' . $name . '\' setting of secret provider \'' . $provider['name'] . '\'');

			if ($decrypted === false) {
				$decrypted = '';
				$error     = __('The %s setting of this provider could not be decrypted. The Cacti secret encryption key may have changed; enter the setting again.', $def['friendly_name'] ?? $name);
			}

			$value = $decrypted;
		}

		$config[$name] = $value;
	}

	return [
		'id'           => (int) $provider['id'],
		'name'         => $provider['name'],
		'description'  => $provider['description'],
		'type'         => $provider['type'],
		'enabled'      => $provider['enabled'],
		'create_date'  => $provider['create_date'],
		'last_updated' => $provider['last_updated'],
		'config'       => $config,
		'config_error' => $error,
	];
}

/**
 * Validate the configuration values of a provider before it is saved: base
 * URLs must be https:// with a valid host and no user name, password, query or
 * fragment, values sent in request headers must hold no control characters,
 * values placed in a URL path must hold no '.' or '..' segment, and the driver
 * may add its own rules (an AWS region code, for example). Only non-empty
 * values present in $config are checked, so an unchanged secret that is not
 * resubmitted is not reported.
 *
 * @param string $type   The driver type code.
 * @param array  $config Field name => plaintext value, as submitted.
 *
 * @return array<string,string> Field name => error message; empty when valid
 *                              or when the driver has no validation rules.
 */
function credentials_provider_validate_config(string $type, array $config): array {
	$driver = credentials_provider_driver($type);

	return $driver instanceof AbstractProvider ? $driver->validateConfig($config) : [];
}

/**
 * Build the Secret Provider option map for the credential edit form: the local
 * encrypted database (id 0) followed by every enabled provider instance,
 * labelled with its driver type for disambiguation.
 *
 * @param int $include_disabled_id A disabled provider id to include anyway (so
 *                                 an existing credential keeps showing its
 *                                 provider even after it is disabled); 0 for none.
 *
 * @return array<int,string> The id => label option map.
 */
function credentials_provider_options(int $include_disabled_id = 0): array {
	$options = [0 => __('Local Database (encrypted)')];

	$labels = credentials_provider_type_options();

	$rows = db_fetch_assoc_prepared('SELECT id, name, type, enabled FROM credential_providers
		WHERE enabled = \'on\' OR id = ?
		ORDER BY name', [$include_disabled_id]);

	if (cacti_sizeof($rows)) {
		foreach ($rows as $row) {
			$type_label = $labels[$row['type']] ?? $row['type'];
			$suffix     = ($row['enabled'] == 'on') ? '' : ' ' . __('(disabled)');

			$options[(int) $row['id']] = $row['name'] . ' [' . $type_label . ']' . $suffix;
		}
	}

	return $options;
}

/**
 * Resolve a credential field reference through its provider instance to the
 * plaintext secret. The cache lives only in process memory and is emptied by
 * credentials_provider_flush_cache(), which long-lived consumers (the poller
 * and script-server) call once per polling cycle:
 *
 * - a resolved value is kept until the cache is flushed;
 * - a fetched secret document is kept per provider and locator (the reference
 *   before its '#key'), so two fields of one secret cost one request;
 * - a failed lookup is remembered for CREDENTIALS_PROVIDER_FAILURE_TTL
 *   seconds, so a transient error is retried rather than kept for the life of
 *   the process;
 * - a provider that cannot be used at all (missing, disabled, undecryptable
 *   settings or unreachable) fails once and every later reference to it fails
 *   at once for the same period, instead of waiting out a timeout each.
 *
 * @param int    $provider_id The provider instance id.
 * @param string $reference   The field's stored reference.
 *
 * @return string|false The plaintext secret, or false when it cannot be resolved.
 */
function credentials_provider_resolve_reference(int $provider_id, string $reference): string|false {
	if (!isset($GLOBALS['__credentials_resolve_cache']['values'])) {
		credentials_provider_flush_cache();
	}

	$cache     = &$GLOBALS['__credentials_resolve_cache'];
	$now       = time();
	$value_key = $provider_id . '|' . $reference;

	if (array_key_exists($value_key, $cache['values'])) {
		return $cache['values'][$value_key];
	}

	if (credentials_provider_failure_active($cache['providers'], (string) $provider_id, $now) ||
		credentials_provider_failure_active($cache['failures'], $value_key, $now)) {
		return false;
	}

	$provider = credentials_provider_get($provider_id);

	if ($provider === false) {
		cacti_log('ERROR: CREDENTIALS - provider id ' . $provider_id . ' is missing or has an unknown type.', false, 'CREDENTIALS');

		return credentials_provider_remember_failure($cache['providers'], (string) $provider_id, $now);
	}

	if ($provider['enabled'] != 'on') {
		cacti_log('ERROR: CREDENTIALS - provider \'' . $provider['name'] . '\' is disabled; refusing to resolve its secrets.', false, 'CREDENTIALS');

		return credentials_provider_remember_failure($cache['providers'], (string) $provider_id, $now);
	}

	if ($provider['config_error'] !== '') {
		cacti_log('ERROR: CREDENTIALS - provider \'' . $provider['name'] . '\' cannot resolve secrets: ' . $provider['config_error'], false, 'CREDENTIALS');

		return credentials_provider_remember_failure($cache['providers'], (string) $provider_id, $now);
	}

	$driver = credentials_provider_driver($provider['type']);

	if ($driver === null) {
		return credentials_provider_remember_failure($cache['providers'], (string) $provider_id, $now);
	}

	$before = $driver instanceof AbstractProvider ? $driver->transportFailures() : 0;

	if ($driver instanceof DocumentProvider) {
		[$locator, $json_key] = $driver->parseReference($reference);

		$fetch_key = $provider_id . '|' . $locator;

		if (credentials_provider_failure_active($cache['fetch_failures'], $fetch_key, $now)) {
			return false;
		}

		if (!array_key_exists($fetch_key, $cache['payloads'])) {
			[$ok, $payload, $error] = $driver->fetchPayload($provider['config'], $locator);

			if (!$ok || $payload === null) {
				return credentials_provider_lookup_failed($cache, $provider, $error, $driver->transportFailures() > $before ? 'providers' : 'fetch_failures', $fetch_key, $now);
			}

			$cache['payloads'][$fetch_key] = $payload;
		}

		[$ok, $value, $error] = $driver->selectPayload($cache['payloads'][$fetch_key], $json_key);
	} else {
		[$ok, $value, $error] = $driver->resolve($provider['config'], $reference);
	}

	if (!$ok || $value === null) {
		$unreachable = $driver instanceof AbstractProvider && $driver->transportFailures() > $before;

		return credentials_provider_lookup_failed($cache, $provider, $error, $unreachable ? 'providers' : 'failures', $value_key, $now);
	}

	return $cache['values'][$value_key] = (string) $value;
}

/**
 * Whether a remembered failure is still in force, forgetting it once expired.
 *
 * @param array<string,int> $failures Key => the time the failure expires.
 * @param string            $key      The provider id or lookup key.
 * @param int               $now      The current time.
 *
 * @return bool
 */
function credentials_provider_failure_active(array &$failures, string $key, int $now): bool {
	if (!isset($failures[$key])) {
		return false;
	}

	if ($failures[$key] > $now) {
		return true;
	}

	unset($failures[$key]);

	return false;
}

/**
 * Remember a failure for CREDENTIALS_PROVIDER_FAILURE_TTL seconds.
 *
 * @param array<string,int> $failures Key => the time the failure expires.
 * @param string            $key      The provider id or lookup key.
 * @param int               $now      The current time.
 *
 * @return false
 */
function credentials_provider_remember_failure(array &$failures, string $key, int $now): false {
	$failures[$key] = $now + CREDENTIALS_PROVIDER_FAILURE_TTL;

	return false;
}

/**
 * Log a failed lookup and remember it. A transport failure is remembered for
 * the whole provider (key is then ignored), so the other references to an
 * unreachable provider fail at once; any other failure only for its key.
 *
 * @param array  $cache    The resolution cache.
 * @param array  $provider The provider from credentials_provider_get().
 * @param string $error    The driver's diagnostic.
 * @param string $scope    'providers', 'fetch_failures' or 'failures'.
 * @param string $key      The lookup key for a scope other than 'providers'.
 * @param int    $now      The current time.
 *
 * @return false
 */
function credentials_provider_lookup_failed(array &$cache, array $provider, string $error, string $scope, string $key, int $now): false {
	// $error is a fixed, non-sensitive diagnostic produced by the driver
	cacti_log('ERROR: CREDENTIALS - provider \'' . $provider['name'] . '\' failed to resolve a reference: ' . $error, false, 'CREDENTIALS');

	return credentials_provider_remember_failure($cache[$scope], $scope === 'providers' ? (string) $provider['id'] : $key, $now);
}

/**
 * Flush the per-process credential resolution cache: resolved values, fetched
 * secret documents and remembered failures. Long-lived consumers (the poller
 * and script-server) should call this once per polling cycle so a rotated
 * secret, a recovered provider or a newly disabled provider is picked up
 * instead of a value cached for the life of the process.
 *
 * @return void
 */
function credentials_provider_flush_cache(): void {
	$GLOBALS['__credentials_resolve_cache'] = [
		'values'         => [],
		'payloads'       => [],
		'failures'       => [],
		'fetch_failures' => [],
		'providers'      => [],
	];
}

/**
 * Run a provider instance's connectivity/auth self-test.
 *
 * @param int $id The provider id.
 *
 * @return array A [bool ok, string message] pair.
 */
function credentials_provider_test(int $id): array {
	$provider = credentials_provider_get($id);

	if ($provider === false) {
		return [false, __('The provider could not be found or its type is unknown.')];
	}

	$driver = credentials_provider_driver($provider['type']);

	if ($driver === null) {
		return [false, __('The provider could not be found or its type is unknown.')];
	}

	if ($provider['config_error'] !== '') {
		return [false, $provider['config_error']];
	}

	[$ok, $message] = $driver->test($provider['config']);

	return [(bool) $ok, (string) $message];
}
