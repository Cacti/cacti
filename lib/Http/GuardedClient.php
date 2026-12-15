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
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A Guzzle client whose handler stack cannot be replaced or reached.
 *
 * Guzzle lets each request name its own handler, and hands its stack out
 * through getConfig(). Either would send a request past the address guard, so
 * this client drops the option and keeps the stack to itself.
 */
final class GuardedClient implements ClientInterface, \Psr\Http\Client\ClientInterface {
	public function __construct(private readonly Client $client) {
	}

	public function send(RequestInterface $request, array $options = []) : ResponseInterface {
		return $this->client->send($request, self::withoutHandler($options));
	}

	public function sendAsync(RequestInterface $request, array $options = []) : PromiseInterface {
		return $this->client->sendAsync($request, self::withoutHandler($options));
	}

	public function sendRequest(RequestInterface $request) : ResponseInterface {
		return $this->client->sendRequest($request);
	}

	public function request(string $method, $uri = '', array $options = []) : ResponseInterface {
		return $this->client->request($method, $uri, self::withoutHandler($options));
	}

	public function requestAsync(string $method, $uri = '', array $options = []) : PromiseInterface {
		return $this->client->requestAsync($method, $uri, self::withoutHandler($options));
	}

	public function getConfig(?string $option = null) {
		$config = self::withoutHandler((array) $this->client->getConfig());

		return $option === null ? $config : ($config[$option] ?? null);
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return array<string, mixed>
	 */
	private static function withoutHandler(array $options) : array {
		unset($options['handler']);

		return $options;
	}
}
