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
 */

declare(strict_types = 1);

namespace Cacti\Psr;

use Closure;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * SSRF-hardened PSR-18 HTTP client for Cacti outbound requests.
 */
final class HttpClient implements ClientInterface {
	private int $timeout;
	private bool $allowPrivate;
	private Closure $transport;

	public function __construct(int $timeout = 10, bool $allowPrivate = false, ?callable $transport = null) {
		$this->timeout      = max(1, min(60, $timeout));
		$this->allowPrivate = $allowPrivate;
		$transport ??= $this->curlTransport(...);
		$this->transport = Closure::fromCallable($transport);
	}

	public function sendRequest(RequestInterface $request) : ResponseInterface {
		$uri    = $request->getUri();
		$scheme = strtolower($uri->getScheme());
		$host   = trim($uri->getHost(), '[]');

		if (!in_array($scheme, ['http', 'https'], true) || $host === '' || $uri->getUserInfo() !== '') {
			throw new HttpRequestException('Invalid or unsafe outbound HTTP request URI.', $request);
		}

		if (!$this->allowPrivate) {
			if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
				if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
					throw new HttpRequestException('Outbound HTTP requests must not target private or reserved IPs.', $request);
				}
			} else {
				$resolved = gethostbynamel($host);

				if ($resolved === false || $resolved === []) {
					throw new HttpNetworkException(sprintf("Unable to resolve host '%s'.", $host), $request);
				}

				foreach ($resolved as $ip) {
					if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
						throw new HttpRequestException('Outbound HTTP host resolved to a private or reserved IP.', $request);
					}
				}
			}
		}

		return ($this->transport)($request, $this->timeout);
	}

	private function curlTransport(RequestInterface $request, int $timeout) : ResponseInterface {
		if (!function_exists('curl_init')) {
			throw new HttpNetworkException('The cURL extension is required for outbound HTTP.', $request);
		}

		$ch = curl_init((string) $request->getUri());

		if ($ch === false) {
			throw new HttpNetworkException('Unable to initialize cURL handle.', $request);
		}

		$headers = [];

		foreach ($request->getHeaders() as $name => $values) {
			foreach ($values as $value) {
				$headers[] = $name . ': ' . $value;
			}
		}

		$responseHeaders = [];

		$method = $request->getMethod();

		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST  => $method !== '' ? $method : 'GET',
			CURLOPT_POSTFIELDS     => (string) $request->getBody(),
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
			CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders) : int {
				$len   = strlen($headerLine);
				$parts = explode(':', $headerLine, 2);

				if (count($parts) === 2) {
					$responseHeaders[trim($parts[0])][] = trim($parts[1]);
				}

				return $len;
			},
		]);

		$body  = curl_exec($ch);
		$error = curl_error($ch);

		if ($body === false || $error !== '') {
			throw new HttpNetworkException($error !== '' ? $error : 'HTTP transport failed.', $request);
		}

		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

		return new Psr7Response($status > 0 ? $status : 200, $responseHeaders, is_string($body) ? $body : '');
	}
}
