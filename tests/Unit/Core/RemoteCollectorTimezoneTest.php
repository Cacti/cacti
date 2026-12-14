<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A Remote Data Collector opens its local and its main database connection with
 * the time zone of the poller row in each database.  A time zone saved on the
 * main server must reach the collector's copy at once, or the timestamps the
 * collector copies to the main database are shifted until the next sync.
 */

namespace CactiRemoteCollectorTimezoneTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 3) . '/pollers.php', 'poller_push_row_to_remote', __NAMESPACE__);

function remote_poller_up($poller_id) {
	return $GLOBALS['tz_up'];
}

function poller_connect_to_remote($poller_id) {
	return $GLOBALS['tz_remote'];
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array_values(array_filter($GLOBALS['tz_main'], fn($row) => $row['id'] == $params[0]));
}

function replicate_table_to_poller($conn, &$data, $table, $exclude = false) {
	foreach ($data as $row) {
		$GLOBALS['tz_copies'][$table][$row['id']] = $row;
	}
}

beforeEach(function () {
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['tz_up']               = true;
	$GLOBALS['tz_remote']           = new \stdClass();
	$GLOBALS['tz_main']             = array(array('id' => 1, 'timezone' => ''), array('id' => 2, 'timezone' => 'Asia/Tokyo'));
	$GLOBALS['tz_copies']           = array();
});

test('a saved collector row reaches the Remote Data Collector', function () {
	poller_push_row_to_remote(2);

	expect($GLOBALS['tz_copies'])->toBe(array('poller' => array(2 => array('id' => 2, 'timezone' => 'Asia/Tokyo'))));
});

test('nothing is sent for the main poller, a down collector or from a collector', function (int $poller_id, bool $up, int $running_on) {
	$GLOBALS['tz_up']               = $up;
	$GLOBALS['config']['poller_id'] = $running_on;

	poller_push_row_to_remote($poller_id);

	expect($GLOBALS['tz_copies'])->toBe(array());
})->with(array(
	'main poller'       => array(1, true, 1),
	'collector is down' => array(2, false, 1),
	'saved on a remote' => array(2, true, 2),
));
