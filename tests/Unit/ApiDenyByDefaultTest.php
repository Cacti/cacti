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

/*
 * issue#7715. The API refuses every request unless the operator explicitly
 * enabled it.  The requests below go through the real routes in
 * api/include/router.php; tests/Unit/Http covers the API keys they need.
 */

use Cacti\Http\Request;
use Cacti\Http\Response;

require_once CACTI_PATH_BASE . '/api/include/router.php';

$api = file_get_contents(CACTI_PATH_BASE . '/api/public/index.php');

test('the entry point reads', function () use ($api) {
	expect($api)->toBeString()->not->toBeEmpty();
});

test('a disabled API answers every request with an empty 404', function (string $method, string $path) {
	$response = api_respond(api_router(), Request::create($method, $path), false, true);

	/* an empty 404 reads like any other missing path; a JSON error body or a
	   405 would confirm an API is behind it */
	expect($response->status())->toBe(404)
		->and($response->body())->toBe('')
		->and($response->headers())->toBe([]);
})->with([
	'welcome route'    => ['GET', '/'],
	'data route'       => ['GET', '/v1/status/cacti_status'],
	'unknown path'     => ['GET', '/v1/nope'],
	'unallowed method' => ['DELETE', '/v1/info/hosts'],
]);

test('an enabled API routes the request', function () {
	$open   = static fn (Request $request, Closure $next) : Response => $next($request);
	$router = api_router($open, $open);

	expect(api_respond($router, Request::create('GET', '/'), true, false)->body())->toBe('Welcome to the Cacti API!')
		->and(api_respond($router, Request::create('GET', '/nope'), true, false)->status())->toBe(404)
		->and(api_respond($router, Request::create('DELETE', '/'), true, false)->status())->toBe(405);
});

test('only the exact setting value enables the API', function (mixed $value, bool $enabled) {
	expect(api_enabled($value))->toBe($enabled);
})->with([
	'on'      => ['on', true],
	'empty'   => ['', false],
	'off'     => ['off', false],
	'one'     => ['1', false],
	'On'      => ['On', false],
	'missing' => [null, false],
]);

test('error details are a development choice, not the default', function () {
	/* the status routes call lib functions that are not loaded here, so the
	   handler fails the way a broken query would */
	$open   = static fn (Request $request, Closure $next) : Response => $next($request);
	$router = api_router($open, $open);
	$prod   = api_respond($router, Request::create('GET', '/v1/status/cacti_status'), true, false);
	$dev    = api_respond($router, Request::create('GET', '/v1/status/cacti_status'), true, true);

	expect($prod->status())->toBe(500)
		->and($prod->body())->toBe('{"error":"Internal Server Error"}')
		->and($dev->status())->toBe(500)
		->and($dev->body())->toContain('get_cacti_status');
});

test('the entry point passes both settings through', function () use ($api) {
	expect($api)->toContain("api_respond(api_router(), \$request, api_enabled(read_config_option('api_enabled')), read_config_option('api_developer_mode') === 'on')->send();");
});

test('the bootstrap include is anchored to the file', function () use ($api) {
	/* the other two includes beside it already were; this one resolved against
	   the working directory, so it only worked from api/public.  It anchors on
	   __DIR__ like its neighbours: CACTI_PATH_INCLUDE is defined by global.php
	   itself, so it does not exist yet at the point of this include. */
	expect($api)->not->toContain("include  '../../include/global.php';")
		->and($api)->toContain("include __DIR__ . '/../../include/global.php';");
});
