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
 * Runs the unchanged code that names graphs, devices, trees and tree items on
 * the graph pages, for a user who may view only some of them, and prints what
 * it shows. The user may view graph 7, devices 2 and the tree 4, and in tree 4
 * only branch 21 holds something the user may view. The user is also allowed
 * tree 5, which is not published.
 *
 *   graph_page  - graph.php up to its page header
 *   nav_graph   - the graph title in the navigation of graph.php
 *   nav_tree    - the tree title draw_navigation_text() adds for a tree node
 *   tree_item   - is_tree_item_allowed() for each item in "ids"
 *   host_filter - the autocomplete Device filter
 *   search      - the tree search of graph_view.php
 *   pane_heading - the branches the tree pane names above a device
 *   location_filter - the Location filter, "where" is its SQL condition
 *   report_sites - the Site choices of a report item, "site_id" the saved site
 *   device_header - the device a console page names for the host_id request
 *                   variable, "page" is graphs, graph_edit, data_sources,
 *                   ds_edit or data_debug; "data_local_host" is the device of
 *                   the data source ds_edit opens
 *   no_view     - graph_view.php for a user without any graph view
 *
 *   php PermissionDisclosureProbe.php '{"mode":"...","request":{...}}'
 */

namespace CactiPermissionDisclosureProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('scenario' => $scenario, 'headers' => array(), 'events' => array(), 'device_wheres' => array(), 'calls' => 0);
$GLOBALS['config'] = array('url_path' => '/cacti/');

$GLOBALS['fixture'] = array(
	'graphs'   => array(7),
	'devices'  => array(2),
	'trees'    => array(4, 5),
	'branches' => array(21),
	'hosts'    => array(1 => 'Local Linux Machine', 2 => 'valma01', 65 => 'ascender'),
	'sites'    => array(1 => 1, 2 => 1, 65 => 2),
	'locations' => array(1 => '', 2 => 'Allowed room', 65 => 'Secret room'),
	'site_names' => array(1 => 'Site', 2 => 'Other site'),
	'names'    => array(1 => 'Default Tree', 4 => 'r3p_tree', 5 => 'Draft tree'),
	'items'    => array(
		3  => array('graph_tree_id' => 1, 'parent' => 0,  'host_id' => 1, 'site_id' => 0, 'title' => ''),
		20 => array('graph_tree_id' => 4, 'parent' => 0,  'host_id' => 0, 'site_id' => 0, 'title' => 'r3p_secret_branch'),
		21 => array('graph_tree_id' => 4, 'parent' => 0,  'host_id' => 0, 'site_id' => 0, 'title' => 'Visible branch'),
		22 => array('graph_tree_id' => 4, 'parent' => 21, 'host_id' => 2, 'site_id' => 0, 'title' => ''),
		25 => array('graph_tree_id' => 4, 'parent' => 0,  'host_id' => 0, 'site_id' => 0, 'title' => 'r3p_hostbranch'),
		26 => array('graph_tree_id' => 4, 'parent' => 25, 'host_id' => 1, 'site_id' => 0, 'title' => ''),
		30 => array('graph_tree_id' => 4, 'parent' => 21, 'host_id' => 0, 'site_id' => 1, 'title' => ''),
		31 => array('graph_tree_id' => 4, 'parent' => 20, 'host_id' => 0, 'site_id' => 2, 'title' => ''),
		50 => array('graph_tree_id' => 5, 'parent' => 0,  'host_id' => 2, 'site_id' => 0, 'title' => ''),
	),
);

/* more items of tree 4 a scenario adds, keyed by id */
foreach ($scenario['items'] ?? array() as $id => $item) {
	$GLOBALS['fixture']['items'][(int) $id] = $item + array('graph_tree_id' => 4, 'host_id' => 0, 'site_id' => 0, 'title' => '');
}

$_SESSION = array('sess_user_id' => 5);
$_SERVER['REQUEST_URI'] = '/cacti/graph_view.php';

function scenario($name, $default = null) {
	return $GLOBALS['probe']['scenario'][$name] ?? $default;
}

function is_graph_allowed($id) {
	return in_array((int) $id, $GLOBALS['fixture']['graphs'], true);
}

/* like get_allowed_devices(), nothing is allowed without a session user */
function is_device_allowed($id) {
	return isset($_SESSION['sess_user_id']) && in_array((int) $id, $GLOBALS['fixture']['devices'], true);
}

function is_tree_allowed($id) {
	return in_array((int) $id, $GLOBALS['fixture']['trees'], true);
}

function is_tree_branch_empty($tree_id, $parent = 0) {
	return !in_array((int) $parent, $GLOBALS['fixture']['branches'], true);
}

function is_view_allowed($view) {
	return scenario('view', true);
}

function get_simple_graph_perms($user_id) {
	$GLOBALS['probe']['calls']++;

	return scenario('simple', false);
}

function get_simple_device_perms($user_id) {
	$GLOBALS['probe']['calls']++;

	return scenario('simple', false);
}

function get_allowed_graphs($sql_where = '') {
	$GLOBALS['probe']['calls']++;

	preg_match_all('/\d+/', $sql_where, $ids);

	return array_map(function ($id) {
		return array('local_graph_id' => $id);
	}, array_values(array_intersect(array_map('intval', $ids[0]), $GLOBALS['fixture']['graphs'])));
}

function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '') {
	$GLOBALS['probe']['calls']++;
	$GLOBALS['probe']['device_wheres'][] = $sql_where;

	if ($sql_where == '') {
		return array_map(function ($id) {
			return array('id' => $id, 'site_id' => $GLOBALS['fixture']['sites'][$id]);
		}, $GLOBALS['fixture']['devices']);
	}

	if (strpos($sql_where, 'LIKE') !== false) {
		return scenario('site_devices', array());
	}

	preg_match('/^h\.(id|site_id) IN\(([0-9,]+)\)$/', $sql_where, $match);

	$rows = array();

	foreach ($GLOBALS['fixture']['devices'] as $id) {
		if (in_array($match[1] == 'id' ? $id : $GLOBALS['fixture']['sites'][$id], array_map('intval', explode(',', $match[2])), true)) {
			$rows[] = array('id' => $id, 'site_id' => $GLOBALS['fixture']['sites'][$id]);
		}
	}

	return $rows;
}

function get_allowed_sites($sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0, $site_id = 0) {
	/* site 1 holds the allowed device 2 */
	return $site_id == 1 || $site_id == 0 ? array(array('id' => 1, 'name' => 'Site')) : array();
}

function auth_valid_user($user_id) {
	return true;
}

function get_graph_title($id) {
	return 'Graph title ' . $id;
}

function get_current_page() {
	return scenario('page', 'graph_view.php');
}

function get_selected_theme() {
	return 'modern';
}

function read_config_option($name) {
	return array('autocomplete_enabled' => 1, 'auth_method' => scenario('auth_method', '1'))[$name] ?? '';
}

function api_plugin_hook_function($name, $data = null) {
	return $data;
}

function isset_request_var($name) {
	return isset($GLOBALS['probe']['scenario']['request'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['probe']['scenario']['request'][$name]);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['probe']['scenario']['request'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return get_request_var($name, $default);
}

function get_filter_request_var($name, $filter = 0, $options = array()) {
	return get_request_var($name);
}

function input_validate_input_number($value) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function strip_domain($value) {
	return $value;
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function db_qstr($value) {
	return "'" . addslashes((string) $value) . "'";
}

function db_fetch_row_prepared($sql, $params = array()) {
	$GLOBALS['probe']['calls']++;

	$item = $GLOBALS['fixture']['items'][(int) $params[0]] ?? array();

	return cacti_sizeof($item) ? array('id' => (int) $params[0]) + $item : array();
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$GLOBALS['probe']['calls']++;

	$id = (int) ($params[0] ?? 0);

	if (strpos($sql, 'FROM graph_tree_items') !== false) {
		return $GLOBALS['fixture']['items'][$id]['graph_tree_id'] ?? false;
	}

	if (strpos($sql, 'COUNT(*) FROM graph_tree') !== false) {
		return isset($GLOBALS['fixture']['names'][$id]) && $id != 5 ? 1 : 0;
	}

	if (strpos($sql, 'FROM sites') !== false) {
		return array(1 => 'Site', 2 => 'Other site')[$id] ?? false;
	}

	if (strpos($sql, 'FROM graph_tree') !== false) {
		return $GLOBALS['fixture']['names'][$id] ?? false;
	}

	/* the Data Source Troubleshooter names the device with its hostname */
	if (strpos($sql, 'CONCAT(description') !== false) {
		return isset($GLOBALS['fixture']['hosts'][$id]) ? $GLOBALS['fixture']['hosts'][$id] . ' ( host' . $id . ' )' : false;
	}

	if (strpos($sql, 'FROM host') !== false) {
		return $GLOBALS['fixture']['hosts'][$id] ?? false;
	}

	if (strpos($sql, 'FROM graph_templates_graph') !== false) {
		return in_array($id, array(1, 7), true) ? $id : false;
	}

	return false;
}

/* answers the device location and site list queries from the fixture */
function db_fetch_assoc($sql) {
	$GLOBALS['probe']['calls']++;

	if (strpos($sql, 'FROM sites') !== false) {
		$rows = array();

		foreach ($GLOBALS['fixture']['site_names'] as $id => $name) {
			if (!preg_match('/id IN \(([0-9, ]+)\)/', $sql, $in) || in_array($id, array_map('intval', explode(',', $in[1])), true)) {
				$rows[] = array('id' => $id, 'name' => $name);
			}
		}

		return $rows;
	}

	$locations = array();

	foreach ($GLOBALS['fixture']['locations'] as $id => $location) {
		if (preg_match('/id IN \(([0-9, ]+)\)/', $sql, $in) && !in_array($id, array_map('intval', explode(',', $in[1])), true)) {
			continue;
		}

		if (preg_match("/site_id = '?([0-9]+)/", $sql, $site) && $GLOBALS['fixture']['sites'][$id] != $site[1]) {
			continue;
		}

		$locations[$location] = array('location' => $location);
	}

	ksort($locations);

	return array_values($locations);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$GLOBALS['probe']['calls']++;

	if (strpos($sql, 'LEFT JOIN host') !== false) {
		return scenario('matches', array());
	}

	$items = array();

	foreach ($GLOBALS['fixture']['items'] as $id => $item) {
		if (in_array($item['graph_tree_id'], $params)) {
			$items[] = array('id' => $id, 'local_graph_id' => $item['local_graph_id'] ?? 0) + $item;
		}
	}

	return $items;
}

function header($header) {
	$GLOBALS['probe']['headers'][] = $header;
}

function top_graph_header() {
	$GLOBALS['probe']['events'][] = 'top_graph_header';
}

function bottom_footer() {
	$GLOBALS['probe']['events'][] = 'bottom_footer';
}

ob_start();

register_shutdown_function(static function () : void {
	$output = (string) ob_get_clean();

	print json_encode(array(
		'output'        => $GLOBALS['probe']['result'] ?? $output,
		'headers'       => $GLOBALS['probe']['headers'],
		'events'        => $GLOBALS['probe']['events'],
		'device_wheres' => $GLOBALS['probe']['device_wheres'],
		'calls'         => $GLOBALS['probe']['calls'],
	), JSON_THROW_ON_ERROR);
});

switch ($scenario['mode']) {
	case 'graph_page':
		\cacti_fixture_source_block($root . '/graph.php', __NAMESPACE__, '/^(\$local_graph_id = db_fetch_cell_prepared.*?^top_graph_header\(\);\n)/ms');

		break;
	case 'nav_graph':
		\cacti_fixture_source_function($root . '/lib/functions.php', 'resolve_navigation_variables', __NAMESPACE__);

		$GLOBALS['probe']['result'] = resolve_navigation_variables('|current_graph_title|');

		break;
	case 'nav_tree':
		\cacti_fixture_source_function($root . '/lib/auth.php', 'is_tree_item_allowed', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/lib/functions.php', 'resolve_navigation_variables', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/lib/functions.php', 'draw_navigation_text', __NAMESPACE__);

		$GLOBALS['navigation'] = array(
			'graph_view.php:tree'    => array('title' => 'Tree Mode', 'mapping' => '', 'level' => '0'),
			'auth_profile.php:edit'  => array('title' => 'User Profile (Edit)', 'mapping' => '', 'level' => '0'),
		);

		$GLOBALS['probe']['result'] = draw_navigation_text('title');

		break;
	case 'tree_item':
		\cacti_fixture_source_function($root . '/lib/auth.php', 'is_tree_item_allowed', __NAMESPACE__);

		$GLOBALS['probe']['result'] = array();

		foreach (scenario('ids') as $id) {
			$GLOBALS['probe']['result'][$id] = is_tree_item_allowed($id);
		}

		break;
	case 'host_filter':
		\cacti_fixture_source_function($root . '/lib/html.php', 'html_host_filter', __NAMESPACE__);

		html_host_filter();

		break;
	case 'search':
		\cacti_fixture_source_function($root . '/graph_view.php', 'get_matching_nodes', __NAMESPACE__);
		\cacti_fixture_source_function($root . '/graph_view.php', 'get_matching_nodes_visible', __NAMESPACE__);

		get_matching_nodes();

		break;
	case 'pane_host':
		$vars = \cacti_fixture_source_block($root . '/lib/html_tree.php', __NAMESPACE__, '/^(\t\/\* the tree root shows no device or site.*?^\t\}\n)/ms', array('leaf_id' => 21, 'host_name' => ''));

		$GLOBALS['probe']['result'] = $vars['host_name'];

		break;
	case 'pane_heading':
		/* a walk that does not end fails soon */
		set_time_limit(5);

		$leaf = db_fetch_row_prepared('', array(scenario('id')));
		$vars = \cacti_fixture_source_block($root . '/lib/html_tree.php', __NAMESPACE__, '/^(\tif \(cacti_sizeof\(\$leaf\) && \$leaf\[\'parent\'\] != 0\) \{\n.*?^\t\}\n)/ms', array('leaf_id' => scenario('id'), 'leaf' => $leaf, 'leaf_type' => 'host', 'leaf_names' => array()));

		$GLOBALS['probe']['result'] = $vars['leaf_names'];

		break;
	case 'pane_site':
		$vars = \cacti_fixture_source_block($root . '/lib/html_tree.php', __NAMESPACE__, '/^(\tif \([^\n]*get_request_var\(\'site_id\'\) > 0 && \$site_name == .*?^\t\}\n)/ms', array('leaf_id' => 21, 'site_name' => '', 'total_rows' => 0));

		$GLOBALS['probe']['result'] = $vars['site_name'];

		break;
	case 'location_filter':
		\cacti_fixture_source_function($root . '/lib/functions.php', 'array_rekey', __NAMESPACE__);

		if (strpos(file_get_contents($root . '/lib/auth.php'), 'function get_allowed_locations(') !== false) {
			\cacti_fixture_source_function($root . '/lib/auth.php', 'get_allowed_locations', __NAMESPACE__);
		}

		\cacti_fixture_source_function($root . '/lib/html.php', 'html_location_filter', __NAMESPACE__);

		html_location_filter('', '', scenario('where', ''));

		break;
	case 'report_sites':
		\cacti_fixture_source_function($root . '/lib/html_reports.php', 'reports_item_sites', __NAMESPACE__);

		$GLOBALS['probe']['result'] = reports_item_sites(scenario('site_id', 0));

		break;
	case 'device_header':
		if (strpos(file_get_contents($root . '/lib/auth.php'), 'function get_allowed_device_description(') !== false) {
			\cacti_fixture_source_function($root . '/lib/auth.php', 'get_allowed_device_description', __NAMESPACE__);
		}

		$blocks = array(
			'graphs'       => array('/graphs.php', '/^(\tif \(get_request_var\(\'local_graph_ids\'\) != \'\'\) \{\n\t\t\$header = .*?^\t\}\n)/ms', 'header'),
			'data_sources' => array('/data_sources.php', '/^(\tif \(get_request_var\(\'host_id\'\) == -1\) \{\n\t\t\$header = __\(\'Data Sources.*?^\t\}\n)/ms', 'header'),
			'data_debug'   => array('/data_debug.php', '/^(\tif \(get_request_var\(\'host_id\'\) > 0.*?^\t\}\n)/ms', 'hostname'),
			'ds_edit'      => array('/data_sources.php', '/^(\tif \(get_request_var\(\'host_id\'\) > 0\) \{\n\t\t\$hostDescription = .*?^\t\}\n)/ms', 'hostDescription'),
		);

		if (scenario('no_session')) {
			$_SESSION = array();
		}

		if (scenario('page') == 'graph_edit') {
			/* the Device field of the graph form, with the requested device */
			if (!preg_match('/^\t\t\t\'id\' => \$host_id,\n\t\t\t\'value\' => (.*?),\n\t\t\t\),$/m', file_get_contents($root . '/graphs.php'), $field)) {
				throw new \RuntimeException('Cannot locate the Device field of graph_edit()');
			}

			$temporary = tempnam(sys_get_temp_dir(), 'cacti-device-field-');
			file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . '; return ' . $field[1] . ';');

			try {
				$GLOBALS['probe']['result'] = (static function ($host_id) use ($temporary) {
					return require $temporary;
				})((int) get_request_var('host_id'));
			} finally {
				unlink($temporary);
			}

			break;
		}

		[$file, $pattern, $variable] = $blocks[scenario('page')];

		$locals = scenario('data_local_host') === null ? array() : array('data_local' => array('host_id' => scenario('data_local_host')));

		$GLOBALS['probe']['result'] = \cacti_fixture_source_block($root . $file, __NAMESPACE__, $pattern, $locals)[$variable];

		break;
	case 'no_view':
		\cacti_fixture_source_block($root . '/graph_view.php', __NAMESPACE__, "/^case '':\\n(.*?)^\\tbreak;\$/ms");

		break;
}
