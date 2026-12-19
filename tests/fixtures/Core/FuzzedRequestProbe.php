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
 * Runs one unchanged page block or function with the request found by fuzzing
 * the web UI, and prints what it did as JSON: the page output, the messages,
 * headers and statements, and the variables it left. The real request helpers
 * of lib/html_utility.php and lib/html_validate.php are loaded, so a value
 * they refuse ends the request with the Validation Error page, as in Cacti.
 *
 *   php FuzzedRequestProbe.php '{"case":"graph_image","request":{"image_format":["svg"]}}'
 */

/* the page code runs in this namespace, so it can be given its own header() */
namespace FuzzedRequestProbe {
	function header($header, $replace = true, $code = 0) {
		\probe_record('headers', $header);
	}

	class Differ {
		public function __construct($old, $new, $options) {
		}
	}

	class RendererFactory {
		public static function make($type) {
			return new class {
				public function render($differ) {
					return 'difference';
				}
			};
		}
	}

	class CactiSecureHeaders {
		public static function getNonceAttribute() {
			return '';
		}
	}
}

namespace {
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root   = dirname(__DIR__, 3);
$config = array('base_path' => $root);

define('CACTI_CLI', true);

require $root . '/include/global_constants.php';
require $root . '/lib/html_utility.php';
require $root . '/lib/html_validate.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array(
	'scenario' => $scenario,
	'messages' => array(),
	'headers'  => array(),
	'queries'  => array(),
	'log'      => array(),
	'calls'    => array(),
	'warnings' => array(),
	'result'   => null,
	'finished' => false,
);

/* a fuzzed request must not reach code that warns about the value it was given */
set_error_handler(static function ($errno, $message) {
	$GLOBALS['probe']['warnings'][] = $message;

	return true;
});

$_REQUEST = $scenario['request'] ?? array();
$_SESSION = $scenario['session'] ?? array();

function probe_record($kind, $value) {
	$GLOBALS['probe'][$kind][] = $value;
}

function read_config_option($name, $force = false) {
	return $GLOBALS['probe']['scenario']['config'][$name] ?? '';
}

function cacti_sizeof($value) {
	return is_array($value) || $value instanceof Countable ? count($value) : 0;
}

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES);
}

function html_escape($text) {
	return htmlspecialchars((string) $text, ENT_QUOTES);
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	probe_record('log', $environ . ': ' . $message);
}

function cacti_debug_backtrace($entry = '', $html = false, $record = true, $limit = 0, $skip = 0) {
}

function get_client_addr() {
	return '192.0.2.1';
}

function bottom_footer() {
}

function csrf_require_post() {
}

function raise_message($id, $message = '', $level = 0) {
	probe_record('messages', $id);
}

function raise_message_javascript($title, $header, $message) {
	probe_record('messages', $header);
}

function cacti_header($location) {
	probe_record('headers', 'cacti_header: ' . $location);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	probe_record('queries', array(preg_replace('/\s+/', ' ', trim($sql)), $params));

	return $GLOBALS['probe']['scenario']['cell'] ?? false;
}

function db_fetch_row_prepared($sql, $params = array()) {
	probe_record('queries', array(preg_replace('/\s+/', ' ', trim($sql)), $params));

	if (isset($GLOBALS['probe']['scenario']['rows'])) {
		return $GLOBALS['probe']['scenario']['rows'][$params[0]] ?? array();
	}

	return $GLOBALS['probe']['scenario']['row'] ?? array();
}

function get_associated_rras($local_graph_id, $sql_where = '') {
	probe_record('calls', array('get_associated_rras', $local_graph_id, $sql_where));

	return $GLOBALS['probe']['scenario']['all_rras'] ?? array();
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	probe_record('queries', array(preg_replace('/\s+/', ' ', trim($sql)), $params));

	return $GLOBALS['probe']['scenario']['assoc'] ?? array();
}

function get_simple_device_perms($user_id) {
	probe_record('calls', array('get_simple_device_perms', $user_id));

	return $GLOBALS['probe']['scenario']['simple_perms'] ?? true;
}

function get_allowed_locations($sql_where = '', $user_id = 0) {
	return $GLOBALS['probe']['scenario']['allowed_locations'] ?? array();
}

function api_plugin_hook_function($name, $data = null) {
	return $data;
}

function api_networks_save($post) {
	probe_record('calls', 'api_networks_save');

	return 0;
}

function api_device_save(...$args) {
	probe_record('calls', array('api_device_save', 'hostname' => $args[3]));

	return false;
}

function form_snmp_secret_value($field_name, $table, $record_id) {
	return (string) get_nfilter_request_var($field_name);
}

function validate_relative_path_within($file, $base) {
	return $GLOBALS['probe']['scenario']['path'];
}

function package_file_get_contents($file, &$listed_name = null) {
	/* the package lists the file, as package_diff_file() reads only such a file */
	$listed_name = 'scripts/fuzzed.php';

	return "new\nfile";
}

function get_repo_manifest_file($location) {
	return json_encode(array('manifest' => array(1 => array('filename' => 'one.xml.gz', 'name' => 'One'))));
}

function get_repo_file($location, $filename, $cache = true) {
	probe_record('calls', 'get_repo_file ' . $filename);

	return false;
}

function import_display_package_data($templates, $files, $package_name, $filename, $data) {
	probe_record('calls', 'import_display_package_data');
}

ob_start();

register_shutdown_function(static function () : void {
	$GLOBALS['probe']['output'] = ob_get_clean();

	unset($GLOBALS['probe']['scenario']);

	print json_encode($GLOBALS['probe'], JSON_PARTIAL_OUTPUT_ON_ERROR);
});

/* runs the top-level block of $file that group 1 of $pattern selects */
function probe_block($file, $pattern, $locals = array()) {
	return cacti_fixture_source_block($GLOBALS['root'] . '/' . $file, 'FuzzedRequestProbe', $pattern, $locals);
}

/* loads and runs an unchanged function of $file */
function probe_function($file, $function, ...$args) {
	cacti_fixture_source_function($GLOBALS['root'] . '/' . $file, $function, 'FuzzedRequestProbe');

	return ('FuzzedRequestProbe\\' . $function)(...$args);
}

$image_format = '/^(\/\/ Determine the graph type of the output\n.*?^\$graph_data_array\[\'image_format\'\] = \$gtype;)$/ms';
$validation   = '/^(\/\* =+ input validation =+ \*\/\n.*?\n\/\* =+ \*\/)$/ms';

switch ($scenario['case']) {
	case 'graph_image':
	case 'graph_json':
		$vars   = probe_block($scenario['case'] . '.php', $image_format, array('gtype' => 'png', 'graph_data_array' => array()));
		$result = $vars['graph_data_array']['image_format'];

		break;
	case 'graph_input':
	case 'graph_realtime_input':
		probe_block($scenario['case'] == 'graph_input' ? 'graph.php' : 'graph_realtime.php', $validation);
		$result = 'validated';

		break;
	case 'graph_zoom':
		$vars   = probe_block('graph.php', '/^(\t\$now = time\(\);\n\n\t\/\* an empty graph_end.*?\n\t\}\n)(?=\n\t\/\* required for zoom out)/ms', array(
			'timespan'                      => -86400,
			'seconds_between_graph_updates' => 300,
			'max_timespan'                  => 31536000,
		));
		$result = array('end' => $vars['graph_end'] - $vars['now'], 'start' => $vars['graph_start'] - $vars['now']);

		break;
	case 'data_debug_view':
		$vars   = probe_block('data_debug.php', '/^(\t\t\$id = get_filter_request_var\(\'id\'\);\n\n\t\t\/\* only an existing Data Source can be debugged \*\/\n.*?\n\t\t\}\n)/ms');
		$result = $vars['id'];

		break;
	case 'global_scalar':
		probe_block('include/global.php', '/^(\tforeach \(array\(\'tab\', \'report\', \'id\', \'node\'\) as \$scalar_var\) \{\n.*?\n\t\}\n)/ms');
		$result = 'passed';

		break;
	case 'graph_preview':
		probe_block('graph_view.php', '/^(\tif \(isset_request_var\(\'external_id\'\)\) \{\n.*?\n\t\}\n)/ms');
		$result = $_REQUEST['host_id'] ?? null;

		break;
	case 'template_where':
		$result = probe_function('graph_view.php', 'graph_view_device_template_where');

		break;
	case 'site_locations':
		probe_function('host.php', 'get_site_locations');

		break;
	case 'host_save':
		probe_function('host.php', 'form_save');

		break;
	case 'network_save':
		probe_function('automation_networks.php', 'form_save');

		break;
	case 'package_diff':
		probe_function('package_import.php', 'package_diff_file');

		break;
	case 'package_details':
		probe_function('package_import.php', 'package_get_details');

		break;
	case 'field_edit':
		probe_function('data_input.php', 'field_edit');

		break;
	case 'cdef_edit':
		probe_function('cdef.php', 'cdef_edit');

		break;
	case 'group_edit':
		/* the page helpers the General tab of a new group draws with */
		function api_plugin_hook($name) {
		}
		function form_start($action) {
		}
		function html_start_box($title, ...$args) {
			print $title;
		}
		function draw_edit_form($form) {
		}
		function html_end_box(...$args) {
		}
		function form_save_button(...$args) {
		}
		function is_user_group_realm_allowed($realm, $group_id) {
			return false;
		}

		$config['url_path']     = '/cacti/';
		$fields_user_group_edit = array('name' => array('method' => 'textbox', 'value' => '|arg1:name|'));

		probe_function('user_group_admin.php', 'group_edit');

		break;
	case 'remove_confirm':
		/* a confirm dialog opened for an item that does not exist */
		function form_start($action) {
		}
		function html_start_box($title, ...$args) {
		}

		$GLOBALS['cdef_functions'] = array();

		probe_function($scenario['file'], $scenario['function']);

		break;
	case 'graph_zoom_rra':
		$vars   = probe_block('graph.php', '/^(\t\/\* a removed archive matches no archive.*?\n\t\$rra\[\'timespan\'\] = [^\n]*\n)/ms', array('rras' => $scenario['rras']));
		$result = $vars['rra'];

		probe_record('rra_id', get_request_var('rra_id'));

		break;
	case 'graph_zoom_graph':
		/* the graph is removed after the zoom page validated its id */
		probe_block('graph.php', '/^(\t\$graph = db_fetch_row_prepared\(\'SELECT gtg\.local_graph_id, width[^\n]*\n(?:\t\t[^\n]*\n)*\n\tif \(!cacti_sizeof\(\$graph\)\) \{\n\t\traise_message\(\'graph_not_found\'(?:(?!\n\t\}).)*\n\t\}\n\n\t\$graph_height[^\n]*\n)/ms');

		break;
	case 'field_remove':
		function db_execute_prepared($sql, $params = array()) {
			probe_record('queries', array(preg_replace('/\s+/', ' ', trim($sql)), $params));
		}
		function update_replication_crc($poller_id, $variable) {
		}

		$registered_cacti_names = array();

		probe_function('data_input.php', 'field_remove');

		break;
	case 'data_edit':
		function get_nonsystem_data_input($id) {
			return $id;
		}

		probe_function('data_input.php', 'data_edit');

		break;
	case 'redirect':
		$result = validate_redirect_url($_REQUEST['returnto'], 'index.php');

		break;
	case 'time_zone_ajax':
		/* the time zone autocomplete of the Site or Data Collector form */
		cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_time_zone_matches', 'FuzzedRequestProbe');

		probe_block($scenario['file'], '/^\tcase \'ajax_tz\':\n(.*?)\t\tbreak;\n/ms');

		break;
	case 'data_template_view_rrd':
		$vars   = probe_block('data_templates.php', '/^(\t\/\* fetch ALL rrd\'s for this data source \*\/\n.*?\n\t\/\* get more information about the rrd we chose \*\/\n\tif \(!isempty_request_var\(\'view_rrd\'\)\) \{\n.*?\n\t\}\n)/ms');
		$result = array('view_rrd' => get_request_var('view_rrd'), 'item' => $vars['template_rrd'] ?? null);

		break;
	case 'graph_template_item':
		$vars   = probe_block('graph_templates_items.php', '/^(\tif \(!isempty_request_var\(\'id\'\)\) \{\n\t\t\$template_item = .*?\n\t\}\n)(?=\n\t\/\* by default)/ms');
		$result = $vars['template_item'] ?? null;

		break;
	case 'cdef_item_type':
		$vars   = probe_block('cdef.php', '/^(\tif \(isset_request_var\(\'type_select\'\)\) \{\n.*?\n\t\/\* an unknown item type falls back.*?\n\t\}\n)/ms', array(
			'cdef'            => $scenario['cdef'] ?? array(),
			'cdef_item_types' => array(1 => 'Function', 2 => 'Operator', 4 => 'Special Data Source', 5 => 'Another CDEF', 6 => 'Custom String'),
		));
		$result = $vars['current_type'];

		break;
	case 'realtime_presets':
		/* the Presets choice of the realtime graph, with the graph_start the session kept */
		probe_block('graph_realtime.php', '/^(\t\t\t\t\tforeach \(\$realtime_window as \$interval => \$text\) \{\n.*?\n\t\t\t\t\t\}\n)/ms', array('realtime_window' => array(60 => '1 Minute', 300 => '5 Minutes')));

		break;
	case 'session_refresh':
		$vars   = probe_block('include/global_session.php', '/^(\/\* an empty refresh a request left in the session.*?\n\}\n)/ms', array('myrefresh' => array('seconds' => $scenario['seconds'])));
		$result = $vars['myrefresh']['seconds'];

		break;
	default:
		fwrite(STDERR, 'unknown case ' . $scenario['case'] . "\n");
		exit(1);
}

$GLOBALS['probe']['result']   = $result ?? null;
$GLOBALS['probe']['finished'] = true;
}
