<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

// #7529. Run the startup decisions between data source repair and process leveling
// without starting a polling cycle. Keep the real database and settings helpers.
test('only the central poller computes and saves global counts', function (int $poller_id, int $cron_interval, int $max_step, int|string $profiles, int $queries) {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default, $database_total_queries, $affected_rows;

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
	$db->exec("INSERT INTO settings VALUES ('active_profiles', 7), ('total_snmp_ports', 9)");

	// The profile and next-step counts differ from each other and from the stored value.
	$db->exec('CREATE TABLE poller_item (snmp_port INTEGER, rrd_next_step INTEGER)');
	$db->exec('INSERT INTO poller_item VALUES (161, 0), (161, 60), (162, 120), (0, 180), (161, 60)');
	$db->exec('CREATE TABLE data_template_data (local_data_id INTEGER, data_source_profile_id INTEGER)');
	$db->exec('INSERT INTO data_template_data VALUES (0, 10), (1, 11), (2, 12), (3, 13), (4, 13)');

	$saved_db = [$database_sessions, $database_hostname, $database_port, $database_default];
	$saved    = [$config, $database_total_queries, $affected_rows];

	try {
		$database_hostname = 'unit_test_host';
		$database_port     = '0';
		$database_default  = 'poller_counts';

		$database_sessions["$database_hostname:$database_port:$database_default"] = $db;

		$config[OPTIONS_CLI]    = [];
		$database_total_queries = 0;
		$poller_interval        = 60;

		require cacti_fixture_source_region(
			dirname(__DIR__, 4) . '/poller.php',
			'~^if \(cacti_sizeof\(\$ds_needing_fixes\)\).*?^\}(.+?^\s*\$active_profiles = read_config_option\([^\n]+\);\s*^\})~ms',
			''
		);

		expect($active_profiles)->toBe($profiles)
			->and($database_total_queries)->toBe($queries)
			->and($db->query('SELECT name, value FROM settings ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR))->toBe([
				'active_profiles'  => (string) $profiles,
				'total_snmp_ports' => $poller_id === 1 ? '2' : '9',
			]);
	} finally {
		[$database_sessions, $database_hostname, $database_port, $database_default] = $saved_db;

		[$config, $database_total_queries, $affected_rows] = $saved;
	}
})->with([
	// The central poller writes both settings. A remote poller only reads active_profiles.
	'central counts live profiles'      => [1, 60, 60, 3, 4],
	'central counts next steps'         => [1, 300, 60, 4, 4],
	'central forces multiple profiles'  => [1, 60, 300, 2, 3],
	'remote reads the stored count'     => [2, 60, 60, '7', 1],
	'remote ignores its differing step' => [2, 300, 300, '7', 1],
]);

// #7530. Keep arithmetic off the indexed rrd_next_step column.
$source = file_get_contents(dirname(__DIR__, 4) . '/poller.php');

test('the process-leveling predicate is sargable (no arithmetic on the indexed column)', function () use ($source) {
	expect($source)->toContain("WHERE rrd_next_step <= \$poller_interval AND h.disabled = '' AND pi.poller_id = \$poller_id")
		->and($source)->not->toContain('rrd_next_step - $poller_interval <= 0');
});
