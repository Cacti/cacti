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

use Cacti\Http\Request;
use Cacti\Http\Response;
use Cacti\Http\Router;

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

test('literal route segments are matched literally, not as a regex', function () : void {
	$router = new Router();
	$router->get('/v1/report.json', fn () : Response => Response::text('report'));
	$router->get('/v1/a+b', fn () : Response => Response::text('plus'));

	expect($router->dispatch(Request::create('GET', '/v1/report.json'))->status())->toBe(200)
		->and($router->dispatch(Request::create('GET', '/v1/reportXjson'))->status())->toBe(404)
		->and($router->dispatch(Request::create('GET', '/v1/a+b'))->body())->toBe('plus')
		->and($router->dispatch(Request::create('GET', '/v1/aab'))->status())->toBe(404);
});

test('the path is URL-decoded before matching, so parameters arrive decoded', function () : void {
	$router = new Router();
	$router->get('/hosts/{name}', fn (Request $req) : Response => Response::text((string) $req->param('name')));
	$router->get("/caf\u{e9}", fn () : Response => Response::text('literal'));

	expect($router->dispatch(Request::create('GET', '/hosts/core%20one'))->body())->toBe('core one')
		->and($router->dispatch(Request::create('GET', '/hosts/a%2Bb'))->body())->toBe('a+b')
		->and($router->dispatch(Request::create('GET', '/caf%C3%A9'))->body())->toBe('literal');
});

test('middleware added to a group or the router applies to every route in it, whenever it is added', function () : void {
	$router = new Router();

	$router->group('/v1', function (Router $v1) : void {
		$v1->get('/early', fn () : Response => Response::text('early'));

		$v1->use(fn (Request $req, callable $next) : Response => $next($req)->withHeader('X-Group', 'v1'));

		$v1->get('/late', fn () : Response => Response::text('late'));
	});

	$router->get('/outside', fn () : Response => Response::text('outside'));
	$router->use(fn (Request $req, callable $next) : Response => $next($req)->withHeader('X-Root', '1'));

	$early   = $router->dispatch(Request::create('GET', '/v1/early'));
	$late    = $router->dispatch(Request::create('GET', '/v1/late'));
	$outside = $router->dispatch(Request::create('GET', '/outside'));

	expect($early->header('X-Group'))->toBe('v1')
		->and($late->header('X-Group'))->toBe('v1')
		->and($early->header('X-Root'))->toBe('1')
		->and($outside->header('X-Root'))->toBe('1')
		->and($outside->header('X-Group'))->toBeNull();
});

test('a trailing slash is a different path, as it was under Slim', function () : void {
	$router = new Router();
	$router->get('/', fn () : Response => Response::text('root'));
	$router->get('/v1/hosts/{id:\d+}', fn () : Response => Response::text('host'));

	expect($router->dispatch(Request::create('GET', '/'))->body())->toBe('root')
		->and($router->dispatch(Request::create('GET', '/v1/hosts/7'))->status())->toBe(200)
		->and($router->dispatch(Request::create('GET', '/v1/hosts/7/'))->status())->toBe(404);
});

test('an encoded line end after the path does not match the route', function () : void {
	$router = new Router();
	$router->get('/v1/hosts/{id:\d+}', fn (Request $req) : Response => Response::text((string) $req->param('id')));
	$router->get('/v1/status', fn () : Response => Response::text('status'));

	expect($router->dispatch(Request::create('GET', '/v1/hosts/7%0A'))->status())->toBe(404)
		->and($router->dispatch(Request::create('GET', '/v1/status%0A'))->status())->toBe(404)
		->and($router->dispatch(Request::create('GET', '/v1/hosts/7'))->body())->toBe('7');
});

test('a parameter constraint may contain braces', function () : void {
	$router = new Router();
	$router->get('/v1/zip/{code:\d{5}}', fn (Request $req) : Response => Response::text((string) $req->param('code')));
	$router->get('/v1/tag/{t:[a-z#]+}', fn (Request $req) : Response => Response::text((string) $req->param('t')));
	$router->get('/v1/pair/{a:[a-z]{2}}/{b:\d{1,3}}', fn (Request $req) : Response => Response::text($req->param('a') . '-' . $req->param('b')));

	expect($router->dispatch(Request::create('GET', '/v1/zip/12345'))->body())->toBe('12345')
		->and($router->dispatch(Request::create('GET', '/v1/zip/1234'))->status())->toBe(404)
		->and($router->dispatch(Request::create('GET', '/v1/pair/ab/123'))->body())->toBe('ab-123')
		->and($router->dispatch(Request::create('GET', '/v1/pair/abc/1'))->status())->toBe(404)
		->and($router->dispatch(Request::create('GET', '/v1/tag/a%23b'))->body())->toBe('a#b');
});

test('a route with an unclosed placeholder is refused when it is added', function () : void {
	expect(fn () => (new Router())->get('/v1/zip/{code:\d{5}', fn () : Response => Response::text('x')))
		->toThrow(InvalidArgumentException::class, "Unclosed placeholder in route '/v1/zip/{code:\\d{5}'");
});

test('escaped delimiters, escaped braces and groups in a constraint still match', function () : void {
	$router = new Router();
	$router->get('/v1/hash/{h:\#[0-9]+}', fn (Request $req) : Response => Response::text((string) $req->param('h')));
	$router->get('/v1/brace/{b:\{[a-z]+\}}', fn (Request $req) : Response => Response::text((string) $req->param('b')));
	$router->get('/v1/kind/{k:(in|out)}/{n:\d+}', fn (Request $req) : Response => Response::text($req->param('k') . '-' . $req->param('n')));

	expect($router->dispatch(Request::create('GET', '/v1/hash/%2312'))->body())->toBe('#12')
		->and($router->dispatch(Request::create('GET', '/v1/brace/%7Babc%7D'))->body())->toBe('{abc}')
		->and($router->dispatch(Request::create('GET', '/v1/kind/out/3'))->body())->toBe('out-3');
});

test('a route that cannot compile is refused when it is added', function (string $pattern, string $message) : void {
	expect(fn () => (new Router())->get($pattern, fn () : Response => Response::text('x')))
		->toThrow(InvalidArgumentException::class, $message);
})->with([
	'empty placeholder'   => ['/v1/{}', "Invalid placeholder '{}'"],
	'no name'             => ['/v1/{:\d+}', "Invalid placeholder '{:\\d+}'"],
	'name with a digit'   => ['/v1/{1a}', "Invalid placeholder '{1a}'"],
	'empty constraint'    => ['/v1/{x:}', "Invalid placeholder '{x:}'"],
	'duplicate name'      => ['/v1/{id}/{id}', "Route '/v1/{id}/{id}' does not compile"],
	'unclosed class'      => ['/v1/{x:[a-z}', "Unclosed placeholder in route '/v1/{x:[a-z}'"],
]);

test('a # after an even number of backslashes in a constraint is still escaped', function () : void {
	$router = new Router();
	// the constraint is \\# (a literal backslash, then #) and \\\# (a backslash, then an escaped #)
	$router->get('/v1/two/{x:\\\\#}', fn (Request $req) : Response => Response::text((string) $req->param('x')));
	$router->get('/v1/three/{x:\\\\\\#}', fn (Request $req) : Response => Response::text((string) $req->param('x')));

	expect($router->dispatch(Request::create('GET', '/v1/two/%5C%23'))->body())->toBe('\\#')
		->and($router->dispatch(Request::create('GET', '/v1/three/%5C%23'))->body())->toBe('\\#');
});

test('a backslash in the fixed part of a path is matched literally', function () : void {
	$router = new Router();
	$router->get('/v1/a\\b/{x}', fn (Request $req) : Response => Response::text((string) $req->param('x')));

	expect($router->dispatch(Request::create('GET', '/v1/a%5Cb/1'))->body())->toBe('1')
		->and($router->dispatch(Request::create('GET', '/v1/ab/1'))->status())->toBe(404);
});

test('braces inside a character class in a constraint are not counted', function () : void {
	$router = new Router();
	$router->get('/v1/open/{x:[{]}', fn (Request $req) : Response => Response::text((string) $req->param('x')));
	$router->get('/v1/both/{x:[{}]+}', fn (Request $req) : Response => Response::text((string) $req->param('x')));
	$router->get('/v1/not/{x:[^}/]+}', fn (Request $req) : Response => Response::text((string) $req->param('x')));
	$router->get('/v1/first/{x:[]{]+}', fn (Request $req) : Response => Response::text((string) $req->param('x')));

	expect($router->dispatch(Request::create('GET', '/v1/open/%7B'))->body())->toBe('{')
		->and($router->dispatch(Request::create('GET', '/v1/both/%7B%7D'))->body())->toBe('{}')
		->and($router->dispatch(Request::create('GET', '/v1/not/abc'))->body())->toBe('abc')
		->and($router->dispatch(Request::create('GET', '/v1/not/a%7Db'))->status())->toBe(404)
		->and($router->dispatch(Request::create('GET', '/v1/first/%5D%7B'))->body())->toBe(']{');
});

test('a constraint with balanced braces that PCRE rejects is refused when it is added', function () : void {
	expect(fn () => (new Router())->get('/v1/{x:a{2,1}}', fn () : Response => Response::text('x')))
		->toThrow(InvalidArgumentException::class, "Route '/v1/{x:a{2,1}}' does not compile");
});

test('Request exposes the whole query, the normalised headers and the raw body', function () : void {
	$req = Request::create('POST', '/v1/hosts?a=1&b=2', ['b' => 'kept'], [], ['X-Api-Key' => 'k', ' Content-Type ' => 'text/plain'], [], 'raw body');

	// a query parameter given in the URI never replaces one passed explicitly
	expect($req->allQuery())->toBe(['b' => 'kept', 'a' => '1'])
		->and($req->headers())->toBe(['x-api-key' => 'k', 'content-type' => 'text/plain'])
		->and($req->body())->toBe('raw body');
});

test('a request keeps everything but its query when that is replaced', function () : void {
	$req = Request::create('POST', '/v1/hosts?route=x&a=1', [], ['f' => '2'], ['X-Api-Key' => 'k'], [], 'raw body')->withParams(['id' => '7']);
	$new = $req->withQuery(['a' => '1']);

	expect($new->allQuery())->toBe(['a' => '1'])
		->and($new->method())->toBe('POST')
		->and($new->path())->toBe('/v1/hosts')
		->and($new->post('f'))->toBe('2')
		->and($new->header('X-Api-Key'))->toBe('k')
		->and($new->param('id'))->toBe('7')
		->and($new->body())->toBe('raw body')
		->and($req->allQuery())->toBe(['route' => 'x', 'a' => '1']);
});

test('an empty JSON body is an empty array, and one that is not an array or object is refused', function (string $body, mixed $expected) : void {
	$req = Request::create('POST', '/', [], [], [], [], $body);

	if ($expected === null) {
		expect(fn () => $req->json())->toThrow(InvalidArgumentException::class, 'must decode to an array or object');

		return;
	}

	expect($req->json())->toBe($expected);
})->with([
	'empty'      => ['', []],
	'blank'      => ["  \n", []],
	'object'     => ['{"a":1}', ['a' => 1]],
	'a string'   => ['"text"', null],
	'a number'   => ['42', null],
	'null'       => ['null', null],
]);

test('a route can be added for PUT, PATCH, DELETE or any method', function () : void {
	$router = new Router();
	$router->put('/item', fn () : Response => Response::text('put'));
	$router->patch('/item', fn () : Response => Response::text('patch'));
	$router->delete('/item', fn () : Response => Response::text('delete'));
	$router->any('/anything', fn (Request $req) : Response => Response::text($req->method()));

	expect($router->dispatch(Request::create('PUT', '/item'))->body())->toBe('put')
		->and($router->dispatch(Request::create('PATCH', '/item'))->body())->toBe('patch')
		->and($router->dispatch(Request::create('DELETE', '/item'))->body())->toBe('delete')
		->and($router->dispatch(Request::create('GET', '/item'))->header('Allow'))->toBe('DELETE, PATCH, PUT')
		->and($router->dispatch(Request::create('OPTIONS', '/anything'))->body())->toBe('OPTIONS');
});

test('Request::fromGlobals reads the method, path, query, form and headers of the current request', function () : void {
	$saved = [$_SERVER, $_GET, $_POST];

	try {
		$_SERVER = [
			'REQUEST_METHOD' => 'post',
			'REQUEST_URI'    => '/v1/hosts?x=1',
			'HTTP_X_TRACE'   => 'abc',
			'CONTENT_TYPE'   => 'application/json',
			'HTTP_LIST'      => ['not scalar'],
			'SERVER_NAME'    => 'ignored',
		];
		$_GET  = ['x' => '1'];
		$_POST = ['f' => '2'];

		$req = Request::fromGlobals();
	} finally {
		[$_SERVER, $_GET, $_POST] = $saved;
	}

	expect($req->method())->toBe('POST')
		->and($req->path())->toBe('/v1/hosts')
		->and($req->query('x'))->toBe('1')
		->and($req->post('f'))->toBe('2')
		->and($req->headers())->toBe(['x-trace' => 'abc', 'content-type' => 'application/json'])
		->and($req->body())->toBe('');
});
