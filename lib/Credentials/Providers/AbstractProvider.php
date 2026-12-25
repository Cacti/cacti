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
 * Shared behaviour for the HTTP-based secret-store drivers: a small cURL
 * wrapper honouring the common TLS/timeout configuration, plus the reference
 * parsing and JSON selection helpers every driver reuses. The class is free of
 * Cacti globals so the drivers can be exercised in isolation; callers in
 * includes/providers.php own the database access, decryption and logging.
 */
abstract class AbstractProvider implements CredentialProvider {
	/** Default per-request network timeout, in seconds. */
	protected const DEFAULT_TIMEOUT = 15;

	/** Longest wait, in seconds, for the connection itself, so a provider that does not answer fails fast. */
	protected const CONNECT_TIMEOUT = 5;

	/** Largest response body, in bytes, accepted from a provider. */
	protected const MAX_RESPONSE_BYTES = 1048576;

	/** The number of requests that failed in transport (connect, DNS, TLS or timeout). */
	private int $transportFailures = 0;

	/**
	 * The number of requests this driver could not complete in transport. The
	 * orchestration compares the count before and after a lookup to tell an
	 * unreachable provider from a secret the provider refused or does not hold.
	 *
	 * @return int
	 */
	public function transportFailures(): int {
		return $this->transportFailures;
	}

	/**
	 * Whether a configured base URL is safe to send credentials to: an https://
	 * URL with a valid host name or IP literal, and no user name, password,
	 * query, fragment, whitespace, backslash or control character.
	 *
	 * @param string $url The configured URL.
	 *
	 * @return bool
	 */
	public static function validBaseUrl(string $url): bool {
		if (preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
			return false;
		}

		$parts = parse_url($url);

		if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) ||
			isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
			return false;
		}

		$host = $parts['host'];

		if (str_starts_with($host, '[')) {
			return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}

		return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ||
			preg_match('/^(?=.{1,253}\.?$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.?$/i', $host) === 1;
	}

	/**
	 * Whether a value holds a C0 control character (including CR, LF, NUL and
	 * tab) or DEL, any of which would split or corrupt an HTTP header.
	 *
	 * @param string $value The value to check.
	 *
	 * @return bool
	 */
	public static function hasControlCharacters(string $value): bool {
		return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
	}

	/**
	 * Whether a slash-separated path holds a '.' or '..' segment. rawurlencode()
	 * leaves both unchanged and cURL collapses them, so such a path could reach
	 * a different API route than the one it names.
	 *
	 * @param string $path The path or reference to check.
	 *
	 * @return bool
	 */
	public static function hasDotSegment(string $path): bool {
		foreach (explode('/', $path) as $segment) {
			if ($segment === '.' || $segment === '..') {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate the configured values that reach a URL or a request header. The
	 * provider save calls this through credentials_provider_validate_config(),
	 * and every connection test and lookup calls it again before any request.
	 * Only values present and non-empty in $config are checked.
	 *
	 * @param array $config The provider configuration (plaintext).
	 *
	 * @return array<string,string> Field name => error message; empty when valid.
	 */
	public function validateConfig(array $config): array {
		$fields = $this->configFields();
		$errors = [];

		foreach ($this->urlFields() as $name) {
			$value = (string) $this->cfg($config, $name);

			if ($value !== '' && !self::validBaseUrl($value)) {
				$errors[$name] = __('The %s must be an https:// URL with a valid host and no user name, password, query or fragment.', $fields[$name]['friendly_name'] ?? $name);
			}
		}

		foreach ($this->headerFields() as $name) {
			if (self::hasControlCharacters((string) $this->cfg($config, $name))) {
				$errors[$name] = __('The %s must not contain control characters.', $fields[$name]['friendly_name'] ?? $name);
			}
		}

		foreach ($this->pathFields() as $name) {
			if (self::hasDotSegment((string) $this->cfg($config, $name))) {
				$errors[$name] = __('The %s must not contain \'.\' or \'..\' path segments.', $fields[$name]['friendly_name'] ?? $name);
			}
		}

		return $errors;
	}

	/**
	 * The first configuration error validateConfig() reports.
	 *
	 * @param array $config The decrypted provider configuration.
	 *
	 * @return string The error, or '' when the configuration is valid.
	 */
	protected function configError(array $config): string {
		$errors = $this->validateConfig($config);

		return $errors === [] ? '' : (string) reset($errors);
	}

	/**
	 * The configuration fields holding a base URL the operator types in. Each
	 * must pass validBaseUrl().
	 *
	 * @return list<string>
	 */
	protected function urlFields(): array {
		return [];
	}

	/**
	 * The configuration fields whose value is sent in a request header.
	 *
	 * @return list<string>
	 */
	protected function headerFields(): array {
		return [];
	}

	/**
	 * The configuration fields whose value is placed in a URL path.
	 *
	 * @return list<string>
	 */
	protected function pathFields(): array {
		return [];
	}

	/**
	 * Whether plain HTTP may be used to reach a host. Only the fixed instance
	 * metadata and container credential services the drivers build in code are
	 * reached over HTTP; every configured provider URL must be HTTPS.
	 *
	 * @param string $host The request host, as parse_url() returns it.
	 *
	 * @return bool
	 */
	private static function plainHttpAllowed(string $host): bool {
		$host = strtolower(trim($host, '[]'));

		if (in_array($host, ['localhost', 'metadata.google.internal', '::1', 'fd00:ec2::23'], true)) {
			return true;
		}

		return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false &&
			(str_starts_with($host, '127.') || str_starts_with($host, '169.254.'));
	}

	/**
	 * {@inheritDoc} Drivers that do not surface a bespoke reference label fall
	 * back to a generic one.
	 */
	public function referenceLabel(): string {
		return __('Secret Reference');
	}

	/**
	 * Read a single configuration value with a default, trimming strings so an
	 * accidentally padded endpoint or region does not break request building.
	 *
	 * @param array  $config  The decrypted provider configuration.
	 * @param string $key     The configuration field name.
	 * @param mixed  $default The value to return when the field is absent/empty.
	 *
	 * @return mixed
	 */
	protected function cfg(array $config, string $key, $default = '') {
		if (!isset($config[$key]) || $config[$key] === '') {
			return $default;
		}

		return is_string($config[$key]) ? trim($config[$key]) : $config[$key];
	}

	/**
	 * Whether a config flag rendered as a Cacti checkbox ('on'/'') is enabled.
	 * Only an absent key falls back to the default; an explicit empty value (an
	 * unchecked checkbox) is a deliberate false, so a disabled toggle is honoured.
	 *
	 * @param array  $config  The decrypted provider configuration.
	 * @param string $key     The configuration field name.
	 * @param bool   $default Value to use when the field is absent.
	 *
	 * @return bool
	 */
	protected function flag(array $config, string $key, bool $default = false): bool {
		if (!array_key_exists($key, $config)) {
			return $default;
		}

		$value = $config[$key];

		return $value === 'on' || $value === true || $value === '1' || $value === 1;
	}

	/**
	 * Split a stored reference into its store-side locator and an optional JSON
	 * key selector. The selector is the substring after the first '#'; it lets a
	 * single stored secret document expose several named values to different
	 * credential fields (for example 'kv/data/db#password').
	 *
	 * @param string $reference The stored reference.
	 *
	 * @return array A [string locator, string|null json_key] pair.
	 */
	protected function splitReference(string $reference): array {
		$reference = trim($reference);
		$hash      = strpos($reference, '#');

		if ($hash === false) {
			return [$reference, null];
		}

		$locator = substr($reference, 0, $hash);
		$json    = substr($reference, $hash + 1);

		return [trim($locator), $json === '' ? null : $json];
	}

	/**
	 * Common first half of fetchPayload() for the bearer-token REST stores:
	 * require a locator without dot segments, validate the configuration and
	 * obtain an access token.
	 *
	 * @param array    $config    The decrypted provider configuration.
	 * @param string   $locator   The reference without its '#key' selector.
	 * @param string   $missing   The error to return when no locator was given.
	 * @param callable $get_token Returns a [string|null token, string error] pair.
	 *
	 * @return array A [string|null token, string|null error] pair. On success the
	 *               token is a string and error is null; on any failure the token
	 *               is null and error is the message.
	 */
	protected function prepareFetch(array $config, string $locator, string $missing, callable $get_token): array {
		if ($locator === '') {
			return [null, $missing];
		}

		if (self::hasDotSegment($locator)) {
			return [null, __('The secret reference must not contain \'.\' or \'..\' path segments.')];
		}

		$invalid = $this->configError($config);

		if ($invalid !== '') {
			return [null, $invalid];
		}

		[$token, $err] = $get_token();

		if ($token === null) {
			return [null, $err];
		}

		return [$token, null];
	}

	/**
	 * Issue an authenticated JSON GET with a bearer token.
	 *
	 * @param array  $config The decrypted provider configuration.
	 * @param string $url    The absolute request URL.
	 * @param string $token  The access token.
	 *
	 * @return array The http() [status, body, error] triple.
	 */
	protected function bearerGet(array $config, string $url, string $token): array {
		return $this->http($config, 'GET', $url, ['Authorization: Bearer ' . $token, 'Accept: application/json']);
	}

	/**
	 * Turn a non-2xx answer from a bearer-token store into a message. Drivers
	 * override this to surface their store's error text.
	 *
	 * @param int    $status The HTTP status code.
	 * @param string $body   The response body.
	 *
	 * @return string
	 */
	protected function bearerError(int $status, string $body): string {
		return 'HTTP ' . $status;
	}

	/**
	 * Probe a bearer-token store with a GET, for the drivers' test() methods.
	 *
	 * @param array  $config  The decrypted provider configuration.
	 * @param string $url     The absolute URL that proves access.
	 * @param string $token   The access token.
	 * @param string $success The message to return when the store answers 2xx.
	 *
	 * @return array A [bool ok, string message] pair.
	 */
	protected function bearerProbe(array $config, string $url, string $token, string $success): array {
		[$status, $body, $herr] = $this->bearerGet($config, $url, $token);

		if ($status === null) {
			return [false, $herr];
		}

		if ($status >= 200 && $status < 300) {
			return [true, $success];
		}

		return [false, $this->bearerError($status, $body)];
	}

	/**
	 * Read a secret document from a bearer-token store for the drivers'
	 * fetchPayload() methods: GET the URL, map the transport and status
	 * failures, decode the JSON answer and let the driver pull the payload out
	 * of it.
	 *
	 * @param array    $config    The decrypted provider configuration.
	 * @param string   $url       The absolute URL of the secret.
	 * @param string   $token     The access token.
	 * @param string   $not_found The message for a 404.
	 * @param callable $extract   Receives the decoded answer (null when it was not
	 *                            JSON) and returns a [string|null payload, string error] pair.
	 *
	 * @return array A [bool ok, string|null payload, string error] triple.
	 */
	protected function bearerRead(array $config, string $url, string $token, string $not_found, callable $extract): array {
		[$status, $body, $herr] = $this->bearerGet($config, $url, $token);

		if ($status === null) {
			return [false, null, $herr];
		}

		if ($status === 404) {
			return [false, null, $not_found];
		}

		if ($status < 200 || $status >= 300) {
			return [false, null, $this->bearerError($status, $body)];
		}

		[$payload, $err] = $extract($this->decodeJson($body));

		if ($payload === null) {
			return [false, null, $err];
		}

		return [true, $payload, ''];
	}

	/**
	 * Select the final secret value from a store payload. When a JSON key was
	 * requested the payload is decoded and the key extracted; otherwise the raw
	 * payload is returned unchanged. A requested key that is missing - or a
	 * payload that is not the JSON object a key implies - is a hard error so a
	 * misconfiguration never silently resolves to the wrong value.
	 *
	 * @param string      $payload  The raw value returned by the store.
	 * @param string|null $json_key The optional key to extract.
	 *
	 * @return array A [bool ok, string|null value, string error] triple.
	 */
	protected function selectValue(string $payload, ?string $json_key): array {
		if ($json_key === null) {
			return [true, $payload, ''];
		}

		$decoded = json_decode($payload, true);

		if (!is_array($decoded)) {
			return [false, null, __('The stored secret is not a JSON object, so the \'%s\' key cannot be selected.', $json_key)];
		}

		$value = $decoded;

		// allow dotted paths into nested JSON objects
		foreach (explode('.', $json_key) as $segment) {
			if (!is_array($value) || !array_key_exists($segment, $value)) {
				return [false, null, __('The stored secret does not contain the \'%s\' key.', $json_key)];
			}

			$value = $value[$segment];
		}

		if (is_array($value)) {
			$value = json_encode($value);
		}

		return [true, (string) $value, ''];
	}

	/**
	 * Perform an HTTP request with cURL, applying the driver's shared TLS and
	 * timeout configuration. Returns the transport outcome without interpreting
	 * it; each driver maps status codes to success or a diagnostic. Plain HTTP
	 * is refused except to the fixed metadata services, a header holding a
	 * control character is refused, the connection must open within
	 * CONNECT_TIMEOUT seconds and a body over MAX_RESPONSE_BYTES is abandoned.
	 *
	 * @param array       $config  The decrypted provider configuration (tls_verify,
	 *                             ca_bundle, timeout are honoured when present).
	 * @param string      $method  The HTTP method.
	 * @param string      $url     The absolute request URL.
	 * @param array       $headers Header lines ('Name: value').
	 * @param string|null $body    Optional request body.
	 *
	 * @return array A [int|null status, string body, string error] triple;
	 *               status is null on a transport failure and error is set.
	 */
	protected function http(array $config, string $method, string $url, array $headers = [], ?string $body = null): array {
		if (!function_exists('curl_init')) {
			return [null, '', __('The PHP cURL extension is required to reach external secret providers.')];
		}

		if ($url === '' || $method === '') {
			return [null, '', __('The request to the secret provider has no URL or method.')];
		}

		$parts  = parse_url($url);
		$scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';

		if ($scheme !== 'http' && $scheme !== 'https') {
			return [null, '', __('Secret providers can only be reached over HTTP or HTTPS.')];
		}

		if (self::hasControlCharacters($url) || ($scheme === 'http' && !self::plainHttpAllowed((string) ($parts['host'] ?? '')))) {
			return [null, '', __('The secret provider URL is not allowed. Provider URLs must use HTTPS; plain HTTP is only used for the local instance metadata services.')];
		}

		foreach ($headers as $line) {
			if (self::hasControlCharacters($line)) {
				return [null, '', __('A request header for the secret provider contains control characters.')];
			}
		}

		/* TLS verification is on by default; it can be disabled only by an
		 * explicit 'tls_verify' => '' on drivers that expose the toggle, and a
		 * CA bundle path may pin verification to a private authority. An absent
		 * key keeps verification on; an explicit empty value turns it off. A
		 * configured bundle that cannot be read fails the request rather than
		 * falling back to the system store. */
		$verify  = $this->flag($config, 'tls_verify', true);
		$ca_path = (string) $this->cfg($config, 'ca_bundle_path', '');

		if ($verify && $ca_path !== '' && (!is_file($ca_path) || !is_readable($ca_path))) {
			return [null, '', __('The CA bundle \'%s\' does not exist or is not readable by the Cacti server.', $ca_path)];
		}

		$ch = curl_init();

		$timeout = (int) $this->cfg($config, 'timeout', static::DEFAULT_TIMEOUT);

		if ($timeout <= 0) {
			$timeout = static::DEFAULT_TIMEOUT;
		}

		$limit    = static::MAX_RESPONSE_BYTES;
		$received = '';
		$overflow = false;

		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min($timeout, static::CONNECT_TIMEOUT));
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verify);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);

		// collect the body here so a response over the limit aborts the transfer
		curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($handle, string $chunk) use (&$received, &$overflow, $limit): int {
			if (strlen($received) + strlen($chunk) > $limit) {
				$overflow = true;

				return 0;
			}

			$received .= $chunk;

			return strlen($chunk);
		});

		if ($verify && $ca_path !== '') {
			curl_setopt($ch, CURLOPT_CAINFO, $ca_path);
		}

		if ($headers !== []) {
			curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		}

		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}

		$response = curl_exec($ch);

		if ($overflow) {
			return [null, '', __('The secret provider response is larger than the %d byte limit.', $limit)];
		}

		if ($response === false) {
			$this->transportFailures++;

			$err = curl_error($ch);

			return [null, '', $err !== '' ? $err : __('The request to the secret provider failed.')];
		}

		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

		return [$status, $received, ''];
	}

	/**
	 * Decode a JSON response body into an array, tolerating an empty body.
	 *
	 * @param string $body The raw response body.
	 *
	 * @return array|null The decoded array, or null when the body is not a JSON
	 *                    object/array.
	 */
	protected function decodeJson(string $body): ?array {
		if (trim($body) === '') {
			return [];
		}

		$decoded = json_decode($body, true);

		return is_array($decoded) ? $decoded : null;
	}
}
