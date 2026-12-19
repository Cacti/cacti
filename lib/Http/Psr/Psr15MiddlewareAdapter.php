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
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adapts a PSR-15 MiddlewareInterface to Cacti\Http\Router's middleware pipeline.
 */
final class Psr15MiddlewareAdapter {
	public static function wrap(MiddlewareInterface $middleware) : Closure {
		return static function (Request $request, callable $next) use ($middleware) : Response {
			$handler = new class($request, $next) implements RequestHandlerInterface {
				private Request $base;

				/** @var Closure(Request): Response */
				private Closure $next;

				public function __construct(Request $base, callable $next) {
					$this->base = $base;
					$this->next = Closure::fromCallable($next);
				}

				public function handle(ServerRequestInterface $psrRequest) : ResponseInterface {
					$cactiReq  = Psr7Bridge::fromPsrRequest($psrRequest, $this->base);
					$cactiResp = ($this->next)($cactiReq);

					return Psr7Bridge::toPsrResponse($cactiResp);
				}
			};

			$psrResponse = $middleware->process(Psr7Bridge::toPsrRequest($request), $handler);

			return Psr7Bridge::fromPsrResponse($psrResponse);
		};
	}
}
