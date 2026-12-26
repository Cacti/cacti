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

require_once(CACTI_PATH_LIBRARY . '/auth.php');
require_once(CACTI_PATH_LIBRARY . '/credential_providers.php');

/**
 * Whether the core secret-encryption facility is usable on this install.
 * credentials.php fails closed (refusing to store a secret) when it is not.
 *
 * @return bool True when the core secret functions are available.
 */
function credentials_encryption_available() : bool {
	return function_exists('cacti_encrypt_secret');
}

/**
 * Encrypt a secret value with the core per-installation secret key.
 *
 * @param string $plaintext The secret to encrypt.
 *
 * @return string The base64 encrypted value, or '' for empty input.
 */
function credentials_encrypt(string $plaintext) : string {
	if ($plaintext === '') {
		return '';
	}

	return cacti_encrypt_secret($plaintext);
}

/**
 * Encrypt a secret, converting any core failure (missing/corrupt key, OpenSSL
 * error) into a handled result instead of an uncaught exception so a save can
 * fail gracefully. The caught message is a fixed core string and never carries
 * the plaintext, so logging it does not leak the secret.
 *
 * @param string $plaintext The secret to encrypt.
 *
 * @return array A [bool success, string ciphertext] pair; ciphertext is '' on failure.
 */
function credentials_try_encrypt(string $plaintext): array {
	try {
		return [true, credentials_encrypt($plaintext)];
	} catch (\Throwable $e) {
		cacti_log('ERROR: CREDENTIALS - secret encryption failed: ' . $e->getMessage(), false, 'CREDENTIALS');

		return [false, ''];
	}
}

/**
 * Validate mode-dependent (cross-field) requirements for a credential type: an
 * SSH credential needs the secret matching its chosen auth method, and an SNMP
 * v3 credential needs a valid USM security level with the matching passphrases.
 *
 * @param string $type  The credential type code.
 * @param array  $props The assembled property map (secrets already encrypted).
 *
 * @return string An error message, or '' when the cross-field rules are met.
 */
function credentials_cross_field_error(string $type, array $props): string {
	if ($type === 'ssh') {
		$method = $props['auth_method'] ?? '';

		if ($method === 'password' && empty($props['password'])) {
			return __('A password is required for SSH password authentication.');
		}

		if ($method === 'key' && empty($props['private_key'])) {
			return __('A private key is required for SSH key authentication.');
		}
	} elseif ($type === 'snmpv3') {
		$auth = $props['auth_protocol'] ?? 'none';
		$priv = $props['priv_protocol'] ?? 'none';

		if ($priv !== 'none' && $auth === 'none') {
			return __('SNMP v3 privacy requires an authentication protocol; noAuthPriv is not a valid security level.');
		}

		if ($auth !== 'none' && empty($props['auth_passphrase'])) {
			return __('An authentication passphrase is required when an SNMP v3 authentication protocol is selected.');
		}

		if ($priv !== 'none' && empty($props['priv_passphrase'])) {
			return __('A privacy passphrase is required when an SNMP v3 privacy protocol is selected.');
		}
	}

	return '';
}

/**
 * Decrypt a stored secret for a consumer of the credential store. The
 * management pages never decrypt for display. A value that cannot be
 * decrypted - usually because the Cacti secret encryption key changed - is
 * logged with its context, never with the stored value.
 *
 * @param string $ciphertext The stored (encrypted) value.
 * @param string $context    What the value is, for the log, for example "the
 *                           'token' setting of secret provider 'Vault'".
 *
 * @return string|false The decrypted secret, '' for empty input, or false when
 *                      the value cannot be decrypted.
 */
function credentials_decrypt(string $ciphertext, string $context = 'a stored secret') : string|false {
	if ($ciphertext === '') {
		return '';
	}

	$plaintext = cacti_decrypt_secret($ciphertext);

	if ($plaintext === false) {
		cacti_log('ERROR: CREDENTIALS - could not decrypt ' . $context . '. The secret encryption key may have changed or the stored value is damaged; enter the secret again.', false, 'CREDENTIALS');
	}

	return $plaintext;
}

/**
 * Decode the JSON properties blob of a stored credential row.
 *
 * @param array $credential A credentials table row.
 *
 * @return array The decoded property map, or an empty array.
 */
function credentials_properties(array $credential): array {
	if (!isset($credential['properties']) || $credential['properties'] === '') {
		return [];
	}

	$props = json_decode($credential['properties'], true);

	return is_array($props) ? $props : [];
}

/**
 * Whether a given field of a stored credential currently holds a secret value.
 * Used to drive the "a value is stored" masking hint on the edit form.
 *
 * @param array  $props The decoded property map.
 * @param string $field The field name.
 *
 * @return bool True when a non-empty stored value exists for the field.
 */
function credentials_secret_is_set(array $props, string $field): bool {
	return isset($props[$field]) && $props[$field] !== '';
}

/**
 * Fetch and resolve a single credential, returning its non-secret fields as
 * stored and its secret fields as live plaintext. For a credential backed by
 * the local store the secret is decrypted; for one backed by an external
 * provider the stored reference is resolved through the provider driver.
 * Intended for other Cacti code and plugins that need a credential at poll time.
 *
 * @param int $id The credential id.
 *
 * @return array|false The credential meta (including 'provider_id') plus a
 *                     'fields' map, or false when the credential does not
 *                     exist or is disabled.
 */
function credentials_get(int $id): array|false {
	$credential = db_fetch_row_prepared('SELECT * FROM credentials WHERE id = ?', [$id]);

	if (!is_array($credential) || cacti_sizeof($credential) == 0) {
		return false;
	}

	// a disabled credential must not be usable, so its secrets are never resolved
	if ($credential['enabled'] != 'on') {
		return false;
	}

	$type        = credentials_get_type($credential['type']);
	$props       = credentials_properties($credential);
	$provider_id = isset($credential['provider_id']) ? (int) $credential['provider_id'] : 0;
	$fields      = [];

	if (is_array($type)) {
		foreach ($type['fields'] as $name => $def) {
			$value = $props[$name] ?? '';

			if (!empty($def['secret']) && $value !== '') {
				if ($provider_id > 0) {
					/* an external provider stores a reference, not ciphertext:
					 * resolve it to the live secret through the provider driver */
					$value = credentials_provider_resolve_reference($provider_id, $value);
				} else {
					$value = credentials_decrypt($value, 'the \'' . $name . '\' field of credential \'' . $credential['name'] . '\'');
				}
			}

			$fields[$name] = $value;
		}
	}

	return [
		'id'           => $credential['id'],
		'name'         => $credential['name'],
		'description'  => $credential['description'],
		'type'         => $credential['type'],
		'provider_id'  => $provider_id,
		'user_id'      => $credential['user_id'],
		'enabled'      => $credential['enabled'],
		'create_date'  => $credential['create_date'],
		'last_updated' => $credential['last_updated'],
		'fields'       => $fields,
	];
}

/**
 * The credential type registry, keyed by stable type code.  Each type declares
 * its own field set; the credentials.php edit form is rendered from it.
 *
 * @return array The credential type registry.
 */
function credentials_types() : array {
	global $credential_types;

	return is_array($credential_types) ? $credential_types : [];
}

/**
 * Build the Credential Type drop-down option map (type code => display name),
 * sorted alphabetically by display name.
 *
 * @return array The option map for the credential type selector.
 */
function credentials_type_options(): array {
	$options = [];

	foreach (credentials_types() as $code => $type) {
		$options[$code] = $type['name'];
	}

	natcasesort($options);

	return $options;
}

/**
 * Return the definition for a single credential type.
 *
 * @param string $code The credential type code.
 *
 * @return array|false The type definition, or false when the code is unknown.
 */
function credentials_get_type(string $code): array|false {
	$types = credentials_types();

	return $types[$code] ?? false;
}

/**
 * Push the credential and secret provider tables to every remote data
 * collector that is online, so credentials_get() there sees a change at once
 * instead of at the next full synchronization.  The secrets stay encrypted.
 */
function credentials_replicate_config() : void {
	include_once(CACTI_PATH_LIBRARY . '/poller.php');

	$gone_time = read_config_option('poller_interval') * 2;

	$pollers = array_rekey(
		db_fetch_assoc('SELECT id,
			UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS last_polled
			FROM poller
			WHERE id > 1
			AND disabled = ""'),
		'id', 'last_polled'
	);

	foreach ($pollers as $poller_id => $last_polled) {
		if ($last_polled < $gone_time) {
			replicate_out((int) $poller_id, 'credentials');
		}
	}
}
