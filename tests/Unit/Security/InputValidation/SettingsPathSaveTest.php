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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('a file path setting that is not a valid path name is reported and not saved', function () : void {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/SettingsPathSaveProbe.php');

	foreach (['shell metacharacters', 'command substitution'] as $case) {
		expect($res[$case])->toBe(['saved' => false, 'errors' => [36], 'marked' => true]);
	}

	expect($res['wrong log extension'])->toBe(['saved' => false, 'errors' => [9], 'marked' => true]);

	foreach (['valid binary path', 'empty binary path', 'valid log path'] as $case) {
		expect($res[$case])->toBe(['saved' => true, 'errors' => [], 'marked' => false]);
	}
});
