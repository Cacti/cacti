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

/*
 * Issue #8646 (port of #8647 to develop): data collection scripts stored 0
 * for a missing device or sample, and the disk totals restarted after a disk
 * without a previous sample, so a partial sum was graphed as the total.
 */

namespace CactiDataCollectionUnknownFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function db_table_exists(string $table, bool $log = true, mixed $db_conn = false) : bool {
	return true;
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $col_name = '', bool $log = true, mixed $db_conn = false) : mixed {
	return $GLOBALS['ddc_previous'];
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : bool {
	return true;
}

function db_fetch_row_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : array|false {
	return $GLOBALS['ddc_host'];
}

function cacti_snmp_get(mixed ...$args) : mixed {
	return $GLOBALS['ddc_uptime'] ?? '1';
}

function cacti_snmp_walk(mixed ...$args) : array {
	$GLOBALS['ddc_walk_args'][] = $args;

	return $GLOBALS['ddc_walks'][$args[2]] ?? [];
}

$scripts = dirname(__DIR__, 3) . '/scripts';

\cacti_fixture_source_function($scripts . '/ss_net_snmp_disk_io.php', 'ss_counter_step', __NAMESPACE__);
\cacti_fixture_source_function($scripts . '/ss_net_snmp_disk_io.php', 'ss_net_snmp_disk_io', __NAMESPACE__);
\cacti_fixture_source_function($scripts . '/ss_fortigate_ips.php', 'ss_fortigate_ips', __NAMESPACE__);
\cacti_fixture_source_function($scripts . '/ss_fortigate_ipsec.php', 'ss_fortigate_ipsec', __NAMESPACE__);
\cacti_fixture_source_function($scripts . '/ss_fortigate_virus.php', 'ss_fortigate_virus', __NAMESPACE__);
\cacti_fixture_source_function($scripts . '/ss_host_cpu.php', 'ss_host_cpu_reindex', __NAMESPACE__);
\cacti_fixture_source_function($scripts . '/ss_host_cpu.php', 'ss_host_cpu_get_cpu_usage', __NAMESPACE__);

function ddc_host() : array {
	return array_fill_keys([
		'hostname', 'snmp_community', 'snmp_version', 'snmp_username', 'snmp_password',
		'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context',
		'snmp_port', 'snmp_timeout', 'snmp_retries', 'snmp_engine_id'
	], '1') + ['max_oids' => '25'];
}

function ddc_disk_walks(array $reads) : array {
	$names = [];
	$iops  = [];

	foreach ($reads as $index => $value) {
		$names[] = ['oid' => ".1.3.6.1.4.1.2021.13.15.1.1.2.$index", 'value' => 'sd' . chr(96 + $index)];
		$iops[]  = ['oid' => ".1.3.6.1.4.1.2021.13.15.1.1.5.$index", 'value' => (string) $value];
	}

	return [
		'.1.3.6.1.4.1.2021.13.15.1.1.2' => $names,
		'.1.3.6.1.4.1.2021.13.15.1.1.5' => $iops,
		'.1.3.6.1.4.1.2021.13.15.1.1.6' => []
	];
}

beforeEach(function () {
	$GLOBALS['environ']       = 'cmd';
	$GLOBALS['poller_id']     = 1;
	$GLOBALS['ddc_host']      = ddc_host();
	$GLOBALS['ddc_previous']  = null;
	$GLOBALS['ddc_walks']     = [];
	$GLOBALS['ddc_walk_args'] = [];
});

test('the disk total stays unknown when a later disk has a previous sample (#8646)', function () {
	// disk 1 has no previous sample, disk 2 does: a sum of disk 2 alone is not the total
	$GLOBALS['ddc_previous'] = json_encode(['uptime' => '1', 'dr2' => '100']);
	$GLOBALS['ddc_walks']    = ddc_disk_walks([1 => 500, 2 => 150]);

	expect(ss_net_snmp_disk_io(7))->toBe('reads:U writes:0');
});

test('the disk total sums every disk when each has a previous sample (#8646)', function () {
	$GLOBALS['ddc_previous'] = json_encode(['uptime' => '1', 'dr1' => '400', 'dr2' => '100']);
	$GLOBALS['ddc_walks']    = ddc_disk_walks([1 => 500, 2 => 150]);

	expect(ss_net_snmp_disk_io(7))->toBe('reads:150 writes:0');
});

test('the disk scripts report unknown for a missing device and walk names with the bulk size (#8646)', function () {
	$GLOBALS['ddc_host'] = [];

	expect(ss_net_snmp_disk_io(7))->toBe('reads:U writes:U')
		->and(ss_net_snmp_disk_io(''))->toBe('reads:U writes:U');

	$GLOBALS['ddc_host'] = ddc_host();

	ss_net_snmp_disk_io(7);

	expect($GLOBALS['ddc_walk_args'][0][2])->toBe('.1.3.6.1.4.1.2021.13.15.1.1.2')
		->and($GLOBALS['ddc_walk_args'][0][13])->toBe('25');
});

test('the FortiGate scripts report unknown for a bad id or a missing device (#8646)', function (int $host_id) {
	$GLOBALS['ddc_host'] = [];

	expect(ss_fortigate_ips($host_id))->toBe('ips_detected:U ips_blocked:U ips_crit:U ips_high:U ips_ano:U' . PHP_EOL)
		->and(ss_fortigate_virus($host_id))->toBe('vir_detected:U vir_blocked:U vir_det_web:U vir_det_smb:U vir_det_mail:U' . PHP_EOL)
		->and(ss_fortigate_ipsec($host_id))->toBe('total:U down:U' . PHP_EOL);
})->with([[0], [42]]);

test('the FortiGate IPsec walk passes the bulk size before the poller method (#8646)', function () {
	$GLOBALS['ddc_walks'] = ['.1.3.6.1.4.1.12356.101.12.2.2.1.20' => [['value' => '1'], ['value' => '2']]];

	expect(ss_fortigate_ipsec(3))->toBe('total:2 down:1' . PHP_EOL)
		->and($GLOBALS['ddc_walk_args'][0][13])->toBe('25');
});

test('the host CPU usage has no Total without a numeric load (#8646)', function () {
	$GLOBALS['ddc_walks'] = ['.1.3.6.1.2.1.25.3.3.1.2' => [
		['oid' => '.1.3.6.1.2.1.25.3.3.1.2.196608', 'value' => ''],
		['oid' => '.1.3.6.1.2.1.25.3.3.1.2.196609', 'value' => 'x']
	]];

	expect(ss_host_cpu_get_cpu_usage('h', 'c', 2, '', '', '', '', '', '', 161, 500, 1, 10))->toBe([]);

	$GLOBALS['ddc_walks'] = ['.1.3.6.1.2.1.25.3.3.1.2' => [
		['oid' => '.1.3.6.1.2.1.25.3.3.1.2.196608', 'value' => '10'],
		['oid' => '.1.3.6.1.2.1.25.3.3.1.2.196609', 'value' => '31']
	]];

	expect(ss_host_cpu_get_cpu_usage('h', 'c', 2, '', '', '', '', '', '', 161, 500, 1, 10))
		->toHaveKey(4000, 21.0);
});
