<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\InstallerFullSync;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

/*
 * Runs install_full_sync() from install/functions.php unchanged against a set
 * of remote data collectors and prints the number of passed checks. One
 * collector's replication raises, one fails and one succeeds; the others are
 * skipped by status or by their last update.
 */
$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/include/global_constants.php';
require $root . '/tests/Helpers/SourceSlice.php';

// install_full_sync() loads lib/poller.php for replicate_out(), which this
// fixture provides; an empty library stands in for it.
$library = sys_get_temp_dir() . '/cacti-full-sync-' . bin2hex(random_bytes(8));
mkdir($library);
file_put_contents($library . '/poller.php', '<?php');
register_shutdown_function(static function () use ($library) : void {
	unlink($library . '/poller.php');
	rmdir($library);
});
define(__NAMESPACE__ . '\CACTI_PATH_LIBRARY', $library);

$state = [];

function reset_state(string $replicated) : void {
	$GLOBALS['state'] = [
		'options'    => ['poller_interval' => '300', 'disable_full_sync_on_upgrade' => '', 'install_replicate' => $replicated],
		'set'        => [],
		'replicated' => [],
		'synced'     => [],
		'log'        => [],
	];
}

function read_config_option(string $name, bool $force = false) : mixed {
	return $GLOBALS['state']['options'][$name] ?? '';
}

function read_poller_interval(bool $force = false) : int {
	return (int) read_config_option('poller_interval', $force);
}

function set_config_option(string $name, mixed $value) : void {
	$GLOBALS['state']['set'][] = [$name, $value];
}

function db_fetch_assoc(string $sql) : array {
	return [
		['id' => 2, 'status' => POLLER_STATUS_IDLE, 'gap' => 10],
		['id' => 3, 'status' => POLLER_STATUS_IDLE, 'gap' => 10],
		['id' => 4, 'status' => POLLER_STATUS_IDLE, 'gap' => 10],
		['id' => 5, 'status' => POLLER_STATUS_DOWN, 'gap' => 10],
		['id' => 6, 'status' => POLLER_STATUS_IDLE, 'gap' => 1000],
	];
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['state']['synced'][] = $params[0];

	return true;
}

function replicate_out(int $poller_id) : bool {
	$GLOBALS['state']['replicated'][] = $poller_id;

	if ($poller_id === 3) {
		throw new RuntimeException('null SSL key');
	}

	return $poller_id !== 4;
}

function log_install_always(string $section, string $message) : void {
	$GLOBALS['state']['log'][] = $message;
}

function log_install_medium(string $section, string $message) : void {
}

function log_install_low(string $section, string $message) : void {
}

function log_install_debug(string $section, string $message) : void {
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

\cacti_fixture_source_function($root . '/install/functions.php', 'install_full_sync', __NAMESPACE__);

$passed = 0;
$failed = [];

function check(bool $condition, string $message) : void {
	if ($condition) {
		$GLOBALS['passed']++;
	} else {
		$GLOBALS['failed'][] = $message;
	}
}

// A collector whose replication raises is counted as failed, and the
// collectors after it are still replicated.
reset_state('');
$result = install_full_sync();
check($result === ['success' => [2], 'failed' => [3, 4], 'skipped' => [5], 'timeout' => [6], 'total' => 5], 'every collector is counted once: ' . json_encode($result));
check($state['replicated'] === [2, 3, 4], 'replication is tried for every current collector');
check(in_array('Replication to Poller 3 raised: null SSL key', $state['log'], true), 'the raised replication is logged');
check($state['synced'] === [2], 'only the replicated collector records its sync');
check($state['set'] === [['install_replicate', 1]], 'the rerun guard is recorded once, after the loop');

// A rerun after replication does not replicate again.
reset_state('1');
$result = install_full_sync();
check($result['success'] === [] && $result['failed'] === [], 'a rerun counts no replication');
check($state['replicated'] === [] && $state['set'] === [], 'a rerun neither replicates nor records the guard');

print json_encode(['passed' => $passed, 'failed' => $failed], JSON_THROW_ON_ERROR) . "\n";
