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

use Cacti\Http\Psr\Psr15MiddlewareAdapter;
use Closure;
use Psr\Http\Server\MiddlewareInterface;
use Throwable;

/**
 * Native Cacti REST router with nested route groups, parameter constraints,
 * and middleware support (replacing Slim).
 */
final class Router {
	/** @var list<array{method: string, pattern: string, regex: string, handler: Closure, middleware: list<Closure>}> */
	private array $routes = [];

	/** @var list<Closure> */
	private array $middleware = [];

	private string $prefix = '';

	public function get(string $pattern, callable $handler) : self {
		return $this->add('GET', $pattern, $handler);
	}

	public function post(string $pattern, callable $handler) : self {
		return $this->add('POST', $pattern, $handler);
	}

	public function put(string $pattern, callable $handler) : self {
		return $this->add('PUT', $pattern, $handler);
	}

	public function patch(string $pattern, callable $handler) : self {
		return $this->add('PATCH', $pattern, $handler);
	}

	public function delete(string $pattern, callable $handler) : self {
		return $this->add('DELETE', $pattern, $handler);
	}

	public function any(string $pattern, callable $handler) : self {
		return $this->add('*', $pattern, $handler);
	}

	public function add(string $method, string $pattern, callable $handler) : self {
		$fullPattern    = self::joinPaths($this->prefix, $pattern);
		$this->routes[] = [
			'method'     => strtoupper(trim($method)),
			'pattern'    => $fullPattern,
			'regex'      => self::compilePattern($fullPattern),
			'handler'    => Closure::fromCallable($handler),
			'middleware' => $this->middleware,
		];

		return $this;
	}

	public function use(callable|MiddlewareInterface $middleware) : self {
		$this->middleware[] = $middleware instanceof MiddlewareInterface
			? Psr15MiddlewareAdapter::wrap($middleware)
			: Closure::fromCallable($middleware);

		return $this;
	}

	public function group(string $prefix, callable $callback) : self {
		$prevPrefix     = $this->prefix;
		$prevMiddleware = $this->middleware;
		$this->prefix   = self::joinPaths($prevPrefix, $prefix);

		try {
			$callback($this);
		} finally {
			$this->prefix     = $prevPrefix;
			$this->middleware = $prevMiddleware;
		}

		return $this;
	}

	public function dispatch(Request $request, bool $developerMode = false) : Response {
		$path         = $request->path();
		$method       = $request->method();
		$allowed      = [];

		foreach ($this->routes as $route) {
			if (preg_match($route['regex'], $path, $matches) !== 1) {
				continue;
			}

			if ($route['method'] !== '*' && $route['method'] !== $method) {
				$allowed[$route['method']] = true;

				continue;
			}

			$params = [];

			foreach ($matches as $key => $value) {
				if (is_string($key)) {
					$params[$key] = $value;
				}
			}

			$boundRequest = $request->withParams($params);
			$pipeline     = $route['handler'];

			foreach (array_reverse($route['middleware']) as $mw) {
				$next     = $pipeline;
				$pipeline = static fn (Request $req) : Response => $mw($req, $next);
			}

			try {
				$response = $pipeline($boundRequest);

				return $response instanceof Response ? $response : Response::json($response);
			} catch (Throwable $e) {
				return self::errorResponse($e, $developerMode);
			}
		}

		if ($allowed !== []) {
			$allowList = array_keys($allowed);
			sort($allowList);

			return Response::json(['error' => 'Method Not Allowed'], 405, [
				'Allow' => implode(', ', $allowList),
			]);
		}

		return Response::json(['error' => 'Not Found'], 404);
	}

	public function run(bool $developerMode = false) : void {
		$this->dispatch(Request::fromGlobals(), $developerMode)->send();
	}

	private static function errorResponse(Throwable $e, bool $developerMode) : Response {
		if (function_exists('cacti_log')) {
			cacti_log('ERROR: API exception: ' . $e->getMessage(), false, 'API');
		}

		if (!$developerMode) {
			return Response::json(['error' => 'Internal Server Error'], 500);
		}

		return Response::json([
			'error'   => $e->getMessage(),
			'type'    => $e::class,
			'file'    => $e->getFile(),
			'line'    => $e->getLine(),
		], 500);
	}

	private static function joinPaths(string $prefix, string $pattern) : string {
		$combined = trim($prefix, '/') . '/' . trim($pattern, '/');
		$trimmed  = '/' . trim($combined, '/');

		return $trimmed === '' ? '/' : $trimmed;
	}

	private static function compilePattern(string $pattern) : string {
		$regex = preg_replace_callback(
			'/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([^}]+))?\}/',
			static function (array $m) : string {
				$name       = $m[1];
				$constraint = $m[2] ?? '[^/]+';

				return '(?P<' . $name . '>' . $constraint . ')';
			},
			$pattern
		);

		return '#^' . ($regex ?? preg_quote($pattern, '#')) . '$#';
	}
}
