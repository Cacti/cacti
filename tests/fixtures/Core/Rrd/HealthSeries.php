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

use Cacti\Clock\Clock;
use Cacti\Clock\MockClock;

require_once __DIR__ . '/ReadSeries.php';
require_once CACTI_PATH_LIBRARY . '/CactiRRDHealth.php';

/** Two 60-second GAUGE series and their independent Cacti definition. */
function cacti_rrd_health_fixture(callable $test): void {
	global $config, $data_source_types, $consolidation_functions;

	if (!is_executable('/usr/bin/rrdtool')) {
		if (function_exists('test')) {
			test()->markTestSkipped('The native diagnostics fixture requires RRDtool.');
		}

		throw new RuntimeException('Install RRDtool to run this fixture.');
	}

	$saved = [Clock::get(), $data_source_types, $consolidation_functions];

	try {
		$data_source_types       = [1 => 'GAUGE', 2 => 'COUNTER'];
		$consolidation_functions = [1 => 'AVERAGE'];
		$clock                   = new MockClock('@1704067440');
		Clock::set($clock);

		$database = getenv('CACTI_RRD_TEST_HOST') ? new PDO('mysql:dbname=rrd_read;host=' . getenv('CACTI_RRD_TEST_HOST'), 'rrd', getenv('MYSQL_PASSWORD')) : null;

		if ($database) {
			$database->exec("SET SESSION sql_mode = ''");
		}

		cacti_rrd_read_fixture(function ($id, $path, $db) use ($test, $clock, $database) {
			global $config;
			$config[OPTIONS_CLI]['poller_interval']                = 60;
			$config[OPTIONS_CLI]['boost_rrd_update_system_enable'] = '';

			if (!$database) {
				foreach (['data_local'  => ['data_template_id', 'snmp_query_id', 'snmp_index'],
					'data_template_data'   => ['local_data_template_data_id', 'rrd_step'],
					'data_template_rrd'    => ['data_source_name', 'data_source_type_id', 'rrd_heartbeat', 'rrd_maximum', 'rrd_minimum'],
					'data_source_profiles' => ['x_files_factor', 'heartbeat']] as $table => $columns) {
					foreach ($columns as $column) {
						$db->exec("ALTER TABLE $table ADD COLUMN $column TEXT DEFAULT '0'");
					}
				}

				$db->exec('CREATE TABLE data_source_profiles_cf (data_source_profile_id INTEGER, consolidation_function_id INTEGER)');
				$db->exec('CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT, field_name TEXT, field_value TEXT)');
				$db->exec('CREATE TABLE poller_output_boost (local_data_id INTEGER, output TEXT)');
			}

			$db->exec('UPDATE data_source_profiles SET x_files_factor = 0.5, heartbeat = 60 WHERE id = 1');
			$db->exec('DELETE FROM data_source_profiles_rra WHERE data_source_profile_id = 1');
			$db->exec('DELETE FROM data_source_profiles_cf WHERE data_source_profile_id = 1');
			$db->exec('INSERT INTO data_source_profiles_cf (data_source_profile_id, consolidation_function_id) VALUES (1, 1)');
			$db->exec('INSERT INTO data_source_profiles_rra (data_source_profile_id, steps, `rows`, timespan) VALUES (1, 1, 60, 3600)');
			$db->prepare('UPDATE data_template_data SET rrd_step = 60 WHERE local_data_id = ?')->execute([$id]);
			$db->prepare('DELETE FROM data_template_rrd WHERE local_data_id = ?')->execute([$id]);
			$db->prepare("INSERT INTO data_template_rrd (local_data_id, data_source_name, data_source_type_id, rrd_heartbeat, rrd_minimum, rrd_maximum)
				VALUES (?, 'in', 1, 60, '0', 'U'), (?, 'out', 1, 60, '0', 'U')")->execute([$id, $id]);

			$created = rrdtool_execute(['create', $path, '--start', '1704067200', '--step', '60',
				'DS:in:GAUGE:60:0:U', 'DS:out:GAUGE:60:0:U', 'RRA:AVERAGE:0.5:1:60'], false, RRDTOOL_OUTPUT_BOOLEAN);
			$updated = rrdtool_execute(['update', $path, '1704067260:5:U', '1704067320:7:U',
				'1704067380:U:U', '1704067440:0:U'], false, RRDTOOL_OUTPUT_BOOLEAN);

			if (!$created || !$updated) {
				throw new RuntimeException('Could not seed the test archive.');
			}

			$test($id, $path, $db, $clock);
		}, $database);
	} finally {
		[$clock, $data_source_types, $consolidation_functions] = $saved;
		Clock::set($clock);
	}
}
