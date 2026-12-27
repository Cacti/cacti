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

namespace Cacti\Http;

use InvalidArgumentException;
use JsonException;

/**
 * Cacti-idiomatic HTTP request abstraction (replacing external HTTP foundation / PSR-7 wrappers).
 */
final class Request {
	private string $method;
	private string $path;

	/** @var array<string, mixed> */
	private array $query;

	/** @var array<string, mixed> */
	private array $post;

	/** @var array<string, string> */
	private array $headers;

	/** @var array<string, mixed> */
	private array $server;

	private string $body;

	/** @var array<string, string> */
	private array $params;

	/**
	 * @param array<string, mixed>  $query
	 * @param array<string, mixed>  $post
	 * @param array<string, string> $headers
	 * @param array<string, mixed>  $server
	 * @param array<string, string> $params
	 */
	private function __construct(string $method, string $path, array $query, array $post,
		array $headers, array $server, string $body, array $params = []) {
		$this->method  = strtoupper(trim($method));
		$this->path    = self::normalizePath($path);
		$this->query   = $query;
		$this->post    = $post;
		$this->headers = self::normalizeHeaders($headers);
		$this->server  = $server;
		$this->body    = $body;
		$this->params  = $params;
	}

	public static function fromGlobals() : self {
		$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
		$uri    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
		$path   = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');

		$headers = [];

		foreach ($_SERVER as $key => $value) {
			if (!is_string($key) || !is_scalar($value)) {
				continue;
			}

			if (str_starts_with($key, 'HTTP_')) {
				$name           = str_replace('_', '-', substr($key, 5));
				$headers[$name] = (string) $value;
			} elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
				$name           = str_replace('_', '-', $key);
				$headers[$name] = (string) $value;
			}
		}

		$rawBody = file_get_contents('php://input');

		return new self(
			$method,
			$path,
			$_GET,
			$_POST,
			$headers,
			$_SERVER,
			is_string($rawBody) ? $rawBody : ''
		);
	}

	/**
	 * @param array<string, mixed>  $query
	 * @param array<string, mixed>  $post
	 * @param array<string, string> $headers
	 * @param array<string, mixed>  $server
	 */
	public static function create(string $method, string $uri, array $query = [], array $post = [],
		array $headers = [], array $server = [], string $body = '') : self {
		$parsedPath  = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
		$parsedQuery = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');

		if ($parsedQuery !== '') {
			$uriParams = [];
			parse_str($parsedQuery, $uriParams);

			foreach ($uriParams as $k => $v) {
				$key = (string) $k;

				if (!array_key_exists($key, $query)) {
					$query[$key] = $v;
				}
			}
		}

		return new self($method, $parsedPath, $query, $post, $headers, $server, $body);
	}

	public function method() : string {
		return $this->method;
	}

	public function isMethod(string $method) : bool {
		return $this->method === strtoupper(trim($method));
	}

	public function path() : string {
		return $this->path;
	}

	public function query(string $key, mixed $default = null) : mixed {
		return $this->query[$key] ?? $default;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function allQuery() : array {
		return $this->query;
	}

	public function post(string $key, mixed $default = null) : mixed {
		return $this->post[$key] ?? $default;
	}

	public function header(string $name, ?string $default = null) : ?string {
		return $this->headers[strtolower($name)] ?? $default;
	}

	/**
	 * @return array<string, string>
	 */
	public function headers() : array {
		return $this->headers;
	}

	public function body() : string {
		return $this->body;
	}

	/**
	 * @return array<mixed, mixed>
	 */
	public function json() : array {
		if (trim($this->body) === '') {
			return [];
		}

		try {
			$decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new InvalidArgumentException('Invalid JSON request body: ' . $e->getMessage(), 0, $e);
		}

		if (!is_array($decoded)) {
			throw new InvalidArgumentException('JSON request body must decode to an array or object.');
		}

		return $decoded;
	}

	public function param(string $name, ?string $default = null) : ?string {
		return $this->params[$name] ?? $default;
	}

	/**
	 * @param array<string, string> $params
	 */
	public function withParams(array $params) : self {
		return new self(
			$this->method,
			$this->path,
			$this->query,
			$this->post,
			$this->headers,
			$this->server,
			$this->body,
			$params
		);
	}

	/**
	 * The same request with other query parameters.
	 *
	 * @param array<string, mixed> $query
	 */
	public function withQuery(array $query) : self {
		return new self(
			$this->method,
			$this->path,
			$query,
			$this->post,
			$this->headers,
			$this->server,
			$this->body,
			$this->params
		);
	}

	/**
	 * The same request for another path, such as the one below a front controller.
	 */
	public function withPath(string $path) : self {
		return new self(
			$this->method,
			$path,
			$this->query,
			$this->post,
			$this->headers,
			$this->server,
			$this->body,
			$this->params
		);
	}

	public function clientIp() : string {
		if (function_exists('get_client_addr')) {
			$addr = get_client_addr();

			if (is_string($addr) && $addr !== '') {
				return $addr;
			}
		}

		return (string) ($this->server['REMOTE_ADDR'] ?? '127.0.0.1');
	}

	/**
	 * Make the path absolute.  A trailing slash is kept: under Slim '/v1/hosts/'
	 * and '/v1/hosts' were different paths, and the router keeps them apart.
	 */
	private static function normalizePath(string $path) : string {
		return '/' . ltrim($path, '/');
	}

	/**
	 * @param array<string, string> $headers
	 *
	 * @return array<string, string>
	 */
	private static function normalizeHeaders(array $headers) : array {
		$normalized = [];

		foreach ($headers as $key => $value) {
			$normalized[strtolower(trim((string) $key))] = (string) $value;
		}

		return $normalized;
	}
}
