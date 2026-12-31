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
 * CyberArk Conjur driver (also covers Conjur Open Source and the Conjur-based
 * Secrets Manager). Authenticates a host or user identity with its API key to
 * obtain a short-lived access token, then reads a variable's value. A reference
 * is the Conjur variable id, with an optional '#key' to select a field from a
 * JSON secret value, for example 'prod/network/snmp#community'.
 */
class ConjurProvider extends DocumentProvider {
	public function type(): string {
		return 'conjur';
	}

	public function label(): string {
		return __('CyberArk Conjur');
	}

	public function description(): string {
		return __('Resolve secrets from CyberArk Conjur using a host or user identity and its API key.');
	}

	public function referenceLabel(): string {
		return __('Variable Id');
	}

	public function referenceHint(): string {
		return __('A Conjur variable id, with an optional \'#key\' to select a field from a JSON secret, for example \'prod/network/snmp\'.');
	}

	public function configFields(): array {
		return [
			'appliance_url' => [
				'friendly_name' => __('Appliance URL'),
				'method'        => 'textbox',
				'description'   => __('The base URL of the Conjur appliance, for example https://conjur.example.com.'),
				'required'      => true,
				'max_length'    => 255,
			],
			'account' => [
				'friendly_name' => __('Account'),
				'method'        => 'textbox',
				'description'   => __('The Conjur account (organization) name.'),
				'required'      => true,
				'max_length'    => 128,
			],
			'login' => [
				'friendly_name' => __('Login (Host or User)'),
				'method'        => 'textbox',
				'description'   => __('The identity used to authenticate, for example host/cacti-poller or a username.'),
				'required'      => true,
				'max_length'    => 255,
			],
			'api_key' => [
				'friendly_name' => __('API Key'),
				'method'        => 'textbox_password',
				'description'   => __('The API key for the identity. Stored encrypted.'),
				'secret'        => true,
				'max_length'    => 255,
			],
			'tls_verify' => [
				'friendly_name' => __('Verify TLS Certificate'),
				'method'        => 'checkbox',
				'description'   => __('Verify the Conjur appliance TLS certificate. Disable only for testing.'),
				'default'       => 'on',
			],
			'ca_bundle_path' => [
				'friendly_name' => __('CA Bundle Path'),
				'method'        => 'textbox',
				'description'   => __('An optional path on the Cacti server to a PEM CA bundle used to verify Conjur.'),
				'max_length'    => 255,
			],
			'timeout' => [
				'friendly_name' => __('Timeout (seconds)'),
				'method'        => 'textbox',
				'description'   => __('The network timeout for Conjur requests.'),
				'default'       => '15',
				'max_length'    => 4,
			],
		];
	}

	public function test(array $config): array {
		foreach (['appliance_url', 'account', 'login', 'api_key'] as $required) {
			if ($this->cfg($config, $required) === '') {
				return [false, __('The Conjur appliance URL, account, login and API key are all required.')];
			}
		}

		$invalid = $this->configError($config);

		if ($invalid !== '') {
			return [false, $invalid];
		}

		[$token, $err] = $this->authToken($config);

		if ($token === null) {
			return [false, $err];
		}

		return [true, __('Successfully authenticated to CyberArk Conjur.')];
	}

	public function fetchPayload(array $config, string $variable): array {
		if ($variable === '') {
			return [false, null, __('A Conjur variable id is required.')];
		}

		if (self::hasDotSegment($variable)) {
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

		$account = (string) $this->cfg($config, 'account');

		$url = $this->base($config) . '/secrets/' . rawurlencode($account) . '/variable/' . $this->encodeVariable($variable);

		[$status, $body, $herr] = $this->http($config, 'GET', $url, ['Authorization: Token token="' . $token . '"']);

		if ($status === null) {
			return [false, null, $herr];
		}

		if ($status === 404) {
			return [false, null, __('The Conjur variable \'%s\' was not found or has no value.', $variable)];
		}

		if ($status < 200 || $status >= 300) {
			return [false, null, __('Conjur returned HTTP %d reading the variable.', $status)];
		}

		return [true, $body, ''];
	}

	protected function urlFields(): array {
		return ['appliance_url'];
	}

	protected function pathFields(): array {
		return ['account', 'login'];
	}

	/**
	 * Authenticate the configured identity and return a base64 access token
	 * ready for the 'Authorization: Token token="..."' header.
	 *
	 * @param array $config The decrypted provider configuration.
	 *
	 * @return array A [string|null token, string error] pair.
	 */
	private function authToken(array $config): array {
		$account = (string) $this->cfg($config, 'account');
		$login   = (string) $this->cfg($config, 'login');
		$api_key = (string) $this->cfg($config, 'api_key');

		if ($account === '' || $login === '' || $api_key === '') {
			return [null, __('Conjur authentication requires an account, login and API key.')];
		}

		$url = $this->base($config) . '/authn/' . rawurlencode($account) . '/' . rawurlencode($login) . '/authenticate';

		[$status, $body, $err] = $this->http($config, 'POST', $url, ['Content-Type: text/plain', 'Accept-Encoding: base64'], $api_key);

		if ($status === null) {
			return [null, $err];
		}

		if ($status < 200 || $status >= 300) {
			return [null, __('Conjur authentication failed with HTTP %d.', $status)];
		}

		$token = trim($body);

		if ($token === '') {
			return [null, __('Conjur authentication returned an empty token.')];
		}

		/* With 'Accept-Encoding: base64' Conjur returns the token already
		 * base64-encoded for the header; otherwise it returns raw JSON that
		 * must be base64-encoded here. */
		if ($this->looksBase64($token)) {
			return [$token, ''];
		}

		return [base64_encode($token), ''];
	}

	/**
	 * Encode a slash-delimited Conjur variable id for use in a URL path. Conjur
	 * expects the id URL-encoded as a single path segment, so the separating
	 * slashes are themselves percent-encoded.
	 *
	 * @param string $variable The variable id.
	 *
	 * @return string
	 */
	private function encodeVariable(string $variable): string {
		$segments = array_map(rawurlencode(...), explode('/', ltrim($variable, '/')));

		return implode('%2F', $segments);
	}

	/**
	 * Heuristic: whether a token already looks base64-encoded (no JSON braces
	 * and only base64 alphabet characters).
	 *
	 * @param string $token The token string.
	 *
	 * @return bool
	 */
	private function looksBase64(string $token): bool {
		if (str_contains($token, '{')) {
			return false;
		}

		return (bool) preg_match('#^[A-Za-z0-9+/=]+$#', $token);
	}

	/**
	 * The appliance base URL with any trailing slash removed.
	 *
	 * @param array $config The decrypted provider configuration.
	 *
	 * @return string
	 */
	private function base(array $config): string {
		return rtrim((string) $this->cfg($config, 'appliance_url'), '/');
	}
}
