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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('ss_host_disk converts negative signed 32-bit sizes with two\'s complement', function () : void {
	$sizes = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/ss_host_disk_negative_size_probe.php');

	// (value + 2^32) * allocation unit of 4096
	expect($sizes['-1'])->toBe(4294967295 * 4096)
		->and($sizes['-2147483648'])->toBe(2147483648 * 4096)
		->and($sizes['-2147483647'])->toBe(2147483649 * 4096)
		->and($sizes['2147483647'])->toBe(2147483647 * 4096)
		->and($sizes['5'])->toBe(5 * 4096);
});
