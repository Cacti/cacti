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

namespace Cacti\Http\Psr;

use Cacti\Http\Request;
use Cacti\Http\Response;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Bidirectional bridge between Cacti\Http\Request/Response and PSR-7 messages.
 */
final class Psr7Bridge {
	public static function toPsrRequest(Request $request) : ServerRequestInterface {
		$psr = (new ServerRequest(
			$request->method(),
			$request->path(),
			$request->headers(),
			$request->body()
		))->withQueryParams($request->allQuery());

		return $psr;
	}

	public static function fromPsrRequest(ServerRequestInterface $psr, ?Request $base = null) : Request {
		$headers = [];

		foreach ($psr->getHeaders() as $name => $values) {
			$headers[$name] = implode(', ', $values);
		}

		$uri = (string) $psr->getUri();
		$req = Request::create(
			$psr->getMethod(),
			$uri !== '' ? $uri : ($base ? $base->path() : '/'),
			$psr->getQueryParams(),
			is_array($psr->getParsedBody()) ? $psr->getParsedBody() : [],
			$headers,
			$psr->getServerParams(),
			(string) $psr->getBody()
		);

		return $req;
	}

	public static function toPsrResponse(Response $response) : ResponseInterface {
		return new Psr7Response(
			$response->status(),
			$response->headers(),
			$response->body()
		);
	}

	public static function fromPsrResponse(ResponseInterface $psr) : Response {
		$headers = [];

		foreach ($psr->getHeaders() as $name => $values) {
			$headers[$name] = implode(', ', $values);
		}

		return new Response(
			(string) $psr->getBody(),
			$psr->getStatusCode(),
			$headers
		);
	}
}
