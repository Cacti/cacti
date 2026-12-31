<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiGraphCreationOverrides;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['graph_creation_field_default', 'graph_creation_field_value_allowed', 'graph_creation_fields_allowed', 'graph_creation_overrides_allowed'] as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/graph_creation_fields.php', $function, __NAMESPACE__);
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
	$db       = $GLOBALS['graph_creation_db'] = new \PDO('sqlite::memory:');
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
	$text                    = ['method' => 'textbox'];
	$struct_graph            = ['title' => $text, 'width' => $text];
	$struct_graph_item       = ['text_format' => $text];
	$struct_data_source      = ['name' => $text];
	$struct_data_source_item = ['rrd_maximum' => $text];

	try {
		$normal = [
			'graph_template'      => ['title' => 'Office traffic', 'width' => '800'],
			'graph_template_item' => [4 => ['text_format' => 'Usage']],
			'data_template'       => [20 => ['name' => 'Office']],
			'data_template_item'  => [11 => ['rrd_maximum' => 'U']],
			'custom_data'         => [20 => [40 => '42']],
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
	$GLOBALS['struct_graph']            = [];
	$GLOBALS['struct_graph_item']       = [];
	$GLOBALS['struct_data_source']      = ['name' => ['method' => 'textbox'], 'rrd_step' => ['method' => 'hidden', 'max_length' => '10']];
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
	$text                               = ['method' => 'textbox', 'max_length' => '255'];
	$GLOBALS['struct_graph']            = ['title' => $text, 'width' => $text, 'upper_limit' => $text, 'unit_value' => $text];
	$GLOBALS['struct_graph_item']       = ['line_width' => $text];
	$GLOBALS['struct_data_source']      = [];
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
		// A variable other than the interface speeds is refused.
		expect(graph_creation_overrides_allowed(7, ['data_template_item' => [10 => ['rrd_maximum' => '|query_ifName|']]]))->toBeFalse();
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
			['width' => '4000'], ['width'           => '99999'], ['upper_limit' => 'U'], ['upper_limit' => '-1.5e3'],
			['unit_value' => '10:2'], ['unit_value' => 'none'], ['unit_value' => ''],
			['title' => str_repeat("\u{6F22}", 255)],
		] as $fields) {
			expect(graph_creation_overrides_allowed(7, ['graph_template' => $fields]))->toBeTrue();
		}

		foreach ([
			['width' => '100000'], ['width'         => '0'], ['upper_limit' => 'W'], ['unit_value' => '5'],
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

test('a submitted value is accepted only when the form field that offers it would', function (string $name, mixed $value, array $field, bool $allowed) {
	expect(graph_creation_field_value_allowed($name, $value, $field))->toBe($allowed);
})->with(function () {
	$text     = ['method' => 'textbox'];
	$checkbox = ['method' => 'checkbox'];
	$choice   = ['method' => 'drop_array', 'array' => [1 => 'One', 2 => 'Two']];
	$radio    = ['method' => 'radio', 'items' => [['radio_value' => 1], ['radio_value' => '2']]];

	return [
		'a number is a value'               => ['title', 1.5, $text, true],
		'an array is not a value'           => ['title', ['a'], $text, false],
		'a boolean is not a value'          => ['title', true, $text, false],
		'null is not a value'               => ['title', null, $text, false],
		'a field the form does not define'  => ['title', 'x', [], false],
		'a NUL byte'                        => ['title', "a\0b", $text, false],
		'a method the form cannot submit'   => ['title', 'x', ['method' => 'hidden'], false],
		'checkbox on'                       => ['x', 'on', $checkbox, true],
		'checkbox cleared'                  => ['x', '', $checkbox, true],
		'checkbox with another value'       => ['x', 'yes', $checkbox, false],
		'a listed choice'                   => ['x', '2', $choice, true],
		'an unlisted choice'                => ['x', '3', $choice, false],
		'zero without a none entry'         => ['x', '0', $choice, false],
		'zero with a none entry'            => ['x', '0', $choice + ['none_value' => 'None'], true],
		'a listed radio value'              => ['x', '2', $radio, true],
		'an unlisted radio value'           => ['x', '3', $radio, false],
		'a step'                            => ['rrd_step', '300', $text, true],
		'a zero step'                       => ['rrd_step', '0', $text, false],
		'a negative heartbeat'              => ['rrd_heartbeat', '-1', $text, false],
		'a heartbeat above the column'      => ['rrd_heartbeat', '2147483648', $text, false],
		'a data source name'                => ['data_source_name', 'traffic_in', $text, true],
		'a data source name with a hyphen'  => ['data_source_name', 'traffic-in', $text, true],
		'a name with a space'               => ['data_source_name', 'traffic in', $text, false],
		'a name with a dot'                 => ['data_source_name', 'traffic.in', $text, false],
		'a name with a line feed'           => ['data_source_name', "traffic-in\n", $text, false],
		'a name of twenty characters'       => ['data_source_name', str_repeat('a', 20), $text, false],
		'an empty base value'               => ['base_value', '', $text, true],
		'a base value'                      => ['base_value', '1024', $text, true],
		'a negative base value'             => ['base_value', '-1', $text, false],
		'an exponent as a tab width'        => ['tab_width', '1e3', $text, false],
		'a unit length above the column'    => ['unit_length', '2147483648', $text, false],
		'a height'                          => ['height', '120', $text, true],
		'a height with leading zero'        => ['height', '012', $text, false],
		'an unknown limit'                  => ['rrd_maximum', 'U', $text, true],
		'interface speed as a maximum'      => ['rrd_maximum', '|query_ifSpeed|', $text, true],
		'high speed as a maximum'           => ['rrd_maximum', '|query_ifHighSpeed|', $text, true],
		'interface speed as a minimum'      => ['rrd_minimum', '|query_ifSpeed|', $text, false],
		'high speed as a minimum'           => ['rrd_minimum', '|query_ifHighSpeed|', $text, false],
		'text after the interface speed'    => ['rrd_maximum', '|query_ifSpeed|0', $text, false],
		'interface speed with a line feed'  => ['rrd_maximum', "|query_ifSpeed|\n", $text, false],
		'interface speed in capitals'       => ['rrd_maximum', '|QUERY_IFSPEED|', $text, false],
		'interface speed as a graph limit'  => ['upper_limit', '|query_ifSpeed|', $text, false],
		'U for a line width'                => ['line_width', 'U', $text, false],
		'a decimal line width'              => ['line_width', '2.5', $text, true],
		'a word as a line width'            => ['line_width', 'wide', $text, false],
		'a number too large to be finite'   => ['lower_limit', '1e999', $text, false],
		'any other text'                    => ['title', 'Office <b>traffic</b>', $text, true],
	];
});

function graph_creation_choice_fixture() {
	$db = $GLOBALS['graph_creation_db'] = new \PDO('sqlite::memory:');
	$db->exec('CREATE TABLE colors (id INTEGER);
		INSERT INTO colors VALUES (5);
		CREATE TABLE sites (id INTEGER);
		INSERT INTO sites VALUES (3);');
}

test('a color or a database choice must exist, and the form supplies the query', function () {
	graph_creation_choice_fixture();

	try {
		$color = ['method' => 'drop_color'];
		$sql   = ['method' => 'drop_sql', 'sql' => 'SELECT id FROM sites'];

		expect(graph_creation_field_value_allowed('color_id', '5', $color))->toBeTrue()
			->and(graph_creation_field_value_allowed('color_id', '0', $color))->toBeTrue()
			->and(graph_creation_field_value_allowed('color_id', '6', $color))->toBeFalse()
			->and(graph_creation_field_value_allowed('color_id', '5 OR 1=1', $color))->toBeFalse()
			->and(graph_creation_field_value_allowed('color_id', '-5', $color))->toBeFalse()
			->and(graph_creation_field_value_allowed('color_id', '2147483648', $color))->toBeFalse()
			->and(graph_creation_field_value_allowed('site_id', '3', $sql))->toBeTrue()
			->and(graph_creation_field_value_allowed('site_id', '4', $sql))->toBeFalse()
			->and(graph_creation_field_value_allowed('site_id', '0', $sql))->toBeFalse()
			->and(graph_creation_field_value_allowed('site_id', '0', $sql + ['none_value' => 'None']))->toBeTrue()
			->and(graph_creation_field_value_allowed('site_id', '3', ['method' => 'drop_sql']))->toBeFalse();
	} finally {
		unset($GLOBALS['graph_creation_db']);
	}
});

test('suggested values that are not shaped as the form submits them are refused', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	graph_creation_default_fixture();

	try {
		expect(graph_creation_overrides_allowed(7, 'title'))->toBeFalse()
			->and(graph_creation_overrides_allowed(7, ['graph_template' => 'Office']))->toBeFalse()
			->and(graph_creation_overrides_allowed(7, ['graph_template_item' => ['abc' => ['line_width' => '1']]]))->toBeFalse()
			->and(graph_creation_overrides_allowed(7, ['graph_template_item' => [0 => ['line_width' => '1']]]))->toBeFalse()
			->and(graph_creation_overrides_allowed(7, ['graph_template_item' => [-4 => ['line_width' => '1']]]))->toBeFalse()
			->and(graph_creation_overrides_allowed(7, ['graph_template_item' => [4 => 'line_width']]))->toBeFalse()
			->and(graph_creation_overrides_allowed(7, ['graph_template' => ['title' => ['a']]]))->toBeFalse()
			->and(graph_creation_overrides_allowed(7, []))->toBeTrue()
			->and(graph_creation_fields_allowed(null, [], []))->toBeFalse()
			->and(graph_creation_fields_allowed([], null, []))->toBeFalse()
			->and(graph_creation_fields_allowed([], [], null))->toBeFalse();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});

test('a data source item may use only an output field the form offers for its input method', function () {
	global $struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item;
	$previous = [$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item];
	$db       = $GLOBALS['graph_creation_db'] = new \PDO('sqlite::memory:');
	$db->exec("CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER);
		INSERT INTO graph_templates_item VALUES (4,7,0,10);
		CREATE TABLE data_template_rrd (id INTEGER, data_template_id INTEGER, local_data_id INTEGER, t_data_input_field_id TEXT, data_input_field_id INTEGER);
		INSERT INTO data_template_rrd VALUES (10,20,0,'on',0);
		CREATE TABLE data_template_data (id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER);
		INSERT INTO data_template_data VALUES (30,0,20,2);
		CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, update_rra TEXT);
		INSERT INTO data_input_fields VALUES (40,2,'out','on'), (41,2,'out',''), (42,2,'in','on'), (43,3,'out','on');");
	$struct_graph            = [];
	$struct_graph_item       = [];
	$struct_data_source      = [];
	$struct_data_source_item = ['data_input_field_id' => ['method' => 'drop_sql', 'sql' => 'SELECT id FROM data_input_fields', 'none_value' => 'None']];

	try {
		$submit = static fn (string $id) : bool => graph_creation_overrides_allowed(7, ['data_template_item' => [10 => ['data_input_field_id' => $id]]]);

		expect($submit('40'))->toBeTrue()
			// an output field that is not stored in the RRA, an input field, and a field of another method
			->and($submit('41'))->toBeFalse()
			->and($submit('42'))->toBeFalse()
			->and($submit('43'))->toBeFalse();
	} finally {
		[$struct_graph, $struct_graph_item, $struct_data_source, $struct_data_source_item] = $previous;
		unset($GLOBALS['graph_creation_db']);
	}
});
