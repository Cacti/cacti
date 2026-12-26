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

namespace Cacti\Credentials\Providers;

/**
 * HashiCorp Vault driver. Supports the KV v1 and KV v2 secrets engines and two
 * auth methods: a static token, or AppRole (role_id + secret_id exchanged for a
 * short-lived token at resolve time). A reference names the secret path,
 * relative to the configured KV mount, and the key within it, for example
 * 'network/snmp#community'.  The driver adds the mount, and 'data/' for KV v2,
 * so the reference must not include them.
 */
class VaultProvider extends DocumentProvider {
	public function type(): string {
		return 'vault';
	}

	public function label(): string {
		return __('HashiCorp Vault');
	}

	/**
	 * The product name interpolated into connection-test and resolution
	 * diagnostics. Vault-API-compatible drivers override it so messages name the
	 * product the operator actually configured. It is a proper noun and is not
	 * translated.
	 *
	 * @return string
	 */
	protected function product(): string {
		return 'Vault';
	}

	public function description(): string {
		return __('Resolve secrets from a HashiCorp Vault KV v1 or v2 secrets engine using a token or AppRole.');
	}

	public function referenceLabel(): string {
		return __('Secret Path and Key');
	}

	public function referenceHint(): string {
		return __('A Vault secret path and the key within it, separated by \'#\', for example \'network/snmp#community\'. The path is relative to the configured KV mount; append \'#key\' to select a field from the secret.');
	}

	public function configFields(): array {
		return [
			'address' => [
				'friendly_name' => __('Vault Address'),
				'method'        => 'textbox',
				'description'   => __('The base URL of the Vault server, for example https://vault.example.com:8200.'),
				'required'      => true,
				'max_length'    => 255,
			],
			'namespace' => [
				'friendly_name' => __('Namespace'),
				'method'        => 'textbox',
				'description'   => __('The optional Vault Enterprise namespace (sent as the X-Vault-Namespace header).'),
				'max_length'    => 255,
			],
			'kv_version' => [
				'friendly_name' => __('KV Engine Version'),
				'method'        => 'drop_array',
				'description'   => __('The version of the KV secrets engine the mount uses.'),
				'array'         => ['2' => __('KV Version 2'), '1' => __('KV Version 1')],
				'default'       => '2',
			],
			'mount' => [
				'friendly_name' => __('KV Mount Path'),
				'method'        => 'textbox',
				'description'   => __('The mount path of the KV secrets engine, for example \'secret\'.'),
				'default'       => 'secret',
				'max_length'    => 128,
			],
			'auth_method' => [
				'friendly_name' => __('Authentication Method'),
				'method'        => 'drop_array',
				'description'   => __('How Cacti authenticates to Vault.'),
				'array'         => ['token' => __('Token'), 'approle' => __('AppRole')],
				'default'       => 'token',
			],
			'token' => [
				'friendly_name' => __('Token'),
				'method'        => 'textbox_password',
				'description'   => __('The Vault token used for Token authentication. Stored encrypted.'),
				'secret'        => true,
				'max_length'    => 255,
			],
			'role_id' => [
				'friendly_name' => __('AppRole Role ID'),
				'method'        => 'textbox',
				'description'   => __('The AppRole RoleID used for AppRole authentication.'),
				'max_length'    => 255,
			],
			'secret_id' => [
				'friendly_name' => __('AppRole Secret ID'),
				'method'        => 'textbox_password',
				'description'   => __('The AppRole SecretID used for AppRole authentication. Stored encrypted.'),
				'secret'        => true,
				'max_length'    => 255,
			],
			'tls_verify' => [
				'friendly_name' => __('Verify TLS Certificate'),
				'method'        => 'checkbox',
				'description'   => __('Verify the Vault server TLS certificate. Disable only for testing.'),
				'default'       => 'on',
			],
			'ca_bundle_path' => [
				'friendly_name' => __('CA Bundle Path'),
				'method'        => 'textbox',
				'description'   => __('An optional path on the Cacti server to a PEM CA bundle used to verify Vault.'),
				'max_length'    => 255,
			],
			'timeout' => [
				'friendly_name' => __('Timeout (seconds)'),
				'method'        => 'textbox',
				'description'   => __('The network timeout for Vault requests.'),
				'default'       => '15',
				'max_length'    => 4,
			],
		];
	}

	public function test(array $config): array {
		$address = $this->cfg($config, 'address');

		if ($address === '') {
			return [false, __('The %s address is required.', $this->product())];
		}

		$invalid = $this->configError($config);

		if ($invalid !== '') {
			return [false, $invalid];
		}

		[$token, $err] = $this->authToken($config);

		if ($token === null) {
			return [false, $err];
		}

		// token lookup-self proves the token is valid and the server reachable
		[$status, $body, $terr] = $this->http(
			$config,
			'GET',
			$this->base($config) . '/v1/auth/token/lookup-self',
			$this->vaultHeaders($config, $token)
		);

		if ($status === null) {
			return [false, $terr];
		}

		if ($status >= 200 && $status < 300) {
			return [true, __('Successfully authenticated to %s.', $this->product())];
		}

		return [false, __('%s returned HTTP %d during token verification.', $this->product(), $status)];
	}

	public function fetchPayload(array $config, string $path): array {
		if ($path === '') {
			return [false, null, __('The %s secret path is required.', $this->product())];
		}

		if (self::hasDotSegment($path)) {
			return [false, null, __('The secret reference must not contain \'.\' or \'..\' path segments.')];
		}

		$invalid = $this->configError($config);

		if ($invalid !== '') {
			return [false, null, $invalid];
		}

		[$token, $err] = $this->authToken($config);

		if ($token === null) {
			return [false, null, $err];
		}

		$kv_version = (string) $this->cfg($config, 'kv_version', '2');
		$mount      = $this->encodeSegments(trim((string) $this->cfg($config, 'mount', 'secret'), '/'));
		$rel        = $this->encodeSegments(ltrim($path, '/'));

		if ($kv_version === '2') {
			$api_path = $mount . '/data/' . $rel;
		} else {
			$api_path = $mount . '/' . $rel;
		}

		[$status, $body, $herr] = $this->http(
			$config,
			'GET',
			$this->base($config) . '/v1/' . $api_path,
			$this->vaultHeaders($config, $token)
		);

		if ($status === null) {
			return [false, null, $herr];
		}

		if ($status === 404) {
			return [false, null, __('The %s secret path \'%s\' was not found.', $this->product(), $path)];
		}

		if ($status < 200 || $status >= 300) {
			return [false, null, __('%s returned HTTP %d reading the secret.', $this->product(), $status)];
		}

		$decoded = $this->decodeJson($body);

		if ($decoded === null || !isset($decoded['data'])) {
			return [false, null, __('%s returned an unexpected response reading the secret.', $this->product())];
		}

		// KV v2 nests the key/value map under data.data; KV v1 uses data
		$data = $kv_version === '2' ? ($decoded['data']['data'] ?? null) : $decoded['data'];

		if (!is_array($data)) {
			return [false, null, __('%s returned an unexpected secret payload.', $this->product())];
		}

		return [true, (string) json_encode($data), ''];
	}

	/**
	 * {@inheritDoc} The document is the secret's key/value map. Without a
	 * '#key' the reference is only unambiguous when the map holds one field.
	 */
	public function selectPayload(string $payload, ?string $json_key): array {
		if ($json_key !== null) {
			/* key selection - including dotted nested paths and structured
			 * values - uses the shared helper the other drivers use */
			return parent::selectPayload($payload, $json_key);
		}

		$data = json_decode($payload, true);

		if (is_array($data) && count($data) === 1) {
			$only = reset($data);

			return [true, is_array($only) ? (string) json_encode($only) : (string) $only, ''];
		}

		return [false, null, __('The %s secret holds multiple fields; append \'#key\' to the reference to select one.', $this->product())];
	}

	protected function urlFields(): array {
		return ['address'];
	}

	protected function headerFields(): array {
		return ['namespace', 'token'];
	}

	protected function pathFields(): array {
		return ['mount'];
	}

	/**
	 * Resolve the token to present, performing an AppRole login when required.
	 *
	 * @param array $config The decrypted provider configuration.
	 *
	 * @return array A [string|null token, string error] pair.
	 */
	private function authToken(array $config): array {
		$method = (string) $this->cfg($config, 'auth_method', 'token');

		if ($method === 'approle') {
			$role_id   = (string) $this->cfg($config, 'role_id');
			$secret_id = (string) $this->cfg($config, 'secret_id');

			if ($role_id === '' || $secret_id === '') {
				return [null, __('AppRole authentication requires both a RoleID and a SecretID.')];
			}

			$payload = json_encode(['role_id' => $role_id, 'secret_id' => $secret_id]);

			if ($payload === false) {
				return [null, __('The AppRole login request could not be encoded.')];
			}

			[$status, $body, $err] = $this->http(
				$config,
				'POST',
				$this->base($config) . '/v1/auth/approle/login',
				$this->vaultHeaders($config, null),
				$payload
			);

			if ($status === null) {
				return [null, $err];
			}

			if ($status < 200 || $status >= 300) {
				return [null, __('%s AppRole login failed with HTTP %d.', $this->product(), $status)];
			}

			$decoded = $this->decodeJson($body);

			if ($decoded === null || !is_string($decoded['auth']['client_token'] ?? null)) {
				return [null, __('%s AppRole login returned no client token.', $this->product())];
			}

			return [(string) $decoded['auth']['client_token'], ''];
		}

		$token = (string) $this->cfg($config, 'token');

		if ($token === '') {
			return [null, __('The %s token is required for Token authentication.', $this->product())];
		}

		return [$token, ''];
	}

	/**
	 * Build the common Vault request headers.
	 *
	 * @param array       $config The decrypted provider configuration.
	 * @param string|null $token  The Vault token, when one should be sent.
	 *
	 * @return array Header lines.
	 */
	private function vaultHeaders(array $config, ?string $token): array {
		$headers = ['Content-Type: application/json', 'Accept: application/json'];

		$namespace = (string) $this->cfg($config, 'namespace');

		if ($namespace !== '') {
			$headers[] = 'X-Vault-Namespace: ' . $namespace;
		}

		if ($token !== null && $token !== '') {
			$headers[] = 'X-Vault-Token: ' . $token;
		}

		return $headers;
	}

	/**
	 * Percent-encode each slash-separated segment of a Vault path while keeping
	 * the slash separators, so a mount or secret path containing spaces or
	 * reserved characters produces a valid, unambiguous URL.
	 *
	 * @param string $path The raw mount or secret path.
	 *
	 * @return string
	 */
	private function encodeSegments(string $path): string {
		if ($path === '') {
			return '';
		}

		return implode('/', array_map(rawurlencode(...), explode('/', $path)));
	}

	/**
	 * The Vault base URL with any trailing slash removed.
	 *
	 * @param array $config The decrypted provider configuration.
	 *
	 * @return string
	 */
	private function base(array $config): string {
		return rtrim((string) $this->cfg($config, 'address'), '/');
	}
}
