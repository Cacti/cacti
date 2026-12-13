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

/**
 * Runs csrf_require_post() for one request in a separate process.
 *
 * @param array $server $_SERVER values for the request
 * @param array $get    $_GET values for the request
 *
 * @return array{status: int, reached: bool, headers: array<int, string>}
 */
function run_refused_get_probe(array $server, array $get = []) : array {
	$root    = dirname(__DIR__, 4);
	$fixture = dirname(__DIR__, 2) . '/fixtures/refused_get_redirect_probe.php';
	$process = proc_open(
		[PHP_BINARY, $fixture, $root, json_encode(['server' => $server, 'get' => $get])],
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
 * @return array<string, string>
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

test('a browser reload of a POST-only action redirects to the bare script without running it', function (string $method) {
	$result = run_refused_get_probe(browser_reload_server(['REQUEST_METHOD' => $method]), ['action' => 'reindex', 'id' => '1']);

	expect($result)->toBe([
		'status'  => 303,
		'reached' => false,
		'headers' => ['Location: /cacti/host.php'],
	]);
})->with(['GET', 'HEAD']);

test('a reload from a browser without fetch metadata is also redirected', function () {
	$server = browser_reload_server();
	unset($server['HTTP_SEC_FETCH_MODE'], $server['HTTP_SEC_FETCH_DEST']);

	expect(run_refused_get_probe($server))->toBe([
		'status'  => 303,
		'reached' => false,
		'headers' => ['Location: /cacti/host.php'],
	]);
});

test('requests that are not a browser page load keep the 405', function (array $server, array $get) {
	expect(run_refused_get_probe($server, $get))->toBe([
		'status'  => 405,
		'reached' => false,
		'headers' => ['Allow: POST'],
	]);
})->with([
	'XHR'                      => [browser_reload_server(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), []],
	'header=false partial'     => [browser_reload_server(), ['header' => 'false']],
	'fetch() / cors mode'      => [browser_reload_server(['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty']), []],
	'cross-site <img>'         => [browser_reload_server(['HTTP_SEC_FETCH_MODE' => 'no-cors', 'HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_ACCEPT' => 'image/avif,image/webp,*/*']), []],
	'iframe navigation'        => [browser_reload_server(['HTTP_SEC_FETCH_DEST' => 'iframe']), []],
	'client not asking HTML'   => [browser_reload_server(['HTTP_ACCEPT' => '*/*']), []],
	'no Accept header'         => [array_diff_key(browser_reload_server(), ['HTTP_ACCEPT' => true]), []],
	'PUT'                      => [browser_reload_server(['REQUEST_METHOD' => 'PUT']), []],
	'DELETE'                   => [browser_reload_server(['REQUEST_METHOD' => 'DELETE']), []],
	'no REQUEST_METHOD'        => [array_diff_key(browser_reload_server(), ['REQUEST_METHOD' => true]), []],
]);

test('the redirect target comes only from a plain SCRIPT_NAME path', function (string $script) {
	expect(run_refused_get_probe(browser_reload_server(['SCRIPT_NAME' => $script])))->toBe([
		'status'  => 405,
		'reached' => false,
		'headers' => ['Allow: POST'],
	]);
})->with([
	'protocol-relative'  => ['//evil.example/host.php'],
	'absolute URL'       => ['https://evil.example/host.php'],
	'backslash'          => ['/\\evil.example/host.php'],
	'header injection'   => ["/cacti/host.php\r\nSet-Cookie: x=1"],
	'trailing newline'   => ["/cacti/host.php\n"],
	'query string'       => ['/cacti/host.php?action=save'],
	'not a php script'   => ['/cacti/host.html'],
	'relative'           => ['host.php'],
	'empty'              => [''],
]);

test('the redirect ignores REQUEST_URI and the Host header', function () {
	$result = run_refused_get_probe(browser_reload_server([
		'SCRIPT_NAME' => '/plugins/thold/thold.php',
		'REQUEST_URI' => '//evil.example/x?action=save',
		'HTTP_HOST'   => 'evil.example',
	]));

	expect($result['headers'])->toBe(['Location: /plugins/thold/thold.php']);
});

test('a POST still reaches the action', function () {
	expect(run_refused_get_probe(browser_reload_server(['REQUEST_METHOD' => 'POST'])))->toBe([
		'status'  => 200,
		'reached' => true,
		'headers' => [],
	]);
});

test('the global GET guard offers the redirect before refusing a POST-only action', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/include/global.php');
	$start  = strpos($source, '$bad_actions =');

	expect($start)->not->toBeFalse();

	$guard    = substr($source, $start, strpos($source, 'cacti_time_zone_set();', $start) - $start);
	$redirect = strpos($guard, 'csrf_redirect_refused_get();');

	expect($redirect)->not->toBeFalse()
		->and($redirect)->toBeLessThan(strpos($guard, 'http_response_code(405);'))
		->and($redirect)->toBeGreaterThan(strpos($guard, "!== 'POST'"));
});
