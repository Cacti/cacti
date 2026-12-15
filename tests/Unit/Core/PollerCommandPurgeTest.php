<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A purge is queued for a Remote Data Collector that is down when a Device
 * leaves it. If the Device is assigned back before the collector reconnects,
 * running that purge would delete the Device from the collector that owns it,
 * so poller_commands.php checks the main server's assignment first.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function poller_command_purge($device) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/PollerCommandPurgeProbe.php', array(json_encode(array('device' => $device))));
}

test('a queued purge of a Device assigned back to the collector is dropped without purging', function () {
	expect(poller_command_purge(array('poller_id' => '2')))->toBe(array('purged' => array(), 'removed' => array('7'), 'reads' => array('main')));
});

test('a queued purge of a Device on another collector or deleted is run', function ($device) {
	expect(poller_command_purge($device))->toBe(array('purged' => array(array('7', 2)), 'removed' => array('7'), 'reads' => array('main')));
})->with(array(
	'another collector' => array(array('poller_id' => '3')),
	'deleted'           => array(array()),
));

test('a queued purge is kept when the Device assignment can not be read', function () {
	expect(poller_command_purge(false))->toBe(array('purged' => array(), 'removed' => array(), 'reads' => array('main')));
});
