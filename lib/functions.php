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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

require_once __DIR__ . '/remote_agent_transport.php';
require_once __DIR__ . '/client_address.php';
require_once __DIR__ . '/ip.php';
require_once __DIR__ . '/CactiDate.php';

/**
 * Performs an SSRF-hardened outbound HTTP request. The guarded Guzzle client
 * handles ordinary requests. Poller limits and fractional or expired timeouts use cacti_http_multi().
 *
 * Every outbound fetch of an admin-supplied URL (OpenID discovery documents,
 * JWKS, userinfo, token endpoints, etc.) must go through this function rather
 * than raw curl/file_get_contents. It forces TLS peer verification, refuses
 * redirects unless asked to follow them, and rejects hosts that resolve to
 * loopback/private/link-local/reserved address space so a configured URL
 * cannot be abused to reach internal services.
 *
 * @param string $method  HTTP method, e.g. 'GET' or 'POST'.
 * @param string $url     The absolute http(s) URL to fetch.
 * @param array  $options Optional: 'body' (string), 'headers' (array of 'Name: value'
 *                        strings), 'timeout' (seconds for the whole request including
 *                        redirects, fractions allowed, default 10), 'allowed_hosts'
 *                        (array restricting the request to those hostnames only),
 *                        'private_network_origins' (origins explicitly allowed to use
 *                        private or loopback addresses, rechecked at each hop),
 *                        'max_redirects' (int, default 0), 'max_bytes' (int, abandon
 *                        bodies larger than this; a request without any of the
 *                        poller options stops at 16 MiB), 'deadline' (microtime(true) value the
 *                        request may not run past, whatever its timeout) and
 *                        'blocked_subnets' (list of CIDR ranges refused instead of all
 *                        non-public space). See
 *                        cacti_http_multi() for how redirects and subnets are handled.
 *
 * @return array{success: bool, status: int, body: string, error: string}
 */
function cacti_http(string $method, string $url, array $options = []) : array {
	// Poller options need the multi transport's per-hop checks and shared deadline.
	$timeout = (float) ($options['timeout'] ?? 10);

	if (isset($options['max_redirects']) || isset($options['max_bytes']) || isset($options['deadline'])
		|| isset($options['blocked_subnets']) || $timeout <= 0 || $timeout !== (float) (int) $timeout) {
		return cacti_http_multi([['method' => $method, 'url' => $url, 'options' => $options]])[0];
	}

	if ($url === '' || $method === '') {
		return ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Invalid URL'];
	}

	$parts = parse_url($url);

	if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
		return ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Invalid URL'];
	}

	$scheme = strtolower($parts['scheme']);

	if (!in_array($scheme, ['https', 'http'], true)) {
		return ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Unsupported URL scheme'];
	}

	if (isset($options['allowed_hosts']) && !in_array($parts['host'], $options['allowed_hosts'], true)) {
		return ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Host not allowed'];
	}

	$headers = [];

	foreach ($options['headers'] ?? [] as $line) {
		[$name, $value] = array_pad(explode(':', (string) $line, 2), 2, '');

		// A line with a colon and no value was never sent, so it is skipped here too.
		if (trim($name) !== '' && trim($value) !== '') {
			$headers[trim($name)][] = trim($value);
		}
	}

	// Without a max_bytes option a response is still held to a default size.
	$sink = new Cacti\Http\BoundedSink(Cacti\Http\ClientFactory::MAX_BYTES);

	$request = [
		GuzzleHttp\RequestOptions::TIMEOUT          => (int) ($options['timeout'] ?? Cacti\Http\ClientFactory::TIMEOUT),
		Cacti\Http\ClientFactory::PRIVATE_ORIGINS   => $options['private_network_origins'] ?? [],
		GuzzleHttp\RequestOptions::SINK             => $sink,
		GuzzleHttp\RequestOptions::ON_HEADERS       => $sink->checkDeclaredLength(...),
	];

	if (isset($options['body'])) {
		$request[GuzzleHttp\RequestOptions::BODY] = (string) $options['body'];

		// A body sent without a type has always gone out as a form post.
		if (!array_key_exists('content-type', array_change_key_case($headers, CASE_LOWER))) {
			$headers['Content-Type'][] = 'application/x-www-form-urlencoded';
		}
	}

	$request[GuzzleHttp\RequestOptions::HEADERS] = $headers;

	try {
		$response = Cacti\Http\ClientFactory::shared()->request(strtoupper($method), $url, $request);
	} catch (Cacti\Http\UnsafeTargetException $e) {
		return ['success' => false, 'status' => 0, 'body' => '', 'error' => $e->getMessage()];
	} catch (InvalidArgumentException $e) {
		// The library's message quotes the URL or header it rejected, which
		// can hold a credential.
		return ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Invalid request'];
	} catch (GuzzleHttp\Exception\GuzzleException $e) {
		if ($sink->exceeded()) {
			return ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Response exceeds ' . Cacti\Http\ClientFactory::MAX_BYTES . ' bytes'];
		}

		// Report cURL's own error text. The exception message adds the full
		// request URL, query string included.
		$context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
		$error   = is_string($context['error'] ?? null) ? $context['error'] : '';

		return ['success' => false, 'status' => 0, 'body' => '', 'error' => $error !== '' ? $error : 'Request failed'];
	} catch (RuntimeException $e) {
		return ['success' => false, 'status' => 0, 'body' => '', 'error' => $e->getMessage()];
	}

	$status = $response->getStatusCode();

	return [
		'success' => $status >= 200 && $status < 300,
		'status'  => $status,
		'body'    => (string) $response->getBody(),
		'error'   => $status >= 300 ? 'HTTP ' . $status : ''
	];
}

/**
 * Performs several SSRF-hardened HTTP requests with up to $concurrency in flight.
 *
 * Each request takes the cacti_http() options and is checked the same way.
 * Redirects are only followed when 'max_redirects' is above 0 and the method
 * is GET or HEAD; every hop repeats the scheme, allowed_hosts and destination
 * checks before it connects.  URL credentials and caller headers are only
 * sent while the hop stays on the original scheme, host and port; a hop to
 * another origin keeps only the Accept, Accept-Language and User-Agent
 * headers.  'blocked_subnets' is for callers such as the HTTP poller
 * that must reach private networks: only addresses inside those ranges are
 * refused, so the list has to spell out IPv4-mapped and NAT64 forms itself.
 *
 * A request may name a 'group', such as the device it polls.  When
 * $group_concurrency is above 0 no group has more than that many transfers
 * in flight, so one caller can fetch for many devices at once without
 * sending any single device more requests than it would get on its own.
 * Requests without a group share one.
 *
 * @param array<array-key, array{method: string, url: string, options?: array<string, mixed>, group?: array-key}> $requests
 * @param int                                                                                                     $concurrency       upper bound on transfers in flight
 * @param int                                                                                                     $group_concurrency upper bound on transfers in flight per group, 0 for none
 *
 * @return array<array-key, array{success: bool, status: int, body: string, error: string}> results keyed like $requests
 */
function cacti_http_multi(array $requests, int $concurrency = 1, int $group_concurrency = 0) : array {
	$results       = [];
	$queue         = [];
	$in_group      = [];
	$pending       = [];
	$dns           = (object) ['loop' => new \React\EventLoop\StreamSelectLoop()];
	$dns->resolver = cacti_http_dns_resolver($dns->loop);
	$dns->search   = cacti_http_dns_search_config();

	foreach ($requests as $key => $request) {
		$options = $request['options'] ?? [];

		$transfer = new stdClass();

		$transfer->key         = $key;
		$transfer->method      = strtoupper($request['method']);
		$transfer->url         = $request['url'];
		$transfer->origin      = cacti_http_origin($request['url']);
		$transfer->options     = $options;
		$transfer->deadline    = null;
		$transfer->redirects   = 0;
		$transfer->credentials = null;
		$transfer->handle      = null;
		$transfer->body        = '';
		$transfer->error       = '';
		$transfer->group       = $request['group'] ?? '';
		$transfer->dns         = $dns;
		$transfer->dnsHost     = null;
		$transfer->dnsIps      = null;
		$transfer->dnsQueries  = [];

		$queue[$transfer->group][] = $transfer;
	}

	$multi  = curl_multi_init();
	$active = [];

	try {
		while ($queue !== [] || $active !== [] || $pending !== []) {
			while (count($active) + count($pending) < max(1, $concurrency) && $queue !== []) {
				$transfer = null;

				foreach (array_keys($queue) as $group) {
					if ($group_concurrency < 1 || ($in_group[$group] ?? 0) < $group_concurrency) {
						$transfer = array_shift($queue[$group]);

						if ($queue[$group] === []) {
							unset($queue[$group]);
						}

						break;
					}
				}

				// every group that still has work queued is at its limit
				if ($transfer === null) {
					break;
				}

				$error = cacti_http_start($multi, $transfer);

				if ($error !== '') {
					$results[$transfer->key] = ['success' => false, 'status' => 0, 'body' => '', 'error' => $error];
				} else {
					if ($transfer->handle === null) {
						$pending[$transfer->key] = $transfer;
					} else {
						$active[spl_object_id($transfer->handle)] = $transfer;
					}
					$in_group[$transfer->group]               = ($in_group[$transfer->group] ?? 0) + 1;
				}
			}

			if ($pending !== []) {
				// Give DNS a bounded event-loop slice while curl transfers keep progressing.
				$dns->loop->addTimer(0.01, static function () use ($dns) { $dns->loop->stop(); });
				$dns->loop->run();

				foreach ($pending as $key => $transfer) {
					$error = '';

					if (microtime(true) >= $transfer->deadline) {
						$error = 'Timed out';
					} elseif ($transfer->dnsIps === null) {
						continue;
					} else {
						$error = cacti_http_start($multi, $transfer);
					}

					unset($pending[$key]);

					foreach ($transfer->dnsQueries as $query) {
						$query->cancel();
					}
					$transfer->dnsQueries = [];

					if ($error !== '') {
						$results[$key] = ['success' => false, 'status' => 0, 'body' => '', 'error' => $error];
						$in_group[$transfer->group]--;
					} else {
						$active[spl_object_id($transfer->handle)] = $transfer;
					}
				}
			}

			if ($active === []) {
				continue;
			}

			do {
				$status = curl_multi_exec($multi, $running);
			} while ($status === CURLM_CALL_MULTI_PERFORM);

			$settled = false;

			while (($info = curl_multi_info_read($multi)) !== false) {
				$settled  = true;
				$id       = spl_object_id($info['handle']);
				$transfer = $active[$id];

				unset($active[$id]);
				curl_multi_remove_handle($multi, $info['handle']);

				$result = cacti_http_finish($multi, $transfer, $info['result']);

				if ($result === null) {
					if ($transfer->handle === null) {
						$pending[$transfer->key] = $transfer;
					} else {
						$active[spl_object_id($transfer->handle)] = $transfer;
					}
				} else {
					$results[$transfer->key] = $result;

					$in_group[$transfer->group]--;
				}
			}

			// a multi handle that stops running without reporting its transfers would otherwise spin
			if (!$settled && ($status !== CURLM_OK || $running === 0)) {
				foreach ($active as $transfer) {
					curl_multi_remove_handle($multi, $transfer->handle);

					$results[$transfer->key] = ['success' => false, 'status' => 0, 'body' => '', 'error' => 'Request did not complete'];
					$in_group[$transfer->group]--;
				}

				$active = [];
			} elseif (!$settled) {
				curl_multi_select($multi, $pending !== [] ? 0.01 : 0.25);
			}
		}
	} finally {
		foreach ($pending as $transfer) {
			foreach ($transfer->dnsQueries as $query) {
				$query->cancel();
			}
		}

		foreach ($active as $transfer) {
			curl_multi_remove_handle($multi, $transfer->handle);
		}

		curl_multi_close($multi);
	}

	$ordered = [];

	foreach (array_keys($requests) as $key) {
		$ordered[$key] = $results[$key];
	}

	return $ordered;
}

/**
 * Validates the current hop of a cacti_http_multi() transfer and adds it to the multi handle.
 *
 * @param CurlMultiHandle $multi    the multi handle the transfer runs on
 * @param stdClass        $transfer transfer state built by cacti_http_multi()
 *
 * @return string '' once the hop is running, otherwise the reason it was refused
 */
function cacti_http_start(CurlMultiHandle $multi, stdClass $transfer) : string {
	$url     = $transfer->url;
	$options = $transfer->options;

	if ($url === '' || $transfer->method === '') {
		return 'Invalid URL';
	}

	$parts = parse_url($url);

	if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
		return 'Invalid URL';
	}

	$scheme = strtolower($parts['scheme']);

	if (!in_array($scheme, ['https', 'http'], true)) {
		return 'Unsupported URL scheme';
	}

	if (isset($options['allowed_hosts']) && !in_array($parts['host'], $options['allowed_hosts'], true)) {
		return 'Host not allowed';
	}

	// DNS and all redirects share the budget, beginning when this request leaves the queue.
	if ($transfer->deadline === null) {
		$transfer->deadline = microtime(true) + (float) ($options['timeout'] ?? 10);

		// a caller's overall deadline, such as the end of a polling interval, also cuts it short
		if (isset($options['deadline'])) {
			$transfer->deadline = min($transfer->deadline, (float) $options['deadline']);
		}
	}

	if (microtime(true) >= $transfer->deadline) {
		return 'Timed out';
	}

	if ($transfer->dnsHost !== $parts['host']) {
		$transfer->dnsHost       = $parts['host'];
		$transfer->dnsCandidates = cacti_http_dns_candidates($parts['host'], $transfer->dns->search);
		$transfer->dnsCandidate  = 0;
		cacti_http_resolve_async($transfer);
	}

	if ($transfer->dnsIps === null) {
		return ''; // queued DNS; no connection can start until every address has been checked
	}

	$allowPrivate = in_array(cacti_http_origin($url), $options['private_network_origins'] ?? [], true);
	$safeIps      = cacti_http_validate_ips($transfer->dnsIps, $options['blocked_subnets'] ?? null, $allowPrivate);

	if (empty($safeIps)) {
		return 'Target host resolves to a disallowed address';
	}

	$remaining = (int) floor(($transfer->deadline - microtime(true)) * 1000);

	if ($remaining <= 0) {
		return 'Timed out';
	}

	$port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

	// Pin the connection to the address(es) just validated via CURLOPT_RESOLVE,
	// so curl's own DNS lookup at connect time cannot return a different
	// (private/loopback) address than the one already checked above - the
	// classic SSRF-via-DNS-rebinding bypass of a separate preflight check.
	// TLS hostname/certificate verification below still runs against
	// $parts['host'], unaffected by which address it is pinned to.  Every
	// address goes in one entry: a later entry for the same host and port
	// replaces an earlier one, which would leave only the last address.
	$resolve = [cacti_http_bracket_ipv6($parts['host']) . ':' . $port . ':' . implode(',', array_map('cacti_http_bracket_ipv6', $safeIps))];

	$sameOrigin = cacti_http_origin($url) === $transfer->origin;
	$headers    = $options['headers'] ?? [];

	// a caller header can carry a secret under any name (X-Api-Key, Private-Token,
	// Proxy-Authorization), so a new origin only gets the content-negotiation ones
	if (!$sameOrigin) {
		$headers = array_values(array_filter($headers, static function ($header) {
			return preg_match('/^\s*(accept|accept-language|user-agent)\s*:/i', $header) === 1;
		}));
	}

	$ch = curl_init();

	curl_setopt_array($ch, [
		CURLOPT_URL               => $url,
		CURLOPT_CUSTOMREQUEST     => $transfer->method,
		CURLOPT_NOBODY            => $transfer->method === 'HEAD',
		CURLOPT_FOLLOWLOCATION    => false,
		CURLOPT_SSL_VERIFYPEER    => true,
		CURLOPT_SSL_VERIFYHOST    => 2,
		CURLOPT_RESOLVE           => $resolve,
		CURLOPT_TIMEOUT_MS        => $remaining,
		CURLOPT_CONNECTTIMEOUT_MS => min($remaining, 5000),
		CURLOPT_NOSIGNAL          => true,
		CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		CURLOPT_REDIR_PROTOCOLS   => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		CURLOPT_WRITEFUNCTION     => static function ($ch, string $data) use ($transfer) : int {
			$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

			// the body of a redirect that will be followed is never returned
			if ($status >= 300 && $status < 400 && in_array($transfer->method, ['GET', 'HEAD'], true) && $transfer->redirects < (int) ($transfer->options['max_redirects'] ?? 0)) {
				return strlen($data);
			}

			if (isset($transfer->options['max_bytes']) && strlen($transfer->body) + strlen($data) > $transfer->options['max_bytes']) {
				$transfer->error = 'Response exceeds ' . $transfer->options['max_bytes'] . ' bytes';

				return 0;
			}

			$transfer->body .= $data;

			return strlen($data);
		},
	]);

	if ($transfer->redirects > 0 && $sameOrigin && $transfer->credentials !== null) {
		curl_setopt($ch, CURLOPT_USERPWD, $transfer->credentials);
	}

	// compressed bodies are only accepted under a size cap, which counts decoded bytes,
	// so a small gzip reply cannot expand without limit in a caller that set none
	if (isset($options['max_bytes'])) {
		curl_setopt($ch, CURLOPT_ENCODING, '');
	}

	if (isset($options['body']) && $transfer->redirects === 0) {
		curl_setopt($ch, CURLOPT_POSTFIELDS, $options['body']);
	}

	if (!empty($headers)) {
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
	}

	$transfer->handle = $ch;
	$transfer->body   = '';

	curl_multi_add_handle($multi, $ch);

	return '';
}

/**
 * Settles a finished hop: returns its result, or starts the next hop of a redirect.
 *
 * @param CurlMultiHandle $multi    the multi handle the transfer runs on
 * @param stdClass        $transfer transfer state built by cacti_http_multi()
 * @param int             $code     the CURLE_* code curl reported for the hop
 *
 * @return array{success: bool, status: int, body: string, error: string}|null null while a redirect hop is in flight
 */
function cacti_http_finish(CurlMultiHandle $multi, stdClass $transfer, int $code) : ?array {
	$ch     = $transfer->handle;
	$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

	if ($transfer->error !== '') {
		return ['success' => false, 'status' => $status, 'body' => '', 'error' => $transfer->error];
	}

	if ($code === CURLE_OPERATION_TIMEDOUT) {
		return ['success' => false, 'status' => $status, 'body' => '', 'error' => 'Timed out'];
	}

	if ($code !== CURLE_OK) {
		$error = curl_error($ch);

		return ['success' => false, 'status' => $status, 'body' => '', 'error' => $error !== '' ? $error : 'Request failed'];
	}

	$location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);

	if ($status >= 300 && $status < 400 && $location !== '' && (int) ($transfer->options['max_redirects'] ?? 0) > 0) {
		if (!in_array($transfer->method, ['GET', 'HEAD'], true)) {
			return ['success' => false, 'status' => $status, 'body' => $transfer->body, 'error' => 'HTTP ' . $status];
		}

		if ($transfer->redirects >= (int) $transfer->options['max_redirects']) {
			return ['success' => false, 'status' => $status, 'body' => '', 'error' => 'Too many redirects'];
		}

		if ($transfer->redirects === 0) {
			$parts = parse_url($transfer->url);

			if (isset($parts['user'])) {
				$transfer->credentials = rawurldecode($parts['user']) . ':' . rawurldecode($parts['pass'] ?? '');
			}
		}

		$transfer->redirects++;

		// credentials ride on the original origin only, never inside a redirect target
		$transfer->url = (string) preg_replace('~^([a-z][a-z0-9+.-]*://)[^/?#@]*@~i', '$1', $location);

		$transfer->handle  = null;
		$transfer->dnsHost = null; // every redirect gets fresh resolution and validation
		$error             = cacti_http_start($multi, $transfer);

		return $error === '' ? null : ['success' => false, 'status' => 0, 'body' => '', 'error' => $error];
	}

	return [
		'success' => $status >= 200 && $status < 300,
		'status'  => $status,
		'body'    => $transfer->body,
		'error'   => $status >= 300 ? 'HTTP ' . $status : ''
	];
}

/**
 * Normalizes a URL to its origin: lowercase scheme and host, and an explicit
 * port. cacti_http() compares a request's origin with this form of the
 * origins a caller allows to use private addresses.
 *
 * @param string $url An absolute http(s) URL.
 *
 * @return string The origin, e.g. "https://idp.example.test:443", or '' when
 *                $url has no http(s) scheme or no host.
 */
function cacti_http_origin(string $url) : string {
	return Cacti\Http\AddressGuard::origin($url);
}

/**
 * Tells whether an address is in private (RFC 1918 or IPv6 unique local) or
 * loopback space. Link-local space, which holds cloud metadata services, and
 * other reserved space are not included, nor is fd00:ec2::/32, the unique
 * local range of the AWS instance metadata service.
 *
 * @param string $ip An IPv4 or IPv6 address.
 *
 * @return bool True for a private or loopback address.
 */
function cacti_http_private_network_address(string $ip) : bool {
	return Cacti\Http\AddressGuard::isPrivateNetworkAddress($ip);
}

/**
 *
 * Resolves a hostname (or validates an IP literal) once and returns its
 * addresses only when every one of them is allowed - by default never
 * loopback/private/link-local/reserved space, or with $blockedSubnets never
 * inside those ranges. Used both to decide whether cacti_http() may proceed
 * and, via CURLOPT_RESOLVE, to pin the connection to these exact addresses so
 * a second, independent DNS lookup at connect time cannot substitute a
 * different (unsafe) address (DNS rebinding).
 *
 * Names are looked up through the system resolver as well as DNS so entries
 * in /etc/hosts, which monitored devices often rely on, are checked too.
 *
 * @param string            $host         The hostname or IP literal from the target URL.
 * @param bool|list<string> $allowPrivate True allows private origins. A list specifies denied poller subnets.
 *
 * @return string[] The resolved addresses, or [] if none/any is unsafe.
 */
function cacti_http_resolve_safe_ips(string $host, bool|array $allowPrivate = false) : array {
	// parse_url() can hand back an IPv6 literal wrapped in [brackets]; strip
	// them for validation/DNS purposes, they get re-added (where curl
	// requires them) when building the CURLOPT_RESOLVE entry below.
	$bareHost = trim($host, '[]');

	$ips = filter_var($bareHost, FILTER_VALIDATE_IP) ? [$bareHost] : cacti_http_system_ips($bareHost);

	return cacti_http_validate_ips($ips, is_array($allowPrivate) ? $allowPrivate : null, $allowPrivate === true);
}

/**
 * Looks a name up through PHP's blocking DNS and system resolver functions.
 *
 * @param string $host A hostname without brackets.
 *
 * @return list<string> Every address found, unvalidated.
 */
function cacti_http_system_ips(string $host) : array {
	$records = @dns_get_record($host, DNS_A + DNS_AAAA);

	$ips = is_array($records) ? array_map(static function ($record) {
		return $record['ip'] ?? ($record['ipv6'] ?? null);
	}, $records) : [];

	$system = @gethostbynamel($host);

	if (is_array($system)) {
		$ips = array_merge($ips, $system);
	}

	return array_values(array_unique(array_filter($ips)));
}

/** Validate every resolved address before pinning an HTTP connection. */
function cacti_http_validate_ips(array $ips, ?array $blockedSubnets = null, bool $allowPrivate = false) : array {
	if (empty($ips)) {
		return [];
	}

	foreach ($ips as $ip) {
		if ($blockedSubnets !== null) {
			if (IpUtils::checkIp($ip, $blockedSubnets)) {
				return [];
			}

			continue;
		}

		// An IPv4-mapped IPv6 literal (::ffff:x.x.x.x) is structurally valid
		// IPv6 and can pass the private/reserved check below on the IPv6
		// side while curl still connects via the embedded IPv4 address -
		// validate that embedded address instead when present.
		$mapped = cacti_http_ipv4_mapped_address($ip);

		if ($allowPrivate && cacti_http_private_network_address($mapped ?? $ip)) {
			continue;
		}

		if (!filter_var($mapped ?? $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return [];
		}
	}

	return array_values($ips);
}

/** Read local resolver configuration once, before starting network transfers. */
function cacti_http_dns_resolver(\React\EventLoop\LoopInterface $loop) : ?\React\Dns\Resolver\ResolverInterface {
	try {
		$config = \React\Dns\Config\Config::loadSystemConfigBlocking();

		// Never replace the administrator's resolver configuration with a public service.
		return (new \React\Dns\Resolver\Factory())->create($config, $loop);
	} catch (Throwable $error) {
		return null;
	}
}

/**
 * Read hosts-file precedence and resolver search rules before entering the loop.
 *
 * @return array{domains: list<string>, ndots: int, hosts: \React\Dns\Config\HostsFile|null}
 */
function cacti_http_dns_search_config() : array {
	$search = ['domains' => [], 'ndots' => 1, 'hosts' => null];

	try {
		$search['hosts'] = \React\Dns\Config\HostsFile::loadFromPathBlocking();
	} catch (RuntimeException $error) {
		// A missing hosts file leaves DNS responsible for the name.
	}
	$contents = @file_get_contents('/etc/resolv.conf');

	foreach (explode("\n", $contents === false ? '' : $contents) as $line) {
		$line = trim((string) preg_replace('/[#;].*$/', '', $line));

		if (preg_match('/^(search|domain)\s+(.+)$/', $line, $match)) {
			$search['domains'] = preg_split('/\s+/', trim($match[2])) ?: [];
		} elseif (preg_match('/^options\s+.*\bndots:(\d+)/', $line, $match)) {
			$search['ndots'] = min(15, (int) $match[1]);
		}
	}

	return $search;
}

/**
 * Preserve hosts-file aliases, absolute names and configured DNS search order.
 *
 * @param  array{domains: list<string>, ndots: int, hosts: \React\Dns\Config\HostsFile|null} $search
 * @return list<string>
 */
function cacti_http_dns_candidates(string $host, array $search) : array {
	if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) || str_ends_with($host, '.') ||
		($search['hosts'] !== null && $search['hosts']->getIpsForHost($host) !== [])) {
		return [$host];
	}
	$candidates = [];

	foreach ($search['domains'] as $domain) {
		$candidates[] = $host . '.' . rtrim($domain, '.');
	}

	if (substr_count($host, '.') >= $search['ndots']) {
		array_unshift($candidates, $host);
	} else {
		$candidates[] = $host;
	}

	return array_values(array_unique($candidates));
}

/** Start both address-family queries without blocking any HTTP transfers. */
function cacti_http_resolve_async(stdClass $transfer) : void {
	$host                 = trim($transfer->dnsCandidates[$transfer->dnsCandidate], '[]');
	$transfer->dnsIps     = null;
	$transfer->dnsQueries = [];

	if (filter_var($host, FILTER_VALIDATE_IP)) {
		$transfer->dnsIps = [$host];

		return;
	}

	$hosts = $transfer->dns->search['hosts'];

	if ($hosts !== null) {
		$local = $hosts->getIpsForHost($host);

		if ($local !== []) {
			$transfer->dnsIps = $local;

			return;
		}
	}

	try {
		// Without resolver configuration (Windows without wmic, for one) fall back to the
		// system resolver.  It blocks, but never substitutes another DNS server.
		if ($transfer->dns->resolver === null) {
			$transfer->dnsIps = cacti_http_system_ips($host);

			if ($transfer->dnsIps === [] && isset($transfer->dnsCandidates[$transfer->dnsCandidate + 1])) {
				$transfer->dnsCandidate++;
				cacti_http_resolve_async($transfer);
			}

			return;
		}

		$remaining = 2;
		$ips       = [];
		$failed    = false;
		$settle    = static function (array $addresses, bool $error = false) use ($transfer, &$remaining, &$ips, &$failed) {
			$ips    = array_merge($ips, $addresses);
			$failed = $failed || $error;

			if (--$remaining === 0) {
				if (!$failed && $ips === [] && isset($transfer->dnsCandidates[$transfer->dnsCandidate + 1])) {
					$transfer->dnsCandidate++;
					cacti_http_resolve_async($transfer);
				} else {
					$transfer->dnsIps = $failed ? [] : array_values(array_unique($ips));
				}
			}
		};

		foreach ([\React\Dns\Model\Message::TYPE_A, \React\Dns\Model\Message::TYPE_AAAA] as $type) {
			$query                  = $transfer->dns->resolver->resolveAll($host, $type);
			$transfer->dnsQueries[] = $query;
			$query->then($settle, static function (Throwable $error) use ($settle) {
				/* React reports every DNS error response as RecordNotFoundException,
				   with the response code as its code.  Only NXDOMAIN and an answer
				   without records mean the name has no addresses and the next search
				   domain may be tried; SERVFAIL, REFUSED and the rest refuse the name. */
				$settle([], !($error instanceof \React\Dns\RecordNotFoundException
					&& in_array($error->getCode(), [\React\Dns\Model\Message::RCODE_OK, \React\Dns\Model\Message::RCODE_NAME_ERROR], true)));
			});
		}
	} catch (Throwable $error) {
		foreach ($transfer->dnsQueries as $query) {
			$query->cancel();
		}
		$transfer->dnsQueries = [];
		$transfer->dnsIps     = [];
	}
}

/**
 * Extracts the embedded IPv4 address from an IPv4-mapped IPv6 literal
 * (the ::ffff:0:0/96 range, e.g. "::ffff:169.254.169.254"), or null if
 * $ip is not one.
 *
 * @param string $ip An IP literal, IPv4 or IPv6.
 *
 * @return string|null The embedded IPv4 address, or null.
 */
function cacti_http_ipv4_mapped_address(string $ip) : ?string {
	return Cacti\Http\AddressGuard::ipv4MappedAddress($ip);
}

/**
 * Wraps an IPv6 address in [brackets] (the syntax CURLOPT_RESOLVE and URLs
 * require to disambiguate its colons from a host:port:address separator);
 * IPv4 addresses and hostnames are returned unchanged.
 *
 * @param string $host An IPv6/IPv4 address or hostname, optionally already bracketed.
 */
function cacti_http_bracket_ipv6(string $host) : string {
	return Cacti\Http\AddressGuard::bracketIpv6($host);
}

/**
 * Takes a string of text, truncates it to $max_length and appends
 * three periods onto the end
 *
 * @param string $text       the string to evaluate
 * @param int    $max_length the maximum number of characters the string can contain
 *
 * @return string the truncated string if len($text) is greater than $max_length, else
 *                the original string
 */
function title_trim(string $text, int $max_length) : string {
	if (mb_strlen($text) > $max_length) {
		return mb_substr($text, 0, $max_length) . '...';
	} else {
		return $text;
	}
}

/**
 * A quick way to highlight text in a table from general filtering
 *
 * @param mixed  $value  The string to filter
 * @param string $filter The search term to filter for
 * @param string $href   The href if you wish to have an anchor returned
 * @param string $title  The title of the resulting anchor
 * @param bool   $post   Send the link as a CSRF-checked POST instead of following it, for
 *                       a link that changes stored data
 *
 * @return string the filtered string
 */
function filter_value(mixed $value, string $filter, string $href = '', string $title = '', bool $post = false) : string {
	if ($value == '') {
		return '';
	}

	/* html_escape() resolves the charset and replaces the grave accent itself,
	 * so the copies that stood here were dead: the charset was never passed on
	 * and no accent survives the escape for a second pass to find. */
	$value = htmle($value);

	if ($filter !== '') {
		$value = preg_replace('#(' . preg_quote($filter) . ')#i', "<span class='filteredValue'>\\1</span>", $value) ?? $value;
	}

	if ($href != '' && $post) {
		// include/layout.js posts the data-url of a cactiPostAction link with the CSRF token
		$value = '<a class="linkEditMain cactiPostAction" href="#" data-url="' . htmle($href) . '" title="' . htmle($title) . '">' . $value . '</a>';
	} elseif ($href != '') {
		$value = '<a class="linkEditMain" href="' . htmle($href) . '" title="' . htmle($title) . '">' . $value . '</a>';
	}

	return $value;
}

/**
 * Wrapper to set_user_setting().
 *
 * @deprecated v1.0
 *
 * @param string $config_name The name of the configuration setting as specified $settings array
 * @param mixed  $value       The values to be saved
 * @param mixed  $user        The user id, otherwise the session user
 */
function set_graph_config_option(string $config_name, mixed $value, mixed $user = null) : void {
	set_user_setting($config_name, $value, $user);
}

/**
 * Wrapper to user_setting_exists
 *
 * @deprecated v1.0
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 * @param int    $user_id     The id of the user to check the configuration
 *                            value for
 *
 * @return bool true if a value exists, false if a value does not exist
 */
function graph_config_value_exists(string $config_name, int $user_id) : bool {
	return user_setting_exists($config_name, $user_id);
}

/**
 * Wrapper to read_default_user_setting
 *
 * @deprecated v1.0
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 *
 * @return string the default value of the configuration option
 */
function read_default_graph_config_option(string $config_name) : string {
	return read_default_user_setting($config_name);
}

/**
 * Wrapper to read_user_setting
 *
 * @deprecated v1.0
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 *
 * @return string The default value of the configuration option
 */
function read_graph_config_option(string $config_name, bool $force = false) : string {
	return read_user_setting($config_name, false, $force);
}

/**
 * Sets/updates aLL user settings
 *
 * @param mixed $user The user id, otherwise the session user
 */
function save_user_settings(mixed $user = null) : void {
	global $settings_user;

	require_once(CACTI_PATH_LIBRARY . '/user_setting_validation.php');

	// Passed user id, or session id, or else 0
	$user ??= $_SESSION[SESS_USER_ID] ?? 0;

	if (cacti_user_is_guest_account($user, get_guest_account())) {
		return;
	}

	foreach ($settings_user as $tab_fields) {
		foreach ($tab_fields as $field_name => $field_array) {
			// Check every field with a numeric default value and reset it to default if the inputted value is not numeric
			if (isset($field_array['default']) && is_numeric($field_array['default']) && !is_numeric(gnrv($field_name))) {
				srv($field_name, $field_array['default']);
			}

			if (isset($field_array['method'])) {
				if ($field_array['method'] == 'checkbox') {
					set_user_setting($field_name, (isrv($field_name) ? 'on' : ''), $user);
				} elseif ($field_array['method'] == 'checkbox_group') {
					foreach ($field_array['items'] as $sub_field_name => $sub_field_array) {
						set_user_setting($sub_field_name, (isrv($sub_field_name) ? 'on' : ''), $user);
					}
				} elseif ($field_array['method'] == 'textbox_password') {
					if (gnrv($field_name) != gnrv($field_name . '_confirm')) {
						$_SESSION[SESS_ERROR_FIELDS][$field_name] = $field_name;
						$_SESSION[SESS_FIELD_VALUES][$field_name] = gnrv($field_name);

						// Set error 4
						$errors[4]  = 4;
					} elseif (isrv($field_name)) {
						set_user_setting($field_name, gnrv($field_name), $user);
					}
				} elseif ((isset($field_array['items'])) && (is_array($field_array['items']))) {
					foreach ($field_array['items'] as $sub_field_name => $sub_field_array) {
						if (isrv($sub_field_name)) {
							$validated_sub = cacti_validate_user_setting_value($sub_field_name, gnrv($sub_field_name), $sub_field_array);

							if ($validated_sub !== false) {
								set_user_setting($sub_field_name, $validated_sub, $user);
							}
						}
					}
				} elseif (isrv($field_name)) {
					$validated_val = cacti_validate_user_setting_value($field_name, gnrv($field_name), $field_array);

					if ($validated_val !== false) {
						set_user_setting($field_name, $validated_val, $user);
					} elseif (isset($field_array['default'])) {
						set_user_setting($field_name, $field_array['default'], $user);
					}
				}
			}
		}
	}
}

/**
 * set_user_setting - sets/updates a user setting with the given value.
 *
 * @param string $config_name The name of the configuration setting as specified $settings array
 * @param mixed  $value       The values to be saved
 * @param mixed  $user        The user id, otherwise the session user
 */
function set_user_setting(string $config_name, mixed $value, mixed $user = null) : void {
	global $settings_user;

	// Passed user id, or session id, or else 0
	$user ??= $_SESSION[SESS_USER_ID] ?? 0;

	if ($user == 0) {
		$mode = isset($_SESSION[SESS_USER_ID]) ? 'WEBUI' : 'POLLER';
		cacti_log('NOTE: Attempt to set user setting \'' . $config_name . '\', with no valid user id: ' . cacti_debug_backtrace('', false, false, 0, 1), false, $mode, POLLER_VERBOSITY_MEDIUM);
	} elseif (db_table_exists('settings_user')) {
		if (strlen($config_name) > 255) {
			cacti_log("ERROR: User setting name '$config_name' is too long, will be truncated", false, 'SYSTEM');
		}

		db_execute_prepared('INSERT INTO settings_user
			(user_id, name, value) VALUES (?, ?, ?)
			ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
			[$user, $config_name, $value]);

		// these copies hold the session user's settings, not those of another account being edited
		if ($user == ($_SESSION[SESS_USER_ID] ?? 0)) {
			$_SESSION[OPTIONS_USER][$config_name] = $value;
			$settings_user[$config_name]['value'] = $value;
		}
	}
}

/**
 * Determines if a value exists for the user/setting specified
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 * @param mixed  $user_id     The id of the user to check the
 *                            configuration value for
 */
function user_setting_exists(string $config_name, mixed $user_id) : bool {
	if (!db_table_exists('settings_user')) {
		return false;
	}

	// Not cached: a setting can be saved or cleared later in the same request.
	return db_fetch_cell_prepared('SELECT COUNT(*)
		FROM settings_user
		WHERE name = ?
		AND user_id = ?',
		[$config_name, $user_id]) > 0;
}

/**
 * If a value exists for the current user/setting specified, removes it
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 * @param mixed  $user        The id of the user to check the
 *                            configuration value for
 */
function clear_user_setting(string $config_name, mixed $user = null) : void {
	// users must have cacti user auth turned on to use this, or the guest account must be active
	$effective_uid = $user ?? ($_SESSION[SESS_USER_ID] ?? 0);

	if (db_table_exists('settings_user')) {
		db_execute_prepared('DELETE FROM settings_user
			WHERE name = ?
			AND user_id = ?',
			[$config_name, $effective_uid]);
	}

	unset($_SESSION[OPTIONS_USER]);
}

/**
 * Finds the default value of a user configuration setting
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 *
 * @return string The default value of the configuration option
 */
function read_default_user_setting(string $config_name) : string {
	global $settings_user;

	$result = '';

	foreach ($settings_user as $tab_array) {
		if (isset($tab_array[$config_name]['default'])) {
			$result = $tab_array[$config_name]['default'];

			break;
		}

		foreach ($tab_array as $field_array) {
			if (isset($field_array['items'][$config_name]['default'])) {
				$result = $field_array['items'][$config_name]['default'];

				break;
			}
		}
	}

	return $result;
}

/**
 * Returns the value of a User Setting from the User Groups of a User.
 *
 * A User Group's User Settings apply only to a User who may not keep custom User
 * Settings, that is when 'Allow this User to Keep Custom Graph Settings' is unchecked on
 * the User and 'Allow Users of this Group to keep custom User Settings' is unchecked on
 * every enabled User Group they belong to. Disabled User Groups are ignored. When more
 * than one User Group sets the value, the User Group with the lowest id whose value is
 * valid applies.
 *
 * @param string $config_name The name of the User Setting.
 * @param int    $user_id     The User to resolve the value for.
 *
 * @return string|false The User Group value, or false when no User Group value applies.
 */
function read_user_group_setting(string $config_name, mixed $user_id) : string|false {
	static $custom_settings = [];

	$user_id = (int) $user_id;

	if ($user_id <= 0 || !db_table_exists('settings_user_group')) {
		return false;
	}

	$custom_settings[$user_id] ??= (bool) db_fetch_cell_prepared("SELECT COUNT(*)
			FROM user_auth AS ua
			LEFT JOIN user_auth_group_members AS uagm
			ON uagm.user_id = ua.id
			LEFT JOIN user_auth_group AS uag
			ON uag.id = uagm.group_id
			AND uag.enabled = 'on'
			WHERE ua.id = ?
			AND (ua.graph_settings = 'on' OR uag.graph_settings = 'on')",
		[$user_id]);

	if ($custom_settings[$user_id]) {
		return false;
	}

	$values = db_fetch_assoc_prepared("SELECT sug.value
		FROM settings_user_group AS sug
		INNER JOIN user_auth_group AS uag
		ON uag.id = sug.group_id
		INNER JOIN user_auth_group_members AS uagm
		ON uagm.group_id = uag.id
		WHERE uagm.user_id = ?
		AND uag.enabled = 'on'
		AND sug.name = ?
		ORDER BY uag.id",
		[$user_id, $config_name]);

	if (!cacti_sizeof($values)) {
		return false;
	}

	require_once(CACTI_PATH_LIBRARY . '/user_setting_validation.php');

	$field = cacti_user_setting_field($config_name);

	// a group value must pass the checks a user's own value passes, so an invalid one gives way to the next group
	foreach ($values as $value) {
		if ($field !== null) {
			$valid = cacti_validate_user_setting_value($config_name, $value['value'], $field);
		} elseif ($config_name === 'user_language' && !isset($GLOBALS['settings_user'])) {
			// the language is read before the settings are defined, so check it against the known locales instead
			$valid = isset($GLOBALS['lang2locale'][$value['value']]) ? $value['value'] : false;
		} else {
			return false;
		}

		if ($valid !== false) {
			return $valid;
		}
	}

	return false;
}

/**
 * Finds the current value of a users configuration setting
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 * @param mixed  $default     The default value is none is set
 * @param bool   $force       Pull the data from the database if true ignoring session
 * @param mixed  $user        The id of the user to read the setting for
 *
 * @return mixed The current value of the user setting
 */
function read_user_setting(string $config_name, mixed $default = false, bool $force = false, mixed $user = 0) : mixed {
	global $config;

	// An omitted request variable is an empty string, which names no other user.
	$user = $user === '' ? 0 : $user;

	if ($user == 0 && isset($_SESSION[SESS_USER_ID])) {
		$effective_uid = $_SESSION[SESS_USER_ID];
	} else {
		$effective_uid = $user;
	}

	// The session cache holds the signed-in user's settings only. Another
	// user's setting is read from the database and never cached there.
	$own_user = empty($user) || (isset($_SESSION[SESS_USER_ID]) && $effective_uid == $_SESSION[SESS_USER_ID]);

	$user_config_array = [];

	if (!$force && $own_user && isset($_SESSION[OPTIONS_USER])) {
		$user_config_array = $_SESSION[OPTIONS_USER];
	}

	// We use isset instead of array_key_exists so that
	// if we never had a value, we can see if we got on
	// but once we know we have one, assume we always
	// will
	if (!isset($user_config_array[$config_name])) {
		$db_setting = read_user_group_setting($config_name, $effective_uid);

		if ($db_setting !== false) {
			$db_setting = ['value' => $db_setting];
		} elseif (db_table_exists('settings_user')) {
			$db_setting = db_fetch_row_prepared('SELECT value
				FROM settings_user
				WHERE name = ?
				AND user_id = ?',
				[$config_name, $effective_uid]);
		}

		if (is_array($db_setting) && cacti_sizeof($db_setting)) {
			$user_config_array[$config_name] = $db_setting['value'];
		} elseif ($default !== false) {
			$user_config_array[$config_name] = $default;
		} else {
			$user_config_array[$config_name] = read_default_user_setting($config_name);
		}

		// Update only this setting, so a forced read keeps the other cached values.
		if ($own_user) {
			$set_var = CACTI_WEB ? '_SESSION' : 'config';
			$set_key = CACTI_WEB ? OPTIONS_USER : 'config_user_options_array';

			${$set_var}[$set_key][$config_name] = $user_config_array[$config_name];
		}
	}

	return $user_config_array[$config_name];
}

/**
 * Determines of a Cacti setting should be maintained
 * on the Remote Data Collector separate from the Main cacti server
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 *
 * @return bool true if the setting should be saved locally
 */
function is_remote_path_setting(string $config_name) : bool {
	if (POLLER_ID > 1 && (str_contains($config_name, 'path_') || str_contains($config_name, '_path'))) { // @phpstan-ignore-line
		return true;
	} else {
		return false;
	}
}

/**
 * Sets/updates a cacti config option with the given value.
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings array in
 *                            'include/global_settings.php'
 * @param mixed  $value       The values to be saved
 * @param bool   $remote      Push the setting to the remote with
 *                            the exception of path variables
 */
function set_config_option(string $config_name, mixed $value, bool $remote = false) : void {
	global $config;

	include_once(CACTI_PATH_LIBRARY . '/poller.php');

	if (strlen($config_name) > 255) {
		cacti_log("ERROR: Config option name '$config_name' is too long, will be truncated", false, 'SYSTEM');
	}

	db_execute_prepared('INSERT INTO settings
		(name, value) VALUES (?, ?)
		ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
		[$config_name, $value]);

	if ($remote && !is_remote_path_setting($config_name)) {
		$gone_time = 2 * read_poller_interval();

		$pollers = array_rekey(
			db_fetch_assoc('SELECT id,
				UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS last_polled
				FROM poller
				WHERE id > 1
				AND disabled=""'),
			'id', 'last_polled'
		);

		$sql = 'INSERT INTO settings (name, value)
			VALUES (?, ?)
			ON DUPLICATE KEY UPDATE `value`= VALUES(`value`)';

		foreach ($pollers as $p => $t) {
			if ($t > $gone_time) {
				raise_message('poller_' . $p, __('Settings save to Data Collector %d skipped due to heartbeat.', $p), MESSAGE_LEVEL_WARN);
			} else {
				$rcnn_id = poller_connect_to_remote($p);

				if ($rcnn_id) {
					if (db_execute_prepared($sql, [$config_name, $value], false, $rcnn_id) === false) {
						$rcnn_id = false;
					}
				}

				// check if we still have rcnn_id, if it's now become false, we had a problem
				if (!$rcnn_id) {
					raise_message('poller_' . $p, __('Settings save to Data Collector %d Failed.', $p), MESSAGE_LEVEL_ERROR);
				}
			}
		}
	}

	$set_var = CACTI_WEB ? '_SESSION' : 'config';
	$set_key = CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI;

	// Store whatever value we have in the array
	if (!isset(${$set_var}[$set_key]) || !is_array(${$set_var}[$set_key])) {
		${$set_var}[$set_key] = [];
	}

	${$set_var}[$set_key][$config_name] = $value;

	if (!empty($config['DEBUG_SET_CONFIG_OPTION'])) {
		file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() . cacti_debug_backtrace($config_name, false, false, 0, 1) . "\n", FILE_APPEND);
	}
}

/**
 * set_config_option_if_exists - update a Cacti setting only when its row
 *   already exists
 *
 * Use it for state that several processes share through the settings table,
 * such as a run marker that a finished process must not recreate after
 * another process removed it.  The existence check and the update are one
 * statement, so no other process can delete the row in between.  Other
 * processes read the value with read_config_option($config_name, true).
 *
 * The write goes to this server's database only.  Use set_config_option()
 * with $remote for configuration that remote data collectors need.
 *
 * @param string $config_name The name of the setting
 * @param mixed  $value       The value to store
 *
 * @return bool true when the setting exists and now holds the value, false
 *              when it does not exist or the update failed
 */
function set_config_option_if_exists(string $config_name, mixed $value) : bool {
	global $config;

	if (db_execute_prepared('UPDATE settings SET value = ? WHERE name = ?', [$value, $config_name]) === false) {
		return false;
	}

	// Cacti connects with FOUND_ROWS, so a row that already held the value counts.
	if (db_affected_rows() < 1) {
		return false;
	}

	// The next read loads the stored value instead of a stale cached one.
	if (CACTI_WEB) {
		if (isset($_SESSION[OPTIONS_WEB]) && is_array($_SESSION[OPTIONS_WEB])) {
			unset($_SESSION[OPTIONS_WEB][$config_name]);
		}
	} elseif (isset($config[OPTIONS_CLI]) && is_array($config[OPTIONS_CLI])) {
		unset($config[OPTIONS_CLI][$config_name]);
	}

	return true;
}

/**
 * Determines if a value exists for the current user/setting specified
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings array in
 *                            'include/global_settings.php'
 *
 * @return bool true if a value exists, false if a value does not exist
 */
function config_value_exists(string $config_name) : bool {
	static $exists_config_value = [];

	// Only a value that was found is remembered: isset() is true for a
	// cached false, which would hide a setting stored later in the same
	// process (the installer stores the paths it is given, then reads them
	// back). Once we know we have one, assume we always will
	if (empty($exists_config_value[$config_name])) {
		$value = db_fetch_cell_prepared('SELECT COUNT(*) FROM settings WHERE name = ?', [$config_name]);

		$exists_config_value[$config_name] = ($value > 0);
	}

	return $exists_config_value[$config_name];
}

/**
 * Finds the default value of a Cacti configuration setting
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings_user array in
 *                            'include/global_settings.php'
 *
 * @return mixed The default value of the configuration option
 */
function read_default_config_option(string $config_name) : mixed {
	global $settings;

	if (isset($settings) && is_array($settings)) {
		foreach ($settings as $tab_array) {
			if (isset($tab_array[$config_name]) && isset($tab_array[$config_name]['default'])) {
				return $tab_array[$config_name]['default'];
			} else {
				foreach ($tab_array as $field_array) {
					if (isset($field_array['items']) && isset($field_array['items'][$config_name]) && isset($field_array['items'][$config_name]['default'])) {
						return $field_array['items'][$config_name]['default'];
					}
				}
			}
		}
	}

	return null;
}

/**
 * Cache the common configuration settings
 */
function cache_common_config_settings() : array {
	global $config;

	// $start = microtime(true);

	$common_settings = [
		'auth_method',
		'auth_cache_enabled',
		'path_cactilog',
		'rrdtool_version',
		'log_verbosity',
		'log_destination',
		'default_image_format',
		'default_graph_width',
		'default_graph_height',
		'default_datechar',
		'default_date_format',
		'default_poller',
		'default_site',
		'i18n_language_support',
		'i18n_default_language',
		'reports_allow_ln',

		// Common page rendering
		'selective_debug',
		'selected_theme',
		'min_tree_width',
		'max_tree_width',
	];

	if (CACTI_WEB) {
		$extra_settings = [
			// Common all pages
			'force_https',
			'content_security_policy_script',
			'content_security_alternate_sources',
			'deletion_verification',

			// Common graphing
			'rrdtool_watermark',
			'realtime_cache_path',
			'path_rrdtool',
			'hide_disabled',
			'graph_watermark',
			'graph_dateformat',
			'font_method',
			'date',
			'boost_rrd_update_system_enable',
			'boost_rrd_update_max_records_per_select',
			'boost_rrd_update_enable',
			'boost_png_cache_enable',
			'remote_storage_method',
		];
	} else {
		$extra_settings = [
			// Common polling
			'poller_interval',
			'snmp_version',
			'snmp_username',
			'snmp_timeout',
			'snmp_community',
			'snmp_auth_protocol',
			'snmp_security_level',
			'snmp_priv_protocol',
			'snmp_priv_passphrase',
			'snmp_port',
			'snmp_password',
			'snmp_retries',
			'device_threads',
			'max_get_size',
			'availability_method',
			'ping_method',
			'ping_port',
			'ping_retries',
			'ping_timeout',
			'path_snmpbulkwalk',
			'path_snmpwalk',
			'path_snmpget',
			'path_spine',

			// Common API
			'default_template',
			'delete_verification',

			// Thold
			'alert_bl_trigger',
			'alert_deadnotify',
			'alert_email',
			'alert_exempt',
			'alert_repeat',
			'alert_trigger',
			'base_url',
			'thold_alert_snmp_warning',
			'thold_alert_snmp_normal',
			'thold_alert_snmp',
			'thold_daemon_debug',
			'thold_disable_all',
			'thold_log_debug',
			'thold_send_text_only',
			'thold_show_datasource',
		];
	}

	$common_settings = array_merge($common_settings, $extra_settings);

	$settings = array_rekey(
		db_fetch_assoc_prepared('SELECT name, value
			FROM settings
			WHERE name IN (' . trim(str_repeat('?, ', cacti_sizeof($common_settings)),', ') . ')',
			$common_settings),
		'name', 'value'
	);

	if (cacti_sizeof($settings)) {
		$set_var = CACTI_WEB ? '_SESSION' : 'config';
		$set_key = CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI;

		// Store whatever value we have in the array
		if (!isset(${$set_var}[$set_key]) || !is_array(${$set_var}[$set_key])) {
			${$set_var}[$set_key] = [];
		}

		foreach ($settings as $name => $value) {
			${$set_var}[$set_key][$name] = $value;
		}

		return ${$set_var};
	}

	return [];
}

/**
 * Finds the current value of a Cacti configuration setting
 *
 * @param string $config_name The name of the configuration setting as
 *                            specified $settings array in
 *                            'include/global_settings.php'
 * @param bool   $force       Pull the data from the database if true ignoring
 *                            session.  Use it to see a value that another
 *                            process may have changed since this one cached
 *                            it; the value read replaces the cached one.
 *
 * @return mixed The current value of the configuration option
 */
function read_config_option(string $config_name, bool $force = false) : mixed {
	global $config, $database_hostname, $database_default, $database_port, $database_sessions;

	$loaded = false;

	$set_var = CACTI_WEB ? '_SESSION' : 'config';
	$set_key = CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI;

	// Store whatever value we have in the array
	if (!isset(${$set_var}[$set_key]) || !is_array(${$set_var}[$set_key])) {
		${$set_var}[$set_key] = [];
	}

	$loaded = isset(${$set_var}[$set_key][$config_name]);

	if (!empty($config['DEBUG_READ_CONFIG_OPTION'])) {
		file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() . cacti_debug_backtrace($config_name, false, false, 0, 1) . "\n", FILE_APPEND);
	}

	// Do we have a value already stored in the array, or
	// do we want to make sure we have the latest value
	// from the database?
	if (!$loaded || $force) {
		// We need to check against the DB, but lets assume default value
		// unless we can actually read the DB
		$value = read_default_config_option($config_name);

		if (!empty($config['DEBUG_READ_CONFIG_OPTION'])) {
			file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() .
				" $config_name: " .
				' dh: ' . isset($database_hostname) .
				' dp: ' . isset($database_port) .
				' dd: ' . isset($database_default) .
				' ds: ' . isset($database_sessions["$database_hostname:$database_port:$database_default"]) .
				"\n", FILE_APPEND);

			if (isset($database_hostname) && isset($database_port) && isset($database_default)) {
				file_put_contents(sys_get_temp_dir() . '/cacti-option.log', get_debug_prefix() .
					" $config_name: [$database_hostname:$database_port:$database_default]\n", FILE_APPEND);
			}
		}

		// Are the database variables set, and do we have a connection??
		// If we don't, we'll only use the default value without storing
		// so that we can read the database version later.
		if (isset($database_hostname) && isset($database_port) && isset($database_default) &&
			isset($database_sessions["$database_hostname:$database_port:$database_default"])) {
			// Get the database setting
			$db_result = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', [$config_name], false);

			if (cacti_sizeof($db_result)) {
				$value = $db_result['value'];
			}
		}

		// Store whatever value we have in the array
		${$set_var}[$set_key][$config_name] = $value;
	}

	return ${$set_var}[$set_key][$config_name];
}

/**
 * Finds the Poller Interval in seconds
 *
 * The stored value can be empty, text, zero or negative, for example after a
 * hand edit of the settings table. None of those is an interval, so the
 * default of the setting applies, which keeps arithmetic and SQL built from
 * the interval valid.
 *
 * @param bool $force Pull the data from the database, as read_config_option() does
 *
 * @return int The Poller Interval, always greater than zero
 */
function read_poller_interval(bool $force = false) : int {
	$interval = (int) read_config_option('poller_interval', $force);

	return $interval > 0 ? $interval : 300;
}

/**
 * get_selected_theme - checks the user settings and if the user selected
 * theme is set, returns it otherwise returns the system default.
 *
 * @return string the theme name
 */
function get_selected_theme() : string {
	global $themes;

	// shortcut if theme is set in session
	if (isset($_SESSION['selected_theme']) && isset($_SESSION[SESS_USER_ID])) {
		if (cacti_is_theme_name($_SESSION['selected_theme'])) {
			return $_SESSION['selected_theme'];
		}
	}

	// default to system selected theme
	$theme = read_config_option('selected_theme');

	// check for a pre-1.x cacti being upgraded
	if ($theme == '' && !db_table_exists('settings_user')) {
		return 'modern';
	}

	// figure out user defined theme
	if (isset($_SESSION[SESS_USER_ID])) {
		// fetch user defined theme, or the User Group theme for a User who may not keep their own
		$user_theme = read_user_group_setting('selected_theme', $_SESSION[SESS_USER_ID]);

		if ($user_theme === false) {
			$user_theme = db_fetch_cell_prepared("SELECT value
				FROM settings_user
				WHERE name='selected_theme'
				AND user_id = ?",
				[$_SESSION[SESS_USER_ID]], '', false);
		}

		// user has a theme
		if (!empty($user_theme)) {
			$theme = $user_theme;
		}
	}

	if (isset($_SESSION[SESS_USER_ID]) && !cacti_is_theme_name($theme)) {
		foreach ($themes as $t => $name) {
			if (cacti_is_theme_name($t)) {
				$theme = $t;

				db_execute_prepared('UPDATE settings_user
					SET value = ?
					WHERE user_id = ?
					AND name = "selected_theme"',
					[$theme, $_SESSION[SESS_USER_ID]]);

				break;
			}
		}
	}

	if (isset($_SESSION[SESS_USER_ID]) && is_valid_theme($theme, $_SESSION[SESS_USER_ID])) {
		$_SESSION['selected_theme'] = (string) $theme;
	}

	// the name becomes part of file paths and page output, so never hand back one that failed the check
	return cacti_is_theme_name($theme) ? (string) $theme : 'modern';
}

/**
 * Returns a validated theme name for graph rendering.
 *
 * @param string $requested Requested theme from input
 */
function cacti_validate_theme(string $requested) : string {
	static $valid_themes = null;

	$default = (string) read_config_option('selected_theme');

	if ($default === '') {
		$default = 'modern';
	}

	if ($valid_themes === null) {
		$valid_themes = [];
		$themes_dir   = CACTI_PATH_INCLUDE . '/themes';

		if (is_dir($themes_dir)) {
			$entries = scandir($themes_dir);

			if ($entries !== false) {
				foreach ($entries as $entry) {
					if ($entry === '.' || $entry === '..') {
						continue;
					}

					$full = $themes_dir . '/' . $entry;

					if (is_dir($full) && is_file($full . '/rrdtheme.php')) {
						$valid_themes[$entry] = true;
					}
				}
			}
		}
	}

	$requested = basename($requested);
	$default   = basename($default);

	if (isset($valid_themes[$requested])) {
		return $requested;
	}

	// the configured default can itself be stale or poisoned, so re-validate
	// it before it reaches an include path; fall back to a theme that ships
	return isset($valid_themes[$default]) ? $default : 'modern';
}

/**
 * cacti_is_theme_name - checks that a value names an installed theme
 *
 * The name becomes part of file paths and of page output, so it must be a
 * plain directory name under include/themes that holds a main.css.
 *
 * @param mixed $theme - the value to check
 *
 * @return bool true when the value is the name of an installed theme
 */
function cacti_is_theme_name(mixed $theme) : bool {
	if (!is_string($theme) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $theme)) {
		return false;
	}

	return is_file(CACTI_PATH_INCLUDE . '/themes/' . $theme . '/main.css');
}

/**
 * Apply a newtheme request to the theme cached in the session.
 *
 * include/global.php calls this once per web request. An installed theme
 * name switches the theme for this session. Any other value, such as the
 * newtheme=1 that auth_login_redirect() and Clear User Settings send, or a
 * non-string value (newtheme[]), drops the cached name and resolves it again
 * through get_selected_theme(), so the session receives the user's own theme,
 * or the default theme, rather than an array or a path. A value that is not an
 * installed theme name is never stored.
 */
function cacti_apply_newtheme_request() : void {
	if (!isrv('newtheme')) {
		return;
	}

	$newtheme = gnrv('newtheme');

	if (cacti_is_theme_name($newtheme)) {
		$_SESSION['selected_theme'] = $newtheme;
	} else {
		kill_session_var('selected_theme');

		get_selected_theme();
	}
}

/**
 * Returns true if a theme is valid
 */
function is_valid_theme(mixed &$theme, int $set_user = 0) : bool {
	global $themes;

	$valid = true;

	if (!cacti_is_theme_name($theme)) {
		$valid      = false;
		$user_table = db_table_exists('settings_user');

		$theme = read_config_option('selected_theme', true);

		if (cacti_is_theme_name($theme)) {
			$valid = true;

			if ($user_table && $set_user && isset($_SESSION[SESS_USER_ID])) {
				db_execute_prepared('UPDATE settings_user
					SET value = ?
					WHERE user_id = ?
					AND name="selected_theme"',
					[$theme, $_SESSION[SESS_USER_ID]]);
			}
		} else {
			foreach ($themes as $t => $name) {
				if (cacti_is_theme_name($t)) {
					$theme = $t;
					$valid = true;

					if ($user_table && $set_user && isset($_SESSION[SESS_USER_ID])) {
						db_execute_prepared('UPDATE settings_user
							SET value = ?
							WHERE user_id = ?
							AND name="selected_theme"',
							[$theme, $_SESSION[SESS_USER_ID]]);
					}

					break;
				}
			}
		}
	}

	// update session
	return $valid;
}

/**
 * form_input_validate - validates the value of a form field and Takes the appropriate action if the input
 * is not valid
 *
 * @param mixed  $field_value  Value of the form field
 * @param string $field_name   Name of the $_POST field as specified in the HTML
 * @param string $regexp_match Optionally enter a regular expression to match the value against
 * @param bool   $allow_nulls  Whether to allow an empty string as a value or not
 * @param mixed  $message_id   The error message to raise in the case of an error
 *
 * @return mixed - The original $field_value
 */
function form_input_validate(mixed $field_value, string $field_name, string $regexp_match, bool $allow_nulls, mixed $message_id = 3) : mixed {
	global $messages;

	// write current values to the "field_values" array so we can retain them
	$_SESSION[SESS_FIELD_VALUES][$field_name] = $field_value;

	if ($allow_nulls === true && $field_value == '') {
		return $field_value;
	}

	$report_message = null;

	if ($allow_nulls === false && $field_value == '') {
		$report_message = __("Form Validation Failed: Variable '%s' does not allow nulls and variable is null", $field_name);
	} elseif ($regexp_match != '' && is_array($field_value)) {
		// The form shows the retained value again, so do not keep the array for it
		$_SESSION[SESS_FIELD_VALUES][$field_name] = '';

		$report_message = __("Form Validation Failed: Variable '%s' with Value '%s' Failed REGEX '%s'", $field_name, 'array', $regexp_match);
	} elseif ($regexp_match != '' && !preg_match('/' . $regexp_match . '/', $field_value)) {
		$report_message = __("Form Validation Failed: Variable '%s' with Value '%s' Failed REGEX '%s'", $field_name, $field_value, $regexp_match);
	}

	if ($report_message !== null) {
		$custom_message = null;

		if (read_config_option('log_validation')) {
			cacti_log($report_message, false, 'ERROR:');

			if (read_config_option('log_validation') == INPUT_VALIDATION_FULL && $message_id == 3) {
				$message_id     = $field_name;
				$custom_message = $report_message;
			}
		}

		$_SESSION[SESS_ERROR_FIELDS][$field_name] = $custom_message ?? $message_id;
		raise_message($message_id, $custom_message ?? __('One or more fields failed validation'), MESSAGE_LEVEL_ERROR);
	}

	return $field_value;
}

/**
 * check_changed - determines if a request variable has changed between page loads
 *
 * @return int true if the value changed between loads
 */
function check_changed(mixed $request, string $session) : int {
	if ((isrv($request)) && (isset($_SESSION[$session]))) {
		if (gnrv($request) != $_SESSION[$session]) {
			return 1;
		}
	}

	return 0;
}

/**
 * is_error_message - finds whether an error message has been raised and has not been outputted to the
 * user
 *
 * @return bool whether the messages array contains an error or not
 */
function is_error_message() : bool {
	global $messages;

	if (isset($_SESSION[SESS_ERROR_FIELDS]) && cacti_sizeof($_SESSION[SESS_ERROR_FIELDS])) {
		return true;
	} else {
		return false;
	}
}

/**
 * Get the level for the current message
 *
 * @param mixed $current_message The message, MESSAGE_LEVEL_NONE when it is plain text
 */
function get_message_level(mixed $current_message) : int {
	$current_level = MESSAGE_LEVEL_NONE;

	if (isset($current_message['level'])) {
		$current_level = $current_message['level'];
	} elseif (isset($current_message['type'])) {
		switch ($current_message['type']) {
			case 'error':
				$current_level = MESSAGE_LEVEL_ERROR;

				break;
			case 'info':
				$current_level = MESSAGE_LEVEL_INFO;

				break;
		}
	}

	return $current_level;
}

/**
 * Get the title for the current message
 *
 * @param mixed $current_message The message, null when it is plain text
 */
function get_message_title(mixed $current_message) : mixed {
	$current_title = null;

	if (isset($current_message['title'])) {
		$current_title = $current_message['title'];
	} elseif (isset($current_message['type'])) {
		switch ($current_message['type']) {
			case 'error':
				$current_title = __('Error');

				break;
			case 'info':
				$current_title = __('Information');

				break;
		}
	}

	return $current_title;
}

/**
 * get_format_message_instance - finds the level of the current message instance
 *
 * @param mixed $current_message the message instance
 *
 * @return string a formatted message
 */
function get_format_message_instance(mixed $current_message) : string {
	if (is_array($current_message) && isset($current_message['message'])) {
		$fmessage = $current_message['message'];
		$level    = get_message_level($current_message);
	} elseif (is_array($current_message)) {
		$fmessage =  __esc('Message Not Found.');
		$level    = MESSAGE_LEVEL_ERROR;
	} else {
		$fmessage = $current_message;
		$level    = MESSAGE_LEVEL_INFO;
	}

	return match ($level) {
		MESSAGE_LEVEL_NONE  => '<span>' . $fmessage . '</span>',
		MESSAGE_LEVEL_INFO  => '<span class="deviceUp">' . $fmessage . '</span>',
		MESSAGE_LEVEL_WARN  => '<span class="deviceWarning">' . $fmessage . '</span>',
		MESSAGE_LEVEL_ERROR => '<span class="deviceDown">' . $fmessage . '</span>',
		MESSAGE_LEVEL_CSRF  => '<span class="deviceDown">' . $fmessage . '</span>',
		default             => '<span class="deviceUnknown">' . $fmessage . '</span>',
	};
}

/**
 * get_message_max_type - finds the message and returns its type
 *
 * @param mixed $output_messages The messages to check, if null it will check the session messages
 *
 * @return int The message type
 */
function get_message_max_type(mixed $output_messages = null) : int {
	global $messages;

	$level = MESSAGE_LEVEL_NONE;

	if ($output_messages === null && isset($_SESSION[SESS_MESSAGES])) {
		$output_messages = $_SESSION[SESS_MESSAGES];
	}

	// display_output_messages() shows text in place of the whole list as one error message
	if ($output_messages !== null && !is_array($output_messages)) {
		$output_messages = ['custom_error' => ['level' => MESSAGE_LEVEL_ERROR, 'message' => $output_messages]];
	}

	if (is_array($output_messages)) {
		foreach ($output_messages as $current_message_id => $current_message) {
			// display_output_messages() shows a plain-text message as an error
			if (!is_array($current_message)) {
				$current_message = ['level' => MESSAGE_LEVEL_ERROR, 'message' => $current_message];
			}

			// and shows no message that has no text
			if (empty($current_message['message'])) {
				continue;
			}

			$current_level = get_message_level($current_message);

			if ($current_level == MESSAGE_LEVEL_NONE && isset($messages[$current_message_id])) {
				$current_level = get_message_level($messages[$current_message_id]);
			}

			if ($current_level != $level && $level != MESSAGE_LEVEL_NONE) {
				$level = MESSAGE_LEVEL_MIXED;
			} else {
				$level = $current_level;
			}
		}
	}

	return $level;
}

/**
 * Message to be displayed to the user once display_output_messages() is called
 *
 * A custom $message is plain text and is HTML-escaped here, so callers pass unescaped text
 * (__() rather than __esc()). Use raise_message_html() only for trusted markup whose dynamic
 * parts the caller has already escaped. Predefined and session-keyed messages are not escaped.
 * Text a caller already escaped with __esc() or html_escape() is not encoded a second time.
 *
 * @param mixed  $message_id    ID of the message as defined in $messages in 'include/global_arrays.php'
 * @param string $message       Plain text of the message to be displayed
 * @param int    $message_level Level of the message to be displayed
 * @param mixed  $message_title Title of the message to be displayed
 */
function raise_message(mixed $message_id, string $message = '', int $message_level = MESSAGE_LEVEL_NONE, mixed $message_title = null) : bool {
	if (!empty($message)) {
		// plugins written for the old behaviour pass markup or __esc() text; point the log at them
		if (raise_message_has_markup($message)) {
			$caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

			cacti_log(sprintf('DEBUG: raise_message() was given markup or escaped text at %s:%d.  Pass plain text, or use raise_message_html() for trusted markup.', $caller['file'] ?? '?', $caller['line'] ?? 0), false, 'WEBUI', POLLER_VERBOSITY_DEBUG);
		}

		// html_escape() returns '' for invalid UTF-8, e.g. a device name from SNMP
		$message = html_escape(mb_scrub($message, 'UTF-8'));
	}

	return raise_message_html($message_id, $message, $message_level, $message_title);
}

/**
 * Whether a plain-text message looks like it carries HTML tags or character references, which
 * raise_message() will now display literally.
 *
 * @param string $message The message text
 *
 * @return bool True if the text contains a common HTML tag or an entity
 */
function raise_message_has_markup(string $message) : bool {
	return preg_match('/<\/?(a|b|i|u|br|p|span|div|ul|ol|li|strong|em|code|pre|font|table|tr|td|th|img|hr|h[1-6])\b|&(#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', $message) === 1;
}

/**
 * Message containing trusted HTML to be displayed to the user once display_output_messages()
 * is called. The caller must escape every dynamic value in $message.
 *
 * @param mixed  $message_id    ID of the message as defined in $messages in 'include/global_arrays.php'
 * @param string $message       HTML of the message to be displayed
 * @param int    $message_level Level of the message to be displayed
 * @param mixed  $message_title Title of the message to be displayed
 */
function raise_message_html(mixed $message_id, string $message = '', int $message_level = MESSAGE_LEVEL_NONE, mixed $message_title = null) : bool {
	global $messages, $no_http_headers;

	// This function should always exist, if not its an invalid install
	if (function_exists('session_status')) {
		$need_session = (session_status() == PHP_SESSION_NONE) && (!isset($no_http_headers));
	} else {
		return false;
	}

	if (empty($message)) {
		if (is_array($messages) && array_key_exists($message_id, $messages)) {
			$predefined = $messages[$message_id];

			if (isset($predefined['message'])) {
				$message = $predefined['message'];
			} else {
				$message = $predefined;
			}

			if ($message_level == MESSAGE_LEVEL_NONE) {
				$message_level = get_message_level($predefined);
			}

			$message_title = get_message_title($predefined);
		} else {
			if (isset($_SESSION[$message_id])) {
				/*
				 * A message was set at the session level
				 * but rather than just assume it's an error
				 * lets see if it is
				 */
				$message_level = MESSAGE_LEVEL_ERROR;
				$sessMessage   = $_SESSION[$message_id];

				// Is the message an array ?
				if (is_array($sessMessage)) {
					// Do we have the message element to set the text ?
					if (!empty($sessMessage['message'])) {
						$message = $sessMessage['message'];
					}

					// Do we have the level element to set the level ?
					if (!empty($sessMessage['level'])) {
						$message_level = $sessMessage['level'];
					}
				} else {
					$message = $sessMessage;
				}
			}

			// The message is still empty?
			if (empty($message)) {
				$message       = __('Message Not Found.');
				$message_level = MESSAGE_LEVEL_ERROR;
			}
		}
	}

	if ($need_session) {
		cacti_session_start();
	}

	// text stored in place of the list is shown as one error, so keep it as an entry
	if (isset($_SESSION[SESS_MESSAGES]) && !is_array($_SESSION[SESS_MESSAGES])) {
		$_SESSION[SESS_MESSAGES] = empty($_SESSION[SESS_MESSAGES]) ? [] : ['custom_error' => ['level' => MESSAGE_LEVEL_ERROR, 'message' => $_SESSION[SESS_MESSAGES], 'title' => null]];
	}

	$_SESSION[SESS_MESSAGES] ??= [];

	$final_message = ['message' => $message, 'level' => $message_level, 'title' => $message_title];

	$final_message['title']               = get_message_title($final_message);
	$_SESSION[SESS_MESSAGES][$message_id] = $final_message;

	if ($need_session) {
		cacti_session_close();
	}

	return true;
}

/**
 * raise_message_javascript - raises a message that will appear in the UI
 * as the result of an server side error that can not be captured
 * normally.
 *
 * Note, this function assumes strings are already escaped when being
 * called.
 *
 * @param string $title   The title for the dialog title bar
 * @param string $header  Header section for the message
 * @param string $message The actual error message to display
 * @param int    $level   The level to be displayed at
 */
function raise_message_javascript(string $title, string $header, string $message, int $level = MESSAGE_LEVEL_MIXED) : void {
	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute(); ?>>
	var mixedReasonTitle = DOMPurify.sanitize(<?php print json_encode($title, JSON_THROW_ON_ERROR); ?>);
	var mixedOnPage      = DOMPurify.sanitize(<?php print json_encode($header, JSON_THROW_ON_ERROR); ?>);
	var message          = DOMPurify.sanitize(<?php print json_encode($message, JSON_THROW_ON_ERROR); ?>);
	var level            = <?php print $level; ?>;

	$(function() {
		raiseMessage(mixedReasonTitle, mixedOnPage, message, level);
	});
	</script>
	<?php

	exit;
}

/**
 * Displays all of the cached messages from the raise_message() function and clears
 * the message cache
 *
 * @return mixed JSON encoded array of messages to be displayed to the user, false if no messages
 */
function display_output_messages() : mixed {
	$debug_message   = debug_log_return('new_graphs');
	$output_messages = [];
	$final_messages  = [];

	if (isset($_SESSION[SESS_MESSAGES])) {
		if (!is_array($_SESSION[SESS_MESSAGES])) {
			$output_messages = [
				'custom_error' => [
					'level'   => MESSAGE_LEVEL_ERROR,
					'message' => $_SESSION[SESS_MESSAGES]
				]
			];
		} else {
			$output_messages = $_SESSION[SESS_MESSAGES];
		}

		clear_messages();
	}

	if ($debug_message != '') {
		$output_messages['debug_message'] = [
			'level'   => MESSAGE_LEVEL_NONE,
			'message' => $debug_message,
		];

		debug_log_clear('new_graphs');
	}

	if (!empty($output_messages)) {
		foreach ($output_messages as $current_message_id => $current_message) {
			if (!is_array($current_message)) {
				$current_message = [
					'level'   => MESSAGE_LEVEL_ERROR,
					'message' => $current_message,
					'title'   => null,
				];
			}

			if (!empty($current_message['message'])) {
				$current_message['title'] = get_message_title($current_message);

				$final_messages[] = [
					'id'      => $current_message_id,
					'level'   => $current_message['level'],
					'message' => $current_message['message'],
					'title'   => get_message_title($current_message),
				];
			} else {
				cacti_log("ERROR: Cacti Error Message Id '$current_message_id' Not Defined", false, 'WEBUI');
			}
		}
	}

	/**
	 * Emitted into an inline <script> by global_session.php, and message
	 * text carries user supplied values such as device descriptions and
	 * file names, so it needs the script-context encoder rather than a
	 * plain json_encode().
	 */
	return cacti_js_encode($final_messages);
}

/**
 * Displays a custom error message.
 *
 * This function raises a custom error message using the provided message.
 *
 * @param string $message The error message to be displayed.
 */
function display_custom_error_message(string $message) : void {
	raise_message('custom_error', $message);
}

/**
 * Clears the message cache
 *
 * @return bool Returns false if the session_status function does not exist.
 */
function clear_messages() : bool {
	global $no_http_headers;

	// This function should always exist, if not its an invalid install
	if (function_exists('session_status')) {
		$need_session = (session_status() == PHP_SESSION_NONE) && (!isset($no_http_headers));
	} else {
		return false;
	}

	if ($need_session) {
		cacti_session_start();
	}

	kill_session_var(SESS_ERROR_FIELDS);
	kill_session_var(SESS_MESSAGES);

	if ($need_session) {
		cacti_session_close();
	}

	return true;
}

/**
 * kill_session_var - kills a session variable using unset()
 */
function kill_session_var(string $var_name) : void {
	// register_global = on: reset local settings cache so the user sees the new settings
	unset($_SESSION[$var_name]);
	unset($var_name);
}

/**
 * force_session_data - forces session data into the session if the session was closed for some reason
 */
function force_session_data() : bool {
	// This function should always exist, if not its an invalid install
	if (!function_exists('session_status') || !CACTI_WEB) {
		return false;
	}

	if (session_status() == PHP_SESSION_NONE) {
		$data = $_SESSION;

		cacti_session_start();

		$_SESSION = $data;

		cacti_session_close();
	}

	return true;
}

/**
 * array_rekey - changes an array in the form:
 *
 * '$arr[0] = array('id' => 23, 'name' => 'blah')' to the form
 * '$arr = array(23 => 'blah')'
 *
 * @param mixed  $array     The original array to manipulate
 * @param string $key       The name of the key
 * @param mixed  $key_value The name of the key value
 *
 * @return array the modified array
 */
function array_rekey(mixed $array, string $key, mixed $key_value) : array {
	$ret_array = [];

	if (is_array($array)) {
		foreach ($array as $item) {
			$item_key = $item[$key];

			// PHP files a null key under '', and 8.5 deprecates relying on that.
			if ($item_key === null) {
				$item_key = '';
			}

			if (is_array($key_value)) {
				foreach ($key_value as $value) {
					$ret_array[$item_key][$value] = $item[$value];
				}
			} else {
				$ret_array[$item_key] = $item[$key_value];
			}
		}
	}

	return $ret_array;
}

/**
 * cacti_log_file - returns the log filename
 */
function cacti_log_file() : string {
	$logfile = read_config_option('path_cactilog');

	if ($logfile == '') {
		$logfile = CACTI_PATH_LOG . '/cacti.log';
	}

	return $logfile;
}

/**
 * Gets the selective log level for the current script
 *
 * Note that the results of this function are cached
 * internally so do not refresh if called again after
 * updating the value.
 */
function get_selective_log_level() : mixed {
	static $force_level = null;

	if ($force_level !== null) {
		return $force_level;
	}

	if (isset($_SERVER['PHP_SELF'])) {
		$current_file = basename($_SERVER['PHP_SELF']);
		$dir_name     = dirname($_SERVER['PHP_SELF']);
	} elseif (isset($_SERVER['SCRIPT_NAME'])) {
		$current_file = basename($_SERVER['SCRIPT_NAME']);
		$dir_name     = dirname($_SERVER['SCRIPT_NAME']);
	} elseif (isset($_SERVER['SCRIPT_FILENAME'])) {
		$current_file = basename($_SERVER['SCRIPT_FILENAME']);
		$dir_name     = dirname($_SERVER['SCRIPT_FILENAME']);
	} else {
		$current_file = basename(__FILE__);
		$dir_name     = __DIR__;
	}

	// initialize the force level to unset
	$force_level = -1;

	// see if any Cacti files are in debug level, and set the level
	$debug_files = read_config_option('selective_debug');

	if ($debug_files != '') {
		$files = explode(',', $debug_files);

		if (array_search($current_file, $files, true) !== false) {
			$force_level = POLLER_VERBOSITY_DEBUG;
		}
	}

	// Check for Plugin files in debug next
	if (str_contains($dir_name, 'plugins')) {
		$debug_plugins = read_config_option('selective_plugin_debug');

		if ($debug_plugins != '') {
			$debug_plugins = explode(',', $debug_plugins);

			foreach ($debug_plugins as $myplugin) {
				if (str_contains($dir_name, DIRECTORY_SEPARATOR . $myplugin)) {
					$force_level = POLLER_VERBOSITY_DEBUG;

					break;
				}
			}
		}
	}

	return $force_level;
}

/**
 * cacti_log - logs a string to Cacti's log file or optionally to the browser
 *
 * @param mixed  $string  The string to append to the log file or a json array which will be encoded
 * @param bool   $output  Whether to output the log line to the browser using print() or not
 * @param string $environ Tells from where the script was called from
 * @param mixed  $level   Only log if above the specified log level
 */
function cacti_log(mixed $string, bool $output = false, string $environ = 'CMDPHP', mixed $level = '') : bool {
	global $database_log;

	static $start     = null;
	static $depth     = null;
	/** @var bool $rendering */
	static $rendering = false;

	// A PSR message object may itself try to log during __toString().
	if ($rendering) {
		return false;
	}

	// Checked before the recursion depth changes, so a value that cannot be read as
	// text does not make the next call look like a loop
	if (!is_array($string) && !($string instanceof \Cacti\Logging\LogEvent) && ($string == '' || trim($string) == '')) {
		return false;
	}

	if ($start == null) {
		$start = microtime(true);
	}

	if ($depth == null) {
		$depth = 1;
	} else {
		$depth++;
	}

	if ($depth > 1) {
		print 'Recursion Loop detected.  Check Database' . PHP_EOL;
		print 'Message: ' . trim($string) . PHP_EOL;
		exit;
	}

	$database_log ??= false;

	$last_log     = $database_log;
	$database_log = false;

	try {
		return cacti_log_write($string, $output, $environ, $level, $start, $rendering);
	} finally {
		// Also after an exception, or the next call would be read as a loop
		$database_log = $last_log;
		$depth--;
	}
}

/**
 * Writes a message for cacti_log(), which guards against recursion
 *
 * @param mixed  $string    The message, not empty
 * @param bool   $output    Whether to print the message as well
 * @param string $environ   The name shown before the message
 * @param mixed  $level     The level the message is logged at
 * @param float  $start     The time of the first logged message
 * @param bool   $rendering Set while a PSR message object is read as text
 *
 * @return bool true if the message was handled
 */
function cacti_log_write(mixed $string, bool $output, string $environ, mixed $level, float $start, bool &$rendering) : bool {
	$force_level  = get_selective_log_level();
	$oprefix      = '';
	$omessage     = '';

	if (defined('POLLER_LOG_LEVEL') && POLLER_LOG_LEVEL != -1) { // @phpstan-ignore-line
		$level = POLLER_LOG_LEVEL;
	}

	// only log if the specific level is reached, developer debug is special low + specific devdbg calls
	if ($force_level == -1) {
		if ($level != '') {
			$logVerbosity = read_config_option('log_verbosity');

			if ($logVerbosity == POLLER_VERBOSITY_DEVDBG) {
				if ($level != POLLER_VERBOSITY_DEVDBG) {
					if ($level > POLLER_VERBOSITY_LOW) {
						return true;
					}
				}
			} elseif ($level > $logVerbosity) {
				return true;
			}
		}
	}

	$original = $string;

	if (is_array($string)) {
		$string = json_encode($string) ?: '';
	} elseif ($string instanceof \Cacti\Logging\LogEvent) {
		$rendering = true;

		try {
			$original = $string->resolved();
			$string   = $original->legacyText();
		} finally {
			$rendering = false;
		}
	}

	cacti_system_zone_set();

	// fill in the current date for printing in the log
	if (defined('CACTI_DATE_TIME_FORMAT')) {
		$date = date(CACTI_DATE_TIME_FORMAT);
	} else {
		$date = date('Y-m-d H:i:s');
	}

	cacti_browser_zone_set();

	// determine how to log data
	$logdestination = read_config_option('log_destination');
	$logfile        = cacti_log_file();

	// format the message
	if ($environ === 'POLLER') {
		$prefix = "$date - " . ($environ !== '' ? "$environ: " : '') . 'Poller[' . POLLER_ID . '] PID[' . getmypid() . '] ';

		if ($output) {
			$oprefix = sprintf('Total[%3.4f] ', microtime(true) - $start);
		}
	} else {
		$prefix  = "$date - " . ($environ !== '' ? $environ . ' ' : '');

		if ($output) {
			$oprefix = $prefix;
		}
	}

	// Log to Logfile
	$message = clean_up_lines($string) . PHP_EOL;

	if ($output) {
		$omessage = $oprefix . $message;
	}

	if (($logdestination == 1 || $logdestination == 2) && read_config_option('log_verbosity') != POLLER_VERBOSITY_NONE) {
		// print the data to the log (append)
		$fp = @fopen($logfile, 'a');

		if ($fp) {
			$message = $prefix . $message;
			@fwrite($fp, $message);
			fclose($fp);
		}

		$directory = $GLOBALS['config']['log_json_dir'] ?? '';

		if (is_string($directory) && $directory !== '' && class_exists(\Cacti\Logging\Dispatcher::class)) {
			\Cacti\Logging\Dispatcher::dispatch(
				static fn () => new \Cacti\Logging\JsonFile($directory, $logfile),
				$original,
				$environ
			);
		}
	}

	// Log to Syslog/Eventlog
	// Syslog is currently Unstable in Win32
	if ($logdestination == 2 || $logdestination == 3) {
		$log_type = '';

		if (str_contains($string, 'ERROR:')) {
			$log_type = 'err';
		} elseif (str_contains($string, 'WARNING:')) {
			$log_type = 'warn';
		} elseif (str_contains($string, 'STATS:')) {
			$log_type = 'stat';
		} elseif (str_contains($string, 'NOTICE:')) {
			$log_type = 'note';
		}

		if ($log_type != '') {
			if (CACTI_SERVER_OS == 'win32') {
				openlog('Cacti', LOG_NDELAY | LOG_PID, LOG_USER);
			} else {
				openlog('Cacti', LOG_NDELAY | LOG_PID, LOG_SYSLOG);
			}

			if ($log_type == 'err' && read_config_option('log_perror')) {
				syslog(LOG_CRIT, ($environ !== '' ? $environ . ': ' : '') . clean_up_lines($string));
			} elseif ($log_type == 'warn' && read_config_option('log_pwarn')) {
				syslog(LOG_WARNING, ($environ !== '' ? $environ . ': ' : '') . clean_up_lines($string));
			} elseif (($log_type == 'stat' || $log_type == 'note') && read_config_option('log_pstats')) {
				syslog(LOG_INFO, ($environ !== '' ? $environ . ': ' : '') . clean_up_lines($string));
			}

			closelog();
		}
	}

	// print output to standard out if required
	if ($output === true && PHP_SAPI === 'cli') {
		print $omessage;
	}

	$proceed = false;

	if ($proceed) {
		$limit = $skip = 0;

		$callers = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit);

		while ($skip > 0) {
			array_shift($callers);
			$skip--;
		}

		$s = '';

		foreach ($callers as $c) {
			if (isset($c['line'])) {
				$line = '[' . $c['line'] . ']';
			} else {
				$line = '';
			}

			if (isset($c['file'])) {
				$file = str_replace(CACTI_PATH_BASE, '', $c['file']) . $line;
			} else {
				$file = $line;
			}

			$func = $c['function'] . '()';

			if (isset($c['class'])) {
				$func = $c['class'] . ($c['type'] ?? '') . $func;
			}

			$s = ($file != '' ? $file . ':' : '') . "$func" . (empty($s) ? '' : ', ') . $s;
		}

		if (!empty($s)) {
			$s = ' (' . $s . ')';
		}

		error_log($message . '-----------------' . $s);
	}

	return true;
}

/**
 * tail_file - Emulates the tail function with PHP native functions.
 * It is used in 0.8.6 to speed the viewing of the Cacti log file, which
 * can be problematic in the 0.8.6 branch.
 *
 * @param string $file_name    The name of the file to tail
 * @param int    $line_cnt     The number of lines to count
 * @param mixed  $message_type The type of message to return
 * @param mixed  $filter       The filtering expression to search for
 * @param mixed  $page_nr      The page we want to show rows for
 * @param mixed  $total_rows   The total number of rows in the logfile
 * @param mixed  $matches      Match or does not match the filter
 * @param mixed  $expand_text  Expand text to perform replacements
 * @param int    $reverse      1 => Normal tail, 2 => Reverse tail
 */
function tail_file(string $file_name, int $line_cnt, mixed $message_type = -1, mixed $filter = '', mixed &$page_nr = 1, mixed &$total_rows = 0, mixed $matches = true, mixed $expand_text = false, int $reverse = 1) : array {
	if (!file_exists($file_name)) {
		touch($file_name);

		return [];
	}

	if (!is_readable($file_name)) {
		return [__('Error %s is not readable', $file_name)];
	}

	$fp = fopen($file_name, 'r');

	if ($fp === false) {
		return [];
	}

	// Count all lines in the logfile
	$total_rows    = 0;
	$line_no       = 0;
	$display_line  = [];
	$should_expand = read_config_option('log_expand') == LOG_EXPAND_FULL;

	if ($should_expand) {
		$should_expand = !empty($filter) && !empty($expand_text);
	}

	/**
	 * Read the entire file into a display buffer checking the match
	 * status along the way and oddly enough returning true and false
	 * instead of the line number from time to time for some reason.
	 */
	while (($line = fgets($fp)) !== false) {
		$display = (determine_display_log_entry($message_type, $line, $filter, $matches));

		if ($should_expand && !$display) {
			$expanded = text_substitute($line, isHtml: false);

			if ($expanded != $line) {
				// expand line different so lets see if we want it now after all
				$display = (determine_display_log_entry($message_type, $expanded, $filter, $matches));
			}
		}

		$display_line[$line_no] = $display;

		$line_no++;

		if ($display) {
			$total_rows++;
		}
	}

	// Reset the page count to 1 if the number of lines is exceeded
	if (($page_nr - 1) * $line_cnt > $total_rows) {
		srv('page', 1);
		$page_nr = 1;
	}

	// rewind file pointer, to start all over
	rewind($fp);

	$start = $total_rows - ($page_nr * $line_cnt);
	$end   = $start + $line_cnt;

	if ($start < 0) {
		$start = 0;
	}

	force_session_data();

	// load up the lines into an array
	$file_array = [];
	$i          = 0;
	$line_no    = 0;

	while (($line = fgets($fp)) !== false) {
		if (!isset($display_line[$line_no])) {
			$line_no++;

			continue;
		}

		$display = $display_line[$line_no];

		$line_no++;

		if ($display === false) {
			continue;
		}

		if ($i < $start) {
			$i++;

			continue;
		}

		if ($i >= $end) {
			break;
		}

		$i++;

		$file_array[$i] = $line;
	}

	fclose($fp);

	return $file_array;
}

/**
 * determine_display_log_entry - function to determine if we display the line
 *
 * @param string $filter Search pattern or literal text
 *
 * @return mixed Should the entry be displayed
 */
function determine_display_log_entry(int $message_type, string $line, string $filter, bool $matches = true) : mixed {
	static $thold_enabled = null;

	if ($thold_enabled == null) {
		$thold_enabled = api_plugin_is_enabled('thold');
	}

	$display = '';

	// determine if we are to display the line
	switch ($message_type) {
		case 1: // stats only
			$display = (str_contains($line, 'STATS'));

			break;
		case 2: // warnings only
			$display = (str_contains($line, 'WARN'));

			break;
		case 3: // warnings +
			$display = (str_contains($line, 'WARN'));

			if (!$display) {
				$display = (str_contains($line, 'ERROR'));
			}

			if (!$display) {
				$display = (str_contains($line, 'DEBUG'));
			}

			if (!$display) {
				$display = (str_contains($line, ' SQL'));
			}

			break;
		case 4: // errors only
			$display = (str_contains($line, 'ERROR'));

			break;
		case 5: // errors +
			$display = (str_contains($line, 'ERROR'));

			if (!$display) {
				$display = (str_contains($line, 'DEBUG'));
			}

			if (!$display) {
				$display = (str_contains($line, ' SQL'));
			}

			break;
		case 6: // debug only
			$display = (str_contains($line, 'DEBUG') && !str_contains($line, ' SQL '));

			break;
		case 7: // sql calls only
			$display = (str_contains($line, ' SQL '));

			break;
		case 8: // AutoM8 Only
			$display = (str_contains($line, 'AUTOM8'));

			break;
		case 9: // Non Stats
			$display = (!str_contains($line, 'STATS'));

			break;
		case 10: // Boost Only
			$display = (str_contains($line, 'BOOST'));

			break;
		case 11: // device events +
			$display = (str_contains($line, 'HOST EVENT'));

			if (!$display) {
				$display = (str_contains($line, '] is recovering!'));
			}

			if (!$display) {
				$display = (str_contains($line, '] is down!'));
			}

			break;
		case 12: // Assertions
			$display = (str_contains($line, 'ASSERT FAILED'));

			if (!$display) {
				$display = (str_contains($line, 'Recache Event'));
			}

			break;
		case 13: // SECURITY
			$display = (str_contains($line, 'SECURITY'));

			break;
		case -1: // all
			$display = true;

			break;
		default: // all other lines
			if ($thold_enabled) {
				if ($message_type === 99) {
					$display = (str_contains($line, 'THOLD: Threshold'));
				}
			} else {
				$display = true;
			}
	}

	// match any lines that match the search string
	if ($display === true && $filter != '') {
		$found = clog_search_matches($filter, $line, $matches);

		return $found === $matches ? $line : false;
	}

	return $display;
}

/**
 * Match a Log Viewer regex or fall back to literal text.
 */
function clog_search_matches(string $filter, string $line, bool $include): bool {
	static $last_filter = null;
	static $pattern     = null;

	if ($last_filter !== $filter) {
		require_once __DIR__ . '/clog_search.php';
		$pattern     = CactiLogSearchPattern::compile($filter);
		$last_filter = $filter;
	}

	if ($pattern !== null) {
		$matched = $pattern->matches($line);

		if ($matched || !$include) {
			return $matched;
		}
	}

	return stripos($line, $filter) !== false;
}

/**
 * host_stream_availability - combines a Device's own availability result with
 * its Stream data, as its Stream Availability asks.  With And, a Device whose
 * own check passes is down while its Stream data is silent; with Or, a Device
 * whose own check fails is up while its Stream data arrives.  A Stream state
 * that is not known yet changes nothing, and Stream Devices, whose status
 * comes from their Stream data alone, are left as they are.  Only the
 * recorded status changes: cmd.php and spine still collect from a Device
 * whose own check passes and skip one whose own check fails, so an And Device
 * whose Stream data stopped keeps its SNMP and script data sources.
 *
 * The Stream plugin refreshes stream_state_time with the state every polling
 * cycle.  A state older than $max_age, as when the plugin is disabled or its
 * poller stops, is not known either, so it cannot keep a Device down or up.
 *
 * @param int   $status  HOST_UP or HOST_DOWN, from the Device's own check
 * @param array $host    The Device, with availability_method,
 *                       stream_availability, stream_state and stream_state_time
 * @param int   $now     The current time
 * @param int   $max_age How old, in seconds, a Stream state may be
 *
 * @return array The status; the error to record when the Stream data made the
 *               Device down, otherwise ''; and whether the Stream data made it up
 */
function host_stream_availability(int $status, array $host, int $now, int $max_age) : array {
	$mode  = isset($host['stream_availability']) ? (int) $host['stream_availability'] : STREAM_AVAIL_NONE;
	$state = isset($host['stream_state']) ? (int) $host['stream_state'] : STREAM_STATE_UNKNOWN;
	$time  = isset($host['stream_state_time']) ? (int) $host['stream_state_time'] : 0;

	if (!isset($host['availability_method']) || $host['availability_method'] == AVAIL_STREAM || $time <= 0 || $now - $time > $max_age) {
		return [$status, '', false];
	}

	if ($mode == STREAM_AVAIL_AND && $status == HOST_UP && $state == STREAM_STATE_SILENT) {
		return [HOST_DOWN, __('No Stream data has arrived within the Stream timeout'), false];
	}

	if ($mode == STREAM_AVAIL_OR && $status == HOST_DOWN && $state == STREAM_STATE_RECEIVING) {
		return [HOST_UP, '', true];
	}

	return [$status, '', false];
}

/**
 * update_host_status - updates the host table with information about its status.
 * It will also output to the appropriate log file when an event occurs.
 *
 * @param int      $status               The status of the host (Up/Down)
 * @param int      $host_id              The host ID for the results
 * @param Net_Ping $ping                 Results of the ping command.
 * @param int      $ping_availability    The availability of the ping
 * @param bool     $print_data_to_stdout Whether to print the data to the standard output
 *
 * @return int HOST_UP or HOST_DOWN, the Device's own result combined with its Stream data
 */
function update_host_status(int $status, int $host_id, Net_Ping &$ping, int $ping_availability, bool $print_data_to_stdout) : int {
	$issue_log_message   = false;
	$ping_failure_count  = read_config_option('ping_failure_count');
	$ping_recovery_count = read_config_option('ping_recovery_count');

	// find() runs the same prepared query, but returns null rather than an
	// empty row when the device no longer exists, so a device deleted during
	// the poll is skipped instead of being updated from an empty row.
	$host = \Cacti\Repository\DeviceRepository::instance()->find($host_id);

	if (!is_array($host)) {
		return $status;
	}

	// a Stream state the Stream plugin has not refreshed for two polling cycles is not known
	[$status, $stream_error, $stream_up] = host_stream_availability($status, $host, time(), 2 * read_poller_interval());

	// initialize fail and recovery dates correctly
	if ($host['status_fail_date'] == '') {
		$host['status_fail_date'] = 0;
	} else {
		$host['status_fail_date'] = strtotime($host['status_fail_date']);
	}

	if ($host['status_rec_date'] == '') {
		$host['status_rec_date'] = 0;
	} else {
		$host['status_rec_date'] = strtotime($host['status_rec_date']);
	}

	if ($status == HOST_DOWN) {
		// Set initial date down. BUGFIX
		if (empty($host['status_fail_date'])) {
			$host['status_fail_date'] = time();
		}

		// update total polls, failed polls and availability
		$host['failed_polls']++;
		$host['total_polls']++;
		$host['availability'] = 100 * ($host['total_polls'] - $host['failed_polls']) / $host['total_polls'];

		// determine the error message to display
		if (($ping_availability == AVAIL_SNMP_AND_PING) || ($ping_availability == AVAIL_SNMP_OR_PING)) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				/* snmp version 1/2 without community string assume SNMP test to be successful
				   due to backward compatibility issues */
				$host['status_last_error'] = $ping->ping_response;
			} else {
				$host['status_last_error'] = $ping->snmp_response . ', ' . $ping->ping_response;
			}
		} elseif ($ping_availability == AVAIL_SNMP) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				$host['status_last_error'] = 'Device does not require SNMP';
			} else {
				$host['status_last_error'] = $ping->snmp_response;
			}
		} else {
			$host['status_last_error'] = $ping->ping_response;
		}

		if ($stream_error != '') {
			$host['status_last_error'] = $stream_error;
		}

		// determine if to send an alert and update remainder of statistics
		if ($host['status'] == HOST_UP) {
			// increment the event failure count
			$host['status_event_count']++;

			// if it's time to issue an error message, indicate so
			if ($host['status_event_count'] >= $ping_failure_count) {
				// host is now down, flag it that way
				$host['status'] = HOST_DOWN;

				$issue_log_message = true;

				$host['status_fail_date'] = time();

				$host['status_event_count'] = 0;
			}
		} elseif ($host['status'] == HOST_RECOVERING) {
			// host is recovering, put back in failed state
			$host['status_event_count'] = 1;
			$host['status']             = HOST_DOWN;
		} elseif ($host['status'] == HOST_UNKNOWN) {
			// host was unknown and now is down
			$host['status']             = HOST_DOWN;
			$host['status_event_count'] = 0;
		} else {
			$host['status_event_count']++;
		}
	} else {
		// host is up.  Update total polls and availability
		$host['total_polls']++;
		$host['availability'] = 100 * ($host['total_polls'] - $host['failed_polls']) / $host['total_polls'];

		if ((($ping_availability == AVAIL_SNMP_AND_PING) ||
			($ping_availability == AVAIL_SNMP_OR_PING) ||
			($ping_availability == AVAIL_SNMP)) &&
			(!is_numeric($ping->snmp_status))) {
			$ping->snmp_status = 0.000;
		}

		if ((($ping_availability == AVAIL_SNMP_AND_PING) ||
			($ping_availability == AVAIL_SNMP_OR_PING) ||
			($ping_availability == AVAIL_PING)) &&
			(!is_numeric($ping->ping_status))) {
			$ping->ping_status = 0.000;
		}

		// determine the ping statistic to set and do so
		if (($ping_availability == AVAIL_SNMP_AND_PING) ||
			($ping_availability == AVAIL_SNMP_OR_PING)) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				$ping_time = 0.000;
			} else {
				// calculate the average of the two times
				$ping_time = ($ping->snmp_status + $ping->ping_status) / 2;
			}
		} elseif ($ping_availability == AVAIL_SNMP) {
			if (($host['snmp_community'] == '') && ($host['snmp_version'] != 3)) {
				$ping_time = 0.000;
			} else {
				$ping_time = $ping->snmp_status;
			}
		} elseif ($ping_availability == AVAIL_NONE) {
			$ping_time = 0.000;
		} else {
			$ping_time = $ping->ping_status;
		}

		// update times as required
		// an Up the Stream data made has no response time of its own
		if (is_numeric($ping_time) && !$stream_up) {
			$host['cur_time'] = $ping_time;

			// maximum time
			if ($ping_time > $host['max_time']) {
				$host['max_time'] = $ping_time;
			}

			// minimum time
			if ($ping_time < $host['min_time']) {
				$host['min_time'] = $ping_time;
			}

			// average time
			/* Consistent counters cannot make this zero, but stored data that
			 * disagrees can, and PHP 8 raises DivisionByZeroError where PHP 7
			 * only warned and returned an infinity signed by the numerator.
			 * That would end the poll for this device, so fall back to the
			 * current sample instead. */
			$successful_polls = $host['total_polls'] - $host['failed_polls'];

			// an Or Device's Stream-only Ups count as polls without a response time, so its first measured one seeds the average
			if (isset($host['stream_availability']) && $host['stream_availability'] == STREAM_AVAIL_OR && $host['avg_time'] == 0) {
				$host['avg_time'] = $ping_time;
			} elseif ($successful_polls > 0) {
				$host['avg_time'] = (($successful_polls - 1)
					* $host['avg_time'] + $ping_time) / $successful_polls;
			} else {
				$host['avg_time'] = $ping_time;
			}
		}

		// the host was down, now it's recovering
		if ($host['status'] == HOST_DOWN || $host['status'] == HOST_RECOVERING) {
			// just up, change to recovering
			if ($host['status'] == HOST_DOWN) {
				$host['status']             = HOST_RECOVERING;
				$host['status_event_count'] = 1;
			} else {
				$host['status_event_count']++;
			}

			// if it's time to issue a recovery message, indicate so
			if ($host['status_event_count'] >= $ping_recovery_count) {
				// host is up, flag it that way
				$host['status'] = HOST_UP;

				$issue_log_message = true;

				$host['status_rec_date']    = time();
				$host['status_event_count'] = 0;
			}
		} else {
			// host was unknown and now is up
			$host['status'] = HOST_UP;

			$host['status_event_count'] = 0;
		}
	}

	// if the user wants a flood of information then flood them
	if ($host['status'] == HOST_UP || $host['status'] == HOST_RECOVERING) {
		// log ping result if we are to use a ping for reachability testing
		if ($ping_availability == AVAIL_SNMP_AND_PING) {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		} elseif ($ping_availability == AVAIL_SNMP) {
			if ($host['snmp_community'] == '' && $host['snmp_version'] != 3) {
				cacti_log("Device[$host_id] SNMP: Device does not require SNMP", $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			} else {
				cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			}
		} else {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		}
	} else {
		if ($ping_availability == AVAIL_SNMP_AND_PING) {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
			cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		} elseif ($ping_availability == AVAIL_SNMP) {
			cacti_log("Device[$host_id] SNMP: " . $ping->snmp_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		} else {
			cacti_log("Device[$host_id] PING: " . $ping->ping_response, $print_data_to_stdout, 'PING', POLLER_VERBOSITY_HIGH);
		}
	}

	// if there is supposed to be an event generated, do it
	if ($issue_log_message) {
		if ($host['status'] == HOST_DOWN) {
			cacti_log("Device[$host_id] ERROR: HOST EVENT: Device is DOWN Message: " . $host['status_last_error'], $print_data_to_stdout);
		} else {
			cacti_log("Device[$host_id] NOTICE: HOST EVENT: Device Returned FROM DOWN State: ", $print_data_to_stdout);
		}
	}

	db_execute_prepared('UPDATE host SET
		status = ?,
		status_event_count = ?,
		status_fail_date = FROM_UNIXTIME(?),
		status_rec_date = FROM_UNIXTIME(?),
		status_last_error = ?,
		min_time = ?,
		max_time = ?,
		cur_time = ?,
		avg_time = ?,
		total_polls = ?,
		failed_polls = ?,
		availability = ?
		WHERE id = ?
		AND deleted = ""',
		[
			$host['status'],
			$host['status_event_count'],
			$host['status_fail_date'],
			$host['status_rec_date'],
			$host['status_last_error'],
			$host['min_time'],
			$host['max_time'],
			$host['cur_time'],
			$host['avg_time'],
			$host['total_polls'],
			$host['failed_polls'],
			$host['availability'],
			$host['id']
		]
	);

	return $status;
}

/**
 * is_hexadecimal - test whether a string represents a hexadecimal number,
 * ignoring space and tab, and case insensitive.
 *
 * @param string $result The string to test
 */
function is_hexadecimal(string $result) : bool {
	$hexstr = str_replace([' ', '-'], ':', trim($result));

	$parts = explode(':', $hexstr);

	foreach ($parts as $part) {
		if (strlen($part) !== 2) {
			return false;
		}

		if (ctype_xdigit($part) === false) {
			return false;
		}
	}

	return true;
}

/**
 * strip_domain - removes the domain from a hostname
 *
 * @param string $hostname The hostname for a device
 *
 * @return string the stripped hostname
 */
function strip_domain(string $hostname) : string {
	if (is_ipaddress($hostname)) {
		return $hostname;
	}

	if (read_config_option('strip_domain') == 'on') {
		$parts = explode('.', $hostname);

		return (string) $parts[0];
	} else {
		return $hostname;
	}
}

/**
 * is_mac_address - determines if the result value is a mac address
 *
 * @param string $result Wome string to be evaluated
 *
 * @return mixed Either to result is a mac address of not
 */
function is_mac_address(string $result) : mixed {
	if (!defined('FILTER_VALIDATE_MAC')) {
		if (preg_match('/^([0-9a-f]{1,2}[\.:-]) {5}([0-9a-f]{1,2})$/i', $result)) {
			return true;
		} else {
			return false;
		}
	} else {
		return filter_var($result, FILTER_VALIDATE_MAC);
	}
}

/**
 * Determines if string is a hex value
 *
 * WARNING: The passed parameter may be altered by
 * this function
 */
function is_hex_string(string &$result) : bool {
	if ($result == '') {
		return false;
	}

	$compare = cacti_strtolower($result);

	/* strip off the 'Hex:, Hex-, and Hex-STRING:'
	 * Hex- is considered due to the stripping of 'String:' in
	 * lib/snmp.php
	 */
	if (str_starts_with($compare, 'hex-string:')) {
		$check = trim(str_ireplace('hex-string:', '', $result));
	} elseif (str_starts_with($compare, 'hex-')) {
		$check = trim(str_ireplace('hex-', '', $result));
	} else {
		return false;
	}

	$parts = explode(' ', $check);

	/* assume if something is a hex string
	   it will have a length > 1 */
	if (cacti_sizeof($parts) == 1) {
		return false;
	}

	foreach ($parts as $part) {
		if (strlen($part) !== 2) {
			return false;
		}

		if (ctype_xdigit($part) === false) {
			return false;
		}
	}

	$result = $check;

	return true;
}

/**
 * prepare_validate_result - determines if the result value is valid or not.  If not valid returns a "U"
 *
 * @param string $result The result from the poll, the result can be modified in the call
 *
 * @return mixed Either to result is valid or not
 */
function prepare_validate_result(string &$result) : mixed {
	// first trim the string
	$result = trim($result, "'\"\n\r");

	// clean off ugly non-numeric data
	if (is_numeric($result)) {
		dsv_log('prepare_validate_result', 'data is numeric', POLLER_VERBOSITY_MEDIUM);

		return true;
	}

	if ($result == 'U') {
		dsv_log('prepare_validate_result', 'data is U', POLLER_VERBOSITY_MEDIUM);

		return true;
	}

	if (is_hexadecimal($result)) {
		dsv_log('prepare_validate_result', 'data is hex', POLLER_VERBOSITY_MEDIUM);

		return hexdec($result);
	}

	if (substr_count($result, ':') || substr_count($result, '!')) {
		// looking for name value pairs
		if (substr_count($result, ' ') == 0) {
			dsv_log('prepare_validate_result', 'data has no spaces', POLLER_VERBOSITY_MEDIUM);

			return true;
		} else {
			$delim_cnt = 0;

			if (substr_count($result, ':')) {
				$delim_cnt = substr_count($result, ':');
			} elseif (strstr($result, '!')) {
				$delim_cnt = substr_count($result, '!');
			}

			$space_cnt = substr_count(trim($result), ' ');

			dsv_log('prepare_validate_result', "data has $space_cnt spaces and $delim_cnt fields which is " . (($space_cnt + 1 == $delim_cnt) ? '' : 'NOT ') . 'okay', POLLER_VERBOSITY_MEDIUM);

			return ($space_cnt + 1 == $delim_cnt);
		}
	} else {
		$result = strip_alpha($result);

		if ($result === false) {
			$result = 'U';

			return false;
		} else {
			return true;
		}
	}
}

/**
 * strip_alpha - remove non-numeric data from a string and return the numeric part
 *
 * @param mixed $string The string to be evaluated
 *
 * @return mixed Either the numeric value or false if not numeric
 */
function strip_alpha(mixed $string) : mixed {
	// strip all non numeric data
	$string = trim((string) preg_replace('/[^0-9,.+-]/', '', $string ?? ''));

	// check the easy cases first
	// it has no delimiters, and no space, therefore, must be numeric
	if (is_numeric($string)) {
		return $string;
	} else {
		return false;
	}
}

/**
 * is_valid_pathname - takes a pathname are verifies it matches file name rules
 *
 * @param string $path The pathname to be tested
 *
 * @return bool Either true or false
 */
function is_valid_pathname($path) {
	/* treat ':' as a boundary as well so the Windows drive-relative form
	 * "C:..\rra" is rejected; a slash, backslash, drive separator or string
	 * edge before/after '..' all denote traversal */
	if (preg_match('/(^|[\/\\\\:])\.\.([\/\\\\:]|$)/', trim($path))) {
		return false;
	}

	if (preg_match('/^([a-zA-Z0-9\_\.\-\\\:\/]+)$/', trim($path))) {
		return true;
	} else {
		return false;
	}
}

/**
 * dsv_log - provides debug logging when tracing Graph/Data Source creation
 *
 * @param string $message The message to output to the log
 * @param mixed  $data    The data to be carried with the message
 * @param int    $level   The level of verbosity to use
 */
function dsv_log(string $message, mixed $data = null, int $level = POLLER_VERBOSITY_LOW) : void {
	if (read_config_option('data_source_trace') == 'on') {
		cacti_log(($message . ' = ') . (is_array($data) ? json_encode($data) : ($data ?? 'NULL')), false, 'DSTRACE', $level);
	}
}

/**
 * test_data_sources
 *
 * Tests all data sources to confirm that it returns valid data.  This
 * function is used by automation to prevent the creation of graphs
 * that will never generate data.
 *
 * @param int $graph_template_id The Graph Template to test
 * @param int $host_id           The Host to test
 *
 * @return bool true or false
 */
function test_data_sources(int $graph_template_id, int $host_id, int $snmp_query_id = 0, string $snmp_index = '', array $values = []) : bool {
	$data_template_ids = array_rekey(
		db_fetch_assoc_prepared('SELECT DISTINCT data_template_id
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON gti.task_item_id = dtr.id
			WHERE gti.hash != ""
			AND gti.local_graph_id = 0
			AND dtr.local_data_id = 0
			AND gti.graph_template_id = ?',
			[$graph_template_id]),
		'data_template_id', 'data_template_id'
	);

	$test_source = db_fetch_cell_prepared('SELECT test_source
		FROM graph_templates
		WHERE id = ?',
		[$graph_template_id]);

	if (cacti_sizeof($data_template_ids) && $test_source == 'on') {
		foreach ($data_template_ids as $dt) {
			dsv_log('test_data_source', [ 'dt' => $dt, 'host_id' => $host_id, 'snmp_query_id' => $snmp_query_id, 'snmp_index' => $snmp_index, 'values' => $values]);

			if (!test_data_source($dt, $host_id, $snmp_query_id, $snmp_index, $values)) {
				return false;
			}
		}
	}

	return true;
}

/**
 * test_data_source
 *
 * Tests a single data source to confirm that it returns valid data.  This
 * function is used by automation to prevent the creation of graphs
 * that will never generate data.
 *
 * @param int    $data_template_id The Graph Template to test
 * @param int    $host_id          The Host to test
 * @param int    $snmp_query_id    The data query id
 * @param string $snmp_index       The data query index
 *
 * @return bool - true or false
 */
function test_data_source(int $data_template_id, int $host_id, int $snmp_query_id = 0, string $snmp_index = '', array $suggested_vals = []) : bool {
	global $called_by_script_server;

	$called_by_script_server = true;

	$outputs = [];

	dsv_log('test_data_source', ['data_template_id' => $data_template_id, 'host_id' => $host_id, 'snmp_query_id' => $snmp_query_id, 'snmp_index' => $snmp_index, 'suggested_vals' => $suggested_vals]);

	$data_input = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . '
		di.id, di.type_id, dtd.id AS data_template_data_id,
		dtd.data_template_id, dtd.active, dtd.rrd_step, di.name
		FROM data_template_data AS dtd
		INNER JOIN data_input AS di
		ON dtd.data_input_id=di.id
		WHERE dtd.local_data_id = 0
		AND dtd.data_template_id = ?',
		[$data_template_id]);

	dsv_log('data_input', $data_input);

	$host = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
		FROM host
		WHERE id = ?',
		[$host_id]);

	dsv_log('host', $host);

	$data_template_data_id = 0;

	if (cacti_sizeof($data_input) && $data_input['active'] == 'on') {
		$data_template_data_id = $data_input['data_template_data_id'];

		// we have to perform some additional sql queries if this is a 'query'
		if (($data_input['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER)) {
			$field = data_query_field_list($data_template_data_id);

			dsv_log('query field', $field);

			$params   = [];
			$params[] = $data_input['data_template_id'];

			if (isset($field['output_type']) && $field['output_type'] != '') {
				$output_type_sql = ' AND sqgr.snmp_query_graph_id = ?';
				$params[]        = $field['output_type'];
			} else {
				$output_type_sql = '';
			}

			$outputs_sql = 'SELECT DISTINCT ' . SQL_NO_CACHE . "
				sqgr.snmp_field_name, dtr.id as data_template_rrd_id
				FROM snmp_query_graph_rrd AS sqgr
				INNER JOIN data_template_rrd AS dtr
				ON sqgr.data_template_rrd_id = dtr.id
				WHERE sqgr.data_template_id = ?
				AND dtr.local_data_id = 0
				$output_type_sql
				ORDER BY dtr.id";

			dsv_log('outputs_sql', $outputs_sql);
			dsv_log('outputs_params', $params);

			$outputs = db_fetch_assoc_prepared($outputs_sql, $params);

			dsv_log('outputs', $outputs);
		}

		if (($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_PHP_SCRIPT_SERVER)) {
			if ($data_input['type_id'] == DATA_INPUT_TYPE_PHP_SCRIPT_SERVER) {
				$action = POLLER_ACTION_SCRIPT_PHP;
			} else {
				$action = POLLER_ACTION_SCRIPT;
			}

			$script_path = get_full_test_script_path($data_template_id, $host_id);

			dsv_log('script_path', $script_path);

			if ($script_path === false) {
				return false;
			}

			$num_output_fields_sql = 'SELECT ' . SQL_NO_CACHE . ' id
				FROM data_input_fields
				WHERE data_input_id = ?
				AND input_output = "out"
				AND update_rra="on"';

			dsv_log('num_output_fields_sql', $num_output_fields_sql);

			$num_output_fields = cacti_sizeof(db_fetch_assoc_prepared($num_output_fields_sql, [$data_input['id']]));

			dsv_log('num_output_fields', $num_output_fields);

			if ($num_output_fields == 1) {
				$data_template_rrd_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' id
					FROM data_template_rrd
					WHERE local_data_id = 0
					AND hash != ""
					AND data_template_id = ?',
					[$data_template_id]);

				$data_source_item_name = get_data_source_item_name($data_template_rrd_id);
			} else {
				$data_source_item_name = '';
			}

			dsv_log('data_source_item_name', $data_source_item_name);

			if ($action == POLLER_ACTION_SCRIPT) {
				dsv_log('script_path', $script_path);

				$output = shell_exec($script_path);
			} else {
				// Script server is a bit more complicated
				// path_php_binary is admin-set and reaches the shell below; escape
				// it so a shell metacharacter cannot inject a command (issue#7469,
				// forward-port of the release/1.2.31 fix).
				$php   = cacti_escapeshellcmd((string) read_config_option('path_php_binary'));
				$parts = explode(' ', $script_path);

				dsv_log('parts', $parts);

				if (file_exists($parts[0])) {
					unset($parts[1]);

					$script = implode(' ', $parts);

					dsv_log('script', $script);

					$output = shell_exec("$php -q $script");

					if ($output == '' || $output == false) {
						$output = 'U';
					} elseif (str_contains($output, ':U')) {
						$output = 'U';
					}
				} else {
					$output = 'U';
				}
			}

			dsv_log('output', $output);

			if (!is_numeric($output)) {
				if ($output === false || $output === null || $output == 'U') {
					return false;
				}

				$output_str = (string) $output;

				if (prepare_validate_result($output_str) === false) {
					return false;
				}
			}

			return true;
		}

		if ($data_input['type_id'] == DATA_INPUT_TYPE_HTTP) {
			include_once(CACTI_PATH_LIBRARY . '/utility.php');
			include_once(CACTI_PATH_LIBRARY . '/CactiHttpPoller.php');

			$http_fields = get_http_input_fields($data_template_data_id, $data_input['data_template_id']);

			$row = [
				'host_id'       => $host_id,
				'local_data_id' => 0,
				'rrd_name'      => 'test',
				'arg1'          => substitute_host_data($http_fields['http_url'] ?? '', '|', '|', $host_id),
				'arg2'          => $http_fields['http_json_pointer'] ?? '',
				'arg3'          => CactiHttpPollItem::encodeOptions($http_fields['http_scale'] ?? '', $http_fields['http_timeout'] ?? ''),
			];

			$reasons = [];
			$outputs = CactiHttpPoller::create((int) read_config_option('http_poller_concurrency'))->collect([$row], $reasons);
			$output  = $outputs[CactiHttpPoller::rowKey($row)] ?? 'U';

			dsv_log('HTTP output', ['output' => $output, 'reasons' => $reasons]);

			return $output !== 'U';
		}

		if ($data_input['type_id'] == DATA_INPUT_TYPE_SNMP) {
			// get host fields first
			$host_fields_sql = 'SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id=did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code IN("hostname","host_id"))
				AND did.data_template_data_id = ?
				AND did.value != ""';

			dsv_log('host_fields_sql', $host_fields_sql);
			dsv_log('host_fields_sql_params', ['data_template_data_id' => $data_template_data_id]);

			$host_fields = array_rekey(
				db_fetch_assoc_prepared($host_fields_sql,
					[$data_template_data_id]),
				'type_code', 'value'
			);

			dsv_log('SNMP host_fields', $host_fields);

			$data_template_data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id = did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
				AND did.data_template_data_id = ?',
				[$data_template_data_id]);

			dsv_log('SNMP data_template_data', $data_template_data);

			if (cacti_sizeof($data_template_data)) {
				foreach ($data_template_data as $field) {
					$key   = $field['type_code'];
					$value = $field['value'];

					dsv_log('SNMP field', $field);
					dsv_log('SNMP value', $value);

					if (!empty($suggested_vals['custom_data'][$data_template_id][$field['id']])) {
						$value = $suggested_vals['custom_data'][$data_template_id][$field['id']];

						dsv_log("SNMP value replace suggested $key", $value);
					}

					if (!empty($value) && !isset($host_fields[$key])) {
						$host_fields[$key] = $value;

						dsv_log("SNMP value replace template $key", $value);
					}
				}
			}

			dsv_log('SNMP [updated] host_fields', $host_fields);

			if (is_array($host)) {
				$host = array_merge($host, $host_fields);
			}

			dsv_log('SNMP [updated] host', $host);

			if (is_array($host)) {
				$session = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
					$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
					$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
					$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

				// a session refused at setup fails the test, as a failed get does
				$output = ($session === false ? false : cacti_snmp_session_get($session, $host['snmp_oid']));

				dsv_log('SNMP output', $output);

				if (!is_numeric($output)) {
					if (prepare_validate_result($output) === false) {
						return false;
					}
				}

				return true;
			}
		}

		if ($data_input['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY) {
			$snmp_queries = get_data_query_array($snmp_query_id);

			// get host fields first
			$host_fields = array_rekey(
				db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
					FROM data_input_fields AS dif
					LEFT JOIN data_input_data AS did
					ON dif.id=did.data_input_field_id
					WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
					AND did.data_template_data_id = ?
					AND did.value != ""', [$data_template_data_id]),
				'type_code', 'value'
			);

			dsv_log('SNMP_QUERY host_fields', $host_fields);

			$data_template_data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id=did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
				AND did.data_template_data_id = ?',
				[$data_template_data_id]);

			dsv_log('SNMP_QUERY data_template_data', $data_template_data);

			if (cacti_sizeof($data_template_data)) {
				foreach ($data_template_data as $field) {
					$key   = $field['type_code'];
					$value = $field['value'];

					dsv_log('SNMP_QUERY field', $field);

					if (!empty($suggested_vals['custom_data'][$data_template_id][$field['id']])) {
						$value = $suggested_vals['custom_data'][$data_template_id][$field['id']];

						dsv_log("SNMP_QUERY value replace suggested $key", $value);
					}

					if (!empty($value) && !isset($host_fields[$key])) {
						$host_fields[$key] = $value;

						dsv_log("SNMP_QUERY value replace template $key", $value);
					}
				}
			}

			dsv_log('SNMP_QUERY [updated] host_fields', $host_fields);

			if (is_array($host)) {
				$host = array_merge($host, $host_fields);
			}

			dsv_log('SNMP_QUERY [updated] host', $host);

			if (cacti_sizeof($outputs) && cacti_sizeof($snmp_queries)) {
				foreach ($outputs as $output) {
					$oid = null;

					if (isset($snmp_queries['fields'][$output['snmp_field_name']]['oid'])) {
						$oid = $snmp_queries['fields'][$output['snmp_field_name']]['oid'] . '.' . $snmp_index;

						if (isset($snmp_queries['fields'][$output['snmp_field_name']]['oid_suffix'])) {
							$oid .= '.' . $snmp_queries['fields'][$output['snmp_field_name']]['oid_suffix'];
						}
					}

					if (!empty($oid) && is_array($host)) {
						$session = cacti_snmp_session($host['hostname'], $host['snmp_community'], $host['snmp_version'],
							$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'], $host['snmp_priv_passphrase'],
							$host['snmp_priv_protocol'], $host['snmp_context'], $host['snmp_engine_id'], $host['snmp_port'],
							$host['snmp_timeout'], $host['ping_retries'], $host['max_oids']);

						// a session refused at setup fails the test, as a failed get does
						$output = ($session === false ? false : cacti_snmp_session_get($session, $oid));

						if (!is_numeric($output)) {
							if (prepare_validate_result($output) === false) {
								return false;
							}
						}

						return true;
					}
				}
			}
		} elseif (($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER)) {
			$script_queries = get_data_query_array($snmp_query_id);

			// get host fields first
			$host_fields = array_rekey(
				db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
					FROM data_input_fields AS dif
					LEFT JOIN data_input_data AS did
					ON dif.id=did.data_input_field_id
					WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
					AND did.data_template_data_id = ?
					AND did.value != ""', [$data_template_data_id]),
				'type_code', 'value'
			);

			dsv_log('SCRIPT host_fields', $host_fields);

			$data_template_fields = array_rekey(
				db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
					FROM data_input_fields AS dif
					LEFT JOIN data_input_data AS did
					ON dif.id=did.data_input_field_id
					WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
					AND did.data_template_data_id = ?
					AND did.value != ""', [$data_template_data_id]),
				'type_code', 'value'
			);

			$data_template_data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.id, dif.type_code, did.value
				FROM data_input_fields AS dif
				LEFT JOIN data_input_data AS did
				ON dif.id=did.data_input_field_id
				WHERE (type_code LIKE "snmp_%" OR type_code="hostname")
				AND did.data_template_data_id = ?',
				[$data_template_data_id]);

			dsv_log('SCRIPT data_template_data', $data_template_data);

			if (cacti_sizeof($data_template_data)) {
				foreach ($data_template_data as $field) {
					$key   = $field['type_code'];
					$value = $field['value'];

					dsv_log('SCRIPT field', $field);

					if (!empty($suggested_vals['custom_data'][$data_template_id][$field['id']])) {
						$value = $suggested_vals['custom_data'][$data_template_id][$field['id']];

						dsv_log("SCRIPT value replace suggested $key", $value);
					}

					if (!empty($value) && !isset($host_fields[$key])) {
						$host_fields[$key] = $value;

						dsv_log("SCRIPT value replace template $key", $value);
					}
				}
			}

			dsv_log('SCRIPT [updated] host_fields', $host_fields);

			if (is_array($host)) {
				$host = array_merge($host, $host_fields);
			}

			dsv_log('SCRIPT [updated] host', $host);

			if (cacti_sizeof($outputs) && cacti_sizeof($script_queries)) {
				foreach ($outputs as $output) {
					$script_path = null;

					if (isset($script_queries['fields'][$output['snmp_field_name']]['query_name'])) {
						$identifier = $script_queries['fields'][$output['snmp_field_name']]['query_name'];

						if ($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER) {
							$action = POLLER_ACTION_SCRIPT;

							$prepend = '';

							if (isset($script_queries['arg_prepend']) && $script_queries['arg_prepend'] != '') {
								$prepend = $script_queries['arg_prepend'];
							}

							$query_path = get_script_query_path(trim($prepend . ' ' . $script_queries['arg_get'] . ' ' . $identifier . ' "' . $snmp_index . '"'), $script_queries['script_path'], $host_id);

							/* A rejected path comes back as '', and "php -q " with no
							 * script would block the web request reading stdin. */
							if ($query_path === '') {
								return false;
							}

							$script_path = cacti_escapeshellcmd((string) read_config_option('path_php_binary')) . ' -q ' . $query_path;
						} else {
							$action      = POLLER_ACTION_SCRIPT;
							$script_path = get_script_query_path(trim(($script_queries['arg_prepend'] ?? '') . ' ' . $script_queries['arg_get'] . ' ' . $identifier . ' "' . $snmp_index . '"'), $script_queries['script_path'], $host_id);

							// Running an empty command throws a ValueError on PHP 8.
							if ($script_path === '') {
								return false;
							}
						}
					}

					if (isset($script_path)) {
						$output = shell_exec($script_path);

						if (!is_numeric($output)) {
							$output_str = (string) $output;

							// as for scripts above, a U output means the graph would never have data
							if ($output === null || trim($output_str) == 'U' || prepare_validate_result($output_str) === false) {
								return false;
							}
						}

						return true;
					}
				}
			}
		}
	}

	return false;
}

/**
 * substitute_script_path - performs a single-pass, quote-aware substitution of
 * <field> tokens in a data-input command template using pre-escaped values.
 *
 * Each <name> token in the ORIGINAL template is replaced at most once from the
 * supplied map; substituted values are never re-scanned, so a field whose value
 * contains another field's <token> cannot splice an already-escaped payload into
 * a neighbouring quoted region (second-order breakout, GHSA-fq9x-x3vf-3vf2).
 *
 * The scanner tracks the template's own shell-quoting state so a resolved value -
 * which cacti_escapeshellarg() has already wrapped in its own quotes - is never
 * left sitting inside a quote the template introduced. A self-quoting value the
 * template wraps exactly ("<arg>" or '<arg>') simply sheds that pair; one embedded
 * anywhere else inside a quoted word ("prefix<arg>", "<arg>suffix", "<a><b>") has
 * the template's quoting briefly closed around the value, so $(...)/backticks in
 * the value cannot be re-interpreted by an outer double quote (GHSA-5v3j-wcrr-jxjg).
 * The scanner also follows the template's own $(...) and backtick command
 * substitutions as nested contexts with their own quoting, so a token placed
 * inside $(...) is judged against that fresh context rather than a suspended
 * outer quote. Fields inside backticks are rejected because backtick preprocessing
 * can interpret their contents before the nested shell sees the field quotes.
 * A dangling (odd) run of template backslashes immediately before such a value is
 * normalised to an even run first, so it cannot escape the quote that must open or
 * close around the value and leave the shell with an unmatched quote.
 *
 * A resolved value that is NOT self-quoting - the trusted path_* tokens resolve to
 * raw configuration values that the callers do not shell-escape - is substituted
 * in place so the template keeps its own quotes. That leaves a spaced path such as
 * "<path_php_binary>" validly quoted for the shell and leaves a bare
 * <path_cacti>/scripts/x.php unquoted for the PHP script server, which resolves the
 * first token as a filesystem path rather than through a shell.
 *
 * @param string $template       The command template containing <field> tokens
 * @param array  $escaped_values Map of field name => already-escaped value
 *
 * @return string The template with all known tokens substituted once; unknown
 *                tokens are left intact for the caller's trailing cleanup to strip
 */
function substitute_script_path(string $template, array $escaped_values) : string {
	$out = '';
	$len = strlen($template);
	$i   = 0;

	// Stack of parsing frames so a command substitution ($(...)) or backtick is
	// scanned with its own fresh quoting context, exactly as /bin/sh re-parses
	// it. Without this the scanner would believe an outer double quote still
	// protects a value that actually sits inside a nested command substitution,
	// where $(...) and backticks are live again. Each frame:
	//   quote      - the shell quote this frame currently has open ('', '"', "'")
	//   quoteEmpty - true while that open quote has emitted no content yet
	//   kind       - 'top', 'cmdsub' (entered via $(...)) or 'backtick'
	$stack = [['quote' => '', 'quoteEmpty' => false, 'kind' => 'top']];

	while ($i < $len) {
		$top   = count($stack) - 1;
		$quote = $stack[$top]['quote'];
		$ch    = $template[$i];

		if ($ch === '<' && preg_match('/\G<([A-Za-z0-9_]+)>/', $template, $m, 0, $i)) {
			$tokenLen = strlen($m[0]);

			if (array_key_exists($m[1], $escaped_values)) {
				$value = $escaped_values[$m[1]];

				// a value is self-defending only when it carries its own matched
				// shell quotes (cacti_escapeshellarg() output); trusted raw path_*
				// values are not, so they keep whatever quoting the template gave
				$valLen     = strlen($value);
				$selfQuoted = $valLen >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$valLen - 1] === $value[0];

				// Backtick substitutions preprocess their contents before parsing
				// shell quotes. A backtick in a quoted field can close that outer
				// substitution. Refuse fields anywhere inside it, including $().
				if ($selfQuoted) {
					foreach ($stack as $frame) {
						if ($frame['kind'] === 'backtick') {
							return '';
						}
					}
				}

				if (!$selfQuoted) {
					// trusted raw value (path_* config): substitute in place so the
					// template's own quotes (if any) survive around the value
					$out .= $value;
				} elseif ($quote === '') {
					// outside any template quote the value stands on its own quotes.
					// A dangling (odd) run of backslashes right before it would escape
					// its opening quote (\'x' -> literal quote + unmatched quote); shed
					// one so the run is even and the quote still opens
					if ((strlen($out) - strlen(rtrim($out, '\\'))) % 2 === 1) {
						$out = substr($out, 0, -1);
					}

					// A $ glued directly before those quotes (e.g. $<arg> resolving
					// to a self-quoted 'x;id') would form $'...'/$"..." ANSI-C/locale
					// quoting, re-reading the span the scanner cannot model. An even
					// (zero counts) backslash run leaves the $ literal; refuse it.
					// This must run after the shed above: for $\<arg> the shed removes
					// the backslash and leaves the $ directly before the value.
					if (substr($out, -1) === '$') {
						$b = substr($out, 0, -1);

						if ((strlen($b) - strlen(rtrim($b, '\\'))) % 2 === 0) {
							return '';
						}
					}

					$out .= $value;
				} elseif ($stack[$top]['quoteEmpty'] && ($i + $tokenLen) < $len && $template[$i + $tokenLen] === $quote) {
					// template wrapped the token exactly ("<arg>"): drop the pair
					// so the already-escaped value stands on its own
					$out   = substr($out, 0, -1);
					$out .= $value;
					$i    += 1;
					$stack[$top]['quote'] = '';
				} else {
					// token sits inside a larger quoted word: close the template's
					// quoting around the value so it cannot be re-interpreted. A
					// dangling backslash inside double quotes would escape that closing
					// quote. Inside single quotes every backslash is literal and must stay.
					if ($quote === '"' && (strlen($out) - strlen(rtrim($out, '\\'))) % 2 === 1) {
						$out = substr($out, 0, -1);
					}

					$out .= $quote . $value . $quote;
				}

				$i                        += $tokenLen;
				$stack[$top]['quoteEmpty'] = false;

				continue;
			}

			// unknown token: leave intact for the caller's trailing cleanup
			$out .= $m[0];
			$i                        += $tokenLen;
			$stack[$top]['quoteEmpty'] = false;

			continue;
		}

		// inside single quotes everything is literal until the closing quote;
		// command substitution and backticks are not active there
		if ($quote === "'") {
			if ($ch === "'") {
				$stack[$top]['quote'] = '';
			}

			$out .= $ch;
			$stack[$top]['quoteEmpty'] = false;
			$i++;

			continue;
		}

		// These constructs change how the shell interprets quoting around a
		// field. Simple ${name} expansion is safe; its operators and here-docs
		// need a full shell parser. Line continuations can conceal their syntax.
		if ($ch === '\\' && ($template[$i + 1] ?? '') === "\n" ||
			$ch    === '\\' && substr($template, $i + 1, 2) === "\r\n" ||
			$quote === '' && $ch === '<' && ($template[$i + 1] ?? '') === '<') {
			return '';
		}

		if ($ch === '$' && ($template[$i + 1] ?? '') === '{') {
			if (!preg_match('/\G\$\{(?:[A-Za-z_][A-Za-z0-9_]*|[0-9]+|[@*?#$!\-])\}/', $template, $variable, 0, $i)) {
				return '';
			}
			$out .= $variable[0];
			$i += strlen($variable[0]);
			$stack[$top]['quoteEmpty'] = false;

			continue;
		}

		// Grouping, case patterns, comments and redirections require shell grammar
		// beyond this quote scanner. Reject the whole template before an ambiguous
		// closing parenthesis can expose field values to the outer quote context.
		if ($quote === '' && $stack[$top]['kind'] !== 'top' &&
			($ch === '(' || $ch === '#' || $ch === '<' || $ch === '>' ||
				preg_match('/\Gcase(?=\s|$)/', $template, $unused, 0, $i) &&
				($i === 0 || str_contains(" \t\r\n;|&(", $template[$i - 1])))) {
			return '';
		}

		// unquoted or inside double quotes: $(...) and backticks start a nested
		// shell context whose quoting is independent of this frame, so push a
		// fresh frame and judge any token inside against that context
		if ($ch === '$' && $i + 1 < $len && $template[$i + 1] === '(') {
			// the substitution is content of this frame's open quote, so a token
			// right after its close must not be treated as an exact wrap
			$stack[$top]['quoteEmpty'] = false;

			$out .= '$(';
			$i      += 2;
			$stack[] = ['quote' => '', 'quoteEmpty' => false, 'kind' => 'cmdsub'];

			continue;
		}

		if ($ch === ')' && $quote === '' && $stack[$top]['kind'] === 'cmdsub') {
			array_pop($stack);
			$out .= ')';
			$i++;

			continue;
		}

		if ($ch === '`') {
			// an unescaped backtick is live command substitution both unquoted and
			// inside double quotes; only the matching close sits at quote-state ''
			if ($stack[$top]['kind'] === 'backtick' && $quote === '') {
				array_pop($stack);
			} else {
				$stack[$top]['quoteEmpty'] = false;
				$stack[]                   = ['quote' => '', 'quoteEmpty' => false, 'kind' => 'backtick'];
			}

			$out .= '`';
			$i++;

			continue;
		}

		if ($quote === '') {
			if ($ch === '"' || $ch === "'") {
				// an unescaped $ glued directly before a quote turns the quoted
				// span into ANSI-C ($'...') or locale ($"...") quoting, which this
				// scanner does not model - $'\x3b' would decode to a live ';'. The
				// run of backslashes before the $ is even (zero counts), so the $
				// is literal shell text, not an escaped \$. Refuse, matching the
				// function's stance on constructs it cannot faithfully track.
				if (substr($out, -1) === '$') {
					$b = substr($out, 0, -1);

					if ((strlen($b) - strlen(rtrim($b, '\\'))) % 2 === 0) {
						return '';
					}
				}

				$stack[$top]['quote']      = $ch;
				$stack[$top]['quoteEmpty'] = true;
				$out .= $ch;
				$i++;

				continue;
			}

			if ($ch === '\\' && $i + 1 < $len) {
				$next = $template[$i + 1];

				// pair the backslash only with a character whose shell meaning it
				// must neutralise (a quote that could toggle quote-state, another
				// backslash, or a $/backtick that would otherwise open a command
				// substitution); for anything else - notably a <token> start -
				// emit just the backslash so \<arg> still substitutes
				if ($next === '"' || $next === "'" || $next === '\\' || $next === '$' || $next === '`') {
					$out .= $ch . $next;
					$i   += 2;

					continue;
				}

				$out .= $ch;
				$i++;

				continue;
			}
		} elseif ($quote === '"') {
			if ($ch === '"') {
				$stack[$top]['quote'] = '';
				$out .= $ch;
				$i++;

				continue;
			}

			if ($ch === '\\' && $i + 1 < $len) {
				$next = $template[$i + 1];

				// inside double quotes a backslash is literal unless it escapes one
				// of " ' \ $ ` - escaping $/` keeps a \$(...) or \`...` from being
				// treated as a live command substitution
				if ($next === '"' || $next === "'" || $next === '\\' || $next === '$' || $next === '`') {
					$out .= $ch . $next;
					$i                        += 2;
					$stack[$top]['quoteEmpty'] = false;

					continue;
				}

				$out .= $ch;
				$i++;
				$stack[$top]['quoteEmpty'] = false;

				continue;
			}
		}

		$out .= $ch;
		$stack[$top]['quoteEmpty'] = false;
		$i++;
	}

	return $out;
}

/**
 * Gets the full path to the script to execute to obtain data for a
 * given data template for testing. this function does not work on
 * SNMP actions, only script-based actions
 *
 * @param int $data_template_id The ID of the data template
 * @param int $host_id          The ID of the host device
 *
 * @return mixed The full script path or (bool) false for an error
 */
function get_full_test_script_path(int $data_template_id, int $host_id) : mixed {
	$data_source = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . '
		dtd.id,
		dtd.data_input_id,
		di.type_id,
		di.input_string
		FROM data_template_data AS dtd
		INNER JOIN data_input AS di
		ON dtd.data_input_id = di.id
		WHERE dtd.local_data_id = 0
		AND dtd.data_template_id = ?',
		[$data_template_id]);

	if (!is_array($data_source)) {
		return false;
	}

	$data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . " dif.data_name, did.value
		FROM data_input_fields AS dif
		LEFT JOIN data_input_data AS did
		ON dif.id = did.data_input_field_id
		WHERE dif.data_input_id  = ?
		AND did.data_template_data_id = ?
		AND dif.input_output = 'in'",
		[$data_source['data_input_id'], $data_source['id']]);

	$full_path = $data_source['input_string'];

	$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$host_id]);

	$escaped_values = [];

	if (cacti_sizeof($data) && is_array($host)) {
		foreach ($data as $item) {
			if (isset($host[$item['data_name']])) {
				/* only the hostname column may legitimately need percent
				 * stripping on Windows; other host columns (e.g. SNMP
				 * community/credentials) can contain a literal '%'. */
				$value = cacti_escapeshellarg_cmd($host[$item['data_name']], true, $item['data_name'] === 'hostname');
			} elseif ($item['data_name'] == 'host_id' || $item['data_name'] == 'hostid') {
				$value = cacti_escapeshellarg($host['id']);
			} else {
				$value = cacti_escapeshellarg_cmd((string) $item['value']);
			}

			$escaped_values[$item['data_name']] = $value;
		}
	}

	/* the well-known path tokens resolve to trusted configuration values; field
	 * names take precedence so behaviour matches the historical field-first order */
	$escaped_values += [
		'path_cacti'      => CACTI_PATH_BASE,
		'path_snmpget'    => read_config_option('path_snmpget'),
		'path_php_binary' => read_config_option('path_php_binary'),
	];

	/* single-pass substitution over the original template prevents a field whose
	 * value contains another field's <token> from re-injecting an escaped payload
	 * into an already-quoted region (GHSA-fq9x-x3vf-3vf2) */
	$full_path = substitute_script_path($full_path, $escaped_values);

	if ($full_path === '') {
		cacti_log(sprintf('WARNING: Data Input[%d] for Data Template[%d] and Device[%d] produced an empty command, its input string is empty or uses shell syntax that cannot be substituted safely', $data_source['data_input_id'], $data_template_id, $host_id), false);

		return false;
	}

	/**
	 * sometimes a certain input value will not have anything entered... null out these fields
	 * in the input string so we don't mess up the script
	 */
	if (preg_match_all('/<[A-Za-z0-9_]+>/', $full_path, $matches)) {
		cacti_log(sprintf('WARNING: Test command for Data Template[%d] and Device[%d] contains unresolved substitution variables %s.  Positional arguments may be misaligned.', $data_template_id, $host_id, implode(', ', array_unique($matches[0]))), false, 'POLLER');

		$full_path = preg_replace('/(<[A-Za-z0-9_]+>)+/', '', $full_path) ?? '';
	}

	return $full_path;
}

/**
 * get_full_script_path - gets the full path to the script to execute to obtain data for a
 * given data source. this function does not work on SNMP actions, only script-based actions
 *
 * @param int $local_data_id The ID of the data source
 *
 * @return mixed The full script path or (bool) false for an error
 */
function get_full_script_path(int $local_data_id) : mixed {
	$data_source = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' dtd.id, dtd.data_input_id,
		di.type_id, di.input_string
		FROM data_template_data AS dtd
		INNER JOIN data_input AS di
		ON dtd.data_input_id = di.id
		WHERE dtd.local_data_id = ?',
		[$local_data_id]);

	if (!is_array($data_source)) {
		return false;
	}

	// snmp-actions don't have paths
	if (($data_source['type_id'] == DATA_INPUT_TYPE_SNMP) || ($data_source['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY)) {
		return false;
	}

	$data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . " dif.data_name, dif.type_code, did.value
		FROM data_input_fields AS dif
		LEFT JOIN data_input_data AS did
		ON dif.id = did.data_input_field_id
		WHERE dif.data_input_id = ?
		AND did.data_template_data_id = ?
		AND dif.input_output = 'in'",
		[$data_source['data_input_id'], $data_source['id']]);

	$full_path = $data_source['input_string'];

	$escaped_values = [];

	if (cacti_sizeof($data)) {
		foreach ($data as $item) {
			/* only hostname-class fields may legitimately need percent
			 * stripping on Windows; other input fields (e.g. SNMP
			 * community/credentials) can contain a literal '%'. */
			$value = cacti_escapeshellarg_cmd($item['value'], true, $item['type_code'] === 'hostname');

			if ($value == '') {
				$value = "''";
			}

			$escaped_values[$item['data_name']] = $value;
		}
	}

	/* the well-known path tokens resolve to trusted configuration values; field
	 * names take precedence so behaviour matches the historical field-first order */
	$escaped_values += [
		'path_cacti'      => CACTI_PATH_BASE,
		'path_snmpget'    => read_config_option('path_snmpget'),
		'path_php_binary' => read_config_option('path_php_binary'),
	];

	/* single-pass substitution over the original template prevents a field whose
	 * value contains another field's <token> from re-injecting an escaped payload
	 * into an already-quoted region (GHSA-fq9x-x3vf-3vf2) */
	$full_path = substitute_script_path($full_path, $escaped_values);

	if ($full_path === '') {
		cacti_log(sprintf('WARNING: Data Input[%d] for Data Source[%d] produced an empty command, its input string is empty or uses shell syntax that cannot be substituted safely', $data_source['data_input_id'], $local_data_id), false);

		return false;
	}

	/* sometimes a certain input value will not have anything entered... null out these fields
	in the input string so we don't mess up the script */
	if (preg_match_all('/<[A-Za-z0-9_]+>/', $full_path, $matches)) {
		$host_id = db_fetch_cell_prepared('SELECT host_id FROM data_local WHERE id = ?', [$local_data_id]);

		cacti_log(sprintf('WARNING: Command for Data Source[%d] on Device[%d] contains unresolved substitution variables %s.  Positional arguments may be misaligned.  Check the Data Input Method and its field values.', $local_data_id, (int)$host_id, implode(', ', array_unique($matches[0]))), false, 'POLLER');

		$full_path = preg_replace('/(<[A-Za-z0-9_]+>)+/', '', $full_path) ?? '';
	}

	return $full_path;
}

/**
 * get_data_source_item_name - gets the name of a data source item or generates a new one if one does not
 * already exist
 *
 * @param int $data_template_rrd_id The ID of the data source item
 *
 * @return mixed The name of the data source item or an empty string for an error
 */
function get_data_source_item_name(int $data_template_rrd_id) : mixed {
	if (empty($data_template_rrd_id)) {
		return '';
	}

	$data_source = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . '
		dtr.data_source_name, dtd.name
		FROM data_template_rrd AS dtr
		INNER JOIN data_template_data AS dtd
		ON dtr.local_data_id = dtd.local_data_id
		WHERE dtr.id = ?',
		[$data_template_rrd_id]
	);

	if (!is_array($data_source)) {
		return '';
	}

	// use the cacti ds name by default or the user defined one, if entered
	if (empty($data_source['data_source_name'])) {
		// limit input to 19 characters
		$data_source_name = clean_up_name($data_source['name']);

		return substr(cacti_strtolower($data_source_name), 0, (19 - strlen('' . $data_template_rrd_id))) . $data_template_rrd_id;
	} else {
		return $data_source['data_source_name'];
	}
}

/**
 * data_source_path_is_clean - checks the file part of a data source path for
 * characters that rrdtool's own argument tokenizer would split or unquote
 *
 * rrdtool re-tokenizes the arguments it is given, and it does not decode the
 * quoting that cacti_escapeshellarg() adds, so whitespace or a quote inside the
 * file name splits one path into several arguments. The RRA directory itself
 * (the <path_rra> token or the configured directory) is not examined, so a
 * configured directory that contains a space keeps working.
 *
 * @param string $path The stored or expanded data source path
 *
 * @return bool True when the part after the RRA directory has no control
 *              character, whitespace or quote
 */
function data_source_path_is_clean(string $path) : bool {
	$prefixes = ['<path_rra>/'];

	if (defined('CACTI_PATH_RRA')) {
		$prefixes[] = rtrim((string) CACTI_PATH_RRA, '/') . '/';
	}

	foreach ($prefixes as $prefix) {
		if (str_starts_with($path, $prefix)) {
			$path = substr($path, strlen($prefix));

			break;
		}
	}

	return preg_match('/[\x00-\x20\x7f\'"]/', $path) === 0;
}

/**
 * Gets the full path to the .rrd file associated with a given data source
 *
 * @param int  $local_data_id The ID of the data source
 * @param bool $expand_paths  Whether to expand the <path_rra> variable into its full path or not
 *
 * @return string the full path to the data source or an empty string for an error
 */
function get_data_source_path(int $local_data_id, bool $expand_paths) : string {
	static $data_source_path_cache = [];

	if (empty($local_data_id)) {
		return '';
	}

	if (isset($data_source_path_cache[$expand_paths][$local_data_id])) {
		return $data_source_path_cache[$expand_paths][$local_data_id];
	}

	$data_source = db_fetch_row_prepared('SELECT name, data_source_path
		FROM data_template_data AS dtd
		WHERE local_data_id = ?',
		[$local_data_id]);

	if (cacti_sizeof($data_source)) {
		if (empty($data_source['data_source_path'])) {
			// no custom path was specified
			$data_source_path = generate_data_source_path($local_data_id);
		} elseif (!strstr($data_source['data_source_path'], '/')) {
			$data_source_path = '<path_rra>/' . $data_source['data_source_path'];
		} else {
			$data_source_path = $data_source['data_source_path'];
		}

		// whether to show the "actual" path or the <path_rra> variable name (for edit boxes)
		if ($expand_paths === true) {
			$data_source_path = str_replace('<path_rra>/', CACTI_PATH_RRA . '/', $data_source_path);

			/* data_source_path is stored without path validation, so a custom
			 * value can hold a traversal or an absolute path and steer the RRD
			 * write outside the RRA directory (into the web root, for example).
			 * Contain it here, where every consumer resolves the path, and fall
			 * back to the generated location when it escapes.  Folders listed in
			 * Additional RRDfile Folders are allowed, and a path into one that
			 * cannot be reached now is kept, because the replacement is saved. */
			if ((!data_source_path_is_allowed($data_source_path) && !data_source_path_in_unavailable_folder($data_source_path)) || !data_source_path_is_clean($data_source_path)) {
				cacti_log(sprintf('SECURITY: Data source %d has a data_source_path that escapes the RRA directory or contains whitespace or quotes (%s).  Using the generated path instead.', $local_data_id, $data_source['data_source_path']), false, 'POLLER');

				$data_source_path = str_replace('<path_rra>/', CACTI_PATH_RRA . '/', generate_data_source_path($local_data_id));
			}
		}

		$data_source_path_cache[$expand_paths][$local_data_id] = $data_source_path;

		return $data_source_path;
	}

	return '';
}

/**
 * data_source_path_rra_names - the names that a stored path can have below the RRA directory
 *
 * A stored path can be relative, start with a placeholder or be absolute, and can
 * hold repeated slashes, "." or ".." parts, backslashes and surrounding blanks. All
 * spellings of one file give the same name. The file does not have to exist.
 *
 * @param string $path The stored data source path
 * @param string $root The RRA directory
 * @param string $base The Cacti installation directory
 *
 * @return array<int,string> The names relative to the RRA directory. A path outside of it has none.
 */
function data_source_path_rra_names(string $path, string $root, string $base) : array {
	if (str_contains($path, "\0")) {
		return [];
	}

	$path     = str_replace(['<path_rra>', '<path_cacti>'], [$root, $base], trim($path));
	$resolved = realpath($root);
	$names    = [];

	// Core joins a path with one or more slashes, so an empty or "." part does not change the file
	$clean = static function (string $value) : string {
		$parts = [];

		foreach (explode('/', $value) as $part) {
			if ($part === '..') {
				array_pop($parts);
			} elseif ($part !== '' && $part !== '.') {
				$parts[] = $part;
			}
		}

		return (str_starts_with($value, '/') ? '/' : '') . implode('/', $parts);
	};

	$roots = [$clean(str_replace(DIRECTORY_SEPARATOR, '/', $root))];

	if ($resolved !== false) {
		$roots[] = $clean(str_replace(DIRECTORY_SEPARATOR, '/', $resolved));
	}

	$is_full  = static fn (string $value) : bool => preg_match('~^(?:/|[a-z]:)~i', $value) === 1;
	$relative = static function (string $value) use ($roots, $is_full) : string {
		foreach ($roots as $directory) {
			if (strncasecmp($value, $directory . '/', strlen($directory) + 1) === 0) {
				return substr($value, strlen($directory) + 1);
			}
		}

		return $is_full($value) ? '' : $value;
	};

	// A backslash separates directories on Windows and can be part of a name elsewhere
	foreach (array_unique([$path, str_replace('\\', '/', $path)]) as $value) {
		$value   = $clean($value);
		$names[] = $relative($value);

		if ($resolved === false || $value === '') {
			continue;
		}

		// The path can also reach the file through a link
		$full      = $is_full($value) ? $value : $roots[0] . '/' . $value;
		$slash     = (int) strrpos($full, '/');
		$directory = realpath(substr($full, 0, $slash) . '/');

		if ($directory !== false) {
			$file = $directory . substr($full, $slash);

			if (is_link($file)) {
				$file = (string) realpath($file);
			}
			$names[] = $relative($clean(str_replace(DIRECTORY_SEPARATOR, '/', $file)));
		}
	}

	return array_values(array_unique(array_filter($names, static fn (string $name) : bool => $name !== '')));
}

/**
 * data_source_path_within_rra - checks that an expanded RRD path stays in the RRA dir
 *
 * Containment is both lexical and realpath-based: the path must sit under
 * CACTI_PATH_RRA with no parent-reference segment, and no existing ancestor
 * segment may be a symlink that pivots the resolved location outside the RRA
 * tree. Redundant and trailing slashes (e.g. a path_rra setting saved with a
 * trailing slash) are normalised first so they are not mistaken for an escape.
 * The final RRD file itself is allowed not to exist yet, mirroring
 * validate_relative_path_within()'s handling of not-yet-created files.
 *
 * @param string $path The expanded data source path
 *
 * @return bool True when the path resolves inside the RRA directory
 */
function data_source_path_within_rra(string $path) : bool {
	if ($path === '' || str_contains($path, "\0")) {
		return false;
	}

	/* Collapse repeated slashes and drop any trailing slash from the RRA root
	 * before comparing. A path_rra setting saved with a trailing slash makes
	 * CACTI_PATH_RRA end in '/', so the '<path_rra>/' -> CACTI_PATH_RRA . '/'
	 * expansion every consumer performs yields '<rra>//0/x.rrd'. The doubled
	 * slash is an empty path segment, not a traversal, so normalise it here
	 * instead of rejecting a legitimate file as escaping the RRA directory. */
	$base   = rtrim((string) preg_replace('#/+#', '/', str_replace('\\', '/', (string) CACTI_PATH_RRA)), '/');
	$target = (string) preg_replace('#/+#', '/', str_replace('\\', '/', $path));

	if ($base === '' || $target === '') {
		return false;
	}

	if (strncmp($target, $base . '/', strlen($base) + 1) !== 0) {
		return false;
	}

	$parts = [];

	foreach (explode('/', substr($target, strlen($base) + 1)) as $segment) {
		if ($segment === '' || $segment === '.' || $segment === '..') {
			return false;
		}

		$parts[] = $segment;
	}

	// realpath() re-stats every ancestor directory of the RRA root on each call;
	// that root doesn't change within a process, so resolve it once and reuse it.
	static $base_real_cache = [];

	if (!array_key_exists(CACTI_PATH_RRA, $base_real_cache)) {
		$base_real_cache[CACTI_PATH_RRA] = realpath(CACTI_PATH_RRA);
	}

	$base_real = $base_real_cache[CACTI_PATH_RRA];

	if ($base_real === false) {
		return false;
	}

	$walk             = $base_real;
	$deepest_existing = $base_real;

	foreach ($parts as $segment) {
		$walk .= '/' . $segment;

		// is_link() must be tested before file_exists(): file_exists() follows
		// the link and is false for a dangling symlink, so a symlink segment
		// whose target does not exist yet would otherwise be skipped and the
		// lexically-contained path accepted - then resolve outside the RRA root
		// once that target is created before the recursive directory/RRD build.
		if (is_link($walk)) {
			return false;
		}

		if (file_exists($walk)) {
			$deepest_existing = $walk;
		}
	}

	$resolved = realpath($deepest_existing);

	return $resolved !== false && cacti_path_is_within($resolved, $base_real);
}

/**
 * The folders an administrator listed in the Additional RRDfile Folders setting, one on each line.
 * A folder that is not absolute, and the root of a file system, are left out.
 *
 * @param string|null $setting The folders; defaults to the setting
 *
 * @return list<string> The folders as entered, without a trailing slash
 */
function rrd_listed_folders(?string $setting = null) : array {
	$setting ??= (string) read_config_option('rrd_additional_paths');

	$folders = [];

	foreach (preg_split('/\R/', $setting) ?: [] as $folder) {
		$folder = rtrim(trim($folder), '/\\');

		if (preg_match('#^([A-Za-z]:[\\\\/]|/)[^\\\\/]#', $folder) === 1) {
			$folders[] = $folder;
		}
	}

	return $folders;
}

/**
 * The listed folders that can be reached now, with links followed.
 *
 * @param string|null $setting The folders; defaults to the setting
 *
 * @return list<string> The resolved folders
 */
function rrd_additional_folders(?string $setting = null) : array {
	$folders = [];

	foreach (rrd_listed_folders($setting) as $folder) {
		$real = realpath($folder);

		if ($real !== false && is_dir($real) && dirname($real) !== $real) {
			$folders[] = $real;
		}
	}

	return $folders;
}

/**
 * Tell whether a path is absolute and has no parent reference or NUL byte.
 *
 * @param string $path The expanded RRDfile path
 *
 * @return bool True when the path can be compared with a folder
 */
function data_source_path_is_plain(string $path) : bool {
	return !str_contains($path, "\0") && preg_match('#^([A-Za-z]:[\\\\/]|/)#', $path) === 1 && preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $path) !== 1;
}

/**
 * Tell whether a file is in one of the additional RRDfile folders.  Links are followed first.  The
 * file and its folder may be missing, but the listed folder must exist.  With an RRDtool proxy the
 * folders are on its server, so only the names are compared.
 *
 * @param string $path The expanded RRDfile path
 *
 * @return bool True when the path resolves inside an additional folder
 */
function data_source_path_in_additional_folder(string $path) : bool {
	if (!data_source_path_is_plain($path)) {
		return false;
	}

	if (read_config_option('storage_location') > 0) {
		foreach (rrd_listed_folders() as $folder) {
			if (str_starts_with($path, $folder . '/')) {
				return true;
			}
		}

		return false;
	}

	$folders = rrd_additional_folders();

	if ($folders === []) {
		return false;
	}

	$existing = $path;

	while (!file_exists($existing)) {
		// a link without a target could lead anywhere once the target is created
		if (is_link($existing) || dirname($existing) === $existing) {
			return false;
		}

		$existing = dirname($existing);
	}

	$real = (string) realpath($existing);

	foreach ($folders as $folder) {
		if (cacti_path_is_within($real, $folder)) {
			return true;
		}
	}

	return false;
}

/**
 * List the names a path has when the links in it are followed one at a time, the path itself first.
 * Unlike realpath() this works when the target is missing.
 *
 * @param string $path An absolute path
 *
 * @return list<string> The names
 */
function data_source_path_link_names(string $path) : array {
	$names = [];

	// a path goes through one or two links in practice; the limit ends a link that points into itself
	while (data_source_path_is_plain($path) && !in_array($path, $names, true) && cacti_sizeof($names) < 10) {
		$names[] = $path;
		$link    = $path;

		while (!is_link($link)) {
			if (dirname($link) === $link) {
				return $names;
			}

			$link = dirname($link);
		}

		$target = (string) readlink($link);

		if (preg_match('#^([A-Za-z]:[\\\\/]|/)#', $target) !== 1) {
			$target = realpath(dirname($link)) . '/' . $target;
		}

		// take out each "." and "name/.." pair, because the folders may be missing
		$target = (string) preg_replace('#/\.(?=/|$)#', '', $target);

		do {
			$target = (string) preg_replace('#/(?!\.\./)[^/]+/\.\.(?=/|$)#', '', $target, 1, $pairs);
		} while ($pairs > 0);

		$path   = rtrim($target, '/') . substr($path, strlen($link));
	}

	return $names;
}

/**
 * Tell whether a file belongs to a listed folder that cannot be reached now, such as a disk that is
 * not mounted or a folder this user may not enter.  The file may not be written, but its path and
 * its samples must be kept.
 *
 * @param string $path The expanded RRDfile path
 *
 * @return bool True when the path, or a link it goes through, leads into such a folder
 */
function data_source_path_in_unavailable_folder(string $path) : bool {
	if (read_config_option('storage_location') > 0) {
		return false;
	}

	foreach (rrd_listed_folders() as $listed) {
		if (realpath($listed) !== false) {
			continue;
		}

		foreach (data_source_path_link_names($listed) as $folder) {
			// a name that does resolve is not the folder that is away
			if (realpath($folder) !== false) {
				continue;
			}

			foreach (data_source_path_link_names($path) as $name) {
				if (str_starts_with($name, $folder . '/')) {
					return true;
				}
			}
		}
	}

	return false;
}

/**
 * Tell whether an expanded RRDfile path may be used: it is in the RRA folder, or in a folder an
 * administrator listed.
 *
 * @param string $path The expanded RRDfile path
 *
 * @return bool True when the path may be used
 */
function data_source_path_is_allowed(string $path) : bool {
	return data_source_path_within_rra($path) || data_source_path_in_additional_folder($path);
}

/**
 * stri_replace - A case insensitive string replace
 *
 * @param string $find    Needle
 * @param string $replace Replace needle with this
 * @param string $string  Haystack
 *
 * @return string The original string with '$find' replaced by '$replace'
 */
function stri_replace(string $find, string $replace, string $string) : string {
	if ($find === '') {
		return $string;
	}

	$parts = explode(cacti_strtolower($find), cacti_strtolower($string)); // @phpstan-ignore argument.type (guard above ensures $find is non-empty)

	$pos = 0;

	$findLength = strlen($find);

	foreach ($parts as $key => $part) {
		$partLength = strlen($part);

		$parts[$key] = substr($string, $pos, $partLength);
		$pos += $partLength + $findLength;
	}

	return (implode($replace, $parts));
}

/**
 * Parses a string using a regular expression designed to remove
 * new lines and the spaces around them
 *
 * @param mixed $string The string to modify/clean
 *
 * @return mixed The modified string
 */
function clean_up_lines(mixed $string) : mixed {
	if ($string !== null && is_string($string)) {
		$string = preg_replace('/\s*[\r\n]+\s*/', ' ', $string) ?? $string;
	}

	return $string;
}

/**
 * Parses a string using a series of regular expressions designed to
 * eliminate "bad" characters
 *
 * @param mixed $string The string to modify/clean
 *
 * @return mixed The modified string
 */
function clean_up_name(mixed $string) : mixed {
	if ($string !== null && is_string($string)) {
		$string = preg_replace('/[\s\.]+/', '_', $string) ?? $string;
		$string = preg_replace('/[^a-zA-Z0-9_]+/', '', $string) ?? $string;
		$string = preg_replace('/_{2,}/', '_', $string) ?? $string;
	}

	return $string;
}

/**
 * Parses a string using a series of regular expressions designed to
 * eliminate "bad" characters
 *
 * @param mixed $string The string to modify/clean
 *
 * @return mixed The modified string
 */
function clean_up_file_name(mixed $string) : mixed {
	if ($string !== null && is_string($string)) {
		$string = preg_replace('/[\s\.]+/', '_', $string) ?? $string;
		$string = preg_replace('/[^a-zA-Z0-9_-]+/', '', $string) ?? $string;
		$string = preg_replace('/_{2,}/', '_', $string) ?? $string;
	}

	return $string;
}

/**
 * Parses a string and makes sure it contains the correct directory
 * separators based on the current operating system
 *
 * @param mixed $path The path to modify
 *
 * @return mixed The modified path
 */
function clean_up_path(mixed $path) : mixed {
	if ($path != '') {
		if (CACTI_SERVER_OS == 'win32') {
			$path = str_replace('/', '\\', $path);
		} elseif (CACTI_SERVER_OS == 'unix' || read_config_option('using_cygwin') == 'on' || intval(read_config_option('storage_location')) > 0) { // @phpstan-ignore-line
			$path = str_replace('\\', '/', $path);
		}
	}

	return $path;
}

/**
 * Returns the title of a data source without using the title cache
 *
 * @param int $local_data_id The ID of the data source to get a title for
 *
 * @return string The data source title
 */
function get_data_source_title(int $local_data_id) : string {
	$data = db_fetch_row_prepared('SELECT
		dl.host_id, dl.snmp_query_id, dl.snmp_index, dl.data_template_id,
		dtd.name, dtd.id as template_id
		FROM data_local AS dl
		LEFT JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		WHERE dl.id = ?',
		[$local_data_id]);

	$title = 'Missing Datasource ' . $local_data_id;

	if (cacti_sizeof($data)) {
		// The LEFT JOIN finds no data_template_data row for some data sources, leaving the name NULL;
		// a data source without a name keeps the Missing Datasource title
		$data['name'] = (string) $data['name'];

		if (str_contains($data['name'], '|') && $data['host_id'] > 0) {
			$data['name'] = substitute_data_input_data(strip_credential_variables($data['name']), [], $local_data_id);
			$title        = expand_title($data['host_id'], $data['snmp_query_id'], $data['snmp_index'], $data['name']);
		} elseif ($data['name'] !== '') {
			$title = $data['name'];
		}

		// Is the data source linked to a template?  If so, make sure we have a template on the
		// LEFT JOIN since it may not find one.  Also, we can't check that they are the same ID
		// ID yet because there are two, one with a 0 local_data_id (base template) and one with
		// this source's id (instance of template).
		if ($data['data_template_id'] && !$data['template_id']) {
			$title .= ' (Bad template "' . $data['data_template_id'] . '")';
		}
	}

	return $title;
}

/**
 * Returns a cached array of titles.  Note that this
 * includes all titles found durng previous calls to
 * this function in addition to those passed
 */
function get_data_source_titles(array $local_data_ids) : array {
	static $title_cache = null;

	$local_data_ids = cacti_unique_ids($local_data_ids);

	$titles = [];

	foreach ($local_data_ids as $local_data_id) {
		if (!array_key_exists($local_data_id, $titles)) {
			if (!isset($title_cache[$local_data_id])) {
				$title_cache[$local_data_id] = get_data_source_title($local_data_id);
			}

			$titles[$local_data_id] = $title_cache[$local_data_id];
		}
	}

	return $titles;
}

/**
 * Gets the description of the device in cacti host table
 *
 * @param int $host_id the ID of the device to get a description for
 *
 * @return mixed the device name
 */
function get_device_name(int $host_id) : mixed {
	return db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', [$host_id]);
}

/**
 * Gets the hex color value from the cacti colors table
 *
 * @param int $color_id the ID of the cacti color
 *
 * @return mixed the hex color value
 *
 */
function get_color(int $color_id) : mixed {
	return db_fetch_cell_prepared('SELECT hex FROM colors WHERE id = ?', [$color_id]);
}

/**
 * get_graph_title_cache - returns the title of the graph using the title cache
 *
 * @param int $local_graph_id The ID of the graph to get the title for
 *
 * @return mixed the graph title
 */
function get_graph_title_cache(int $local_graph_id) : mixed {
	return db_fetch_cell_prepared('SELECT title_cache
		FROM graph_templates_graph
		WHERE local_graph_id = ?',
		[$local_graph_id]);
}

/**
 * Returns the title of a graph without using the title cache
 *
 * @param int $local_graph_id The ID of the graph to get a title for
 *
 * @return string The graph title
 */
function get_graph_title(int $local_graph_id) : string {
	$graph = db_fetch_row_prepared('SELECT gl.host_id, gl.snmp_query_id,
		gl.snmp_index, gtg.local_graph_id, gtg.t_title, gtg.title
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gtg.local_graph_id = gl.id
		WHERE gl.id = ?',
		[$local_graph_id]);

	if (cacti_sizeof($graph)) {
		if (str_contains($graph['title'], '|') && $graph['host_id'] > 0 && empty($graph['t_title'])) {
			$graph['title'] = substitute_data_input_data(strip_credential_variables($graph['title']), $graph, 0);

			return expand_title($graph['host_id'], $graph['snmp_query_id'], $graph['snmp_index'], $graph['title']);
		} else {
			return $graph['title'];
		}
	} else {
		return '';
	}
}

/**
 * get_guest_account - return the guest account as defined in the system
 * if there is one, else return 0.
 *
 * @return int The guest account if greater than 0
 */
function get_guest_account() : int {
	$user = db_fetch_cell_prepared("SELECT id
		FROM user_auth
		WHERE (username = ? OR id = ?)
		AND enabled = 'on'",
		[read_config_option('guest_user'), read_config_option('guest_user')]);

	if (empty($user)) {
		return 0;
	} else {
		return $user;
	}
}

/**
 * get_template_account - return the template account given a user.
 * if a user is not given, provide the 'default' template account.
 * This function is hookable by third party plugins.
 *
 * @param mixed $user Either the username or user_id of the user
 *
 * @return int The template account if one exist for the user
 */
function get_template_account(mixed $user = '') : int {
	if ($user == '') {
		// no username or user_id passed, use default functionality
		$user = db_fetch_cell_prepared('SELECT id
			FROM user_auth
			WHERE username = ? OR id = ?',
			[read_config_option('user_template'), read_config_option('user_template')]);

		if (empty($user)) {
			return 0;
		} else {
			return $user;
		}
	} else {
		$template = api_plugin_hook_function('get_template_account', $user);

		if ($template == $user) {
			// no plugin present, use default functionality
			$user = db_fetch_cell_prepared('SELECT id
				FROM user_auth
				WHERE username = ? OR id = ?',
				[read_config_option('user_template'), read_config_option('user_template')]);

			if (empty($user)) {
				return 0;
			} else {
				return $user;
			}
		} elseif ($template > 0) {
			// plugin present and returned account
			return $template;
		} else {
			// plugin present and returned no account
			return 0;
		}
	}
}

/**
 * get_username - returns the username for the selected user
 *
 * @param mixed $user_id The ID of the user
 *
 * @return mixed The username
 */
function get_username(mixed $user_id = 0) : mixed {
	if ($user_id == 0) {
		$user_id = $_SESSION[SESS_USER_ID];
	}

	return db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id = ?', [$user_id]);
}

/**
 * get_execution_user - returns the username of the running process
 *
 * @return string The username
 */
function get_execution_user() : string {
	if (function_exists('posix_getpwuid')) {
		$user_info = posix_getpwuid(posix_geteuid());

		if ($user_info !== false) {
			return $user_info['name'];
		}
	}

	return exec('whoami') ?: '';
}

/**
 * generate_data_source_path - creates a new data source path from scratch using the first data source
 * item name and updates the database with the new value
 *
 * @param int $local_data_id The ID of the data source to generate a new path for
 *
 * @return mixed the new generated path
 */
function generate_data_source_path($local_data_id) {
	static $extended_paths = false;
	static $pattern        = false;

	$new_path = '';

	if ($extended_paths === false) {
		$extended_paths = read_config_option('extended_paths');
	}

	if ($pattern === false) {
		$pattern = read_config_option('extended_paths_type');
	}

	// try any prepend the name with the host description
	$data = db_fetch_row_prepared('SELECT dl.host_id, h.description, dl.snmp_query_id
		FROM host AS h
		INNER JOIN data_local AS dl
		ON dl.host_id = h.id
		AND dl.id = ?',
		[$local_data_id]);

	if (cacti_sizeof($data)) {
		$host_name     = $data['description'];
		$host_id       = $data['host_id'];
		$data_query_id = $data['snmp_query_id'];
	} else {
		$host_name     = 'undefinedhost';
		$host_id       = 0;
		$data_query_id = 0;
	}

	// put it all together using the local_data_id at the end
	if ($extended_paths == 'on') {
		$maxdirs = intval(read_config_option('extended_paths_hashes'));

		if ($maxdirs <= 0) {
			$maxdirs = 100;
		}

		$hash_id = $host_id % $maxdirs;

		if ($pattern == 'device' || $pattern == '') {
			$new_path = "<path_rra>/$host_id/$local_data_id.rrd";
		} elseif ($pattern == 'device_dq') {
			$new_path = "<path_rra>/$host_id/$data_query_id/$local_data_id.rrd";
		} elseif ($pattern == 'hash_device') {
			$new_path = "<path_rra>/$hash_id/$host_id/$local_data_id.rrd";
		} elseif ($pattern == 'hash_device_dq') {
			$new_path = "<path_rra>/$hash_id/$host_id/$data_query_id/$local_data_id.rrd";
		} else {
			$new_path = "<path_rra>/$local_data_id.rrd";
		}
	} else {
		$host_part = cacti_strtolower(clean_up_file_name($host_name)) . '_';

		// then try and use the internal DS name to identify it
		$data_source_rrd_name = db_fetch_cell_prepared('SELECT data_source_name
			FROM data_template_rrd
			WHERE local_data_id = ?
			ORDER BY id
			LIMIT 1',
			[$local_data_id]
		);

		if (!empty($data_source_rrd_name)) {
			$ds_part = cacti_strtolower(clean_up_file_name($data_source_rrd_name));
		} else {
			$ds_part = 'ds';
		}

		$new_path = "<path_rra>/$host_part$ds_part" . '_' . "$local_data_id.rrd";
	}

	// update our changes to the db
	db_execute_prepared('UPDATE data_template_data SET data_source_path = ? WHERE local_data_id = ?', [$new_path, $local_data_id]);

	return $new_path;
}

/**
 * generate graph_best_cf - takes the requested consolidation function and maps against
 * the list of available consolidation functions for the consolidation functions and returns
 * the most appropriate.  Typically, this will be the requested value
 *
 * @param mixed $local_data_id This needs to be mixed to accommodate special types that are null
 * @param mixed $requested_cf  The requested CF in the Graph
 *
 * @return string The best cf to use
 */
function generate_graph_best_cf(mixed $local_data_id, mixed $requested_cf) : string {
	static $best_cf;

	// Accommodate a special graph type that does not have a local_graph_id
	if ($local_data_id === null) {
		return $requested_cf;
	}

	if (isset($best_cf[$local_data_id][$requested_cf])) {
		return $best_cf[$local_data_id][$requested_cf];
	}

	if ($local_data_id > 0) {
		$avail_cf_functions = get_rrd_cfs($local_data_id);

		foreach ($avail_cf_functions as $cf) {
			$best_cf[$local_data_id][$cf] = $cf;
		}

		if (!isset($best_cf[$local_data_id][$requested_cf])) {
			// The RRD does not hold the requested CF, take the first one it does hold
			$chosen_cf = cacti_sizeof($avail_cf_functions) ? reset($avail_cf_functions) : 1;

			$best_cf[$local_data_id][$requested_cf] = $chosen_cf;
		} else {
			$chosen_cf = $requested_cf;
		}
	} else {
		$chosen_cf = 1;
	}

	// if you can not figure it out return average
	return $chosen_cf;
}

/**
 * get_rrd_cfs - reads the RRDfile and gets the RRAs stored in it.
 *
 * @return array array of the CF functions
 */
function get_rrd_cfs(int $local_data_id) : array {
	global $consolidation_functions;
	static $rrd_cfs = [];

	if (array_key_exists($local_data_id, $rrd_cfs)) {
		return $rrd_cfs[$local_data_id];
	}

	$cfs = [];

	$rrdfile = get_data_source_path($local_data_id, true);

	if (rrdtool_file_exists($rrdfile)) {
		$output = rrdtool_execute('info ' . cacti_escapeshellarg($rrdfile), false, RRDTOOL_OUTPUT_STDOUT);
	} else {
		$output = '';
	}

	/* search for
	 * 		rra[0].cf = 'LAST'
	 * or similar
	 */
	if ($output != '') {
		$output = explode("\n", $output);

		if (cacti_sizeof($output)) {
			foreach ($output as $line) {
				if (substr_count($line, '.cf')) {
					$values = explode('=',$line);

					if (!in_array(trim($values[1], '" '), $cfs, true)) {
						$cfs[] = trim($values[1], '" ');
					}
				}
			}
		}
	}

	$new_cfs = [];

	if (cacti_sizeof($cfs)) {
		foreach ($cfs as $cf) {
			switch($cf) {
				case 'AVG':
				case 'AVERAGE':
					$new_cfs[1] = array_search('AVERAGE', $consolidation_functions, true);

					break;
				case 'MIN':
					$new_cfs[2] = array_search('MIN', $consolidation_functions, true);

					break;
				case 'MAX':
					$new_cfs[3] = array_search('MAX', $consolidation_functions, true);

					break;
				case 'LAST':
					$new_cfs[4] = array_search('LAST', $consolidation_functions, true);

					break;
			}
		}
	}

	$rrd_cfs[$local_data_id] = $new_cfs;

	return $new_cfs;
}

/**
 * generate_graph_def_name - takes a number and turns each digit into its letter-based
 * counterpart for RRDtool DEF names (ex 1 -> a, 2 -> b, etc)
 *
 * @param int $graph_item_id The ID to generate a letter-based representation of
 *
 * @return string A letter-based representation of the input argument
 */
function generate_graph_def_name(int $graph_item_id) : string {
	$lookup_table = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'];

	$result    = '';
	$strValGII = strval($graph_item_id);

	for ($i = 0; $i < strlen($strValGII); $i++) {
		$result .= $lookup_table[substr($strValGII, $i, 1)];
	}

	if (preg_match('/^(cf|cdef|def)$/', $result)) {
		return 'zz' . $result;
	} else {
		return $result;
	}
}

/**
 * generate_data_input_field_sequences - re-numbers the sequences of each field associated
 * with a particular data input method based on its position within the input string
 *
 * @param string $string        The input string that contains the field variables in a certain order
 * @param int    $data_input_id The ID of the data input method
 */
function generate_data_input_field_sequences(string $string, int $data_input_id) : void {
	global $registered_cacti_names;

	if (preg_match_all('/<([_a-zA-Z0-9]+)>/', $string, $matches)) {
		$j = 0;

		for ($i = 0; ($i < cacti_count($matches[1])); $i++) {
			if (in_array($matches[1][$i], $registered_cacti_names, true) === false) {
				$j++;

				db_execute_prepared("UPDATE data_input_fields
					SET sequence = ?
					WHERE data_input_id = ?
					AND input_output IN ('in')
					AND data_name = ?",
					[$j, $data_input_id, $matches[1][$i]]);
			}
		}

		update_replication_crc(0, 'poller_replicate_data_input_fields_crc');
	}
}

/**
 * move_graph_group - takes a graph group (parent+children) and swaps it with another graph
 * group
 *
 * @param int    $graph_template_item_id The ID of the (parent) graph item that was clicked
 * @param array  $graph_group_array      Contains the graph group to be moved
 * @param int    $target_id              The ID of the (parent) graph item of the target group
 * @param string $direction              ('next' or 'previous') whether the graph group is to be swapped with
 *                                       group above or below the current group
 */
function move_graph_group(int $graph_template_item_id, array $graph_group_array, int $target_id, string $direction) : void {
	$graph_item = db_fetch_row_prepared('SELECT local_graph_id, graph_template_id
		FROM graph_templates_item
		WHERE id = ?',
		[$graph_template_item_id]);

	if (!is_array($graph_item)) {
		return;
	}

	if (empty($graph_item['local_graph_id'])) {
		$sql_where = 'graph_template_id = ' . $graph_item['graph_template_id'] . ' AND local_graph_id = 0';
	} else {
		$sql_where = 'local_graph_id = ' . $graph_item['local_graph_id'];
	}

	// get a list of parent+children of our target group
	$target_graph_group_array = get_graph_group($target_id);

	// if this "parent" item has no children, then treat it like a regular gprint
	if (cacti_sizeof($target_graph_group_array) == 0) {
		if ($direction === 'next') {
			move_item_down('graph_templates_item', $graph_template_item_id, $sql_where);
		} elseif ($direction === 'previous') {
			move_item_up('graph_templates_item', $graph_template_item_id, $sql_where);
		}

		return;
	}

	// start the sequence at '1'
	$sequence_counter = 1;
	$group_array2     = [];
	$group_array1     = [];

	$graph_items = db_fetch_assoc_prepared("SELECT id, sequence
		FROM graph_templates_item
		WHERE $sql_where
		ORDER BY sequence");

	if (cacti_sizeof($graph_items)) {
		foreach ($graph_items as $item) {
			// check to see if we are at the "target" spot in the loop; if we are, update the sequences and move on
			if ($target_id == $item['id']) {
				if ($direction === 'next') {
					$group_array1 = $target_graph_group_array;
					$group_array2 = $graph_group_array;
				} elseif ($direction === 'previous') {
					$group_array1 = $graph_group_array;
					$group_array2 = $target_graph_group_array;
				}

				foreach ($group_array1 as $graph_template_item_id) {
					db_execute_prepared('UPDATE graph_templates_item
						SET sequence = ?
						WHERE id = ?',
						[$sequence_counter, $graph_template_item_id]);

					// propagate to ALL graphs using this template
					if (empty($graph_item['local_graph_id'])) {
						db_execute_prepared('UPDATE graph_templates_item
							SET sequence = ?
							WHERE local_graph_template_item_id = ?',
							[$sequence_counter, $graph_template_item_id]);
					}

					$sequence_counter++;
				}

				foreach ($group_array2 as $graph_template_item_id) {
					db_execute_prepared('UPDATE graph_templates_item
						SET sequence = ?
						WHERE id = ?',
						[$sequence_counter, $graph_template_item_id]);

					// propagate to ALL graphs using this template
					if (empty($graph_item['local_graph_id'])) {
						db_execute_prepared('UPDATE graph_templates_item
							SET sequence = ?
							WHERE local_graph_template_item_id = ?',
							[$sequence_counter, $graph_template_item_id]);
					}

					$sequence_counter++;
				}
			}

			// make sure to "ignore" the items that we handled above
			if ((!isset($graph_group_array[$item['id']])) && (!isset($target_graph_group_array[$item['id']]))) {
				db_execute_prepared('UPDATE graph_templates_item
					SET sequence = ?
					WHERE id = ?',
					[$sequence_counter, $item['id']]);

				$sequence_counter++;
			}
		}
	}
}

/**
 * get_graph_group - returns an array containing each item in the graph group given a single
 * graph item in that group
 *
 * @param int $graph_template_item_id The ID of the graph item to return the group of
 *
 * @return array An array containing each item in the graph group
 */
function get_graph_group(int $graph_template_item_id) : array {
	global $graph_item_types;

	$graph_item = db_fetch_row_prepared('SELECT graph_type_id, sequence, local_graph_id, graph_template_id
		FROM graph_templates_item
		WHERE id = ?',
		[$graph_template_item_id]);

	if (!is_array($graph_item)) {
		return [];
	}

	$params[] = $graph_item['sequence'];

	if (empty($graph_item['local_graph_id'])) {
		$params[]  = $graph_item['graph_template_id'];
		$sql_where = 'graph_template_id = ? AND local_graph_id = 0';
	} else {
		$params[]  = $graph_item['local_graph_id'];
		$sql_where = 'local_graph_id = ?';
	}

	// parents are LINE%, AREA%, and STACK%. If not return
	if (!preg_match('/(LINE|AREA|STACK)/', $graph_item_types[$graph_item['graph_type_id']])) {
		return [];
	}

	$graph_item_children_array = [];

	// put the parent item in the array as well
	$graph_item_children_array[$graph_template_item_id] = $graph_template_item_id;

	$graph_items = db_fetch_assoc_prepared("SELECT id, graph_type_id, text_format, hard_return
		FROM graph_templates_item
		WHERE sequence > ?
		AND $sql_where
		ORDER BY sequence",
		$params);

	$is_hard = false;

	if (cacti_sizeof($graph_items)) {
		foreach ($graph_items as $item) {
			if ($is_hard) {
				return $graph_item_children_array;
			}

			if (str_contains($graph_item_types[$item['graph_type_id']], 'GPRINT')) {
				// a child must be a GPRINT
				$graph_item_children_array[$item['id']] = $item['id'];

				if ($item['hard_return'] == 'on') {
					$is_hard = true;
				}
			} elseif (str_contains($graph_item_types[$item['graph_type_id']], 'COMMENT')) {
				if (preg_match_all('/\|([0-9]{1,2}):(bits|bytes):(\d):(current|total|max|total_peak|all_max_current|all_max_peak|aggregate_max|aggregate_sum|aggregate_current|aggregate):(\d)?\|/', $item['text_format'], $matches, PREG_SET_ORDER)) {
					$graph_item_children_array[$item['id']] = $item['id'];
				} elseif (preg_match_all('/\|sum:(\d|auto):(current|total|atomic):(\d):(\d+|auto)\|/', $item['text_format'], $matches, PREG_SET_ORDER)) {
					$graph_item_children_array[$item['id']] = $item['id'];
				} else {
					// if not a GPRINT or special COMMENT then get out
					return $graph_item_children_array;
				}
			} else {
				// if not a GPRINT or special COMMENT then get out
				return $graph_item_children_array;
			}
		}
	}

	return $graph_item_children_array;
}

/**
 * get_graph_parent - returns the ID of the next or previous parent graph item id
 *
 * @param int    $graph_template_item_id The ID of the current graph item
 * @param string $direction              ('next' or 'previous') whether to find the next or previous parent
 *
 * @return int The ID of the next or previous parent graph item id
 */
function get_graph_parent(int $graph_template_item_id, string $direction) : int {
	$graph_item = db_fetch_row_prepared('SELECT sequence, local_graph_id, graph_template_id
		FROM graph_templates_item
		WHERE id = ?',
		[$graph_template_item_id]);

	if (!is_array($graph_item)) {
		return 0;
	}

	if (empty($graph_item['local_graph_id'])) {
		$sql_where  = 'graph_template_id = ? AND local_graph_id = 0';
		$sql_params = [$graph_item['graph_template_id']];
	} else {
		$sql_where  = 'local_graph_id = ?';
		$sql_params = [$graph_item['local_graph_id']];
	}

	$sql_operator = '';
	$sql_order    = '';

	if ($direction === 'next') {
		$sql_operator = '>';
		$sql_order    = 'ASC';
	} elseif ($direction === 'previous') {
		$sql_operator = '<';
		$sql_order    = 'DESC';
	}

	if ($sql_operator !== '') {
		$next_parent_id = db_fetch_cell_prepared("SELECT id
			FROM graph_templates_item
			WHERE sequence $sql_operator ?
			AND graph_type_id IN (4, 5, 6, 7, 8, 20)
			AND $sql_where
			ORDER BY sequence $sql_order
			LIMIT 1", array_merge([$graph_item['sequence']], $sql_params));
	} else {
		$next_parent_id = 0;
	}

	if (empty($next_parent_id)) {
		return 0;
	} else {
		return $next_parent_id;
	}
}

/**
 * build_where_from_array - builds a SQL WHERE clause fragment from an associative array
 *
 * @param array $filters An associative array of field => value
 * @param array $params  A reference to the params array for prepared statements
 *
 * @return string The SQL WHERE fragment, which matches no row when a field name is not valid
 */
function build_where_from_array(array $filters, array &$params) : string {
	$where = [];

	foreach ($filters as $field => $value) {
		if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $field)) {
			cacti_log('ERROR: Invalid field name in build_where_from_array: ' . $field, false, 'SECURITY');

			// without this filter the query would match more rows than the caller asked for
			return '0 = 1';
		}

		$where[] = "`$field` = ?";
	}

	array_push($params, ...array_values($filters));

	return implode(' AND ', $where);
}

/**
 * Check the table and column names of an item order query, which cannot be bound.
 *
 * @param string $table_name The table name
 * @param string $field      The column name
 *
 * @return bool True when both are plain identifiers
 */
function _item_order_names_are_safe(string $table_name, string $field) : bool {
	if (db_is_safe_identifier($table_name) && db_is_safe_identifier($field)) {
		return true;
	}

	cacti_log("ERROR: Invalid table or column name in an item order query: '$table_name', '$field'", false, 'SECURITY');

	return false;
}

/**
 * get_item - finds the neighbour of an item in its group
 *
 * @param string       $tblname   The table that contains the item
 * @param string       $field     The column that orders the items
 * @param int          $startid   The id of the item
 * @param string|array $lmt_query The columns and values that define the group.  A string is used as
 *                                an SQL "where" clause without any checks, so pass an array.
 * @param string       $direction Either 'next' or 'previous'
 *
 * @return int The id of the neighbour, or $startid when there is none or a name is not valid
 */
function get_item(string $tblname, string $field, int $startid, string|array $lmt_query, string $direction) : int {
	$sql_operator = '';
	$sql_order    = '';
	$new_item_id  = 0;
	$params       = [];

	if (!_item_order_names_are_safe($tblname, $field)) {
		return $startid;
	}

	if ($direction === 'next') {
		$sql_operator = '>';
		$sql_order    = 'ASC';
	} elseif ($direction === 'previous') {
		$sql_operator = '<';
		$sql_order    = 'DESC';
	}

	$current_sequence = db_fetch_cell_prepared("SELECT $field
		FROM $tblname
		WHERE id = ?",
		[$startid]);

	if ($sql_operator !== '') {
		$where_clause = '';

		if (is_array($lmt_query)) {
			$where_clause = build_where_from_array($lmt_query, $params);
		} else {
			$where_clause = $lmt_query;
		}

		$sql_query = "SELECT id FROM $tblname WHERE $field $sql_operator ? " . ($where_clause != '' ? " AND $where_clause" : '') . " ORDER BY $field $sql_order LIMIT 1";
		array_unshift($params, $current_sequence);

		$new_item_id = db_fetch_cell_prepared($sql_query, $params);
	}

	if (empty($new_item_id)) {
		return $startid;
	} else {
		return $new_item_id;
	}
}

/**
 * get_sequence - returns the next available sequence id
 *
 * @param mixed        $id          The current id
 * @param string       $field       The field name that contains the target id
 * @param string       $table_name  The table name that contains the target id
 * @param string|array $group_query The columns and values that define the group.  A string is used
 *                                  as an SQL "where" clause without any checks, so pass an array.
 *
 * @return int The next available sequence id, 0 when a table or column name is not valid, or 1
 *             when the group has no items or cannot be applied
 */
function get_sequence(mixed $id, string $field, string $table_name, string|array $group_query) : int {
	if (!_item_order_names_are_safe($table_name, $field)) {
		return 0;
	}

	if (empty($id)) {
		$params = [];

		if (is_array($group_query)) {
			$where_clause = build_where_from_array($group_query, $params);
		} else {
			$where_clause = $group_query;
		}

		$data = db_fetch_row_prepared("SELECT max($field)+1 AS seq
			FROM $table_name
			WHERE $where_clause", $params);

		if (!is_array($data) || $data['seq'] == '') {
			return 1;
		} else {
			return $data['seq'];
		}
	} else {
		$data = db_fetch_row_prepared("SELECT $field
			FROM $table_name
			WHERE id = ?",
			[$id]);

		return is_array($data) ? ($data[$field] ?? 0) : 0;
	}
}

/**
 * _move_item_swap_sequence - swaps the sequence values of two rows
 *
 * Internal helper shared by move_item_down() and move_item_up().  Both ids are the
 * same when the item has no neighbour or get_item() refused the table name, and
 * then no query is sent.
 *
 * @param string $table_name The table name that contains both ids
 * @param int    $current_id The id of the item being moved
 * @param int    $other_id   The id of the item it trades places with
 */
function _move_item_swap_sequence(string $table_name, int $current_id, int $other_id) : void {
	if ($current_id === $other_id) {
		return;
	}

	$sequence = db_fetch_cell_prepared("SELECT sequence
		FROM $table_name
		WHERE id = ?",
		[$current_id]);

	$sequence_other = db_fetch_cell_prepared("SELECT sequence
		FROM $table_name
		WHERE id = ?",
		[$other_id]);

	db_execute_prepared("UPDATE $table_name
		SET sequence = ?
		WHERE id = ?",
		[$sequence_other, $current_id]);

	db_execute_prepared("UPDATE $table_name
		SET sequence = ?
		WHERE id = ?",
		[$sequence, $other_id]);
}

/**
 * item_belongs_to_parent - checks that a row belongs to the parent that a request
 * names, and tells the user when it does not.  A stale page can name a row that was
 * deleted or that another parent owns.
 *
 * @param string                   $table_name The table that contains the row
 * @param int                      $item_id    The id of the row
 * @param array<string,int|string> $parent     The parent columns and their values
 * @param string                   $message    The translated message for the user
 *
 * @return bool True when the row belongs to the parent
 */
function item_belongs_to_parent(string $table_name, int $item_id, array $parent, string $message) : bool {
	$params = [];
	$where  = build_where_from_array($parent, $params);

	if (_item_order_names_are_safe($table_name, 'id') && db_fetch_cell_prepared("SELECT COUNT(*) FROM $table_name WHERE $where AND id = ?", [...array_values($params), $item_id]) > 0) {
		return true;
	}

	raise_message('item_parent_mismatch', $message, MESSAGE_LEVEL_ERROR);

	return false;
}

/**
 * move_item_down - moves an item down by swapping it with the item below it
 *
 * @param string $table_name  The table name that contains the target id
 * @param int    $current_id  The current id
 * @param string $group_query An SQL "where" clause to limit the query
 */
function move_item_down(string $table_name, int $current_id, string|array $group_query = '') : void {
	$next_item = get_item($table_name, 'sequence', $current_id, $group_query, 'next');

	_move_item_swap_sequence($table_name, $current_id, $next_item);
}

/**
 * move_item_up - moves an item down by swapping it with the item above it
 *
 * @param string $table_name  The table name that contains the target id
 * @param int    $current_id  The current id
 * @param string $group_query An SQL "where" clause to limit the query
 */
function move_item_up(string $table_name, int $current_id, string|array $group_query = '') : void {
	$last_item = get_item($table_name, 'sequence', $current_id, $group_query, 'previous');

	_move_item_swap_sequence($table_name, $current_id, $last_item);
}

/**
 * Read one answer from an RRDtool process that takes its commands from a pipe.
 *
 * Each answer ends with a status line: 'OK u:...', or a bare 'OK' from an RRDtool
 * built without getrusage(), or 'ERROR:'.  Output such as 'ds[LOOKUPS].index' also
 * contains 'OK', so only a complete line may end the read.  Stopping early leaves
 * the rest of the answer for the next command to read.
 *
 * @param resource $pipe        The non-blocking output pipe of RRDtool.  It is closed when
 *                              RRDtool does not answer, because a late answer would be
 *                              read by the next command.
 * @param int      $timeout     The number of seconds to wait for more output.
 * @param string   $consequence The sentence added to the log message when the read fails.
 * @param string   $environ     The log environment of the caller.
 *
 * @return null|string The complete answer, or null if the read failed or timed out.
 */
function cacti_rrdtool_read_answer(mixed $pipe, int $timeout, string $consequence, string $environ) : ?string {
	$stdout   = '';
	$line     = '';
	$deadline = microtime(true) + $timeout;

	while (!feof($pipe)) {
		$wait = $deadline - microtime(true);

		if ($wait <= 0) {
			cacti_log(sprintf('ERROR: RRDtool did not respond within %d seconds, stopping it.  %s', $timeout, $consequence), false, $environ);

			fclose($pipe);

			return null;
		}

		// the pipe is non-blocking, so sleep until RRDtool writes
		$read   = [$pipe];
		$write  = null;
		$except = null;
		$ready  = stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1) * 1000000));

		if ($ready === false) {
			break;
		}

		if ($ready === 0) {
			continue;
		}

		$chunk = fgets($pipe, 4096);

		if ($chunk === false || $chunk === '') {
			continue;
		}

		$deadline = microtime(true) + $timeout;
		$stdout .= $chunk;
		$line .= $chunk;

		if (!str_ends_with($line, "\n")) {
			continue;
		}

		if (rtrim($line, "\r\n") === 'OK' || str_starts_with($line, 'OK u:') || str_starts_with($line, 'ERROR:')) {
			return $stdout;
		}

		$line = '';
	}

	cacti_log('ERROR: Could not read a complete RRDtool status line.  ' . $consequence, false, $environ);
	fclose($pipe);

	return null;
}

/**
 * exec_into_array - executes a command and puts each line of its output into
 * an array
 *
 * @param string $command_line The command to execute
 * @param int    $return_code  Receives the command exit code so callers can branch on failure
 *
 * @return array An array containing the command output
 */
function exec_into_array(string $command_line, int &$return_code = 0) : array {
	$out = [];

	exec($command_line, $out, $return_code);

	return $out;
}

/**
 * get_web_browser - determines the current web browser in use by the client
 *
 * @return string ('ie' or 'moz' or 'other')
 */
function get_web_browser() : string {
	if (!empty($_SERVER['HTTP_USER_AGENT'])) {
		if (stristr($_SERVER['HTTP_USER_AGENT'], 'Mozilla') && (!(stristr($_SERVER['HTTP_USER_AGENT'], 'compatible')))) {
			return 'moz';
		}

		if (stristr($_SERVER['HTTP_USER_AGENT'], 'MSIE')) {
			return 'ie';
		} else {
			return 'other';
		}
	} else {
		return 'other';
	}
}

/**
 * draw_login_status - provides a consistent login status page for all pages that use it
 */
function draw_login_status(bool $using_guest_account = false) : void {
	$guest_account = get_guest_account();
	$auth_method   = read_config_option('auth_method');

	if (isset($_SESSION[SESS_USER_ID]) && $_SESSION[SESS_USER_ID] === $guest_account) {
		api_plugin_hook('nav_login_before');

		print __('Logged in as') . " <span id='user' class='user usermenuup'>" . __('guest') . "</span></div><div><ul class='menuoptions' style='display:none;'>" . ($auth_method != AUTH_METHOD_BASIC ? "<li><a href='" . CACTI_PATH_URL . "index.php?login=true'>" . __('Login as Regular User') . '</a></li>' : "<li><a href='#'>" . __('Logged in a Guest') . '</a></li>');

		print "<li class='menuHr'><hr class='menu'></li>";
		print "<li id='userCommunity'><a href='https://forums.cacti.net' target='_blank' rel='noopener'>" . __('User Community') . '</a></li>';
		print "<li id='userDocumentation'><a href='https://github.com/Cacti/documentation/blob/develop/README.md' target='_blank' rel='noopener'>" . __('Documentation') . '</a></li>';

		// Web Basic identities without an account are signed in as the guest account
		if ($auth_method == AUTH_METHOD_BASIC && auth_basic_logout_url() != '') {
			print "<li class='menuHr'><hr class='menu'></li>";
			print "<li><a href='" . htmle(CACTI_PATH_URL . 'logout.php?action=logout&' . CactiCsrfGuard::INPUT_NAME . '=' . rawurlencode(csrf_guard()->token())) . "'>" . __('Logout') . '</a></li>';
		}

		print '</ul>';

		api_plugin_hook('nav_login_after');
	} elseif (isset($_SESSION[SESS_USER_ID]) && $using_guest_account === false) {
		$user = db_fetch_row_prepared('SELECT username, password_change, realm
			FROM user_auth
			WHERE id = ?',
			[$_SESSION[SESS_USER_ID]]);

		if (!is_array($user)) {
			return;
		}

		api_plugin_hook('nav_login_before');

		print __('Logged in as') . " <span id='user' class='user usermenuup'>" . htmle($user['username']) .
			"</span></div><div><ul class='menuoptions' style='display:none;'>";

		print "<li><a href='#' class='loggedInAs' style='display:none;'>" . __esc('Logged in as %s', $user['username']) . "</a></li><hr class='menu'>";

		print(is_realm_allowed(20) ? "<li><a href='" . htmle(CACTI_PATH_URL . 'auth_profile.php?action=edit') . "'>" . __('Edit Profile') . '</a></li>' : '');
		print($user['password_change'] == 'on' && $user['realm'] == 0 ? "<li><a href='" . htmle(CACTI_PATH_URL . 'auth_changepassword.php') . "'>" . __('Change Password') . '</a></li>' : '');
		print((is_realm_allowed(20) || ($user['password_change'] == 'on' && $user['realm'] == 0)) ? "<li class='menuHr'><hr class='menu'></li>" : '');

		if (is_realm_allowed(28)) {
			print "<li id='userCommunity'><a href='https://forums.cacti.net' target='_blank' rel='noopener'>" . __('User Community') . '</a></li>';
			print "<li id='userDocumentation'><a href='https://github.com/Cacti/documentation/blob/develop/README.md' target='_blank' rel='noopener'>" . __('Documentation') . '</a></li>';
			print "<li class='menuHr'><hr class='menu'></li>";
		}

		if ($auth_method == AUTH_METHOD_BASIC) {
			// Web Basic Single Logout also ends the identity provider session, so the link carries a request token
			$logout_url = (auth_basic_logout_url() != '' ? CACTI_PATH_URL . 'logout.php?action=logout&' . CactiCsrfGuard::INPUT_NAME . '=' . rawurlencode(csrf_guard()->token()) : '');
		} else {
			$logout_url = CACTI_PATH_URL . 'logout.php';
		}

		print($logout_url != '' ? "<li><a href='" . htmle($logout_url) . "'>" . __('Logout') . '</a></li>' : '');
		print '</ul>';

		api_plugin_hook('nav_login_after');
	}
}

/**
 * Reads the tree or the tree branch that a "node" value of the tree view selects, for example
 * 'tree_anchor-1' or 'tbranch-5-site-2'. Every page reads the value here, so they agree on the
 * id.
 *
 * @param mixed $node The node value.
 *
 * @return array{tree_id: int, leaf_id: int} Both 0 when the value selects nothing. A branch value
 *                                           sets only the leaf_id.
 */
function parse_tree_node(mixed $node) : array {
	$ids = ['tree_id' => 0, 'leaf_id' => 0];

	if (is_string($node) && preg_match('/^(tree_anchor|tbranch)-([0-9]+)(?:[-_].*)?\z/s', $node, $matches)) {
		$ids[$matches[1] === 'tbranch' ? 'leaf_id' : 'tree_id'] = (int) $matches[2];
	}

	return $ids;
}

/**
 * Request filter for the "node" value of the tree view.
 *
 * @param mixed $node The node value.
 *
 * @return string The value, or an empty string when it selects no tree or branch.
 */
function validate_tree_node(mixed $node) : string {
	$ids = parse_tree_node($node);

	return $ids['tree_id'] > 0 || $ids['leaf_id'] > 0 ? $node : '';
}

/**
 * draw_navigation_text - determines the top header navigation text for the current page and displays it to
 *
 * @param string $type Either 'url' or 'title'
 *
 * @return string Either the navigation text or title
 */
function draw_navigation_text(string $type = 'url') : string {
	global $navigation;

	$navigation      = api_plugin_hook_function('draw_navigation_text', $navigation);
	$current_page    = get_current_page();

	if (!ierv('action')) {
		gfrv('action', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([-a-zA-Z0-9_\s]+)$/']]);
	}

	$current_action = (isrv('action') ? grv('action') : '');

	// find the current page in the big array
	if (isset($navigation[$current_page . ':' . $current_action])) {
		$current_array = $navigation[$current_page . ':' . $current_action];
	} else {
		// If it's not set in the array, then default to a generic title
		$current_array = [
			'mapping' => 'index.php:',
			'title'   => ucwords(str_replace('_', ' ', basename(get_current_page(), '.php'))),
			'level'   => 0
		];
	}

	// Extract the full breadcrumb path from the current_array
	if (isset($current_array['mapping'])) {
		$current_mappings = explode(',', $current_array['mapping']);
	} else {
		$current_mappings = [];
	}

	$current_nav = "<ul id='breadcrumbs'>";
	$title       = '';
	$nav_count   = 0;
	$i           = 0;

	// resolve all mappings to build the navigation string
	// this process is more simple than you might think
	// we don't care about history as the breadcrumb is
	// always based upon it's parent.
	foreach ($current_mappings as $i => $breadcrumb) {
		$url = '';

		if (empty($breadcrumb)) {
			continue;
		}

		if ($i == 0) {
			// Always use the default for level == 0
			$url = $navigation[basename($breadcrumb)]['url'];

			if (basename($url) == 'graph_view.php') {
				continue;
			}
		} elseif (isset($current_array['url']) && $current_array['url'] != '') {
			// Where the user specified a non-blank URL
			$url = $current_array['url'];
		} else {
			// No 'url' was specified, so parse the breadcrumb path and use it
			$parts = explode(':', $breadcrumb);
			$url   = $parts[0] . (isset($parts[1]) && $parts[1] != '' ? '?action=' . $parts[1] : '');
		}

		// Construct the list item and anchor from the 'url' if there was one.  There should always
		// be one.
		$current_nav .= "<li><a id='nav_$i' href='" . (empty($url) ? '#' : htmle($url)) . "'>";
		$current_nav .= htmle(resolve_navigation_variables($navigation[basename($breadcrumb)]['title']));
		$current_nav .= '</a></li>';
		$title .= htmle(resolve_navigation_variables($navigation[basename($breadcrumb)]['title'])) . ' > ';

		$nav_count++;
	}

	// Add a title for the current level
	if ($nav_count) {
		$i++;

		// We've already appended the full path, not the end bit
		if (isset($current_array['title'])) {
			$current_nav .= "<li><a id='nav_$i' href='#'>" . htmle(resolve_navigation_variables($current_array['title'])) . '</a></li>';
		}
	} else {
		$i++;

		// No breadcrumb was found for the current path, make one up
		$current_array = $navigation[$current_page . ':' . $current_action];
		$url           = ($current_array['url'] ?? '');

		if (isset($current_array['title'])) {
			$current_nav .= "<li><a id='nav_$i' href='$url'>" . htmle(resolve_navigation_variables($current_array['title'])) . '</a></li>';
		}
	}

	// Handle Special Navigation Cases of Tree's and External Links
	if (isrv('action') || gnrv('action') == 'tree_content') {
		$tree_id = 0;
		$leaf_id = 0;

		if (isrv('node')) {
			$ids     = parse_tree_node(grv('node'));
			$tree_id = $ids['tree_id'];
			$leaf_id = $ids['leaf_id'];

			// a branch belongs to the tree that holds it
			if ($leaf_id > 0) {
				$tree_id = db_fetch_cell_prepared('SELECT graph_tree_id
					FROM graph_tree_items
					WHERE id = ?',
					[$leaf_id]);
			}
		}

		if ($leaf_id > 0) {
			$leaf = db_fetch_row_prepared('SELECT host_id, title, graph_tree_id
				FROM graph_tree_items
				WHERE id = ?',
				[$leaf_id]);

			// an item or tree the user may not see is not named
			if (cacti_sizeof($leaf) && is_tree_item_allowed($leaf_id)) {
				if ($leaf['host_id'] > 0) {
					$leaf_name = db_fetch_cell_prepared('SELECT description
						FROM host
						WHERE id = ?',
						[$leaf['host_id']]);
				} else {
					$leaf_name = $leaf['title'];
				}

				$tree_name = db_fetch_cell_prepared('SELECT name
					FROM graph_tree
					WHERE id = ?',
					[$leaf['graph_tree_id']]);
			} else {
				$leaf_name = __('Leaf');
				$tree_name = '';
			}

			if (isrv('hgd') && gnrv('hgd') != '') {
				$parts = explode(':', gnrv('hgd'));
				input_validate_input_number($parts[1], 'hgd[1]');

				if ($parts[0] == 'gt') {
					$leaf_sub = db_fetch_cell_prepared('SELECT name
						FROM graph_templates
						WHERE id = ?',
						[$parts[1]]);
				} else {
					if ($parts[1] > 0) {
						$leaf_sub = db_fetch_cell_prepared('SELECT name
							FROM snmp_query
							WHERE id = ?',
							[$parts[1]]);
					} else {
						$leaf_sub = __('Non Query Based');
					}
				}
			} else {
				$leaf_sub = '';
			}
		} else {
			$leaf_name = '';
			$leaf_sub  = '';

			if ($tree_id > 0 && is_tree_allowed($tree_id)) {
				$tree_name = db_fetch_cell_prepared('SELECT name
					FROM graph_tree
					WHERE id = ?
					AND enabled = \'on\'',
					[$tree_id]);
			} else {
				$tree_name = '';
			}
		}

		$tree_title = $tree_name . ($leaf_name != '' ? ' (' . trim($leaf_name) : '') . ($leaf_sub != '' ? ':' . trim($leaf_sub) . ')' : ($leaf_name != '' ? ')' : ''));

		if ($tree_title != '') {
			$current_nav .= "<li><a id='nav_title' href='#'>" . htmle($tree_title) . '</a></li>';
		}
	} elseif (preg_match('#link.php\?id=(\d+)#', $_SERVER['REQUEST_URI'], $matches)) {
		$externalLinks = db_fetch_row_prepared('SELECT title, style FROM external_links WHERE id = ?', [$matches[1]]);
		$title         = is_array($externalLinks) ? htmle($externalLinks['title']) : '';
		$style         = is_array($externalLinks) ? $externalLinks['style'] : '';

		if ($style == 'CONSOLE') {
			$current_nav = "<ul id='breadcrumbs'>
				<li>
					<a id='nav_0' href='" . CACTI_PATH_URL . "index.php'>" . __('Console') . '</a>' .
				'</li>';

			$current_nav .= "<li><a id='nav_1' href='#'>" . __('Link %s', $title) . '</a></li>';
		} else {
			$current_nav = "<ul id='breadcrumbs'><li><a id='nav_0'>" . $title . '</a></li>';
		}

		$tree_title = '';
	} else {
		$tree_title = '';
	}

	// Finally create a navigation title
	if (isset($current_array['title'])) {
		$title .= htmle(resolve_navigation_variables($current_array['title']) . ' ' . $tree_title);
	}

	/*
	$hasNavError = false;
	if (is_array($current_page)) {
		cacti_log('WARNING: Navigation item suppressed - current page is not a string: ' . var_export($current_page,true));
		$hasNavError = true;
	}

	if (is_array($current_action)) {
		cacti_log('WARNING: Navigation item suppressed - current action is not a string: '. var_export($current_action,true));
		$hasNavError = true;
	}

	if (is_array($current_array['level'])) {
		cacti_log('WARNING: Navigation item suppressed - current level is not a string: ' . var_export($current_array['level'],true));
		$hasNavError = true;
	}

	if (!$hasNavError) {
		$nav_level_cache[$current_array['level']] = array(
			'id' => $current_page . ':' . $current_action,
			'url' => get_browser_query_string()
		);
	}
	*/
	$current_nav .= '</ul>';

	// $_SESSION['sess_nav_level_cache'] = $nav_level_cache;

	if ($type === 'url') {
		return $current_nav;
	} else {
		return $title;
	}
}

/**
 * resolve_navigation_variables - substitute any variables contained in the navigation text
 *
 * @param string $text The text to substitute in
 *
 * @return string The original navigation text with all substitutions made
 */
function resolve_navigation_variables(string $text) : string {
	if (isrv('local_graph_id') && gfrv('local_graph_id') > 0) {
		$graphTitle = get_graph_title(grv('local_graph_id'));

		if (preg_match_all("/\|([a-zA-Z0-9_]+)\|/", $text, $matches)) {
			for ($i = 0; $i < cacti_count($matches[1]); $i++) {
				switch ($matches[1][$i]) {
					case 'current_graph_title':
						$text = str_replace('|' . $matches[1][$i] . '|', $graphTitle, $text);

						break;
				}
			}
		}
	}

	return $text;
}

/**
 * get_associated_rras - returns a list of all RRAs referenced by a particular graph
 *
 * @param int    $local_graph_id The ID of the graph to retrieve a list of RRAs for
 * @param string $sql_where      An additional sql_where clause to add toe the query
 *
 * @return mixed An array containing the name and id of each RRA found
 */
function get_associated_rras(int $local_graph_id, string $sql_where = '') : mixed {
	return db_fetch_assoc_prepared('SELECT DISTINCT ' . SQL_NO_CACHE . "
		dspr.id, dsp.step, dspr.steps, dspr.rows, dspr.name, dtd.rrd_step, dspr.timespan
		FROM graph_templates_item AS gti
		LEFT JOIN data_template_rrd AS dtr
		ON gti.task_item_id = dtr.id
		LEFT JOIN data_template_data AS dtd
		ON dtr.local_data_id = dtd.local_data_id
		LEFT JOIN data_source_profiles AS dsp
		ON dtd.data_source_profile_id = dsp.id
		LEFT JOIN data_source_profiles_rra AS dspr
		ON dsp.id = dspr.data_source_profile_id
		AND dtd.local_data_id != 0
		WHERE gti.local_graph_id = ?
		$sql_where
		ORDER BY dspr.steps",
		[$local_graph_id]
	);
}

/**
 * get_nearest_timespan - returns the nearest defined timespan.  Used for adding a default
 * graph timespan for data source profile rras.
 *
 * @param int $timespan The timespan to fine a default for
 *
 * @return int The timespan to apply for the data source profile rra value
 */
function get_nearest_timespan(int $timespan) : int {
	global $timespans;

	$last = array_key_first($timespans);

	foreach ($timespans as $index => $name) {
		if ($timespan > $index) {
			$last = $index;

			continue;
		}

		if ($timespan == $index) {
			return $index;
		} else {
			return $last;
		}
	}

	return $last;
}

/**
 * get_browser_query_string - returns the full url, including args requested by the browser
 *
 * @return string The url requested by the browser
 */
function get_browser_query_string() : string {
	if (!empty($_SERVER['REQUEST_URI'])) {
		return sanitize_uri($_SERVER['REQUEST_URI']);
	} else {
		return sanitize_uri(get_current_page() . (empty($_SERVER['QUERY_STRING']) ? '' : '?' . $_SERVER['QUERY_STRING']));
	}
}

/**
 * Returns the basename of the current page in a web server friendly way
 *
 * @param bool $basename Whether to return only the filename
 *
 * @return mixed The basename of the current script file
 */
function get_current_page(bool $basename = true) : mixed {
	if (isset($_SERVER['SCRIPT_NAME']) && $_SERVER['SCRIPT_NAME'] != '') {
		if ($basename) {
			return basename($_SERVER['SCRIPT_NAME']);
		} else {
			return $_SERVER['SCRIPT_NAME'];
		}
	} elseif (isset($_SERVER['SCRIPT_FILENAME']) && $_SERVER['SCRIPT_FILENAME'] != '') {
		if ($basename) {
			return basename($_SERVER['SCRIPT_FILENAME']);
		} else {
			return $_SERVER['SCRIPT_FILENAME'];
		}
	} else {
		cacti_log('ERROR: unable to determine current_page');
	}

	return false;
}

/**
 * get_current_script_name - returns the basename of the currently executing script
 *
 * Wraps get_current_page() and guarantees a string return. Falls back to an
 * empty string when the server environment provides no script name (e.g. CLI
 * unit tests that do not set $_SERVER['SCRIPT_NAME']).
 *
 * @return string The basename of the current script (e.g. "index.php")
 */
function get_current_script_name(): string {
	$page = get_current_page();

	return is_string($page) ? $page : '';
}

/**
 * _get_hash_from_table - returns the stored hash of a row, or a new hash when
 * the row has no usable one
 *
 * Internal helper shared by the get_hash_*() functions.  $table is always a
 * table name chosen by the caller's code, never request input.
 *
 * @param null|string $table       The table holding the hash column, or null
 *                                 for an unknown sub type, which returns a new
 *                                 hash without a query
 * @param int         $id          The id of the row to read
 * @param bool        $loose_match true to accept any value that contains 32
 *                                 hex digits, the historical rule of the graph
 *                                 template, data template and data input
 *                                 lookups; false to require exactly 32
 *
 * @return string A 128-bit, hexadecimal hash
 */
function _get_hash_from_table(?string $table, int $id, bool $loose_match = false) : string {
	if ($table === null) {
		return generate_hash();
	}

	$hash = (string) db_fetch_cell_prepared("SELECT hash FROM $table WHERE id = ?", [$id]);

	if ($loose_match) {
		$valid = preg_match('/[a-fA-F0-9]{32}/', $hash) === 1;
	} else {
		$valid = strlen($hash) === 32 && ctype_xdigit($hash);
	}

	return $valid ? $hash : generate_hash();
}

/**
 * get_hash_graph_template - returns the current unique hash for a graph template
 *
 * @param int    $graph_template_id The ID of the graph template to return a hash for
 * @param string $sub_type          Return the hash for a particular subtype of this type
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_graph_template(int $graph_template_id, string $sub_type = 'graph_template') : string {
	$tables = [
		'graph_template'       => 'graph_templates',
		'graph_template_item'  => 'graph_templates_item',
		'graph_template_input' => 'graph_template_input',
	];

	return _get_hash_from_table($tables[$sub_type] ?? null, $graph_template_id, true);
}

/**
 * get_hash_data_template - returns the current unique hash for a data template
 *
 * @param int    $data_template_id The ID of the data template to return a hash for
 * @param string $sub_type         Return the hash for a particular subtype of this type
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_data_template(int $data_template_id, string $sub_type = 'data_template') : string {
	$tables = [
		'data_template'      => 'data_template',
		'data_template_item' => 'data_template_rrd',
	];

	return _get_hash_from_table($tables[$sub_type] ?? null, $data_template_id, true);
}

/**
 * get_hash_data_input - returns the current unique hash for a data input method
 *
 * @param int    $data_input_id The ID of the data input method to return a hash for
 * @param string $sub_type      Return the hash for a particular subtype of this type
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_data_input(int $data_input_id, string $sub_type = 'data_input_method') : string {
	$tables = [
		'data_input_method' => 'data_input',
		'data_input_field'  => 'data_input_fields',
	];

	return _get_hash_from_table($tables[$sub_type] ?? null, $data_input_id, true);
}

/**
 * get_hash_cdef - returns the current unique hash for a cdef
 *
 * @param int    $cdef_id  The ID of the cdef to return a hash for
 * @param string $sub_type Return the hash for a particular subtype of this type
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_cdef(int $cdef_id, string $sub_type = 'cdef') : string {
	$tables = [
		'cdef'      => 'cdef',
		'cdef_item' => 'cdef_items',
	];

	return _get_hash_from_table($tables[$sub_type] ?? null, $cdef_id, false);
}

/**
 * get_hash_gprint - returns the current unique hash for a gprint preset
 *
 * @param int $gprint_id The ID of the gprint preset to return a hash for
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_gprint(int $gprint_id) : string {
	return _get_hash_from_table('graph_templates_gprint', $gprint_id);
}

/**
 * get_hash_automation - returns the current unique hash for a automation objects
 *
 * @param int    $unique_id The ID of the gprint preset to return a hash for
 * @param string $table     The table we are capturing for
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_automation(int $unique_id, string $table) : string {
	return _get_hash_from_table($table, $unique_id);
}

/**
 * returns the current unique hash for a vdef
 *
 * @param $vdef_id  The ID of the vdef to return a hash for
 * @param $sub_type Return the hash for a particular subtype of this type
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_vdef(int $vdef_id, string $sub_type = 'vdef') : string {
	$tables = [
		'vdef'      => 'vdef',
		'vdef_item' => 'vdef_items',
	];

	return _get_hash_from_table($tables[$sub_type] ?? null, $vdef_id, false);
}

/**
 * get_hash_data_source_profile - returns the current unique hash for a vdef
 *
 * @param int $data_source_profile_id The ID of the data_source_profile to return a hash for
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_data_source_profile(int $data_source_profile_id) : string {
	return _get_hash_from_table('data_source_profiles', $data_source_profile_id);
}

/**
 * get_hash_host_template - returns the current unique hash for a gprint preset
 *
 * @param $host_template_id The ID of the host template to return a hash for
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_host_template(int $host_template_id) : string {
	return _get_hash_from_table('host_template', $host_template_id);
}

/**
 * get_hash_data_query - returns the current unique hash for a data query
 *
 * @param int    $data_query_id The ID of the data query to return a hash for
 * @param string $sub_type      Return the hash for a particular subtype of this type
 *
 * @return string A 128-bit, hexadecimal hash
 */
function get_hash_data_query(int $data_query_id, string $sub_type = 'data_query') : string {
	$tables = [
		'data_query'                => 'snmp_query',
		'data_query_graph'          => 'snmp_query_graph',
		'data_query_sv_data_source' => 'snmp_query_graph_rrd_sv',
		'data_query_sv_graph'       => 'snmp_query_graph_sv',
	];

	return _get_hash_from_table($tables[$sub_type] ?? null, $data_query_id, false);
}

/**
 * get_hash_version - returns the item type and cacti version in a hash format
 *
 * @param string $type The type of item to represent ('graph_template','data_template',
 *                     'data_input_method','cdef','vdef','gprint_preset','data_query','host_template')
 *
 * @return string A 24-bit hexadecimal hash (8-bits for type, 16-bits for version)
 */
function get_hash_version(string $type) : string {
	global $hash_type_codes, $cacti_version_codes;

	return $hash_type_codes[$type] . $cacti_version_codes[CACTI_VERSION];
}

/**
 * generate_hash - Generates a new unique hash
 *
 * @return string A 128-bit, hexadecimal hash
 */
function generate_hash() : string {
	return bin2hex(random_bytes(16));
}

/**
 * debug_log_insert_section_start - creates a header item for breaking down the debug log
 *
 * @param string $type      The 'category' or type of debug message
 * @param string $text      The section header
 * @param bool   $allowcopy Allow clipboard copy details
 */
function debug_log_insert_section_start($type, $text, $allowcopy = false) : void {
	$copy_prefix   = '';
	$copy_dataid   = '';
	$copy_headerid = '';

	if ($allowcopy) {
		$uid           = generate_hash();
		$copy_prefix   = '<div class=\'cactiTableButton debug\'><span><a class=\'linkCopyDark cactiTableCopy ti ti-copy\' id=\'copyToClipboard' . $uid . '\' title=\'' . __esc('Copy Section Output to Clipboard') . '\'</a></span></div>';
		$copy_dataid   = ' id=\'clipboardData' . $uid . '\'';
		$copy_headerid = ' id=\'clipboardHeader' . $uid . '\'';
	}

	debug_log_insert($type, '<table class=\'cactiTable debug\'' . $copy_headerid . '><tr class=\'tableHeader\'><td>' . htmle($text) . $copy_prefix . '</td></tr><tr><td style=\'padding:0px;\'><table style=\'display:none;\'' . $copy_dataid . '><tr><td><div style=\'font-family: monospace;\'>');
}

/**
 * debug_log_insert_section_end - finalizes the header started with the start function
 *
 * @param string $type The 'category' or type of debug message
 */
function debug_log_insert_section_end(string $type) : void {
	debug_log_insert($type, '</div></td></tr></table></td></tr></td></table>');
}

/**
 * debug_log_insert - inserts a line of text into the debug log
 *
 * @param string $type The 'category' or type of debug message
 * @param string $text The actual debug message
 */
function debug_log_insert(string $type, string $text) : void {
	global $config;

	if (POLLER_ID == 1 || isset($_SESSION)) { // @phpstan-ignore-line
		$_SESSION['debug_log'][$type] ??= [];

		array_push($_SESSION['debug_log'][$type], $text);
	} else {
		if (!isset($config['debug_log'][$type])) {
			$config['debug_log'][$type] = [];
		}

		array_push($config['debug_log'][$type], $text);
	}
}

/**
 * debug_log_clear - clears the debug log for a particular category
 *
 * @param string $type The 'category' to clear the debug log for. omitting this argument
 *                     implies all categories
 */
function debug_log_clear(string $type = '') : void {
	if ($type == '') {
		kill_session_var('debug_log');
	} else {
		if (isset($_SESSION['debug_log'])) {
			unset($_SESSION['debug_log'][$type]);
		}
	}
}

/**
 * debug_log_return - returns the debug log for a particular category
 *
 * NOTE: The escaping happens on the insert side and not the
 * return side.
 *
 * @param string $type The 'category' to return the debug log for.
 *
 * @return string The full debug log for a particular category
 */
function debug_log_return(string $type) : string {
	$log_text = '';

	if ($type == 'new_graphs') {
		if (isset($_SESSION['debug_log'][$type])) {
			$log_text .= "<table style='width:100%;'>";

			foreach ($_SESSION['debug_log'][$type] as $val) {
				$log_text .= '<tr><td>' . $val . '</td></tr>';
			}

			$log_text .= '</table>';
		}
	} else {
		if (isset($_SESSION['debug_log'][$type])) {
			$log_text .= "<table style='width:100%;'>";

			foreach ($_SESSION['debug_log'][$type] as $key => $val) {
				$log_text .= '<tr><td>' . $val . '</td></tr>';

				unset($_SESSION['debug_log'][$type][$key]);
			}

			$log_text .= '</table>';
		}
	}

	return $log_text;
}

/**
 * Encodes a PHP value for direct inclusion in JavaScript.
 *
 * @param mixed $value The value to encode
 *
 * @return string The JavaScript-safe JSON literal
 */
function cacti_js_encode(mixed $value) : string {
	$encoded = json_encode(
		$value,
		JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
	);

	if ($encoded === false) {
		return 'null';
	}

	// U+2028 and U+2029 are valid JSON but are line terminators in JavaScript;
	// left literal by JSON_UNESCAPED_UNICODE they break an inline <script> parse.
	return str_replace(["\u{2028}", "\u{2029}"], ['\\u2028', '\\u2029'], $encoded);
}

/**
 * Builds a URL with RFC3986-encoded query parameters.
 *
 * @param string $path   The base URL or relative path
 * @param array  $params Query parameters to append
 *
 * @return string The encoded URL
 */
function cacti_url(string $path, array $params = []) : string {
	if (cacti_sizeof($params) == 0) {
		return $path;
	}

	$query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

	if ($query == '') {
		return $path;
	}

	// the query string must precede any fragment
	$fragment = '';
	$hash     = strpos($path, '#');

	if ($hash !== false) {
		$fragment = substr($path, $hash);
		$path     = substr($path, 0, $hash);
	}

	return $path . (str_contains($path, '?') ? '&' : '?') . $query . $fragment;
}

/**
 * sanitize_redirect_path - validate a local-redirect destination, failing
 * closed to index.php so request data cannot create an open redirect or
 * inject headers.
 *
 * Split out of cacti_redirect() so the validation can be unit tested without
 * triggering that function's exit().
 *
 * @param string $path The requested local page or path
 *
 * @return string The path itself when safe, otherwise 'index.php'
 */
function sanitize_redirect_path(string $path) : string {
	// Fail closed to index.php when the destination is empty, carries a control
	// byte anywhere (CR/LF header injection), or resolves to an absolute or
	// protocol-relative URL in either its raw or percent-decoded form. Checking
	// the decoded form blocks vectors such as /%2F%2Fevil (-> //evil) and
	// http%3A%2F%2Fevil (-> http://evil).
	$candidate = trim($path);
	$decoded   = rawurldecode($candidate);
	$control   = '/[\\x00-\\x1f\\x7f]/';
	$absolute  = '#^(?:[a-z][a-z0-9+.\\-]*:|[\\/\\\\]{2})#i';

	if ($candidate                        === ''
		|| preg_match($control, $candidate)  === 1
		|| preg_match($control, $decoded)    === 1
		|| preg_match($absolute, $candidate) === 1
		|| preg_match($absolute, $decoded)   === 1) {
		return 'index.php';
	}

	return $candidate;
}

/**
 * Redirect to a local Cacti page and terminate the request.
 *
 * Absolute, protocol-relative, and mixed-slash destinations fail closed to
 * index.php so request data cannot create an open redirect.
 *
 * @param string $path   The local page or path
 * @param array  $params Query parameters to append
 */
function cacti_redirect(string $path, array $params = []) : never {
	header('Location: ' . cacti_url(sanitize_redirect_path($path), $params));
	exit;
}

/**
 * Strips any character that cannot safely appear in a SQL identifier.
 * Allows word characters and dots (table.column). Parentheses are only
 * permitted when the entire value is one of the known safe function-call
 * wrappers (INET_ATON(col), NATURAL_SORT_KEY(col)) around a plain identifier;
 * any other use of '(' -- including MySQL subquery syntax, which needs only
 * alphanumerics and parentheses -- is rejected back to the default rather
 * than passed through, since a bare character-class allowlist alone cannot
 * distinguish a function wrapper from a subquery.
 * Use before concatenating a user-supplied sort column into an ORDER BY clause.
 *
 * When the caller knows the finite set of columns its query can legitimately
 * sort by, it should pass that set as $allowed. The character-class filter then
 * becomes defence in depth: any value that is not an exact member of the
 * allowlist falls back to $default, so a crafted sort column can only ever
 * reach a column the query already exposes. This is the stricter, preferred
 * form; the character-class-only call (no $allowed) remains supported for
 * callers that cannot yet enumerate their columns.
 *
 * @param string $column  Raw sort-column value from user input.
 * @param string $default Fallback returned when all characters are stripped (default 'id').
 * @param array  $allowed Optional allowlist of exact column names (e.g. the sort
 *                        keys of the page's $display_text). Empty means no
 *                        allowlist check, preserving the previous behaviour.
 *
 * @return string Sanitized column name safe to embed in ORDER BY.
 */
function sanitize_sql_column(string $column, string $default = 'id', array $allowed = []) : string {
	$result = preg_replace('/[^a-zA-Z0-9_().]/', '', $column) ?? '';

	if ($result === '') {
		return $default;
	}

	if (str_contains($result, '(') && preg_match('/^(?:INET_ATON|NATURAL_SORT_KEY)\([a-zA-Z_][a-zA-Z0-9_.]*\)$/i', $result) !== 1) {
		return $default;
	}

	/* Strict allowlist (optional): reject anything the caller did not name as a
	 * legitimate sort column, rather than trusting the character-class filter
	 * alone. $default itself need not be a member -- it is the fallback. */
	if ($allowed !== [] && !in_array($result, $allowed, true)) {
		return $default;
	}

	return $result;
}

/**
 * cacti_input_string_is_safe - guard against shell metacharacters smuggled into
 * a data_input.input_string template.
 *
 * Remove recognized field placeholders before checking the surrounding text.
 * Characters blocked outside placeholders: ; & | ` $ \ ' " < > ( ) { } and
 * every control character except tab, which includes newline, carriage-return,
 * NUL and DEL. Paired
 * quotes surrounding a placeholder ("<x>" or '<x>') are removed together with
 * the placeholder so legitimate argument quoting such as
 * <path_cacti>/scripts/x.php "<reason>" is kept.
 *
 * @param mixed $input_string The candidate input_string template
 *
 * @return bool True when the value is safe to persist; a value that is not a
 *              string (for example a failed base64 decode) is not safe
 */
function cacti_input_string_is_safe(mixed $input_string) : bool {
	if ($input_string === null || $input_string === '') {
		return true;
	}

	if (!is_string($input_string)) {
		return false;
	}

	$bare = preg_replace('/"<[a-zA-Z0-9_]+>"|\'<[a-zA-Z0-9_]+>\'|<[a-zA-Z0-9_]+>/', '', $input_string);

	return $bare !== null && preg_match('/[;&|`$\\\\\'"<>(){}\x00-\x08\x0a-\x1f\x7f]/', $bare) === 0;
}

/**
 * cacti_csv_cell - encode a single value for safe inclusion in a CSV file.
 * Doubles embedded double-quotes (RFC 4180) and prefixes a single quote when
 * the value opens with a spreadsheet formula trigger (= + - @ and the tab/CR
 * control characters), so the cell cannot be interpreted as a formula when the
 * file is opened in Excel or LibreOffice. The result includes the surrounding
 * double-quotes.
 *
 * @param mixed $value The raw cell value
 *
 * @return string The quoted, escaped cell ready to concatenate into a CSV row
 */
function cacti_csv_cell(mixed $value) : string {
	$value = (string) $value;

	if (cacti_csv_needs_formula_guard($value)) {
		$value = "'" . $value;
	}

	return '"' . str_replace('"', '""', $value) . '"';
}

/**
 * cacti_csv_needs_formula_guard - decide whether a CSV cell opens with a
 * spreadsheet formula trigger and therefore needs a leading single quote.
 * A value that is a plain number (including a leading + or -) is data, not a
 * formula, so it is left untouched and exports round-trip as the original
 * number rather than gaining a stray apostrophe.
 *
 * @param string $value The raw cell value
 *
 * @return bool True when the cell must be quoted to neutralise a formula
 */
function cacti_csv_needs_formula_guard(string $value) : bool {
	// inspect the first non-blank character so leading spaces or newlines cannot
	// hide a formula trigger; tab and CR are triggers themselves so not skipped
	$lead = ltrim($value, " \n");

	if ($lead === '' || strpbrk($lead[0], "=+-@\t\r") === false) {
		return false;
	}

	// a numeric value such as -1.234 or +5 is data, not a formula
	return !is_numeric($lead);
}

/**
 * sanitize_search_string - cleans up a search string submitted by the user to be passed
 * to the database. NOTE: some of the code for this function came from the phpBB project.
 *
 * @param string $string The original raw search string
 *
 * @return string The sanitized search string
 */
function sanitize_search_string(string $string) : string {
	static $drop_char_match   = ['(', ')', '^', '$', '<', '>', '`', '\'', '"', '|', ',', '?', '+', '[', ']', '{', '}', '#', ';', '!', '=', '*'];
	static $drop_char_replace = ['', '', ' ', ' ', ' ', ' ', '', '', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' '];

	// Replace line endings by a space
	$string = preg_replace('/[\n\r]/is', ' ', $string) ?? $string;

	// HTML entities like &nbsp;
	$string = preg_replace('/\b&[a-z]+;\b/', ' ', $string) ?? $string;

	// Remove URL's
	$string = preg_replace('/\b[a-z0-9]+:\/\/[a-z0-9\.\-]+(\/[a-z0-9\?\.%_\-\+=&\/]+)?/', ' ', $string) ?? $string;

	// Filter out strange characters like ^, $, &, change "it's" to "its"
	for ($i = 0; $i < cacti_count($drop_char_match); $i++) {
		$string =  str_replace($drop_char_match[$i], $drop_char_replace[$i], $string);
	}

	return $string;
}

/**
 * cleans up a URI, e.g. from REQUEST_URI and/or QUERY_STRING
 * in case of XSS attack, expect the result to be broken
 * we do NOT sanitize in a way, that attacks are converted to valid HTML
 * it is ok, when the result is broken but the application stays alive
 *
 * @param string $uri The uri to be sanitized
 *
 * @return string The sanitized uri
 */
function sanitize_uri(string $uri) : string {
	static $drop_char_match = [
		'^', '$',
		'<', '>',
		'`', "'",
		'"', '|',
		'+', '[',
		']', '{',
		'}', ';',
		'!', '(',
		')', '\\'
	];

	static $drop_char_replace = [
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		'', '',
		'', ''
	];

	if (is_urlencoded($uri)) {
		$uri = urldecode($uri);
	}

	if (str_contains($uri, 'graph_view.php')) {
		/* Both tests were written against strpos(), which returns 0 for a match
		 * at the start of the string. A URI beginning 'action=' therefore read
		 * as having none and picked up a second one, and a URI beginning '?'
		 * was given another '?' instead of an '&'. */
		if (!str_contains($uri, 'action=')) {
			$action = gnrv('action');
			$uri    = $uri . (str_contains($uri, '?') ? '&' : '?') . 'action=' . (is_array($action) ? '' : $action);
		}
	}

	$uri = str_replace($drop_char_match, $drop_char_replace, strip_tags($uri));

	// no address needs a control character, and browsers drop tabs and line breaks anywhere in one
	$uri = preg_replace('/[\x00-\x1F\x7F]+/', '', $uri) ?? $uri;

	/* a network-path reference (//host or /\host) would redirect off-site.
	 * Browsers strip leading C0 controls and whitespace (WHATWG: tab, LF, FF,
	 * CR and space) before resolving the URL, so "\x0C//evil.com" reaches the
	 * browser as "//evil.com". The check runs after the character stripping
	 * above because removing a character can itself join two slashes
	 * ("/|/host"). Drop the leading bytes, then collapse any leading
	 * slash/backslash run to a single '/' so the URI stays a local path. */
	$uri = preg_replace('/^[\x00-\x20]+/', '', $uri) ?? $uri;

	/* Browsers also remove tab characters anywhere in a URL, so "/\t/host"
	 * resolves as "//host"; treat C0 controls and spaces between the leading
	 * separators as part of the separator run. */
	if (preg_match('/^[\/\\\\][\x00-\x20\/\\\\]*[\/\\\\]/', $uri)) {
		$uri = '/' . ltrim($uri, "/\\\x00..\x20");
	}

	return $uri;
}

/**
 * Checks to see if a string is urlencoded
 *
 * @param string $string the string to be validated
 *
 * @return boolean - true is the string is urlencoded otherwise false
 */
function is_urlencoded(string $string) : bool {
	if ($string != urldecode($string)) {
		return true;
	} else {
		return false;
	}
}

/**
 * Checks to see if a string is base64 encoded
 *
 * @param string $data The string to be validated
 *
 * @return bool true is the string is base64 otherwise false
 */
function is_base64_encoded(string $data) : bool {
	// Perform a simple check first
	if (!preg_match('/^[a-zA-Z0-9\/\r\n+]*={0,2}$/', $data)) {
		return false;
	}

	// Now test with the built-in function
	$ndata = base64_decode($data, true);

	if ($ndata === false) {
		return false;
	}

	// Do a re-encode test and compare
	if (base64_encode($ndata) != $data) {
		return false;
	}

	return true;
}

/**
 * cleans up a CDEF/VDEF string
 * the CDEF/VDEF must have passed all magic string replacements beforehand
 *
 * @param string $cdef The CDEF/VDEF to be sanitized
 *
 * @return string The sanitized CDEF/VDEF
 */
function sanitize_cdef(string $cdef) : string {
	static $drop_char_match   =   ['^', '$', '<', '>', '`', '\'', '"', '|', '[', ']', '{', '}', ';', '!'];
	static $drop_char_replace = [ '', '',  '',  '',  '',  '',   '',  '',  '',  '',  '',  '',  '',  ''];

	return str_replace($drop_char_match, $drop_char_replace, $cdef);
}

/**
 * verifies all selected items are numeric to guard against injection
 *
 * The input must be exactly the serialization of a list: trailing bytes after
 * the array and non-sequential keys are rejected.
 *
 * @param mixed $items An array of serialized items from a post
 *
 * @return mixed The sanitized selected items array, or false when invalid
 */
function sanitize_unserialize_selected_items(mixed $items) : mixed {
	$return_items = false;

	if (!empty($items) && is_string($items)) {
		$unstripped = stripslashes($items);

		// validate that sanitized string is correctly formatted
		if (preg_match('/^a:[0-9]+:{/', $unstripped) && !preg_match('/(^|;|{|})O:\+?[0-9]+:"/', $unstripped)) {
			$items = unserialize($unstripped, ['allowed_classes' => false]);

			/* Deserialization ignores bytes after the array, so require the
			 * canonical round trip; callers index the result 0..n-1 */
			if (is_array($items) && array_is_list($items) && serialize($items) === $unstripped) {
				$return_items = $items;

				foreach ($items as $item) {
					if (is_array($item)) {
						$return_items = false;

						break;
					}

					if (!is_numeric($item) && ($item != '')) {
						$return_items = false;

						break;
					}
				}
			}
		}
	}

	return $return_items;
}

/**
 * reads the id of the one item a bulk action confirmation form posted
 *
 * The form posts selected_items as a serialized list, never as a plain
 * integer, so a single item action has to unpack it first.
 *
 * @param mixed $items The serialized selected items from a post
 *
 * @return int|false The id of the only selected item, or false when there is
 *                   not exactly one numeric item
 */
function sanitize_unserialize_selected_item(mixed $items) : int|false {
	$list = sanitize_unserialize_selected_items($items);

	if (is_array($list) && count($list) === 1 && is_numeric($list[0]) && (int) $list[0] > 0) {
		return (int) $list[0];
	}

	return false;
}

/**
 * verifies all selected graphs only contain numeric values
 *
 * @param mixed $items An array of serialized items from a post
 *
 * @return array|false The sanitized selected graphs array, or false when input is absent/invalid
 */
function sanitize_unserialize_selected_graphs(mixed $items) : array|false {
	$return_items = false;

	if (!empty($items) && is_string($items)) {
		$unstripped = stripslashes($items);

		// validate that sanitized string is correctly formatted
		if (preg_match('/^a:[0-9]+:{/', $unstripped) && !preg_match('/(^|;|{|})O:\+?[0-9]+:"/', $unstripped)) {
			$items = unserialize($unstripped, ['allowed_classes' => false]);

			if (is_array($items)) {
				$return_items = $items;

				foreach ($items as $item) {
					if (!is_numeric($item)) {
						$return_items = false;

						break;
					}
				}
			}
		}
	}

	return $return_items;
}

function cacti_escapeshellcmd(string $string) : string {
	if ($string == '') {
		return $string;
	}

	if (CACTI_SERVER_OS == 'unix') {
		return escapeshellcmd($string);
	}

	$replacements = '#&;`|*?<>^()[]{}$\\';

	for ($i = 0; $i < strlen($replacements); $i++) {
		$string = str_replace($replacements[$i], ' ', $string);
	}

	return $string;
}

/**
 * mimics escapeshellarg, even for windows
 *
 * @param $string The string to be escaped
 * @param $quote  true: do NOT remove quotes from result; false: do remove quotes
 *
 * @return string The escaped [quoted|unquoted] string
 */
function cacti_escapeshellarg(string $string, bool $quote = true) : string {
	/* An empty argument used to return early, unquoted, which removed it from
	 * the command line rather than passing it as empty: 'spine -C ' . '' became
	 * "spine -C --poller 1" and -C consumed the next option. The early return
	 * dates from a warning about escaping null (issue#1560), which the string
	 * type hint now prevents, so the normal path handles the empty case. */

	// remove any carriage returns or line feeds from the argument
	$string = str_replace(["\n", "\r"], ['', ''], $string);

	/*
	 * we must use an apostrophe to escape community names under Unix in case the user uses
	 * characters that the shell might interpret. the ucd-snmp binaries on Windows flip out when
	 * you do this, but are perfectly happy with a quotation mark.
	 */
	if (CACTI_SERVER_OS == 'unix') {
		$string = escapeshellarg($string);

		if ($quote) {
			return $string;
		} else {
			// remove first and last char
			return substr($string, 1, (strlen($string) - 2));
		}
	} else {
		/**
		 * escapeshellarg takes care of different quotation for both linux and windows,
		 * but unfortunately, it blanks out percent signs
		 * we want to keep them, e.g. for GPRINT format strings
		 * so we need to create our own escapeshellarg
		 * on windows, command injection requires to close any open quotation first
		 * so we have to escape any quotation here
		 */
		/* cmd.exe toggles quoting on every double quote, with or without a
		 * preceding backslash, so embedded quotes are removed before the
		 * argument is wrapped. */
		if (substr_count($string, CACTI_ESCAPE_CHARACTER)) {
			$string = str_replace(CACTI_ESCAPE_CHARACTER, '', $string);
		}

		// ... before we add our own quotation
		if ($quote) {
			/* A trailing backslash must not escape the closing quote in the
			 * child's Windows argument parser. */
			$trailing = strlen($string) - strlen(rtrim($string, '\\'));
			$string .= str_repeat('\\', $trailing);

			return CACTI_ESCAPE_CHARACTER . $string . CACTI_ESCAPE_CHARACTER;
		} else {
			return $string;
		}
	}
}

/**
 * cacti_escapeshellarg_cmd - escape an argument that will reach cmd.exe on Windows.
 *
 * On Windows, exec()/shell_exec()/popen() route through cmd.exe, which ignores
 * the \" escape and toggles quote-state on every ", so cacti_escapeshellarg()
 * alone cannot stop the operators & | ^ < > ( ). Device- and request-supplied
 * values that reach a Windows shell never legitimately contain these, so strip
 * them before quoting. On Unix this is exactly cacti_escapeshellarg().
 * GHSA-rjvj-r52f-8v5q.
 *
 * @param string $string The value to place in a Windows command line.
 * @param bool   $quote  Whether to wrap the result in quotes.
 *
 * @return string The escaped value.
 */
function cacti_escapeshellarg_cmd(string $string, bool $quote = true, bool $strip_env = false) : string {
	if (CACTI_SERVER_OS == 'win32') {
		$string = str_replace(['"', '&', '|', '^', '<', '>', '(', ')'], '', $string);

		/* cmd.exe expands %VAR% even inside quotes. Only values that never
		 * legitimately contain a percent (a hostname or IP) may strip it; SNMP
		 * community and credential values can contain %, so callers opt in. */
		if ($strip_env) {
			$string = str_replace('%', '', $string);
		}
	}

	return cacti_escapeshellarg($string, $quote);
}

/**
 * set a page refresh in Cacti through a callback
 *
 * @param array $refresh An array containing the page, seconds, and logout
 */
function set_page_refresh(array $refresh) : void {
	if (isset($refresh['seconds'])) {
		$_SESSION['refresh']['seconds'] = $refresh['seconds'];
	}

	if (read_config_option('auth_cache_enabled') == 'on' && isset($_SESSION['cacti_remembers']) && $_SESSION['cacti_remembers'] == true) {
		$_SESSION['refresh']['logout'] = 'false';
	} elseif (isset($refresh['logout'])) {
		if ($refresh['logout'] == 'true' || $refresh['logout'] === true) {
			$_SESSION['refresh']['logout'] = 'true';
		} else {
			$_SESSION['refresh']['logout'] = 'false';
		}
	} else {
		$_SESSION['refresh']['logout'] = 'true';
	}

	if (isset($refresh['page'])) {
		$_SESSION['refresh']['page'] = $refresh['page'];
	}
}

function bottom_footer() : void {
	global $no_session_write;

	include_once(CACTI_PATH_INCLUDE . '/global_session.php');
	include_once(CACTI_PATH_INCLUDE . '/bottom_footer.php');

	/* we use this session var to store field values for when a save fails,
	   this way we can restore the field's previous values. we reset it here, because
	   they only need to be stored for a single page
	*/
	kill_session_var(SESS_FIELD_VALUES);

	// make sure the debug log doesn't get too big
	debug_log_clear();

	// close the session
	if (array_search(get_current_page(), $no_session_write, true) === false) {
		cacti_session_close();
	}

	// close the database connection
	db_close();
}

function top_header() : void {
	include_once(CACTI_PATH_INCLUDE . '/top_header.php');
}

function top_graph_header() : void {
	include_once(CACTI_PATH_INCLUDE . '/top_graph_header.php');
}

function general_header() : void {
	include_once(CACTI_PATH_INCLUDE . '/top_general_header.php');
}

function admin_email(string $subject, string $message) : bool {
	$result = false;

	$server_name = gethostname() ?: 'localhost';
	$server_addr = gethostbyname((string) $server_name);

	// htmle() returns '' for invalid UTF-8, for example an error from a server in another encoding
	$subject = mb_scrub($subject, 'UTF-8');
	$message = mb_scrub($message, 'UTF-8');

	// Decoded once, because a caller may pass a message it has already escaped
	$fin_text = html_entity_decode("Cacti Admin Notification\n\n$subject\n\nCacti Server: $server_name\nServer IP: $server_addr\n\n" .
		"The Cacti Server below generated an error that needs to be addressed.\n\n$message\n", ENT_QUOTES | ENT_HTML5, 'UTF-8');

	$fin_message  = '<h1>Cacti Admin Notification</h1>';
	$fin_message .= '<h2>' . htmle($subject) . '</h2>';
	$fin_message .= "<div class='cactiTable'>";
	$fin_message .= '<p>Cacti Server: ' . htmle($server_name) . '</p>';
	$fin_message .= "<p>Server IP: $server_addr</p>";
	$fin_message .= '<p><b>The Cacti Server below generated an error that needs to be addressed.</b></p>';
	$fin_message .= '<p>' . htmle($message) . '</p>';
	$fin_message .= '</div>';

	if (read_config_option('admin_user') > 0) {
		if (read_config_option('notify_admin') == 'on') {
			$admin_details = db_fetch_row_prepared('SELECT full_name, email_address
				FROM user_auth
				WHERE id = ?',
				[read_config_option('admin_user')]);

			if (cacti_sizeof($admin_details)) {
				$email = read_config_option('settings_from_email');
				$name  = read_config_option('settings_from_name');

				if ($name != '') {
					$from = "$name <$email>";
				} else {
					$from = $email;
				}

				if ($admin_details['email_address'] != '') {
					if ($admin_details['full_name'] != '') {
						$to = $admin_details['full_name'] . ' <' . $admin_details['email_address'] . '>';
					} else {
						$to = $admin_details['email_address'];
					}

					require_once(CACTI_PATH_LIBRARY . '/api_notification.php');

					$result = api_notification_send($subject, $fin_message, $to, options: [
						'email' => [
							'from'       => $from,
							'html'       => true,
							'text'       => $fin_text,
							'expand_ids' => true,
						],
					]);
				}
			}
		}
	}

	if (!$result) {
		cacti_log('WARNING: Primary Admin account not set!  Unable to send administrative Email.', false, 'SYSTEM');
	}

	return $result;
}

/**
 * Deliver a plain or HTML message using the site mail settings.
 *
 * @param mixed  $to          Recipient address or list accepted by mailer()
 * @param mixed  $from        Sender address or list, or null to use the configured sender
 * @param string $subject     Subject line, optionally containing |date_time|
 * @param string $body        Message body
 * @param mixed  $attachments Files or attachment records accepted by mailer()
 * @param mixed  $headers     Additional header name and value pairs
 * @param bool   $html        Send HTML with an automatically generated text alternative
 * @param bool   $expandIds   Expand Cacti object IDs in the message body
 *
 * @return string Empty on success, otherwise the delivery error
 */
function send_mail(mixed $to, mixed $from = null, string $subject = '',
	string $body = '', mixed $attachments = [], mixed $headers = [],
	bool $html = false, bool $expandIds = false) : string {
	if (!is_array($from)) {
		$name = '';

		if (empty($from)) {
			$email = read_config_option('settings_from_email');
			$name  = read_config_option('settings_from_name');

			if ($name != '') {
				$from = "$name <$email>";
			} else {
				$from = $email;
			}
		}

		if ($from != '' && !str_contains($from, '<')) {
			if ($name == '') {
				$full_name = db_fetch_cell_prepared('SELECT full_name
					FROM user_auth
					WHERE email_address = ?',
					[$from]);

				if ($full_name != '') {
					$name = $full_name;

					$from = "$name <$from>";
				}
			}
		}

		if ($from != '') {
			return mailer($from, $to, subject: $subject, body: $body, attachments: $attachments, headers: $headers, html: $html, expandIds: $expandIds);
		} else {
			return 'ERROR: From Email Address Not Set';
		}
	} else {
		return mailer($from, $to, subject: $subject, body: $body, attachments: $attachments, headers: $headers, html: $html, expandIds: $expandIds);
	}
}

/**
 * Normalize configured SMTP security mode.
 *
 * Empty or unknown values fall back to 'none' so Symfony cannot opportunistically
 * upgrade to STARTTLS (PHPMailer SMTPAutoTLS = false for the same cases).
 *
 * @param string $secure Configured value (ssl|tls|none or empty/garbage)
 *
 * @return string One of 'ssl', 'tls', 'none'
 */
function mailer_normalize_secure_mode(string $secure) : string {
	$secure = strtolower(trim($secure));

	if ($secure === 'ssl' || $secure === 'tls' || $secure === 'none') {
		return $secure;
	}

	return 'none';
}

/**
 * Map the configured SMTP security mode to the EsmtpTransport $tls argument.
 *
 * 'ssl'  => true  (implicit TLS, e.g. port 465)
 * 'tls'  => false (start plaintext; STARTTLS upgrade is enforced separately)
 * 'none' => false (no TLS attempted)
 *
 * 'tls' must not map to null. A null $tls makes STARTTLS opportunistic, which
 * silently downgrades to plaintext when the server omits the STARTTLS
 * capability. Mandatory STARTTLS is enforced by CactiRequireTlsEsmtpTransport;
 * opportunistic STARTTLS is suppressed by CactiNoTlsEsmtpTransport.
 *
 * @param string $secure One of 'ssl', 'tls', 'none' (empty/unknown treated as none)
 */
function mailer_secure_tls_flag(string $secure) : bool {
	return mailer_normalize_secure_mode($secure) === 'ssl';
}

/**
 * Build an SMTP transport that honours the configured security mode.
 *
 * @param string     $host           SMTP host
 * @param int        $port           SMTP port
 * @param string     $secure         One of 'ssl', 'tls', 'none' (empty/unknown → none)
 * @param null|array $authenticators Optional SMTP authenticators (OAuth2)
 */
function mailer_build_esmtp_transport(string $host, int $port, string $secure, ?array $authenticators = null) : EsmtpTransport {
	require_once(CACTI_PATH_LIBRARY . '/CactiMailerTransport.php');

	$secure = mailer_normalize_secure_mode($secure);
	$tls    = mailer_secure_tls_flag($secure);

	if ($secure === 'tls') {
		return new CactiRequireTlsEsmtpTransport($host, $port, $tls, null, null, null, $authenticators);
	}

	if ($secure === 'none') {
		return new CactiNoTlsEsmtpTransport($host, $port, $tls, null, null, null, $authenticators);
	}

	// ssl: implicit TLS on connect
	return new CactiSmtpTransport($host, $port, $tls, null, null, null, $authenticators);
}

/**
 * function to send mails to users
 *
 * For contact parameters, they can accept arrays containing zero or more values in the forms of:
 *
 *     1. A comma delimited string:
 *
 *        'email@email.com,email2@email.com,email3@email.com'
 *
 *        Emails can also be as follows: "Your Name" <myemail@mydomain.com>, ...
 *
 *     2. An array of Emails and Names:
 *
 *     [
 *       'email1@email.com' => 'My email',
 *       'email2@email.com' => 'Your email',
 *       'email3@email.com' => 'Whose email'
 *     ];
 *
 *     3. An array of arrays with keys of 'email' and 'name':
 *
 *     [
 *       [
 *         'email' => 'email1@email.com',
 *         'name'  => 'My email'
 *       ],
 *       [
 *         'email' => 'email2@email.com',
 *         'name'  => 'Your email'
 *       ],
 *       [
 *         'email' => 'email3@email.com',
 *         'name'  => 'Whose email'
 *       ]
 *     ];
 *
 * The $from field will only use the first contact specified.
 *
 * If no contact is provided for $replyto then $from is used for that too.
 * If $from is empty, it will default to cacti@<server> or if no server name can
 * be found, it will use cacti@cacti.net.
 *
 * The $attachments parameter may either be a single string, or a list of attachments
 * either as strings or an array.  The array can have the following keys:
 *
 * filename    : name of the file to attach (display name for graphs)
 * display     : displayed name of the attachment
 * mime_type   : MIME type to be set against the attachment.  If blank or missing mailer will attempt to auto detect
 * attachment  : String containing attachment for image-based attachments (<GRAPH> or <GRAPH:#> activates graph mode
 *               and requires $body parameter is HTML containing one of those values)
 * inline      : Whether to attach 'inline' (default for graph mode) or as 'attachment' (default for all others)
 * encoding    : Encoding type, normally base64
 *
 * Sending is synchronous. A non-empty error after DATA may indicate an uncertain
 * handoff. Check the relay before retrying. Callers must authorize all recipients
 * and attachments in the current collector context.
 *
 * @param array|string      $from        Email/name to send from
 * @param array|string      $to          single or multiple contacts in array or string form
 * @param null|array|string $cc          none, single or multiple contacts
 * @param null|array|string $bcc         none, single or multiple contacts
 * @param null|array|string $replyto     none, single or multiple contacts
 * @param null|string       $subject     Message subject
 * @param null|string       $body        Message body, in HTML format
 * @param null|string       $body_text   Message body, in TEXT format
 * @param null|array|string $attachments Attachments to send
 * @param null|array        $headers     Custom headers
 * @param boolean           $html        Assume HTML format
 * @param boolean           $expandIds   Find log style xxx[nn] and expand to full names
 *
 * @return string Empty on success, otherwise a diagnostic for the caller.
 */
function mailer(array|string $from, array|string $to, null|array|string $cc = null,
	null|array|string $bcc = null, null|array|string $replyto = null, null|string $subject = null,
	null|string $body = null, null|string $body_text = null, null|array|string $attachments = [],
	null|array $headers = [], bool $html = true, bool $expandIds = false) : string {
	global $config, $mail_methods;

	// A deployment may have an autoloader generated from a different
	// composer.lock (or no vendor tree at all).  Fail gracefully instead of
	// turning a notification attempt into a fatal error.
	if (!class_exists(Mailer::class) || !class_exists(Email::class)) {
		return __('Composer mail dependencies are missing or stale. Run composer install and try again.');
	}

	$start_time = microtime(true);

	// Set a reasonable timeout of 5 seconds
	$timeout = intval(read_config_option('settings_smtp_timeout'));

	if (empty($timeout) || $timeout < 0 || $timeout > 300) {
		$timeout = 5;
	}

	$how = read_config_option('settings_how');

	if ($how < 0 || $how > 3) {
		$how = 0;
	}

	if ($how == 0) {
		$transport = Transport::fromDsn('native://default');
	} elseif ($how == 1) {
		$sendmail  = trim((string) read_config_option('settings_sendmail_path'));
		$command   = ($sendmail != '' ? $sendmail : '/usr/sbin/sendmail') . ' -oi -t';
		$transport = Transport::fromDsn('sendmail://default?command=' . rawurlencode($command));
	} else {
		$oauth  = $how == 3;
		$prefix = $oauth ? 'settings_oauth2_' : 'settings_smtp_';
		$host   = (string) read_config_option($prefix . 'host');
		$port   = (int) read_config_option($prefix . 'port');
		$secure = mailer_normalize_secure_mode((string) read_config_option($prefix . 'secure'));
		$curl   = ($config['smtp_transport'] ?? 'symfony') === 'curl';

		if ($curl) {
			require_once CACTI_PATH_LIBRARY . '/CactiCurlSmtpTransport.php';

			$error = CactiCurlSmtpTransport::check($secure, $oauth);

			if ($error !== '') {
				return __('SMTP error: ') . $error;
			}
		}

		if ($oauth) {
			$clientId     = read_config_option('settings_oauth2_client_id');
			$clientSecret = read_config_option('settings_oauth2_client_secret');
			$tenantId     = read_config_option('settings_oauth2_tenant_id');
			$refreshToken = read_config_option('settings_oauth2_refresh_token');

			if ($refreshToken == '') {
				return __('No OAuth2 refresh token is specified. Configure OAuth2 correctly.');
			}

			require_once(CACTI_PATH_LIBRARY . '/CactiOAuth.php');

			$providerName = read_config_option('settings_oauth2_provider');
			$params       = [
				'clientId'     => $clientId,
				'clientSecret' => $clientSecret,
			];

			if ($providerName == 'azure') {
				$params['tenantId'] = (string) $tenantId;
			}

			$provider = CactiOAuth::getProvider($providerName, $params);

			if ($provider === null) {
				return __('Unsupported OAuth2 provider: %s', $providerName);
			}

			try {
				$accessToken = $provider->getAccessToken('refresh_token', [
					'refresh_token' => $refreshToken,
				]);
			} catch (\Throwable $e) {
				return __('OAuth2 token refresh failed: %s', $e->getMessage());
			}

			$username = (string) read_config_option('settings_oauth2_from_email');
			$password = $accessToken->getToken();
		} else {
			$username = (string) read_config_option('settings_smtp_username');
			$password = $username !== '' ? (string) read_config_option('settings_smtp_password') : '';
		}

		if ($curl) {
			$transport = new CactiCurlSmtpTransport($host, $port, $secure, $timeout, $username, $password, $oauth);
		} else {
			$transport = mailer_build_esmtp_transport($host, $port, $secure, $oauth ? [new XOAuth2Authenticator()] : null);
			$stream    = $transport->getStream();

			if ($stream instanceof SocketStream) {
				$stream->setTimeout((float) $timeout);
			}

			if ($username !== '') {
				$transport->setUsername($username);
				$transport->setPassword($password);
			}
		}
	}

	require_once CACTI_PATH_LIBRARY . '/CactiMailer.php';

	$mail = CactiMailer::prepare($from, $to, $cc, $bcc, $replyto, $subject ?? '', $body ?? '', $body_text ?? '',
		$attachments, $headers ?? [], $html, $expandIds);

	if (is_string($mail)) {
		return $mail;
	}

	[$fromText, $toText, $ccText, $subject] = $mail->logDetails();
	$emailMessage                           = new Email();

	try {
		$mail->render($emailMessage);
	} catch (Throwable $e) {
		return __('Error attaching file: %s', $e->getMessage());
	}

	$error = '';

	try {
		(new Mailer($transport))->send($emailMessage);
		$result = true;
	} catch (TransportExceptionInterface $e) {
		$result = false;
		$error  = $e->getMessage();
	}

	$method   = $mail_methods[intval($how)];
	$rtype    = $result ? 'INFO' : 'WARNING';
	$rmsg     = $result ? 'successfully sent' : 'failed';
	$end_time = microtime(true);

	if ($error != '') {
		$message = sprintf("%s: Mail %s via %s from '%s', to '%s', cc '%s', and took %2.2f seconds, Subject '%s'%s",
			$rtype, $rmsg, $method, $fromText, $toText, $ccText, ($end_time - $start_time), $subject,
			", Error: $error");
	} else {
		$message = sprintf("%s: Mail %s via %s from '%s', to '%s', cc '%s', and took %2.2f seconds, Subject '%s'",
			$rtype, $rmsg, $method, $fromText, $toText, $ccText, ($end_time - $start_time), $subject);
	}

	cacti_log($message, false, 'MAILER');

	if ($result == false) {
		$backtrace = cacti_debug_backtrace($rtype, false, false);

		if ($backtrace != '') {
			cacti_log($backtrace, false, 'MAILER');
		}
	}

	return $error;
}

function record_mailer_error(string $retError, string $mailError) : mixed {
	$errorInfo = empty($retError) ? $mailError : $retError;
	cacti_log('ERROR: ' . $errorInfo, false, 'CMDPHP MAILER');
	cacti_debug_backtrace('MAILER ERROR');

	return $errorInfo;
}

function add_email_details(array $emails, bool &$result, callable $addFunc) : string {
	$arrText = [];

	foreach ($emails as $e) {
		if (!empty($e['email'])) {
			$address = $e['email'];

			/* Sendmail accepts a bare local address (e.g. "root") and appends
			 * the local host itself. Symfony's Address requires a domain, so
			 * qualify the address the same way rather than rejecting it. */
			if (!str_contains($address, '@')) {
				$host    = gethostname();
				$address = $address . '@' . ($host !== false ? $host : 'localhost');
			}

			try {
				$result = $addFunc($address, $e['name']);
			} catch (\InvalidArgumentException $ex) {
				// new Address() rejects malformed recipients (including RfcComplianceException); surface it as an error string
				$result = false;

				return 'Bad email format: ' . $e['email'] . ' - ' . $ex->getMessage();
			}

			if (!$result) {
				return '';
			}

			$arrText[] = create_emailtext($e);
		} elseif (!empty($e['name'])) {
			$result = false;

			return 'Bad email format, name but no address: ' . $e['name'];
		}
	}

	return implode(',', $arrText);
}

function parse_email_details(mixed $emails, int $max_records = 0, array $details = []) : array {
	if (!is_array($emails)) {
		$emails = [$emails];
	}

	$update = [];

	foreach ($emails as $address => $check_email) {
		if (is_string($address) && str_contains($address, '@') && !is_array($check_email)) {
			// address => name
			$check_email = [$address, $check_email];
		}

		if (!empty($check_email)) {
			if (!is_array($check_email)) {
				$emails = split_email_list((string) $check_email);

				foreach ($emails as $email) {
					$email_array = split_emaildetail($email);

					$details[$email_array['email']] = $email_array;
				}
			} else {
				$has_name  = array_key_exists('name', $check_email);
				$has_email = array_key_exists('email', $check_email);

				if ($has_name || $has_email) {
					$name  = $has_name ? $check_email['name'] : '';
					$email = $has_email ? $check_email['email'] : '';
				} else {
					$name  = array_key_exists(1, $check_email) ? $check_email[1] : '';
					$email = array_key_exists(0, $check_email) ? $check_email[0] : '';
				}

				$email = mb_strtolower((string) $email);

				$details[$email] = ['name' => (string) $name, 'email' => $email];
			}
		}
	}

	if ($max_records === 1) {
		$detail  = reset($details);
		$results = is_array($detail) ? $detail : [];
	} elseif ($max_records !== 0 && $max_records < count($details)) {
		$results = [];

		foreach ($details as $d) {
			$results[] = $d;
			$max_records--;

			if ($max_records === 0) {
				break;
			}
		}
	} else {
		$results = $details;
	}

	return $results;
}

/**
 * split_email_list - splits a comma separated list of addresses, ignoring
 * commas inside double quotes or angle brackets
 *
 * @return string[]
 */
function split_email_list(string $emails) : array {
	$list    = [];
	$current = '';
	$quoted  = false;
	$depth   = 0;
	$length  = strlen($emails);

	for ($i = 0; $i < $length; $i++) {
		$char = $emails[$i];

		if ($char === '"' && ($i === 0 || $emails[$i - 1] !== '\\')) {
			$quoted = !$quoted;
		} elseif (!$quoted && $char === '<') {
			$depth++;
		} elseif (!$quoted && $char === '>' && $depth > 0) {
			$depth--;
		} elseif (!$quoted && $depth === 0 && $char === ',') {
			$list[]  = $current;
			$current = '';

			continue;
		}

		$current .= $char;
	}

	$list[] = $current;

	return $list;
}

function split_emaildetail(mixed $email) : array {
	$rname = '';
	$rmail = '';

	if (!is_array($email)) {
		$email = trim($email);
	}

	/**
	 * Handle the special case where sendmail is being used
	 * without an email domain
	 */
	if (!is_array($email) && !str_contains($email, '@')) {
		return ['name' => '', 'email' => $email];
	}

	/**
	 * Handle the case where the Email is a string, but may
	 * include the name at the beginning of the Email.
	 */
	if (!is_array($email) && str_contains($email, '@')) {
		if (str_contains($email, '<')) {
			// Line breaks never belong in an address or a display name
			$email = str_replace(["\r", "\n"], '', $email);
			$open  = (int) strpos($email, '<');
			$close = strpos($email, '>', $open);

			$rname = trim(str_replace(['"', "'"], '', substr($email, 0, $open)));
			$email = trim(substr($email, $open + 1, $close === false ? null : $close - $open - 1));
		}
	}

	if (!is_array($email)) {
		/**
		 * Borrowing EAI validation from the HTML email input specification.
		 *
		 * @see https://html.spec.whatwg.org/#e-mail-state-(type=email)
		 * @see https://en.wikipedia.org/wiki/International_email
		 */
		$sPattern = '/^[-\p{L}\p{N}\p{M}.!#$%&\'*+\/=?^_`{|}~]+@[\p{L}\p{N}\p{M}](?:[\p{L}\p{N}\p{M}-]{0,61}' .
			'[\p{L}\p{N}\p{M}])?(?:\.[\p{L}\p{N}\p{M}]' .
			'(?:[-\p{L}\p{N}\p{M}]{0,61}[\p{L}\p{N}\p{M}])?)*$/usD';

		$valid = preg_match($sPattern, $email);

		if ($valid) {
			$rmail = $email;
		}
	} else {
		$rmail = $email[0];
		$rname = $email[1];
	}

	return ['name' => $rname, 'email' => mb_strtolower($rmail)];
}

function create_emailtext(array $e) : string {
	if (empty($e['email'])) {
		$text = '';
	} else {
		if (empty($e['name'])) {
			$text = $e['email'];
		} else {
			$text = $e['name'] . ' <' . $e['email'] . '>';
		}
	}

	return $text;
}

function ping_mail_server(string $host, int $port, string $user, string $password, int $timeout = 10, string $secure = 'none') : mixed {
	$results   = true;
	$transport = null;

	try {
		$transport = mailer_build_esmtp_transport($host, $port, $secure);
		$stream    = $transport->getStream();

		if ($stream instanceof SocketStream) {
			$stream->setTimeout((float) $timeout);
		}

		if ($user != '') {
			$transport->setUsername($user);
			$transport->setPassword($password);
		}

		$transport->start();
	} catch (TransportExceptionInterface $e) {
		$results = __('SMTP error: ') . $e->getMessage();
		cacti_log($results);
	} finally {
		if ($transport instanceof EsmtpTransport) {
			$transport->stop();
		}
	}

	return $results;
}

function email_test() : void {
	global $mail_methods;

	$message =  __('This is a test message generated from Cacti.  This message was sent to test the configuration of your Mail Settings.') . '<br><br>';
	$message .= __('Your email settings are currently set as follows') . '<br><br>';
	$message .= '<b>' . __('Method') . '</b>: ';

	print __('Checking Configuration...<br>');

	$ping_results = true;
	$how          = read_config_option('settings_how');
	$mail         = '';

	if ($how < 0 || $how > 3) {
		$how = 0;
	}

	if ($how == 0) {
		$mail = __('PHP\'s Mailer Class');
	} elseif ($how == 1) {
		$mail     = __('Sendmail') . '<br><b>' . __('Sendmail Path') . '</b>: ';
		$sendmail = read_config_option('settings_sendmail_path');
		$mail .= htmle($sendmail);
	} elseif ($how == 3) {
		$mail = $mail_methods[3];
	} elseif ($how == 2) {
		print __('Method: SMTP') . '<br>';
		$mail          = __('SMTP') . '<br>';
		$smtp_host     = (string) read_config_option('settings_smtp_host');
		$smtp_port     = intval(read_config_option('settings_smtp_port'));
		$smtp_username = (string) read_config_option('settings_smtp_username');
		$smtp_password = (string) read_config_option('settings_smtp_password');
		$smtp_secure   = (string) read_config_option('settings_smtp_secure');
		$smtp_timeout  = intval(read_config_option('settings_smtp_timeout'));

		$mail .= '<b>' . __('Device') . '</b>: ' . htmle($smtp_host) . '<br>';
		$mail .= '<b>' . __('Port') . "</b>: $smtp_port<br>";

		if ($smtp_username != '' && $smtp_password != '') {
			$mail .= '<b>' . __('Authentication') . '</b>: true<br>';
			$mail .= '<b>' . __('Username') . '</b>: ' . htmle($smtp_username) . '<br>';
			$mail .= '<b>' . __('Password') . '</b>: (' . __('Not Shown for Security Reasons') . ')<br>';
			$mail .= '<b>' . __('Security') . '</b>: ' . htmle($smtp_secure) . '<br>';
		} else {
			$mail .= '<b>' . __('Authentication') . '</b>: false<br>';
		}

		if (read_config_option('settings_ping_mail') == 0) {
			$ping_results = ping_mail_server($smtp_host, $smtp_port, $smtp_username, $smtp_password, $smtp_timeout, $smtp_secure);

			if ($ping_results != 1) {
				// htmle() returns '' for a server reply that is not UTF-8
				$ping_results = mb_scrub((string) $ping_results, 'UTF-8');
			}

			print __('Ping Results:') . ' ' . ($ping_results == 1 ? __('Success') : htmle($ping_results)) . '<br>';

			if ($ping_results != 1) {
				$mail .= '<b>' . __('Ping Results') . '</b>: ' . htmle($ping_results) . '<br>';
			} else {
				$mail .= '<b>' . __('Ping Results') . '</b>: ' . __('Success') . '<br>';
			}
		} else {
			$ping_results = 1;
			$mail .= '<b>' . __('Ping Results') . '</b>: ' . __('Bypassed') . '<br>';
		}
	}

	$message .= $mail;
	$message .= '<br>';

	$errors = '';

	if ($ping_results == 1) {
		print __('Creating Message Text...') . '<br><br>';
		print '<center><table><tr><td>';
		print "<table style='width:100%;'><tr><td>$message</td></tr></table></td></tr></table></center><br>";
		print __('Sending Message...') . '<br><br>';

		$global_alert_address = (string) read_config_option('settings_test_email');

		$errors = send_mail($global_alert_address, subject: __('Cacti Test Message'), body: $message, html: true);

		if ($errors == '') {
			$errors = __('Success!');
		} else {
			// Show the error as text, but keep the plain line breaks and emphasis of Cacti's own messages
			$errors = preg_replace('~&lt;(/?(?:b|br|i))&gt;~', '<$1>', htmle(mb_scrub($errors, 'UTF-8')));
		}
	} else {
		print __('Message Not Sent due to ping failure.') . '<br><br>';
	}

	print '<center><table><tr><td>';
	print "<table><tr><td>$errors</td></tr></table></td></tr></table></center>";
}

/**
 * gethostbyaddr_wtimeout - This function provides a good method of performing
 * a rapid lookup of a DNS entry for a host so long as you don't have to look far.
 *
 * @param string $ip      The IP Address
 * @param string $dns     The DNS Server to use
 * @param int    $timeout The timeout in milliseconds
 */
function get_dns_from_ip(string $ip, string $dns, int $timeout = 1000) : string {
	// random transaction number (for routers etc to get the reply back)
	$data = random_int(10, 99);

	// create request header
	$data .= "\1\0\0\1\0\0\0\0\0\0";

	// split IP into octets
	$octets = explode('.', $ip);

	// perform a quick error check
	if (cacti_count($octets) != 4) {
		return 'ERROR';
	}

	// needs a byte to indicate the length of each segment of the request
	for ($x = 3; $x >= 0; $x--) {
		switch (strlen($octets[$x])) {
			case 1: // 1 byte long segment
				$data .= "\1";

				break;
			case 2: // 2 byte long segment
				$data .= "\2";

				break;
			case 3: // 3 byte long segment
				$data .= "\3";

				break;
			default: // segment is too big, invalid IP
				return 'ERROR';
		}

		// and the segment itself
		$data .= $octets[$x];
	}

	// and the final bit of the request
	$data .= "\7in-addr\4arpa\0\0\x0C\0\1";

	// create UDP socket, an IPv6 server address needs brackets
	$handle = @fsockopen('udp://' . cacti_format_ipv6_colon($dns), 53);

	if ($handle === false) {
		return $ip;
	}

	@stream_set_timeout($handle, intval(floor($timeout / 1000)), ($timeout * 1000) % 1000000);
	@stream_set_blocking($handle, true);

	// send our request (and store request size so we can cheat later)
	$requestsize = @fwrite($handle, $data);

	/* The size is used as the offset the reply is parsed from. A failed write
	 * returns false, which reads as offset zero and would parse the response
	 * from the wrong place rather than report that nothing was sent. */
	if ($requestsize === false) {
		@fclose($handle);

		return $ip;
	}

	// get the response
	$response = @fread($handle, 1000);

	// check to see if it timed out
	$info = @stream_get_meta_data($handle);

	// close the socket
	@fclose($handle);

	if ($info['timed_out']) {
		return 'timed_out';
	}

	// more error handling
	if ($response == '') {
		return $ip;
	}

	$host = get_dns_parse_ptr_response($response, $requestsize);

	if ($host !== '') {
		return $host;
	}

	// error - return the hostname
	return cacti_strtoupper($ip);
}

/**
 * Extracts the hostname from the reply to a reverse (PTR) DNS query. The
 * reply echoes the query ahead of its answer, so the answer is located from
 * the size of the query rather than by walking the question section.
 *
 * @param string $response    The raw DNS reply
 * @param int    $requestsize The size of the query that was sent
 *
 * @return string The upper cased hostname, or '' when the reply carries no usable PTR answer
 */
function get_dns_parse_ptr_response(string $response, int $requestsize) : string {
	$length = strlen($response);

	/* The answer is a 2 byte compressed NAME followed by TYPE, CLASS, TTL and
	 * RDLENGTH. Error replies such as REFUSED or SERVFAIL can be shorter than
	 * the query and carry no answer at all. */
	if ($length < $requestsize + 12) {
		return '';
	}

	$answer = unpack('ntype/nclass/Nttl/nrdlength', substr($response, $requestsize + 2, 10));

	if ($answer === false || $answer['type'] != 12) {
		return '';
	}

	// bound the hostname to the declared RDATA so a truncated record cannot borrow bytes from the next one
	$host     = '';
	$position = $requestsize + 12;
	$end      = $position + $answer['rdlength'];

	if ($end > $length) {
		return '';
	}

	$segment = $position;

	while ($position < $end) {
		$len = ord($response[$position]);

		// null terminated, return the hostname without the trailing '.'
		if ($len == 0) {
			return cacti_strtoupper(substr($host, 0, -1));
		}

		/* the two top bits mark a compression pointer: the rest of the name
		 * stands earlier in the reply. A pointer must lead back before the
		 * part that holds it, so the loop always ends */
		if ($len >= 0xC0 && $position + 1 < $end) {
			$pointer = (($len & 0x3F) << 8) | ord($response[$position + 1]);

			if ($pointer >= $segment) {
				return '';
			}

			$segment  = $pointer;
			$position = $pointer;
			$end      = $length;

			continue;
		}

		// labels are at most 63 bytes
		if ($len > 63 || $position + 1 + $len > $end) {
			return '';
		}

		$host .= substr($response, $position + 1, $len) . '.';
		$position += $len + 1;
	}

	return '';
}

function poller_maintenance() : void {
	$command_string = cacti_escapeshellcmd((string) read_config_option('path_php_binary'));

	// If its not set, just assume its in the path
	if (empty($command_string) || trim($command_string) == '') {
		$command_string = 'php';
	}

	$extra_args = ' -q ' . cacti_escapeshellarg(CACTI_PATH_BASE . '/poller_maintenance.php');

	exec_background($command_string, $extra_args);
}

function clog_admin() : bool {
	if (!isset($_SESSION['sess_clog_level'])) {
		clog_authorized();
	}

	if ($_SESSION['sess_clog_level'] == CLOG_PERM_ADMIN) {
		return true;
	} else {
		return false;
	}
}

function clog_authorized() : bool {
	if (!isset($_SESSION['sess_clog_level'])) {
		if (isset($_SESSION[SESS_USER_ID])) {
			if (is_realm_allowed(18)) {
				$_SESSION['sess_clog_level'] = CLOG_PERM_ADMIN;
			} else {
				if (is_realm_allowed(19)) {
					$_SESSION['sess_clog_level'] = CLOG_PERM_USER;
				} else {
					$_SESSION['sess_clog_level'] = CLOG_PERM_NONE;
				}
			}
		} else {
			$_SESSION['sess_clog_level'] = CLOG_PERM_NONE;
		}
	}

	if ($_SESSION['sess_clog_level'] == CLOG_PERM_USER) {
		return true;
	}

	if ($_SESSION['sess_clog_level'] == CLOG_PERM_ADMIN) {
		return true;
	} else {
		return false;
	}
}

function cacti_debug_backtrace(string $entry = '', bool $html = false, bool $record = true, int $limit = 0, int $skip = 0) : mixed {
	$skip  = $skip >= 0 ? $skip : 1;
	$limit = $limit > 0 ? ($limit + $skip) : 0;

	$callers = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $limit);

	while ($skip > 0) {
		array_shift($callers);
		$skip--;
	}

	$s = '';

	foreach ($callers as $c) {
		if (isset($c['line'])) {
			$line = '[' . $c['line'] . ']';
		} else {
			$line = '';
		}

		if (isset($c['file'])) {
			$file = str_replace(CACTI_PATH_BASE, '', $c['file']) . $line;
		} else {
			$file = $line;
		}

		$func = $c['function'] . '()';

		if (isset($c['class'])) {
			$func = $c['class'] . ($c['type'] ?? '') . $func;
		}

		$s = ($file != '' ? $file . ':' : '') . "$func" . (empty($s) ? '' : ', ') . $s;
	}

	if (!empty($s)) {
		$s = ' (' . $s . ')';
	}

	if ($record) {
		if ($html && CACTI_WEB) {
			print "<table style='width:100%;text-align:center;'><tr><td>$s</td></tr></table>\n";
		}

		cacti_log(trim("$entry Backtrace: " . clean_up_lines($s)), false, '');

		return true;
	} else {
		if (!empty($entry)) {
			return trim("$entry Backtrace: " . clean_up_lines($s));
		} else {
			return trim(clean_up_lines($s));
		}
	}
}
/**
 * calculate_percentiles - Given and array of numbers, calculate the Nth percentile,
 * optionally, return an array of numbers containing elements required for
 * a whisker chart.
 *
 * @param array $data       An array of data
 * @param mixed $percentile The Nth percentile to calculate.  By default 95th.
 * @param bool  $whisker    If whisker is true, an array of values will be returned
 *                          including 25th, median, 75th, and 90th percentiles.
 *
 * @return mixed Either the Nth percentile, the elements for a whisker chart,
 *               or false if there is insufficient data to determine.
 */
function calculate_percentiles(array $data, mixed $percentile = 95, bool $whisker = false) : mixed {
	if ($percentile > 0 && $percentile < 1) {
		$p = $percentile;
	} elseif ($percentile >= 1 && $percentile <= 100) {
		$p = $percentile * .01;
	} else {
		return false;
	}

	if ($whisker) {
		$tiles = [
			'25th' => 0.25,
			'50th' => 0.50,
			'75th' => 0.75,
			'90th' => 0.90,
			'95th' => 0.95,
		];
	} else {
		$tiles = [
			'custom' => $p
		];
	}

	$results  = [];
	$elements = cacti_sizeof($data);

	if ($elements == 0) {
		return false;
	}

	// sort the array to return
	sort($data);

	foreach ($tiles as $index => $p) {
		// calculate offsets into the array
		$allindex    = ($elements - 1) * $p;
		$intvalindex = intval(floor($allindex));
		$floatval    = $allindex - $intvalindex;

		if ($elements > $intvalindex + 1) {
			$ptile = $floatval * ($data[$intvalindex + 1] - $data[$intvalindex]) + $data[$intvalindex];
		} else {
			$ptile = $data[$intvalindex];
		}

		if ($index == 'custom') {
			return $ptile;
		} else {
			$results[$index] = $ptile;
		}
	}

	return $results;
}

function get_timeinstate(array $host, bool $return_as_date = false) : string {
	$interval = read_poller_interval();

	if ($host['availability_method'] == 0) {
		$time = 0;
	} elseif (isset($host['instate'])) {
		$time = $host['instate'];
	} elseif ($host['status_event_count'] > 0 && ($host['status'] == 1 || $host['status'] == 2 || $host['status'] == 5)) {
		$time = $host['status_event_count'] * $interval;
	} elseif (strtotime($host['status_rec_date']) < 943916400 && ($host['status'] == 0 || $host['status'] == 3)) {
		$time = $host['total_polls'] * $interval;
	} elseif (strtotime($host['status_rec_date']) > 943916400) {
		$time = time() - strtotime($host['status_rec_date']);
	} elseif ($host['snmp_sysUpTimeInstance'] > 0) {
		$time = $host['snmp_sysUpTimeInstance'] / 100;
	} else {
		$time = 0;
	}

	if ($time > 2E13) {
		$time = 0;
	}

	if (!$return_as_date) {
		return ($time > 0) ? get_daysfromtime($time) : __('N/A');
	}

	if ($time == 0) {
		return __('Since Install');
	} else {
		if (defined('CACTI_DATE_TIME_FORMAT')) {
			return date(CACTI_DATE_TIME_FORMAT, time() - $time);
		} else {
			return date('Y-m-d H:i:s', time() - $time);
		}
	}
}

function get_uptime(array $host, bool $return_as_date = false) : string {
	if (!$return_as_date) {
		return ($host['snmp_sysUpTimeInstance'] > 0) ? get_daysfromtime(intval($host['snmp_sysUpTimeInstance'] / 100)) : __('N/A');
	}

	if ($host['snmp_sysUpTimeInstance'] == 0) {
		return __('Unknown');
	} else {
		if (defined('CACTI_DATE_TIME_FORMAT')) {
			return date(CACTI_DATE_TIME_FORMAT, time() - intval($host['snmp_sysUpTimeInstance'] / 100));
		} else {
			return date('Y-m-d H:i:s', time() - intval($host['snmp_sysUpTimeInstance'] / 100));
		}
	}
}

function get_daysfromtime(mixed $time, bool $secs = false, string $pad = '', int $format = DAYS_FORMAT_SHORT, bool $all = false) : string {
	global $days_from_time_settings;

	// Work around stricter typing in PHP 8.1.2+
	if (is_float($time)) {
		$time = intval(ceil($time));
	}

	// Ensure we use an existing format or we'll end up with no text at all
	if (!isset($days_from_time_settings['text'][$format])) {
		$format = DAYS_FORMAT_SHORT;
	}

	$mods = $days_from_time_settings['mods'];
	$text = $days_from_time_settings['text'][$format];

	$result = '';

	foreach ($mods as $index => $mod) {
		if ($mod > 0 || $secs) {
			if ($time >= $mod) {
				if ($mod < 1 || !is_numeric($mod)) {
					$mod = 1;
				}

				$val   = sprintf('%s', floor($time / $mod));
				$time %= $mod;
			} else {
				$val   = 0;
			}

			if ($all || $val > 0) {
				$result .= padleft($pad, (string) $val, 2) . $text['prefix'] . $text[$index] . $text['suffix'];
				$all = true;
			}
		}
	}

	return trim($result, $text['suffix']);
}

function padleft(string $pad = '', string $value = '', int $min = 2) : string {
	$result = $value;

	while ($pad !== '' && strlen($result) < $min) {
		$result = $pad . $result;
	}

	return $result;
}

function get_classic_tabimage(string $text, bool $down = false) : mixed {
	global $dejavu_paths;

	$images = [
		false => 'tab_template_blue.gif',
		true  => 'tab_template_red.gif'
	];

	if ($text == '') {
		return false;
	}
	$text = cacti_strtolower($text);

	$possibles = [
		['DejaVuSans-Bold.ttf', 9, true],
		['DejaVuSansCondensed-Bold.ttf', 9, false],
		['DejaVuSans-Bold.ttf', 9, false],
		['DejaVuSansCondensed-Bold.ttf', 9, false],
		['DejaVuSans-Bold.ttf', 8, false],
		['DejaVuSansCondensed-Bold.ttf', 8, false],
		['DejaVuSans-Bold.ttf', 7, false],
		['DejaVuSansCondensed-Bold.ttf', 7, true],
	];

	$y         = 30;
	$x         = 44;
	$wlimit    = 72;
	$wrapsize  = 12;
	$font_path = '';

	if (file_exists(CACTI_PATH_IMAGES . '/' . $images[$down])) {
		foreach ($dejavu_paths as $dejavupath) {
			if (file_exists($dejavupath)) {
				$font_path = $dejavupath;

				break;
			}
		}

		$originalpath = getenv('GDFONTPATH');

		if ($font_path != '') {
			putenv('GDFONTPATH=' . $font_path);
		}

		$template = imagecreatefromgif(CACTI_PATH_IMAGES . '/' . $images[$down]);

		if ($template === false) {
			return false;
		}

		$w = imagesx($template);
		$h = imagesy($template);

		$tab = imagecreatetruecolor($w, $h);

		if ($tab === false) {
			return false;
		}

		imagecopy($tab, $template, 0, 0, 0, 0, $w, $h);

		$txcol = imagecolorat($tab, 0, 0);
		$lines = [];

		if ($txcol !== false) {
			imagecolortransparent($tab, $txcol);
		}

		$white         = imagecolorallocate($tab, 255, 255, 255);

		if ($white === false) {
			return false;
		}

		$ttf_functions = function_exists('imagettftext') && function_exists('imagettfbbox');

		if ($ttf_functions) {
			foreach ($possibles as $variation) {
				$font     = $variation[0];
				$fontsize = $variation[1];

				// if no wrapping is requested, or no wrapping is possible...
				if ((!$variation[2]) || ($variation[2] && !str_contains($text,' '))) {
					$bounds  = imagettfbbox($fontsize, 0, $font, $text);

					if ($bounds === false) {
						continue;
					}

					$w       = $bounds[4] - $bounds[0];
					$h       = $bounds[1] - $bounds[5];
					$realx   = $x - $w / 2 - 1;
					$lines[] = [$text, $font, $fontsize, $realx, $y];
					$maxw    = $w;
				} else {
					$texts = explode("\n", wordwrap($text, $wrapsize), 2);
					$line  = 1;
					$maxw  = 0;

					foreach ($texts as $txt) {
						$bounds  = imagettfbbox($fontsize, 0, $font, $txt);

						if ($bounds === false) {
							continue;
						}

						$w       = $bounds[4] - $bounds[0];
						$h       = $bounds[1] - $bounds[5];
						$realx   = $x - $w / 2 - 1;
						$realy   = $y - $h * $line + 3;
						$lines[] = [$txt, $font, $fontsize, $realx, $realy];

						if ($maxw < $w) {
							$maxw = $w;
						}

						$line--;
					}
				}

				if ($maxw < $wlimit) {
					break;
				}
			}
		} else {
			while ($text > '') {
				for ($fontid = 5; $fontid > 0; $fontid--) {
					$fontw = imagefontwidth($fontid);
					$fonth = imagefontheight($fontid);
					$realx = ($w - ($fontw * strlen($text))) / 2;
					$realy = ($h - $fonth - 5);

					// Since we can't use FreeType, lets use a fixed location
					$lines[] = [$text, $fontid, 0, $realx, $realy];

					if ($realx > 10 && $realy > 0) {
						break;
					}
				}

				if ($fontid == 0) {
					$spacer = strrpos($text,' ');

					if ($spacer === false) {
						$spacer = strlen($text) - 1;
					}
					$text = substr($text,0,$spacer);
				} else {
					break;
				}
			}
		}

		foreach ($lines as $line) {
			if ($ttf_functions) {
				imagettftext($tab, $line[2], 0, intval($line[3]), intval($line[4]), $white, (string) $line[1], $line[0]);
			} else {
				imagestring($tab, (int) $line[1], intval($line[3]), intval($line[4]), $line[0], $white);
			}
		}

		putenv('GDFONTPATH=' . $originalpath);

		imagetruecolortopalette($tab, true, 256);

		// generate the image an return the data directly
		ob_start();
		imagegif($tab);
		$image = ob_get_contents();
		ob_end_clean();

		return ('data:image/gif;base64,' . base64_encode((string) ($image ?: '')));
	} else {
		return false;
	}
}

function cacti_oid_numeric_format() : void {
	if (function_exists('snmp_set_oid_output_format')) {
		snmp_set_oid_output_format(SNMP_OID_OUTPUT_NUMERIC);
	} elseif (function_exists('snmp_set_oid_numeric_print')) {
		snmp_set_oid_numeric_print(SNMP_OID_OUTPUT_NUMERIC);
	}
}

function IgnoreErrorHandler(string $message, string $file = '', int $line = 0) : bool {
	global $snmp_error;

	$log_ignored_errors = read_config_option('log_ignored_errors');

	$snmp_ignore = [
		'No response from',
		'noSuchName',
		'No Such Object',
		'Error in packet',
		'This name does not exist',
		'End of MIB',
		'Timeout',
		'Unknown host',
		'Connection timed out',
		'Invalid object identifier',
		'Name or service not known',
		'USM generic error in file',
	];

	foreach ($snmp_ignore as $i) {
		if (stripos($message, $i) !== false) {
			$snmp_error = trim($message, "\\\n\t ");

			return true;
		}
	}

	$general_ignore = [
		'unable to read from socket',        // ping.php socket refusal
		'No route to host',                  // fsocketopen
		'A temporary server error occurred', // dns_get_record
		'Maximum execution time of',
		'transport read',
	];

	foreach ($general_ignore as $i) {
		if (stripos($message, $i) !== false) {
			$message = trim($message, "\\\n\t ");

			if ($log_ignored_errors) {
				cacti_log("ERROR: '$message' in $file:$line", false, 'IGNORE');
				cacti_debug_backtrace('IGNORE ERROR', false, true, 0, 1);
			}

			return true;
		}
	}

	return false;
}

/**
 * Attribute errors only to files within the resolved Cacti plugins directory.
 * The first directory below that root owns nested vendor/plugin directories.
 */
function cacti_error_plugin(string $file) : string {
	$root = realpath(CACTI_PATH_PLUGINS);
	$path = realpath($file);

	if ($root === false || $path === false) {
		return '';
	}

	$root           = str_replace('\\', '/', $root) . '/';
	$path           = str_replace('\\', '/', $path);
	$prefix_matches = DIRECTORY_SEPARATOR === '\\'
		? str_starts_with(strtolower($path), strtolower($root))
		: str_starts_with($path, $root);

	if (!$prefix_matches) {
		return '';
	}

	$relative  = substr($path, strlen($root));
	$separator = strpos($relative, '/');

	if ($separator === false) {
		return '';
	}

	$plugin = substr($relative, 0, $separator);

	return preg_match('/^[A-Za-z0-9_-]+$/D', $plugin) ? $plugin : '';
}

function CactiErrorHandler(int $level, string $message, string $file, int $line, array $context = []) : bool {
	global $phperrors;

	if (defined('IN_CACTI_INSTALL')) {
		return true;
	}

	if (IgnoreErrorHandler($message, $file, $line)) {
		return true;
	}

	// Honor the @ operator: PHP 8 sets error_reporting() to a non-zero bitmask
	// that excludes the suppressed level rather than to 0 as PHP 7 did.
	if (!(error_reporting() & $level)) {
		return true;
	}

	$plugin = cacti_error_plugin($file);
	$error  = 'Unknown error occurred';

	if ($level != null && isset($phperrors[$level])) {
		$error  = 'PHP ' . $phperrors[$level] . ($plugin != '' ? " in  Plugin '$plugin'" : '') . ": $message in file: $file  on line: $line";
	} else {
		$error  = 'PHP Unknown Error' . ($plugin != '' ? " in  Plugin '$plugin'" : '') . ": $message in file: $file  on line: $line";
	}

	switch ($level) {
		case E_COMPILE_ERROR:
		case E_CORE_ERROR:
		case E_ERROR:
		case E_PARSE:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR PARSE', false, true, 0, 1);

			if ($plugin != '') {
				api_plugin_disable_all($plugin);
				cacti_log("ERRORS DETECTED - DISABLING PLUGIN '$plugin'");

				if (debounce_run_notification('plugin_disabled:' . $plugin, 0)) {
					admin_email(__('Cacti System Warning'), __('Cacti disabled plugin %s due to the following error: %s!  See the Cacti logfile for more details.', $plugin, $error));
				}
			}

			break;
		case E_RECOVERABLE_ERROR:
		case E_USER_ERROR:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR', false, true, 0, 1);

			break;
		case E_COMPILE_WARNING:
		case E_CORE_WARNING:
		case E_USER_WARNING:
		case E_WARNING:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR WARNING', false, true, 0, 1);

			break;
		case E_NOTICE:
		case E_USER_NOTICE:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR NOTICE', false, true, 0, 1);

			break;
		default:
			cacti_log($error, false, 'ERROR');
			cacti_debug_backtrace('PHP ERROR', false, true, 0, 1);
	}

	return false;
}

function CactiShutdownHandler() : bool {
	global $phperrors;

	$phperrors ??= [
		E_ERROR              => 'ERROR',
		E_WARNING            => 'WARNING',
		E_PARSE              => 'PARSE',
		E_NOTICE             => 'NOTICE',
		E_CORE_ERROR         => 'CORE_ERROR',
		E_CORE_WARNING       => 'CORE_WARNING',
		E_COMPILE_ERROR      => 'COMPILE_ERROR',
		E_COMPILE_WARNING    => 'COMPILE_WARNING',
		E_USER_ERROR         => 'USER_ERROR',
		E_USER_WARNING       => 'USER_WARNING',
		E_USER_NOTICE        => 'USER_NOTICE',
		E_RECOVERABLE_ERROR  => 'RECOVERABLE_ERROR',
		E_DEPRECATED         => 'DEPRECATED',
		E_USER_DEPRECATED    => 'USER_DEPRECATED',
		E_ALL                => 'ALL'
	];

	$error = error_get_last();

	if (is_array($error)) {
		if (IgnoreErrorHandler($error['message'])) {
			return true;
		}

		switch ($error['type']) {
			case E_ERROR:
			case E_CORE_ERROR:
			case E_COMPILE_ERROR:
			case E_CORE_WARNING:
			case E_COMPILE_WARNING:
			case E_PARSE:
				$plugin = cacti_error_plugin($error['file']);

				if ($error['type'] != null && isset($phperrors[$error['type']])) {
					$message = 'PHP ' . $phperrors[$error['type']] .
						($plugin != '' ? " in  Plugin '$plugin'" : '') . ': ' . $error['message'] .
						' in file: ' . $error['file'] . ' on line: ' . $error['line'];
				} else {
					$message = 'PHP Unknown Error' .
						($plugin != '' ? " in  Plugin '$plugin'" : '') . ': ' . $error['message'] .
						' in file: ' . $error['file'] . ' on line: ' . $error['line'];
				}

				cacti_log($message, false, 'ERROR');
				cacti_debug_backtrace('PHP ERROR', false, true, 0, 1);

				if ($plugin != '') {
					api_plugin_disable_all($plugin);
					cacti_log("ERRORS DETECTED - DISABLING PLUGIN '$plugin'");

					if (debounce_run_notification('plugin_disabled:' . $plugin, 0)) {
						admin_email(__('Cacti System Warning'), __('Cacti disabled plugin %s due to the following error: %s!  See the Cacti logfile for more details.', $plugin, $message));
					}
				}

				return false;
		}
	}

	return true;
}

/**
 * enable_device_debug - Enables device debug for a device
 * if it is disabled.
 *
 * @param int $host_id The device id to search for
 */
function enable_device_debug(int $host_id) : bool {
	$device_debug = read_config_option('selective_device_debug', true);

	$devices = [];

	if ($device_debug != '') {
		$devices = array_map(intval(...), explode(',', $device_debug));
	}

	if (!in_array($host_id, $devices, true)) {
		$devices[]    = $host_id;
		$device_debug = implode(',', $devices);
		set_config_option('selective_device_debug', $device_debug, true);
	}

	return true;
}

/**
 * disable_device_debug - Disables device debug for a device
 * if it is enabled.
 *
 * @param int $host_id The device id to search for
 */
function disable_device_debug(int $host_id) : bool {
	$device_debug = read_config_option('selective_device_debug', true);

	if ($device_debug != '') {
		$devices      = explode(',', $device_debug);
		$devices      = array_diff($devices, [$host_id]);
		$device_debug = implode(',', $devices);
		set_config_option('selective_device_debug', $device_debug, true);
	}

	return true;
}

/**
 * is_device_debug_enabled - Determines if device debug is enabled
 * for a device.
 *
 * @param int $host_id The device id to search for
 */
function is_device_debug_enabled(int $host_id) : bool {
	$device_debug = read_config_option('selective_device_debug', true);
	$devices      = array_map(intval(...), explode(',', $device_debug));

	if (in_array($host_id, $devices, true)) {
		return true;
	} else {
		return false;
	}
}

/**
 * Calls a remote data collector using the specified poller ID and URL.
 *
 * This function retrieves data from a remote data collector by constructing
 * a URL based on the poller ID and hostname. It handles DNS resolution,
 * error handling, and logging for connectivity issues.
 *
 * @param int    $poller_id The ID of the poller to retrieve data for.
 * @param string $url       The URL path to append to the hostname for the request.
 * @param string $logtype   The log type for logging messages (default: 'WEBUI').
 *
 * @return mixed The response from the remote data collector, or false on failure.
 *
 * @throws Throwable If an error occurs during the Remote Agent request.
 */
function call_remote_data_collector(int $poller_id, string $url, string $logtype = 'WEBUI') : mixed {
	if (!str_starts_with($url, '/') || strpbrk($url, "\0\r\n") !== false) {
		cacti_log('ERROR: Rejected an invalid Remote Data Collector request path.', false, 'SECURITY');

		return false;
	}

	$hostname = db_fetch_cell_prepared('SELECT hostname
		FROM poller
		WHERE id = ?',
		[$poller_id]);
	$hostname = is_string($hostname) ? trim($hostname) : '';

	if ($hostname === '') {
		cacti_log(sprintf('ERROR: PollerID:%d has no Remote Data Collector hostname.', $poller_id), false, $logtype);

		return false;
	}

	$port_setting = trim((string) read_config_option('remote_agent_port'));
	$port         = '';

	if ($port_setting !== '') {
		$validated_port = filter_var($port_setting, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

		if ($validated_port === false) {
			cacti_log('ERROR: Remote Agent TCP port is invalid.', false, 'SECURITY');

			return false;
		}

		$port = ':' . $validated_port;
	}

	$normalized_host = trim($hostname, '[]');

	if (!is_ipaddress($normalized_host)) {
		if (filter_var($normalized_host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
			cacti_log(sprintf('ERROR: PollerID:%d has an invalid Remote Data Collector hostname.', $poller_id), false, 'SECURITY');

			return false;
		}

		$ipaddress = gethostbyname($hostname);

		if (!is_ipaddress($ipaddress)) {
			if (debounce_run_notification('poller_down:' . $poller_id)) {
				cacti_log(sprintf('WARNING: PollerID:%s has an invalid hostname:%s.  It is not reachable via DNS!', $poller_id, $hostname), false, $logtype);

				admin_email(__('Cacti System Warning'), __('WARNING: PollerID:%s has an invalid hostname:%s.  Is it not reachable via DNS!', $poller_id, $hostname));
			}

			return '';
		}
	}

	$target_ip = is_ipaddress($normalized_host) ? $normalized_host : $ipaddress;

	/* Refuse loopback and link-local targets - 169.254.169.254 is the cloud
	 * metadata endpoint - and other reserved ranges. RFC1918 private ranges are
	 * still allowed because distributed Data Collectors legitimately run on
	 * internal LANs. This closes SSRF to services on the Cacti host or network. */
	if ($target_ip === '' || filter_var($target_ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false) {
		cacti_log(sprintf('SECURITY: Refusing Remote Data Collector fetch for PollerID:%d to disallowed address %s.', $poller_id, $target_ip), false, 'SECURITY');

		return false;
	}

	$ca_file = trim((string) read_config_option('remote_agent_ca_file'));

	if (get_url_type() === 'https' && $ca_file !== '' && (!is_file($ca_file) || !is_readable($ca_file))) {
		cacti_log('ERROR: Remote Agent CA file is configured but is not a readable file.', false, 'SECURITY');

		return false;
	}

	/* Pin the outbound request to the IP we just validated. Leaving the hostname
	 * in the URL would let the OS resolve it a second time when the socket opens,
	 * so DNS rebinding could swap in a loopback/reserved address after the guard
	 * above. Connect to $target_ip and carry the hostname in the Host header and
	 * TLS peer_name so vhost routing and certificate checks still see the name. */
	$fgc_contextoption = get_default_contextoption(false, $normalized_host);

	$host_header = (filter_var($normalized_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $normalized_host . ']' : $normalized_host) . $port;

	if (isset($fgc_contextoption['http']['header'])) {
		$fgc_contextoption['http']['header'] .= 'Host: ' . $host_header . "\r\n";
	}

	$fgc_context  = stream_context_create($fgc_contextoption);
	$connect_host = filter_var($target_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $target_ip . ']' : $target_ip;

	$output = [];

	// register error handlers for the remote agent calls
	set_error_handler(
		function ($severity, $message, $file, $line): never {
			throw new ErrorException($message, $severity, $severity, $file, $line);
		}
	);

	$ra_start = microtime(true);

	try {
		$output = file_get_contents(
			get_url_type() . '://' . $connect_host . $port . $url,
			false,
			$fgc_context,
			0,
			REMOTE_AGENT_MAX_RESPONSE_BYTES + 1
		);

		if (version_compare(PHP_VERSION, '8.4.0', '>=')) {
			if (function_exists('http_get_last_response_headers')) {
				$http_response_header = http_get_last_response_headers();
			} else {
				$http_response_header = [];
			}
		}

		$status = remote_agent_http_status($http_response_header);

		if (!is_string($output) || strlen($output) > REMOTE_AGENT_MAX_RESPONSE_BYTES || $status === null || $status < 200 || $status >= 300) {
			cacti_log(sprintf('WARNING: Remote Data Collector %d returned an invalid, oversized, or non-success response.', $poller_id), false, $logtype);

			return false;
		}
	} catch (Throwable $e) {
		$ra_end = microtime(true);

		if (debounce_run_notification('poller_connect_down:' . $poller_id)) {
			cacti_log(sprintf('WARNING: Failed talking to Remote Data Collector \'%s\' after %0.2f seconds.  URL:\'%s:\', Error:\'%s:\'', $poller_id, ($ra_end - $ra_start), $url, $e->getMessage()), false, $logtype);
			admin_email(__('Cacti System Warning'), __("Failed to Contact Remote Agent %s\nReason: %s.\nSee Cacti Log for details.", $hostname, $e->getMessage()));
		}

		return false;
	} finally {
		restore_error_handler();
	}

	return $output;
}

/**
 * get_url_type - Determines if remote communications are over
 * http or https for remote services.
 *
 * @return string http or https
 */
function get_url_type() : string {
	if (read_config_option('force_https') == 'on') {
		return 'https';
	} else {
		return 'http';
	}
}

/**
 * get_default_contextoption - Sets default context options for self-signed SSL
 * related protocols if necessary. Allows plugins to add additional header information
 * to fulfill system setup related requirements like the usage of Web Single Login
 * cookies for example.
 *
 * @param mixed  $timeout   A numeric timeout value, or null if not set
 * @param string $peer_name Expected TLS certificate hostname
 *
 * @return array An array to a context
 */
function get_default_contextoption(mixed $timeout = false, string $peer_name = '') : array {
	if ($timeout === false) {
		$timeout = read_config_option('remote_agent_timeout');
	}

	if (!is_numeric($timeout) || empty($timeout) || $timeout <= 0) {
		$timeout = 5;
	}

	$protocol          = get_url_type();
	$fgc_contextoption = remote_agent_context_options(
		$protocol,
		(int) $timeout,
		read_config_option('remote_agent_verify_tls') !== 'off',
		trim((string) read_config_option('remote_agent_ca_file')),
		$peer_name
	);

	return api_plugin_hook_function('fgc_contextoption', $fgc_contextoption);
}

/**
 * repair_system_data_input_methods - This utility will repair
 * system data input methods when they are detected on the system
 */
function repair_system_data_input_methods(string $step = 'import') : void {
	$system_hashes = [
		'3eb92bb845b9660a7445cf9740726522', // Get SNMP Data
		'bf566c869ac6443b0c75d1c32b5a350e', // Get SNMP Data (Indexed)
		'80e9e4c4191a5da189ae26d0e237f015', // Get Script Data (Indexed)
		'332111d8b54ac8ce939af87a7eac0c06', // Get Script Server Data (Indexed)
	];

	$good_field_hashes = [
		'3eb92bb845b9660a7445cf9740726522' => [ // Get SNMP Data (1)
			'92f5906c8dc0f964b41f4253df582c38', // IP Address
			'012ccb1d3687d3edb29c002ea66e72da', // SNMP Version
			'32285d5bf16e56c478f5e83f32cda9ef', // SNMP Community
			'fc64b99742ec417cc424dbf8c7692d36', // SNMP Port
			'ad14ac90641aed388139f6ba86a2e48b', // SNMP Username
			'9c55a74bd571b4f00a96fd4b793278c6', // SNMP Password
			'20832ce12f099c8e54140793a091af90', // SNMP Authentication Protocol
			'c60c9aac1e1b3555ea0620b8bbfd82cb', // SNMP Privacy Passphrase
			'feda162701240101bc74148415ef415a', // SNMP Privacy Protocol
			'4276a5ec6e3fe33995129041b1909762'  // SNMP OID
		],
		'bf566c869ac6443b0c75d1c32b5a350e' => [ // Get SNMP Data (Indexed) (2)
			'617cdc8a230615e59f06f361ef6e7728', // IP Address
			'b5c23f246559df38662c255f4aa21d6b', // SNMP Version
			'acb449d1451e8a2a655c2c99d31142c7', // SNMP Community
			'c1f36ee60c3dc98945556d57f26e475b', // SNMP Port
			'f4facc5e2ca7ebee621f09bc6d9fc792', // SNMP Username
			'1cc1493a6781af2c478fa4de971531cf', // SNMP Password
			'2cf7129ad3ff819a7a7ac189bee48ce8', // SNMP Authentication Protocol
			'6b13ac0a0194e171d241d4b06f913158', // SNMP Privacy Passphrase
			'3a33d4fc65b8329ab2ac46a36da26b72', // SNMP Privacy Protocol
			'6027a919c7c7731fbe095b6f53ab127b', // Index Type
			'cbbe5c1ddfb264a6e5d509ce1c78c95f', // Index Value
			'e6deda7be0f391399c5130e7c4a48b28'  // Output Type ID
		],
		'80e9e4c4191a5da189ae26d0e237f015' => [ // Get Script Data (Indexed) 11
			'd39556ecad6166701bfb0e28c5a11108', // Index Type
			'3b7caa46eb809fc238de6ef18b6e10d5', // Index Value
			'74af2e42dc12956c4817c2ef5d9983f9', // Output Type ID
			'8ae57f09f787656bf4ac541e8bd12537'  // Output Value
		],
		'332111d8b54ac8ce939af87a7eac0c06' => [ // Get Script Server Data (Indexed) 12
			'172b4b0eacee4948c6479f587b62e512', // Index Type
			'30fb5d5bcf3d66bb5abe88596f357c26', // Index Value
			'31112c85ae4ff821d3b288336288818c', // Output Type ID
			'5be8fa85472d89c621790b43510b5043'  // Output Value
		]
	];

	foreach ($good_field_hashes as $hash => $field_hashes) {
		$data_input_id = db_fetch_cell_prepared('SELECT id FROM data_input WHERE hash = ?', [$hash]);

		if (!empty($data_input_id)) {
			$bad_hashes = db_fetch_assoc_prepared('SELECT *
				FROM data_input_fields
				WHERE hash NOT IN ("' . implode('","', $field_hashes) . '")
				AND hash != ""
				AND data_input_id = ?',
				[$data_input_id]);

			if (cacti_sizeof($bad_hashes)) {
				cacti_log(cacti_strtoupper($step) . ' NOTE: Repairing ' . cacti_sizeof($bad_hashes) . ' Damaged data_input_fields', false);

				foreach ($bad_hashes as $bhash) {
					$good_field_id = db_fetch_cell_prepared('SELECT id
						FROM data_input_fields
						WHERE hash != ?
						AND data_input_id = ?
						AND data_name = ?',
						[$bhash['hash'], $data_input_id, $bhash['data_name']]);

					if (!empty($good_field_id)) {
						cacti_log("Data Input ID $data_input_id Bad Field ID is " . $bhash['id'] . ', Good Field ID: ' . $good_field_id, false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

						cacti_log('Executing Data Input Data Check', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

						// Data Input Data
						$bad_mappings = db_fetch_assoc_prepared('SELECT *
							FROM data_input_data
							WHERE data_input_field_id = ?',
							[$bhash['id']]);

						if (cacti_sizeof($bad_mappings)) {
							cacti_log(cacti_strtoupper($step) . ' NOTE: Found ' . cacti_sizeof($bad_mappings) . ' Damaged data_input_fields', false);

							foreach ($bad_mappings as $mfid) {
								$good_found = db_fetch_cell_prepared('SELECT COUNT(*)
									FROM data_input_data
									WHERE data_input_field_id = ?
									AND data_template_data_id = ?',
									[$good_field_id, $mfid['data_template_data_id']]);

								if ($good_found > 0) {
									cacti_log('Good Found for ' . $mfid['data_input_field_id'] . ', Fixing', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

									db_execute_prepared('DELETE FROM data_input_data
										WHERE data_input_field_id = ?
										AND data_template_data_id = ?',
										[$mfid['data_input_field_id'], $mfid['data_template_data_id']]);
								} else {
									cacti_log('Good NOT Found for ' . $mfid['data_input_field_id'] . ', Fixing', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

									db_execute_prepared('UPDATE data_input_data
										SET data_input_field_id = ?
										WHERE data_input_field_id = ?
										AND data_template_data_id = ?',
										[$good_field_id, $mfid['data_input_field_id'], $mfid['data_template_data_id']]);
								}
							}
						} else {
							cacti_log('No Bad Data Input Data Records', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);
						}

						// Data Template RRD
						cacti_log('Executing Data Template RRD Check', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

						$bad_mappings = db_fetch_assoc_prepared('SELECT *
							FROM data_template_rrd
							WHERE data_input_field_id = ?',
							[$bhash['id']]);

						if (cacti_sizeof($bad_mappings)) {
							cacti_log(cacti_strtoupper($step) . ' NOTE: Found ' . cacti_sizeof($bad_mappings) . ' Damaged data_template_rrd', false);

							// Each row holds a single field id, so a damaged row is never also
							// the good row; repoint it rather than looking for a duplicate.
							foreach ($bad_mappings as $mfid) {
								cacti_log('Good NOT Found for ' . $mfid['data_input_field_id'] . ', Fixing', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);

								db_execute_prepared('UPDATE data_template_rrd
									SET data_input_field_id = ?
									WHERE data_input_field_id = ?
									AND id = ?',
									[$good_field_id, $mfid['data_input_field_id'], $mfid['id']]);
							}
						} else {
							cacti_log('No Bad Data Template RRD Records', false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);
						}

						db_execute_prepared('DELETE FROM data_input_fields WHERE hash = ?', [$bhash['hash']]);
					} elseif ($bhash['hash'] == '35637c344d84d8aa3a4dc50e4a120b3f') {
						$data_input_field_id = db_fetch_cell_prepared('SELECT *
							FROM data_input_fields
							WHERE hash = ?',
							['35637c344d84d8aa3a4dc50e4a120b3f']);

						if ($data_input_field_id > 0) {
							db_execute_prepared('DELETE FROM data_input_fields
								WHERE id = ?',
								[$data_input_field_id]);

							db_execute_prepared('DELETE FROM data_input_data
								WHERE data_input_field_id = ?',
								[$data_input_field_id]);
						}
					} else {
						cacti_log('WARNING: Could not find Cacti default matching hash for unknown system hash "' . $bhash['hash'] . '" for ' . $data_input_id . '.  No repair performed.');
					}
				}
			}
		} else {
			cacti_log("Could not find hash '" . $hash . "' for Data Input", false, 'WEBUI', POLLER_VERBOSITY_DEVDBG);
		}
	}
}

if (cacti_strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' && !function_exists('posix_kill')) {
	if (!defined('SIGTERM')) {
		define('SIGTERM', 15);
	}

	if (!defined('SIGKILL')) {
		define('SIGKILL', 9);
	}

	if (!defined('SIGHUP')) {
		define('SIGHUP', 1);
	}

	if (!defined('SIGINT')) {
		define('SIGINT', 2);
	}

	function posix_kill(int $pid, int $signal = SIGTERM) : bool {
		// Check if the process exists
		$checkProcessCmd = "powershell.exe -Command \"Get-Process -Id $pid -ErrorAction SilentlyContinue\"";
		$processExists   = trim((string) shell_exec($checkProcessCmd));

		if (!empty($processExists)) {
			if ($signal === 0) {
				return true;  // The process is running
			}

			if ($signal == SIGTERM || $signal == SIGINT || $signal == SIGKILL) {
				// Kill the process
				$killCmd = "powershell.exe -Command \"Stop-Process -Id $pid -Force\"";
				shell_exec($killCmd);

				return true;
			}

			if ($signal == SIGHUP) {
				cacti_log("WARNING: SIGHUP Signal for pid: $pid is not supported on Windows", false, 'POLLER');

				return false;
			} else {
				cacti_log("WARNING: Unknown Signal Number $signal in posix_kill", false, 'POLLER');

				return false;
			}
		} elseif ($signal === 0) {
			return false;
		} else {
			return true;
		}
	}
}

function is_ipaddress(string $ip_address = '') : bool {
	// An IPv6 address may carry a zone index (fe80::1%eth0), which filter_var()
	// does not accept: validate the address without it, and the zone as an
	// interface name or number.
	$has_zone = false;

	if (str_contains($ip_address, '%')) {
		[$ip_address, $zone_id] = explode('%', $ip_address, 2);

		if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $zone_id) !== 1) {
			return false;
		}

		$has_zone = true;
	}

	// check for ipv4/v6
	if (function_exists('filter_var')) {
		if (filter_var($ip_address, FILTER_VALIDATE_IP, $has_zone ? FILTER_FLAG_IPV6 : 0) !== false) {
			return true;
		} else {
			return false;
		}
	} elseif (inet_pton($ip_address) !== false) {
		return true;
	} else {
		return false;
	}
}

/**
 * date_time_format		create a format string for date/time
 *
 * @return string returns DateTime format
 */
function date_time_format() : string {
	return CactiDate::pattern();
}

function get_last_line(string $file) : string {
	$line   = '';
	$cursor = -1;

	$f = fopen($file, 'r');

	if ($f === false) {
		return '';
	}

	// Read backwards, skipping the newlines that end the file, up to the previous newline
	while (fseek($f, $cursor--, SEEK_END) === 0 && ($char = fgetc($f)) !== false) {
		if ($char !== "\r" && $char !== "\n") {
			$line = $char . $line;
		} elseif ($line !== '') {
			break;
		}
	}

	fclose($f);

	return $line;
}

function get_source_timestamp() : array {
	static $git_status = null;

	$parts = $git_status;

	if ($git_status === null) {
		$git_path = realpath(__DIR__ . '/../.git/logs/HEAD');

		if ($git_path !== false && file_exists($git_path)) {
			$line = get_last_line($git_path);

			if (preg_match('/([0-9a-z]{40}) ([0-9a-z]{40}) .* ([0-9]{10})/', $line, $matches)) {
				$parts = [
					intval($matches[3]),
					substr($matches[2], 0, 8),
				];
			}
		}
	}

	$parts ??= [0, 'UNKNOWN'];

	$git_status ??= $parts;

	return $parts;
}

function format_cacti_version(string $version, int $format = CACTI_VERSION_FORMAT_FULL) : string {
	if ($version === 'new_install') {
		$version = CACTI_VERSION . ($format == CACTI_VERSION_FORMAT_FULL ? '.0.0' : ''); // ($format == CACTI_VERSION_FORMAT_FULL) ? CACTI_VERSION_FULL : CACTI_VERSION;
	}

	$parts = explode('.', $version);

	if (count($parts) > 3) {
		if ($parts[3] == '-1') {
			$source = get_source_timestamp();
			// cacti_log('Source: ' . json_encode($source ?? '<null>'), false, 'DEBUG');
			$parts[3] = 99;
			$parts[4] = $source[0];
			$parts[5] = $source[1];
		}
	}

	if ($format != CACTI_VERSION_FORMAT_FULL) {
		$parts = array_slice($parts, 0, 3);
	}

	return implode('.', $parts);
}

function format_cacti_version_text(string $version) : string {
	$version = format_cacti_version($version);

	$parts = explode('.', $version);

	while (count($parts) < 5) {
		$parts[] = '0';
	}

	$mode = '';

	if ($parts[3] == '99') {
		$stamp = '';

		if ($parts[4] > 0) {
			$dateTime = new DateTime();
			$dateTime->setTimestamp(intval($parts[4]));
			$dateTime = $dateTime->format('Y-m-d H:i');

			if ($parts[5]) {
				$stamp = $parts[5] . ' @ ';
			}
			$stamp .= $dateTime;
		}
		$mode = __('- Dev %s', $stamp);
	} elseif ($parts[3] > '0') {
		$mode = __('- Beta %s', $parts[3]);
	}

	return trim(sprintf('%s.%s.%s %s', $parts[0], $parts[1], $parts[2], $mode));
}

/**
 * get_cacti_version - Generic function to get the cacti version
 *
 * @deprecated 1.3
 *
 * @return string The string version
 */
function get_cacti_version(bool $force = false) : string {
	cacti_log('WARNING: get_cacti_version() called, consider replacing with CACTI_VERSION', false, 'DEPRECIATED');
	cacti_debug_backtrace('CACTI WARNING', false, true, 0, 1);

	return CACTI_VERSION;
}

/**
 * get_cacti_db_version - Generic function to get the cacti version from the db
 *
 * @return string The string version
 */
function get_cacti_db_version(bool $force = false) : string {
	static $version = '';

	if ($version == '' || $force) {
		$version = trim(format_cacti_version(get_cacti_db_version_raw($force)));
	}

	return $version;
}

/**
 * get_cacti_db_version_raw - Generic function to get the cacti version from the db
 *
 * @return string The string version
 */
function get_cacti_db_version_raw(bool $force = false) : string {
	static $version = '';

	if ($version == '' || $force) {
		$version = trim(db_fetch_cell('SELECT cacti FROM version LIMIT 1'));
	}

	return $version;
}

/**
 * get_cacti_version_text - Return the cacti version text including beta moniker
 *
 * @return string The string version
 */
function get_cacti_version_text(bool $include_version = true, string $version = CACTI_VERSION_FULL) : string {
	$version_text = format_cacti_version_text($version);

	if ($include_version) {
		return trim(__('Version %s %s', $version_text, ''));
	} else {
		return $version_text;
	}
}

/**
 * get_cacti_cli_version() {
 *
 * @return string The version
 */
function get_cacti_cli_version(bool $include_db = true, string $version = CACTI_VERSION_FULL) : string {
	$version = get_cacti_version_text(false, $version);

	$dbversion = '';

	if ($include_db) {
		$dbversion = ' (DB: v' . get_cacti_db_version() . ')';
	}

	return $version . $dbversion;
}

/**
 * cacti_version_compare - Compare Cacti version numbers
 *
 * @return bool The result of the comparison
 */
function cacti_version_compare(string $version1, string $version2, string $operator = '>') : bool {
	if ($version1 == 'new_install') {
		$version1 = CACTI_VERSION;
	}

	// Compare the version parts as integers; the packed value of version_to_bits()
	// cannot hold every major and minor number
	$decVersion1 = version_to_parts($version1);
	$decVersion2 = version_to_parts($version2);

	switch ($operator) {
		case '<':
			if ($decVersion1 < $decVersion2) {
				return true;
			}

			break;
		case '<=':
			if ($decVersion1 <= $decVersion2) {
				return true;
			}

			break;
		case '>=':
			if ($decVersion1 >= $decVersion2) {
				return true;
			}

			break;
		case '>':
			if ($decVersion1 > $decVersion2) {
				return true;
			}

			break;
		case '=':
		case '==':
			if ($decVersion1 == $decVersion2) {
				return true;
			}

			break;
		case '<>':
		case '!=':
			if ($decVersion1 != $decVersion2) {
				return true;
			}

			break;
		default:
			return version_compare($version1, $version2, $operator);
	}

	return false;
}

function is_install_needed(mixed $version = null) : bool {
	$mode = '==';
	$db   = get_cacti_db_version();

	if ($version === null) {
		if (is_cacti_develop(CACTI_VERSION_FULL)) {
			$version = CACTI_DEV_VERSION;
			$mode    = '<';
		} else {
			$version = CACTI_VERSION_FULL;
		}
	}

	$version = format_cacti_version($version);
	$result  = (cacti_version_compare($db, $version, $mode));

	if (function_exists('log_install_medium')) {
		log_install_medium('step', "$result = (cacti_version_compare($db, $version, $mode)");
	}

	if ($mode == '==') {
		$vparts   = explode('.', $version);
		$nversion = implode('.', array_slice($vparts,0,3));

		if ($db == $nversion) {
			return false;
		} else {
			return !$result;
		}
	} else {
		return $result;
	}
}

/**
 * _cacti_version_parts - splits a version into its dotted parts
 *
 * Internal helper shared by is_cacti_develop() and is_cacti_release().  Each
 * call reads the version afresh; neither caller caches the result.
 *
 * @param mixed $version The version to split, or null for the running version
 *
 * @return array The dotted parts of the formatted version
 */
function _cacti_version_parts(mixed $version) : array {
	return explode('.', $version === null ? CACTI_VERSION_FULL : format_cacti_version($version));
}

function is_cacti_develop(mixed $version = null) : bool {
	$parts = _cacti_version_parts($version);

	return (count($parts) > 3 && $parts[3] == '99');
}

function is_cacti_release(mixed $version = null) : bool {
	$parts = _cacti_version_parts($version);

	return ((count($parts) < 4) || ($parts[3] == '0'));
}

/**
 * Converts version to decimal
 *
 * @deprecated 1.3.0 Use version_to_bits instead
 *
 * @param string  $version Version to convert
 * @param int     $length  Length of output
 * @param boolean $hex     Convert to hex
 *
 * @phpstan-return ($hex is true ? string : int)
 */
function version_to_decimal(string $version, int $length = 9, bool $hex = true) : int|string {
	return version_to_bits($version, $hex);
}

/**
 * Splits a version string into its five numeric sections
 *
 * vMajor.Minor.Reversion.Patch.Timestamp
 *
 * This function calls `format_cacti_version()`
 *
 * @param string $version The version to be split
 *
 * @return int[]
 *
 * @depends format_cacti_version
 */
function version_to_parts(string $version) : array {
	$numbers = [0, 0, 0, 0, 0];
	$length  = 5;

	// Do we have a version that isn't 'unknown'
	if ($version !== 'Unknown') {
		// Format the version and explode it
		// and find the total number of parts
		$txtVersion = format_cacti_version($version);
		$parts      = explode('.', $txtVersion);

		// If we have no version, lets assume
		// we are starting with the DEV one
		if (cacti_sizeof($parts) == 0) {
			$parts = explode(',', CACTI_DEV_VERSION);
		}

		// If we have too many parts, then we
		// need to trim the fat down
		if (cacti_sizeof($parts) > $length) {
			$parts = array_slice($parts, 0, $length);
		}

		// If we have too few parts, then we
		// need to add in missing parts which
		// consist of the number 9 repeated
		// by the section
		while (cacti_sizeof($parts) < $length) {
			$part_count  = cacti_sizeof($parts);
			$part_prefix = ($part_count < 3) ? '0' : '9';
			$part_length = ($part_count < 3) ? 0 : $part_count;

			$parts[] = str_repeat($part_prefix, $part_length + 1);
		}

		// Set the starting section to 0
		$section = 0;

		// Loop through the sections
		while ($section < $length) {
			// obtain the current part of the version string
			$part = $parts[$section];

			if ($part == 'x') {
				// If the part is an x then assume its really a zero
				$part = 0;
			} elseif (is_numeric($part)) {
				// If the part is numeric, then we can just use that
				$part = intval($part);
			} elseif ($part != 'x' && $section == 2) {
				// If the part isn't numeric and we are on the 3rd
				// section, try and break it up as it might be a hex
				// string
				$major  = strlen($part) > 0 ? char_to_dec($part[0]) : '0';
				$minor  = strlen($part) > 1 ? char_to_dec($part[1]) : '0';

				if (empty($part[3])) {
					// If patch (fourth section) has no number, then we
					// can use the second char of this number
					$parts[3] = intval(str_repeat('9', 4)) + $minor;
				}
				$part = $major;
			}

			$numbers[$section] = intval($part);

			// Increase the section to look at
			$section++;
		}
	}

	return $numbers;
}

/**
 * Converts a version string to a decimal using
 * bit shifting to compress data
 *
 * @param string  $version The version to be converted
 * @param boolean $hex     Return the final decimal as hex
 *
 * @phpstan-return ($hex is true ? string : int)
 *
 * @depends version_to_parts
 */
function version_to_bits(string $version, $hex = false) : int|string {
	/*
	 * Bits is how many bits to shift that section of a
	 * version to the left within the integer.
	 *
	 * vMajor.Minor.Reversion.Patch.Timestamp
	 *
	 * The sections below the major use 57 bits, so the major
	 * has 6 bits of a signed integer; larger majors saturate
	 * instead of wrapping to a negative number.
	 */
	static $bits = [0, 4, 6, 15, 32];

	$parts    = version_to_parts($version);
	$parts[0] = min($parts[0], 63);
	$newver   = 0;

	foreach ($bits as $section => $bitwise) {
		$newver = ($newver << $bitwise) + $parts[$section];
	}

	// Do we have a valid hex value? If not, lets note it
	if (!ctype_xdigit("$newver")) {
		cacti_log('Invalid hex passed - ' . $newver . ' - ' . cacti_debug_backtrace('', false, false, 0, 1), false, 'WARNING');
	}

	$newver = (int) $newver;

	return $hex ? dechex($newver) : $newver;
}

function char_to_dec(string $part) : int {
	if (strlen($part) > 1) {
		$part = substr($part, -1);
	}

	return ord(cacti_strtoupper($part)) - ord('0');
}

/**
 * cacti_gethostinfo - obtains the dns information for a host
 */
function cacti_gethostinfo(string $hostname, mixed $type = DNS_ALL) : mixed {
	if ($hostname !== '') {
		return dns_get_record($hostname, $type);
	} else {
		return false;
	}
}

/**
 * cacti_gethostbyname - A ip/ipv6 replacement for php's gethostbyname function
 *
 * @return string The hostname
 */
function cacti_gethostbyname(string $hostname, mixed $type = '') : string {
	if ($type == '') {
		$type = DNS_A + DNS_AAAA;
	}

	if ($type != DNS_AAAA) {
		$host = gethostbyname($hostname);

		if ($host !== $hostname) {
			return $host;
		}
	}

	$return = cacti_gethostinfo($hostname, $type);

	if (cacti_sizeof($return)) {
		foreach ($return as $record) {
			if (!is_array($record) || !isset($record['type'])) {
				continue;
			}

			switch($record['type']) {
				case 'A':
					return $record['ip'] ?? $hostname;
				case 'AAAA':
					return $record['ipv6'] ?? $hostname;
			}
		}
	}

	return $hostname;
}

function get_nonsystem_data_input(int $data_input_id) : mixed {
	global $hash_system_data_inputs;

	return db_fetch_cell_prepared('SELECT id FROM data_input
		WHERE hash NOT IN ("' . implode('","', $hash_system_data_inputs) . '")
		AND id = ?',
		[$data_input_id]);
}

function get_rrdtool_version() : string {
	static $version = '';

	if ($version == '') {
		$version = str_replace('rrd-', '', str_replace('.x', '.0', (read_config_option('rrdtool_version') ?: read_default_config_option('rrdtool_version')) ?: '1.5.0'));
	}

	return $version;
}

function get_installed_rrdtool_version() : string|false {
	global $rrdtool_versions;
	static $version = null;

	if ($version === null) {
		$rrdtool = read_config_option('path_rrdtool');
		$version = false;

		if (!empty($rrdtool)) {
			if (CACTI_SERVER_OS == 'win32') {
				$shell = shell_exec(cacti_escapeshellarg(read_config_option('path_rrdtool')) . ' -v');
			} else {
				$shell = shell_exec(cacti_escapeshellarg(read_config_option('path_rrdtool')) . ' -v 2>&1');
			}

			if (preg_match('/^RRDtool ([0-9.]+) /', (string) ($shell ?? ''), $matches)) {
				$version = get_supported_rrdtool_version($matches[1], $rrdtool_versions);
			}
		}
	}

	return $version;
}

/**
 * Map an installed RRDtool release to the newest capability level supported
 * by Cacti.
 *
 * @param string $installed_version  The version reported by the RRDtool binary
 * @param array  $supported_versions Ordered map of supported versions to labels
 *
 * @return string|false The supported capability level, or false when the
 *                      installed release predates every supported version
 */
function get_supported_rrdtool_version(string $installed_version, array $supported_versions) : string|false {
	$version = false;

	foreach ($supported_versions as $supported_version => $label) {
		if (cacti_version_compare($supported_version, $installed_version, '<=')) {
			$version = $supported_version;
		}
	}

	return $version;
}

function get_md5_hash(string $path) : string {
	$md5 = 0;

	if (db_table_exists('poller_resource_cache')) {
		$md5 = db_fetch_cell_prepared('SELECT md5sum
			FROM poller_resource_cache
			WHERE `path` = ?',
			[$path]);
	}

	if (empty($md5)) {
		foreach ([$path, __DIR__ . '/../' . $path] as $file) {
			if (file_exists($file)) {
				$md5 = md5_file($file);

				break;
			}
		}

		if (empty($md5)) {
			cacti_log('Missing include file, unable to hash: ' . $path, false, 'WARN', POLLER_VERBOSITY_DEVDBG);
		}
	}

	return $md5;
}

function get_include_relpath(string $path, mixed $basePath = null) : string {
	$basePath ??= CACTI_PATH_BASE;

	$basePath = rtrim($basePath, '/') . '/';

	$npath = '';

	if (!empty($path)) {
		if (file_exists($path)) {
			$npath = str_replace($basePath, '', $path);
		} elseif (file_exists($basePath . $path)) {
			$npath = $path;
		}
	}

	return $npath;
}

/**
 * Returns the theme specific search locations for a file, in lookup order.
 *
 * @param string $path  The base path, with a trailing slash
 * @param string $theme The theme directory name
 *
 * @return array<int, string> Path + theme, include/themes + theme + path, include/themes + theme
 */
function get_theme_candidate_paths(string $path, string $theme) : array {
	$themePath = rtrim($theme, '/') . '/';

	return [$path . $themePath, 'include/themes/' . $themePath . $path, 'include/themes/' . $themePath];
}

/**
 * Returns the parent theme named in a theme's `parent` file.
 *
 * A child theme ships only the files it changes and inherits the rest from
 * its parent. The name read from disk builds include paths, so it must be a
 * plain theme directory name with a main.css and must not be the child
 * itself. Inheritance is a single level; a parent's own `parent` file is
 * never followed, which rules out chains and cycles.
 *
 * @param string $theme The child theme directory name
 *
 * @return string The parent theme name, or '' when there is none or it is invalid
 */
function get_theme_parent(string $theme) : string {
	static $parents = [];

	if (isset($parents[$theme])) {
		return $parents[$theme];
	}

	$parent     = '';
	$themes_dir = CACTI_PATH_INCLUDE . '/themes/';

	if (preg_match('/^[a-z0-9_-]+$/', $theme) && is_file($themes_dir . $theme . '/parent')) {
		$name = file_get_contents($themes_dir . $theme . '/parent', false, null, 0, 64);
		$name = trim($name === false ? '' : $name);

		if ($name !== $theme && preg_match('/^[a-z0-9_-]+$/', $name) && is_file($themes_dir . $name . '/main.css')) {
			$parent = $name;
		}
	}

	$parents[$theme] = $parent;

	return $parent;
}

/**
 * Returns a theme followed by the theme it inherits from, in lookup order.
 *
 * Plugins that ship a stylesheet per theme name can try each entry in turn,
 * so a child theme such as canvas picks up the plugin's midwinter.css when the
 * plugin has no canvas.css.  get_selected_theme() is unchanged and still
 * returns the theme name alone.
 *
 * Inheritance is a single level (see get_theme_parent()), so the list holds at
 * most two names.  A name that is not a plain theme directory name is dropped,
 * because callers build file paths from the result.
 *
 * @param string|null $theme The theme directory name.  Defaults to the selected theme.
 *
 * @return array<int, string> The theme, then its parent; empty when the theme name is invalid
 */
function get_theme_chain(string|null $theme = null) : array {
	if ($theme === null) {
		$theme = get_selected_theme();
	}

	if (!preg_match('/^[a-z0-9_-]+$/', $theme)) {
		return [];
	}

	$parent = get_theme_parent($theme);

	return $parent === '' ? [$theme] : [$theme, $parent];
}

/**
 * Returns a formatted output based on found paths.  If no paths are found
 * output will be blank
 *
 * @param string      $format    The format to be used when a path/file exists
 * @param string      $path      The base path to be used. Must include file if theme and file are not set
 * @param null|string $theme     The theme to be used. If not set, current theme is assumed
 * @param null|string $file      The file to be used.  If not set, extracted as last element of path
 * @param bool        $pathFirst Whether the `path` + `file` should be included first or last
 * @param mixed       $args      Extra arguments to be passed when applying format
 *
 * @return string
 *
 * @throws Exception
 */
function get_theme_paths(string $format, string $path, string|null $theme = null, string|null $file = null, bool $pathFirst = false, ... $args) {
	$output = [];
	$paths  = [];

	$noFile = ($file === null);

	if ($noFile) {
		// Split the path up into elements
		$parts = explode('/', $path);

		// Pop the last element as that will be the file
		$file  = array_pop($parts);

		// Combine the remaining parts
		$path  = implode('/', $parts);
	}

	$path = rtrim($path, '/') . '/';

	if ($pathFirst) {
		// Add the base path first;
		$paths[] = $path;
	}

	if (!$noFile) {
		if (empty($theme)) {
			// We were passed a file but no theme, so get the current theme
			$theme = get_selected_theme();
		}

		if (!empty($theme)) {
			$themePaths = get_theme_candidate_paths($path, $theme);
			$parent     = get_theme_parent($theme);

			// The output loop below emits every candidate that exists, so the
			// parent is consulted only when the child ships no copy of the file.
			// Otherwise both copies would load and the parent's would cascade
			// over the child's.
			if ($parent !== '') {
				$childHasFile = false;

				foreach ($themePaths as $themePath) {
					if (!empty(get_include_relpath($themePath . $file))) {
						$childHasFile = true;

						break;
					}
				}

				if (!$childHasFile) {
					$themePaths = get_theme_candidate_paths($path, $parent);
				}
			}

			// Add path + theme to see if there is a themed version
			$paths[] = $themePaths[0];

			// If we aren't expliciting include themes, check them
			if ($path !== 'include/themes/') {
				// Add default theme include location
				$paths[] = 'include/themes/';

				// Add include + theme + path, then include + theme
				$paths[] = $themePaths[1];
				$paths[] = $themePaths[2];
			}
		}
	}

	if (!$pathFirst) {
		// Add the base path last;
		$paths[] = $path;
	}

	foreach ($paths as $srcPath) {
		$srcFile = $srcPath . $file;
		$relFile = get_include_relpath($srcFile);

		if (!empty($relFile)) {
			$output[] = sprintf($format, CACTI_PATH_URL . $relFile . '?' . get_md5_hash($relFile), ...$args);
		}
	}

	if (empty($output) && debounce_run_notification('missing: ' . $file)) {
		foreach ($paths as &$srcpath) {
			$srcpath = CACTI_PATH_BASE . DIRECTORY_SEPARATOR . str_replace(CACTI_PATH_BASE, '', $srcpath);
		}

		$npath = implode('", "', $paths);
		$ntext = sprintf('WARNING: Key Cacti Include File "%s" missing.  Please locate and replace this file as we checked in "%s"', $file, $npath);
		$itext = __('WARNING: Key Cacti Include File "%s" missing.  Please locate and replace this file as we checked in "%s"', $file, $npath);

		cacti_log($ntext, false, 'WEBUI');
		admin_email(__('Cacti System Warning'), $itext);
	}

	return implode(PHP_EOL, $output);
}

/**
 * Formatted output of javascript include with MD5 hash for uniqueness
 *
 * @param string      $path  Path to include
 * @param boolean     $async Load asynchronously
 * @param string|null $theme Theme to use
 * @param string|null $file  File to include
 */
function get_md5_include_js(string $path, bool $async = false, string|null $theme = null, string|null $file = null) : string {
	$format = '<script type=\'text/javascript\' src=\'%s\'%s ' . CactiSecureHeaders::getNonceAttribute() . '></script>';

	return get_theme_paths($format, $path, $theme, $file, true, $async ? ' async' : '');
}

/**
 * Formatted output of stylesheet include with MD5 hash for uniqueness
 *
 * @param string      $path  Path to include
 * @param boolean     $async Load asynchronously
 * @param string|null $theme Theme to use
 * @param string|null $file  File to include
 */
function get_md5_include_css(string $path, bool $async = false, string|null $theme = null, string|null $file = null) : string {
	$format = '<link href=\'%s\' type=\'text/css\' rel=\'stylesheet\'%s>';

	return get_theme_paths($format, $path, $theme, $file, true, $async ? ' media=\'print\' onload="this.media=\'all\'"' : '');
}

/**
 * Formatted output of images include with MD5 hash for uniqueness
 *
 * @param string      $path  Path to include
 * @param boolean     $async Load asynchronously
 * @param string|null $theme Theme to use
 * @param string|null $file  File to include
 * @param string|null $rel   Rel type output when not null (eg, icon, shortcut icon)
 * @param string|null $type  Icon type output when not null (eg, image/svg+xml)
 * @param string|null $sizes Sizes output when not null (eg, 96x96)
 */
function get_md5_include_icon(string $path, bool $async = false, string|null $theme = null, string|null $file = null, string|null $rel = null, string|null $type = null, string|null $sizes = null) : string {
	if ($type === null) {
		$format = '<link href=\'%s\' type=\'text/css\' %s%s>';
	} else {
		$format = "<link href='%s' type='$type' %s%s>";
	}

	if (!empty($rel)) {
		$rel = " rel='" . htmlspecialchars($rel) . "'";
	}

	if (!empty($sizes)) {
		$sizes = " sizes='" . htmlspecialchars($sizes) . "'";
	}

	return get_theme_paths($format, $path, $theme, $file, true, $rel, $sizes);
}

/**
 * Is the resource available to be written to?
 */
function is_resource_writable(string $path) : bool {
	if (empty($path)) {
		return false;
	}

	if ($path[strlen($path) - 1] == '/') {
		return is_resource_writable($path . uniqid((string) mt_rand()) . '.tmp');
	}

	if (file_exists($path)) {
		if (is_writable($path)) {
			return true;
		}

		if ($f = @fopen($path, 'a')) {
			fclose($f);

			return true;
		}

		return false;
	} else {
		if (is_writable(dirname($path))) {
			return true;
		}

		if ($f = @fopen($path, 'w')) {
			fclose($f);
			unlink($path);

			return true;
		}
	}

	return false;
}

/**
 * Recursively change ownership of files/directories.  It should be
 * noted that this function exits on the first failure that it finds
 * and returns false.
 *
 * @param string         $path Path to be updated
 * @param string|integer $uid  String or integer of user to set
 * @param string|integer $gid  String or integer of group to set
 */
function recursive_chown(string $path, string|int $uid, string|int $gid) : bool {
	$d = opendir($path);

	if ($d === false) {
		return false;
	}

	while (($file = readdir($d)) !== false) {
		$fullpath = $path . '/' . $file;

		// a link can lead to a file outside of the path
		if ($file == '.' || $file == '..' || is_link($fullpath)) {
			continue;
		}

		if (is_dir($fullpath)) {
			$success = recursive_chown($fullpath, $uid, $gid);
		} else {
			$success = chown($fullpath, $uid) && chgrp($fullpath, $gid);
		}

		if (!$success) {
			closedir($d);

			return false;
		}
	}

	closedir($d);

	return chown($path, $uid) && chgrp($path, $gid);
}

/**
 * Verifies that a theme exists.  If the theme does exist
 * return its name, otherwise returns the default theme.
 */
function get_validated_theme(string|null $theme, string $defaultTheme) : string {
	if (isset($theme) && strlen($theme)) {
		$themePath = CACTI_PATH_INCLUDE . '/themes/' . $theme . '/main.css';

		if (file_exists($themePath)) {
			return $theme;
		}
	}

	return $defaultTheme;
}

/**
 * ****************** THIS FUNCTION DOESN'T APPEAR TO BE USED ANYWHERE *********************
 *
 * Verifies that a language exists.  If the language
 * does exist, returns its name, otherwise returns
 * the default language.
 */
function get_validated_language(string $language, string $defaultLanguage) : string {
	if ($language !== '') {
		return $language;
	}

	return $defaultLanguage;
}

/**
 * Attempts to return the currently running user
 * via a number of methods.
 */
function get_running_user() : string {
	static $tmp_user = '';

	if (empty($tmp_user)) {
		if (function_exists('posix_geteuid')) {
			$user_info = posix_getpwuid(posix_geteuid());

			if ($user_info !== false) {
				$tmp_user = $user_info['name'];
			}
		}
	}

	if (empty($tmp_user)) {
		$tmp_file = tempnam(sys_get_temp_dir(), 'uid');
		$f_owner  = '';

		if (is_resource_writable($tmp_file)) {
			if (file_exists($tmp_file)) {
				unlink($tmp_file);
			}

			file_put_contents($tmp_file, 'cacti');

			$f_owner  = fileowner($tmp_file);
			$f_source = 'file';

			if (file_exists($tmp_file)) {
				unlink($tmp_file);
			}
		}

		if (empty($f_owner) && function_exists('posix_getuid')) {
			$f_owner  = posix_getuid();
		}

		if (!empty($f_owner) && function_exists('posix_getpwuid1')) {
			$f_array = posix_getpwuid($f_owner);

			if (isset($f_array['name'])) {
				$tmp_user = $f_array['name'];
			}
		}

		if (empty($tmp_user)) {
			exec('id -nu', $o, $r);

			if ($r == 0) {
				$tmp_user = trim($o[0]);
			}
		}

		// Easy way first
		if (empty($tmp_user)) {
			$user = get_current_user();

			if ($user != '') {
				$tmp_user = $user;
			}
		}

		// Fallback method
		if (empty($tmp_user)) {
			$user = getenv('USERNAME');

			if ($user != '') {
				$tmp_user = $user;
			}

			if (empty($tmp_user)) {
				$user = getenv('USER');

				if ($user != '') {
					$tmp_user = $user;
				}
			}
		}
	}

	return (empty($tmp_user) ? 'apache' : $tmp_user);
}
/**
 * Returns a string for debugging purposes
 */
function get_debug_prefix() : string {
	$dateTime = new DateTime('NOW');
	$dateTime = $dateTime->format('Y-m-d H:i:s.u');

	return sprintf('<[ %s | %7d ]> -- ', $dateTime, getmypid());
}

/**
 * Gets the current client addr
 *
 * This function relies on an administrator to set
 * the appropriate proxy headers that are allowed
 * in the `config.php` include.
 */
function get_client_addr() : string|false {
	global $config, $allowed_proxy_headers;

	$proxy_headers = $config['proxy_headers'] ?? null;

	if ($proxy_headers === null) {
		$last_time = read_config_option('proxy_alert');

		if (empty($last_time)) {
			// First run — no record yet; log immediately and record today
			cacti_log('NOTICE: proxy_headers is not set in config.php; defaulting to false (only REMOTE_ADDR trusted). Set proxy_headers if Cacti is behind a reverse proxy.', false, 'AUTH');
			set_config_option('proxy_alert', date('Y-m-d'));
		} else {
			$last_date = new DateTime($last_time);
			$this_date = new DateTime();

			$this_diff = $this_date->diff($last_date);
			$this_days = $this_diff->format('%a');

			if ((int) $this_days >= 1) {
				cacti_log('NOTICE: proxy_headers is not set in config.php; defaulting to false (only REMOTE_ADDR trusted). Set proxy_headers if Cacti is behind a reverse proxy.', false, 'AUTH');
				set_config_option('proxy_alert', date('Y-m-d'));
			}
		}

		$proxy_headers = false;
	}

	/* If proxy_headers is true, allow all known headers -- NOT advised
	 * If proxy_headers is false, allow only REMOTE_ADDR
	 * IF proxy_headers is an array, filter by known headers
	 */
	if ($proxy_headers === true) {
		$proxy_headers = $allowed_proxy_headers;
	} elseif (is_array($proxy_headers) && is_array($allowed_proxy_headers)) {
		$proxy_headers = array_intersect($proxy_headers, $allowed_proxy_headers);
	}

	if (!is_array($proxy_headers)) {
		$proxy_headers = [];
	}

	if (!in_array('REMOTE_ADDR', $proxy_headers, true)) {
		$proxy_headers[] = 'REMOTE_ADDR';
	}

	/**
	 * A proxy appends to the forwarded chain, so the leftmost entry is client
	 * supplied.  Resolution only honours forwarded headers when the immediate
	 * peer is listed in $trusted_proxies, and then walks the chain from the
	 * right.  With no trusted proxy configured this yields REMOTE_ADDR.
	 */
	return cacti_resolve_client_addr($_SERVER, $config['trusted_proxies'] ?? [], $proxy_headers);
}

/**
 * cacti_is_https - Determine whether the current request was made over HTTPS.
 *
 * Direct TLS is read from $_SERVER['HTTPS'], which the web server sets: 'off',
 * '0', '' or unset mean HTTP; anything else (typically 'on' or '1') means HTTPS.
 *
 * TLS that ends at a reverse proxy counts only when $proxy_headers is enabled.
 * When $trusted_proxies lists any address the request must also come from one
 * of them; from anyone else X-Forwarded-Proto and X-Forwarded-Ssl are client
 * input. With several hops the proto added by the nearest proxy (the rightmost
 * value) decides, and X-Forwarded-Ssl is read only when no proto was sent.
 *
 * @return bool True when the connection is HTTPS, false otherwise.
 */
function cacti_is_https() : bool {
	global $config;

	if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== '0' && strtolower($_SERVER['HTTPS']) !== 'off') {
		return true;
	}

	// Honour a forwarded proto only when we are configured to trust proxy
	// headers, so a client cannot force the Secure flag on a plaintext request.
	if (empty($config['proxy_headers'])) {
		return false;
	}

	$trusted = $config['trusted_proxies'] ?? [];

	if (cacti_sizeof($trusted) && !cacti_trusted_proxy_match(trim((string) ($_SERVER['REMOTE_ADDR'] ?? '')), $trusted)) {
		return false;
	}

	$fwd_proto = explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
	$fwd_proto = strtolower(trim(end($fwd_proto)));

	if ($fwd_proto !== '') {
		return $fwd_proto === 'https';
	}

	return strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''))) === 'on';
}

/**
 * get_cacti_base_tables - Extracts all the base Cacti tables from the
 * cacti.sql file in the base Cacti directory.
 */
function get_cacti_base_tables() : array {
	$base_tables = [];

	if (file_exists(CACTI_PATH_BASE . '/cacti.sql')) {
		$schema = file(CACTI_PATH_BASE . '/cacti.sql');
	} else {
		return $base_tables;
	}

	if (cacti_sizeof($schema)) {
		foreach (($schema ?: []) as $line) {
			if (str_contains($line, 'CREATE TABLE')) {
				$table         = str_replace(['CREATE TABLE', '`', '(', ' '], '', $line);
				$base_tables[] = trim($table);
			}
		}
	}

	return $base_tables;
}

function cacti_pton(string $ipaddr) : mixed {
	// Strip out the netmask, if there is one.
	$subnet_pos = strpos($ipaddr, '/');

	if ($subnet_pos) {
		$subnet = substr($ipaddr, $subnet_pos + 1);
		$ipaddr = substr($ipaddr, 0, $subnet_pos);
	} else {
		$subnet = null; // No netmask present
	}

	// Convert address to packed format
	$addr = @inet_pton($ipaddr);

	if ($addr === false) {
		return false;
	}

	// Maximum netmask length = same as packed address
	$len = 8 * strlen($addr);

	if (!empty($subnet)) {
		if (!is_numeric($subnet)) {
			return false;
		}

		if ($subnet < 0 || $subnet > $len) {
			return false;
		}
	}

	if (!is_numeric($subnet)) {
		$subnet = $len;
	} else {
		$subnet = (int)$subnet;
	}

	// Create a hex expression of the subnet mask
	$mask = str_repeat('f',$subnet >> 2);

	switch($subnet & 3) {
		case 3:
			$mask .= 'e';

			break;
		case 2:
			$mask .= 'c';

			break;
		case 1:
			$mask .= '8';

			break;
	}
	$mask = str_pad($mask,$len >> 2,'0');

	// Packed representation of netmask
	$mask = pack('H*',$mask);

	return ['ip' => $addr, 'subnet' => $mask];
}

function cacti_ntop(mixed $addr) : mixed {
	if (empty($addr)) {
		return false;
	}

	if (is_array($addr)) {
		foreach ($addr as $ip) {
			$addr = $ip;

			break;
		}
	}

	return @inet_ntop($addr);
}

function cacti_ntoc(string $subnet, bool $ipv6 = false) : int {
	$result = false;
	$count  = 0;

	foreach (str_split($subnet) as $char) {
		$i = ord($char);

		while (($i & 128) == 128) {
			$count++;
			$i = ($i << 1) % 256;
		}
	}

	return $count;
}

function cacti_ptoa(string $title, string $addr) : void {
	// Let's display it as hexadecimal format
	foreach (str_split($addr) as $char) {
		print str_pad(dechex(ord($char)),2,'0',STR_PAD_LEFT);
	}
}

function cacti_sizeof(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}

/**
 * Compatibility name for callers that use count-style terminology.
 */
function cacti_count(mixed $array) : int {
	return cacti_sizeof($array);
}

/**
 * cacti_strtolower - Locale-independent lowercase conversion
 *
 * PHP 8.5 deprecates locale-sensitive strtolower(). This wrapper
 * uses mb_strtolower with explicit UTF-8 encoding to avoid
 * locale-dependent behavior. All Cacti string comparisons are
 * ASCII or UTF-8, never locale-sensitive.
 *
 * @param string $string The string to convert
 *
 * @return string The lowercased string
 */
function cacti_strtolower(string $string) : string {
	return mb_strtolower($string, 'UTF-8');
}

/**
 * cacti_strtoupper - Locale-independent uppercase conversion
 *
 * PHP 8.5 deprecates locale-sensitive strtoupper(). This wrapper
 * uses mb_strtoupper with explicit UTF-8 encoding to avoid
 * locale-dependent behavior.
 *
 * @param string $string The string to convert
 *
 * @return string The uppercased string
 */
function cacti_strtoupper(string $string) : string {
	return mb_strtoupper($string, 'UTF-8');
}

function is_function_enabled(string $name) : bool {
	return function_exists($name) &&
		!in_array($name, array_map(trim(...), explode(', ', (string) (ini_get('disable_functions') ?: ''))), true) &&
		cacti_strtolower((string) (ini_get('safe_mode') ?: '')) != 1;
}

function is_page_ajax() : bool {
	if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && cacti_strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
		return true;
	}

	return false;
}

function raise_ajax_permission_denied() : void {
	if (is_page_ajax()) {
		header('HTTP/1.1 401 ' . __('Permission Denied'));
		print __('You are not permitted to access this section of Cacti.') . '  ' . __('If you feel that this is an error. Please contact your Cacti Administrator.');

		exit;
	}
}

/**
 * cacti_session_start - Create a Cacti session from the settings set by the administrator
 */
function cacti_session_start() : bool {
	global $config;

	// initialize php session
	if (!function_exists('session_name')) {
		die('PHP Session Management is missing, please install PHP Session module');
	}

	if (!isset($config[CACTI_SESSION_NAME])) {
		return false;
	}

	session_name($config[CACTI_SESSION_NAME]);

	if (session_status() === PHP_SESSION_NONE) {
		$session_restart = '';
	} else {
		$session_restart = 're';
	}

	/** @var array */
	$session_options = $config[COOKIE_OPTIONS];
	$session_result  = session_start($session_options);

	if (!$session_result) {
		cacti_log('Session "' . session_id() . '" ' . $session_restart . 'start failed! ' . cacti_debug_backtrace('', false, false, 0, 1), false, 'WARNING:');
	}

	return true;
}

/**
 * cacti_session_close - Closes the open Cacti session if it is open
 * it can be re-opened afterwards in the case after a long running query
 */
function cacti_session_close() : void {
	session_write_close();
}

/**
 * cacti_session_destroy - Destroys the login current session
 */
function cacti_session_destroy() : void {
	session_unset();
	session_destroy();
}

/**
 * cacti_cookie_set - Allows for settings an arbitrary cookie name and value
 * used for CSRF protection.
 *
 * @param mixed      $session
 * @param mixed      $val
 * @param null|mixed $timeout
 */
function cacti_cookie_set($session, $val, $timeout = null) : void {
	global $config;

	if (isset($config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN])) {
		$domain = $config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	$options = [
		'path'     => CACTI_PATH_URL,
		'expires'  => $timeout ?? (time() + 3600),
		'domain'   => $domain,
		'secure'   => $secure,
		'httponly' => true,
		'samesite' => 'Strict'
	];

	setcookie((string) $session, $val, $options);
}

/**
 * cacti_cookie_logout - Clears the Cacti and the 'keep me logged in' cookies
 */
function cacti_cookie_logout() : void {
	global $config;

	if (isset($config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN])) {
		$domain = $config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	$cookies = [(string) session_name(), (string) session_name() . '_opt', (string) session_name() . '_otp', 'cacti_remembers'];

	$options = [
		'path'     => CACTI_PATH_URL,
		'expires'  => time() - 3600,
		'domain'   => $domain,
		'secure'   => $secure,
		'httponly' => true,
		'samesite' => 'Strict'
	];

	foreach ($cookies as $cookie) {
		setcookie($cookie, '', $options);
	}

	unset($_COOKIE[$config[CACTI_SESSION_NAME]]);
	unset($_COOKIE[(string) session_name() . '_otp']);
	unset($_COOKIE['cacti_remembers']);
}

/**
 * cacti_cookie_session_set - Sets the cacti 'keep me logged in' cookie
 */
function cacti_cookie_session_set(string $user, int $realm, string $nssecret) : void {
	global $config;

	if (isset($config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN])) {
		$domain = $config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	$_SESSION['cacti_remembers'] = true;

	$options = [
		'path'     => CACTI_PATH_URL,
		'expires'  => time() + (86400 * 30),
		'domain'   => $domain,
		'secure'   => $secure,
		'httponly' => true,
		'samesite' => 'Strict'
	];

	setcookie('cacti_remembers', $user . ',' . $realm . ',' . $nssecret, $options);
}

/**
 * cacti_cookie_session_logout - Logs out of Cacti and the remember me session
 */
function cacti_cookie_session_logout() : void {
	global $config;

	if (isset($config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN])) {
		$domain = $config[COOKIE_OPTIONS][COOKIE_OPTIONS_DOMAIN];
	} else {
		$domain = '';
	}

	$secure = cacti_is_https();

	$options = [
		'path'     => CACTI_PATH_URL,
		'expires'  => time() - 3600,
		'domain'   => $domain,
		'secure'   => $secure,
		'httponly' => true,
		'samesite' => 'Strict'
	];

	setcookie('cacti_remembers', '', $options);
}

/**
 * cacti_browser_zone_set - Set the PHP timezone to the
 * browsers timezone if enabled.
 */
function cacti_browser_zone_set() : void {
	if (cacti_browser_zone_enabled()) {
		if (isset($_SESSION[SESS_BROWSER_PHP_TZ])) {
			ini_set('date.timezone', $_SESSION[SESS_BROWSER_PHP_TZ]);
			putenv('TZ=' . $_SESSION[SESS_BROWSER_SYSTEM_TZ]);
		}
	}
}

/**
 * cacti_system_zone_set - Set the PHP timezone to the
 * systems timezone.
 */
function cacti_system_zone_set() : void {
	if (cacti_browser_zone_enabled()) {
		if (isset($_SESSION[SESS_PHP_TZ])) {
			ini_set('date.timezone', $_SESSION[SESS_PHP_TZ]);
			putenv('TZ=' . $_SESSION[SESS_SYSTEM_TZ]);
		}
	}
}

function cacti_browser_zone_enabled() : bool {
	$system_setting = read_config_option('client_timezone_support');

	if (empty($system_setting)) {
		return false;
	} else {
		$user_setting = read_user_setting('client_timezone_support', '0');

		if (empty($user_setting)) {
			return false;
		}

		return true;
	}
}

/**
 * cacti_time_zone_set - Given an offset in minutes, attempt
 * to set a PHP date.timezone.  There are some oddballs that
 * we have to accommodate.
 */
function cacti_time_zone_set(mixed $gmt_offset = null) : void {
	if (!cacti_browser_zone_enabled()) {
		return;
	}

	if ($gmt_offset === null) {
		if (isset($_COOKIE['CactiTimeZone'])) {
			$gmt_offset = $_COOKIE['CactiTimeZone'];
		} else {
			return;
		}
	}

	// The cookie is set by the browser, so ignore anything that is not an offset in minutes
	if (!is_numeric($gmt_offset) || abs((float) $gmt_offset) > 1440) {
		return;
	}

	$gmt_offset = (int) $gmt_offset;

	// Truncate toward zero so -210 splits into -3 hours and -30 minutes
	$hours     = (int) ($gmt_offset / 60);
	$remaining = $gmt_offset % 60;

	if (!isset($_SESSION[SESS_PHP_TZ])) {
		$_SESSION[SESS_PHP_TZ]    = ini_get('date.timezone');
		$_SESSION[SESS_SYSTEM_TZ] = getenv('TZ');
	}

	$zone = timezone_name_from_abbr('', $gmt_offset);

	if ($remaining == 0) {
		putenv('TZ=GMT' . ($hours > 0 ? '-' : '+') . abs($hours));

		$sys_offset = 'GMT' . ($hours > 0 ? '-' : '+') . abs($hours);

		if ($zone !== false) {
			$php_offset = $zone;
			ini_set('date.timezone', $zone);
		} else {
			// Adding the rounding function as some timezones are Etc/GMT+5.5 which is
			// not supported in PHP yet.
			$php_offset = 'Etc/GMT' . ($hours > 0 ? '-' : '+') . abs(round($hours));
			ini_set('date.timezone', 'Etc/GMT' . ($hours > 0 ? '-' : '+') . abs(round($hours)));
		}

		$_SESSION[SESS_BROWSER_SYSTEM_TZ] = $sys_offset;
		$_SESSION[SESS_BROWSER_PHP_TZ]    = $php_offset;
	} else {
		$time = ($hours > 0 ? '-' : '+') . abs($hours) . ':' . substr('00' . $remaining, -2);

		if ($zone === false) {
			// Use the first zone PHP knows whose offset at this moment is the browser
			// offset; there is no Etc/GMT zone for these offsets and some of them exist
			// only during daylight saving time. India and Darwin come before the zones
			// that share their offset with a different history (Colombo, Adelaide).
			$now = new \DateTimeImmutable('@' . time());

			foreach (array_merge(['Asia/Kolkata', 'Australia/Darwin'], \DateTimeZone::listIdentifiers()) as $name) {
				if ((new \DateTimeZone($name))->getOffset($now) === (int) $gmt_offset * 60) {
					$zone = $name;

					break;
				}
			}
		}

		$php_offset = $zone;
		$sys_offset = 'GMT' . $time;

		putenv('TZ=GMT' . $time);

		if ($zone != '') {
			ini_set('date.timezone', $zone);
		}

		$_SESSION[SESS_BROWSER_SYSTEM_TZ] = $sys_offset;
		$_SESSION[SESS_BROWSER_PHP_TZ]    = $php_offset;
	}
}

/**
 * Returns the debounce intervals an administrator can choose for an
 * Administrative Notification, in seconds.  An interval of 0 sends every
 * occurrence.
 *
 * @return array Interval seconds keyed to their display text.
 */
function admin_notification_intervals() {
	return [
		0      => __('Always Notify'),
		600    => __('%d Minutes', 10),
		1200   => __('%d Minutes', 20),
		1800   => __('%d Minutes', 30),
		3600   => __('1 Hour'),
		7200   => __('%d Hours', 2),
		14400  => __('%d Hours', 4),
		28800  => __('%d Hours', 8),
		43200  => __('%d Hours', 12),
		86400  => __('1 Day'),
		604800 => __('1 Week'),
	];
}

/**
 * Returns the known core Administrative Notifications, so that each one is
 * listed before it is first raised.  A pattern that ends in '*' matches every
 * notification id that begins with the text before the '*'.
 *
 * @return array Notification Patterns keyed to their English description and default debounce interval.
 */
function admin_notification_known() {
	return [
		'poller_heartbeat_*'          => ['Data Collector in Heartbeat Mode', 1800],
		'poller_down:*'               => ['Data Collector Hostname Not Resolvable', 7200],
		'poller_connect_down:*'       => ['Remote Data Collector Agent Unreachable', 7200],
		'poller_out_of_sync:*'        => ['Data Collector Out of Sync with the Poller Interval', 0],
		'poller_overrun_processes:*'  => ['Data Collector Processes Overrunning the Polling Cycle', 0],
		'poller_output_not_empty:*'   => ['Data Collector Poller Output Table Not Empty', 3600],
		'poller_spine_path_invalid:*' => ['Data Collector Spine Path Invalid', 0],
		'poller_max_runtime:*'        => ['Data Collector Maximum Runtime Exceeded', 0],
		'poller_cycle_exceeded:*'     => ['Data Collector Polling Cycle Exceeded the Poller Interval', 3600],
		'poller_runtime_average:*'    => ['Data Collector 24 Hour Average Run Time Threshold Breached', 0],
		'poller_runtime_threshold:*'  => ['Data Collector Hourly Run Time Threshold Breached', 0],
		'poller_cores_changed:*'      => ['Data Collector CPU Cores Changed', 0],
		'poller_default_processes:*'  => ['Data Collector Using Default Processes', 0],
		'poller_default_threads:*'    => ['Data Collector Using Default Processes and Threads', 0],
		'poller_processes_too_high:*' => ['Data Collector Processes Too High', 0],
		'poller_interval_mismatch'    => ['Data Source Step Lower than the Poller Interval', 0],
		'rrdtool_command_crash'       => ['RRDtool Process Crashed and Restarted', 7200],
		'boost_auto_enabled'          => ['Boost Enabled Automatically for Multiple Data Collectors', 0],
		'boost_overrun'               => ['Boost Poller Overrun Detected', 0],
		'cactid_started:*'            => ['Cacti Daemon Started', 0],
		'cactid_terminated:*'         => ['Cacti Daemon Terminated', 0],
		'db_offline'                  => ['Main Cacti Database Offline or in Recovery', 7200],
		'missing:*'                   => ['Key Cacti Include File Missing', 7200],
		'page_error_*'                => ['Cacti Page Generated a Fatal Error', 7200],
		'plugin_disabled:*'           => ['Plugin Disabled Due to an Error', 0],
		'mpf_*'                       => ['Plugin Hook Function Missing', 7200],
		'ldap_search_account'         => ['LDAP Search Account Rejected or Not Configured', 3600],
		'ldap_directory_error'        => ['LDAP Directory Unreachable or Misconfigured', 3600],
	];
}

/**
 * Splits a Notification Pattern into the text it matches and how it matches.
 * A trailing '*' matches every id that begins with the text, otherwise the
 * id must match exactly.  An id too long to store is matched by its start.
 *
 * @param string $pattern The Notification Pattern.
 *
 * @return array The text to match, and 'prefix' or 'exact'.
 */
function admin_notification_parse_pattern($pattern) {
	$pattern = trim((string) $pattern);

	if (substr($pattern, -1) == '*') {
		return [substr(rtrim($pattern, '*'), 0, 255), 'prefix'];
	}

	if (strlen($pattern) > 255) {
		return [substr($pattern, 0, 255), 'prefix'];
	}

	return [$pattern, 'exact'];
}

/**
 * Returns the Notification Pattern as it is shown and entered.
 *
 * @param string $pattern    The text the pattern matches.
 * @param string $match_type 'prefix' or 'exact'.
 *
 * @return string The pattern, ending in '*' when it matches by prefix.
 */
function admin_notification_format_pattern($pattern, $match_type) {
	return $pattern . ($match_type == 'prefix' ? '*' : '');
}

/**
 * Finds the known core Administrative Notification an id belongs to.
 *
 * @param string $id The notification id.
 *
 * @return array|false The Notification Pattern, English description and default interval, or false.
 */
function admin_notification_known_entry($id) {
	$id = (string) $id;

	foreach (admin_notification_known() as $pattern => $details) {
		[$text, $match_type] = admin_notification_parse_pattern($pattern);

		if (($match_type == 'exact' && $id === $text) || ($match_type == 'prefix' && strncmp($id, $text, strlen($text)) === 0)) {
			return ['pattern' => $pattern, 'name' => $details[0], 'frequency' => $details[1]];
		}
	}

	return false;
}

/**
 * Returns the id of the Data Collector this process runs on.
 *
 * @return int The poller id, 1 for the main Cacti server.
 */
function admin_notification_poller_id() : int {
	global $config;

	return (int) ($config['poller_id'] ?? 1);
}

/**
 * Returns the database connection the Administrative Notifications use.  A
 * remote Data Collector that is online uses the main Cacti database, so that
 * the settings, totals and Reset of Console > Configuration > Admin
 * Notifications apply to it.  Otherwise, including a remote Data Collector
 * that is offline, the default connection is used.
 *
 * @return mixed The connection, or false for the default connection.
 */
function admin_notification_db() {
	global $config, $remote_db_cnn_id;

	// an upgrade works on the database it upgrades
	if (defined('IN_CACTI_INSTALL')) {
		return false;
	}

	if (($config['poller_id'] ?? 1) > 1 && ($config['connection'] ?? '') == 'online' && (function_exists('_cacti_is_real_db_conn') ? _cacti_is_real_db_conn($remote_db_cnn_id) : is_object($remote_db_cnn_id))) {
		return $remote_db_cnn_id;
	}

	return false;
}

/**
 * Returns the key of a notification id in admin_notifications_state.  It is
 * an index key, not a security control.
 *
 * @param string $id The notification id.
 *
 * @return string A 32 character key.
 */
function admin_notification_hash($id) {
	return hash('xxh128', (string) $id);
}

/**
 * Reports whether a plugin pattern would capture an id Cacti raises: one a
 * core pattern matches, or a prefix that covers a core pattern.  Patterns
 * compare without regard to case, as the database compares them.
 *
 * @param string $text       The text of the pattern.
 * @param string $match_type 'exact' or 'prefix'.
 *
 * @return bool True when the pattern is reserved for Cacti.
 */
function admin_notification_is_reserved($text, $match_type) {
	$text = strtolower((string) $text);

	if (admin_notification_known_entry($text) !== false) {
		return true;
	}

	if ($match_type == 'prefix') {
		foreach (array_keys(admin_notification_known()) as $known) {
			$known_text = strtolower(admin_notification_parse_pattern($known)[0]);

			if (strncmp($known_text, $text, strlen($text)) === 0) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Reports whether the Administrative Notification tables are present.  They
 * are absent while the code is newer than the database, during an upgrade.
 *
 * @param bool $reset Forget the cached answers.
 *
 * @return bool True when the tables exist.
 */
function admin_notifications_available($reset = false) {
	static $available = [];

	if ($reset) {
		$available = [];
	}

	$db  = admin_notification_db();
	$key = is_object($db) ? 'main' : 'default';

	if (!isset($available[$key])) {
		// asked directly, as db_table_exists() keeps an answer from before an upgrade created the tables
		$available[$key] = db_fetch_cell("SHOW TABLES LIKE 'admin_notifications'", '', false, $db) && db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'", '', false, $db);
	}

	return $available[$key];
}

/**
 * Determines what raised a notification: the directory name of the plugin
 * whose file called debounce_run_notification(), or core.
 *
 * @param array $trace A backtrace whose first frame is the call to debounce_run_notification().
 *
 * @return string The plugin name, or 'core'.
 */
function admin_notification_caller_source($trace) {
	$file = str_replace('\\', '/', (string) ($trace[0]['file'] ?? ''));

	if ($file !== '' && preg_match('#/plugins/([A-Za-z0-9_\-]+)/#', $file, $matches)) {
		return $matches[1];
	}

	return 'core';
}

/**
 * Reports whether the name and pattern of a notification are fixed, and it
 * can not be deleted: those Cacti registers itself.
 *
 * @param array $notification The admin_notifications row.
 *
 * @return bool True for a registered core notification.
 */
function admin_notification_is_fixed($notification) {
	return ($notification['source'] ?? '') == 'core' && ($notification['discovered'] ?? '') != 'on';
}

/**
 * Registers an Administrative Notification Pattern if it is not yet
 * registered.  A pattern another source already owns is left alone, unless
 * it was only discovered and the administrator has not changed it.
 * Settings an administrator has changed are never replaced.
 *
 * @param string $pattern    The notification id, or a pattern ending in '*' that matches every id beginning with it.
 * @param string $name       The English description, empty for 'Discovered Debounce'.
 * @param int    $frequency  The debounce interval in seconds, 0 to send every occurrence.
 * @param string $source     'core' or the plugin name.
 * @param bool   $enabled    Whether the notification is sent.
 * @param bool   $replace    Replace the name and interval of a registration the administrator has not changed.
 * @param bool   $discovered The pattern is an id discovered when it was raised, rather than a registration.
 *
 * @return bool True when the pattern is registered to the source.
 */
function admin_notification_register($pattern, $name = '', $frequency = 0, $source = 'core', $enabled = true, $replace = false, $discovered = false) {
	[$text, $match_type] = admin_notification_parse_pattern($pattern);

	if ($text === '' || !admin_notifications_available()) {
		return false;
	}

	$db     = admin_notification_db();
	$name   = substr($name === '' ? 'Discovered Debounce' : (string) $name, 0, 128);
	$source = substr((string) $source, 0, 64);

	db_execute_prepared('INSERT IGNORE INTO admin_notifications
		(pattern, match_type, name, source, enabled, frequency, discovered)
		VALUES (?, ?, ?, ?, ?, ?, ?)',
		[$text, $match_type, $name, $source, $enabled ? 'on' : '', max(0, (int) $frequency), $discovered ? 'on' : ''],
		true, $db);

	if (db_affected_rows($db) > 0) {
		return true;
	}

	$existing = db_fetch_row_prepared('SELECT id, source, discovered, custom
		FROM admin_notifications
		WHERE pattern = ?
		AND match_type = ?',
		[$text, $match_type], true, $db);

	$found     = is_array($existing) && cacti_sizeof($existing);
	$unclaimed = $found && $existing['discovered'] == 'on' && $existing['custom'] != 'on';

	// a pattern that was not stored, or that core or another plugin owns, is never taken over
	if (!$found || ($existing['source'] != $source && !($unclaimed && !$discovered))) {
		return false;
	}

	if ($replace && !$discovered) {
		db_execute_prepared('UPDATE admin_notifications
			SET name = IF(custom = "on", name, ?),
				frequency = IF(custom = "on", frequency, ?),
				source = ?,
				discovered = ""
			WHERE id = ?',
			[$name, max(0, (int) $frequency), $source, $existing['id']],
			true, $db);
	}

	return true;
}

/**
 * Registers every known core Administrative Notification that is not yet
 * registered.
 *
 * @return void No value is returned.
 */
function admin_notification_register_known() {
	foreach (admin_notification_known() as $pattern => $details) {
		admin_notification_register($pattern, $details[0], $details[1], 'core');
	}
}

/**
 * Finds the Administrative Notification Pattern that matches an id.  An
 * exact pattern is preferred, then the longest matching prefix.
 *
 * @param string $id The notification id.
 *
 * @return array The id, enabled and frequency of the pattern, or an empty array.
 */
function admin_notification_find($id) {
	$notification = db_fetch_row_prepared('SELECT id, enabled, frequency
		FROM admin_notifications
		WHERE (match_type = "exact" AND pattern = ?)
		OR (match_type = "prefix" AND pattern != "" AND LEFT(?, CHAR_LENGTH(pattern)) = pattern)
		ORDER BY match_type = "exact" DESC, CHAR_LENGTH(pattern) DESC
		LIMIT 1',
		[(string) $id, (string) $id], true, admin_notification_db());

	return is_array($notification) ? $notification : [];
}

/**
 * Decides whether an Administrative Notification is sent now.  The id is
 * matched to its Notification Pattern, whose status and debounce interval
 * an administrator sets under Console > Configuration > Admin
 * Notifications.  An id that no pattern matches is registered as a
 * 'Discovered Debounce' with the caller's interval.  Each id is debounced
 * separately, so a notification for one Data Collector does not suppress
 * the same notification for another.
 *
 * @param mixed $id        The notification id.
 * @param int   $frequency The debounce interval in seconds used when the id is first registered.  0 sends every occurrence.
 *
 * @return bool True when the notification should be sent, false otherwise.
 */
function debounce_run_notification(mixed $id, int $frequency = 7200) : bool {
	$id = (string) $id;

	if (!admin_notifications_available()) {
		return debounce_run_notification_legacy($id, $frequency);
	}

	$db           = admin_notification_db();
	$now          = time();
	$notification = admin_notification_find($id);

	if (!cacti_sizeof($notification)) {
		$known = admin_notification_known_entry($id);

		if ($known !== false) {
			admin_notification_register($known['pattern'], $known['name'], $known['frequency'], 'core');
		} else {
			$source = admin_notification_caller_source(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1));

			admin_notification_register($id, '', $frequency, $source, true, false, true);
		}

		$notification = admin_notification_find($id);

		// the database is unavailable, so keep the notification flowing
		if (!cacti_sizeof($notification)) {
			return true;
		}
	}

	db_execute_prepared('UPDATE admin_notifications
		SET total_logged = total_logged + 1, last_logged = ?
		WHERE id = ?',
		[$now, $notification['id']], true, $db);

	$hash      = admin_notification_hash($id);
	$frequency = (int) $notification['frequency'];

	// a remote Data Collector that can not reach the main database keeps its counts for poller_recovery.php to send
	$pending = ($db === false && admin_notification_poller_id() > 1) ? 1 : 0;

	// every id the pattern matches is recorded, so its instances can be counted
	$recorded = db_execute_prepared('INSERT INTO admin_notifications_state
		(hash, notification_id, instance, last_logged, pending_logged)
		VALUES (?, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE notification_id = VALUES(notification_id), last_logged = VALUES(last_logged),
			pending_logged = pending_logged + VALUES(pending_logged)',
		[$hash, $notification['id'], substr($id, 0, 1024), $now, $pending], true, $db);

	if ($notification['enabled'] != 'on') {
		return false;
	}

	// an id whose state could not be written sends, as a failed lookup does
	if ($recorded === false) {
		return true;
	}

	// claim the send atomically, so concurrent processes send it once per interval
	$claimed = db_execute_prepared('UPDATE admin_notifications_state
		SET last_sent = ?
		WHERE hash = ?
		AND (? <= 0 OR last_sent = 0 OR CAST(last_sent AS SIGNED) < CAST(? AS SIGNED) - ?)',
		[$now, $hash, $frequency, $now, $frequency], true, $db);

	// a claim that could not be written sends, as a failed lookup does
	$send = $frequency <= 0 || $claimed === false || db_affected_rows($db) > 0;

	if ($send) {
		db_execute_prepared('UPDATE admin_notifications
			SET total_sent = total_sent + 1, last_sent = ?
			WHERE id = ?',
			[$now, $notification['id']], true, $db);

		db_execute_prepared('UPDATE admin_notifications_state
			SET pending_sent = pending_sent + ?
			WHERE hash = ?',
			[$pending, $hash], true, $db);
	}

	return $send;
}

/**
 * Removes Administrative Notification Patterns, and the debounce state of
 * their ids.
 *
 * @param array $ids The admin_notifications ids.
 *
 * @return void No value is returned.
 */
function admin_notification_delete($ids) {
	$ids = array_values(array_filter(array_map('intval', (array) $ids)));

	if (!cacti_sizeof($ids)) {
		return;
	}

	$db     = admin_notification_db();
	$sql_in = implode(',', array_fill(0, cacti_sizeof($ids), '?'));

	db_execute_prepared("DELETE FROM admin_notifications_state
		WHERE notification_id IN ($sql_in)",
		$ids, true, $db);

	db_execute_prepared("DELETE FROM admin_notifications
		WHERE id IN ($sql_in)",
		$ids, true, $db);
}

/**
 * Removes the Administrative Notification Patterns a plugin registered or
 * that were discovered from its files.
 *
 * @param string $source  The plugin name.
 * @param string $pattern A single Notification Pattern, or empty for all of them.
 *
 * @return void No value is returned.
 */
function admin_notification_unregister($source, $pattern = '') {
	if ($source === '' || $source === 'core' || !admin_notifications_available()) {
		return;
	}

	$db = admin_notification_db();

	if ($pattern !== '') {
		[$text, $match_type] = admin_notification_parse_pattern($pattern);

		$ids = db_fetch_assoc_prepared('SELECT id
			FROM admin_notifications
			WHERE BINARY source = ?
			AND pattern = ?
			AND match_type = ?',
			[$source, $text, $match_type], true, $db);
	} else {
		$ids = db_fetch_assoc_prepared('SELECT id
			FROM admin_notifications
			WHERE BINARY source = ?',
			[$source], true, $db);
	}

	admin_notification_delete(is_array($ids) ? array_column($ids, 'id') : []);
}

/**
 * The settings based debounce used until the database is upgraded with the
 * admin_notifications tables.
 */
function debounce_run_notification_legacy(mixed $id, int $frequency = 7200) : bool {
	$key = 'debounce_' . md5($id);

	// debounce admin emails
	$last = read_config_option($key);
	$now  = time();

	// default to unset
	$last_timestamp = '';

	if ($last != '' && is_numeric($last)) {
		$last_timestamp = $last;
	} elseif ($last != '') {
		$last = json_decode($last, true);

		if (isset($last['timestamp'])) {
			$last_timestamp = $last['timestamp'];
		} else {
			$last_timestamp = '';
		}
	}

	if (empty($last_timestamp) || $now - $last_timestamp > $frequency) {
		$current = [
			'id'        => $id,
			'timestamp' => $now,
			'frequency' => $frequency
		];

		set_config_option($key, json_encode($current));

		return true;
	}

	return false;
}

/**
 * Return an array of sorted and unique IDs
 *
 * @return array<int>
 */
function cacti_unique_ids(mixed $ids, bool $shouldExplode = true) : array {
	if ($shouldExplode && is_string($ids)) {
		$ids = explode(',', str_replace(' ', '', $ids));
	}

	if (!is_array($ids)) {
		$ids = [$ids];
	}

	$ids = array_map(intval(...), array_filter(array_unique($ids)));
	sort($ids);

	return $ids;
}

/**
 * Record a log of depreciated use
 *
 * @param string $text text to insert
 */
function cacti_depreciated(string $text) : void {
	cacti_debug_backtrace('WARN Depreciated use of ' . $text . ' at ');
}

function substring_index(string $subject, string $delim, int $count) : string {
	if ($delim === '') {
		return $subject;
	}

	if ($count < 0) {
		return implode($delim, array_slice(explode($delim, $subject), $count));
	} else {
		return implode($delim, array_slice(explode($delim, $subject), 0, $count));
	}
}

function cacti_format_ipv6_colon(string $address) : string {
	if (str_contains($address, '[')) {
		return $address;
	}

	// validate a link-local address without its zone index, fe80::1%eth0
	$ip_only = preg_match('/^(.+)%[A-Za-z0-9_.-]+$/', $address, $matches) ? $matches[1] : $address;

	if (!filter_var($ip_only, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
		return $address;
	}

	if (str_contains($address, ':')) {
		return '[' . $address . ']';
	}

	return ($address);
}

function text_substitute(mixed $text, bool $isHtml = true, bool $includeStandard = true,
	mixed $extraSubstitutions = null, mixed $extraMatches = null) : string {
	if (!empty($text)) {
		$extraSubstitutions ??= [];
		$extraMatches ??= [];

		// Get parts for text substitution
		$extra_search = array_keys($extraSubstitutions);
		$extra_values = array_values($extraSubstitutions);

		$regex_array = $includeStandard ? text_get_regex_array($extraMatches) : array_values($extraMatches);

		// The parser must resolve handlers from the array that built the regex
		$parser = static fn (array $matches) : string => text_regex_parser($matches, $isHtml, $regex_array);

		if (!empty($regex_array)) {
			$regex_complete = '';

			foreach ($regex_array as $regex_setting) {
				$regex_text = $regex_setting['regex'] ?? '';

				if (!empty($regex_text)) {
					$regex_complete .= (strlen($regex_complete) ? ')|(' : '') . $regex_text;
				} else {
					cacti_log('WARNING: Bad regex search: ' . json_encode($regex_setting), false, 'UTIL');
				}
			}

			$regex_complete = '~(' . $regex_complete . ')~';

			if (is_array($text)) {
				foreach ($text as &$line) {
					$line = text_substitute_line($line, $regex_complete, $parser, $extra_search, $extra_values);
				}
			} else {
				$text = text_substitute_line($text, $regex_complete, $parser, $extra_search, $extra_values);
			}
		}
	}

	return (string) $text;
}

function text_substitute_line(string $source, string $regex, callable $parser, array $search, array $values) : string {
	$result = $source;

	if (!empty($source)) {
		if (!empty($regex)) {
			$result = preg_replace_callback($regex, $parser, $result) ?? $result;
		}

		if (!empty($values) && cacti_sizeof($values) == cacti_sizeof($search)) {
			$result = str_replace($search, $values, $result);
		}
	}

	return $result;
}

function text_get_regex_array(mixed $extraSubstitutions = null) : array {
	static $regex_array = [];
	static $regex_extra = [];

	if ($extraSubstitutions !== null) {
		$regex_extra = $extraSubstitutions;
	}

	if (!cacti_sizeof($regex_array)) {
		$regex_array = [
			1  => ['name' => 'DS',     'regex' => '( DS\[)([, \d]+)(\])',       'func' => 'text_regex_datasource'],
			2  => ['name' => 'DQ',     'regex' => '( DQ\[)([, \d]+)(\])',       'func' => 'text_regex_dataquery'],
			3  => ['name' => 'Device', 'regex' => '( Device\[)([, \d]+)(\])',   'func' => 'text_regex_device'],
			4  => ['name' => 'Poller', 'regex' => '( Poller\[)([, \d]+)(\])',   'func' => 'text_regex_poller'],
			5  => ['name' => 'RRA',    'regex' => "([_\/])(\d+)(\.rrd&#039;)",  'func' => 'text_regex_rra'],
			6  => ['name' => 'GT',     'regex' => '( GT\[)([, \d]+)(\])',       'func' => 'text_regex_graphtemplates'],
			7  => ['name' => 'Graph',  'regex' => '( Graph\[)([, \d]+)(\])',    'func' => 'text_regex_graphs'],
			8  => ['name' => 'Graphs', 'regex' => '( Graphs\[)([, \d]+)(\])',   'func' => 'text_regex_graphs'],
			9  => ['name' => 'User',   'regex' => '( User\[)([, \d]+)(\])',     'func' => 'text_regex_users'],
			10 => ['name' => 'User',   'regex' => '( Users\[)([, \d]+)(\])',    'func' => 'text_regex_users'],
			11 => ['name' => 'Rule',   'regex' => '( Rule\[)([, \d]+)(\])',   	 'func' => 'text_regex_rule'],
		];

		// We will currently issue two hooks, one for the clog portion for backwards
		// compatibility and one for new name.  In the future, the old hook will be
		// marked depreciated and removed.
		$regex_array = api_plugin_hook_function('clog_regex_array', $regex_array);
		$regex_array = api_plugin_hook_function('text_regex_array', $regex_array);
	}

	return array_merge($regex_array, $regex_extra);
}

/**
 * _text_regex_replace_ids - links or names every id listed in a text_regex match
 *
 * Internal helper shared by the text_regex_*() linkers whose names come from a
 * cache the caller already holds.  An empty id list returns the whole match.
 *
 * @param array  $matches The four match groups: whole match, prefix, ids, suffix
 * @param mixed  $link    Whether to render each id as a link
 * @param string $url     The sprintf() pattern of the edit page, relative to the Cacti URL
 * @param mixed  $cache   The id => name cache of the calling linker
 *
 * @return string The replacement text
 */
function _text_regex_replace_ids(array $matches, mixed $link, string $url, mixed $cache) : string {
	$result = $matches[0];

	$ids = cacti_unique_ids($matches[2]);

	if (cacti_sizeof($ids)) {
		$result = '';

		foreach ($ids as $id) {
			$result .= text_regex_replace($id, $link, $url, $matches, $cache);
		}
	}

	return $result;
}

function text_regex_replace(int $id, string $link, string $url, array $matches, array $cache) : string {
	if ($link) {
		return $matches[1] . '<a href=\'' . htmle(CACTI_PATH_URL . sprintf($url,  $id)) . '\'>' . (isset($cache[$id]) ? htmle($cache[$id]) : $id) . '</a>' . $matches[3];
	} else {
		return $matches[1] . ($cache[$id] ?? $id) . $matches[3];
	}
}

function text_regex_parser_html(array $matches) : string {
	return text_regex_parser($matches, true);
}

function text_regex_parser(array $matches, mixed $link = false, ?array $regex_array = null) : string {
	$result = $matches[0];
	$match  = $matches[0];

	$key_match = -1;

	for ($index = 1; $index < cacti_sizeof($matches); $index++) {
		if ($match == $matches[$index]) {
			$key_match = $index;

			break;
		}
	}

	if ($key_match != -1) {
		$key_setting = (int) (($key_match - 1) / 4);
		$regex_array ??= text_get_regex_array();

		if (cacti_sizeof($regex_array)) {
			if (array_key_exists($key_setting, $regex_array)) {
				$regex_setting = $regex_array[$key_setting];

				$rekey_array = [];

				for ($j = 0; $j < 4; $j++) {
					$rekey_array[$j] = $matches[$key_match + $j];
				}

				if (function_exists($regex_setting['func'])) {
					$result = call_user_func_array($regex_setting['func'], [$rekey_array, $link]);
				} else {
					$result = $match;
				}
			}
		}
	}

	return $result;
}

function text_regex_device(array $matches, mixed $link = false) : string {
	static $host_cache = null;

	if (!cacti_sizeof($host_cache)) {
		$host_cache[0] = __('System Device');
	}

	$result = $matches[0];

	$dev_ids = cacti_unique_ids($matches[2]);

	if (cacti_sizeof($dev_ids)) {
		$result = '';

		foreach ($dev_ids as $id) {
			if (!isset($host_cache[$id])) {
				$host_cache[$id] = db_fetch_cell_prepared('SELECT description
					FROM host
		            WHERE id = ?',
					[$id]
				);
			}

			$result .= text_regex_replace($id, $link, 'host.php?action=edit&id=%s', $matches, $host_cache);
		}
	}

	return $result;
}

function text_regex_datasource(array $matches, mixed $link = false) : string {
	static $gr_cache = null;

	$result = $matches[0];

	$ds_ids = cacti_unique_ids($matches[2]);

	if (cacti_sizeof($ds_ids)) {
		$result     = '';
		$graph_rows = [];

		foreach ($ds_ids as $ds) {
			if (!isset($gr_cache[$ds])) {
				$gr_cache[$ds] = array_rekey(
					db_fetch_assoc_prepared('SELECT DISTINCT
						gti.local_graph_id AS id
						FROM graph_templates_item AS gti
						INNER JOIN data_template_rrd AS dtr
						ON gti.task_item_id=dtr.id
						WHERE gti.local_graph_id > 0
						AND dtr.local_data_id = ?',
						[$ds]
					),
					'id', 'id'
				);
			}

			$graph_rows = array_merge($graph_rows, $gr_cache[$ds]);
		}

		$graph_results = '';

		if (cacti_sizeof($graph_rows)) {
			$graph_ids   = implode(',', $graph_rows);
			$graph_array = [0 => '', 1 => ' Graphs[', 2 => $graph_ids, 3 => ']'];

			$graph_results = text_regex_graphs($graph_array, $link);
		}

		$result = $matches[1];

		$ds_titles = get_data_source_titles($ds_ids);

		$sep           = '';
		$ds_matches    = $matches;
		$ds_matches[1] = $ds_matches[3] = '';

		foreach ($ds_ids as $ds_id) {
			$result .= $sep . text_regex_replace($ds_id, $link, 'data_sources.php?action=ds_edit&id=%s', $ds_matches, $ds_titles);
			$sep = ', ';
		}

		$result .= $matches[3];

		if (!empty($graph_results)) {
			$result .= ', ' . $graph_results;
		}
	}

	return $result;
}

function text_regex_poller(array $matches, mixed $link = false) : string {
	static $poller_cache = null;

	if (!cacti_sizeof($poller_cache)) {
		$poller_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM poller'),
			'id',
			'name'
		);
	}

	return _text_regex_replace_ids($matches, $link, 'pollers.php?action=edit&id=%s', $poller_cache);
}

function text_regex_dataquery(array $matches, mixed $link = false) : string {
	static $query_cache = null;

	if (!cacti_sizeof($query_cache)) {
		$query_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM snmp_query'),
			'id',
			'name'
		);
	}

	return _text_regex_replace_ids($matches, $link, 'data_queries.php?action=edit&id=%s', $query_cache);
}

function text_regex_rra(array $matches, mixed $link = false) : string {
	$result = $matches[0];

	$local_data_ids = $matches[2];

	if (strlen($local_data_ids)) {
		$datasource_array  = [0 => '', 1 => ' DS[', 2 => $local_data_ids, 3 => ']'];
		$datasource_result = text_regex_datasource($datasource_array, $link);

		if (strlen($datasource_result)) {
			$result .= ' ' . $datasource_result;
		}
	}

	return $result;
}

function text_regex_graphs(array $matches, mixed $link = false) : string {
	static $graph_cache = null;

	$result = $matches[0];

	$graph_ids = cacti_unique_ids($matches[2]);

	if (cacti_sizeof($graph_ids)) {
		$result    = '';
		$graph_add = CACTI_PATH_URL . 'graph_view.php?page=1&style=selective&action=preview&graph_add=';

		$title = '';
		$i     = 0;

		foreach ($graph_ids as $id) {
			if (!isset($graph_cache[$id])) {
				$graph_cache[$id] = db_fetch_cell_prepared('SELECT title_cache AS title
					FROM graph_templates_graph AS gtg
					WHERE local_graph_id = ?',
					[$id]
				);
			}
		}

		$i = 0;

		foreach ($graph_ids as $id) {
			$graph_add .= ($i > 0 ? '%2C' : '') . $id;
			$title .= ($title != '' ? ', ' : '') . htmle((isset($graph_cache[$id]) ? htmle($graph_cache[$id]) : (string) $id));
			$i++;
		}

		if ($link) {
			$result .= $matches[1] . "<a href='" . htmle($graph_add) . '\'>' . $title . '</a>' . $matches[3];
		} else {
			$result .= $matches[1] . $title . $matches[3];
		}
	}

	return $result;
}

function text_regex_graphtemplates(array $matches, mixed $link = false) : string {
	static $templates_cache = null;

	if (!cacti_sizeof($templates_cache)) {
		$templates_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM graph_templates'),
			'id',
			'name'
		);
	}

	return _text_regex_replace_ids($matches, $link, 'graph_templates.php?action=template_edit&id=%s', $templates_cache);
}

function text_regex_users(array $matches, mixed $link = false) : string {
	static $users_cache = null;

	$result = $matches[0];

	$user_ids = cacti_unique_ids($matches[2]);

	if (cacti_sizeof($user_ids)) {
		$result = '';

		foreach ($user_ids as $id) {
			if (!isset($users_cache[$id])) {
				$users_cache[$id] = db_fetch_cell_prepared('SELECT username
					FROM user_auth
					WHERE id = ?',
					[$id]
				);
			}
		}

		foreach ($user_ids as $id) {
			$result .= text_regex_replace($id, $link, 'user_admin.php?action=user_edit&tab=general&id=%s', $matches, $users_cache);
		}
	}

	return $result;
}

function text_regex_rule(array $matches, mixed $link = false) : string {
	static $rules_cache = null;

	if (!cacti_sizeof($rules_cache)) {
		$rules_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM automation_graph_rules'),
			'id', 'name'
		);
	}

	return _text_regex_replace_ids($matches, $link, 'automation_graph_rules.php?action=edit&id=%s', $rules_cache);
}

function get_keyup_delay() : int {
	$keyup_delay = intval(read_user_setting('autocomplete_delay'));

	if ($keyup_delay < 500) {
		$keyup_delay = 500;
	}

	return $keyup_delay;
}

function cacti_unserialize(string $strobj) : mixed {
	return unserialize($strobj, ['allowed_classes' => false]);
}

function detect_cpu_cores() : int {
	$cpu_cores = 0;

	if (CACTI_SERVER_OS === 'win32') {
		$output = shell_exec('powershell -Command "Get-WmiObject Win32_Processor | Select-Object NumberOfLogicalProcessors"');

		if (!is_null($output) && $output !== false) {
			preg_match_all('/\d+/', $output, $matches);
			$cpu_cores = array_sum($matches[0]);
		}
	} elseif (substr_count(cacti_strtolower(PHP_OS), 'darwin')) {
		$cpu_cores = shell_exec('sysctl -n hw.ncpu');
	} else {
		if (file_exists('/usr/bin/nproc')) {
			$cpu_cores = shell_exec('/usr/bin/nproc');
		} elseif (file_exists('/bin/nproc')) {
			$cpu_cores = shell_exec('/bin/nproc');
		} else {
			$output = shell_exec('nproc');

			if (!is_null($output) && $output !== false) {
				$cpu_cores = $output;
			}
		}
	}

	return intval(trim((string) $cpu_cores));
}

/**
 * wrapper function to emulate pecl stats if it's not installed
 *
 * @param array $items  A list of items to calculate the standard deviation for
 * @param bool  $sample
 *
 * @return mixed False on failure, double otherwise
 */
if (!function_exists('stats_standard_deviation')) {
	function stats_standard_deviation(array $items, bool $sample = false) : mixed {
		$sum         = 0;
		$total_items = 0;

		// remove NaN entries from the data set
		if (cacti_sizeof($items)) {
			foreach ($items as $key => $value) {
				if (is_int($value) || is_float($value)) {
					$total_items++;
					$sum += $value;
				} else {
					unset($items[$key]);
				}
			}
		}

		if (($sample && $total_items === 1) || $total_items === 0) {
			return false;
		}

		$mean  = $sum / $total_items;
		$carry = 0.0;

		foreach ($items as $val) {
			$d = ((float) $val) - $mean;
			$carry += $d * $d;
		}

		if ($sample) {
			--$total_items;
		}

		return sqrt($carry / $total_items);
	}
}

/**
 * cacti_normalize_windows_path - folds a Windows path into a comparable form
 *
 * @param mixed $path The path to normalize
 *
 * @return string The lower cased, forward slashed path
 */
function cacti_normalize_windows_path(mixed $path) : string {
	$lower = strtolower((string) $path);

	/**
	 * Long-path prefixes.  Strip \\?\UNC\ first so the remaining \\ is
	 * preserved for UNC share comparison; then strip bare \\?\ which only
	 * wraps drive-letter paths for filesystem APIs.
	 */
	if (str_starts_with($lower, '\\\\?\\unc\\')) {
		$lower = '\\\\' . substr($lower, 8);
	} elseif (str_starts_with($lower, '\\\\?\\')) {
		$lower = substr($lower, 4);
	}

	$lower = str_replace('\\', '/', $lower);

	// drop trailing slashes except for a lone '/', the drive-root case
	if (strlen($lower) > 1) {
		$lower = rtrim($lower, '/');
	}

	return $lower;
}

/**
 * cacti_path_is_within - checks that a resolved path sits under a base directory
 *
 * @param string    $candidate The path to test
 * @param string    $base      The directory it must stay within
 * @param bool|null $windows   Force Windows comparison rules, null to detect
 *
 * @return bool True when the candidate resolves inside the base
 */
function cacti_path_is_within(string $candidate, string $base, ?bool $windows = null) : bool {
	$resolved = realpath($candidate);

	if ($resolved === false) {
		return false;
	}

	$base_resolved = realpath($base);

	if ($base_resolved === false) {
		return false;
	}

	if ($windows ?? (DIRECTORY_SEPARATOR === '\\')) {
		$resolved      = cacti_normalize_windows_path($resolved);
		$base_resolved = cacti_normalize_windows_path($base_resolved);
	}

	/* rtrim() so a filesystem root ('/') is a prefix of everything below it
	 * instead of being compared as '//'. */
	return str_starts_with($resolved, rtrim($base_resolved, '/') . '/') || $resolved === $base_resolved;
}

/**
 * validate_relative_path_within - validates an untrusted relative path
 *
 * Rejects absolute paths, drive letters, empty or dot segments, and symlinked
 * segments under the base, then confirms the deepest existing ancestor resolves
 * inside the base. A not-yet-created entry (including nested directories that
 * an archive restore has not built yet) is allowed, mirroring
 * data_source_path_within_rra().
 *
 * @param mixed  $path     The untrusted relative path
 * @param string $base_dir The base directory the path must stay within
 *
 * @return mixed The validated absolute path, or false when invalid
 */
function validate_relative_path_within(mixed $path, string $base_dir) : mixed {
	if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
		return false;
	}

	$normalized = str_replace('\\', '/', $path);

	if ($normalized === '' || $normalized[0] === '/' || preg_match('/^[a-zA-Z]:\//', $normalized)) {
		return false;
	}

	$parts = [];

	foreach (explode('/', $normalized) as $part) {
		if ($part === '' || $part === '.' || $part === '..') {
			return false;
		}

		$parts[] = $part;
	}

	$base_real = realpath($base_dir);

	if ($base_real === false) {
		return false;
	}

	$candidate = $base_real . '/' . implode('/', $parts);

	// block symlink pivots under writable base paths, and remember the deepest
	// ancestor that actually exists
	$walk             = $base_real;
	$deepest_existing = $base_real;

	foreach ($parts as $part) {
		$walk .= '/' . $part;

		// is_link() before file_exists(): file_exists() follows the link and is
		// false for a dangling symlink, so a symlink segment whose target does
		// not exist yet would otherwise be accepted.
		if (is_link($walk)) {
			return false;
		}

		if (file_exists($walk)) {
			$deepest_existing = $walk;
		}
	}

	/**
	 * A not-yet-created entry is judged by its deepest existing ancestor, so a
	 * nested archive directory that has not been created yet is not mistaken
	 * for an escape. Every segment is a plain name and no walked segment is a
	 * symlink, so the full candidate stays within the base.
	 */
	$resolved = realpath($deepest_existing);

	return $resolved !== false && cacti_path_is_within($resolved, $base_real) ? $candidate : false;
}

/**
 * cacti_path_root - returns the root of a '/'-separated path
 *
 * A leading '/' (POSIX, or a UNC path once its backslashes are folded) is the
 * root '/'.  A drive letter followed by '/' or ending the string is a Windows
 * root such as 'C:/'.  Drive roots are recognised on every platform, so a
 * Windows-style absolute path supplied on POSIX is treated as absolute and
 * fails containment rather than being read as a relative directory 'C:'.
 *
 * @param string $path A path with '/' separators
 *
 * @return string The root ('/', 'C:/') or '' for a relative path
 */
function cacti_path_root(string $path) : string {
	if (str_starts_with($path, '/')) {
		return '/';
	}

	if (preg_match('#^[A-Za-z]:(/|$)#', $path)) {
		return substr($path, 0, 2) . '/';
	}

	return '';
}

/**
 * cacti_path_canonicalize - lexically canonicalizes a path
 *
 * Backslashes become '/', repeated separators collapse, '.' segments are
 * dropped and '..' removes the preceding segment.  A relative path keeps any
 * leading '..' it cannot resolve; an absolute path drops '..' at the root, so
 * '/a/../../b' is '/b'.  The result has no trailing slash except for a bare
 * root.  The filesystem is never consulted, so symlinks are not resolved and
 * '~' is an ordinary name.
 *
 * @param string $path The path to canonicalize
 *
 * @return string The canonical path, or '' for an empty path
 */
function cacti_path_canonicalize(string $path) : string {
	$path = str_replace('\\', '/', $path);
	$root = cacti_path_root($path);
	$rest = (string) substr($path, strlen(rtrim($root, '/')));

	$parts = [];

	foreach (explode('/', $rest) as $part) {
		if ($part === '' || $part === '.') {
			continue;
		}

		if ($part === '..' && $parts !== [] && end($parts) !== '..') {
			array_pop($parts);

			continue;
		}

		if ($part !== '..' || $root === '') {
			$parts[] = $part;
		}
	}

	return $root . implode('/', $parts);
}

/**
 * cacti_path_is_base_path - lexically tests whether a path lies under a base
 *
 * Both paths are canonicalized first.  The comparison appends a separator so
 * '/base/foobar' is not under '/base/foo', and is case sensitive.  A path is
 * under itself.
 *
 * @param string $base The base path
 * @param string $path The path to test
 *
 * @return bool True when $path equals $base or lies below it
 */
function cacti_path_is_base_path(string $base, string $path) : bool {
	$base = cacti_path_canonicalize($base);
	$path = cacti_path_canonicalize($path);

	if ($base === '' || $path === '') {
		return false;
	}

	return str_starts_with($path . '/', rtrim($base, '/') . '/');
}

/**
 * cacti_path_within - resolves an untrusted path against a trusted base
 *
 * Containment is checked twice.  The candidate is first resolved against the
 * base lexically with cacti_path_canonicalize(), and anything that climbs out
 * with '..' or names an unrelated absolute path is rejected.  The deepest part
 * of the result that exists is then resolved with realpath(), following every
 * symlink, and must still lie inside the real base (cacti_path_is_within()).
 * A symlink whose target stays inside the base is accepted; one that leads out
 * is rejected, and so is a dangling symlink, whose eventual target is unknown.
 * Segments that do not exist yet are allowed, so the helper also suits a file
 * that is about to be written.
 *
 * Unlike validate_relative_path_within(), the candidate may be absolute or
 * contain '.' and '..', and in-base symlinks are followed rather than refused.
 * The return value is the physical location that was checked, with '/'
 * separators, so the caller uses that rather than a path through a symlink
 * that could be repointed after the check.
 *
 * @param string $base      The trusted absolute base directory, which must exist
 * @param string $candidate An untrusted path, relative to $base or absolute
 *
 * @return string|false The contained physical path, or false when the
 *                      candidate escapes the base or either input is invalid
 */
function cacti_path_within(string $base, string $candidate) : string|false {
	/* A null byte throws a ValueError from the filesystem functions, and a
	 * stream wrapper is never a contained local path. */
	foreach ([$base, $candidate] as $path) {
		if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')) {
			return false;
		}
	}

	$abs_base = cacti_path_canonicalize($base);

	if (cacti_path_root($abs_base) === '') {
		return false;
	}

	$candidate = str_replace('\\', '/', $candidate);
	$abs_cand  = cacti_path_canonicalize(cacti_path_root($candidate) !== '' ? $candidate : $abs_base . '/' . $candidate);

	if (!cacti_path_is_base_path($abs_base, $abs_cand)) {
		return false;
	}

	/* Resolve the base as given, not its lexical form.  Canonicalizing folds a
	 * UNC root (\\server\share) to '/server/share', which Windows reads as a
	 * directory on the current drive, so the walk starts from the native
	 * resolved base instead. */
	$real_base = realpath($base);

	if ($real_base === false || !is_dir($real_base)) {
		return false;
	}

	$relative = ltrim(substr($abs_cand, strlen($abs_base)), '/');
	$existing = $real_base;
	$missing  = [];

	if ($relative !== '') {
		$walk = rtrim($real_base, '/\\');

		foreach (explode('/', $relative) as $segment) {
			$walk .= '/' . $segment;

			if ($missing === [] && file_exists($walk)) {
				$existing = $walk;

				continue;
			}

			/* file_exists() follows a link and is false for a dangling one,
			 * whose target cannot be checked and could later lie anywhere. */
			if (is_link($walk)) {
				return false;
			}

			$missing[] = $segment;
		}
	}

	$real_target = realpath($existing);

	if ($real_target === false || !cacti_path_is_within($real_target, $real_base)) {
		return false;
	}

	$real_target = str_replace('\\', '/', $real_target);

	if ($missing === []) {
		return $real_target;
	}

	return rtrim($real_target, '/') . '/' . implode('/', $missing);
}

/**
 * Log an administrative action performed on a user account.
 *
 * @param mixed $user   Username of the affected account.
 * @param mixed $action Action that was performed.
 *
 * @return bool Whether the message was written to the Cacti log.
 */
function log_user_action($user, $action) {
	if (!is_string($user) || !is_string($action)) {
		return false;
	}

	$clean = static function (string $value) : string {
		return preg_replace('/[\x00-\x1f\x7f]/', '', $value) ?? '';
	};
	$user   = $clean($user);
	$action = $clean($action);

	if ($user === '' || $action === '') {
		return false;
	}

	if (!empty($_SESSION['sess_user_id'])) {
		$acting_user_id = $_SESSION['sess_user_id'];
		$acting_user    = get_username($acting_user_id);

		if (!is_string($acting_user) || $acting_user === '') {
			$acting_user = 'user ID ' . $acting_user_id;
		}
	} elseif (PHP_SAPI === 'cli') {
		$acting_user = get_execution_user();

		if ($acting_user === '') {
			$acting_user = 'unknown user';
		}

		$acting_user .= ' (CLI)';
	} else {
		$acting_user = 'unknown user';
	}

	$acting_user = $clean($acting_user);

	return cacti_log("NOTE: User '$user' was $action by user '$acting_user'", false, PHP_SAPI === 'cli' ? 'AUTHC' : 'AUTH');
}

/**
 * Replacement for the deprecated spl_object_hash starting in php 8.6
 *
 * @param object $object The object to hash
 *
 * @return string|bool A hash of the object
 */
function cacti_object_hash($object) {
	if (is_object($object)) {
		return (string) sprintf('%016x0000000000000000', spl_object_id($object));
	} else {
		return false;
	}
}
