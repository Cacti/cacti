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

use Cacti\Console\Testing\ConsoleTester;

require_once __DIR__ . '/../../../Helpers/NativeCommands.php';

test('bulk walk parsing does not fall through to the version action', function (): void {
	$app = native_console_tester(dirname(__DIR__, 4));
	$run = $app->run(['device:change', '--bulk_walk=invalid']);

	expect($run->status)->toBe(1)
		->and($run->errors)->toContain('ERROR: --id is mandatory parameter.');
});
