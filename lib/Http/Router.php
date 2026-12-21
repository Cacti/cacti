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

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Native Cacti REST router with nested route groups, parameter constraints,
 * and middleware support (replacing Slim).
 *
 * It matches the way the API behaved under Slim: the path is URL-decoded
 * before matching, a trailing slash is a different path, and middleware
 * added to a group, or to the router itself, wraps every route in it no
 * matter whether the route was added before or after the middleware.
 */
final class Router {
	/** @var list<array{method: string, pattern: string, regex: string, handler: Closure, scopes: list<int>}> */
	private array $routes = [];

	/**
	 * Middleware per scope.  Scope 0 is the router; each group() call opens a new one.
	 *
	 * @var array<int, list<Closure>>
	 */
	private array $middleware = [0 => []];

	/** @var list<int> The scopes enclosing the routes being added, outermost first */
	private array $scopes = [0];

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
			'scopes'     => $this->scopes,
		];

		return $this;
	}

	/**
	 * Add middleware to the current group, or to the router outside any group.
	 * It receives the request and the next handler and returns a Response.
	 */
	public function use(callable $middleware) : self {
		$this->middleware[end($this->scopes)][] = Closure::fromCallable($middleware);

		return $this;
	}

	public function group(string $prefix, callable $callback) : self {
		$prevPrefix   = $this->prefix;
		$scope        = count($this->middleware);
		$this->prefix = self::joinPaths($prevPrefix, $prefix);

		$this->middleware[$scope] = [];
		$this->scopes[]           = $scope;

		try {
			$callback($this);
		} finally {
			$this->prefix = $prevPrefix;
			array_pop($this->scopes);
		}

		return $this;
	}

	public function dispatch(Request $request, bool $developerMode = false) : Response {
		// Slim matched against the decoded path too
		$path         = rawurldecode($request->path());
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
			$middleware   = [];

			foreach ($route['scopes'] as $scope) {
				array_push($middleware, ...$this->middleware[$scope]);
			}

			foreach (array_reverse($middleware) as $mw) {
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

	/**
	 * Turn a route pattern into a regex.  Only the {name} and {name:regex}
	 * placeholders are regex; every other character is matched literally.
	 * Braces inside a constraint, as in {code:\d{5}}, are counted so the
	 * placeholder ends at its own closing brace.
	 *
	 * @throws InvalidArgumentException When a placeholder is not closed or not named.
	 */
	private static function compilePattern(string $pattern) : string {
		$regex  = '';
		$length = strlen($pattern);
		$i      = 0;

		while ($i < $length) {
			$open = strpos($pattern, '{', $i);

			if ($open === false) {
				$regex .= preg_quote(substr($pattern, $i), '#');

				break;
			}

			$regex .= preg_quote(substr($pattern, $i, $open - $i), '#');
			$depth  = 0;
			$close  = null;
			$class  = false;

			for ($j = $open; $j < $length; $j++) {
				if ($pattern[$j] === '\\') {
					// an escaped character, such as \{ in a constraint, is not a brace
					$j++;
				} elseif ($class) {
					// a brace inside a character class, as in [{}], is not counted either
					$class = $pattern[$j] !== ']';
				} elseif ($pattern[$j] === '[') {
					$class = true;

					// a ']' first in a class, after an optional '^', is a literal ']'
					if (($pattern[$j + 1] ?? '') === '^') {
						$j++;
					}

					if (($pattern[$j + 1] ?? '') === ']') {
						$j++;
					}
				} elseif ($pattern[$j] === '{') {
					$depth++;
				} elseif ($pattern[$j] === '}' && --$depth === 0) {
					$close = $j;

					break;
				}
			}

			if ($close === null) {
				throw new InvalidArgumentException(sprintf("Unclosed placeholder in route '%s'.", $pattern));
			}

			$placeholder = substr($pattern, $open + 1, $close - $open - 1);

			if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)(?::(.+))?$/s', $placeholder, $m) !== 1) {
				throw new InvalidArgumentException(sprintf("Invalid placeholder '{%s}' in route '%s'.", $placeholder, $pattern));
			}

			// '#' is the delimiter, so a '#' the constraint has not already escaped is escaped here
			$regex .= '(?P<' . $m[1] . '>' . (isset($m[2]) ? preg_replace('/(?<!\\\\)((?:\\\\{2})*)#/', '$1\\\\#', $m[2]) : '[^/]+') . ')';
			$i      = $close + 1;
		}

		// D: '$' must not match before a trailing line end, such as a decoded %0A
		$regex = '#^' . $regex . '$#D';

		// a regex that does not compile would never match; refuse it now instead
		if (@preg_match($regex, '') === false) {
			throw new InvalidArgumentException(sprintf("Route '%s' does not compile as a regular expression.", $pattern));
		}

		return $regex;
	}
}
