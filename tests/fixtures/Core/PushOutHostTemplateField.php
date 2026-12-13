<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real push_out_host() against a disposable MariaDB database holding
 * the tables it reads, for a data source whose data template has no
 * data_input_data row for a host field, as happens when an unchecked
 * per-data source value is omitted on save. Prints the value the device
 * pushed into that field.
 *
 * PROCESS_DB_HOST, PROCESS_DB_PORT, PROCESS_DB_USER and PROCESS_DB_PASSWORD
 * select a server where the account may create a database. Without
 * PROCESS_DB_HOST the probe reports that it was skipped.
 *
 *   php PushOutHostTemplateField.php
 */

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';

if ((getenv('PROCESS_DB_HOST') ?: '') === '') {
	print json_encode(['skipped' => true]);

	exit(0);
}

require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

define('VALID_HOST_FIELDS', '(hostname|host_id|location|snmp_community|snmp_username|snmp_password|snmp_auth_protocol|snmp_priv_passphrase|snmp_priv_protocol|snmp_context|snmp_engine_id|snmp_version|snmp_port|snmp_timeout|external_id)');

function cacti_log($message, $output = false, $facility = 'SYSTEM', $level = 2) {
	$GLOBALS['logged'][] = $message;
}
function read_config_option($name, $force = false) {
	return '';
}
function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	throw new RuntimeException('Unexpected SQL failure: ' . implode(' | ', $GLOBALS['logged'] ?? []));
}
function update_poller_cache($data) {
	return [];
}
function api_data_source_cache_crc_update($poller_id, $variable = 'poller_replicate_data_source_cache_crc') {
}
function poller_update_poller_cache_from_buffer($local_data_ids, $poller_items, $poller_id) {
}

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey', 'cacti_has_control_chars', 'cacti_is_sensitive_key', 'cacti_redact_value'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}
cacti_fixture_source_function($root . '/lib/utility.php', 'push_out_host_field_column', '');
cacti_fixture_source_function($root . '/lib/utility.php', 'push_out_host', '');

// push_out_host() loads the data source API before it starts; this probe needs none of it.
$library = sys_get_temp_dir() . '/cacti-pushout-probe-' . bin2hex(random_bytes(4));
mkdir($library);
file_put_contents($library . '/api_data_source.php', "<?php\n");

$config             = ['is_web' => false, 'library_path' => $library];
$database_hostname  = getenv('PROCESS_DB_HOST');
$database_port      = getenv('PROCESS_DB_PORT') ?: '3306';
$database_default   = 'cacti_pushout_' . bin2hex(random_bytes(8));
$database_total_queries = 0;
$pdo = new PDO("mysql:host=$database_hostname;port=$database_port;charset=utf8mb4", getenv('PROCESS_DB_USER') ?: 'root', getenv('PROCESS_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pdo->exec("CREATE DATABASE `$database_default`"); // NOSONAR: the name is generated above from random_bytes(), not input
$pdo->exec("USE `$database_default`"); // NOSONAR: the name is generated above from random_bytes(), not input
$database_sessions = ["$database_hostname:$database_port:$database_default" => $pdo];

try {
	// The tables as the installer creates them.
	$schema = file_get_contents($root . '/cacti.sql');

	foreach (['host', 'data_input', 'data_input_fields', 'data_input_data', 'data_template', 'data_template_data', 'data_local', 'poller_item'] as $table) {
		if (preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\)[^;]*;/ms', $schema, $match) !== 1) {
			throw new RuntimeException("Cannot find the $table table in cacti.sql");
		}
		$pdo->exec($match[0]);
	}

	$pdo->exec("INSERT INTO host (id, description, hostname, snmp_community) VALUES (1, 'probe', '192.0.2.77', 'public')");
	$pdo->exec("INSERT INTO data_input (id, hash, name, input_string, type_id) VALUES (1, 'probe000000000000000000000000001', 'probe', 'ping.pl <ip>', 1)");
	$pdo->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, update_rra, sequence, type_code, regexp_match, allow_nulls) VALUES (1, 'probe000000000000000000000000002', 1, 'IP', 'ip', 'in', '', 1, 'hostname', '', '')");
	$pdo->exec("INSERT INTO data_template (id, hash, name) VALUES (1, 'probe000000000000000000000000003', 'probe')");
	$pdo->exec("INSERT INTO data_template_data (id, local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, active) VALUES (1, 0, 0, 1, 1, 'template', 'on')");
	$pdo->exec('INSERT INTO data_local (id, data_template_id, host_id) VALUES (1, 1, 1)');
	$pdo->exec("INSERT INTO data_template_data (id, local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, active) VALUES (2, 1, 1, 1, 1, 'data source', 'on')");

	// The template carries no data_input_data row for the <ip> field.
	push_out_host(1);

	$value = $pdo->query('SELECT value FROM data_input_data WHERE data_input_field_id = 1 AND data_template_data_id = 2')->fetchColumn();

	$warnings = function () {
		return array_values(array_filter($GLOBALS['logged'] ?? [], function ($line) {
			return str_contains($line, 'Poller Cache updated');
		}));
	};

	// A field the template copied in empty is being filled in, not changed.
	$pdo->exec("UPDATE data_input_data SET value = '' WHERE data_input_field_id = 1 AND data_template_data_id = 2");
	$GLOBALS['logged'] = [];
	push_out_host(1);
	$filled = $warnings();

	$pdo->exec("UPDATE host SET hostname = '192.0.2.78' WHERE id = 1");
	$GLOBALS['logged'] = [];
	push_out_host(1);
	$changed = $warnings();
} finally {
	$pdo->exec("DROP DATABASE `$database_default`"); // NOSONAR: the name is generated above from random_bytes(), not input
	unlink($library . '/api_data_source.php');
	rmdir($library);
}

print json_encode(['value' => $value, 'filled' => $filled, 'changed' => $changed]);
