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
 * Runs one lib/template.php scenario against scripted database answers and
 * prints a JSON verdict. Every warning, notice and deprecation is turned into
 * an exception, so a PHP 8 type or offset error fails the scenario.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

error_reporting(E_ALL);

set_error_handler(function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once $root . '/include/global_constants.php';

$library = sys_get_temp_dir() . '/cacti_template_review_' . getmypid();
@mkdir($library);
file_put_contents($library . '/data_query.php', "<?php\n");

$GLOBALS['config'] = array('library_path' => $library);

$GLOBALS['struct_data_source']      = array('name' => array(), 'active' => array(), 'rrd_step' => array());
$GLOBALS['struct_data_source_item'] = array('rrd_heartbeat' => array(), 'rrd_minimum' => array());
$GLOBALS['struct_graph']            = array('title' => array('method' => 'textbox'));
$GLOBALS['struct_graph_item']       = array();

$GLOBALS['calls']   = array();
$GLOBALS['logs']    = array();
$GLOBALS['options'] = array();
$GLOBALS['answer']  = function ($kind, $sql, $params) {
	return null;
};

function probe_call($kind, $sql, $params = array()) {
	$GLOBALS['calls'][] = array('kind' => $kind, 'sql' => preg_replace('/\s+/', ' ', trim((string) $sql)), 'params' => $params);

	return ($GLOBALS['answer'])($kind, (string) $sql, $params);
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof Countable ? count($value) : 0;
}

function array_rekey($array, $key, $value) {
	$ret = array();

	if (is_array($array)) {
		foreach ($array as $item) {
			$ret[$item[$key]] = is_array($value) ? array_intersect_key($item, array_flip($value)) : $item[$value];
		}
	}

	return $ret;
}

function cacti_log($message, $output = false, $facility = '', $level = 0) {
	$GLOBALS['logs'][] = trim($facility . ': ' . $message);
}

function read_config_option($name, $force = false) {
	return $GLOBALS['options'][$name] ?? '';
}

function set_config_option($name, $value) {
}

function raise_message($id, $message = '', $level = 0) {
	$GLOBALS['logs'][] = 'MESSAGE: ' . $id;
}

function __($text) {
	return $text;
}

function db_fetch_cell_prepared($sql, $params = array(), $col = '', $log = true) {
	$answer = probe_call('cell', $sql, $params);

	/* a scenario answers SQL NULL, for example an empty GROUP_CONCAT(), with this marker */
	if ($answer === 'SQL NULL') {
		return null;
	}

	return $answer === null ? false : $answer;
}

function db_fetch_row_prepared($sql, $params = array(), $log = true) {
	$answer = probe_call('row', $sql, $params);

	return $answer === null ? array() : $answer;
}

function db_fetch_row($sql, $log = true) {
	$answer = probe_call('row', $sql);

	return $answer === null ? array() : $answer;
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true) {
	$answer = probe_call('assoc', $sql, $params);

	return $answer === null ? array() : $answer;
}

function db_execute_prepared($sql, $params = array(), $log = true) {
	probe_call('exec', $sql, $params);

	return true;
}

function db_get_table_column_types($table) {
	return array();
}

function sql_save($save, $table, $key = 'id', $autoinc = true) {
	$answer = probe_call('save', $table, $save);

	return $answer === null ? 1 : $answer;
}

function api_reapply_suggested_graph_title($local_graph_id) {
}

function api_reapply_suggested_data_source_data($local_data_id) {
}

function update_data_source_data_query_cache($local_data_id) {
}

function update_graph_title_cache_from_template($graph_template_id) {
	probe_call('title_cache', '', array($graph_template_id));
}

function update_data_source_title_cache($local_data_id) {
}

function update_graph_title_cache($local_graph_id) {
}

function update_graph_data_query_cache($local_graph_id) {
}

function automation_hook_graph_create_tree($save) {
}

function api_plugin_hook_function($name, $data = '') {
	return $data;
}

function writes() {
	return array_values(array_filter($GLOBALS['calls'], function ($call) {
		return in_array($call['kind'], array('save', 'exec'), true);
	}));
}

require_once $root . '/lib/template.php';

$scenario = $argv[1] ?? '';
$verdict  = array();

try {
	switch ($scenario) {
		case 'compat-missing-row':
			/* the previous data source has no row matching the suggested value */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return null;
			};

			$verdict['active_empty'] = create_graph_custom_data_compatible(
				array(5 => array('data_template' => array(3 => array('active' => '')))),
				array('id' => 9)
			);

			$verdict['custom_zero'] = create_graph_custom_data_compatible(
				array(5 => array('custom_data' => array(3 => array(12 => '0')))),
				array('id' => 9)
			);

			$verdict['item_empty'] = create_graph_custom_data_compatible(
				array(5 => array('data_template_item' => array(7 => array('rrd_maximum' => '0')))),
				array('id' => 9)
			);

			break;
		case 'compat-matching-row':
			/* a row comes back with the same value, so the data source is reusable */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return $kind === 'cell' ? (string) end($params) : null;
			};

			$verdict['compatible'] = create_graph_custom_data_compatible(
				array(5 => array(
					'data_template'      => array(3 => array('active' => 'on', 'rrd_step' => '300')),
					'data_template_item' => array(7 => array('rrd_maximum' => '100')),
					'custom_data'        => array(3 => array(12 => 'eth0')),
				)),
				array('id' => 9)
			);

			break;
		case 'compat-disallowed-field':
			/* structural or malformed field names are never applied, so never queried */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return $kind === 'cell' ? (string) end($params) : null;
			};

			$verdict['compatible'] = create_graph_custom_data_compatible(
				array(5 => array(
					'data_template'      => array(3 => array('local_data_id' => '1', 'name` = 1 OR `id' => 'x')),
					'data_template_item' => array(7 => array('data_source_name' => 'traffic_in')),
				)),
				array('id' => 9)
			);

			$verdict['calls'] = $GLOBALS['calls'];

			break;
		case 'graph-local-save-fails':
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'cell' && strpos($sql, 'FROM graph_templates') !== false) {
					return 5;
				}

				if ($kind === 'save' && $sql === 'graph_local') {
					return '0';
				}

				return null;
			};

			$suggested = array();
			$verdict['result'] = create_complete_graph_from_template(5, 1, array(), $suggested);
			$verdict['writes'] = writes();
			$verdict['logs']   = $GLOBALS['logs'];

			break;
		case 'data-local-save-fails':
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'cell' && strpos($sql, 'FROM graph_templates') !== false) {
					return 5;
				}

				if ($kind === 'assoc' && strpos($sql, 'FROM data_template AS dt') !== false) {
					return array(array('id' => 3, 'name' => 'Traffic', 'data_source_name' => 'traffic_in'));
				}

				if ($kind === 'save' && $sql === 'graph_local') {
					return 100;
				}

				if ($kind === 'save' && $sql === 'data_local') {
					return '0';
				}

				return null;
			};

			$suggested = array();
			$verdict['result'] = create_complete_graph_from_template(5, 1, array(), $suggested);
			$verdict['writes'] = writes();

			break;
		case 'create-data-template-data-save-fails':
			/* the data source row is created, its data_template_data row is not */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'cell' && strpos($sql, 'FROM graph_templates') !== false) {
					return 5;
				}

				if ($kind === 'cell' && strpos($sql, 'SELECT dif.id') !== false) {
					return 12;
				}

				if ($kind === 'assoc' && strpos($sql, 'FROM data_template AS dt') !== false) {
					return array(array('id' => 3, 'name' => 'Traffic', 'data_source_name' => 'traffic_in'));
				}

				if ($kind === 'row' && strpos($sql, 'local_data_id = 0') !== false) {
					return array('id' => 40, 'name' => 'Template', 'active' => 'on', 'rrd_step' => 300, 't_name' => '', 't_active' => '', 't_rrd_step' => '');
				}

				if ($kind === 'save' && $sql === 'graph_local') {
					return 100;
				}

				if ($kind === 'save' && $sql === 'data_local') {
					return 200;
				}

				if ($kind === 'save' && $sql === 'data_template_data') {
					return '0';
				}

				return null;
			};

			$suggested = array(5 => array('custom_data' => array(3 => array(12 => 'eth0'))));
			$verdict['result'] = create_complete_graph_from_template(5, 1, array(), $suggested);
			$verdict['writes'] = writes();

			break;
		case 'data-template-data-save-fails':
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'row' && strpos($sql, 'local_data_id = 0') !== false) {
					return array('id' => 40, 'name' => 'Template', 'active' => 'on', 'rrd_step' => 300, 't_name' => '', 't_active' => '', 't_rrd_step' => '');
				}

				if ($kind === 'assoc' && strpos($sql, 'FROM data_input_data') !== false) {
					return array(array('data_input_field_id' => 12, 't_value' => '', 'value' => 'x'));
				}

				if ($kind === 'save' && $sql === 'data_template_data') {
					return '0';
				}

				return null;
			};

			$verdict['result'] = change_data_template(50, 3);
			$verdict['writes'] = writes();

			break;
		case 'data-template-missing':
			/* the data template row is gone */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return null;
			};

			$verdict['result'] = change_data_template(50, 3);
			$verdict['writes'] = writes();

			break;
		case 'graph-templates-graph-save-fails':
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'row' && strpos($sql, 'local_graph_id = 0') !== false) {
					return array('id' => 60, 'graph_template_id' => 5, 'title' => 'T', 't_title' => '');
				}

				if ($kind === 'assoc' && strpos($sql, 'local_graph_id = 0') !== false) {
					return array(array('id' => 70, 'graph_template_id' => 5, 'sequence' => 1, 'task_item_id' => 0));
				}

				if ($kind === 'save' && $sql === 'graph_templates_graph') {
					return '0';
				}

				return null;
			};

			$verdict['result'] = change_graph_template(100, 5, true);
			$verdict['writes'] = writes();

			break;
		case 'resequence-empty-template':
			/* the template lost all of its items, the graph still has two */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'assoc' && strpos($sql, 'AND local_graph_id = 0') !== false) {
					return array();
				}

				if ($kind === 'assoc' && strpos($sql, 'WHERE local_graph_id = ?') !== false) {
					return array(
						array('id' => 1, 'local_graph_template_item_id' => 10),
						array('id' => 2, 'local_graph_template_item_id' => 11),
					);
				}

				return null;
			};

			/* a graph edit resequences outside a template sync */
			$_SESSION = array('sess_gt_repairs' => 0);

			$verdict['result']  = resequence_graphs(5, 100, true);
			$verdict['writes']  = writes();
			$verdict['repairs'] = $_SESSION['sess_gt_repairs'];

			break;
		case 'repairs-per-template':
			/* template 1 needs two repairs, template 2 none */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				$template = $params[0] ?? 0;

				if ($kind === 'cell' && strpos($sql, 'COUNT(*)') !== false) {
					return 1;
				}

				if ($kind === 'assoc' && strpos($sql, 'HAVING items') !== false) {
					return $template == 1 ? array(array('local_graph_id' => 100)) : array();
				}

				if ($kind === 'assoc' && strpos($sql, 'AND local_graph_id = 0') !== false) {
					return array(array('id' => 10, 'sequence' => 1));
				}

				if ($kind === 'assoc' && strpos($sql, 'WHERE local_graph_id = ?') !== false) {
					return array(
						array('id' => 1, 'local_graph_template_item_id' => 10),
						array('id' => 2, 'local_graph_template_item_id' => 10),
						array('id' => 3, 'local_graph_template_item_id' => 99),
					);
				}

				return null;
			};

			$_SESSION = array();

			retemplate_graphs(1, 0, true);
			$verdict['first'] = $_SESSION['sess_gt_repairs'];

			retemplate_graphs(2, 0, true);
			$verdict['second'] = $_SESSION['sess_gt_repairs'];

			break;
		case 'data-source-exists-null-concat':
			/* the snmp_query_graph has no rrd mappings, so GROUP_CONCAT is NULL */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return $kind === 'cell' && strpos($sql, 'GROUP_CONCAT') !== false ? 'SQL NULL' : null;
			};

			$data_template = array('id' => 3, 'data_source_name' => 'traffic_in');
			$snmp_query    = array('snmp_query_id' => 1, 'snmp_query_graph_id' => 2, 'snmp_index' => '1');

			$verdict['result'] = data_source_exists(5, 1, $data_template, $snmp_query);

			break;
		case 'trace-without-previous':
			/* the existence check fails with data source tracing enabled */
			$GLOBALS['options']['data_source_trace'] = 'on';

			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'cell' && strpos($sql, 'FROM graph_templates') !== false) {
					return 5;
				}

				if ($kind === 'assoc' && strpos($sql, 'FROM data_template AS dt') !== false) {
					return array(array('id' => 3, 'name' => 'Traffic', 'data_source_name' => 'traffic_in'));
				}

				if ($kind === 'row' && strpos($sql, 'SELECT dl.*') !== false) {
					return false;
				}

				if ($kind === 'row' && strpos($sql, 'local_data_id = 0') !== false) {
					return array('id' => 40, 'name' => 'Template', 'active' => 'on', 'rrd_step' => 300, 't_name' => '', 't_active' => '', 't_rrd_step' => '');
				}

				if ($kind === 'save' && $sql === 'graph_local') {
					return 100;
				}

				if ($kind === 'save' && $sql === 'data_local') {
					return 200;
				}

				return null;
			};

			$suggested = array();
			$result    = create_complete_graph_from_template(5, 1, array(), $suggested);

			$verdict['local_data_id'] = $result['local_data_id'] ?? null;

			break;
		case 'push-out-missing-rows':
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return null;
			};

			$verdict['graph'] = push_out_graph(404);
			$verdict['item']  = push_out_graph_item(404);
			$verdict['writes'] = writes();

			break;
		case 'create-graph-data-save-fails':
			/* the graph row is created, its graph_templates_graph row is not */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'cell' && strpos($sql, 'FROM graph_templates') !== false) {
					return 5;
				}

				if ($kind === 'assoc' && strpos($sql, 'FROM data_template AS dt') !== false) {
					return array(array('id' => 3, 'name' => 'Traffic', 'data_source_name' => 'traffic_in'));
				}

				if ($kind === 'row' && strpos($sql, 'local_graph_id = 0') !== false) {
					return array('id' => 60, 'graph_template_id' => 5, 'title' => 'T', 't_title' => '');
				}

				if ($kind === 'save' && $sql === 'graph_local') {
					return 100;
				}

				if ($kind === 'save' && $sql === 'graph_templates_graph') {
					return '0';
				}

				return null;
			};

			$suggested = array();
			$verdict['result'] = create_complete_graph_from_template(5, 1, array(), $suggested);
			$verdict['writes'] = writes();

			break;
		case 'create-without-template-graph-row':
			/* the graph template has no graph row, creation goes on as it always did */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				if ($kind === 'cell' && strpos($sql, 'FROM graph_templates') !== false) {
					return 5;
				}

				if ($kind === 'assoc' && strpos($sql, 'FROM data_template AS dt') !== false) {
					return array(array('id' => 3, 'name' => 'Traffic', 'data_source_name' => 'traffic_in'));
				}

				if ($kind === 'row' && strpos($sql, 'local_data_id = 0') !== false) {
					return array('id' => 40, 'name' => 'Template', 'active' => 'on', 'rrd_step' => 300, 't_name' => '', 't_active' => '', 't_rrd_step' => '');
				}

				if ($kind === 'save' && $sql === 'graph_local') {
					return 100;
				}

				if ($kind === 'save' && $sql === 'data_local') {
					return 200;
				}

				return null;
			};

			$suggested = array();
			$result    = create_complete_graph_from_template(5, 1, array(), $suggested);

			$verdict['local_graph_id'] = $result['local_graph_id'] ?? null;
			$verdict['local_data_id']  = $result['local_data_id'] ?? null;
			$verdict['change']         = change_graph_template(100, 5, true);

			break;
		case 'verify-data-input-missing':
			/* the whitelist names a data input method that is not installed */
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return null;
			};

			$verdict['result'] = verify_data_input('0123456789abcdef', '<path_cacti>/scripts/x.php');

			break;
		case 'verify-data-input-found':
			$GLOBALS['answer'] = function ($kind, $sql, $params) {
				return $kind === 'row' ? array('id' => 4, 'name' => 'X', 'input_string' => 'a.php') : null;
			};

			$verdict['same']    = verify_data_input('0123456789abcdef', 'a.php');
			$verdict['changed'] = verify_data_input('0123456789abcdef', 'b.php');

			break;
		default:
			throw new RuntimeException('unknown scenario ' . $scenario);
	}
} catch (Throwable $e) {
	$verdict['error'] = get_class($e) . ': ' . $e->getMessage();
}

@unlink($library . '/data_query.php');
@rmdir($library);

print json_encode($verdict);
