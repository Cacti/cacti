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

declare(strict_types = 1);

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/lib/database.php';
require_once dirname(__DIR__, 4) . '/lib/poller.php';

beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->saved = [$database_sessions, $database_hostname, $database_port, $database_default];

	$database_hostname = 'process-registry';
	$database_port     = 0;
	$database_default  = 'process-registry';

	$this->db = new PDO('sqlite::memory:');
	$this->db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->db->sqliteCreateFunction('UNIX_TIMESTAMP', static fn (?string $at = null) : int => $at === null ? time() : (int) strtotime($at));
	$this->db->exec('CREATE TABLE processes (id INTEGER PRIMARY KEY, pid INTEGER, started TEXT, timeout INTEGER, hostname TEXT)');

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $this->db];
	$this->me          = cacti_process_registry_hostname();
});

afterEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->saved;
});

function process_registry_row(PDO $db, int $id, string $hostname, string $started, int $timeout) : void {
	$db->prepare('INSERT INTO processes VALUES (?, ?, ?, ?, ?)')->execute([$id, 1000 + $id, $started, $timeout, $hostname]);
}

describe('cacti_process_registry_row_is_local', function () : void {
	it('claims rows from this host and rows from before host names were recorded', function () : void {
		expect(cacti_process_registry_row_is_local(['hostname' => cacti_process_registry_hostname()]))->toBeTrue()
			->and(cacti_process_registry_row_is_local(['hostname' => '']))->toBeTrue()
			->and(cacti_process_registry_row_is_local([]))->toBeTrue();
	});

	it('does not claim a row another host registered', function () : void {
		expect(cacti_process_registry_row_is_local(['hostname' => 'other-' . cacti_process_registry_hostname()]))->toBeFalse();
	});

	it('uses a host name that fits the column', function () : void {
		expect(cacti_process_registry_hostname())->not->toBe('')
			->and(strlen(cacti_process_registry_hostname()))->toBeLessThanOrEqual(100);
	});
});

describe('cacti_process_registry_local_rows', function () : void {
	it('returns nothing when the rows could not be read', function (mixed $rows) : void {
		expect(cacti_process_registry_local_rows($rows))->toBe([]);
	})->with([
		'false'  => false,
		'null'   => null,
		'string' => 'rows',
	]);

	it('keeps local rows and drops foreign ones', function () : void {
		$rows = [
			['id' => 1, 'pid' => 1001, 'hostname' => $this->me],
			['id' => 2, 'pid' => 1002, 'hostname' => 'elsewhere'],
			['id' => 3, 'pid' => 1003, 'hostname' => ''],
		];

		expect(array_column(cacti_process_registry_local_rows($rows), 'id'))->toBe([1, 3]);
	});

	it('retires a foreign row only once its timeout has passed', function () : void {
		$old   = date('Y-m-d H:i:s', time() - 600);
		$fresh = date('Y-m-d H:i:s', time() - 5);

		process_registry_row($this->db, 1, 'elsewhere', $old, 300);
		process_registry_row($this->db, 2, 'elsewhere', $fresh, 300);

		cacti_process_registry_local_rows([
			['id' => 1, 'pid' => 1001, 'hostname' => 'elsewhere'],
			['id' => 2, 'pid' => 1002, 'hostname' => 'elsewhere'],
		]);

		$left = $this->db->query('SELECT id FROM processes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

		expect(array_map('intval', $left))->toBe([2]);
	});

	it('never deletes a local row, however old', function () : void {
		process_registry_row($this->db, 1, $this->me, date('Y-m-d H:i:s', time() - 99999), 10);

		cacti_process_registry_local_rows([['id' => 1, 'pid' => 1001, 'hostname' => $this->me]]);

		expect((int) $this->db->query('SELECT COUNT(*) FROM processes')->fetchColumn())->toBe(1);
	});

	it('does not retire a foreign row whose pid has changed since it was read', function () : void {
		process_registry_row($this->db, 1, 'elsewhere', date('Y-m-d H:i:s', time() - 600), 300);

		cacti_process_registry_local_rows([['id' => 1, 'pid' => 4242, 'hostname' => 'elsewhere']]);

		expect((int) $this->db->query('SELECT COUNT(*) FROM processes')->fetchColumn())->toBe(1);
	});
});
