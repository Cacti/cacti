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

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

test('a restarted RRDtool process mails the administrator when the debounce allows it', function (string $send, int $emails) : void {
	$result = cacti_test_isolated_probe(dirname(__DIR__) . '/fixtures/rrdtool_crash_notification_probe.php', [$send]);

	expect($result['restarted'])->toBeTrue()
		->and($result['ids'])->toBe(['rrdtool_command_crash'])
		->and($result['emails'])->toHaveCount($emails);
})->with([
	'debounce allows'     => ['send', 1],
	'debounce suppresses' => ['quiet', 0],
]);
