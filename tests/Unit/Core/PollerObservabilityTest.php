<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

declare(strict_types = 1);

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/lib/poller_metrics.php';

function poller_metrics_seed_db(FakeMySQLPDO $conn = new FakeMySQLPDO()) : FakeMySQLPDO {
	$conn->exec('CREATE TABLE poller (
		id INTEGER PRIMARY KEY,
		disabled TEXT NOT NULL,
		name TEXT NOT NULL,
		status INTEGER NOT NULL,
		total_time REAL NOT NULL,
		avg_time REAL NOT NULL,
		max_time REAL NOT NULL,
		total_polls INTEGER NOT NULL
	)');
	$conn->exec('CREATE TABLE host (
		id INTEGER PRIMARY KEY,
		poller_id INTEGER NOT NULL,
		disabled TEXT NOT NULL,
		deleted TEXT NOT NULL,
		status INTEGER NOT NULL,
		bulk_walk_size INTEGER NOT NULL,
		snmp_timeout INTEGER NOT NULL
	)');
	$conn->exec('CREATE TABLE poller_output (local_data_id INTEGER, rrd_name TEXT)');
	$conn->exec('CREATE TABLE poller_output_boost (local_data_id INTEGER, rrd_name TEXT)');

	$conn->exec("INSERT INTO poller VALUES
		(1, '', 'Main Poller', 2, 12.5, 11.2, 24.0, 100),
		(2, '', 'Remote \"West\"', 2, 4.25, 4.0, 6.5, 50)");
	$conn->exec("INSERT INTO host VALUES
		(10, 1, '', '', 3, 10, 500),
		(11, 1, '', '', 1, 16, 1000),
		(12, 1, 'on', '', 1, 10, 500),
		(13, 1, '', 'on', 1, 10, 500),
		(20, 2, '', '', 3, 10, 500)");
	$conn->exec("INSERT INTO poller_output VALUES (1, 'traffic_in'), (2, 'traffic_out')");
	$conn->exec("INSERT INTO poller_output_boost VALUES (3, 'cpu')");

	// Boost depth comes from table statistics, so the estimate deliberately
	// differs from the one row stored above.
	$conn->exec("ATTACH DATABASE ':memory:' AS information_schema");
	$conn->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, TABLE_ROWS INTEGER)');
	$conn->exec("INSERT INTO information_schema.TABLES VALUES
		('cacti', 'poller_output_boost', 1234),
		('cacti', 'poller_output_boost_arch_1700000000', 66),
		('cacti', 'poller_output', 2),
		('other', 'poller_output_boost', 999)");

	return $conn;
}

test('poller_metrics_collect reports per-poller stats and queue depth', function () : void {
	$conn = poller_metrics_seed_db();

	$all = poller_metrics_collect(0, $conn, 1);
	expect($all)->toHaveCount(2);
	expect($all[0]['poller_id'])->toBe(1)
		->and($all[0]['hosts_total'])->toBe(2)
		->and($all[0]['hosts_down'])->toBe(1)
		->and($all[0]['max_time'])->toBe(24.0)
		->and($all[0]['output_queue_rows'])->toBe(2)
		->and($all[0]['boost_queue_rows'])->toBe(1300);
	expect($all[1]['poller_id'])->toBe(2)
		->and($all[1]['hosts_total'])->toBe(1)
		->and($all[1]['hosts_down'])->toBe(0)
		->and($all[1]['output_queue_rows'])->toBe(0)
		->and($all[1]['boost_queue_rows'])->toBe(0);

	$single = poller_metrics_collect(2, $conn);
	expect($single)->toHaveCount(1)
		->and($single[0]['name'])->toBe('Remote "West"');
});

test('queue depth belongs to the poller that owns the database, not to poller 1', function () : void {
	$conn = poller_metrics_seed_db();

	$all = poller_metrics_collect(0, $conn, 2);

	expect($all[0]['output_queue_rows'])->toBe(0)
		->and($all[0]['boost_queue_rows'])->toBe(0)
		->and($all[1]['output_queue_rows'])->toBe(2)
		->and($all[1]['boost_queue_rows'])->toBe(1300);

	$default = poller_metrics_collect(0, $conn);
	$owner   = array_values(array_filter($default, fn (array $m) : bool => $m['output_queue_rows'] > 0));

	expect(array_column($owner, 'poller_id'))->toBe([POLLER_ID]);
});

test('poller_metrics_render_openmetrics follows OpenMetrics family naming', function () : void {
	$om = poller_metrics_render_openmetrics(poller_metrics_collect(0, poller_metrics_seed_db(), 1));

	expect($om)->toContain('# TYPE cacti_poller_total_time_seconds gauge')
		->and($om)->toContain('# TYPE cacti_poller_polls counter')
		->and($om)->toContain('# HELP cacti_poller_polls ')
		->and($om)->toContain('cacti_poller_polls_total{poller_id="1",name="Main Poller"} 100')
		->and($om)->not->toContain('# TYPE cacti_poller_polls_total')
		->and($om)->toContain('# TYPE cacti_poller_hosts gauge')
		->and($om)->toContain('cacti_poller_hosts{poller_id="2",name="Remote \\"West\\""} 1')
		->and($om)->not->toContain('cacti_poller_hosts_total')
		->and($om)->toContain('cacti_poller_hosts_down{poller_id="1",name="Main Poller"} 1')
		->and($om)->toContain('# TYPE cacti_poller_max_time_seconds gauge')
		->and($om)->toContain('cacti_poller_max_time_seconds{poller_id="1",name="Main Poller"} 24.000000')
		->and($om)->toContain('# TYPE cacti_poller_status gauge')
		->and($om)->toContain('cacti_poller_status{poller_id="1",name="Main Poller"} 2')
		->and($om)->toContain('# TYPE cacti_poller_disabled gauge')
		->and($om)->toContain('cacti_poller_disabled{poller_id="2",name="Remote \\"West\\""} 0')
		->and($om)->toContain('cacti_poller_boost_queue_rows{poller_id="1",name="Main Poller"} 1300')
		->and($om)->toEndWith("# EOF\n");
});

test('cli/poller_metrics.php answers every spelling of version and help', function (string $flag, string $expected) : void {
	$cli = dirname(__DIR__, 3) . '/cli/poller_metrics.php';

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' ' . $flag, $out, $rc);

	expect($rc)->toBe(0)
		->and($out[0])->toStartWith($expected);
})->with([
	['--version', 'Cacti Poller Metrics Utility, Version '], ['-v', 'Cacti Poller Metrics Utility, Version '], ['-V', 'Cacti Poller Metrics Utility, Version '],
	['--help', 'usage: poller_metrics.php'], ['-h', 'usage: poller_metrics.php'], ['-H', 'usage: poller_metrics.php'],
]);

test('cli/poller_metrics.php --help exits cleanly', function () : void {
	$cli = dirname(__DIR__, 3) . '/cli/poller_metrics.php';
	$out = [];
	$rc  = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --help', $out, $rc);

	expect($rc)->toBe(0)
		->and(implode("\n", $out))->toContain('usage: poller_metrics.php');
});

test('cli/poller_metrics.php rejects an unknown --format', function () : void {
	$cli = dirname(__DIR__, 3) . '/cli/poller_metrics.php';
	$out = [];
	$rc  = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --format=xml 2>&1', $out, $rc);

	expect($rc)->toBe(1)
		->and(implode("\n", $out))->toContain("ERROR: Unknown --format 'xml'");
});

test('cli/poller_metrics.php rejects a --poller-id that is not a whole number', function () : void {
	$cli = dirname(__DIR__, 3) . '/cli/poller_metrics.php';

	foreach (['west', '-2', '1.5'] as $value) {
		$out = [];
		$rc  = 0;
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --poller-id=' . escapeshellarg($value) . ' 2>&1', $out, $rc);

		expect($rc)->toBe(1)
			->and(implode("\n", $out))->toContain('ERROR: --poller-id must be');
	}
});

test('cli/poller_metrics.php names development, beta and release versions as Cacti does', function (string $stored, string $shown) {
	$root = sys_get_temp_dir() . '/cacti-version-' . bin2hex(random_bytes(6));
	mkdir($root . '/cli', 0700, true);
	mkdir($root . '/include');

	try {
		copy(dirname(__DIR__, 3) . '/cli/poller_metrics.php', $root . '/cli/poller_metrics.php');
		file_put_contents($root . '/include/cacti_version', $stored . "\n");
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/cli/poller_metrics.php') . ' --version', $output, $status);
	} finally {
		array_map(unlink(...), glob($root . '/*/*') ?: []);
		rmdir($root . '/cli');
		rmdir($root . '/include');
		rmdir($root);
	}

	expect($status)->toBe(0)
		->and($output)->toBe(['Cacti Poller Metrics Utility, Version ' . $shown]);
})->with([['1.3.0.-1', '1.3.0 - Dev'], ['1.3.0.2', '1.3.0 - Beta 2'], ['1.3.0', '1.3.0']]);

test('cli/poller_metrics.php reads a flag after --poller-id or --format as its value', function (string $arguments, string $error) {
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/cli/poller_metrics.php') . ' ' . $arguments . ' 2>&1', $output, $status);

	expect($status)->toBe(1)
		->and(implode("\n", $output))->toContain($error);
})->with([['--poller-id -v', 'ERROR: --poller-id must be'], ['--format -h', "ERROR: Unknown --format '-h'"]]);

test('poller_metrics_collect fails when a table cannot be read', function (string $table, string $error) : void {
	// A query that the server refuses makes the lib/database.php helpers return false, not an empty list.
	$conn = poller_metrics_seed_db(new class($table) extends FakeMySQLPDO {
		public function __construct(private string $unreadable) {
			parent::__construct();
		}

		public function prepare(string $query, array $options = []) : PDOStatement|false {
			if (preg_match('/\bFROM\s+' . preg_quote($this->unreadable, '/') . '\b/', $query) !== 1) {
				return parent::prepare($query, $options);
			}

			return new class extends PDOStatement {
				public function execute(?array $params = null) : bool {
					throw new PDOException("Table doesn't exist", 1146);
				}

				public function closeCursor() : bool {
					return true;
				}
			};
		}
	});

	expect(fn () : array => poller_metrics_collect(0, $conn, 1))->toThrow(RuntimeException::class, $error);
})->with([
	'pollers'          => ['poller', 'The poller table could not be read.'],
	'devices'          => ['host', 'The host table could not be read.'],
	'output queue'     => ['poller_output', 'The poller_output table could not be read.'],
	'table statistics' => ['information_schema.TABLES', 'The boost table statistics could not be read.'],
]);

test('poller_metrics_collect fails for a poller that does not exist', function () : void {
	expect(fn () : array => poller_metrics_collect(77, poller_metrics_seed_db(), 1))->toThrow(RuntimeException::class, 'Poller 77 does not exist.');
});

test('a soft-deleted device is counted neither as a host nor as down', function () : void {
	$conn = poller_metrics_seed_db();
	$conn->exec("UPDATE host SET deleted = 'on' WHERE id = 11");

	$metrics = poller_metrics_collect(1, $conn, 1);

	expect($metrics[0]['hosts_total'])->toBe(1)
		->and($metrics[0]['hosts_down'])->toBe(0);
});

test('the queue depth can come from another connection than the poller status', function () : void {
	$main  = poller_metrics_seed_db();
	$local = poller_metrics_seed_db();
	$main->exec('DELETE FROM poller_output');
	$local->exec('UPDATE poller SET total_time = 0');

	$metrics = poller_metrics_collect(2, $main, 2, $local);

	expect($metrics[0]['total_time'])->toBe(4.25)
		->and($metrics[0]['output_queue_rows'])->toBe(2);
});

/**
 * Run cli/poller_metrics.php through tests/fixtures/Core/PollerMetricsCli.php, which gives it an in-memory database.
 *
 * @param array<string, string> $settings the fixture's settings, see PollerMetricsCli.php
 *
 * @return array{0: int, 1: string, 2: string} exit status, output and error output
 */
function poller_metrics_cli_fixture_with(array $settings, string ...$words) : array {
	// The request coverage run keeps Xdebug on, so the script's lines are credited to cli/poller_metrics.php.
	$xdebug  = getenv('CACTI_PR_RAW_COVERAGE') === false || getenv('CACTI_PR_RAW_COVERAGE') === '' ? ['-d', 'xdebug.mode=off'] : [];
	$process = proc_open([PHP_BINARY, ...$xdebug, dirname(__DIR__, 2) . '/fixtures/Core/PollerMetricsCli.php', ...$words], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $settings + getenv());
	$output  = (string) stream_get_contents($pipes[1]);
	$error   = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return [proc_close($process), $output, $error];
}

/** @return array{0: int, 1: string, 2: string} exit status, output and error output */
function poller_metrics_cli_fixture(string ...$words) : array {
	return poller_metrics_cli_fixture_with([], ...$words);
}

test('cli/poller_metrics.php exits 1 without output when the metrics cannot be collected', function (array $settings, array $words, string $message) : void {
	foreach (['openmetrics', 'json'] as $format) {
		expect(poller_metrics_cli_fixture_with($settings, "--format=$format", ...$words))->toBe([1, '', "ERROR: $message\n"]);
	}
})->with([
	'no poller table'        => [['POLLER_METRICS_DROP' => 'poller'], [], 'The poller table could not be read.'],
	'no queue table'         => [['POLLER_METRICS_DROP' => 'poller_output'], [], 'The poller_output table could not be read.'],
	'unknown poller'         => [[], ['--poller-id=77'], 'Poller 77 does not exist.'],
	'main server is offline' => [['POLLER_METRICS_COLLECTOR' => 'offline'], [], 'The main Cacti database cannot be reached from this collector.'],
]);

test('cli/poller_metrics.php reads the main database on a collector and its own queue', function () : void {
	[$status, $output, $error] = poller_metrics_cli_fixture_with(['POLLER_METRICS_COLLECTOR' => 'online'], '--poller-id=2', '--format=json');
	$metrics                   = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and($metrics[0]['total_time'])->toBe(99.5)
		->and($metrics[0]['output_queue_rows'])->toBe(1);
});

test('cli/poller_metrics.php prints every poller as JSON, or the one it is asked for', function (array $words, array $pollers) : void {
	[$status, $output, $error] = poller_metrics_cli_fixture('--format=json', ...$words);
	$metrics                   = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(array_column($metrics, 'poller_id'))->toBe($pollers)
		->and($metrics[0])->toMatchArray(['name' => $pollers === [2] ? 'West' : 'Main Poller', 'hosts_total' => $pollers === [2] ? 1 : 2, 'hosts_down' => $pollers === [2] ? 0 : 1]);
})->with([
	'all pollers'       => [[], [1, 2]],
	'poller 0 is all'   => [['--poller-id=0'], [1, 2]],
	'one poller'        => [['--poller-id=2'], [2]],
]);

test('cli/poller_metrics.php prints OpenMetrics unless it is asked for JSON', function (array $words) : void {
	[$status, $output, $error] = poller_metrics_cli_fixture(...$words);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and($output)->toContain('Main Poller')
		->and($output)->toEndWith("# EOF\n");
})->with([[[]], [['--format=openmetrics']]]);

test('cli/poller_metrics.php answers version and help, and refuses bad options, as the script does', function (array $words, int $status, string $out, string $err) : void {
	[$code, $output, $error] = poller_metrics_cli_fixture(...$words);

	expect($code)->toBe($status)
		->and(str_starts_with($output, $out))->toBeTrue()
		->and(str_starts_with($error, $err))->toBeTrue();
})->with([
	'version' => [['-V'], 0, 'Cacti Poller Metrics Utility, Version ', ''],
	'help'    => [['-h'], 0, 'usage: poller_metrics.php', ''],
	'id'      => [['--poller-id=west'], 1, '', 'ERROR: --poller-id must be a poller ID'],
	'format'  => [['--format=xml'], 1, '', "ERROR: Unknown --format 'xml'. Use openmetrics or json."],
]);
