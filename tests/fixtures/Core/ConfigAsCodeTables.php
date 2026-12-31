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

// The sqlite tables and rows shared by ConfigAsCodeTest.php and ConfigAsCodeBootstrap.php.

/**
 * Creates the tables get_item_xml() and import_xml_data() use for CDEFs and
 * data input methods.
 * Run after template_exchange_wire(), which loads the form arrays.
 */
function config_as_code_test_seed(PDO $conn) : void {
	global $fields_cdef_edit, $fields_data_query_edit, $fields_data_query_item_edit;
	global $fields_grprint_presets_edit, $fields_host_template_edit, $fields_profile_edit;
	global $fields_data_input_edit, $fields_data_input_field_edit, $fields_data_input_field_edit_1;

	// every table that import_xml_data() unions into its hash cache
	foreach (['graph_templates', 'graph_templates_item', 'graph_template_input', 'data_template',
		'data_template_rrd', 'snmp_query_graph_sv',
		'snmp_query_graph_rrd_sv', 'vdef', 'vdef_items'] as $table) {
		$conn->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)");
	}

	$conn->exec('CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY, data_source_profile_id INTEGER, name TEXT, steps INTEGER)');
	$conn->exec('CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, hash TEXT, cdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)');

	template_exchange_table($conn, 'cdef', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_cdef_edit);
	template_exchange_table($conn, 'data_input', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_data_input_edit);
	template_exchange_table($conn, 'data_input_fields', ['id INTEGER PRIMARY KEY', 'hash TEXT', 'data_input_id INTEGER', 'name TEXT', 'sequence INTEGER NOT NULL DEFAULT 0'],
		$fields_data_input_field_edit + $fields_data_input_field_edit_1);
	template_exchange_table($conn, 'snmp_query', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_data_query_edit);
	template_exchange_table($conn, 'snmp_query_graph', ['id INTEGER PRIMARY KEY', 'hash TEXT', 'snmp_query_id INTEGER'], $fields_data_query_item_edit);
	template_exchange_table($conn, 'graph_templates_gprint', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_grprint_presets_edit);
	template_exchange_table($conn, 'host_template', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_host_template_edit);
	template_exchange_table($conn, 'data_source_profiles', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_profile_edit);
}

/**
 * A script data input method with two inputs and one output.  The import
 * renumbers the inputs from their order in input_string.
 */
function config_as_code_test_data_input(PDO $conn) : void {
	$conn->exec("INSERT INTO data_input (id, hash, name, type_id, input_string)
		VALUES (5, '77777777777777777777777777777777', 'Ping & Loss', 1, '<path_cacti>/scripts/ping.php <host> <count>')");
	$conn->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, update_rra, sequence, type_code, regexp_match, allow_nulls) VALUES
		(51, '66666666666666666666666666666666', 5, 'Hostname', 'host', 'in', '', 1, 'hostname', '', ''),
		(52, '55555555555555555555555555555555', 5, 'Count', 'count', 'in', '', 2, '', '^[0-9]+$', 'on'),
		(53, '44444444444444444444444444444444', 5, 'Loss', 'loss', 'out', 'on', 0, '', '', '')");
}

/**
 * @return array<int,array<string,mixed>> The data input method rows without their ids
 */
function config_as_code_test_dump_data_input(PDO $conn) : array {
	return $conn->query('SELECT d.hash, d.name, d.type_id, d.input_string, f.hash AS field_hash, f.name AS field_name,
			f.data_name, f.input_output, f.update_rra, f.sequence, f.type_code, f.regexp_match, f.allow_nulls
		FROM data_input d
		JOIN data_input_fields f ON f.data_input_id = d.id
		ORDER BY d.hash, f.hash')->fetchAll(PDO::FETCH_ASSOC);
}
