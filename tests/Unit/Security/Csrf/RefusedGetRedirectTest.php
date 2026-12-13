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
 * @return array The status, whether the action was reached, and the headers.
 */
function run_refused_get_probe(array $server, array $get = array()) {
	$root    = dirname(__DIR__, 4);
	$fixture = dirname(__DIR__, 3) . '/fixtures/RefusedGetRedirectProbe.php';
	$process = proc_open(
		array(PHP_BINARY, $fixture, $root, json_encode(array('server' => $server, 'get' => $get))),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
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
function browser_reload_server(array $extra = array()) {
	return array_merge(array(
		'REQUEST_METHOD'      => 'GET',
		'SCRIPT_NAME'         => '/cacti/host.php',
		'REQUEST_URI'         => '/cacti/host.php?action=reindex&id=1',
		'HTTP_HOST'           => 'cacti.example',
		'HTTP_ACCEPT'         => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
		'HTTP_SEC_FETCH_MODE' => 'navigate',
		'HTTP_SEC_FETCH_DEST' => 'document',
	), $extra);
}

test('a browser reload of a POST-only action redirects to the bare script without running it', function ($method) {
	$result = run_refused_get_probe(browser_reload_server(array('REQUEST_METHOD' => $method)), array('action' => 'reindex', 'id' => '1'));

	expect($result)->toBe(array(
		'status'  => 303,
		'reached' => false,
		'headers' => array('Location: /cacti/host.php'),
	));
})->with(array('GET', 'HEAD'));

test('a reload from a browser without fetch metadata is also redirected', function () {
	$server = browser_reload_server();
	unset($server['HTTP_SEC_FETCH_MODE'], $server['HTTP_SEC_FETCH_DEST']);

	expect(run_refused_get_probe($server))->toBe(array(
		'status'  => 303,
		'reached' => false,
		'headers' => array('Location: /cacti/host.php'),
	));
});

test('requests that are not a browser page load keep the 405', function (array $server, array $get) {
	expect(run_refused_get_probe($server, $get))->toBe(array(
		'status'  => 405,
		'reached' => false,
		'headers' => array('Allow: POST'),
	));
})->with(array(
	'XHR'                    => array(browser_reload_server(array('HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest')), array()),
	'header=false partial'   => array(browser_reload_server(), array('header' => 'false')),
	'fetch() / cors mode'    => array(browser_reload_server(array('HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty')), array()),
	'cross-site <img>'       => array(browser_reload_server(array('HTTP_SEC_FETCH_MODE' => 'no-cors', 'HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_ACCEPT' => 'image/avif,image/webp,*/*')), array()),
	'iframe navigation'      => array(browser_reload_server(array('HTTP_SEC_FETCH_DEST' => 'iframe')), array()),
	'client not asking HTML' => array(browser_reload_server(array('HTTP_ACCEPT' => '*/*')), array()),
	'no Accept header'       => array(array_diff_key(browser_reload_server(), array('HTTP_ACCEPT' => true)), array()),
	'PUT'                    => array(browser_reload_server(array('REQUEST_METHOD' => 'PUT')), array()),
	'DELETE'                 => array(browser_reload_server(array('REQUEST_METHOD' => 'DELETE')), array()),
	'no REQUEST_METHOD'      => array(array_diff_key(browser_reload_server(), array('REQUEST_METHOD' => true)), array()),
));

test('the redirect target comes only from a plain SCRIPT_NAME path', function ($script) {
	expect(run_refused_get_probe(browser_reload_server(array('SCRIPT_NAME' => $script))))->toBe(array(
		'status'  => 405,
		'reached' => false,
		'headers' => array('Allow: POST'),
	));
})->with(array(
	'protocol-relative' => array('//evil.example/host.php'),
	'absolute URL'      => array('https://evil.example/host.php'),
	'backslash'         => array('/\\evil.example/host.php'),
	'header injection'  => array("/cacti/host.php\r\nSet-Cookie: x=1"),
	'trailing newline'  => array("/cacti/host.php\n"),
	'query string'      => array('/cacti/host.php?action=save'),
	'not a php script'  => array('/cacti/host.html'),
	'relative'          => array('host.php'),
	'empty'             => array(''),
));

test('the redirect ignores REQUEST_URI and the Host header', function () {
	$result = run_refused_get_probe(browser_reload_server(array(
		'SCRIPT_NAME' => '/plugins/thold/thold.php',
		'REQUEST_URI' => '//evil.example/x?action=save',
		'HTTP_HOST'   => 'evil.example',
	)));

	expect($result['headers'])->toBe(array('Location: /plugins/thold/thold.php'));
});

test('a POST still reaches the action', function () {
	expect(run_refused_get_probe(browser_reload_server(array('REQUEST_METHOD' => 'POST'))))->toBe(array(
		'status'  => 200,
		'reached' => true,
		'headers' => array(),
	));
});

test('the global GET guard offers the redirect before refusing a POST-only action', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/include/global.php');
	$start  = strpos($source, '$bad_actions = array(');

	expect($start)->not->toBeFalse();

	$guard    = substr($source, $start, strpos($source, "isset(\$_COOKIE['CactiTimeZone'])", $start) - $start);
	$redirect = strpos($guard, 'csrf_redirect_refused_get();');

	expect($redirect)->not->toBeFalse()
		->and($redirect)->toBeLessThan(strpos($guard, 'http_response_code(405);'))
		->and($redirect)->toBeGreaterThan(strpos($guard, "!isset(\$_POST['__csrf_magic'])"));
});

test('the page-level POST guards offer the redirect before refusing', function ($file, $anchor) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
	$start  = strpos($source, $anchor);

	expect($start)->not->toBeFalse();

	$guard    = substr($source, $start, 300);
	$redirect = strpos($guard, 'csrf_redirect_refused_get();');

	expect($redirect)->not->toBeFalse()
		->and($redirect)->toBeLessThan(strpos($guard, 'http_response_code(405);'));
})->with(array(
	'auth profile settings' => array('auth_profile.php', "if (\$_SERVER['REQUEST_METHOD'] !== 'POST') {"),
	'user admin policy'     => array('user_admin.php', "if (isset_request_var('update_policy') && strtoupper("),
));
