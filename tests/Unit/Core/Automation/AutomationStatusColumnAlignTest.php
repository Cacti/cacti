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
 * Renders the Automation Matching Graphs, Matching Objects and Matching Items
 * tables against an in-memory database and checks that the Device Status
 * header and cells are centered, as the Matching Devices table already is.
 */

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once CACTI_PATH_INCLUDE . '/global.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_LIBRARY . '/data_query.php';
require_once CACTI_PATH_LIBRARY . '/api_automation.php';

/**
 * FakeMySQLPDO that also answers the SHOW GLOBAL VARIABLES the sort header
 * reads to pick natural sorting.
 */
final class AutomationStatusAlignPDO extends FakeMySQLPDO {
	private const VARIABLES = "SELECT 'version' AS Variable_name, '11.4.0-MariaDB' AS Value";

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		return parent::prepare($this->variables($query), $options);
	}

	public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
		return parent::query($this->variables($statement), $fetchMode, ...$fetchModeArgs);
	}

	private function variables(string $sql) : string {
		return preg_match('/^\s*SHOW\s+GLOBAL\s+VARIABLES\s*$/i', $sql) ? self::VARIABLES : $sql;
	}
}

/**
 * Publishes the arrays global_arrays.php and global_settings.php define. Pest
 * loads test files inside a function, so the copies global.php made never
 * became globals.
 */
function automation_status_align_globals() : void {
	if (isset($GLOBALS['automation_op_array'], $GLOBALS['item_rows'], $GLOBALS['settings_user'])) {
		return;
	}

	// global_settings.php binds most of these names to the globals, so global_arrays.php then fills them in place
	require CACTI_PATH_INCLUDE . '/global_settings.php';
	require CACTI_PATH_INCLUDE . '/global_arrays.php';

	foreach (get_defined_vars() as $name => $value) {
		if (!isset($GLOBALS[$name])) {
			$GLOBALS[$name] = $value;
		}
	}
}

/**
 * Renders $body with the default database session on an in-memory database
 * holding one up device that a hostname match rule selects, and returns the
 * printed HTML.
 *
 * @param callable $body Prints the table under test.
 *
 * @return string The HTML the table printed.
 */
function automation_status_align_render(callable $body) : string {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$session = "$database_hostname:$database_port:$database_default";
	$prior   = $database_sessions[$session] ?? null;
	$request = $_REQUEST;
	$conn    = new AutomationStatusAlignPDO();

	// read_config_option() can not reach this database, so pass the page size rather than read num_rows_table
	$_REQUEST['rows'] = '30';

	$schema = [
		'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
		'CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)',
		'CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, disabled TEXT, status INTEGER, site_id INTEGER, host_template_id INTEGER, location TEXT, deleted TEXT)',
		'CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT, disabled TEXT)',
		'CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)',
		'CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER, snmp_query_id INTEGER, snmp_query_graph_id INTEGER, snmp_index TEXT)',
		'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)',
		'CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_template_id INTEGER, title_cache TEXT, height INTEGER, width INTEGER)',
		'CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER, task_item_id INTEGER)',
		'CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER)',
		'CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER)',
		'CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER)',
		'CREATE TABLE data_input_data (data_template_data_id INTEGER, data_input_field_id INTEGER)',
		'CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, type_code TEXT)',
		'CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, field_name TEXT, field_value TEXT, snmp_index TEXT)',
		'CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, name TEXT, xml_path TEXT)',
		'CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, snmp_query_id INTEGER)',
		'CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY, rule_id INTEGER, rule_type INTEGER, sequence INTEGER, operation INTEGER, field TEXT, operator INTEGER, pattern TEXT)',
		'CREATE TABLE automation_graph_rules (id INTEGER PRIMARY KEY, name TEXT, snmp_query_id INTEGER, graph_type_id INTEGER)',
		'CREATE TABLE automation_graph_rule_items (id INTEGER PRIMARY KEY, rule_id INTEGER, sequence INTEGER, operation INTEGER, field TEXT, operator INTEGER, pattern TEXT)',
		'CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, leaf_type INTEGER)',
		"INSERT INTO host VALUES (1, 'router-a', 'Router A', '', " . HOST_UP . ", 1, 1, 'DC', '')",
		"INSERT INTO sites VALUES (1, 'Main', '')",
		"INSERT INTO host_template VALUES (1, 'Net-SNMP Device')",
		'INSERT INTO graph_local VALUES (1, 1, 1, 1, 1, 1)',
		"INSERT INTO graph_templates VALUES (1, 'Interface Traffic')",
		"INSERT INTO graph_templates_graph VALUES (1, 1, 1, 'router-a - Traffic', 200, 700)",
		"INSERT INTO host_snmp_cache VALUES (1, 1, 'ifName', 'eth0', '1'), (1, 1, 'ifIndex', '1', '1')",
		"INSERT INTO snmp_query VALUES (1, 'SNMP - Interface Statistics', '<path_cacti>/resource/snmp_queries/interface.xml')",
		'INSERT INTO snmp_query_graph VALUES (1, 1)',
		"INSERT INTO automation_graph_rules VALUES (1, 'Traffic', 1, 1)",
		'INSERT INTO automation_tree_rules VALUES (1, ' . TREE_ITEM_TYPE_HOST . ')',
		'INSERT INTO automation_match_rule_items VALUES '
			. '(1, 1, ' . AUTOMATION_RULE_TYPE_GRAPH_MATCH . ', 1, ' . AUTOMATION_OPER_NULL . ", 'h.hostname', " . AUTOMATION_OP_CONTAINS . ", 'router'), "
			. '(2, 1, ' . AUTOMATION_RULE_TYPE_TREE_MATCH . ', 1, ' . AUTOMATION_OPER_NULL . ", 'h.hostname', " . AUTOMATION_OP_CONTAINS . ", 'router')",
	];

	foreach ($schema as $statement) {
		$conn->exec($statement);
	}

	$database_sessions[$session] = $conn;

	automation_status_align_globals();

	ob_start();

	try {
		$body();
	} finally {
		$html     = (string) ob_get_clean();
		$_REQUEST = $request;

		if ($prior === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}

	return $html;
}

/**
 * Asserts the header named $label and the status cell of the up device are
 * both centered.
 *
 * @param string $html  The rendered table.
 * @param string $label The status column header text.
 */
function automation_status_align_expect(string $html, string $label) : void {
	expect($html)->toMatch("/<th[^>]*class='[^']*\\bcenter\\b[^']*'[^>]*>(?:(?!<\\/th>).)*" . preg_quote($label, '/') . '/s')
		->and($html)->toMatch("/<td[^>]*class='nowrap center'[^>]*>(?:(?!<\\/td>).)*deviceStatus/s");
}

describe('Automation status column alignment', function (): void {
	it('centers the Status column of the Matching Graphs table', function (): void {
		$html = automation_status_align_render(function (): void {
			display_matching_graphs(['id' => 1], AUTOMATION_RULE_TYPE_GRAPH_MATCH, 'automation_tree_rules.php');
		});

		expect($html)->toContain('router-a - Traffic');
		automation_status_align_expect($html, 'Status');
	});

	it('centers the Device Status column of the Matching Objects table', function (): void {
		$html = automation_status_align_render(function (): void {
			display_new_graphs(['id' => 1, 'snmp_query_id' => 1, 'graph_type_id' => 1], 'automation_graph_rules.php');
		});

		expect($html)->toContain('eth0');
		automation_status_align_expect($html, 'Device Status');
	});

	it('centers the Status column of the Matching Items table', function (): void {
		$item = ['field' => 'h.description', 'search_pattern' => '^(.*)$', 'replace_pattern' => '\\1'];

		$html = automation_status_align_render(function () use ($item): void {
			display_matching_trees(1, AUTOMATION_RULE_TYPE_TREE_ACTION, $item, 'automation_tree_rules.php');
		});

		expect($html)->toContain('Router A');
		automation_status_align_expect($html, 'Status');
	});
});

describe('Automation Matching Indexes highlighting', function (): void {
	it('marks the indexes a rule would graph with the theme newObject class instead of an inline colour', function (): void {
		$html = automation_status_align_render(function (): void {
			// eth0 already has a graph, and a second interface eth1 has none yet
			db_execute('INSERT INTO graph_templates_item VALUES (1, 1, 1)');
			db_execute('INSERT INTO data_template_rrd VALUES (1, 1)');
			db_execute('INSERT INTO data_local VALUES (1, 1)');
			db_execute('INSERT INTO data_template_data VALUES (1, 1)');
			db_execute('INSERT INTO data_input_data VALUES (1, 1)');
			db_execute("INSERT INTO data_input_fields VALUES (1, 'output_type')");
			db_execute("INSERT INTO host_snmp_cache VALUES (1, 1, 'ifName', 'eth1', '2'), (1, 1, 'ifIndex', '2', '2')");
			// only eth0 has an alias, so eth1 prints an empty alias cell
			db_execute("INSERT INTO host_snmp_cache VALUES (1, 1, 'ifAlias', 'uplink', '1')");

			display_new_graphs(['id' => 1, 'snmp_query_id' => 1, 'graph_type_id' => 1], 'automation_graph_rules.php');
		});

		expect($html)->toMatch("/<span id='text\\d+_\\d+' class='newObject'>eth1<\\/span>/")
			->and($html)->toMatch("/<span id='text\\d+_\\d+'>eth0<\\/span>/")
			->and($html)->toMatch("/<span id='text\\d+_\\d+'>uplink<\\/span>/")
			->and($html)->toMatch("/<span id='text\\d+_\\d+' class='newObject'><\\/span>/")
			->and($html)->not->toContain('color: blue')
			->and($html)->toContain('Highlighted text indicates');
	});
});
