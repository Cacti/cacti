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

require_once dirname(__DIR__, 2) . '/lib/telemetry_ingest.php';

test('telemetry_scrape_openmetrics scrapes a live HTTP /metrics endpoint end to end', function () : void {
	if (!function_exists('curl_init')) {
		$this->markTestSkipped('ext-curl is not installed in this runtime.');
	}

	$tmpDir     = sys_get_temp_dir() . '/cacti-om-e2e-' . getmypid();
	$serverFile = $tmpDir . '/metrics.php';

	if (!mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
		throw new RuntimeException('Unable to create temporary OpenMetrics E2E directory.');
	}

	file_put_contents($serverFile, <<<'PHP'
<?php
header('Content-Type: text/plain; version=0.0.4');
echo "# TYPE cacti_poller_hosts_total gauge\n";
echo "cacti_poller_hosts_total{poller_id=\"1\",name=\"Main\"} 42\n";
echo "# EOF\n";
PHP);

	$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	expect($sock)->not->toBeFalse();
	$addr = stream_socket_get_name($sock, false);
	fclose($sock);
	[, $port] = explode(':', (string) $addr);

	$proc = proc_open(
		[PHP_BINARY, '-S', '127.0.0.1:' . (int) $port, $serverFile],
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

		$val = telemetry_scrape_openmetrics(
			'http://127.0.0.1:' . $port . '/metrics',
			'cacti_poller_hosts_total',
			['poller_id' => '1', 'name' => 'Main'],
			['private_network_origins' => ['http://127.0.0.1:' . (int) $port]]
		);

		expect($val)->toBe('42');
	} finally {
		proc_terminate($proc);
		proc_close($proc);
		@unlink($serverFile);
		@rmdir($tmpDir);
	}
});
