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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('old notification settings are released only after the move is committed', function (string $fail, array $moved, array $calls) : void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/notification_upgrade_transaction_probe.php', [$fail]);

	expect($result['moved'])->toBe($moved)
		->and($result['calls'])->toBe($calls);
})->with([
	'success'       => ['none', ['debounce_old'], ['begin', 'write', 'write', 'commit']],
	'begin failed'  => ['begin', [], ['begin']],
	'commit failed' => ['commit', [], ['begin', 'write', 'write', 'commit', 'rollback']],
]);
