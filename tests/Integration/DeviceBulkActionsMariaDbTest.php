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
 * "Hide Disabled Devices" only changes what lists show. The bulk actions of
 * the Devices page still act on a disabled device the user may use, and still
 * refuse a device the user may not use, against a real database.
 */

function device_bulk_action(int $user_id, string $action, string $devices) : array {
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/Core/DeviceBulkActionsMariaDb.php') . ' ' . $user_id . ' ' . escapeshellarg($action) . ' ' . escapeshellarg($devices) . ' 2>&1', $output, $status);

	$result = json_decode(implode("\n", $output), true);

	expect($status)->toBe(0, implode("\n", $output))
		->and($result)->toBeArray(implode("\n", $output));

	return $result['applied'];
}

test('a user who hides disabled devices can enable and delete a disabled device', function () {
	expect(device_bulk_action(1, '2', '6'))->toBe(array(array('enable', array(6))))
		->and(device_bulk_action(1, '1', '6,3'))->toBe(array(array('delete', array(6, 3))))
		->and(device_bulk_action(5, '2', '6'))->toBe(array(array('enable', array(6))))
		->and(device_bulk_action(7, '2', '6'))->toBe(array(array('enable', array(6))));
})->skip(!getenv('FILTER_DB_HOST'), 'Set FILTER_DB_HOST to a disposable MariaDB server');

test('the bulk actions still refuse a device the user may not use', function () {
	expect(device_bulk_action(5, '2', '2'))->toBe(array())
		->and(device_bulk_action(5, '1', '2,6,99'))->toBe(array(array('delete', array(6))))
		->and(device_bulk_action(7, '1', '2,3,6'))->toBe(array(array('delete', array(6))));
})->skip(!getenv('FILTER_DB_HOST'), 'Set FILTER_DB_HOST to a disposable MariaDB server');
