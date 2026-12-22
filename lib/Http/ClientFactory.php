<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;

/**
 * Builds the HTTP client for outbound requests from Cacti.
 *
 * By default a client verifies TLS, refuses redirects, has finite timeouts and
 * speaks only http and https. A caller can change those per request. What a
 * caller cannot change is the address guard: every request, and every hop of
 * a redirect, is refused unless its host resolves only to public addresses (or
 * to private ones, for an origin named in PRIVATE_ORIGINS),
 * the connection is pinned to those addresses, TLS verification cannot be
 * switched off, and raw cURL, proxy and handler options are dropped. The proxy
 * in the Cacti settings is used when there is one, and must then enforce the
 * address policy itself, because it resolves the host name. Proxy variables in
 * the server's environment are ignored. The client implements
 * both Guzzle's and PSR-18's ClientInterface. Do not construct a Guzzle client
 * elsewhere.
 */
final class ClientFactory {
	public const TIMEOUT = 10;

	public const CONNECT_TIMEOUT = 5;

	/**
	 * The largest response body cacti_http() accepts when the caller sets no
	 * max_bytes, in bytes as sent.
	 */
	public const MAX_BYTES = 16 * 1024 * 1024;

	/**
	 * Request option: a list of AddressGuard::origin() values whose host may
	 * resolve to a private or loopback address. An administrator must have opted
	 * in for each one.
	 */
	public const PRIVATE_ORIGINS = 'cacti_private_network_origins';

	private static ?GuardedClient $shared = null;

	/**
	 * @param callable|null                               $handler  The transport. Defaults to
	 *                                                              Guzzle's cURL handler; tests pass a mock handler.
	 * @param (callable(string, bool): list<string>)|null $resolver Returns the safe
	 *                                                              addresses of a host, see SafeAddressMiddleware. Defaults to AddressGuard.
	 * @param array<string, mixed>                        $defaults Request options that
	 *                                                              replace the defaults below, for a caller with a different need.
	 * @param (callable(): string)|null                   $proxy    Returns the proxy
	 *                                                              URL, or '' for none. Defaults to the Cacti settings.
	 *
	 * @throws \RuntimeException When no handler is given and cURL is unavailable.
	 */
	public static function create(?callable $handler = null, ?callable $resolver = null, array $defaults = [], ?callable $proxy = null) : GuardedClient {
		if (array_key_exists('handler', $defaults)) {
			throw new \InvalidArgumentException('Pass the transport as the first argument; the handler stack carries the address guard');
		}

		if ($handler === null) {
			// Guzzle falls back to PHP streams without cURL, and that handler
			// ignores the address pin. Refuse instead.
			if (!function_exists('curl_init')) {
				throw new \RuntimeException('The PHP cURL extension is required for outbound HTTP requests');
			}

			$handler = new CurlHandler();
		}

		$stack = HandlerStack::create($handler);
		$stack->push(new SafeAddressMiddleware($resolver, $proxy), 'cacti_safe_address');

		return new GuardedClient(new Client($defaults + [
			'handler'                       => $stack,
			RequestOptions::TIMEOUT         => self::TIMEOUT,
			RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT,
			RequestOptions::ALLOW_REDIRECTS => false,
			RequestOptions::VERIFY          => true,
			RequestOptions::HTTP_ERRORS     => false,
			RequestOptions::PROTOCOLS       => ['http', 'https'],
			// Responses are returned as sent, so a small compressed body cannot
			// expand in memory.
			RequestOptions::DECODE_CONTENT  => false,
			RequestOptions::HEADERS         => ['User-Agent' => 'Cacti', 'Accept' => '*/*'],
		]));
	}

	/**
	 * The client cacti_http() sends through.
	 */
	public static function shared() : GuardedClient {
		return self::$shared ??= self::create();
	}

	/**
	 * Replace the shared client, or pass null to build a fresh one on next use.
	 */
	public static function setShared(?GuardedClient $client) : void {
		self::$shared = $client;
	}
}
