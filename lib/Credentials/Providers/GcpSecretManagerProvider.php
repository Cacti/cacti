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
 * Google Cloud Secret Manager driver. Authenticates with a service-account JSON
 * key by minting a signed JWT (RS256) and exchanging it for an OAuth2 access
 * token, or - when 'Use Instance Service Account' is set - by reading a token
 * from the GCE metadata server. It then accesses a secret version. A reference
 * is the secret id, optionally a version as 'name/version' (default 'latest'),
 * with an optional '#key' to select a field from a JSON secret payload.
 */
class GcpSecretManagerProvider extends DocumentProvider {
	/** The OAuth2 scope required to access secret versions. */
	private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

	public function type(): string {
		return 'gcp';
	}

	public function label(): string {
		return __('Google Cloud Secret Manager');
	}

	public function description(): string {
		return __('Resolve secrets from Google Cloud Secret Manager using a service account key or the instance service account.');
	}

	public function referenceLabel(): string {
		return __('Secret Name');
	}

	public function referenceHint(): string {
		return __('A Secret Manager secret id, optionally a version as \'name/version\' (default \'latest\'), with an optional \'#key\' to select a field from a JSON secret, for example \'snmp-community\'.');
	}

	public function configFields(): array {
		return [
			'project_id' => [
				'friendly_name' => __('Project Id'),
				'method'        => 'textbox',
				'description'   => __('The Google Cloud project id that owns the secrets.'),
				'required'      => true,
				'max_length'    => 128,
			],
			'use_instance_sa' => [
				'friendly_name' => __('Use Instance Service Account'),
				'method'        => 'checkbox',
				'description'   => __('Obtain an access token from the GCE metadata server instead of a service account key.'),
				'default'       => '',
			],
			'service_account_json' => [
				'friendly_name' => __('Service Account Key (JSON)'),
				'method'        => 'textarea',
				'description'   => __('The full service account key JSON. Stored encrypted. Not required when using the instance service account.'),
				'secret'        => true,
				'long'          => true,
			],
			'timeout' => [
				'friendly_name' => __('Timeout (seconds)'),
				'method'        => 'textbox',
				'description'   => __('The network timeout for Google Cloud requests.'),
				'default'       => '15',
				'max_length'    => 4,
			],
		];
	}

	public function test(array $config): array {
		if ($this->cfg($config, 'project_id') === '') {
			return [false, __('A Google Cloud project id is required.')];
		}

		$invalid = $this->configError($config);

		if ($invalid !== '') {
			return [false, $invalid];
		}

		[$token, $err] = $this->accessToken($config);

		if ($token === null) {
			return [false, $err];
		}

		// listing secrets with a page size of 1 proves access to the project
		$url = 'https://secretmanager.googleapis.com/v1/projects/' . rawurlencode((string) $this->cfg($config, 'project_id')) . '/secrets?pageSize=1';

		[$status, $body, $herr] = $this->http($config, 'GET', $url, ['Authorization: Bearer ' . $token, 'Accept: application/json']);

		if ($status === null) {
			return [false, $herr];
		}

		if ($status >= 200 && $status < 300) {
			return [true, __('Successfully authenticated to Google Cloud Secret Manager.')];
		}

		return [false, $this->apiError($status, $body)];
	}

	public function fetchPayload(array $config, string $locator): array {
		if ($locator === '') {
			return [false, null, __('A Secret Manager secret name is required.')];
		}

		if (self::hasDotSegment($locator)) {
			return [false, null, __('The secret reference must not contain \'.\' or \'..\' path segments.')];
		}

		$invalid = $this->configError($config);

		if ($invalid !== '') {
			return [false, null, $invalid];
		}

		[$token, $err] = $this->accessToken($config);

		if ($token === null) {
			return [false, null, $err];
		}

		$parts   = explode('/', $locator, 2);
		$name    = rawurlencode($parts[0]);
		$version = isset($parts[1]) && $parts[1] !== '' ? rawurlencode($parts[1]) : 'latest';

		$url = 'https://secretmanager.googleapis.com/v1/projects/' . rawurlencode((string) $this->cfg($config, 'project_id'))
			. '/secrets/' . $name . '/versions/' . $version . ':access';

		[$status, $body, $herr] = $this->http($config, 'GET', $url, ['Authorization: Bearer ' . $token, 'Accept: application/json']);

		if ($status === null) {
			return [false, null, $herr];
		}

		if ($status === 404) {
			return [false, null, __('The Secret Manager secret \'%s\' was not found.', $parts[0])];
		}

		if ($status < 200 || $status >= 300) {
			return [false, null, $this->apiError($status, $body)];
		}

		$decoded = $this->decodeJson($body);

		if ($decoded === null || !is_string($decoded['payload']['data'] ?? null)) {
			return [false, null, __('Google Cloud returned an unexpected response reading the secret.')];
		}

		$payload = base64_decode((string) $decoded['payload']['data'], true);

		if ($payload === false) {
			return [false, null, __('The Secret Manager payload could not be decoded.')];
		}

		return [true, $payload, ''];
	}

	protected function pathFields(): array {
		return ['project_id'];
	}

	/**
	 * Obtain an OAuth2 access token, either by signing a service-account JWT or
	 * from the GCE metadata server.
	 *
	 * @param array $config The decrypted provider configuration.
	 *
	 * @return array A [string|null token, string error] pair.
	 */
	private function accessToken(array $config): array {
		if ($this->flag($config, 'use_instance_sa', false)) {
			return $this->metadataToken($config);
		}

		$raw = (string) $this->cfg($config, 'service_account_json');

		if ($raw === '') {
			return [null, __('A service account key JSON is required unless the instance service account is used.')];
		}

		$sa = json_decode($raw, true);

		if (!is_array($sa) || !isset($sa['client_email'], $sa['private_key'])) {
			return [null, __('The service account key JSON is invalid or incomplete.')];
		}

		$token_uri = array_key_exists('token_uri', $sa) ? $sa['token_uri'] : 'https://oauth2.googleapis.com/token';

		if (!is_string($token_uri) || !$this->validTokenUri($token_uri)) {
			return [null, __('The service account token URI must be a supported Google OAuth endpoint.')];
		}

		$now       = time();

		$claims = [
			'iss'   => $sa['client_email'],
			'scope' => self::SCOPE,
			'aud'   => $token_uri,
			'iat'   => $now,
			'exp'   => $now + 3600,
		];

		[$jwt, $jerr] = self::signJwt($claims, (string) $sa['private_key']);

		if ($jwt === null) {
			return [null, $jerr];
		}

		$body = http_build_query([
			'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
			'assertion'  => $jwt,
		]);

		[$status, $resp, $err] = $this->http($config, 'POST', $token_uri, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $body);

		if ($status === null) {
			return [null, $err];
		}

		if ($status < 200 || $status >= 300) {
			return [null, __('Google Cloud token request failed with HTTP %d.', $status)];
		}

		$decoded = $this->decodeJson($resp);

		if ($decoded === null || !is_string($decoded['access_token'] ?? null)) {
			return [null, __('Google Cloud token request returned no access token.')];
		}

		return [(string) $decoded['access_token'], ''];
	}

	/**
	 * Restrict service-account token exchanges to Google's documented HTTPS
	 * endpoints so an imported key file cannot redirect its signed JWT elsewhere.
	 *
	 * @param string $uri The token URI from the service-account JSON.
	 *
	 * @return bool True when the URI is a supported Google OAuth endpoint.
	 */
	private function validTokenUri(string $uri): bool {
		$parts = parse_url($uri);

		if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' ||
			!isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
			isset($parts['query']) || isset($parts['fragment']) ||
			(isset($parts['port']) && $parts['port'] !== 443)) {
			return false;
		}

		$host = strtolower($parts['host']);
		$path = $parts['path'] ?? '';

		return ($host === 'oauth2.googleapis.com' && $path === '/token') ||
			($host === 'accounts.google.com' && $path === '/o/oauth2/token');
	}

	/**
	 * Read an access token from the GCE metadata server.
	 *
	 * @param array $config The decrypted provider configuration.
	 *
	 * @return array A [string|null token, string error] pair.
	 */
	private function metadataToken(array $config): array {
		$url = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token';

		[$status, $resp, $err] = $this->http($config, 'GET', $url, ['Metadata-Flavor: Google', 'Accept: application/json']);

		if ($status === null || $status < 200 || $status >= 300) {
			return [null, __('Unable to obtain a token from the GCE metadata server; is Cacti running on a Google Cloud instance?')];
		}

		$decoded = $this->decodeJson($resp);

		if ($decoded === null || !is_string($decoded['access_token'] ?? null)) {
			return [null, __('The GCE metadata server returned no access token.')];
		}

		return [(string) $decoded['access_token'], ''];
	}

	/**
	 * Build and RS256-sign a JWT. Pure and deterministic given a fixed key and
	 * claims, so it can be verified without a network.
	 *
	 * @param array  $claims      The JWT claim set.
	 * @param string $private_key The PEM RSA private key.
	 *
	 * @return array A [string|null jwt, string error] pair.
	 */
	public static function signJwt(array $claims, string $private_key): array {
		$header        = self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
		$payload       = self::base64Url((string) json_encode($claims));
		$signing_input = $header . '.' . $payload;

		$key = openssl_pkey_get_private($private_key);

		if ($key === false) {
			return [null, __('The service account private key could not be read.')];
		}

		$signature = '';
		$ok        = openssl_sign($signing_input, $signature, $key, OPENSSL_ALGO_SHA256);

		if (!$ok) {
			return [null, __('The service account JWT could not be signed.')];
		}

		return [$signing_input . '.' . self::base64Url($signature), ''];
	}

	/**
	 * URL-safe base64 without padding, as used by JWT.
	 *
	 * @param string $data The raw bytes to encode.
	 *
	 * @return string
	 */
	private static function base64Url(string $data): string {
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	/**
	 * Turn an error response into a concise, non-sensitive message.
	 *
	 * @param int    $status The HTTP status code.
	 * @param string $body   The response body.
	 *
	 * @return string
	 */
	private function apiError(int $status, string $body): string {
		$decoded = json_decode($body, true);

		if (is_array($decoded) && isset($decoded['error']['message'])) {
			return __('Google Cloud Secret Manager error: %s (HTTP %d).', (string) $decoded['error']['message'], $status);
		}

		return __('Google Cloud Secret Manager returned HTTP %d.', $status);
	}
}
