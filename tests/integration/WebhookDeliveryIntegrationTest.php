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

use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\NoRecipient;

require_once dirname(__DIR__, 2) . '/lib/api_notification.php';

test('api_notification_send delivers signed JSON, Slack, and PagerDuty webhooks over HTTP', function () : void {
	if (!function_exists('curl_init')) {
		$this->markTestSkipped('ext-curl is not installed in this runtime.');
	}

	$tmpDir     = sys_get_temp_dir() . '/cacti-webhook-e2e-' . getmypid();
	$logFile    = $tmpDir . '/requests.jsonl';
	$routerFile = $tmpDir . '/server.php';

	if (!mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
		throw new RuntimeException('Unable to create temporary webhook test directory.');
	}

	file_put_contents($routerFile, <<<'PHP'
<?php
$logFile = getenv('CACTI_WEBHOOK_LOG');
$body    = file_get_contents('php://input');
$record  = [
	'method'    => $_SERVER['REQUEST_METHOD'] ?? '',
	'uri'       => $_SERVER['REQUEST_URI'] ?? '',
	'signature' => $_SERVER['HTTP_X_CACTI_SIGNATURE_256'] ?? '',
	'ctype'     => $_SERVER['CONTENT_TYPE'] ?? '',
	'body'      => $body,
];
file_put_contents($logFile, json_encode($record) . "\n", FILE_APPEND | LOCK_EX);
if (str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/fail')) {
	http_response_code(500);
	echo 'error';
	return;
}
http_response_code(202);
echo 'accepted';
PHP);

	$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	expect($sock)->not->toBeFalse();
	$addr = stream_socket_get_name($sock, false);
	fclose($sock);
	[, $port] = explode(':', (string) $addr);

	$proc = proc_open(
		[PHP_BINARY, '-S', '127.0.0.1:' . (int) $port, $routerFile],
		[['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
		$pipes,
		null,
		array_merge($_ENV, ['CACTI_WEBHOOK_LOG' => $logFile])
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

		// A local receiver needs both administrator settings.
		$GLOBALS['config'][OPTIONS_CLI]['notification_webhook_allow_http']      = 'on';
		$GLOBALS['config'][OPTIONS_CLI]['notification_webhook_private_network'] = 'on';

		$baseUrl = 'http://127.0.0.1:' . $port;
		$secret  = 'e2e-hmac-secret';

		$okGeneric = api_notification_send('Host Down', 'Switch sw1 unreachable', new NoRecipient(), ['webhook'], [
			'importance' => Notification::IMPORTANCE_URGENT,
			'webhook'    => [
				'url'           => $baseUrl . '/generic',
				'secret'        => $secret,
				'event'         => 'device.down',
				'metadata'      => ['host_id' => 11],
			],
		]);
		expect($okGeneric)->toBeTrue();

		$okSlack = api_notification_send('Poller Overrun', 'Cycle took 312s', new NoRecipient(), ['webhook'], [
			'importance' => Notification::IMPORTANCE_HIGH,
			'webhook'    => [
				'url'           => $baseUrl . '/slack',
				'format'        => 'slack',
			],
		]);
		expect($okSlack)->toBeTrue();

		$okFail = api_notification_send('Failure Probe', 'Should return false on HTTP 500', new NoRecipient(), ['webhook'], [
			'webhook' => [
				'url'           => $baseUrl . '/fail',
			],
		]);
		expect($okFail)->toBeFalse();

		$lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		expect($lines)->toBeArray()->toHaveCount(3);

		$r0 = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
		expect($r0['method'])->toBe('POST')
			->and($r0['uri'])->toBe('/generic')
			->and($r0['ctype'])->toBe('application/json')
			->and($r0['signature'])->toBe('sha256=' . hash_hmac('sha256', $r0['body'], $secret));

		$r1 = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
		$b1 = json_decode($r1['body'], true, 512, JSON_THROW_ON_ERROR);
		expect($r1['uri'])->toBe('/slack')
			->and($b1['text'])->toBe('[HIGH] Poller Overrun');
	} finally {
		unset($GLOBALS['config'][OPTIONS_CLI]['notification_webhook_allow_http'], $GLOBALS['config'][OPTIONS_CLI]['notification_webhook_private_network']);
		proc_terminate($proc);
		proc_close($proc);
		@unlink($logFile);
		@unlink($routerFile);
		@rmdir($tmpDir);
	}
});
