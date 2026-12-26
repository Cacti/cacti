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

/*
 * api_device_remove_multi() removes a batch of devices in one transaction. The
 * ids come from a request, so they are cast to integers before they reach any
 * statement, and the per-device deletes were collapsed into IN lists that must
 * cover exactly the devices asked for. The production function runs here against
 * a sqlite copy of the tables; the plugin hook, object cache, graph deletion and
 * remote poller helpers are doubles that record what they were given.
 */

namespace DeviceRemoveBatchFixture;

use PDO;

require_once dirname(__DIR__, 2) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function object_cache_get_totals(string $class, mixed $object_ids, bool $diff = false) : void {
	$GLOBALS['device_remove']['totals'][] = $class;
}

function object_cache_update_totals(string $direction) : bool {
	return true;
}

function api_plugin_hook_function(string $hook, mixed $parameters = null) : mixed {
	return $parameters;
}

function get_remote_poller_ids_from_devices(mixed $devices) : array {
	$GLOBALS['device_remove']['csv'] = $devices;

	return $GLOBALS['device_remove']['pollers'];
}

function api_delete_graphs(array $graphs, int $delete_type, bool $transaction = true) : void {
	$GLOBALS['device_remove']['graphs'] = array_values($graphs);

	foreach ($graphs as $id) {
		$GLOBALS['device_remove']['conn']->exec('DELETE FROM graph_local WHERE id = ' . (int) $id);
	}
}

function api_data_source_disable_multi(array $local_data_ids) : void {
	$GLOBALS['device_remove']['disabled'] = array_values($local_data_ids);
}

function api_data_source_remove_multi(array $local_data_ids, bool $transaction = true) : void {
	$GLOBALS['device_remove']['data_sources'] = array_values($local_data_ids);

	foreach ($local_data_ids as $id) {
		$GLOBALS['device_remove']['conn']->exec('DELETE FROM data_local WHERE id = ' . (int) $id);
	}
}

function api_device_cache_crc_update(int $poller_id, string $variable = 'poller_replicate_device_cache_crc') : void {
	$GLOBALS['device_remove']['crc'][] = $poller_id;
}

function api_device_purge_from_remote(array|int $device_ids, int $poller_id = 0) : void {
	$GLOBALS['device_remove']['purged'][] = [$device_ids, $poller_id];
}

function set_config_option(string $config_name, mixed $value, bool $remote = false) : void {
}

function raise_message(string|int $message_id, string $message = '', int $message_level = 0) : void {
	$GLOBALS['device_remove']['messages'][] = $message_id;
}

beforeAll(function () : void {
	foreach (['api_device_remove_ungraphed_data_sources', 'api_device_remove_multi'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', $function, __NAMESPACE__);
	}
});

beforeEach(function () : void {
	$this->conn  = new \TemplateExchangePDO();
	$this->prior = template_exchange_wire($this->conn);

	$this->conn->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, poller_id INTEGER, deleted TEXT DEFAULT \'\')');
	$this->conn->exec('CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER)');
	$this->conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER)');
	$this->conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER)');
	$this->conn->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER)');
	$this->conn->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, task_item_id INTEGER)');
	$this->conn->exec('CREATE TABLE poller_command (poller_id INTEGER, command TEXT)');

	foreach (['poller_item', 'poller_reindex', 'host_graph', 'host_snmp_query', 'host_snmp_cache', 'host_value_cache', 'graph_tree_items', 'reports_items', 'automation_aggregate_graphs'] as $table) {
		$this->conn->exec("CREATE TABLE $table (host_id INTEGER)");
	}

	$GLOBALS['device_remove'] = ['conn' => $this->conn, 'pollers' => [], 'csv' => null, 'totals' => [], 'graphs' => null, 'data_sources' => null, 'disabled' => null, 'crc' => [], 'purged' => [], 'messages' => []];

	$this->hosts = fn () : array => $this->conn->query('SELECT id FROM host ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
	$this->rows  = fn (string $table) : array => $this->conn->query("SELECT host_id FROM $table ORDER BY host_id")->fetchAll(PDO::FETCH_COLUMN);

	// devices 5, 12 and 88 are removed in the tests; 6 and 90 stay
	foreach ([5, 6, 12, 88, 90] as $id) {
		$this->conn->exec("INSERT INTO host (id, poller_id) VALUES ($id, 1)");

		foreach (['poller_item', 'poller_reindex', 'host_graph', 'host_snmp_query', 'host_snmp_cache', 'host_value_cache', 'graph_tree_items', 'reports_items', 'automation_aggregate_graphs'] as $table) {
			$this->conn->exec("INSERT INTO $table (host_id) VALUES ($id)");
		}
	}
});

afterEach(function () : void {
	unset($GLOBALS['device_remove']);
	template_exchange_restore($this->prior);
});

describe('api_device_remove_multi', function () : void {
	test('hands the remote poller lookup the ids as integers, in order, duplicates kept', function (array $ids, string $csv) : void {
		api_device_remove_multi($ids);

		expect($GLOBALS['device_remove']['csv'])->toBe($csv);
	})->with([
		'one id'                        => [[5], '5'],
		'several ids'                   => [[5, 12, 88], '5, 12, 88'],
		'string ids, as from a request' => [['5', '12', '88'], '5, 12, 88'],
		'duplicates are preserved'      => [[3, 3, 9], '3, 3, 9'],
		'text is cut to its number'     => [['5 OR 1=1', '12abc'], '5, 12'],
	]);

	test('removes the devices asked for from every table in one pass and leaves the rest', function () : void {
		api_device_remove_multi([5, 12, 88], 1);

		expect(($this->hosts)())->toBe([6, 90]);

		foreach (['poller_item', 'poller_reindex', 'host_graph', 'host_snmp_query', 'host_snmp_cache', 'host_value_cache', 'graph_tree_items', 'reports_items', 'automation_aggregate_graphs'] as $table) {
			expect(($this->rows)($table))->toBe([6, 90], $table);
		}
	});

	test('treats an id that is text as the number it starts with, never as SQL', function () : void {
		api_device_remove_multi(['5); DELETE FROM host; --'], 1);

		expect(($this->hosts)())->toBe([6, 12, 88, 90]);
	});

	test('removes the pending poller commands of each device and no other device that shares a prefix', function () : void {
		$this->conn->exec("INSERT INTO poller_command (poller_id, command) VALUES (1, '5:reindex'), (1, '12:reindex'), (1, '50:reindex'), (1, '6:reindex')");

		api_device_remove_multi([5, 12], 1);

		expect($this->conn->query('SELECT command FROM poller_command ORDER BY command')->fetchAll(PDO::FETCH_COLUMN))->toBe(['50:reindex', '6:reindex']);
	});

	test('deletes the graphs of the devices and the data sources left without one when asked to delete them', function () : void {
		$this->conn->exec('INSERT INTO graph_local (id, host_id) VALUES (1, 5), (2, 12), (3, 6)');
		// data source 11 still feeds a graph of another device
		$this->conn->exec('INSERT INTO data_local (id, host_id) VALUES (10, 5), (11, 12), (12, 6)');
		$this->conn->exec('INSERT INTO data_template_rrd (id, local_data_id) VALUES (110, 11)');
		$this->conn->exec('INSERT INTO graph_templates_item (id, task_item_id) VALUES (1, 110)');

		api_device_remove_multi([5, 12]);

		expect($GLOBALS['device_remove']['graphs'])->toBe([1, 2])
			->and($GLOBALS['device_remove']['data_sources'])->toBe([10])
			->and($GLOBALS['device_remove']['totals'])->toBe(['device_delete'])
			->and($this->conn->query('SELECT id FROM graph_local')->fetchAll(PDO::FETCH_COLUMN))->toBe([3])
			->and(($this->hosts)())->toBe([6, 88, 90]);
	});

	test('keeps the graphs and data sources of the devices but detaches them when told to leave them', function () : void {
		$this->conn->exec('INSERT INTO graph_local (id, host_id) VALUES (1, 5), (2, 12), (3, 6)');
		$this->conn->exec('INSERT INTO data_local (id, host_id) VALUES (10, 5), (11, 88), (12, 6)');

		api_device_remove_multi([5, 12, 88], 1);

		expect($GLOBALS['device_remove']['graphs'])->toBeNull()
			->and($GLOBALS['device_remove']['totals'])->toBe(['device_leave'])
			->and($GLOBALS['device_remove']['disabled'])->toBe([10, 11])
			->and($this->conn->query('SELECT id, host_id FROM graph_local ORDER BY id')->fetchAll(PDO::FETCH_NUM))->toBe([[1, 0], [2, 0], [3, 6]])
			->and($this->conn->query('SELECT id, host_id FROM data_local ORDER BY id')->fetchAll(PDO::FETCH_NUM))->toBe([[10, 0], [11, 0], [12, 6]]);
	});

	test('only marks a device of a remote poller as deleted and tells that poller', function () : void {
		$this->conn->exec('UPDATE host SET poller_id = 2 WHERE id = 12');
		$GLOBALS['device_remove']['pollers'] = [2 => 2];

		api_device_remove_multi([5, 12], 1);

		expect($this->conn->query('SELECT id, deleted FROM host WHERE id IN (5, 12) ORDER BY id')->fetchAll(PDO::FETCH_NUM))->toBe([[12, 'on']])
			->and($GLOBALS['device_remove']['crc'])->toBe([2])
			->and($GLOBALS['device_remove']['purged'])->toBe([[[5, 12], 2]]);
	});

	test('does nothing for an empty list', function () : void {
		api_device_remove_multi([]);

		expect(($this->hosts)())->toBe([5, 6, 12, 88, 90])
			->and($GLOBALS['device_remove']['totals'])->toBe([])
			->and($GLOBALS['device_remove']['csv'])->toBeNull();
	});

	test('rolls everything back and reports it when a cleanup statement fails', function () : void {
		$this->conn->exec("CREATE TRIGGER reports_items_refuse BEFORE DELETE ON reports_items BEGIN SELECT RAISE(ABORT, 'refused'); END");

		api_device_remove_multi([5, 12], 1);

		expect(($this->hosts)())->toBe([5, 6, 12, 88, 90])
			->and(($this->rows)('poller_item'))->toBe([5, 6, 12, 88, 90])
			->and($GLOBALS['device_remove']['messages'])->toBe(['device_remove_multi_failed']);
	});
});
