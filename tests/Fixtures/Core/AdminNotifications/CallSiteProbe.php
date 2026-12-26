<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace CactiAdminNotificationCallSites;

use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';

/*
 * Runs each notification that a Data Collector, the Cacti Daemon, a plugin
 * failure or a rejected LDAP search account raises: every
 * `if (debounce_run_notification(...)) { ... }` block of the files below, at
 * its original line numbers.  The debounce answers that the notification is
 * due, so the block sends; the mail and log helpers are stubs that record
 * what was sent.
 *
 *   php CallSiteProbe.php
 */

$root = dirname(__DIR__, 4);

define('POLLER_ID', 1);
define('MAX_POLLER_RUNTIME', 298);

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function debounce_run_notification(string $id, int $frequency = 7200) : bool {
	$GLOBALS['raised'][] = $id;

	return true;
}

function admin_email(string $subject, string $message) : void {
	$GLOBALS['mailed'][] = $subject;
}

function __(string $text, mixed ...$args) : string {
	$args = array_filter($args, static fn ($arg) : bool => !is_bool($arg));

	return $args === [] ? $text : vsprintf($text, $args);
}

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP', int $level = 0) : void {
}

function number_format_i18n(mixed $value, int $decimals = 0) : string {
	return number_format((float) $value, $decimals);
}

function read_config_option(string $name) : string {
	return '';
}

function set_config_option(string $name, mixed $value) : void {
}

function _cacti_is_real_db_conn(mixed $conn) : bool {
	return true;
}

// the counts a remote Data Collector's database answers while it starts
function db_fetch_cell(string $sql, string $column = '', bool $log = true, mixed $conn = false) : mixed {
	return array_shift($GLOBALS['cells']);
}

// a recovery that could not send every notification recorded offline
function admin_notifications_recover(mixed $local_conn, mixed $main_conn, int $poller_id) : bool {
	$GLOBALS['recovered'] = [$local_conn, $main_conn, $poller_id];

	return false;
}

function html_escape(string $text) : string {
	return htmlspecialchars($text, ENT_QUOTES);
}

// the values the blocks read from the code around them
$locals = [
	'poller_id'          => 1,
	'task_type'          => 'Cron',
	'poller_interval'    => 300,
	'min_period'         => 60,
	'poller_start'       => 1000,
	'poller_lastrun'     => 100,
	'running_processes'  => 3,
	'count'              => 2,
	'issue_list'         => 'DS[1]',
	'exceeds'            => 2,
	'exceedstot'         => 10,
	'level'              => 1,
	'ratio'              => 1.5,
	'threshold_24h'      => 50,
	'threshold_1h_count' => 3,
	'threshold_1h'       => 20,
	'message'            => 'Interval mismatch',
	'poller_settings'    => ['name' => 'Main'],
	'plugin'             => 'fakeplug',
	'error'              => 'Undefined function',
	'source'             => 'Corporate',
	'error_text'         => 'Invalid credentials',
	'p'                  => ['id' => 2, 'name' => 'Remote'],
];

/**
 * Runs every notification block of a file whose id starts with one of the
 * given prefixes, with the original line numbers, and returns how many ran.
 */
function run_blocks(string $file, array $prefixes, array $locals) : int {
	$text = file_get_contents($file);
	$ran  = 0;

	preg_match_all('/^(\t+)(if \(debounce_run_notification\(\'([a-z_]+).*?^\1\})$/ms', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

	foreach ($matches as $match) {
		[$code, $offset] = $match[2];

		if (!array_filter($prefixes, static fn (string $prefix) : bool => str_starts_with($match[3][0], $prefix))) {
			continue;
		}

		$temporary = tempnam(sys_get_temp_dir(), 'cacti-call-site-');
		file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($text, 0, $offset), "\n")) . $code);
		$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

		$sent = count($GLOBALS['mailed'] ?? []);

		try {
			(static function (string $__file, array $__locals) : void {
				extract($__locals, EXTR_SKIP);

				require $__file;
			})($temporary, $locals);
		} catch (Throwable $e) {
			throw new RuntimeException(basename($file) . ' notification ' . $match[3][0] . ' failed: ' . $e->getMessage(), 0, $e);
		} finally {
			unlink($temporary);
		}

		check(count($GLOBALS['mailed'] ?? []) === $sent + 1, basename($file) . ' notification ' . $match[3][0] . ' did not send');
		$ran++;
	}

	return $ran;
}

$sites = [
	'cactid.php'             => [['cactid_'], 2],
	'poller.php'             => [['poller_', 'boost_auto_enabled'], 10],
	'poller_boost.php'       => [['boost_overrun'], 1],
	'poller_maintenance.php' => [['poller_'], 4],
	'lib/api_poller.php'     => [['poller_interval_mismatch'], 1],
	'lib/functions.php'      => [['plugin_disabled'], 2],
	'lib/auth.php'           => [['ldap_search_account', 'ldap_directory_error'], 2],
];

foreach ($sites as $file => [$prefixes, $expected]) {
	$ran = run_blocks($root . '/' . $file, $prefixes, $locals);
	check($ran === $expected, $file . ' ran ' . $ran . ' notification blocks, not ' . $expected);
}

foreach (['cactid_started:1', 'poller_out_of_sync:1', 'poller_cycle_exceeded:1', 'poller_heartbeat_2', 'boost_overrun', 'poller_cores_changed:1', 'poller_interval_mismatch', 'plugin_disabled:fakeplug'] as $id) {
	check(in_array($id, $GLOBALS['raised'], true), 'the notification ' . $id . ' was not raised under its id');
}

// poller_recovery.php sends the notifications recorded offline, and stays in recovery when it could not
$recovery = file_get_contents($root . '/poller_recovery.php');
check(preg_match('/^(\t\/\/ the Admin Notifications recorded while offline.*?^\t\})$/ms', $recovery, $block, PREG_OFFSET_CAPTURE) === 1, 'poller_recovery.php does not send the notifications recorded offline');
$temporary = tempnam(sys_get_temp_dir(), 'cacti-call-site-');
file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($recovery, 0, $block[1][1]), "\n")) . $block[1][0]);
$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($root . '/poller_recovery.php');
$transfer_failed                                 = (static function (string $__file) : bool {
	$local_db_cnn_id  = 'local';
	$remote_db_cnn_id = 'main';
	$poller_id        = 2;
	$transfer_failed  = false;

	require $__file;

	return $transfer_failed;
})($temporary);
unlink($temporary);
check($GLOBALS['recovered'] === ['local', 'main', 2], 'recovery did not send from this Data Collector to the main Cacti server');
check($transfer_failed, 'a recovery that could not send the notifications left recovery');

// a remote Data Collector with notifications recorded offline starts in recovery, even without Boost rows
$global = file_get_contents($root . '/include/global.php');
check(preg_match('/^(\t\/\/ Check for recovery\n\tif \(_cacti_is_real_db_conn\(\$local_db_cnn_id\)\) \{.*?^\t\})$/ms', $global, $block, PREG_OFFSET_CAPTURE) === 1, 'include/global.php does not check for recovery');
$temporary = tempnam(sys_get_temp_dir(), 'cacti-call-site-');
file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($global, 0, $block[1][1]), "\n")) . $block[1][0]);
$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($root . '/include/global.php');
$connection                                      = static function (array $cells) use ($temporary) : string {
	$GLOBALS['cells']    = $cells;
	$local_db_cnn_id     = 'local';
	$config              = ['connection' => 'online'];

	require $temporary;

	return $config['connection'];
};
check($connection([0, 2]) === 'recovery', 'a Data Collector with notifications recorded offline did not start in recovery');
check($connection([0, 0]) === 'online', 'a Data Collector with nothing to recover started in recovery');
check($connection([5]) === 'recovery', 'a Data Collector with Boost rows did not start in recovery');
unlink($temporary);

print json_encode(['passed' => count($GLOBALS['raised'])]) . PHP_EOL;
