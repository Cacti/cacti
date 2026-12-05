<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the queue maintenance step of poller_maintenance.php and the queue
 * settings check of settings.php against stubbed collaborators, so their
 * changed lines are covered without a full poller run or web request.
 */

namespace Cacti\Test\QueueMaintenanceSettings;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = realpath(dirname(__DIR__, 3));

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function api_queue_reap_all() : array {
	if ($GLOBALS['fixture_failure'] !== '') {
		throw new \RuntimeException($GLOBALS['fixture_failure']);
	}

	return $GLOBALS['fixture_reaped'];
}

function api_queue_purge_all() : array {
	return $GLOBALS['fixture_purged'];
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	$GLOBALS['fixture_log'][] = $environ . ' ' . $message;
}

function clean_up_lines(string $value) : string {
	return (string) preg_replace('/[\r\n]+/', ' ', $value);
}

// 1. Poller maintenance returns expired reservations, then purges, and logs only what changed.
\cacti_fixture_source_function($root . '/poller_maintenance.php', 'queue_messages_purge', __NAMESPACE__);

foreach ([
	'reaped'  => [['released' => 2, 'dead' => 1], ['completed' => 0, 'dead' => 0], '', ['SYSTEM QUEUE MAINT STATS: Released:2 Expired:1']],
	'expired' => [['released' => 0, 'dead' => 4], ['completed' => 0, 'dead' => 0], '', ['SYSTEM QUEUE MAINT STATS: Released:0 Expired:4']],
	'purged'  => [['released' => 0, 'dead' => 0], ['completed' => 3, 'dead' => 0], '', ['SYSTEM QUEUE MAINT STATS: Completed:3 Dead:0']],
	'idle'    => [['released' => 0, 'dead' => 0], ['completed' => 0, 'dead' => 0], '', []],
	'failed'  => [['released' => 0, 'dead' => 0], ['completed' => 3, 'dead' => 0], "database\nunavailable", ['SYSTEM QUEUE MAINT ERROR: database unavailable', 'SYSTEM QUEUE MAINT STATS: Completed:3 Dead:0']],
] as $case => [$reaped, $purged, $failure, $log]) {
	$GLOBALS['fixture_reaped']  = $reaped;
	$GLOBALS['fixture_purged']  = $purged;
	$GLOBALS['fixture_failure'] = $failure;
	$GLOBALS['fixture_log']     = [];

	queue_messages_purge();

	check($GLOBALS['fixture_log'] === $log, $case . ': logged ' . json_encode($GLOBALS['fixture_log']));
}

// 2. The settings page refuses invalid queue routes before it saves anything.
defined('CACTI_PATH_LIBRARY') || define('CACTI_PATH_LIBRARY', $root . '/lib');

$GLOBALS['cacti_queue_hook_provider'] = static fn (string $hook, mixed $value) : mixed => $value;
$queueCheck                           = "/^(\\tif \\(\\\$tab === 'queue'\\) \\{\\n.*?\\n\\t\\}\\n)/ms";

foreach ([
	'unknown transport' => ['queue', '{"reports":"kafka"}', ['queue_transport_routes' => "Queue 'reports' routes to the unregistered transport 'kafka'."]],
	'invalid JSON'      => ['queue', '{"reports":', ['queue_transport_routes' => 'Queue transport routes must be valid JSON.']],
	'valid routes'      => ['queue', '{"reports":"database"}', []],
	'other tab'         => ['general', '{"reports":', []],
] as $case => [$tab, $routes, $expected]) {
	$vars = \cacti_fixture_source_block($root . '/settings.php', __NAMESPACE__, $queueCheck, [
		'tab'        => $tab,
		'snapshot'   => ['queue_transport_routes' => $routes],
		'violations' => ['earlier_setting' => 'kept'],
	]);

	check($vars['violations'] === ['earlier_setting' => 'kept'] + $expected, $case . ': violations ' . json_encode($vars['violations']));
}

print json_encode(['passed' => 'queue-maintenance-settings'], JSON_THROW_ON_ERROR) . "\n";
