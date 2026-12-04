<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real push_out_host() against the configured database for a data
 * source whose data template has no data_input_data row for a host field, as
 * happens when an unchecked per-data source value is omitted on save, and
 * prints the value the device pushed into that field.
 *
 *   php PushOutHostTemplateField.php
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$_SERVER['argv'][] = '--quiet';

require_once dirname(__DIR__, 3) . '/include/cli_check.php';
require_once dirname(__DIR__, 3) . '/lib/utility.php';

// Fixed high ids keep the rows apart from real data; everything is removed again.
const FIXTURE_ID = 90901;

function push_out_host_fixture_cleanup() : void {
	db_execute('DELETE FROM data_input_data WHERE data_input_field_id = ' . FIXTURE_ID);
	db_execute('DELETE FROM data_template_data WHERE id IN (' . FIXTURE_ID . ', ' . (FIXTURE_ID + 1) . ')');
	db_execute('DELETE FROM poller_item WHERE local_data_id = ' . FIXTURE_ID);
	db_execute('DELETE FROM data_local WHERE id = ' . FIXTURE_ID);
	db_execute('DELETE FROM data_template WHERE id = ' . FIXTURE_ID);
	db_execute('DELETE FROM data_input_fields WHERE id = ' . FIXTURE_ID);
	db_execute('DELETE FROM data_input WHERE id = ' . FIXTURE_ID);
	db_execute('DELETE FROM host WHERE id = ' . FIXTURE_ID);
}

push_out_host_fixture_cleanup();

try {
	db_execute_prepared('INSERT INTO host (id, description, hostname, snmp_community) VALUES (?, ?, ?, ?)', [FIXTURE_ID, 'push out host fixture', '192.0.2.77', 'public']);
	db_execute_prepared("INSERT INTO data_input (id, hash, name, input_string, type_id) VALUES (?, 'fixture0000000000000000000000001', 'push out host fixture', 'ping.pl <ip>', 1)", [FIXTURE_ID]);
	db_execute_prepared("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, update_rra, sequence, type_code, regexp_match, allow_nulls) VALUES (?, 'fixture0000000000000000000000002', ?, 'IP', 'ip', 'in', '', 1, 'hostname', '', '')", [FIXTURE_ID, FIXTURE_ID]);
	db_execute_prepared("INSERT INTO data_template (id, hash, name) VALUES (?, 'fixture0000000000000000000000003', 'push out host fixture')", [FIXTURE_ID]);
	db_execute_prepared("INSERT INTO data_template_data (id, local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, active) VALUES (?, 0, 0, ?, ?, 'template', 'on')", [FIXTURE_ID, FIXTURE_ID, FIXTURE_ID]);
	db_execute_prepared('INSERT INTO data_local (id, data_template_id, host_id) VALUES (?, ?, ?)', [FIXTURE_ID, FIXTURE_ID, FIXTURE_ID]);
	db_execute_prepared("INSERT INTO data_template_data (id, local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, active) VALUES (?, ?, ?, ?, ?, 'data source', 'on')", [FIXTURE_ID + 1, FIXTURE_ID, FIXTURE_ID, FIXTURE_ID, FIXTURE_ID]);

	push_out_host(FIXTURE_ID);

	$value = db_fetch_cell_prepared('SELECT value FROM data_input_data WHERE data_input_field_id = ? AND data_template_data_id = ?', [FIXTURE_ID, FIXTURE_ID + 1]);
} finally {
	push_out_host_fixture_cleanup();
}

print json_encode(['value' => $value]);
