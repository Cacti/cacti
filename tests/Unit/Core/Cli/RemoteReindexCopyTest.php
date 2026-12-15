<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cli/poller_reindex_hosts.php switches a Remote Data Collector to the main
 * database, so the reindex results must also be copied to the collector's own
 * database, or it polls with the old indexes until the next sync.
 * tests/fixtures/Core/RemoteReindexCopyProbe.php runs the unchanged loop.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function run_reindex(int $poller_id, int $device_poller_id = 2) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RemoteReindexCopyProbe.php', array($poller_id, $device_poller_id));
}

test('a remote collector copies the reindex results to its own database', function () {
	expect(run_reindex(2))->toBe(array(
		array('query', 82, 16),
		array('copy', 82, 16, true, 'local-connection'),
	));
});

test('the main poller has no copy to refresh', function () {
	expect(run_reindex(1))->toBe(array(array('query', 82, 16)));
});

test('a remote collector does not copy the reindex results of another collector\'s device', function () {
	expect(run_reindex(2, 3))->toBe(array(array('query', 82, 16)));

	expect(file_get_contents(dirname(__DIR__, 4) . '/cli/poller_reindex_hosts.php'))
		->toContain('SELECT description, hostname, host_id, snmp_query_id, host.poller_id');
});
