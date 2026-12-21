<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

/** Execute only fixture CLI commands with bounded simultaneous output drains. */
function builtin_exporter_fixture_cli(array $command, bool $expect_failure = false, string $input = ''): string {
	$pipes   = [];
	$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	if (!is_resource($process)) {
		throw new RuntimeException('Cannot start fixture CLI.');
	}

	if (strlen($input) > 4096 || ($input !== '' && fwrite($pipes[0], $input) !== strlen($input))) {
		proc_terminate($process);

		throw new RuntimeException('Cannot send fixture script-server requests.');
	}
	fclose($pipes[0]);
	unset($pipes[0]);

	foreach ($pipes as $pipe) {
		stream_set_blocking($pipe, false);
	}
	$output   = ['', ''];
	$deadline = hrtime(true) / 1000000000 + 20;

	try {
		while (!feof($pipes[1]) || !feof($pipes[2])) {
			if (hrtime(true) / 1000000000 > $deadline) {
				proc_terminate($process);

				throw new RuntimeException('Fixture CLI timed out.');
			}
			$read   = array_values(array_filter($pipes, static fn ($pipe): bool => !feof($pipe)));
			$write  = null;
			$except = null;

			if ($read) {
				stream_select($read, $write, $except, 0, 100000);
			}

			foreach ([1, 2] as $number) {
				$chunk = stream_get_contents($pipes[$number]);

				if (!is_string($chunk)) {
					throw new RuntimeException('Cannot read fixture CLI.');
				}
				$output[$number - 1] .= $chunk;

				if (strlen($output[$number - 1]) > 1048576) {
					proc_terminate($process);

					throw new RuntimeException('Oversized fixture CLI output.');
				}
			}
		}
	} finally {
		foreach ($pipes as $pipe) {
			fclose($pipe);
		}
	}
	$exit = proc_close($process);

	if ($expect_failure) {
		if ($exit === 0) {
			throw new RuntimeException('Fixture CLI unexpectedly succeeded.');
		}

		return trim($output[0] . $output[1]);
	}

	if ($exit !== 0 || $output[1] !== '') {
		throw new RuntimeException('Fixture CLI failed: ' . $output[1]);
	}

	return trim($output[0]);
}

/** Exercise imported query associations, real discovery, RRD values and graph axes. */
function builtin_exporter_fixture_acceptance(int $host_id, string $endpoint): array {
	global $config;

	if (!preg_match('/^http:\/\/127[.]0[.]0[.]1:[0-9]+$/D', $endpoint)) {
		throw new RuntimeException('Disposable localhost exporter required.');
	}
	$root   = dirname(__DIR__, 2);
	$result = [];
	$keys   = [];
	$paths  = [];

	try {
		foreach (['nvidia' => ['NVIDIA DCGM Exporter GPUs', '/metrics', 'gpu'],
			'node_host'       => ['Node Exporter - Host Resources (Fractional Counters)', '/node', 'host'],
			'node_disk'       => ['Node Exporter - NVMe Namespace (Fractional Counters)', '/node', 'host'],
			'cadvisor'        => ['cAdvisor - Containers (Fractional Counters)', '/containers', 'host']] as $profile => [$query_name, $path, $family]) {
			$key        = 'path_' . $family . '_exporter_' . $host_id . '_' . $profile;
			$keys[$key] = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', [$key]);
			$configured = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/cli/configure_' . $family . '_exporter.php', '--host-id=' . $host_id,
				'--profile=' . $profile, '--url=' . $endpoint . $path, '--allow-http']);

			if (!str_contains($configured, 'configuration saved')) {
				throw new RuntimeException('Native exporter setup failed.');
			}
			$query = (int) db_fetch_cell_prepared('SELECT id FROM snmp_query WHERE name = ?', [$query_name]);

			if ($query < 1) {
				throw new RuntimeException('Exporter query is not shipped: ' . $query_name);
			}
			db_execute_prepared('REPLACE INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (?, ?, 2)', [$host_id, $query]);
			run_data_query($host_id, $query, false, true);
			$count                       = (int) db_fetch_cell_prepared("SELECT COUNT(DISTINCT snmp_index) FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'index'", [$host_id, $query]);
			$result['indices'][$profile] = $count;
			update_reindex_cache($host_id, $query);
			$assertion                   = db_fetch_row_prepared('SELECT action, assert_value FROM poller_reindex WHERE host_id = ? AND data_query_id = ?', [$host_id, $query]);
			$actual                      = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/scripts/ss_' . $family . '_exporter.php', (string) $host_id, $profile, 'num_indexes']);
			$result['reindex'][$profile] = (string) $count === $actual && (string) ($assertion['assert_value'] ?? '') === $actual && (int) ($assertion['action'] ?? -1) === POLLER_ACTION_SCRIPT_PHP;
		}

		// Exercise storage limits through the real setup CLI before any write.
		$gpu_key       = 'path_gpu_exporter_' . $host_id . '_nvidia';
		$working       = db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$gpu_key]);
		$assigned      = cacti_exporter_poller_id();

		try {
			db_execute_prepared('UPDATE host SET poller_id = ? WHERE id = ?', [$assigned + 1, $host_id]);
			$failure = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/cli/configure_gpu_exporter.php', '--host-id=' . $host_id,
				'--profile=nvidia', '--url=' . $endpoint . '/different', '--allow-http'], true);
			$result['configuration']['collector_assignment'] = str_contains($failure, 'assigned to another data collector') &&
				db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$gpu_key]) === $working;
		} finally {
			db_execute_prepared('UPDATE host SET poller_id = ? WHERE id = ?', [$assigned, $host_id]);
		}
		$oversized_url = 'https://x/' . str_repeat('"', 2038);
		$failure       = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/cli/configure_gpu_exporter.php', '--host-id=' . $host_id,
			'--profile=nvidia', '--url=' . $oversized_url], true);
		$result['configuration']['serialized_limit'] = str_contains($failure, 'Serialized exporter configuration exceeds') &&
			db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$gpu_key]) === $working;

		// A real database trigger changes readback bytes after UPSERT; rollback must retain the working endpoint.
		$trigger = 'exporter_fixture_' . bin2hex(random_bytes(8));

		try {
			if (!db_execute("CREATE TRIGGER `$trigger` BEFORE UPDATE ON settings FOR EACH ROW SET NEW.value = IF(NEW.name = '$gpu_key', CONCAT(NEW.value, 'x'), NEW.value)")) {
				throw new RuntimeException('Cannot install fixture readback failure trigger.');
			}
			$failure = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/cli/configure_gpu_exporter.php', '--host-id=' . $host_id,
				'--profile=nvidia', '--url=' . $endpoint . '/different', '--allow-http'], true);
			$result['configuration']['readback_rollback'] = str_contains($failure, 'configuration save failed') &&
				db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$gpu_key]) === $working;
		} finally {
			db_execute("DROP TRIGGER IF EXISTS `$trigger`");
		}

		$gpu_query = (int) db_fetch_cell("SELECT id FROM snmp_query WHERE name = 'NVIDIA DCGM Exporter GPUs'");

		foreach (['utilization' => ['GPU-00000000-0000-0000-0000-000000000001', true], 'pcie_replays' => ['GPU-00000000-0000-0000-0000-000000000002', true], 'fan' => ['GPU-00000000-0000-0000-0000-000000000002', true]] as $field => [$uuid, $expected]) {
			$index       = db_fetch_cell_prepared("SELECT snmp_index FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'uuid' AND field_value = ?", [$host_id, $gpu_query, $uuid]);
			$association = db_fetch_row_prepared('SELECT id, graph_template_id FROM snmp_query_graph WHERE snmp_query_id = ? AND name = ?', [$gpu_query, 'NVIDIA DCGM Exporter GPUs - ' . $field]);

			if (!$association || !is_string($index)) {
				throw new RuntimeException('GPU fixture graph missing.');
			}
			$eligible = test_data_sources((int) $association['graph_template_id'], $host_id, $gpu_query, $index);
			$before   = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ? AND snmp_query_graph_id = ?', [$host_id, $association['id']]);

			if (!$before) {
				create_save_graph($host_id, 'sg', $gpu_query, [(int) $association['id'] => [encode_data_query_index($index) => true]], ['sg' => [$gpu_query => []]]);
			}
			$after                                   = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ? AND snmp_query_graph_id = ?', [$host_id, $association['id']]);
			$result['gpu_graph_eligibility'][$field] = $eligible === $expected && ($expected ? $after > 0 : $after === $before);

			if ($field === 'fan') {
				$result['gpu_graph_eligibility']['manual_unknown_retained'] = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/scripts/ss_gpu_exporter.php', (string) $host_id, 'nvidia', 'get', 'fan', $index]) === 'U';
			}
		}

		$gpu_index  = (string) db_fetch_cell_prepared("SELECT snmp_index FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'uuid' ORDER BY field_value LIMIT 1", [$host_id, $gpu_query]);
		$host_query = (int) db_fetch_cell("SELECT id FROM snmp_query WHERE name = 'Node Exporter - Host Resources (Fractional Counters)'");
		$host_index = (string) db_fetch_cell_prepared("SELECT snmp_index FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'index'", [$host_id, $host_query]);
		$commands   = $root . '/scripts/ss_gpu_exporter.php ss_gpu_exporter ' . $host_id . ' nvidia get utilization ' . $gpu_index . "\n" .
			$root . '/scripts/ss_gpu_exporter.php ss_gpu_exporter ' . $host_id . ' nvidia get temperature ' . $gpu_index . "\n" .
			$root . '/scripts/ss_host_exporter.php ss_host_exporter ' . $host_id . ' node_host get cpu_count ' . $host_index . "\nquit\n";
		$resident                                         = builtin_exporter_fixture_cli([PHP_BINARY, $root . '/script_server.php', 'cmd'], false, $commands);
		$result['resident_script_server']['indexed_gets'] = preg_match('/^PHP Script Server has Started[^\n]*\n0\n39\n4(?:\n|$)/', $resident) === 1;

		$container_query = (int) db_fetch_cell("SELECT id FROM snmp_query WHERE name = 'cAdvisor - Containers (Fractional Counters)'");
		$container_graph = db_fetch_row_prepared('SELECT id FROM snmp_query_graph WHERE snmp_query_id = ? AND name = ?', [$container_query, 'cAdvisor - Containers - memory_working']);
		$old_index       = (string) db_fetch_cell_prepared("SELECT snmp_index FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'identity'", [$host_id, $container_query]);
		create_save_graph($host_id, 'sg', $container_query, [(int) $container_graph['id'] => [encode_data_query_index($old_index) => true]], ['sg' => [$container_query => []]]);
		$old_data = (int) db_fetch_cell_prepared('SELECT id FROM data_local WHERE host_id = ? AND snmp_query_id = ? AND snmp_index = ?', [$host_id, $container_query, $old_index]);
		builtin_exporter_fixture_cli([PHP_BINARY, $root . '/cli/configure_host_exporter.php', '--host-id=' . $host_id, '--profile=cadvisor', '--url=' . $endpoint . '/containers-restarted', '--allow-http']);
		// Resident snapshots intentionally retain a setting for at most five seconds.
		usleep(5100000);
		run_data_query($host_id, $container_query, false, true);
		$new_index                                                 = (string) db_fetch_cell_prepared("SELECT snmp_index FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'identity'", [$host_id, $container_query]);
		$new_identity                                              = (string) db_fetch_cell_prepared("SELECT field_value FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'identity'", [$host_id, $container_query]);
		$result['container_restart']['new_identity']               = $new_index !== $old_index && str_ends_with($new_identity, ':1700000001.000000');
		$old_source                                                = db_fetch_row_prepared('SELECT snmp_index, orphan FROM data_local WHERE id = ?', [$old_data]);
		$result['container_restart']['old_history_not_reassigned'] = $old_data > 0 && $old_source['snmp_index'] === $old_index && builtin_exporter_fixture_cli([PHP_BINARY, $root . '/scripts/ss_host_exporter.php', (string) $host_id, 'cadvisor', 'get', 'memory_working', $old_index]) === 'U';
		create_save_graph($host_id, 'sg', $container_query, [(int) $container_graph['id'] => [encode_data_query_index($new_index) => true]], ['sg' => [$container_query => []]]);
		$result['container_restart']['separate_graph'] = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id = ? AND snmp_query_id = ?', [$host_id, $container_query]) === 2;

		foreach (['Node Exporter - NVMe Namespace - read_latency (Fractional)' => ['read_time', 'read_ops', 2.00025],
			'Node Exporter - NVMe Namespace - write_latency (Fractional)'         => ['write_time', 'write_ops', 2.00025],
			'Node Exporter - Host Resources - cpu_utilization (Fractional)'       => ['cpu_idle', 'cpu_count', (1 - 300.25 / 300 / 4) * 100]] as $name => [$numerator, $denominator, $expected]) {
			$association = db_fetch_row_prepared('SELECT id, snmp_query_id, graph_template_id FROM snmp_query_graph WHERE name = ?', [$name]);

			if (!$association) {
				throw new RuntimeException('Paired-source graph not imported: ' . $name);
			}
			$query    = (int) $association['snmp_query_id'];
			$index    = db_fetch_cell_prepared("SELECT snmp_index FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ? AND field_name = 'index' ORDER BY snmp_index LIMIT 1", [$host_id, $query]);
			$graph_id = (int) db_fetch_cell_prepared('SELECT id FROM graph_local WHERE host_id = ? AND snmp_query_graph_id = ? AND snmp_index = ? ORDER BY id DESC LIMIT 1', [$host_id, $association['id'], $index]);

			if (!$graph_id) {
				create_save_graph($host_id, 'sg', $query, [(int) $association['id'] => [encode_data_query_index($index) => true]], ['sg' => [$query => []]]);
				$graph_id = (int) db_fetch_cell_prepared('SELECT id FROM graph_local WHERE host_id = ? AND snmp_query_graph_id = ? AND snmp_index = ? ORDER BY id DESC LIMIT 1', [$host_id, $association['id'], $index]);

				if (!$graph_id) {
					throw new RuntimeException('Paired-source UI graph creation failed.');
				}
			}
			$items = db_fetch_assoc_prepared('SELECT DISTINCT dl.id, sqgr.snmp_field_name FROM data_local AS dl INNER JOIN snmp_query_graph_rrd AS sqgr ON sqgr.data_template_id = dl.data_template_id WHERE dl.host_id = ? AND dl.snmp_query_id = ? AND dl.snmp_index = ? AND sqgr.snmp_query_graph_id = ?', [$host_id, $query, $index, $association['id']]);

			if (count($items) !== 2) {
				throw new RuntimeException('Paired graph must bind exactly two source data templates.');
			}
			$step = 300;
			$t    = intdiv(time(), $step) * $step - 10 * $step;

			foreach ($items as $item) {
				$id        = (int) $item['id'];
				$path      = get_data_source_path($id, true);
				$owned_rra = $config['rra_path'] ?? '';

				if (!is_string($owned_rra) || !str_contains($owned_rra, '/cacti-snmp-fixture-rra-') ||
					dirname($path) !== $owned_rra || !is_dir($owned_rra) || is_link($owned_rra) || is_link($path) ||
					(file_exists($path) && !isset($paths[$path]))) {
					throw new RuntimeException('Fixture RRD path must be unused or already owned inside the task directory.');
				}
				$paths[$path] = true;
				rrdtool_function_create($id, false);
				$actual_step  = (int) db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id = ?', [$id]);

				if ($actual_step !== $step) {
					throw new RuntimeException('Fixture expects native five-minute RRD profile.');
				}
				$is_numerator = $item['snmp_field_name'] === $numerator;

				if ($numerator === 'cpu_idle') {
					$values = $is_numerator ? ['250.125', '325.1875', '400.25', '475.3125', '0.375', '75.4375', 'U', 'U'] : ['4', '4', '4', '4', '4', '4', 'U', 'U'];
				} else {
					$values = $is_numerator ? ['1000.5', '3000.75', '5001', '5001', '1.5', '2001.75', 'U', 'U'] : ['1000000', '2000000', '3000000', '3000000', '1', '1000001', 'U', 'U'];
				}
				$updates = [];

				foreach ($values as $number => $value) {
					$updates[$t + $number * $step] = ['value' => $value];
				}
				rrdtool_function_update([$path => ['local_data_id' => $id, 'times' => $updates]]);
			}
			$options = ['graph_start' => $t, 'graph_end' => $t + 8 * $step];
			$meta    = [];
			$xport   = rrdtool_function_graph($graph_id, 0, $options + ['export_csv' => true], null, $meta, 1);
			$rows    = is_array($xport) ? ($xport['data'] ?? []) : [];
			$by_time = [];

			foreach ($rows as $number => $row) {
				$timestamp           = (int) ($xport['meta']['start'] ?? 0) + ((int) $number - 1) * (int) ($xport['meta']['step'] ?? $step);
				$by_time[$timestamp] = $row;
			}
			$value                   = $by_time[$t + 2 * $step]['col1'] ?? null;
			$reset                   = $by_time[$t + 4 * $step]['col1'] ?? null;
			$recovery                = $by_time[$t + 5 * $step]['col1'] ?? null;
			$result['values'][$name] = is_numeric($value) && abs((float) $value - $expected) < 0.000001 && !is_numeric($reset) && is_numeric($recovery) && abs((float) $recovery - $expected) < 0.000001;

			if (!$result['values'][$name]) {
				ob_start();
				rrdtool_function_graph($graph_id, 0, $options + ['print_source' => true], null, $meta, 1);
				$graph_error = html_entity_decode(strip_tags((string) ob_get_clean()));

				throw new RuntimeException('Paired graph values incorrect: ' . $name . ' ' . json_encode($xport) . ' ' . (string) $graph_error);
			}

			if ($numerator !== 'cpu_idle') {
				$result['zero_ops_unknown'][$name] = !is_numeric($by_time[$t + 3 * $step]['col1'] ?? null);
			}
			$graphv                       = rrdtool_function_graph($graph_id, 0, $options + ['graphv' => true, 'output_flag' => RRDTOOL_OUTPUT_STDOUT], null, $meta, 1);
			$result['axes'][$name]        = is_string($graphv) && preg_match('/^value_max = ([0-9.eE+-]+)/m', $graphv, $match) && (float) $match[1] < ($numerator === 'cpu_idle' ? 150 : 100);
			$result['render'][$name]      = is_string($graphv) && str_contains($graphv, 'image = BLOB_SIZE:');
			$result['helper_zero'][$name] = isset($by_time[$t + 2 * $step]['col2']) && is_numeric($by_time[$t + 2 * $step]['col2']) && (float) $by_time[$t + 2 * $step]['col2'] === 0.0;
		}
	} finally {
		foreach (array_keys($paths) as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}

		foreach ($keys as $key => $old) {
			if (is_array($old) && isset($old['value'])) {
				db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$key, $old['value']]);
			} else {
				db_execute_prepared('DELETE FROM settings WHERE name = ?', [$key]);
			}
		}
	}

	return $result;
}
