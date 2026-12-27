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

	$database_hostname = 'remote-poller-ids';
	$database_port     = 0;
	$database_default  = 'remote-poller-ids';

	$this->db = new PDO('sqlite::memory:');
	$this->db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->db->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, poller_id INTEGER)');
	$this->db->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER)');
	$this->db->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER)');
	// host 1 and 2 are on the main poller, 3 and 4 share remote 5, 6 is on remote 7
	$this->db->exec('INSERT INTO host VALUES (1, 1), (2, 1), (3, 5), (4, 5), (6, 7)');
	$this->db->exec('INSERT INTO graph_local VALUES (10, 1), (11, 3), (12, 4), (13, 6)');
	$this->db->exec('INSERT INTO data_local VALUES (20, 2), (21, 3), (22, 6)');

	$database_sessions = ["$database_hostname:$database_port:$database_default" => $this->db];
});

afterEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->saved;
});

describe('get_remote_poller_ids_from_devices', function () : void {
	it('returns each remote poller once, keyed by its id', function () : void {
		expect(get_remote_poller_ids_from_devices([3, 4, 6]))->toBe([5 => 5, 7 => 7]);
	});

	it('leaves out devices on the main poller', function () : void {
		expect(get_remote_poller_ids_from_devices([1, 2]))->toBe([])
			->and(get_remote_poller_ids_from_devices([1, 6]))->toBe([7 => 7]);
	});

	it('returns nothing for an empty selection', function (mixed $selection) : void {
		expect(get_remote_poller_ids_from_devices($selection))->toBe([]);
	})->with([
		'empty string' => '',
	]);

	it('ignores device ids that do not exist', function () : void {
		expect(get_remote_poller_ids_from_devices([999]))->toBe([]);
	});

	it('accepts an already joined id list', function () : void {
		expect(get_remote_poller_ids_from_devices('3, 6'))->toBe([5 => 5, 7 => 7]);
	});
});

describe('get_remote_poller_ids_from_graphs', function () : void {
	it('follows each graph to its device poller', function () : void {
		expect(get_remote_poller_ids_from_graphs([11, 12, 13]))->toBe([5 => 5, 7 => 7]);
	});

	it('leaves out graphs on the main poller and unknown graphs', function () : void {
		expect(get_remote_poller_ids_from_graphs([10, 999]))->toBe([])
			->and(get_remote_poller_ids_from_graphs(''))->toBe([]);
	});
});

describe('get_remote_poller_ids_from_data_sources', function () : void {
	it('follows each data source to its device poller', function () : void {
		expect(get_remote_poller_ids_from_data_sources([21, 22]))->toBe([5 => 5, 7 => 7]);
	});

	it('leaves out data sources on the main poller and unknown ones', function () : void {
		expect(get_remote_poller_ids_from_data_sources([20, 999]))->toBe([])
			->and(get_remote_poller_ids_from_data_sources(''))->toBe([]);
	});
});
