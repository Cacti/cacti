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

use Symfony\Component\Process\Process;

require dirname(__DIR__, 3) . '/include/cli_check.php';

if ($database_default !== 'cacti_queue_e2e' || getenv('CACTI_HEALTH_TEST_DISPOSABLE') !== '1') {
	throw new RuntimeException('Run in the disposable queue test database only.');
}

$password = bin2hex(random_bytes(18));
db_execute_prepared('UPDATE user_auth SET must_change_password = ?, password = ? WHERE id = 1', ['', password_hash($password, PASSWORD_DEFAULT)]);
db_execute_prepared('UPDATE version SET cacti = ?', [CACTI_DEV_VERSION]);
set_config_option('install_complete', '1');
set_config_option('queue_default_transport', 'database');

db_execute("UPDATE plugin_config SET status = 1 WHERE directory = 'healthsample'");
set_config_option('healthsample_expire', '1');

$cli = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php', '--refresh']);
$cli->mustRun();
sleep(1);
$cli = new Process([PHP_BINARY, CACTI_PATH_CLI . '/health.php']);
$cli->mustRun();
$expected = json_decode($cli->getOutput(), true, flags: JSON_THROW_ON_ERROR);

if (array_column($expected, 'stale', 'id')['healthsample.after'] !== true) {
	throw new RuntimeException('Short-lived observation did not expire.');
}

$server = new Process([PHP_BINARY, '-S', '127.0.0.1:18278', '-t', dirname(CACTI_PATH_BASE)]);
$server->start();

try {
	$client = curl_init('http://127.0.0.1:18278/cacti/index.php');
	curl_setopt_array($client, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_COOKIEFILE     => '',
		CURLOPT_TIMEOUT        => 10,
	]);

	for ($attempt = 0; $attempt < 30; $attempt++) {
		usleep(100000);
		$login = curl_exec($client);

		if ($login !== false) {
			break;
		}
	}

	$page = new DOMDocument();
	$page->loadHTML((string) $login, LIBXML_NOERROR | LIBXML_NONET);
	$token = (new DOMXPath($page))->evaluate('string(//input[@name="__csrf_magic"]/@value)');
	curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query([
		'__csrf_magic'   => $token,
		'action'         => 'login',
		'login_username' => 'admin',
		'login_password' => $password,
	]));
	curl_exec($client);
	curl_setopt($client, CURLOPT_HTTPGET, true);

	foreach (['database', 'health'] as $tab) {
		curl_setopt($client, CURLOPT_URL, 'http://127.0.0.1:18278/cacti/support.php?tab=' . $tab);
		$html = curl_exec($client);

		if (!$html || curl_getinfo($client, CURLINFO_RESPONSE_CODE) !== 200) {
			throw new RuntimeException("Could not render $tab.");
		}
	}

	$page->loadHTML($html, LIBXML_NOERROR | LIBXML_NONET);
	$rows = new DOMXPath($page);

	foreach ($expected as $check) {
		$cells = $rows->query('//tr[td[1]="' . $check['id'] . '"]/td');

		if ($cells->length !== 7 || $cells[1]->textContent !== (string) $check['poller_id'] ||
			$cells[2]->textContent !== $check['status'] || $cells[3]->textContent !== $check['reason'] ||
			str_contains($cells[4]->textContent, 'Expired') !== $check['stale'] ||
			$cells[5]->textContent !== $check['duration_ms'] . ' ms' || !str_contains($cells[6]->textContent, $check['summary'])) {
			throw new RuntimeException('Technical Support and CLI health results differ.');
		}
	}

	print "OK Technical Support matches CLI\n";
} finally {
	$server->stop();
}
