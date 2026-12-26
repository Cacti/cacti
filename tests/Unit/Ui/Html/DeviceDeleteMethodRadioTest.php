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
 * The Delete action on Management > Devices asks whether to keep or delete
 * the device's Graphs and Data Sources.  api_device_remove_multi() keeps them
 * for delete_type 1 and deletes them for delete_type 2, so each radio button
 * must post its own value.  When both posted 2, choosing "Leave" deleted them.
 *
 * tests/Fixtures/Core/DeviceDeleteMethod.php runs the real host.php
 * form_actions() confirmation in a child process and checks the field.
 */

test('the Delete Method radio buttons post 1 to leave and 2 to delete', function () {
	$fixture = dirname(__DIR__, 4) . '/tests/Fixtures/Core/DeviceDeleteMethod.php';

	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output))
		->and($output)->toContain('Device delete method passed');
});
