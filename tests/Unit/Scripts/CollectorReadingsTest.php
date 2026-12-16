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

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

$called_by_script_server   = true;
$collector_error_reporting = error_reporting();
require_once dirname(__DIR__, 3) . '/scripts/ss_hstats.php';
require_once dirname(__DIR__, 3) . '/scripts/ss_cpoller.php';
error_reporting($collector_error_reporting);

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->collectorSession = "$database_hostname:$database_port:$database_default";
	$this->collectorPrior   = $database_sessions[$this->collectorSession] ?? null;
	$this->collectorDb      = new class extends FakeMySQLPDO {
		public int $queries = 0;

		public function prepare(string $query, array $options = []): PDOStatement|false {
			$this->queries++;

			return parent::prepare($query, $options);
		}
	};
	$this->collectorDb->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, polling_time TEXT)');
	$this->collectorDb->exec('CREATE TABLE poller (id INTEGER PRIMARY KEY, name TEXT, avg_time TEXT)');
	$this->collectorDb->exec('CREATE TABLE settings (name TEXT, value TEXT)');
	$this->collectorDb->exec('CREATE TABLE host_errors (poller_id INTEGER, errors INTEGER)');
	$database_sessions[$this->collectorSession] = $this->collectorDb;
});

afterEach(function () {
	global $database_sessions;

	if ($this->collectorPrior === null) {
		unset($database_sessions[$this->collectorSession]);
	} else {
		$database_sessions[$this->collectorSession] = $this->collectorPrior;
	}
});

test('host and collector readings keep zero and reject missing or malformed values', function (?string $value, string $expected) {
	foreach (['host' => 'polling_time', 'poller' => 'avg_time'] as $table => $column) {
		$this->collectorDb->prepare("INSERT INTO $table (id, $column) VALUES (1, ?)")->execute([$value]);
	}
	$this->collectorDb->queries = 0;

	expect(ss_hstats(1, 'polling_time'))->toBe($expected)
		->and(ss_cpoller('get', 'avgTime', '1'))->toBe($expected)
		->and($this->collectorDb->queries)->toBe(2)
		->and(ss_hstats(99, 'polling_time'))->toBe('U')
		->and(ss_cpoller('get', 'avgTime', '99'))->toBe('U')
		->and(ss_cpoller('get', 'getTotalErrors', '1'))->toBe('U');
})->with([
	['0', '0'], ['1.25', '1.25'], ['18446744073709551615', '18446744073709551615'],
	[null, 'U'], ['', 'U'], ['broken', 'U'], ['1e999', 'U'],
]);

test('recache statistics validate both fields with one lookup per reading', function (string $stats, string $time, string $devices) {
	$this->collectorDb->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute(['stats_recache_3', $stats]);
	$this->collectorDb->queries = 0;

	expect(ss_cpoller('get', 'recacheTime', '3'))->toBe($time)
		->and(ss_cpoller('get', 'recacheDevices', '3'))->toBe($devices)
		->and($this->collectorDb->queries)->toBe(2)
		->and(ss_cpoller('get', 'recacheTime', '99'))->toBe('U');
})->with([
	['RecacheTime:0 DevicesRecached:0', '0', '0'],
	['RecacheTime:1.25 DevicesRecached:7', '1.25', '7'],
	['RecacheTime DevicesRecached:', 'U', 'U'],
	['RecacheTime:broken DevicesRecached:2:3', 'U', 'U'],
	['', 'U', 'U'],
]);

test('collector indexes and labels keep the data query output contract', function () {
	$this->collectorDb->exec("INSERT INTO poller (id, name) VALUES (1, 'Main'), (2, 'Remote')");

	foreach (['index' => "1\n2\n", 'pollerId' => "1!1\n2!2\n", 'pollerName' => "1!Main\n2!Remote\n"] as $field => $expected) {
		ob_start();

		try {
			ss_cpoller($field === 'index' ? 'index' : 'query', $field);
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		expect($output)->toBe($expected);
	}
});
