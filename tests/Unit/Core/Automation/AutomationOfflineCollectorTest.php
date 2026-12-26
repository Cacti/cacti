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

declare(strict_types = 1);

function automation_offline_probe(int $poller, string $connection, string $send) : array {
	$output = [];
	$status = 0;
	$probe  = dirname(__DIR__, 3) . '/fixtures/automation_offline_probe.php';

	exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $probe, (string) $poller, $connection, $send])), $output, $status);

	return json_decode(implode('', $output), true, 512, JSON_THROW_ON_ERROR) + ['status' => $status];
}

test('automation on an offline remote collector always stops and mails only when the debounce allows it', function (string $send, int $email) : void {
	$result = automation_offline_probe(2, 'offline', $send);

	expect($result['continued'])->toBeFalse()
		->and($result['status'])->toBe(1)
		->and($result['log'])->toBe(1)
		->and($result['email'])->toBe($email);
})->with([
	'debounce allows'     => ['send', 1],
	'debounce suppresses' => ['quiet', 0],
]);

test('automation continues on an online remote collector and on the main collector', function (int $poller, string $connection, int $remote) : void {
	$result = automation_offline_probe($poller, $connection, 'quiet');

	expect($result['continued'])->toBeTrue()
		->and($result['remote'])->toBe($remote)
		->and($result['email'])->toBe(0);
})->with([
	'online remote' => [2, 'online', 1],
	'main'          => [1, 'online', 0],
]);
