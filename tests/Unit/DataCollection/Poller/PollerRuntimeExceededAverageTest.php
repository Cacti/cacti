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

test('the overrun average covers every cycle since the last email and then resets', function () : void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/poller_runtime_exceeded_probe.php');

	expect($result['messages'])->toHaveCount(1)
		->and($result['messages'][0])->toContain('average of 60 seconds over the last 10 polling cycles')
		->and($result['settings'])->toBe([
			'poller_runtime_exceeded_count_1' => 0,
			'poller_runtime_exceeded_total_1' => 0,
		]);
});
