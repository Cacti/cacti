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

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle middleware that refuses unsafe targets and pins the rest.
 *
 * It sits next to the handler, below the redirect middleware, so every hop of
 * a redirected request is checked and pinned as well as the first.
 */
final class SafeAddressMiddleware {
	/** @var \Closure(string, bool, ?float): list<string> */
	private \Closure $resolver;

	/** @var \Closure(): string */
	private \Closure $proxy;

	/**
	 * @param (callable(string, bool, ?float): list<string>)|null $resolver Returns the safe
	 *                                                                      addresses of a host, or [] to refuse it. The second argument tells
	 *                                                                      whether private addresses are allowed, the third how many seconds
	 *                                                                      the lookup may take (null for no limit). Defaults to AddressGuard.
	 * @param (callable(): string)|null                           $proxy    Returns the proxy URL, or '' for none. Defaults to the Cacti settings.
	 */
	public function __construct(?callable $resolver = null, ?callable $proxy = null) {
		$this->proxy    = $proxy !== null ? $proxy(...) : ProxySetting::fromSettings(...);
		$this->resolver = $resolver !== null ? $resolver(...) : static fn (string $host, bool $allowPrivate, ?float $timeout = null) : array => AddressGuard::safeAddresses($host, null, $allowPrivate, $timeout);
	}

	/**
	 * @param callable(RequestInterface, array<string, mixed>): PromiseInterface $handler
	 *
	 * @return \Closure(RequestInterface, array<string, mixed>): PromiseInterface
	 */
	public function __invoke(callable $handler) : \Closure {
		return function (RequestInterface $request, array $options) use ($handler) : PromiseInterface {
			$uri    = $request->getUri();
			$scheme = strtolower($uri->getScheme());
			$host   = $uri->getHost();

			if ($host === '' || !in_array($scheme, ['http', 'https'], true)) {
				return Create::rejectionFor(new UnsafeTargetException('Unsupported URL scheme'));
			}

			if (!AddressGuard::isCanonicalHost($host)) {
				return Create::rejectionFor(new UnsafeTargetException('Invalid target host'));
			}

			// Private space is open only to an origin the caller named. Each hop
			// is compared again, so a redirect elsewhere loses the permission.
			$origins      = (array) ($options[ClientFactory::PRIVATE_ORIGINS] ?? []);
			$allowPrivate = in_array(AddressGuard::origin((string) $uri), $origins, true);
			$timeout      = (float) ($options['timeout'] ?? 0);
			$started      = microtime(true);
			$ips          = ($this->resolver)($host, $allowPrivate, $timeout > 0 ? $timeout : null);

			// The timeout covers the name lookup too, so the transfer gets what is
			// left of it.
			if ($timeout > 0) {
				$remaining = $timeout - (microtime(true) - $started);

				// cURL counts in whole milliseconds and reads 0 as no limit.
				if ($remaining < 0.001) {
					return Create::rejectionFor(new ConnectException('Timed out', $request, null, ['error' => 'Timed out']));
				}

				$options['timeout'] = $remaining;

				if ((float) ($options['connect_timeout'] ?? 0) > $remaining) {
					$options['connect_timeout'] = $remaining;
				}
			}

			if ($ips === []) {
				return Create::rejectionFor(new UnsafeTargetException('Target host resolves to a disallowed address'));
			}

			$port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);

			// The pin is the only raw cURL option a request may carry. Anything a
			// caller passed here could redirect the connection after the check.
			// TLS still verifies the certificate against the host name; the pin
			// only fixes which address the connection goes to.
			$options['curl'] = [CURLOPT_RESOLVE => AddressGuard::pins($host, $port, $ips)];

			// cURL would hand an open connection to a later request for the same
			// host and port, even one that may not use a private address.
			if ($allowPrivate) {
				$options['curl'][CURLOPT_FORBID_REUSE] = true;
			}

			// A proxy resolves the host itself, which makes the pin meaningless, so
			// only the one in the Cacti settings is used, and it must apply the
			// same address policy. The option is always set: without it the
			// handler falls back to the proxy variables in the environment. A
			// private address that was allowed above is reached directly, because
			// a proxy with that policy has to refuse it.
			try {
				$options['proxy'] = $allowPrivate && AddressGuard::allPublic($ips) === [] ? '' : ($this->proxy)();
			} catch (UnsafeTargetException $e) {
				return Create::rejectionFor($e);
			}

			// A CA bundle path is allowed; turning verification off is not.
			if (($options['verify'] ?? true) === false) {
				$options['verify'] = true;
			}

			return $handler($request, $options);
		};
	}
}
