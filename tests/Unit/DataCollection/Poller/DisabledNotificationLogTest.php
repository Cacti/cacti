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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('a suppressed notification drops the email and keeps the log warning', function (string $site, string $warning, string $send, int $emails) : void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/disabled_notification_log_probe.php', [$site, $send]);

	expect($result['logs'])->toHaveCount(1)
		->and($result['logs'][0])->toContain($warning)
		->and($result['emails'])->toBe($emails);
})->with([
	'poller output not empty' => ['output', 'Poller Output Table not Empty'],
	'polling cycle exceeded'  => ['exceeded', 'Polling Cycle Exceeded'],
	'collector heartbeat'     => ['heartbeat', 'is in Heartbeat Status'],
	'collector not resolved'  => ['resolve', 'not reachable via DNS'],
	'collector unreachable'   => ['connect', 'Failed talking to Remote Data Collector'],
])->with([
	'sent'       => ['send', 1],
	'suppressed' => ['quiet', 0],
]);
