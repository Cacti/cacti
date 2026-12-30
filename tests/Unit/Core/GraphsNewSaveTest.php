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
 * Runs the checked-in host_new_graphs_save(), its field checks and the graph
 * creation behind it against a database of one Graph Template, so the tests
 * compare what is stored. Title caches, hooks and the poller cache are left out.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

require_once $root . '/include/global_constants.php';
require_once $root . '/lib/graph_template_input.php';

cacti_fixture_source_function($root . '/graphs_new.php', 'host_new_graphs_save', __NAMESPACE__);

foreach (['form_input_validate', 'is_error_message'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (['graph_creation_field_default', 'graph_creation_field_value_allowed', 'graph_creation_fields_allowed', 'graph_creation_overrides_allowed'] as $function) {
	cacti_fixture_source_function($root . '/lib/graph_creation_fields.php', $function, __NAMESPACE__);
}

foreach ([
	'create_save_graph',
	'create_complete_graph_from_template',
	'template_suggested_field_is_allowed',
	'graph_template_whitelist_check',
	'parse_graph_template_id',
	'change_graph_template',
	'change_data_template',
	'data_source_exists',
	'create_graph_custom_data_compatible',
] as $function) {
	cacti_fixture_source_function($root . '/lib/template.php', $function, __NAMESPACE__);
}

function __($text) {
	return $text;
}

function __esc($text) {
	return $text;
}

function cacti_log($message, $output = false, $facility = '') {
	$GLOBALS['graphs_new_save']['logs'][] = $facility . ': ' . $message;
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

/* the data input method is not run */
function test_data_sources($graph_template_id, $host_id) {
	return true;
}

function debug_log_insert($type, $text) {
}

function set_config_option($name, $value) {
}

function get_graph_title($local_graph_id) {
	return '';
}

function update_graph_title_cache($local_graph_id) {
}

function update_data_source_title_cache($local_data_id) {
}

function automation_hook_graph_create_tree($data) {
}

function api_plugin_hook_function($name, $data) {
	return $data;
}

function push_out_host($host_id, $local_data_id) {
}

function db_get_table_column_types($table) {
	$columns = [];

	foreach ($GLOBALS['graphs_new_save_db']->query("PRAGMA table_info($table)") as $column) {
		$columns[$column['name']] = ['type' => strtolower($column['type'])];
	}

	return $columns;
}

function sql_save($save, $table) {
	if (empty($save['id'])) {
		unset($save['id']);
	}

	db_execute_prepared("REPLACE INTO $table (" . implode(', ', array_keys($save)) . ')
		VALUES (' . implode(', ', array_fill(0, count($save), '?')) . ')', array_values($save));

	return $save['id'] ?? $GLOBALS['graphs_new_save_db']->lastInsertId();
}

function db_execute_prepared($sql, $params) {
	return $GLOBALS['graphs_new_save_db']->prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql))->execute($params);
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

/** Posts a New Graphs form for Graph Template 7 and returns the status, the messages, the log and every graph stored so far. */
function graphs_new_save(array $post) : array {
	$_POST                      = $post + ['selected_graphs_array' => serialize(['cg' => [7 => [7 => true]]])];
	$_SESSION                   = [];
	$GLOBALS['graphs_new_save'] = ['status' => 200, 'messages' => [], 'logs' => []];

	host_new_graphs_save(5);

	$graphs = db_fetch_assoc_prepared('SELECT gtg.title, gti.text_format, dtr.rrd_maximum, did.value AS custom, dtr.local_data_id
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_templates_item AS gti ON gti.local_graph_id = gtg.local_graph_id
		INNER JOIN data_template_rrd AS dtr ON dtr.id = gti.task_item_id
		INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dtr.local_data_id
		INNER JOIN data_input_data AS did ON did.data_template_data_id = dtd.id
		WHERE gtg.local_graph_id > ?
		ORDER BY gtg.local_graph_id', [0]);

	return $GLOBALS['graphs_new_save'] + ['graphs' => $graphs];
}

beforeEach(function () {
	$this->previous = [$_POST, $_SESSION ?? []];

	foreach (['struct_graph', 'struct_graph_item', 'struct_data_source', 'struct_data_source_item'] as $name) {
		$this->structures[$name] = $GLOBALS[$name] ?? null;
	}

	// lib/template.php includes data_query.php, of which nothing is needed without a data query
	$this->config  = $GLOBALS['config'] ?? null;
	$this->library = sys_get_temp_dir() . '/cacti-graphs-new-' . bin2hex(random_bytes(6));
	mkdir($this->library, 0700);
	file_put_contents($this->library . '/data_query.php', '<?php');
	$GLOBALS['config'] = ['library_path' => $this->library];

	$db = $GLOBALS['graphs_new_save_db'] = new \PDO('sqlite::memory:');
	$db->exec("CREATE TABLE graph_templates (id INTEGER PRIMARY KEY);
		INSERT INTO graph_templates VALUES (7);
		CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INTEGER, host_id INTEGER, snmp_query_id INTEGER, snmp_query_graph_id INTEGER, snmp_index TEXT);
		CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_template_graph_id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, t_title TEXT, title TEXT, t_width TEXT, width TEXT);
		INSERT INTO graph_templates_graph VALUES (3,0,7,0,'on','Traffic','on','120');
		CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_template_item_id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, task_item_id INTEGER, sequence INTEGER, text_format TEXT);
		INSERT INTO graph_templates_item VALUES (4,0,7,0,10,1,'Usage');
		CREATE TABLE graph_template_input (id INTEGER, graph_template_id INTEGER, column_name TEXT);
		INSERT INTO graph_template_input VALUES (1,7,'text_format'), (2,7,'text_format');
		CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER);
		INSERT INTO graph_template_input_defs VALUES (1,4);
		CREATE TABLE host_graph (host_id INTEGER, graph_template_id INTEGER, PRIMARY KEY (host_id, graph_template_id));
		CREATE TABLE data_template (id INTEGER PRIMARY KEY, name TEXT);
		INSERT INTO data_template VALUES (20,'Interface');
		CREATE TABLE data_local (id INTEGER PRIMARY KEY, data_template_id INTEGER, host_id INTEGER);
		CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_template_rrd_id INTEGER, data_template_id INTEGER, local_data_id INTEGER, data_source_name TEXT, t_rrd_maximum TEXT, rrd_maximum TEXT);
		INSERT INTO data_template_rrd VALUES (10,0,20,0,'traffic','on','100');
		CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_template_data_id INTEGER, local_data_id INTEGER, data_template_id INTEGER, data_input_id INTEGER, data_source_path TEXT);
		INSERT INTO data_template_data VALUES (30,0,0,20,2,'');
		CREATE TABLE data_input_fields (id INTEGER, data_input_id INTEGER, input_output TEXT, regexp_match TEXT, allow_nulls TEXT);
		INSERT INTO data_input_fields VALUES (40,2,'in','^[0-9]+\$','');
		CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT, PRIMARY KEY (data_input_field_id, data_template_data_id));
		INSERT INTO data_input_data VALUES (40,30,'on','5');");

	$text                               = ['method' => 'textbox', 'max_length' => '255'];
	$GLOBALS['struct_graph']            = ['title' => $text, 'width' => $text];
	$GLOBALS['struct_graph_item']       = ['text_format' => $text];
	$GLOBALS['struct_data_source']      = [];
	$GLOBALS['struct_data_source_item'] = ['data_source_name' => $text, 'rrd_maximum' => $text];
});

afterEach(function () {
	[$_POST, $_SESSION] = $this->previous;

	foreach ($this->structures as $name => $value) {
		$GLOBALS[$name] = $value;
	}

	$GLOBALS['config'] = $this->config;
	unlink($this->library . '/data_query.php');
	rmdir($this->library);

	unset($GLOBALS['graphs_new_save'], $GLOBALS['graphs_new_save_db']);
});

test('the fields the form offers are stored in the graph and data source it creates', function () {
	$form = graphs_new_save([
		'g_0_7_title'              => 'Office',
		'gi_0_7_1_text_format'     => 'Usage 2',
		'di_0_7_20_10_rrd_maximum' => '250',
		'c_0_7_20_40'              => '42',
	]);

	expect($form)->toBe(['status' => 200, 'messages' => [], 'logs' => [], 'graphs' => [
		['title' => 'Office', 'text_format' => 'Usage 2', 'rrd_maximum' => '250', 'custom' => '42', 'local_data_id' => 1],
	]]);
});

test('an interface speed variable is stored as the maximum of the data source', function ($speed) {
	$form = graphs_new_save(['di_0_7_20_10_rrd_maximum' => $speed]);

	expect($form['logs'])->toBe([])
		->and($form['messages'])->toBe([])
		->and(array_column($form['graphs'], 'rrd_maximum'))->toBe([$speed]);
})->with(['|query_ifSpeed|', '|query_ifHighSpeed|']);

test('a graph shares an earlier data source only when that has the maximum it asks for', function ($earlier, $data_sources) {
	graphs_new_save(['di_0_7_20_10_rrd_maximum' => $earlier]);
	$form = graphs_new_save(['di_0_7_20_10_rrd_maximum' => '|query_ifSpeed|']);

	expect(array_column($form['graphs'], 'rrd_maximum'))->toBe([$earlier, '|query_ifSpeed|'])
		->and(array_column($form['graphs'], 'local_data_id'))->toBe($data_sources);
})->with([
	'the same maximum'   => ['|query_ifSpeed|', [1, 1]],
	'the other variable' => ['|query_ifHighSpeed|', [1, 2]],
	'a number'           => ['100', [1, 2]],
]);

test('an input the template has but that holds no graph items is skipped, and the graph is created', function () {
	$form = graphs_new_save(['g_0_7_title' => 'Office', 'gi_0_7_2_text_format' => 'x']);

	expect($form)->toBe(['status' => 200, 'messages' => [], 'logs' => [], 'graphs' => [
		['title' => 'Office', 'text_format' => 'Usage', 'rrd_maximum' => '100', 'custom' => '5', 'local_data_id' => 1],
	]]);
});

test('a form that does not match what the page draws is answered with 400 and creates nothing', function (array $post) {
	expect(graphs_new_save($post))->toBe(['status' => 400, 'messages' => [], 'logs' => [], 'graphs' => []]);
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

	expect($form['graphs'])->toBe([])
		->and($form['messages'])->toBe([$message]);
})->with([
	'a width that is not a number'     => [['g_0_7_width' => 'wide'], 'graph_creation_fields'],
	'custom data that fails its check' => [['c_0_7_20_40' => 'abc'], 3],
]);
