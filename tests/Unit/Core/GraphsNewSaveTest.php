<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiGraphsNewSave;

/*
 * Runs the checked-in host_new_graphs_save() and field checks against a
 * database of one Graph Template. Only the graph creation itself is recorded
 * instead of run.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';

cacti_fixture_source_function($root . '/graphs_new.php', 'host_new_graphs_save', __NAMESPACE__);

foreach (['form_input_validate', 'is_error_message'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (['graph_creation_field_default', 'graph_creation_field_value_allowed', 'graph_creation_fields_allowed', 'graph_creation_overrides_allowed'] as $function) {
	cacti_fixture_source_function($root . '/lib/graph_creation_fields.php', $function, __NAMESPACE__);
}

function __($text) {
	return $text;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function cacti_unserialize($data) {
	return unserialize($data, ['allowed_classes' => false]);
}

function get_nfilter_request_var($name) {
	return $_POST[$name] ?? '';
}

function input_validate_input_number($value) {
}

function read_config_option($name) {
	return '';
}

function raise_message($id, $text = '', $level = MESSAGE_LEVEL_NONE) {
	$GLOBALS['graphs_new_save']['messages'][] = $id;
}

function debug_log_clear($type) {
}

function http_response_code($status) {
	$GLOBALS['graphs_new_save']['status'] = $status;
}

function create_save_graph($host_id, $form_type, $id, $form_array, $values) {
	$GLOBALS['graphs_new_save']['saved'][] = $values;
}

function db_fetch_assoc_prepared($sql, $params) {
	$statement = $GLOBALS['graphs_new_save_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared($sql, $params) {
	return db_fetch_assoc_prepared($sql, $params)[0] ?? [];
}

function db_fetch_cell_prepared($sql, $params) {
	$row = db_fetch_row_prepared($sql, $params);

	return reset($row);
}

/** Posts a New Graphs form for Graph Template 7 and returns the status, the messages and what was created. */
function graphs_new_save(array $post) : array {
	$_POST                      = $post + ['selected_graphs_array' => serialize(['cg' => [7 => [7 => true]]])];
	$_SESSION                   = [];
	$GLOBALS['graphs_new_save'] = ['status' => 200, 'messages' => [], 'saved' => []];

	host_new_graphs_save(5);

	return $GLOBALS['graphs_new_save'];
}

beforeEach(function () {
	$this->previous = [$_POST, $_SESSION ?? []];

	foreach (['struct_graph', 'struct_graph_item', 'struct_data_source', 'struct_data_source_item'] as $name) {
		$this->structures[$name] = $GLOBALS[$name] ?? null;
	}

	$db = $GLOBALS['graphs_new_save_db'] = new \PDO('sqlite::memory:');
	$db->exec("CREATE TABLE graph_templates_graph (graph_template_id INTEGER, local_graph_id INTEGER, t_title TEXT, title TEXT, t_width TEXT, width TEXT);
		INSERT INTO graph_templates_graph VALUES (7,0,'on','Traffic','on','120');
		CREATE TABLE graph_templates_item (id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER, text_format TEXT);
		INSERT INTO graph_templates_item VALUES (4,7,0,10,'Usage');
		CREATE TABLE graph_template_input (id INTEGER, graph_template_id INTEGER, column_name TEXT);
		INSERT INTO graph_template_input VALUES (1,7,'text_format'), (2,7,'text_format');
		CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER);
		INSERT INTO graph_template_input_defs VALUES (1,4);
		CREATE TABLE data_template_rrd (id INTEGER, data_template_id INTEGER, local_data_id INTEGER, t_rrd_maximum TEXT, rrd_maximum TEXT);
		INSERT INTO data_template_rrd VALUES (10,20,0,'on','100');
		CREATE TABLE data_template_data (id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER);
		INSERT INTO data_template_data VALUES (30,0,20,2);
		CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, regexp_match TEXT, allow_nulls TEXT);
		INSERT INTO data_input_fields VALUES (40,2,'in','^[0-9]+\$','');
		CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT);
		INSERT INTO data_input_data VALUES (40,30,'on','5');");

	$text                               = ['method' => 'textbox', 'max_length' => '255'];
	$GLOBALS['struct_graph']            = ['title' => $text, 'width' => $text];
	$GLOBALS['struct_graph_item']       = ['text_format' => $text];
	$GLOBALS['struct_data_source']      = [];
	$GLOBALS['struct_data_source_item'] = ['rrd_maximum' => $text];
});

afterEach(function () {
	[$_POST, $_SESSION] = $this->previous;

	foreach ($this->structures as $name => $value) {
		$GLOBALS[$name] = $value;
	}

	unset($GLOBALS['graphs_new_save'], $GLOBALS['graphs_new_save_db']);
});

test('the fields the form offers are applied to the graph it creates', function () {
	$form = graphs_new_save([
		'g_0_7_title'              => 'Office',
		'gi_0_7_1_text_format'     => 'Usage 2',
		'di_0_7_20_10_rrd_maximum' => '|query_ifSpeed|',
		'c_0_7_20_40'              => '42',
	]);

	expect($form)->toBe(['status' => 200, 'messages' => [], 'saved' => [['cg' => [7 => [
		'graph_template'      => ['title' => 'Office'],
		'graph_template_item' => [4 => ['text_format' => 'Usage 2']],
		'data_template_item'  => [10 => ['rrd_maximum' => '|query_ifSpeed|']],
		'custom_data'         => [20 => [40 => '42']],
	]]]]]);
});

test('an input the template has but that holds no graph items is skipped, and the graph is created', function () {
	$form = graphs_new_save(['g_0_7_title' => 'Office', 'gi_0_7_2_text_format' => 'x']);

	expect($form)->toBe(['status' => 200, 'messages' => [], 'saved' => [['cg' => [7 => ['graph_template' => ['title' => 'Office']]]]]]);
});

test('a form that does not match what the page draws is answered with 400 and creates nothing', function (array $post) {
	expect(graphs_new_save($post))->toBe(['status' => 400, 'messages' => [], 'saved' => []]);
})->with([
	'a list as a value'                  => [['g_0_7_title' => ['a', 'b']]],
	'an input that does not exist'       => [['gi_0_7_99_text_format' => 'x']],
	'an input for another column'        => [['gi_0_7_1_color_id' => '1']],
	'an empty input for another column'  => [['gi_0_7_2_color_id' => '1']],
	'an empty input of another template' => [['gi_0_8_2_text_format' => 'x']],
	'a custom field that does not exist' => [['c_0_7_20_999' => '1']],
	'a field name that is not drawn'     => [['d_x' => '1']],
]);

test('a value its field does not allow creates nothing and raises a message', function (array $post, $message) {
	$form = graphs_new_save($post);

	expect($form['saved'])->toBe([])
		->and($form['messages'])->toBe([$message]);
})->with([
	'a width that is not a number'     => [['g_0_7_width' => 'wide'], 'graph_creation_fields'],
	'custom data that fails its check' => [['c_0_7_20_40' => 'abc'], 3],
]);
