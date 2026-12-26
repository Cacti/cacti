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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/*
 * Sends requests through the real cURL handler to a server on this machine.
 * The resolver is replaced so that a name which does not exist points at that
 * server: a request only arrives if the pinned address is the one used.
 */

use Cacti\Http\ClientFactory;
use Cacti\Http\UnsafeTargetException;
use GuzzleHttp\Exception\ConnectException;

beforeAll(function () : void {
	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
	fclose($socket);

	$null    = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
	$process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__, 3) . '/Fixtures/Core/HttpEchoServer.php'], [1 => $null, 2 => $null], $pipes);

	for ($i = 0; $i < 100 && ($probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1)) === false; $i++) {
		usleep(50000);
	}

	if (is_resource($probe)) {
		fclose($probe);
	}

	$GLOBALS['cacti_http_echo'] = ['process' => $process, 'port' => $port];
});

afterAll(function () : void {
	proc_terminate($GLOBALS['cacti_http_echo']['process']);
	proc_close($GLOBALS['cacti_http_echo']['process']);
	unset($GLOBALS['cacti_http_echo']);
});

test('the connection goes to the checked address and keeps the host name', function () : void {
	$port   = $GLOBALS['cacti_http_echo']['port'];
	$client = ClientFactory::create(null, static fn (string $host) : array => ['127.0.0.1']);

	$response = $client->request('POST', 'http://pinned.invalid:' . $port . '/hello', ['body' => 'a=b']);

	expect($response->getStatusCode())->toBe(200)
		->and(json_decode((string) $response->getBody(), true))->toBe([
			'host' => 'pinned.invalid:' . $port, 'method' => 'POST', 'path' => '/hello', 'body' => 'a=b', 'agent' => 'Cacti', 'proxy_auth' => '',
		]);
});

test('every checked address can be used', function () : void {
	// 192.0.2.1 is a documentation address, so nothing answers there.
	$client = ClientFactory::create(null, static fn (string $host) : array => ['192.0.2.1', '127.0.0.1']);

	expect($client->request('GET', 'http://pinned.invalid:' . $GLOBALS['cacti_http_echo']['port'] . '/', ['connect_timeout' => 3])->getStatusCode())->toBe(200);
});

test('a redirect is returned and not followed', function () : void {
	$client   = ClientFactory::create(null, static fn (string $host) : array => ['127.0.0.1']);
	$response = $client->request('GET', 'http://pinned.invalid:' . $GLOBALS['cacti_http_echo']['port'] . '/redirect');

	expect($response->getStatusCode())->toBe(302)
		->and($response->getHeaderLine('Location'))->toBe('/hello');
});

test('a connection opened for a named private origin is not used by a request without that permission', function () : void {
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/Core/HttpKeepAliveServer.php'], [1 => ['pipe', 'w']], $pipes);
	$address = trim((string) fgets($pipes[1]));
	$origin  = 'http://pinned.invalid:' . substr((string) strrchr($address, ':'), 1);

	// The name moves to a documentation address, where nothing answers, once the permission is gone.
	$client = ClientFactory::create(null, static fn (string $host, bool $allowPrivate) : array => [$allowPrivate ? '127.0.0.1' : '192.0.2.1'], [], static fn () : string => '');

	try {
		expect((string) $client->request('GET', $origin . '/', [ClientFactory::PRIVATE_ORIGINS => [$origin]])->getBody())->toBe('ok')
			->and(fn () => $client->request('GET', $origin . '/', ['connect_timeout' => 1]))->toThrow(ConnectException::class);
	} finally {
		proc_terminate($process);
		fclose($pipes[1]);
		proc_close($process);
	}
});

test('the default resolver refuses the local server', function () : void {
	$port = $GLOBALS['cacti_http_echo']['port'];

	expect(fn () => ClientFactory::create()->request('GET', 'http://127.0.0.1:' . $port . '/hello'))->toThrow(UnsafeTargetException::class)
		->and(cacti_http('GET', 'http://127.0.0.1:' . $port . '/hello')['status'])->toBe(0);
});

/**
 * Run a callback with the proxy variables of the environment set.
 *
 * @param array<string, string> $variables
 */
function cacti_http_with_environment(array $variables, callable $callback) : mixed {
	$saved = [];

	foreach ($variables as $name => $value) {
		$saved[$name] = getenv($name);
		putenv($name . '=' . $value);
	}

	try {
		return $callback();
	} finally {
		foreach ($saved as $name => $value) {
			putenv($value === false ? $name : $name . '=' . $value);
		}
	}
}

test('proxy variables in the environment are ignored', function () : void {
	// nothing listens on the discard port, so a request that used it would fail
	$dead      = 'http://127.0.0.1:9';
	$variables = ['http_proxy' => $dead, 'HTTP_PROXY' => $dead, 'https_proxy' => $dead, 'HTTPS_PROXY' => $dead, 'all_proxy' => $dead, 'ALL_PROXY' => $dead];
	$url       = 'http://pinned.invalid:' . $GLOBALS['cacti_http_echo']['port'] . '/hello';

	$status = cacti_http_with_environment($variables, static fn () : int => ClientFactory::create(null, static fn (string $host) : array => ['127.0.0.1'], [], static fn () : string => '')
		->request('GET', $url)->getStatusCode());

	expect($status)->toBe(200);
});

test('the proxy from the settings is used even when the environment exempts the host', function () : void {
	$proxy     = 'http://cacti:p%40ss@127.0.0.1:' . $GLOBALS['cacti_http_echo']['port'];
	$variables = ['no_proxy' => '*', 'NO_PROXY' => '*'];

	// nothing answers at the pinned address, so only the proxy can reply
	$response = cacti_http_with_environment($variables, static fn () => ClientFactory::create(null, static fn (string $host) : array => ['192.0.2.1'], [], static fn () : string => $proxy)
		->request('GET', 'http://pinned.invalid/hello', ['connect_timeout' => 3]));

	$seen = json_decode((string) $response->getBody(), true);

	expect($response->getStatusCode())->toBe(200)
		->and($seen['host'])->toBe('pinned.invalid')
		->and($seen['proxy_auth'])->toBe('Basic ' . base64_encode('cacti:p@ss'));
});

test('an absolute name with a trailing dot reaches the checked address', function () : void {
	$port   = $GLOBALS['cacti_http_echo']['port'];
	$client = ClientFactory::create(null, static fn (string $host) : array => ['127.0.0.1']);

	expect($client->request('GET', 'http://pinned.invalid.:' . $port . '/hello')->getStatusCode())->toBe(200);
});

test('a body larger than the default limit is cut off and one within it is returned', function () : void {
	$url = 'http://pinned.invalid:' . $GLOBALS['cacti_http_echo']['port'] . '/large?bytes=';

	ClientFactory::setShared(ClientFactory::create(null, static fn (string $host) : array => ['127.0.0.1']));

	try {
		$over   = cacti_http('GET', $url . (ClientFactory::MAX_BYTES + 1));
		$within = cacti_http('GET', $url . 70000);
	} finally {
		ClientFactory::setShared(null);
	}

	expect($over)->toBe(['success' => false, 'status' => 0, 'body' => '', 'error' => 'Response exceeds ' . ClientFactory::MAX_BYTES . ' bytes'])
		->and(strlen($within['body']))->toBe(70000);
});

test('a max_bytes option replaces the default limit', function () : void {
	$url = 'http://127.0.0.1:' . $GLOBALS['cacti_http_echo']['port'] . '/large?bytes=200';

	expect(cacti_http('GET', $url, ['max_bytes' => 100, 'blocked_subnets' => []])['error'])->toBe('Response exceeds 100 bytes')
		->and(cacti_http('GET', $url, ['max_bytes' => 200, 'blocked_subnets' => []])['body'])->toBe(str_repeat('x', 200));
});
