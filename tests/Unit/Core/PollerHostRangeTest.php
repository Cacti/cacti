<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * poller.php splits the Devices of a Data Collector across the configured
 * number of processes. The main Data Collector also polls Device 0, the Data
 * Sources without a Device, which must not start a process of its own.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function poller_host_ranges(int $poller_id, int $hosts, int $processes) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PollerHostRangeProbe.php', array(json_encode(array('poller_id' => $poller_id, 'hosts' => $hosts, 'processes' => $processes))));
}

test('the main Data Collector starts the configured number of processes', function (int $hosts, int $processes, array $launched) {
	expect(poller_host_ranges(1, $hosts, $processes))->toBe(array('launched' => $launched, 'started_processes' => count($launched)));
})->with(array(
	'one process'        => array(82, 1, array(array(0, 82))),
	'two processes'      => array(82, 2, array(array(0, 41), array(42, 82))),
	'uneven split'       => array(5, 2, array(array(0, 3), array(4, 5))),
	'only Device 0'      => array(0, 1, array(array(0, 0))),
));

test('a Remote Data Collector splits its Devices evenly', function () {
	expect(poller_host_ranges(2, 4, 2))->toBe(array('launched' => array(array(1, 2), array(3, 4)), 'started_processes' => 2));
});
