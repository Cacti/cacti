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

use Cacti\Psr\HttpClient;
use Cacti\Psr\HttpFactory;

require_once dirname(__DIR__, 2) . '/lib/Psr/HttpFactory.php';
require_once dirname(__DIR__, 2) . '/lib/Psr/HttpRequestException.php';
require_once dirname(__DIR__, 2) . '/lib/Psr/HttpNetworkException.php';
require_once dirname(__DIR__, 2) . '/lib/Psr/HttpClient.php';

test('PSR-18 HttpClient sends live HTTP requests through cURL transport', function () : void {
	if (!function_exists('curl_init')) {
		$this->markTestSkipped('ext-curl is not installed in this runtime.');
	}

	$tmpDir     = sys_get_temp_dir() . '/cacti-psr18-e2e-' . getmypid();
	$routerFile = $tmpDir . '/server.php';

	if (!mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
		throw new RuntimeException('Unable to create temporary PSR-18 E2E directory.');
	}

	file_put_contents($routerFile, <<<'PHP'
<?php
header('Content-Type: application/json');
header('X-Echo-Method: ' . ($_SERVER['REQUEST_METHOD'] ?? ''));
http_response_code(202);
echo json_encode(['body' => file_get_contents('php://input')]);
PHP);

	$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	expect($sock)->not->toBeFalse();
	$addr = stream_socket_get_name($sock, false);
	fclose($sock);
	[, $port] = explode(':', (string) $addr);

	$proc = proc_open(
		[PHP_BINARY, '-S', '127.0.0.1:' . (int) $port, $routerFile],
		[['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
		$pipes
	);
	expect($proc)->not->toBeFalse();

	try {
		$ready = false;

		for ($i = 0; $i < 30; $i++) {
			$probe = @fsockopen('127.0.0.1', (int) $port, $e1, $e2, 0.2);

			if (is_resource($probe)) {
				fclose($probe);
				$ready = true;

				break;
			}

			usleep(100_000);
		}

		expect($ready)->toBeTrue();

		$factory = new HttpFactory();
		$client  = new HttpClient(5, true);
		$req     = $factory->createRequest('POST', 'http://127.0.0.1:' . $port . '/echo')
			->withHeader('Content-Type', 'application/json')
			->withBody($factory->createStream('{"ping":1}'));

		$resp = $client->sendRequest($req);
		expect($resp->getStatusCode())->toBe(202)
			->and($resp->getHeaderLine('X-Echo-Method'))->toBe('POST')
			->and((string) $resp->getBody())->toBe('{"body":"{\"ping\":1}"}');
	} finally {
		proc_terminate($proc);
		proc_close($proc);
		@unlink($routerFile);
		@rmdir($tmpDir);
	}
});
