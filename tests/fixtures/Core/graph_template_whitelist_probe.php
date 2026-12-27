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
 * Child process for the whitelist and always-checked field tests. The
 * whitelist path is a constant and both functions keep a static cache, so each
 * scenario needs a process of its own.
 *
 * argv[1] scenario name, argv[2] whitelist file path, or "-" to leave the
 * constant undefined.
 */

require_once __DIR__ . '/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 3) . '/lib/template.php';

$scenario = $argv[1];

if (($argv[2] ?? '-') !== '-') {
	define('CACTI_WHITELIST', $argv[2]);
}

$conn = new TemplateExchangePDO();
template_exchange_wire($conn);

$conn->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, data_template_id INTEGER)');
$conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, data_template_id INTEGER, data_input_id INTEGER)');
$conn->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, graph_template_id INTEGER, local_graph_id INTEGER DEFAULT 0, task_item_id INTEGER)');
$conn->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, hash TEXT, input_string TEXT)');
$conn->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, hash TEXT, type_code TEXT)');

$conn->exec("INSERT INTO data_input (id, hash, input_string) VALUES (1, 'aaaa', 'script.sh <host>'), (2, 'bbbb', 'other.sh')");
$conn->exec('INSERT INTO data_template_rrd (id, data_template_id) VALUES (10, 5), (11, 6)');
$conn->exec('INSERT INTO data_template_data (id, data_template_id, data_input_id) VALUES (1, 5, 1), (2, 6, 2)');
$conn->exec('INSERT INTO graph_templates_item (id, graph_template_id, task_item_id) VALUES (1, 4, 10), (2, 9, 11)');

$result = [];

switch ($scenario) {
	case 'whitelist':
		$result = [
			'tpl_match'    => graph_template_whitelist_check(4),
			'tpl_mismatch' => graph_template_whitelist_check(9),
			'verify_ok'    => verify_data_input_whitelist('aaaa', 'script.sh <host>'),
			'verify_bad'   => verify_data_input_whitelist('aaaa', 'script.sh <host>; id'),
			'verify_new'   => verify_data_input_whitelist('cccc', 'anything'),
		];

		break;
	case 'always_checked':
		$conn->exec("INSERT INTO data_input_fields (id, hash, type_code) VALUES
			(1, '6027a919c7c7731fbe095b6f53ab127b', ''),
			(2, 'ffffffffffffffffffffffffffffffff', 'index_value'),
			(3, 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 'output_type'),
			(4, 'dddddddddddddddddddddddddddddddd', 'hostname'),
			(5, 'cccccccccccccccccccccccccccccccc', '')");

		$ids = data_input_field_always_checked(0, true);

		$result = [
			'ids'      => array_values($ids),
			'by_hash'  => data_input_field_always_checked(1),
			'by_code'  => data_input_field_always_checked(2),
			'output'   => data_input_field_always_checked(3),
			'ordinary' => data_input_field_always_checked(4),
			'plain'    => data_input_field_always_checked(5),
			'unknown'  => data_input_field_always_checked(404),
		];

		break;
}

print json_encode($result);
