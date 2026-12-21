<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

/** Called by the existing disposable exporter fixture after native catalog import. */
function builtin_infiniband_fixture_acceptance(int $host_id, string $endpoint): array {
	if (!preg_match('/^http:\/\/127[.]0[.]0[.]1:[0-9]+$/D', $endpoint)) {
		throw new RuntimeException('Disposable localhost exporter required.');
	}
	$root   = dirname(__DIR__, 2);
	$key    = 'path_ib_exporter_' . $host_id . '_local_ib';
	$before = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', [$key]);
	$result = [];

	try {
		$output                  = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/cli/configure_infiniband_exporter.php', '--host-id=' . $host_id, '--profile=local_ib', '--url=' . $endpoint . '/infiniband', '--allow-http']);
		$result['configuration'] = str_contains($output, 'configuration saved');
		$query                   = (int) db_fetch_cell("SELECT id FROM snmp_query WHERE name = 'Linux InfiniBand - Local HCA Port'");

		if ($query < 1) {
			throw new RuntimeException('Local InfiniBand query is not installed.');
		}
		$profile                                 = (int) db_fetch_cell("SELECT id FROM host_template WHERE name = 'Linux InfiniBand Exporter Host'");
		$result['explicit_profile_only']         = $profile > 0 && (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_template_snmp_query WHERE host_template_id = ?', [$profile]) === 1 && (int) db_fetch_cell_prepared('SELECT snmp_query_id FROM host_template_snmp_query WHERE host_template_id = ?', [$profile]) === $query;
		$result['no_vendor_identification_rule'] = $profile > 0 && (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM automation_templates WHERE host_template = ?', [$profile])        === 0;
		db_execute_prepared('REPLACE INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (?, ?, 2)', [$host_id, $query]);
		run_data_query($host_id, $query, false, true);
		$count                    = (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'index'", [$host_id, $query]);
		$result['two_guid_ports'] = $count === 2;
		update_reindex_cache($host_id, $query);
		$assertion              = db_fetch_row_prepared('SELECT action, assert_value FROM poller_reindex WHERE host_id = ? AND data_query_id = ?', [$host_id, $query]);
		$script                 = $root . '/scripts/ss_infiniband_exporter.php';
		$actual                 = builtin_exporter_fixture_cli([PHP_BINARY, $script, (string) $host_id, 'local_ib', 'num_indexes']);
		$result['count_stable'] = $actual === '2' && (string) ($assertion['assert_value'] ?? '') === $actual && (int) ($assertion['action'] ?? -1) === POLLER_ACTION_SCRIPT_PHP;
		$index                  = db_fetch_cell_prepared("SELECT snmp_index FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'identity' AND field_value = ?", [$host_id, $query, '0011223344556677:1']);

		if (!is_string($index) || !preg_match('/^[a-f0-9]{64}$/D', $index)) {
			throw new RuntimeException('GUID port identity missing.');
		}

		foreach (['rx_bytes' => '0', 'tx_bytes' => '400', 'state' => '4', 'rx_errors' => '0', 'symbol_errors' => 'U', 'tx_wait' => '12'] as $field => $expected) {
			$result['poll_' . $field] = builtin_exporter_fixture_cli([PHP_BINARY, $script, (string) $host_id, 'local_ib', 'get', $field, $index]) === $expected;
		}
		$association = db_fetch_row_prepared('SELECT id, graph_template_id FROM snmp_query_graph WHERE snmp_query_id = ? AND name = ?', [$query, 'Linux InfiniBand - Local HCA Port - tx_bytes']);

		if (!$association) {
			throw new RuntimeException('InfiniBand traffic graph missing.');
		}
		$rule = ['id' => 0, 'name' => 'Fixture manual local IB traffic', 'snmp_query_id' => $query, 'graph_type_id' => $association['id']];
		create_dq_graphs($host_id, $query, $rule);
		create_dq_graphs($host_id, $query, $rule);
		$result['explicit_graphs_once'] = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ? AND snmp_query_id = ? AND snmp_query_graph_id = ?', [$host_id, $query, $association['id']])                                                                                             === 2;
		$result['counter_semantics']    = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM snmp_query_graph_rrd qgr INNER JOIN data_template_rrd dtr ON dtr.id = qgr.data_template_rrd_id WHERE qgr.snmp_query_graph_id = ? AND dtr.data_source_type_id = 3 AND dtr.rrd_minimum = ?', [$association['id'], '0']) === 1;
		$commands                       = $script . ' ss_infiniband_exporter ' . $host_id . ' local_ib get rx_bytes ' . $index . "\n" .
			$script . ' ss_infiniband_exporter ' . $host_id . ' local_ib get tx_bytes ' . $index . "\n" .
			$script . ' ss_infiniband_exporter ' . $host_id . ' local_ib get symbol_errors ' . $index . "\nquit\n";
		$resident                        = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/script_server.php', 'cmd'], false, $commands);
		$result['resident_indexed_gets'] = preg_match('/^PHP Script Server has Started[^\n]*\n0\n400\nU(?:\n|$)/', $resident) === 1;
		$result += builtin_infiniband_fixture_rrd_acceptance($host_id, $query, $association, $index);
	} finally {
		if ($before) {
			db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$key, $before['value']]);
		} else {
			db_execute_prepared('DELETE FROM settings WHERE name = ?', [$key]);
		}
	}

	return $result;
}

/** Update and render the actual imported tx_bytes DERIVE source, never a hand-built substitute. */
function builtin_infiniband_fixture_rrd_acceptance(int $host_id, int $query, array $association, string $index): array {
	$graph_id      = (int) db_fetch_cell_prepared('SELECT id FROM graph_local WHERE host_id = ? AND snmp_query_id = ? AND snmp_query_graph_id = ? AND snmp_index = ? ORDER BY id DESC LIMIT 1', [$host_id, $query, $association['id'], $index]);
	$local_data_id = (int) db_fetch_cell_prepared('SELECT dl.id FROM data_local dl INNER JOIN snmp_query_graph_rrd sqgr ON sqgr.data_template_id = dl.data_template_id WHERE dl.host_id = ? AND dl.snmp_query_id = ? AND dl.snmp_index = ? AND sqgr.snmp_query_graph_id = ? AND sqgr.snmp_field_name = ?', [$host_id, $query, $index, $association['id'], 'tx_bytes']);

	if ($graph_id < 1 || $local_data_id < 1) {
		throw new RuntimeException('Actual InfiniBand graph/data source not created.');
	}
	$step = (int) db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', [$local_data_id]);

	if ($step !== 300) {
		throw new RuntimeException('Fixture requires the native five-minute RRD profile.');
	}
	$path = get_data_source_path($local_data_id, true);

	if (!str_contains($path, '/cacti-snmp-fixture-rra-') || is_file($path)) {
		throw new RuntimeException('Fixture requires an unused private RRD path.');
	}
	$result = [];

	try {
		rrdtool_function_create($local_data_id, false);
		$result['rrd_created'] = is_file($path);
		$t                     = intdiv(time(), $step) * $step - 10 * $step;
		$updates               = [];

		// Already-byte counter samples: zero rate, +600 bytes/300 seconds, reset, recovery.
		foreach (['400', '400', '1000', '1600', '1', '601', 'U', 'U'] as $number => $value) {
			$updates[$t + $number * $step] = ['value' => $value];
		}
		rrdtool_function_update([$path => ['local_data_id' => $local_data_id, 'times' => $updates]]);
		$fetch      = rrdtool_function_fetch($local_data_id, $t, $t + 8 * $step, $step, true);
		$raw_values = $fetch['values'][0] ?? [];

		foreach (['zero' => [1, 0.0], 'positive' => [2, 2.0], 'recovery' => [5, 2.0]] as $name => [$offset, $expected]) {
			$value                        = $raw_values[$t + $offset * $step] ?? null;
			$result['rrd_fetch_' . $name] = is_numeric($value) && abs((float) $value - $expected) < 0.000001;
		}
		$result['rrd_fetch_reset_unknown'] = ($raw_values[$t + 4 * $step] ?? null) === 'U';
		$options                           = ['graph_start' => $t, 'graph_end' => $t + 8 * $step];
		$meta                              = [];
		$xport                             = rrdtool_function_graph($graph_id, 0, $options + ['export_csv' => true], null, $meta, 1);
		$shown                             = [];

		foreach (is_array($xport) ? ($xport['data'] ?? []) : [] as $number => $row) {
			$timestamp         = (int) ($xport['meta']['start'] ?? 0) + ((int) $number - 1) * (int) ($xport['meta']['step'] ?? $step);
			$shown[$timestamp] = $row['col1'] ?? null;
		}

		foreach (['zero' => [1, 0.0], 'positive' => [2, 2.0], 'recovery' => [5, 2.0]] as $name => [$offset, $expected]) {
			$value                                          = $shown[$t + $offset * $step] ?? null;
			$result['graph_' . $name . '_bytes_per_second'] = is_numeric($value) && abs((float) $value - $expected) < 0.000001;
		}
		$result['graph_reset_unknown']   = array_key_exists($t + 4 * $step, $shown) && !is_numeric($shown[$t + 4 * $step]);
		$result['no_additional_scaling'] = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_templates_item WHERE local_graph_id = ? AND cdef_id <> 0', [$graph_id]) === 0;
		$result['stored_bytes_label']    = db_fetch_cell_prepared('SELECT vertical_label FROM graph_templates_graph WHERE local_graph_id = ?', [$graph_id])                 === 'Bytes/second';
		ob_start();
		rrdtool_function_graph($graph_id, 0, $options + ['print_source' => true], null, $meta, 1);
		$command                         = html_entity_decode(strip_tags((string) ob_get_clean()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$result['rendered_bytes_label']  = preg_match('/--vertical-label(?:=|\s+)[\'\"]?Bytes\/second/', $command) === 1;

		if (!$result['rendered_bytes_label']) {
			throw new RuntimeException('Rendered label source: ' . $command);
		}
		$render                          = rrdtool_function_graph($graph_id, 0, $options + ['graphv' => true, 'output_flag' => RRDTOOL_OUTPUT_STDOUT], null, $meta, 1);
		$result['rendered_actual_graph'] = is_string($render) && str_contains($render, 'image = BLOB_SIZE:');
	} finally {
		if (is_file($path)) {
			unlink($path);
		}
	}

	return $result;
}
