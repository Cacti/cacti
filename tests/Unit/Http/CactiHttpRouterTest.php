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

use Cacti\Http\Psr\Psr7Bridge;
use Cacti\Http\Request;
use Cacti\Http\Response;
use Cacti\Http\Router;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

require_once dirname(__DIR__, 3) . '/lib/Http/Request.php';
require_once dirname(__DIR__, 3) . '/lib/Http/Response.php';
require_once dirname(__DIR__, 3) . '/lib/Http/Psr/Psr7Bridge.php';
require_once dirname(__DIR__, 3) . '/lib/Http/Psr/Psr15MiddlewareAdapter.php';
require_once dirname(__DIR__, 3) . '/lib/Http/Router.php';

test('Request parses URI query, headers, JSON bodies, and route parameters', function () : void {
	$req = Request::create(
		'post',
		'/v1/hosts/42?filter=up',
		['page' => '2'],
		['form' => '1'],
		['X-Api-Key' => 'secret-token'],
		['REMOTE_ADDR' => '10.0.0.5'],
		'{"hostname":"core1.example.org"}'
	);

	expect($req->method())->toBe('POST')
		->and($req->isMethod('post'))->toBeTrue()
		->and($req->path())->toBe('/v1/hosts/42')
		->and($req->query('filter'))->toBe('up')
		->and($req->query('page'))->toBe('2')
		->and($req->post('form'))->toBe('1')
		->and($req->header('x-api-key'))->toBe('secret-token')
		->and($req->json())->toBe(['hostname' => 'core1.example.org'])
		->and($req->clientIp())->toBeString();

	$bad = Request::create('POST', '/', [], [], [], [], '{bad-json');
	expect(fn () => $bad->json())->toThrow(InvalidArgumentException::class, 'Invalid JSON');
});

test('Response builders create immutable text, JSON, and empty responses', function () : void {
	$json  = Response::json(['ok' => true], 201)->withHeader('X-Trace', 'abc');
	$empty = Response::empty()->withStatus(204);

	expect($json->status())->toBe(201)
		->and($json->header('content-type'))->toBe('application/json')
		->and($json->header('x-trace'))->toBe('abc')
		->and($json->body())->toBe('{"ok":true}')
		->and($empty->status())->toBe(204)
		->and($empty->body())->toBe('');
});

test('Router supports nested groups, typed path parameters, middleware, 404, 405, and error modes', function () : void {
	$router = new Router();
	$trace  = [];

	$router->use(function (Request $req, callable $next) use (&$trace) : Response {
		$trace[] = 'global:before';
		$resp    = $next($req);
		$trace[] = 'global:after';

		return $resp->withHeader('X-Global', '1');
	});

	$router->group('/v1', function (Router $v1) use (&$trace) : void {
		$v1->use(function (Request $req, callable $next) use (&$trace) : Response {
			$trace[] = 'v1:auth';

			return $next($req);
		});

		$v1->group('/hosts', function (Router $hosts) : void {
			$hosts->get('/{id:\d+}', fn (Request $req) : Response => Response::json(['id' => (int) $req->param('id')]));
			$hosts->post('/', fn (Request $req) : Response => Response::json($req->json(), 201));
		});
	});

	$router->get('/boom', function () : Response {
		throw new RuntimeException('db secret leaked');
	});

	$ok = $router->dispatch(Request::create('GET', '/v1/hosts/99'));
	expect($ok->status())->toBe(200)
		->and($ok->body())->toBe('{"id":99}')
		->and($ok->header('X-Global'))->toBe('1')
		->and($trace)->toBe(['global:before', 'v1:auth', 'global:after']);

	$created = $router->dispatch(Request::create('POST', '/v1/hosts', [], [], [], [], '{"name":"sw1"}'));
	expect($created->status())->toBe(201)
		->and($created->body())->toBe('{"name":"sw1"}');

	$methodNotAllowed = $router->dispatch(Request::create('DELETE', '/v1/hosts/99'));
	expect($methodNotAllowed->status())->toBe(405)
		->and($methodNotAllowed->header('Allow'))->toBe('GET');

	$notFound = $router->dispatch(Request::create('GET', '/v1/hosts/not-a-number'));
	expect($notFound->status())->toBe(404);

	$prodErr = $router->dispatch(Request::create('GET', '/boom'), false);
	expect($prodErr->status())->toBe(500)
		->and($prodErr->body())->toBe('{"error":"Internal Server Error"}');

	$devErr = $router->dispatch(Request::create('GET', '/boom'), true);
	expect($devErr->status())->toBe(500)
		->and($devErr->body())->toContain('db secret leaked');
});

test('Psr7Bridge and Router::use() support PSR-7 messages and PSR-15 middleware', function () : void {
	$cactiReq = Request::create('POST', '/v1/ping?a=1', [], [], ['X-Test' => 'yes'], [], '{"ok":true}');
	$psrReq   = Psr7Bridge::toPsrRequest($cactiReq);

	expect($psrReq)->toBeInstanceOf(ServerRequestInterface::class)
		->and($psrReq->getMethod())->toBe('POST')
		->and($psrReq->getQueryParams())->toBe(['a' => '1'])
		->and($psrReq->getHeaderLine('X-Test'))->toBe('yes');

	$roundReq = Psr7Bridge::fromPsrRequest($psrReq);
	expect($roundReq->method())->toBe('POST')
		->and($roundReq->query('a'))->toBe('1')
		->and($roundReq->json())->toBe(['ok' => true]);

	$psrResp = Psr7Bridge::toPsrResponse(Response::json(['pong' => true], 202, ['X-Cacti' => '1']));
	expect($psrResp)->toBeInstanceOf(ResponseInterface::class)
		->and($psrResp->getStatusCode())->toBe(202);

	$router = new Router();
	$router->use(new class implements MiddlewareInterface {
		public function process(ServerRequestInterface $request, RequestHandlerInterface $handler) : ResponseInterface {
			$response = $handler->handle($request->withHeader('X-Psr15', 'injected'));

			return $response->withHeader('X-Middleware', 'psr15');
		}
	});

	$router->get('/check', fn (Request $req) : Response => Response::json(['hdr' => $req->header('x-psr15')]));

	$res = $router->dispatch(Request::create('GET', '/check'));
	expect($res->status())->toBe(200)
		->and($res->header('X-Middleware'))->toBe('psr15')
		->and($res->body())->toBe('{"hdr":"injected"}');
});
