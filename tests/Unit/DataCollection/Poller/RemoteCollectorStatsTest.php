<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Only the main data collector builds the SNMP Agent MIB cache, so a Remote
 * Data Collector updating its empty cache logged 'MIB table does not exist'
 * after every poll. tests/fixtures/Core/RemoteCollectorStatsProbe.php runs the
 * unchanged log_cacti_stats() of poller.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('only the main data collector updates the SNMP Agent statistics', function (int $poller_id, int $updates) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RemoteCollectorStatsProbe.php', array($poller_id));

	expect($result)->toBe(array('updates' => $updates, 'logged' => true));
})->with(array(
	'main'   => array(1, 1),
	'remote' => array(2, 0),
));
