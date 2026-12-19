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

test('Cacti\Http\Router serves live HTTP requests end to end', function () : void {
	if (!function_exists('curl_init')) {
		$this->markTestSkipped('ext-curl is not installed in this runtime.');
	}

	$tmpDir     = sys_get_temp_dir() . '/cacti-http-e2e-' . getmypid();
	$frontFile  = $tmpDir . '/index.php';
	$libDir     = dirname(__DIR__, 2) . '/lib/Http';

	if (!mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
		throw new RuntimeException('Unable to create temporary HTTP E2E directory.');
	}

	$frontPhp = str_replace('__LIB_DIR__', var_export($libDir, true), <<<'PHP'
<?php
require __LIB_DIR__ . '/Request.php';
require __LIB_DIR__ . '/Response.php';
require __LIB_DIR__ . '/Router.php';

use Cacti\Http\Request;
use Cacti\Http\Response;
use Cacti\Http\Router;

$app = new Router();
$app->group('/v1', function (Router $v1) : void {
	$v1->get('/hosts/{id:\d+}', fn (Request $req) : Response => Response::json(['id' => (int) $req->param('id')]));
	$v1->post('/hosts', fn (Request $req) : Response => Response::json(['created' => $req->json()], 201));
});
$app->run(false);
PHP);

	file_put_contents($frontFile, $frontPhp);

	$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	expect($sock)->not->toBeFalse();
	$addr = stream_socket_get_name($sock, false);
	fclose($sock);
	[, $port] = explode(':', (string) $addr);

	$proc = proc_open(
		[PHP_BINARY, '-S', '127.0.0.1:' . (int) $port, $frontFile],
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

		$base = 'http://127.0.0.1:' . $port;

		$ch = curl_init($base . '/v1/hosts/7');
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		$body   = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		expect($status)->toBe(200)
			->and($body)->toBe('{"id":7}');

		$chPost = curl_init($base . '/v1/hosts');
		curl_setopt_array($chPost, [
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => '{"name":"router1"}',
			CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
			CURLOPT_RETURNTRANSFER => true,
		]);
		$postBody   = curl_exec($chPost);
		$postStatus = (int) curl_getinfo($chPost, CURLINFO_RESPONSE_CODE);
		expect($postStatus)->toBe(201)
			->and($postBody)->toBe('{"created":{"name":"router1"}}');

		$chDel = curl_init($base . '/v1/hosts/7');
		curl_setopt_array($chDel, [
			CURLOPT_CUSTOMREQUEST  => 'DELETE',
			CURLOPT_RETURNTRANSFER => true,
		]);
		curl_exec($chDel);
		expect((int) curl_getinfo($chDel, CURLINFO_RESPONSE_CODE))->toBe(405);
	} finally {
		proc_terminate($proc);
		proc_close($proc);
		@unlink($frontFile);
		@rmdir($tmpDir);
	}
});
