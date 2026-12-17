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
 * Pressing F5 on a POST-only URL such as host.php?action=reindex re-sends it
 * as a GET.  A browser page load is redirected to the bare script; the action
 * must still not run, and XHR, partial loads and other methods keep the 405.
 */

require_once dirname(__DIR__, 4) . '/include/csrf_refused_get.php';

/**
 * Runs csrf_redirect_refused_get() for one request in a separate process.
 *
 * @param array  $server $_SERVER values for the request
 * @param array  $get    $_GET values for the request
 * @param string $call   'redirect' for csrf_redirect_refused_get(), 'require_post' for csrf_require_post()
 *
 * @return array The response status and whether code after the call ran.
 */
function run_refused_get_probe(array $server, array $get = [], string $call = 'redirect') : array {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Unit/refused_get_redirect_probe.php';
	$process = proc_open(
		[PHP_BINARY, $fixture, json_encode(['call' => $call, 'server' => $server, 'get' => $get])],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes
	);

	expect($process)->not->toBeFalse();

	$output = stream_get_contents($pipes[1]);
	$error  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);

	expect($error)->toBe('')->and($status)->toBe(0);

	return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

/**
 * The request a browser sends when the user reloads a Cacti page.
 *
 * @param array $extra Values to add or override
 *
 * @return array The $_SERVER values.
 */
function browser_reload_server(array $extra = []) : array {
	return array_merge([
		'REQUEST_METHOD'      => 'GET',
		'SCRIPT_NAME'         => '/cacti/host.php',
		'REQUEST_URI'         => '/cacti/host.php?action=reindex&id=1',
		'HTTP_HOST'           => 'cacti.example',
		'HTTP_ACCEPT'         => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
		'HTTP_SEC_FETCH_MODE' => 'navigate',
		'HTTP_SEC_FETCH_DEST' => 'document',
	], $extra);
}

/**
 * The query string of a POST-only action URL left in the address bar.
 *
 * @return array The $_GET values.
 */
function refused_get_reload_query() : array {
	return ['action' => 'reindex', 'id' => '1'];
}

/**
 * The body of a function in a checked-in source file.
 *
 * @param string $file     The file, relative to the repository root
 * @param string $function The function name
 *
 * @return string The function source.
 */
function refused_get_function_body(string $file, string $function) : string {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
	$start  = strpos($source, 'function ' . $function . '(');

	expect($start)->not->toBeFalse();

	return substr($source, $start, strpos($source, "\n}", $start) - $start);
}

test('a browser reload of a POST-only action targets the bare script', function ($method) {
	expect(csrf_refused_get_redirect_target(browser_reload_server(['REQUEST_METHOD' => $method]), ['action' => 'reindex', 'id' => '1']))
		->toBe('/cacti/host.php');
})->with(['GET', 'HEAD']);

test('a reload from a browser without fetch metadata is also redirected', function () {
	$server = browser_reload_server();
	unset($server['HTTP_SEC_FETCH_MODE'], $server['HTTP_SEC_FETCH_DEST']);

	expect(csrf_refused_get_redirect_target($server, refused_get_reload_query()))->toBe('/cacti/host.php');
});

test('requests that are not a browser page load keep the refusal', function (array $server, array $get) {
	expect(csrf_refused_get_redirect_target($server, $get))->toBe('');
})->with([
	'XHR'                    => [browser_reload_server(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), refused_get_reload_query()],
	'header=false partial'   => [browser_reload_server(), ['action' => 'reindex', 'header' => 'false']],
	'fetch() / cors mode'    => [browser_reload_server(['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty']), refused_get_reload_query()],
	'cross-site <img>'       => [browser_reload_server(['HTTP_SEC_FETCH_MODE' => 'no-cors', 'HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_ACCEPT' => 'image/avif,image/webp,*/*']), refused_get_reload_query()],
	'iframe navigation'      => [browser_reload_server(['HTTP_SEC_FETCH_DEST' => 'iframe']), refused_get_reload_query()],
	'client not asking HTML' => [browser_reload_server(['HTTP_ACCEPT' => '*/*']), refused_get_reload_query()],
	'no Accept header'       => [array_diff_key(browser_reload_server(), ['HTTP_ACCEPT' => true]), refused_get_reload_query()],
	'POST'                   => [browser_reload_server(['REQUEST_METHOD' => 'POST']), refused_get_reload_query()],
	'PUT'                    => [browser_reload_server(['REQUEST_METHOD' => 'PUT']), refused_get_reload_query()],
	'DELETE'                 => [browser_reload_server(['REQUEST_METHOD' => 'DELETE']), refused_get_reload_query()],
	'no REQUEST_METHOD'      => [array_diff_key(browser_reload_server(), ['REQUEST_METHOD' => true]), refused_get_reload_query()],
]);

test('a request for the bare script is never redirected, so a POST-only script cannot loop', function (string $method) {
	expect(csrf_refused_get_redirect_target(browser_reload_server(['REQUEST_METHOD' => $method, 'SCRIPT_NAME' => '/cacti/spikekill.php']), []))->toBe('');
})->with(['GET', 'HEAD']);

test('the redirect target comes only from a plain SCRIPT_NAME path', function ($script) {
	expect(csrf_refused_get_redirect_target(browser_reload_server(['SCRIPT_NAME' => $script]), refused_get_reload_query()))->toBe('');
})->with([
	'protocol-relative' => ['//evil.example/host.php'],
	'absolute URL'      => ['https://evil.example/host.php'],
	'backslash'         => ['/\\evil.example/host.php'],
	'header injection'  => ["/cacti/host.php\r\nSet-Cookie: x=1"],
	'trailing newline'  => ["/cacti/host.php\n"],
	'query string'      => ['/cacti/host.php?action=save'],
	'not a php script'  => ['/cacti/host.html'],
	'relative'          => ['host.php'],
	'empty'             => [''],
]);

test('the redirect ignores REQUEST_URI and the Host header', function () {
	expect(csrf_refused_get_redirect_target(browser_reload_server([
		'SCRIPT_NAME' => '/plugins/thold/thold.php',
		'REQUEST_URI' => '//evil.example/x?action=save',
		'HTTP_HOST'   => 'evil.example',
	]), refused_get_reload_query()))->toBe('/plugins/thold/thold.php');
});

test('the redirect answers 303 and ends the request before the action', function () {
	expect(run_refused_get_probe(browser_reload_server(), refused_get_reload_query()))->toBe(['status' => 303, 'reached' => false]);
});

test('a refused request falls through to the caller unchanged', function (array $server) {
	expect(run_refused_get_probe($server))->toBe(['status' => 200, 'reached' => true]);
})->with([
	'XHR'  => [browser_reload_server(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])],
	'POST' => [browser_reload_server(['REQUEST_METHOD' => 'POST'])],
]);

test('the helper returns without a response when the refusal stands', function () {
	$saved   = [$_SERVER, $_GET];
	$_SERVER = browser_reload_server(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
	$_GET    = refused_get_reload_query();
	$returned = false;

	try {
		csrf_redirect_refused_get();
		$returned = true;
	} finally {
		[$_SERVER, $_GET] = $saved;
	}

	expect($returned)->toBeTrue();
});

test('csrf_require_post() redirects a browser reload without running the action', function (string $method) {
	expect(run_refused_get_probe(browser_reload_server(['REQUEST_METHOD' => $method]), refused_get_reload_query(), 'require_post'))
		->toBe(['status' => 303, 'reached' => false]);
})->with(['GET', 'HEAD']);

test('csrf_require_post() still answers 405 to a refused non-browser GET', function (array $server, array $get) {
	expect(run_refused_get_probe($server, $get, 'require_post'))
		->toBe(['status' => 405, 'reached' => false]);
})->with([
	'XHR'                  => [browser_reload_server(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), refused_get_reload_query()],
	'header=false partial' => [browser_reload_server(), ['action' => 'reindex', 'header' => 'false']],
	'fetch() / cors mode'  => [browser_reload_server(['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty']), refused_get_reload_query()],
	'PUT'                  => [browser_reload_server(['REQUEST_METHOD' => 'PUT']), refused_get_reload_query()],
]);

test('following the redirect to a script that requires POST even when bare ends in a 405, not a loop', function () {
	$server = browser_reload_server(['SCRIPT_NAME' => '/cacti/spikekill.php']);

	expect(run_refused_get_probe($server, ['local_graph_id' => '1'], 'require_post'))->toBe(['status' => 303, 'reached' => false])
		->and(csrf_refused_get_redirect_target($server, ['local_graph_id' => '1']))->toBe('/cacti/spikekill.php')
		->and(run_refused_get_probe($server, [], 'require_post'))->toBe(['status' => 405, 'reached' => false]);
});

test('include/csrf.php loads the helper', function () {
	expect(file_get_contents(dirname(__DIR__, 4) . '/include/csrf.php'))
		->toContain("require_once(__DIR__ . '/csrf_refused_get.php');");
});

test('csrf_require_post() offers the redirect only on its non-POST path, before the 405', function () {
	$body = refused_get_function_body('include/csrf.php', 'csrf_require_post');

	expect($body)->toContainInOrder("!== 'POST'", 'csrf_redirect_refused_get();', 'http_response_code(405);');
});

test('the global GET guard redirects a browser reload of a POST-only action before it runs', function () {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Core/RefusedGetGlobalGuard.php';
	$process = proc_open([PHP_BINARY, $fixture], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect($process)->not->toBeFalse();

	$output = stream_get_contents($pipes[1]);
	$error  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0)
		->and($error)->toBe('')
		->and(json_decode($output, true, 512, JSON_THROW_ON_ERROR))->toBe(['status' => 303, 'reached' => false, 'logged' => 1]);
});
