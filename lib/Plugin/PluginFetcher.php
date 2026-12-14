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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Plugin;

require_once __DIR__ . '/PluginArchive.php';

/**
 * Talks to the plugin repository API.
 *
 * API calls (repository lists, releases and file contents) go through
 * cacti_http(), which pins the resolved address and refuses private targets.
 *
 * Archive downloads cannot use cacti_http() yet. GitHub answers the tarball
 * endpoint with a redirect to codeload.github.com, and cacti_http() neither
 * follows redirects nor reports the Location header. download() therefore
 * keeps its own cURL transfer, held to the same rules: HTTPS only, the address
 * checked and pinned on every hop, at most one redirect to the same host or
 * codeload.github.com, the access token sent only to the configured host, and
 * a size cap enforced while the body arrives.
 *
 * TODO: switch download() to cacti_http() once it gains the agreed
 * max_redirects, allowed_schemes and max_bytes options.
 */
final class PluginFetcher {
	/** Largest API response accepted, in bytes. */
	public const MAX_JSON_BYTES = 8388608;

	/** Seconds allowed for one API request. */
	public const API_TIMEOUT = 30;

	/** Seconds allowed for one archive download. */
	public const DOWNLOAD_TIMEOUT = 120;

	/** The GitHub REST API version the requests are written against. */
	public const API_VERSION = '2022-11-28';

	private const REDIRECTS = [301, 302, 303, 307, 308];

	private \Closure $http;
	private \Closure $resolver;
	private bool $allowHttp;
	private string $token;

	/**
	 * @param \Closure|null $http          Replaces cacti_http() for API calls.
	 * @param \Closure|null $resolver      Replaces cacti_http_resolve_safe_ips() for downloads.
	 * @param bool|null     $allowHttp     Allow plain HTTP, null to read the github_allow_http setting.
	 * @param string|null   $token         The access token, null to read the github_access_token setting.
	 * @param list<string>  $redirectHosts Hosts a download may be redirected to besides its own.
	 * @param int           $maxBytes      The largest archive accepted, in bytes.
	 */
	public function __construct(?\Closure $http = null, ?\Closure $resolver = null, ?bool $allowHttp = null, ?string $token = null, private array $redirectHosts = ['codeload.github.com'], private int $maxBytes = PluginArchive::MAX_ARCHIVE_BYTES) {
		$this->http      = $http ?? cacti_http(...);
		$this->resolver  = $resolver ?? cacti_http_resolve_safe_ips(...);
		$this->allowHttp = $allowHttp ?? read_config_option('github_allow_http') === 'on';
		$this->token     = $token ?? (string) read_config_option('github_access_token');
	}

	/**
	 * The request headers for the repository API.
	 *
	 * @param bool $authorize Whether to send the access token.
	 *
	 * @return list<string> Header lines.
	 */
	public function headers(bool $authorize = true) : array {
		$headers = [
			'Accept: application/vnd.github+json',
			'X-GitHub-Api-Version: ' . self::API_VERSION,
			'User-Agent: CactiServer ' . CACTI_VERSION,
		];

		if ($authorize && $this->token !== '') {
			$headers[] = 'Authorization: Bearer ' . $this->token;
		}

		return $headers;
	}

	/**
	 * Calls the repository API.
	 *
	 * @param string $url The API URL.
	 *
	 * @return array{status: int, body: string, error: string} The response; error is empty on success.
	 */
	public function request(string $url) : array {
		if (!$this->schemeAllowed($url)) {
			return ['status' => 0, 'body' => '', 'error' => 'The repository URL must use HTTPS'];
		}

		$result = ($this->http)('GET', $url, ['headers' => $this->headers(self::sendsToken(self::origin($url), $url)), 'timeout' => self::API_TIMEOUT]);
		$status = (int) ($result['status'] ?? 0);
		$body   = (string) ($result['body'] ?? '');

		if (strlen($body) > self::MAX_JSON_BYTES) {
			return ['status' => $status, 'body' => '', 'error' => 'The response exceeds the size limit'];
		}

		// An API error status still carries a JSON body the caller reads, so
		// only a failed transfer is reported as an error here.
		$error = $status === 0 ? (string) ($result['error'] ?? 'Request failed') : '';

		return ['status' => $status, 'body' => $body, 'error' => $error];
	}

	/**
	 * Downloads a plugin archive, following at most one redirect.
	 *
	 * @param string $url The archive URL.
	 *
	 * @return array{status: int, body: string, error: string} The response; error is empty on success.
	 */
	public function download(string $url) : array {
		$origin = self::origin($url);
		$result = $this->hop($url, $origin, true);

		if (in_array($result['status'], self::REDIRECTS, true) && $result['location'] !== '') {
			$target = self::absolute($result['location'], $url);

			if (self::downgrades($url, $target)) {
				return ['status' => 0, 'body' => '', 'error' => 'Redirect from HTTPS to HTTP refused'];
			}

			$result = $this->hop($target, $origin, false);
		}

		if ($result['error'] === '' && ($result['status'] < 200 || $result['status'] >= 300)) {
			$result['error'] = 'HTTP ' . $result['status'];
		}

		return ['status' => $result['status'], 'body' => $result['error'] === '' ? $result['body'] : '', 'error' => $result['error']];
	}

	/**
	 * Checks one download target and transfers it.
	 *
	 * @param string $url    The target URL.
	 * @param string $origin The origin of the first request, from origin().
	 * @param bool   $first  Whether this is the first request rather than the redirect.
	 *
	 * @return array{status: int, body: string, error: string, location: string} The response.
	 */
	private function hop(string $url, string $origin, bool $first) : array {
		$host   = strtolower((string) parse_url($url, PHP_URL_HOST));
		$same   = self::origin($url) === $origin;
		$error  = $this->targetError($url, $first || $same || in_array($host, $this->redirectHosts, true));

		// Resolve once and pin the transfer to exactly these addresses.
		$addresses = $error === '' ? array_values((array) ($this->resolver)($host)) : [];

		if ($error === '' && $addresses === []) {
			$error = 'Target host resolves to a disallowed address';
		}

		if ($error !== '') {
			return ['status' => 0, 'body' => '', 'error' => $error, 'location' => ''];
		}

		return $this->transfer($url, $addresses, self::sendsToken($origin, $url));
	}

	/**
	 * Whether a request may carry the access token.
	 *
	 * The token goes only to the exact origin it was configured for, and
	 * never over plain HTTP.
	 *
	 * @param string $origin The origin of the first request, from origin().
	 * @param string $url    The request URL.
	 *
	 * @return bool True when the token may be sent.
	 */
	public static function sendsToken(string $origin, string $url) : bool {
		return self::origin($url) === $origin && str_starts_with($origin, 'https://');
	}

	/**
	 * Whether a redirect leaves HTTPS, which is refused even for a lab mirror.
	 *
	 * @param string $from The URL that redirected.
	 * @param string $to   The redirect target.
	 *
	 * @return bool True when $from is HTTPS and $to is not.
	 */
	public static function downgrades(string $from, string $to) : bool {
		return strtolower((string) parse_url($from, PHP_URL_SCHEME)) === 'https' && strtolower((string) parse_url($to, PHP_URL_SCHEME)) !== 'https';
	}

	/**
	 * Returns the scheme, host and effective port of a URL.
	 *
	 * @param string $url The URL.
	 *
	 * @return string The origin, such as 'https://api.github.com:443'.
	 */
	public static function origin(string $url) : string {
		$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
		$port   = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);

		return $scheme . '://' . strtolower((string) parse_url($url, PHP_URL_HOST)) . ':' . $port;
	}

	/**
	 * Explains why a download target is refused.
	 *
	 * @param string $url         The target URL.
	 * @param bool   $hostAllowed Whether the host may be contacted on this hop.
	 *
	 * @return string The reason, or an empty string when the target is allowed.
	 */
	private function targetError(string $url, bool $hostAllowed) : string {
		$parts = parse_url($url);

		if ($parts === false || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
			return 'Invalid URL';
		}

		if (!$this->schemeAllowed($url)) {
			return 'The repository URL must use HTTPS';
		}

		return $hostAllowed ? '' : 'Redirect to an unexpected host';
	}

	/**
	 * Whether a URL uses a scheme this fetcher may use.
	 *
	 * @param string $url The URL.
	 *
	 * @return bool True for HTTPS, and for HTTP when the administrator allowed it.
	 */
	private function schemeAllowed(string $url) : bool {
		$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

		return $scheme === 'https' || ($scheme === 'http' && $this->allowHttp);
	}

	/**
	 * Runs one cURL transfer pinned to the checked addresses.
	 *
	 * @param string       $url       The target URL.
	 * @param list<string> $addresses The checked addresses of its host.
	 * @param bool         $authorize Whether to send the access token.
	 *
	 * @return array{status: int, body: string, error: string, location: string} The response.
	 */
	private function transfer(string $url, array $addresses, bool $authorize) : array {
		$host    = (string) parse_url($url, PHP_URL_HOST);
		$https   = strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
		$port    = (int) (parse_url($url, PHP_URL_PORT) ?? ($https ? 443 : 80));
		$resolve = [];

		/** @var \ArrayObject<string, mixed> $state */
		$state = new \ArrayObject(['location' => '', 'exceeded' => false]);

		foreach ($addresses as $address) {
			$resolve[] = cacti_http_bracket_ipv6($host) . ':' . $port . ':' . cacti_http_bracket_ipv6($address);
		}

		$protocols = $https ? CURLPROTO_HTTPS : CURLPROTO_HTTP;

		$ch = curl_init();

		curl_setopt_array($ch, [
			CURLOPT_URL              => $url,
			CURLOPT_RETURNTRANSFER   => true,
			CURLOPT_FOLLOWLOCATION   => false,
			CURLOPT_PROTOCOLS        => $protocols,
			CURLOPT_REDIR_PROTOCOLS  => $protocols,
			CURLOPT_SSL_VERIFYPEER   => true,
			CURLOPT_SSL_VERIFYHOST   => 2,
			CURLOPT_RESOLVE          => $resolve,
			CURLOPT_TIMEOUT          => self::DOWNLOAD_TIMEOUT,
			CURLOPT_CONNECTTIMEOUT   => 10,
			CURLOPT_MAXFILESIZE      => $this->maxBytes,
			CURLOPT_HTTPHEADER       => $this->headers($authorize),
			CURLOPT_NOPROGRESS       => false,
			CURLOPT_XFERINFOFUNCTION => self::sizeGuard($state, $this->maxBytes),
			CURLOPT_HEADERFUNCTION   => self::locationRecorder($state),
			// A proxy would resolve the host itself and bypass the pinned addresses.
			CURLOPT_PROXY            => '',
		]);

		$body   = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$error  = curl_error($ch);
		$errno  = curl_errno($ch);

		curl_close($ch);

		if ($state['exceeded'] === true || $errno === CURLE_FILESIZE_EXCEEDED) {
			return ['status' => $status, 'body' => '', 'error' => 'The archive exceeds the size limit', 'location' => ''];
		}

		if (!is_string($body)) {
			return ['status' => $status, 'body' => '', 'error' => $error !== '' ? $error : 'Request failed', 'location' => ''];
		}

		return ['status' => $status, 'body' => $body, 'error' => '', 'location' => (string) $state['location']];
	}

	/**
	 * A cURL progress callback that abandons a transfer past a size.
	 *
	 * @param \ArrayObject<string, mixed> $state Receives 'exceeded'.
	 * @param int                         $limit The largest body accepted, in bytes.
	 *
	 * @return \Closure The callback.
	 */
	public static function sizeGuard(\ArrayObject $state, int $limit) : \Closure {
		return static function (mixed $ch, int $total, int $received) use ($state, $limit) : int {
			if ($total > $limit || $received > $limit) {
				$state['exceeded'] = true;

				return 1;
			}

			return 0;
		};
	}

	/**
	 * A cURL header callback that records the Location header.
	 *
	 * @param \ArrayObject<string, mixed> $state Receives 'location'.
	 *
	 * @return \Closure The callback.
	 */
	public static function locationRecorder(\ArrayObject $state) : \Closure {
		return static function (mixed $ch, string $line) use ($state) : int {
			if (stripos($line, 'location:') === 0) {
				$state['location'] = trim(substr($line, 9));
			}

			return strlen($line);
		};
	}

	/**
	 * Resolves a Location header against the URL that returned it.
	 *
	 * @param string $location The Location header value.
	 * @param string $base     The URL that returned it.
	 *
	 * @return string The absolute URL, or an empty string when it cannot be resolved.
	 */
	public static function absolute(string $location, string $base) : string {
		if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
			return $location;
		}

		if (!str_starts_with($location, '/') || str_starts_with($location, '//')) {
			return '';
		}

		$parts = parse_url($base);

		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
			return '';
		}

		$port = isset($parts['port']) ? ':' . $parts['port'] : '';

		return $parts['scheme'] . '://' . $parts['host'] . $port . $location;
	}
}
