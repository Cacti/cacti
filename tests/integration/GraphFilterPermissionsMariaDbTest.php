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

/*
 * The Location and Site filters list only what the signed-in user may view,
 * by user and group device permissions, against a real database.
 */

test('the Location filter and the report item Site choices follow device permissions in MariaDB', function () {
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/GraphFilterPermissionsMariaDb.php') . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output))
		->and(json_decode(implode("\n", $output), true))->toBe(array('passed' => 13));
})->skip(!getenv('FILTER_DB_HOST'), 'Set FILTER_DB_HOST to a disposable MariaDB server');
