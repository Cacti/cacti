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

/*
 * Subprocess CLI E2E coverage for push_out_host() (#9058 / #9061).
 *
 * Spawns isolated PHP child processes backed by a persisted file-based SQLite
 * database and an isolated CACTI_PATH_LOG directory, verifying persisted
 * data_input_data and poller_item rows in separate read passes and checking
 * redacted PCACHE entries in the resulting cacti.log file.
 */

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

function push_out_host_cli_e2e_seed(string $db_path) : void {
	$pdo = new PDO('sqlite:' . $db_path);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$pdo->exec("INSERT INTO settings (name, value) VALUES
		('path_php_binary', '/usr/bin/php'),
		('log_verbosity', '3'),
		('log_destination', '1')");

	$pdo->exec('CREATE TABLE host (
		id INTEGER PRIMARY KEY, poller_id INTEGER, site_id INTEGER, host_template_id INTEGER,
		description TEXT, hostname TEXT, location TEXT, notes TEXT, external_id TEXT,
		snmp_options TEXT, snmp_community TEXT, snmp_version INTEGER, snmp_username TEXT,
		snmp_password TEXT, snmp_auth_protocol TEXT, snmp_priv_passphrase TEXT,
		snmp_priv_protocol TEXT, snmp_context TEXT, snmp_engine_id TEXT, snmp_port INTEGER,
		snmp_timeout INTEGER, snmp_retries INTEGER, disabled TEXT, deleted TEXT
	)');

	$pdo->exec('CREATE TABLE data_local (
		id INTEGER PRIMARY KEY, data_template_id INTEGER, host_id INTEGER,
		snmp_query_id INTEGER, snmp_index TEXT
	)');

	$pdo->exec('CREATE TABLE data_input (
		id INTEGER PRIMARY KEY, hash TEXT, name TEXT, input_string TEXT, type_id INTEGER
	)');

	$pdo->exec('CREATE TABLE data_input_fields (
		id INTEGER PRIMARY KEY, hash TEXT, data_input_id INTEGER, name TEXT,
		data_name TEXT, input_output TEXT, update_rra TEXT, sequence INTEGER,
		type_code TEXT, regexp_match TEXT, allow_nulls TEXT
	)');

	$pdo->exec('CREATE TABLE data_template_data (
		id INTEGER PRIMARY KEY, local_data_template_data_id INTEGER, local_data_id INTEGER,
		data_template_id INTEGER, data_input_id INTEGER, name TEXT, data_source_path TEXT,
		active TEXT, rrd_step INTEGER
	)');

	$pdo->exec('CREATE TABLE data_template_rrd (
		id INTEGER PRIMARY KEY, local_data_template_rrd_id INTEGER, local_data_id INTEGER,
		data_template_id INTEGER, data_source_name TEXT
	)');

	$pdo->exec('CREATE TABLE data_input_data (
		data_input_field_id INTEGER NOT NULL,
		data_template_data_id INTEGER NOT NULL,
		data_template_id INTEGER DEFAULT 0,
		local_data_id INTEGER DEFAULT 0,
		host_id INTEGER DEFAULT 0,
		t_value TEXT DEFAULT NULL,
		value TEXT,
		PRIMARY KEY (data_input_field_id, data_template_data_id)
	)');

	$pdo->exec('CREATE TABLE poller_item (
		local_data_id INTEGER NOT NULL, poller_id INTEGER, host_id INTEGER, action INTEGER,
		present INTEGER DEFAULT 1, hostname TEXT, snmp_community TEXT, snmp_version TEXT,
		snmp_username TEXT, snmp_password TEXT, snmp_auth_protocol TEXT, snmp_priv_passphrase TEXT,
		snmp_priv_protocol TEXT, snmp_context TEXT, snmp_engine_id TEXT, snmp_port TEXT,
		snmp_timeout TEXT, snmp_retries TEXT, rrd_name TEXT NOT NULL, rrd_path TEXT,
		rrd_num INTEGER, rrd_step INTEGER, rrd_next_step INTEGER, arg1 TEXT, arg2 TEXT, arg3 TEXT,
		PRIMARY KEY (local_data_id, rrd_name)
	)');

	$pdo->exec("INSERT INTO host (
		id, poller_id, site_id, host_template_id, description, hostname,
		snmp_community, snmp_version, snmp_port, snmp_timeout, snmp_retries, disabled, deleted
	) VALUES (
		101, 1, 0, 0, 'Core Router', '10.9.8.7',
		'InitialSecretComm123', 2, 161, 500, 3, '', ''
	)");

	$pdo->exec("INSERT INTO data_input VALUES
		(10, 'h10', 'Unix - Ping Host', 'perl <path_cacti>/scripts/ping.pl <ip>', 1),
		(11, 'h11', 'Device Probe', 'perl <path_cacti>/scripts/probe.pl <ip> <comm> <fixed> <hid>', 1)");

	$pdo->exec("INSERT INTO data_input_fields VALUES
		(29, 'f29', 10, 'IP Address', 'ip', 'in', '', 1, 'hostname', '', ''),
		(30, 'f30', 10, 'Milliseconds', 'out_ms', 'out', 'on', 0, '', '', ''),
		(31, 'f31', 11, 'Host IP', 'ip', 'in', '', 1, 'hostname', '', ''),
		(32, 'f32', 11, 'SNMP Community', 'comm', 'in', '', 2, 'snmp_community', '', ''),
		(33, 'f33', 11, 'Fixed Override IP', 'fixed', 'in', '', 3, 'hostname', '', ''),
		(34, 'f34', 11, 'Device ID', 'hid', 'in', '', 4, 'HOST_ID', '', ''),
		(35, 'f35', 11, 'Probe Output', 'out_val', 'out', 'on', 0, '', '', '')");

	$pdo->exec("INSERT INTO data_local VALUES
		(501, 7, 101, 0, ''),
		(502, 8, 101, 0, '')");

	$pdo->exec("INSERT INTO data_template_data VALUES
		(70, 0, 0, 7, 10, 'Unix - Ping Host', '', 'on', 300),
		(71, 70, 501, 7, 10, 'Core Router - Ping Host', '<path_rra>/501.rrd', 'on', 300),
		(80, 0, 0, 8, 11, 'Device Probe', '', 'on', 300),
		(81, 80, 502, 8, 11, 'Core Router - Device Probe', '<path_rra>/502.rrd', 'on', 300)");

	$pdo->exec("INSERT INTO data_template_rrd VALUES
		(91, 90, 501, 7, 'ping'),
		(92, 90, 502, 8, 'probe')");

	// Field 29 (Unix - Ping Host): t_value='on' with empty template value.
	// Field 31 (unchecked template field): deliberately omitted from template rows.
	// Field 32 (snmp_community): standard templated host field.
	// Field 33 (filled override): t_value='on' with non-empty template value.
	// Field 34 (HOST_ID): mixed/uppercase host_id mapping regardless of override.
	$pdo->exec("INSERT INTO data_input_data VALUES
		(29, 70, 7, 0, 0, 'on', ''),
		(32, 80, 8, 0, 0, '', ''),
		(33, 80, 8, 0, 0, 'on', '192.0.2.10'),
		(34, 80, 8, 0, 0, 'on', '999'),
		(33, 81, 8, 502, 101, '', '192.0.2.10')");

	$pdo = null;
}

function push_out_host_cli_e2e_read_state(string $db_path) : array {
	$pdo = new PDO('sqlite:' . $db_path);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$input_rows = [];

	foreach ($pdo->query('SELECT data_template_data_id, data_input_field_id, value FROM data_input_data WHERE local_data_id > 0 ORDER BY data_template_data_id, data_input_field_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$input_rows[(int) $row['data_template_data_id']][(int) $row['data_input_field_id']] = $row['value'];
	}

	$poller_rows = [];

	foreach ($pdo->query('SELECT local_data_id, hostname, snmp_community, arg1 FROM poller_item ORDER BY local_data_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$poller_rows[(int) $row['local_data_id']] = $row;
	}

	$pdo = null;

	return [
		'data_input_data' => $input_rows,
		'poller_item'     => $poller_rows,
	];
}

function push_out_host_cli_e2e_cleanup(string $dir) : void {
	if (!is_dir($dir)) {
		return;
	}

	$items = scandir($dir);

	if ($items === false) {
		return;
	}

	foreach ($items as $item) {
		if ($item === '.' || $item === '..') {
			continue;
		}

		$path = $dir . '/' . $item;

		if (is_dir($path)) {
			push_out_host_cli_e2e_cleanup($path);
		} else {
			@unlink($path);
		}
	}

	@rmdir($dir);
}

test('push_out_host persists template field resolution across isolated CLI subprocesses and redacts rotated secrets in cacti.log', function () {
	$work_dir = sys_get_temp_dir() . '/cacti-push-out-host-cli-e2e-' . bin2hex(random_bytes(8));
	$log_dir  = $work_dir . '/log';
	$db_path  = $work_dir . '/cacti.sqlite';
	$fixture  = dirname(__DIR__) . '/fixtures/integration/push_out_host_cli_e2e.php';

	mkdir($log_dir, 0700, true);

	try {
		push_out_host_cli_e2e_seed($db_path);

		// Step 1: initial push in an isolated PHP child process.
		$step1 = cacti_test_isolated_probe($fixture, [$db_path, $log_dir, '101']);

		expect($step1['ok'])->toBeTrue()
			->and($step1['pid'])->not->toBe(getmypid())
			->and($step1['log_file'])->toBe($log_dir . '/cacti.log');

		// Separate verification pass against the persisted SQLite file.
		$state1 = push_out_host_cli_e2e_read_state($db_path);

		expect($state1['data_input_data'][71][29])->toBe('10.9.8.7')
			->and($state1['data_input_data'][81][31])->toBe('10.9.8.7')
			->and($state1['data_input_data'][81][32])->toBe('InitialSecretComm123')
			->and($state1['data_input_data'][81][33])->toBe('192.0.2.10')
			->and($state1['data_input_data'][81][34])->toBe('101')
			->and($state1['poller_item'][501]['arg1'])->toContain("ping.pl '10.9.8.7'")
			->and($state1['poller_item'][502]['arg1'])->toContain("probe.pl '10.9.8.7' 'InitialSecretComm123' '192.0.2.10' '101'");

		// Step 2: rotate device IP and SNMP community in the persisted SQLite DB.
		$pdo = new PDO('sqlite:' . $db_path);
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$stmt = $pdo->prepare('UPDATE host SET hostname = ?, snmp_community = ? WHERE id = ?');
		$stmt->execute(['10.9.8.99', 'RotatedSecretComm456', 101]);
		$stmt = null;
		$pdo  = null;

		$step2 = cacti_test_isolated_probe($fixture, [$db_path, $log_dir, '101']);

		expect($step2['ok'])->toBeTrue()
			->and($step2['pid'])->not->toBe(getmypid())
			->and($step2['pid'])->not->toBe($step1['pid']);

		// Separate verification pass after rotation.
		$state2 = push_out_host_cli_e2e_read_state($db_path);

		expect($state2['data_input_data'][71][29])->toBe('10.9.8.99')
			->and($state2['data_input_data'][81][31])->toBe('10.9.8.99')
			->and($state2['data_input_data'][81][32])->toBe('RotatedSecretComm456')
			->and($state2['data_input_data'][81][33])->toBe('192.0.2.10')
			->and($state2['data_input_data'][81][34])->toBe('101')
			->and($state2['poller_item'][501]['arg1'])->toContain("ping.pl '10.9.8.99'")
			->and($state2['poller_item'][501]['arg1'])->not->toContain('10.9.8.7')
			->and($state2['poller_item'][502]['arg1'])->toContain("probe.pl '10.9.8.99' 'RotatedSecretComm456' '192.0.2.10' '101'")
			->and($state2['poller_item'][502]['arg1'])->not->toContain('10.9.8.7');

		// Verify real cacti.log entries and redaction of sensitive SNMP credentials.
		$log_path = $log_dir . '/cacti.log';

		expect(is_file($log_path))->toBeTrue();

		$log_contents = (string) file_get_contents($log_path);

		expect($log_contents)->toContain('PCACHE WARNING: Poller Cache updated Device[101], Field[hostname], Old[10.9.8.7], New[10.9.8.99]')
			->and($log_contents)->toContain('PCACHE WARNING: Poller Cache updated Device[101], Field[snmp_community], Old[[REDACTED]], New[[REDACTED]]')
			->and($log_contents)->not->toContain('InitialSecretComm123')
			->and($log_contents)->not->toContain('RotatedSecretComm456');
	} finally {
		push_out_host_cli_e2e_cleanup($work_dir);
	}
});
