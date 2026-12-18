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

namespace PollerIntervalFixture;

/*
 * The Poller Interval is stored as text. An empty, non-numeric, zero or
 * negative value is not an interval, so every reader gets the 300 second
 * default of the setting from read_poller_interval(), and arithmetic and SQL
 * built from it stay valid. A valid interval gives the result it always gave.
 *
 * The readers in page and script files run from the checked-in source: each
 * test compiles the statements around the reader at their original line
 * numbers, so the coverage reports credit the real file.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';
require_once dirname(__DIR__, 3) . '/lib/poller.php';
require_once dirname(__DIR__, 3) . '/lib/api_poller.php';

/** Records what a function under test did, in place of its database or SNMP agent. */
class Recorder {
	/** @var list<array{string, array<int, mixed>}> */
	public static array $log = [];

	public function __call(string $name, array $arguments) : static {
		self::$log[] = [$name, $arguments];

		return $this;
	}
}

class MibCache extends Recorder {
}

function snmpagent_enabled() : bool {
	return true;
}

function snmpagent_read(string $name) : int {
	return 1;
}

function get_rrdtool_version() : string {
	return '1.7.2';
}

function get_order_string() : string {
	return 'ORDER BY description';
}

function grv(string $name) : int {
	return 1;
}

function cacti_log(string $message, bool $output = false, string $environ = '', int $level = 0) : void {
}

/** @var list<array{string, array<int, mixed>}> */
$GLOBALS['poller_interval_queries'] = [];

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['poller_interval_queries'][] = $params;

	return [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : int {
	$GLOBALS['poller_interval_queries'][] = $params;

	return 1;
}

function capture_define(string $name, mixed $value) : void {
	$GLOBALS['poller_interval_defined'][$name] = $value;
}

/**
 * Run the statements of a production file that match $pattern, in the scope of
 * this namespace and at their original line numbers.
 *
 * @param array<string, string> $replacements text replaced inside the block
 * @param string                $prefix       opens a construct on the line of the block, so line numbers are kept
 *
 * @return array<string, mixed> the variables the block leaves
 */
function run_block(string $file, string $pattern, array $locals = [], array $replacements = [], string $suffix = '', string $prefix = '') : array {
	$path = dirname(__DIR__, 3) . '/' . $file;
	$text = file_get_contents($path);

	if (preg_match($pattern, $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
		throw new \RuntimeException('Cannot locate the statements to run in ' . $file);
	}

	[$code, $offset] = $matches[1];

	$temporary = tempnam(sys_get_temp_dir(), 'cacti-poller-interval-');
	$source    = $prefix . strtr($code, $replacements) . $suffix;

	file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", substr_count(substr($text, 0, $offset), "\n")) . $source);

	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($path);

	try {
		return (static function (string $__file, array $__locals) : array {
			extract($__locals, EXTR_SKIP);
			require $__file;

			return get_defined_vars();
		})($temporary, $locals);
	} finally {
		unlink($temporary);
	}
}

/** Load one production function into this namespace at its original line numbers. */
function load_function(string $file, string $function) : void {
	if (!function_exists(__NAMESPACE__ . '\\' . $function)) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/' . $file, $function, __NAMESPACE__);
	}
}

/** Store the Poller Interval where read_config_option() reads it, in the cache and the table. */
function set_interval(string $value) : void {
	global $config;

	$config[OPTIONS_CLI]['poller_interval'] = $value;

	db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['poller_interval', $value]);
}

const UNUSABLE = [
	'empty'    => [''],
	'text'     => ['abc'],
	'zero'     => ['0'],
	'negative' => ['-5'],
];

beforeAll(function () : void {
	require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
});

beforeEach(function () : void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$config, $database_sessions, $database_hostname, $database_port, $database_default, $_SESSION ?? null];

	$conn = new \FakeMySQLPDO();
	$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$conn->exec('CREATE TABLE poller (id INTEGER, last_status TEXT, disabled TEXT, dbhost TEXT)');
	// a collector on localhost is refused before any connection, which reports a failed save rather than a skipped one
	$conn->exec("INSERT INTO poller VALUES (2, datetime('now', '-100 seconds'), '', 'localhost'), (3, datetime('now', '-1 hour'), '', 'localhost')");

	$database_hostname = 'poller-interval-reader';
	$database_port     = '0';
	$database_default  = 'unit_test_db';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

	$_SESSION                           = [];
	Recorder::$log                      = [];
	$GLOBALS['poller_interval_queries'] = [];
	$GLOBALS['poller_interval_defined'] = [];
});

afterEach(function () : void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	[$config, $database_sessions, $database_hostname, $database_port, $database_default, $session] = $this->saved;

	if ($session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $session;
	}
});

test('read_poller_interval gives a positive integer and falls back to the default', function (string $stored, int $expected) : void {
	set_interval($stored);

	expect(read_poller_interval())->toBe($expected);
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

test('read_poller_interval reads the table when it is forced', function () : void {
	global $config;

	set_interval('120');
	$config[OPTIONS_CLI]['poller_interval'] = '60';

	expect(read_poller_interval())->toBe(60)
		->and(read_poller_interval(true))->toBe(120);
});

test('the time in state counts polls of the interval', function (string $stored, int $seconds) : void {
	// the unit labels get_daysfromtime() reads
	global $days_from_time_settings;

	if (!isset($days_from_time_settings)) {
		require dirname(__DIR__, 3) . '/include/global_arrays.php';
	}

	set_interval($stored);

	$host = ['availability_method' => 1, 'status_event_count' => 3, 'status' => 1, 'status_rec_date' => '2000-01-01 00:00:00', 'total_polls' => 0, 'snmp_sysUpTimeInstance' => 0];

	expect(get_timeinstate($host))->toBe(get_daysfromtime($seconds));
})->with([
	'empty'    => ['', 900],
	'text'     => ['abc', 900],
	'zero'     => ['0', 900],
	'negative' => ['-5', 900],
	'ten'      => ['10', 30],
	'sixty'    => ['60', 180],
	'default'  => ['300', 900],
]);

test('the next step of a data source follows the interval', function (string $stored, int $next) : void {
	// the counters of the function are static, so every case polls its own device
	set_interval($stored);
	set_interval_option('process_leveling', 'on');

	$host = ++$GLOBALS['poller_interval_device'];

	// the second data source of the device is polled every other cycle
	expect(api_poller_get_rrd_next_step($host, 600, 1))->toBe(0)
		->and(api_poller_get_rrd_next_step($host, 600, 2))->toBe($next);
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

$GLOBALS['poller_interval_device'] = 5000;

/** Store another setting where read_config_option() reads it. */
function set_interval_option(string $name, string $value) : void {
	global $config;

	$config[OPTIONS_CLI][$name] = $value;
}

test('a collector is up while it has reported within two intervals', function (string $stored, int $gone) : void {
	set_interval($stored);
	load_function('lib/poller.php', 'remote_poller_up');

	// the table holds the age limit as a bound parameter, which the test database cannot compare
	expect(remote_poller_up(2))->toBeTrue()
		->and($GLOBALS['poller_interval_queries'][0])->toEqual([$gone, 2]);
})->with([
	'empty'    => ['', 600],
	'text'     => ['abc', 600],
	'zero'     => ['0', 600],
	'negative' => ['-5', 600],
	'ten'      => ['10', 20],
	'sixty'    => ['60', 120],
	'default'  => ['300', 600],
]);

test('the collector heartbeat check compares with the interval', function (string $stored, int $bound) : void {
	set_interval($stored);
	load_function('poller.php', 'poller_heartbeat_check');

	poller_heartbeat_check();

	expect($GLOBALS['poller_interval_queries'][0])->toEqual([$bound]);
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

test('SNMP agent statistics and settings report the interval', function (string $stored, int $interval) : void {
	set_interval($stored);
	load_function('lib/snmpagent.php', 'snmpagent_cacti_stats_update');
	load_function('lib/snmpagent.php', 'snmpagent_global_settings_update');

	snmpagent_cacti_stats_update([60, 0, 1, 2, 3, 4, 5, 6]);
	snmpagent_global_settings_update();

	$values   = null;
	$reported = null;

	foreach (Recorder::$log as $index => [$call, $arguments]) {
		if ($call === 'update') {
			$values = $arguments[0];
		}

		if ($call === 'object' && $arguments[0] === 'cactiApplPollerInterval') {
			$reported = Recorder::$log[$index + 1][1][0];
		}
	}

	expect($values['cactiStatsPollerUtilization'])->toEqual(round(60 / $interval * 100, 10))
		->and($reported)->toEqual($interval);
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

test('the full sync waits two intervals for a collector', function (string $stored, int $gap) : void {
	set_interval($stored);

	$locals = run_block('install/functions.php', '/((?:\$pinterval\s*=[^;]+;\s*)?\$gap_time\s*=[^;]+;)/');

	expect($locals['gap_time'])->toEqual($gap);
})->with([
	'empty'    => ['', 600],
	'text'     => ['abc', 600],
	'zero'     => ['0', 600],
	'negative' => ['-5', 600],
	'ten'      => ['10', 20],
	'sixty'    => ['60', 120],
	'default'  => ['300', 600],
]);

test('the script server runtime is the interval', function (string $stored, int $runtime) : void {
	set_interval($stored);

	run_block(
		'script_server.php',
		'/((?:\$polling_interval = read_config_option\(\'poller_interval\'\);.*?\n\}\n)|define\(\'MAX_POLLER_RUNTIME\', read_poller_interval\(\)\);)/s',
		[],
		['define(\'MAX_POLLER_RUNTIME\'' => 'capture_define(\'MAX_POLLER_RUNTIME\'']
	);

	expect($GLOBALS['poller_interval_defined']['MAX_POLLER_RUNTIME'])->toEqual($runtime);
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

test('the heartbeat command refuses a value below two intervals', function (string $stored, int $heartbeat, ?string $limit) : void {
	set_interval($stored);

	$pattern = '/(\$poller_interval = read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));\s*\n\s*if \(\$poller_interval \* 2\.0.*?\n\}\n)/s';
	$exited  = false;

	ob_start();

	try {
		run_block('cli/update_heartbeat.php', $pattern, ['new_heartbeat' => $heartbeat], ['exit(1);' => 'throw new \RuntimeException(\'exit\');']);
	} catch (\RuntimeException) {
		$exited = true;
	} finally {
		$output = ob_get_clean();
	}

	expect($exited)->toBe($limit !== null)
		->and($output)->toBe($limit === null ? '' : 'ERROR: Your new heartbeat must be greater or equal than ' . $limit . PHP_EOL);
})->with([
	'empty'      => ['', 100, '600'],
	'text'       => ['abc', 100, '600'],
	'zero'       => ['0', 599, '600'],
	'negative'   => ['-5', 100, '600'],
	'ten'        => ['10', 15, '20'],
	'ten fine'   => ['10', 20, null],
	'sixty'      => ['60', 120, null],
	'sixty low'  => ['60', 119, '120'],
	'default'    => ['300', 500, '600'],
]);

test('the device list derives the time in state from the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$pattern = '/(\$poller_interval = read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));\s*\n\s*\$sql_order.*?\$sql_limit";)/s';
	$locals  = run_block('host.php', $pattern, ['sql_where' => '', 'maint_devices' => [], 'rows' => 30]);

	expect($locals['sql_query'])->toContain('status_event_count*' . $interval . ',')
		->and($locals['sql_query'])->toContain('total_polls*' . $interval . ',');
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

test('the graph edit page previews the last interval', function (string $stored, string $end) : void {
	set_interval($stored);

	$locals = run_block('graphs.php', '/(\$graph_start\s*=\s*-14400;\s*\$graph_end\s*=[^;]+;)/');

	expect($locals['graph_end'])->toBe($end);
})->with([
	'empty'    => ['', '-300'],
	'text'     => ['abc', '-300'],
	'zero'     => ['0', '-300'],
	'negative' => ['-5', '-300'],
	'ten'      => ['10', '-10'],
	'sixty'    => ['60', '-60'],
	'default'  => ['300', '-300'],
]);

test('a Boost image stays valid for one interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$pattern = '/(\$poller_interval\s*=\s*read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));(?:\s*if \(!isset\(\$poller_interval\)\) \{.*?\}\n)?)/s';
	$locals  = run_block('lib/boost.php', $pattern);

	expect($locals['poller_interval'])->toEqual($interval);
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

test('a saved schedule is moved on by the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$locals = run_block('lib/api_scheduler.php', '/(\$poller_int\s*=\s*read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));)/');

	expect($locals['poller_int'])->toEqual($interval);
})->with([
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
]);

test('saved settings are sent to collectors seen within two intervals', function (string $stored, int $recent) : void {
	set_interval($stored);

	// the statements after the settings hooks: the collectors seen lately are written to, the others skipped
	$pattern = '/(\$gone_time\s*=[^;]+;.*?raise_message\(1\);\n\t\t\})/s';

	run_block('settings.php', $pattern, ['errors' => [], 'inserts' => ["('a', 'b')"]], [], "\n\t}");

	expect($_SESSION[SESS_MESSAGES]['poller_2']['level'])->toBe($recent)
		->and($_SESSION[SESS_MESSAGES]['poller_3']['level'])->toBe(MESSAGE_LEVEL_WARN);
})->with([
	'empty'    => ['', MESSAGE_LEVEL_ERROR],
	'text'     => ['abc', MESSAGE_LEVEL_ERROR],
	'zero'     => ['0', MESSAGE_LEVEL_ERROR],
	'negative' => ['-5', MESSAGE_LEVEL_ERROR],
	'ten'      => ['10', MESSAGE_LEVEL_WARN],
	'default'  => ['300', MESSAGE_LEVEL_ERROR],
]);

const INTERVAL_CASES = [
	'empty'    => ['', 300],
	'text'     => ['abc', 300],
	'zero'     => ['0', 300],
	'negative' => ['-5', 300],
	'ten'      => ['10', 10],
	'sixty'    => ['60', 60],
	'default'  => ['300', 300],
];

test('the legacy collector uses the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$locals = run_block('cmd.php', '/(\$poller_interval\s*=\s*read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));)/');

	expect($locals['poller_interval'])->toEqual($interval);
})->with(INTERVAL_CASES);

test('the legacy collector ends only when it has run over the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$pattern = '/(\$now\s*=\s*microtime\(true\);\s*\n\s*if \(\$now - \$start > \$poller_interval\) \{.*?break;\n\t\t\}\n)/s';
	$read    = run_block('cmd.php', '/(\$poller_interval\s*=\s*read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));)/');

	// the collector has been running for 20 seconds
	$locals = run_block(
		'cmd.php',
		$pattern,
		['start' => microtime(true) - 20, 'poller_interval' => $read['poller_interval'], 'ended' => false],
		['break;' => '$ended = true; break;'],
		' }',
		'foreach ([1] as $__once) { '
	);

	expect($locals['ended'])->toBe($interval < 20);
})->with(INTERVAL_CASES);

test('the poller uses the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$locals = run_block('poller.php', '/(\$poller_interval\s*=\s*(?:intval\(read_config_option\(\'poller_interval\'\)\)|read_poller_interval\(\));)/');

	expect($locals['poller_interval'])->toBe($interval);
})->with(INTERVAL_CASES);

test('the poller derives its run count and limits from the interval', function (string $stored, int $interval, int $active_profiles) : void {
	set_interval($stored);

	$read   = run_block('poller.php', '/(\$poller_interval\s*=\s*read_poller_interval\(\);)/');
	$locals = run_block(
		'poller.php',
		'/(\$poller_runs\s*=\s*max\(1, intval\(\$cron_interval \/ \$poller_interval\)\);.*?define\(\'MAX_POLLER_RUNTIME\'[^;]+;)/s',
		['poller_interval' => $read['poller_interval'], 'cron_interval' => 300, 'active_profiles' => $active_profiles, 'poller_id' => 1],
		['define(\'MAX_POLLER_RUNTIME\'' => 'capture_define(\'MAX_POLLER_RUNTIME\'']
	);

	$runs = intdiv(300, $interval);

	expect($locals['poller_runs'])->toBe($runs)
		->and($GLOBALS['poller_interval_defined']['MAX_POLLER_RUNTIME'])->toBe($runs * $interval - 2)
		->and($locals['sql_where'])->toBe($active_profiles === 1
			? "WHERE pi.poller_id = 1 AND h.disabled = ''"
			: "WHERE rrd_next_step <= $interval AND h.disabled = '' AND pi.poller_id = 1");
})->with(INTERVAL_CASES)->with([0, 1]);

test('the poller runs once when its scheduled task is more frequent than the interval', function () : void {
	set_interval('');

	$read   = run_block('poller.php', '/(\$poller_interval\s*=\s*read_poller_interval\(\);)/');
	$locals = run_block(
		'poller.php',
		'/(\$poller_runs\s*=\s*[^;]+;.*?define\(\'MAX_POLLER_RUNTIME\'[^;]+;)/s',
		['poller_interval' => $read['poller_interval'], 'cron_interval' => 60, 'active_profiles' => 1, 'poller_id' => 1],
		['define(\'MAX_POLLER_RUNTIME\'' => 'capture_define(\'MAX_POLLER_RUNTIME\'']
	);

	expect($locals['poller_runs'])->toBe(1)
		->and($GLOBALS['poller_interval_defined']['MAX_POLLER_RUNTIME'])->toBe(298);
});

test('the profile forms default to the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	require dirname(__DIR__, 3) . '/include/global_arrays.php';
	require dirname(__DIR__, 3) . '/include/global_form.php';

	expect($fields_profile_edit['step']['default'])->toEqual($interval)
		->and($fields_profile_rra_edit['steps']['default'])->toEqual($interval);
})->with(INTERVAL_CASES);

test('the data source statistics divide by the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$pattern = '/(\$polling_interval\s*=\s*\$ds_metadata\[\'rrd_step\'\]\s*\?\?\s*read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));)/';

	expect(run_block('lib/dsstats.php', $pattern, ['ds_metadata' => []])['polling_interval'])->toEqual($interval)
		->and(run_block('lib/dsstats.php', $pattern, ['ds_metadata' => ['rrd_step' => 60]])['polling_interval'])->toBe(60);
})->with(INTERVAL_CASES);

test('the RRDcheck heartbeat test uses the interval', function (string $stored, int $interval) : void {
	set_interval($stored);

	$locals = run_block('lib/rrdcheck.php', '/(\$poller_interval\s*=\s*read_(?:config_option\(\'poller_interval\'\)|poller_interval\(\));)/');

	expect($locals['poller_interval'])->toEqual($interval);
})->with(INTERVAL_CASES);

test('the process list reports the interval as the timeout', function (string $stored, int $interval) : void {
	set_interval($stored);

	$locals = run_block('support.php', '/(\$poller_interval\s*=\s*(?:\(int\) read_config_option\(\'poller_interval\'\)|read_poller_interval\(\));)/');

	expect($locals['poller_interval'])->toBe($interval);
})->with(INTERVAL_CASES);

test('a stream state expires after two intervals', function (string $stored, int $interval) : void {
	set_interval($stored);

	$pattern = '/((?:\$poller_interval\s*=\s*\(int\) read_config_option\(\'poller_interval\'\);\s*\n\s*\n\s*)?\[\$status, \$stream_error, \$stream_up\] = host_stream_availability\([^;]+;)/';
	$locals  = run_block('lib/functions.php', $pattern, ['status' => 1, 'host' => []]);

	expect($GLOBALS['poller_interval_stream_age'])->toBe(2 * $interval);
})->with(INTERVAL_CASES);

function host_stream_availability(mixed $status, array $host, int $now, int $age) : array {
	$GLOBALS['poller_interval_stream_age'] = $age;

	return [$status, '', true];
}
