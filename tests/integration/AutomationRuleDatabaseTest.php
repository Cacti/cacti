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

test('automation rules, imports and previews leave the expected rows', function () : void {
	if (!getenv('CACTI_DQ_DB_PORT')) {
		$this->markTestSkipped('Set CACTI_DQ_DB_* for an isolated cacti_dq_test MariaDB database');
	}

	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/AutomationRuleDatabase.php') . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output))
		->and(implode("\n", $output))->toContain('PASS: automation rules');
});
