<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiGraphCreationOverrides;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (['graph_creation_field_default', 'graph_creation_field_value_allowed', 'graph_creation_fields_allowed', 'graph_creation_overrides_allowed'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/graph_creation_fields.php', $function, __NAMESPACE__);
}

function db_fetch_assoc_prepared($sql, $params) {
	$stmt = $GLOBALS['graph_creation_db']->prepare($sql);
	$stmt->execute($params);
	return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared($sql, $params) {
	return db_fetch_assoc_prepared($sql, $params)[0] ?? [];
}

function db_fetch_cell_prepared($sql, $params) {
	$row = db_fetch_row_prepared($sql, $params);
	return reset($row);
}

test('creation overrides use editable fields and the associated template rows', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	$db = $GLOBALS['graph_creation_db'] = new \PDO('sqlite::memory:');
	$db->exec("CREATE TABLE graph_templates_graph (graph_template_id INTEGER, local_graph_id INTEGER, t_title TEXT, t_width TEXT);
		INSERT INTO graph_templates_graph VALUES (7,0,'on','on'), (8,0,'','');
		CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER);
		INSERT INTO graph_templates_item VALUES (4,7,0,10);
		CREATE TABLE graph_template_input (id INTEGER, graph_template_id INTEGER, column_name TEXT);
		INSERT INTO graph_template_input VALUES (1,7,'text_format');
		CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER);
		INSERT INTO graph_template_input_defs VALUES (1,4);
		CREATE TABLE data_template_rrd (id INTEGER, data_template_id INTEGER, local_data_id INTEGER, t_rrd_maximum TEXT);
		INSERT INTO data_template_rrd VALUES (10,20,0,'on'),(11,20,0,'on'),(12,21,0,'on');
		CREATE TABLE data_template_data (id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER, t_name TEXT);
		INSERT INTO data_template_data VALUES (30,0,20,2,'on');
		CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, regexp_match TEXT, allow_nulls TEXT);
		INSERT INTO data_input_fields VALUES (40,2,'in','^[0-9]+$','');
		CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT);
		INSERT INTO data_input_data VALUES (40,30,'on','');");
	$text = ['method' => 'textbox'];
	$struct_graph = ['title' => $text, 'width' => $text];
	$struct_graph_item = ['text_format' => $text];
	$struct_data_source = ['name' => $text];
	$struct_data_source_item = ['rrd_maximum' => $text];
	try {
		$normal = [
			'graph_template' => ['title' => 'Office traffic', 'width' => '800'],
			'graph_template_item' => [4 => ['text_format' => 'Usage']],
			'data_template' => [20 => ['name' => 'Office']],
			'data_template_item' => [11 => ['rrd_maximum' => 'U']],
			'custom_data' => [20 => [40 => '42']],
		];
		expect(graph_creation_overrides_allowed(7, $normal))->toBeTrue();
		foreach ([
			['graph_template' => ['title' => 'Office', 'id' => 7]],
			['graph_template' => ['width' => '100000']],
			['data_template_item' => [12 => ['rrd_maximum' => '5']]],
			['graph_template_item' => [4 => ['sequence' => '1']]],
			['custom_data' => [20 => [40 => 'West']]],
			['unknown' => []],
		] as $overrides) {
			expect(graph_creation_overrides_allowed(7, $overrides))->toBeFalse();
		}
		expect(graph_creation_overrides_allowed(8, ['graph_template' => ['title' => 'Locked']]))->toBeFalse();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});

function graph_creation_caller_fixture() {
	$db = $GLOBALS['graph_creation_db'] = new \PDO('sqlite::memory:');
	$db->exec("CREATE TABLE graph_templates_graph (graph_template_id INTEGER, local_graph_id INTEGER, t_title TEXT);
		INSERT INTO graph_templates_graph VALUES (7,0,'');
		CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER);
		INSERT INTO graph_templates_item VALUES (4,7,0,10);
		CREATE TABLE data_template_rrd (id INTEGER, data_template_id INTEGER, local_data_id INTEGER, t_rrd_heartbeat TEXT);
		INSERT INTO data_template_rrd VALUES (10,20,0,'on'),(11,20,0,'');
		CREATE TABLE data_template_data (id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER, t_rrd_step TEXT);
		INSERT INTO data_template_data VALUES (30,0,20,2,'on');
		CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, regexp_match TEXT, allow_nulls TEXT);
		INSERT INTO data_input_fields VALUES (40,2,'in','^[0-9]+$',''), (41,2,'inout','^[a-z]+$',''), (42,2,'in','^[0-9]+$','on'), (43,2,'in','^[0-9]+$','');
		CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT);
		INSERT INTO data_input_data VALUES (40,30,'on','5'), (41,30,'on','eth'), (42,30,'on',''), (43,30,'on','|host_hostname|');");
	$GLOBALS['struct_graph'] = [];
	$GLOBALS['struct_graph_item'] = [];
	$GLOBALS['struct_data_source'] = ['name' => ['method' => 'textbox'], 'rrd_step' => ['method' => 'hidden', 'max_length' => '10']];
	$GLOBALS['struct_data_source_item'] = ['rrd_maximum' => ['method' => 'textbox'], 'rrd_heartbeat' => ['method' => 'hidden', 'max_length' => '20']];
}

test('automation defaults for every templated input field are accepted', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	graph_creation_caller_fixture();
	try {
		// automation_execute_graph_template() passes getInputFields() defaults,
		// which include 'inout' fields, empty defaults where nulls are allowed
		// and defaults that only resolve later (host replacement variables).
		$suggested = ['custom_data' => [20 => [40 => '5', 41 => 'eth', 42 => '', 43 => '|host_hostname|']]];
		expect(graph_creation_overrides_allowed(7, $suggested))->toBeTrue();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});

test('add_graphs input-field values are checked against the field, including inout fields', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	graph_creation_caller_fixture();
	try {
		expect(graph_creation_overrides_allowed(7, ['custom_data' => [20 => [40 => '17', 41 => 'wan']]]))->toBeTrue();
		expect(graph_creation_overrides_allowed(7, ['custom_data' => [20 => [41 => 'WAN 1']]]))->toBeFalse();
		expect(graph_creation_overrides_allowed(7, ['custom_data' => [20 => [43 => '']]]))->toBeFalse();
		expect(graph_creation_overrides_allowed(7, ['custom_data' => [20 => [99 => '1']]]))->toBeFalse();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});

test('step and heartbeat are accepted when the template leaves them editable', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	graph_creation_caller_fixture();
	try {
		expect(graph_creation_overrides_allowed(7, [
			'data_template'      => [20 => ['rrd_step' => '60']],
			'data_template_item' => [10 => ['rrd_heartbeat' => '120']],
		]))->toBeTrue();
		expect(graph_creation_overrides_allowed(7, ['data_template_item' => [11 => ['rrd_heartbeat' => '120']]]))->toBeFalse();
		expect(graph_creation_overrides_allowed(7, ['data_template' => [20 => ['rrd_step' => '0']]]))->toBeFalse();
		expect(graph_creation_overrides_allowed(7, ['data_template' => [20 => ['rrd_step' => '60s']]]))->toBeFalse();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});

function graph_creation_default_fixture() {
	$db = $GLOBALS['graph_creation_db'] = new \PDO('sqlite::memory:');
	$db->exec("CREATE TABLE graph_templates_graph (graph_template_id INTEGER, local_graph_id INTEGER, t_title TEXT, title TEXT, t_width TEXT, width TEXT,
			t_upper_limit TEXT, upper_limit TEXT, t_unit_value TEXT, unit_value TEXT);
		INSERT INTO graph_templates_graph VALUES (7,0,'on','|host_description| - Traffic','on','120','on','100','on','');
		CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER, line_width TEXT);
		INSERT INTO graph_templates_item VALUES (4,7,0,10,'1;2');
		CREATE TABLE graph_template_input (id INTEGER, graph_template_id INTEGER, column_name TEXT);
		INSERT INTO graph_template_input VALUES (1,7,'line_width');
		CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER);
		INSERT INTO graph_template_input_defs VALUES (1,4);
		CREATE TABLE data_template_rrd (id INTEGER, data_template_id INTEGER, local_data_id INTEGER, t_rrd_maximum TEXT, rrd_maximum TEXT);
		INSERT INTO data_template_rrd VALUES (10,20,0,'on','|query_ifSpeed|');
		CREATE TABLE data_template_data (id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER);
		INSERT INTO data_template_data VALUES (30,0,20,2);
		CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, regexp_match TEXT, allow_nulls TEXT);
		INSERT INTO data_input_fields VALUES (40,2,'in','^[0-9]+$','');
		CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT);
		INSERT INTO data_input_data VALUES (40,30,'on','5');");
	$text = ['method' => 'textbox', 'max_length' => '255'];
	$GLOBALS['struct_graph'] = ['title' => $text, 'width' => $text, 'upper_limit' => $text, 'unit_value' => $text];
	$GLOBALS['struct_graph_item'] = ['line_width' => $text];
	$GLOBALS['struct_data_source'] = [];
	$GLOBALS['struct_data_source_item'] = ['rrd_maximum' => $text];
}

test('the template default of an editable field is always accepted', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	graph_creation_default_fixture();
	try {
		expect(graph_creation_overrides_allowed(7, [
			'graph_template'      => ['title' => '|host_description| - Traffic'],
			'graph_template_item' => [4 => ['line_width' => '1;2']],
			'data_template_item'  => [10 => ['rrd_maximum' => '|query_ifSpeed|']],
		]))->toBeTrue();
		expect(graph_creation_overrides_allowed(7, ['graph_template_item' => [4 => ['line_width' => '1;3']]]))->toBeFalse();
		// The data source editor takes both interface speed variables as a maximum, and no other variable.
		$GLOBALS['graph_creation_db']->exec("UPDATE data_template_rrd SET rrd_maximum = '100'");
		foreach (['|query_ifSpeed|', '|query_ifHighSpeed|'] as $speed) {
			expect(graph_creation_overrides_allowed(7, ['data_template_item' => [10 => ['rrd_maximum' => $speed]]]))->toBeTrue();
		}
		foreach (['|query_ifName|', '|query_ifSpeed|0', "|query_ifSpeed|\n", '|QUERY_IFSPEED|', 'ifSpeed'] as $other) {
			expect(graph_creation_overrides_allowed(7, ['data_template_item' => [10 => ['rrd_maximum' => $other]]]))->toBeFalse();
		}
		foreach (['rrd_minimum', 'upper_limit', 'lower_limit', 'line_width'] as $name) {
			expect(graph_creation_field_value_allowed($name, '|query_ifSpeed|', ['method' => 'textbox']))->toBeFalse();
		}
		// The default is no way around a field the template locks.
		$GLOBALS['graph_creation_db']->exec("UPDATE graph_templates_graph SET t_title = ''; DELETE FROM graph_template_input");
		expect(graph_creation_overrides_allowed(7, ['graph_template' => ['title' => '|host_description| - Traffic']]))->toBeFalse();
		expect(graph_creation_overrides_allowed(7, ['graph_template_item' => [4 => ['line_width' => '1;2']]]))->toBeFalse();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});

test('graph values follow the rules of the template editor and the renderer', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	graph_creation_default_fixture();
	try {
		foreach ([
			['width' => '4000'], ['width' => '99999'], ['upper_limit' => 'U'], ['upper_limit' => '-1.5e3'],
			['unit_value' => '10:2'], ['unit_value' => 'none'], ['unit_value' => ''],
			['title' => str_repeat("\u{6F22}", 255)],
		] as $fields) {
			expect(graph_creation_overrides_allowed(7, ['graph_template' => $fields]))->toBeTrue();
		}
		foreach ([
			['width' => '100000'], ['width' => '0'], ['upper_limit' => 'W'], ['unit_value' => '5'],
			['unit_value' => '10:x'], ['unit_value' => '0:2'], ['unit_value' => '-5:2'], ['unit_value' => '5 :2'], ['unit_value' => '10:0'], ['title' => str_repeat('a', 256)],
		] as $fields) {
			expect(graph_creation_overrides_allowed(7, ['graph_template' => $fields]))->toBeFalse();
		}
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});

test('custom data is keyed by numeric input field ids', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	graph_creation_default_fixture();
	try {
		expect(graph_creation_overrides_allowed(7, ['custom_data' => [20 => [40 => '7']]]))->toBeTrue();
		// MySQL would match '040' to field 40, so only integer keys are accepted.
		expect(graph_creation_overrides_allowed(7, ['custom_data' => [20 => ['040' => '7']]]))->toBeFalse();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});
