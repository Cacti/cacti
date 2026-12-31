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
 * Runs the unchanged request functions of graphs_items.php, graphs.php and
 * data_sources.php, with the libraries they use, against a disposable MariaDB
 * database built from cacti.sql, and prints what the request did: the messages
 * and redirects, the Data Source of every Graph Item afterwards, the choices
 * of every list on the page, and the answer of the Data Source lookup.
 *
 *   php GraphItemDataSourceAccessMariaDb.php <user id> <page> <function> <json request> [<json options>]
 *
 * The functions are form_save and item_edit of graphs_items.php, form_save,
 * form_actions and graph_edit of graphs.php, form_actions and ds_edit of
 * data_sources.php, and of the page "lib" graph_item_inputs, which draws the
 * Graph Item Inputs of the Graph named by the request value id as the Graph
 * edit page does, and graph_item_lookup, which answers the Data Source lookup
 * of the Graph Item form as its action ajax_graph_items does. The options are
 * graph_auth_method (Permissive, 1, without it), auth_method (1), autocomplete
 * (0: the Graph Item page draws a list), theme (modern) and device_count_cache,
 * the number of permitted Devices that the row count cache of the user holds
 * when the request starts, whatever the user may view (none: no cached count).
 *
 *   PROCESS_DB_* or BOOST_DB_* (HOST, PORT, USER, PASSWORD)
 *
 * Device 2 is OTHER-DEVICE, device 3 OWN-DEVICE, device 6 OWN-DISABLED-DEVICE,
 * which is disabled, and device 4 REMOVED-DEVICE, which is marked as removed.
 * Data Source Item 131 is on device 3, 132 on device 2, 134 on device 4, 136
 * on device 6 and 133 has no Device. Item 150 belongs to a Data Template, and
 * there is no item 199 or 999.
 *
 * Graph 11 is on device 3 and holds item 201, which uses 131, item 202, which
 * uses 132, and item 203, which still uses 199. Graph 12 is on device 2. Graph
 * 13 is on device 3 and Graph 15 has no Device; both use Graph Template 7,
 * whose inputs 400 and 401 choose the Data Sources of their items 213 (131)
 * and 214 (132), and 215 (133) and 216 (132).
 *
 * User 1 may use everything. User 5 is denied by default, allowed devices 3
 * and 6 and graph 15, and hides disabled Devices. User 7 has the permissions
 * of user 5 through group 1 only. User 10 is allowed every Device but device
 * 2, and nothing else. User 12 is allowed graph 15 and no Device.
 */

/* the libraries call these without a namespace */
namespace {
	function __($text, ...$args) {
		return count($args) ? vsprintf($text, $args) : $text;
	}

	function __esc($text, ...$args) {
		return htmlspecialchars(__($text, ...$args), ENT_QUOTES);
	}

	function __n($singular, $plural, $number) {
		return $number == 1 ? $singular : $plural;
	}

	function __x($context, $text, ...$args) {
		return __($text, ...$args);
	}

	function api_plugin_hook($name) {
	}

	function api_plugin_hook_function($name, $data = null) {
		return $data;
	}

	final class CactiSecureHeaders {
		public static function getNonceAttribute() {
			return '';
		}
	}
}

namespace CactiGraphItemDataSourceAccess {
	if (PHP_SAPI !== 'cli' || $argc < 5) {
		exit(2);
	}

	$root = dirname(__DIR__, 3);

	chdir($root);

	/* the pages name the class from this namespace */
	class_alias('CactiSecureHeaders', __NAMESPACE__ . '\\CactiSecureHeaders');

	/* the parts of the pages around the request, which the checks do not use */
	function header($line) {
		$GLOBALS['out']['headers'][] = $line;
	}

	function top_header() {
	}

	function bottom_footer() {
	}

	function csrf_require_post() {
	}

	function get_rrdtool_version() {
		return '1.7.2';
	}

	/* the Graph Item Inputs of a Graph, as graph_edit() of graphs.php draws them */
	function graph_item_inputs() {
		$graph = db_fetch_row_prepared('SELECT graph_template_id FROM graph_local WHERE id = ?', array(get_request_var('id')));

		draw_nontemplated_fields_graph_item($graph['graph_template_id'], get_request_var('id'), '|field|_|id|', 'Graph Item Fields', true, 'false');
	}

	/* the Data Source lookup of the Graph Item form, as the action ajax_graph_items of graphs_items.php answers it */
	function graph_item_lookup() {
		get_allowed_ajax_graph_items(true, '');
	}

	require $root . '/tests/Helpers/RequestCoverage.php';
	require $root . '/tests/Helpers/LifecycleDatabase.php';
	require $root . '/tests/Helpers/SourceSlice.php';
	require $root . '/include/vendor/autoload.php';
	require $root . '/include/global_constants.php';
	require $root . '/lib/database.php';
	require $root . '/lib/functions.php';
	require $root . '/lib/auth.php';
	require $root . '/lib/html_utility.php';
	require $root . '/lib/html_validate.php';
	require $root . '/lib/html.php';
	require $root . '/lib/html_form.php';
	require $root . '/lib/html_form_template.php';
	require $root . '/lib/template.php';
	require $root . '/lib/variables.php';
	require $root . '/lib/graph_template_input.php';

	$pages = array(
		'graphs_items' => array('form_save', 'item_edit'),
		'graphs'       => array('form_save', 'form_actions', 'graph_edit'),
		'data_sources' => array('form_actions', 'ds_edit'),
		'lib'          => array('graph_item_inputs', 'graph_item_lookup'),
	);

	if (!isset($pages[$argv[2]]) || !in_array($argv[3], $pages[$argv[2]], true)) {
		exit(2);
	}

	$options = json_decode($argv[5] ?? '{}', true) + array('graph_auth_method' => 1, 'auth_method' => 1, 'autocomplete' => 0, 'theme' => 'modern', 'device_count_cache' => null);
	$logfile = tempnam(sys_get_temp_dir(), 'cacti-graph-item-access-');

	/* the field descriptions are purified; keep that cache out of the source tree */
	$config          = array('is_web' => false, 'poller_id' => 1, 'base_path' => $root, 'include_path' => $root . '/include', 'url_path' => '/', 'cacti_server_os' => 'unix', 'purifier_cache_path' => $logfile);
	$no_http_headers = true;
	/* read_default_user_setting() walks this; the fixture does not load include/global_settings.php */
	$settings_user = array();
	$graph_actions = array(5 => 'Change Device');
	$ds_actions    = array(3 => 'Change Device');

	$GLOBALS['out'] = array('messages' => array(), 'headers' => array());

	/* a request that ends in a redirect exits, so report on shutdown, before the database is dropped */
	register_shutdown_function(static function () use ($logfile) : void {
		/* nothing to report when the database could not be set up */
		if (!isset($GLOBALS['db'])) {
			return;
		}

		$page  = (string) ob_get_clean();
		$db    = $GLOBALS['db'];
		$error = error_get_last();

		/* the error is on the error output already */
		if ($error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR))) {
			return;
		}

		$GLOBALS['out']['messages'] = array_keys($_SESSION['sess_messages'] ?? array());
		$GLOBALS['out']['items']    = array();

		foreach ($db->query('SELECT id, task_item_id FROM graph_templates_item WHERE local_graph_id > 0 ORDER BY id') as $item) {
			$GLOBALS['out']['items'][$item['id']] = (int) $item['task_item_id'];
		}

		if (preg_match_all("/<select[^>]*\bid='([^']+)'[^>]*>(.*?)<\/select>/s", $page, $lists, PREG_SET_ORDER)) {
			foreach ($lists as $list) {
				preg_match_all('/<option[^>]*>([^<]*)<\/option>/', $list[2], $choices);

				$GLOBALS['out']['lists'][$list[1]] = array_map('html_entity_decode', $choices[1]);
			}
		}

		if (preg_match('/Data Sources \[[^\]]*\]/', $page, $title)) {
			$GLOBALS['out']['title'] = $title[0];
		}

		/* the lookup answers with a JSON list */
		$lookup = json_decode($page, true);

		if (is_array($lookup)) {
			$GLOBALS['out']['lookup'] = array_column($lookup, 'label');
		}

		/* a failed statement is logged and not thrown, so a log entry fails the request */
		$log = trim((string) file_get_contents($logfile));

		unlink($logfile);

		if ($log !== '') {
			fwrite(STDERR, $log . PHP_EOL);

			exit(1);
		}

		print json_encode($GLOBALS['out']);
	});

	$db = lifecycle_db_open($root, array(
		'settings', 'settings_user', 'settings_user_group', 'user_auth', 'user_auth_perms', 'user_auth_group', 'user_auth_group_members',
		'user_auth_group_perms', 'user_auth_row_cache', 'host', 'host_template', 'sites', 'graph_local', 'graph_templates', 'graph_templates_graph',
		'graph_templates_item', 'graph_template_input', 'graph_template_input_defs', 'graph_tree', 'data_local', 'data_template',
		'data_template_data', 'data_template_rrd',
	));

	require $root . '/include/global_arrays.php';
	require $root . '/include/global_form.php';

	/* the Data Source field is the one the checks are about; the other fields list colors, CDEFs and the like */
	$struct_graph_item = array_intersect_key($struct_graph_item, array('task_item_id' => true, 'alpha' => true));

	$set = $db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)');

	foreach (array('auth_method' => $options['auth_method'], 'graph_auth_method' => $options['graph_auth_method'], 'autocomplete_enabled' => $options['autocomplete'],
		'selected_theme' => $options['theme'], 'path_cactilog' => $logfile) as $name => $value) {
		$set->execute(array($name, $value));
	}

	$db->exec("INSERT INTO user_auth (id, username, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
		(1, 'admin', 'on', 1, 1, 1, 1), (5, 'operator', 'on', 2, 2, 2, 2), (7, 'grouped', 'on', 2, 2, 2, 2), (10, 'excepted', 'on', 2, 2, 1, 2),
		(12, 'nodevice', 'on', 2, 2, 2, 2)");
	$db->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (5, 3, 3), (5, 6, 3), (5, 15, 1), (10, 2, 3), (12, 15, 1)');
	$db->exec("INSERT INTO user_auth_group (id, name, description, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
		(1, 'operators', 'operators', 'on', 2, 2, 2, 2)");
	$db->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 7)');
	$db->exec('INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (1, 3, 3), (1, 6, 3), (1, 15, 1)');
	$db->exec("INSERT INTO settings_user (user_id, name, value) VALUES (5, 'hide_disabled', 'on')");

	$db->exec("INSERT INTO host (id, description, hostname, disabled, deleted) VALUES
		(2, 'OTHER-DEVICE', '192.0.2.2', '', ''), (3, 'OWN-DEVICE', '192.0.2.3', '', ''),
		(4, 'REMOVED-DEVICE', '192.0.2.4', '', 'on'), (6, 'OWN-DISABLED-DEVICE', '192.0.2.6', 'on', '')");
	$db->exec('INSERT INTO data_local (id, host_id) VALUES (31, 3), (32, 2), (33, 0), (34, 4), (36, 6)');
	$db->exec("INSERT INTO data_template_data (local_data_id, name, name_cache) VALUES
		(31, 'OWN-DS', 'OWN-DS'), (32, 'OTHER-DS', 'OTHER-DS'), (33, 'NO-DEVICE-DS', 'NO-DEVICE-DS'), (34, 'REMOVED-DS', 'REMOVED-DS'),
		(36, 'OWN-DISABLED-DS', 'OWN-DISABLED-DS')");
	$db->exec("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES
		(131, 31, 'ds'), (132, 32, 'ds'), (133, 33, 'ds'), (134, 34, 'ds'), (136, 36, 'ds'), (150, 0, 'ds')");

	$db->exec("INSERT INTO graph_templates (id, name) VALUES (7, 'TEMPLATE')");
	$db->exec('INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (11, 3, 0), (12, 2, 0), (13, 3, 7), (15, 0, 7)');
	$db->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title_cache) VALUES
		(11, 0, 'OWN-GRAPH'), (12, 0, 'OTHER-GRAPH'), (13, 7, 'OWN-TEMPLATED-GRAPH'), (15, 7, 'NO-DEVICE-GRAPH')");
	$db->exec("INSERT INTO graph_templates_item (id, local_graph_template_item_id, local_graph_id, graph_template_id, task_item_id, graph_type_id, text_format, sequence) VALUES
		(300, 0, 0, 7, 0, 4, 'A', 1), (301, 0, 0, 7, 0, 4, 'B', 2),
		(201, 0, 11, 0, 131, 4, 'own', 1), (202, 0, 11, 0, 132, 4, 'held', 2), (203, 0, 11, 0, 199, 4, 'gone', 3),
		(213, 300, 13, 7, 131, 4, 'A', 1), (214, 301, 13, 7, 132, 4, 'B', 2),
		(215, 300, 15, 7, 133, 4, 'A', 1), (216, 301, 15, 7, 132, 4, 'B', 2)");
	$db->exec("INSERT INTO graph_template_input (id, graph_template_id, name, column_name) VALUES
		(400, 7, 'Data Source A', 'task_item_id'), (401, 7, 'Data Source B', 'task_item_id')");
	$db->exec('INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (400, 300), (401, 301)');

	$_SESSION = array('sess_user_id' => (int) $argv[1]);
	$_REQUEST = $_POST = json_decode($argv[4], true);

	/* an earlier request counted the Devices of the user, and the permissions changed without a change that ends the cache */
	if ($options['device_count_cache'] !== null) {
		is_device_allowed(0, 0, false);

		$stale = $db->prepare("UPDATE user_auth_row_cache SET total_rows = ? WHERE user_id = ? AND class = 'device'");
		$stale->execute(array((int) $options['device_count_cache'], (int) $argv[1]));

		if ($db->query("SELECT COUNT(*) FROM user_auth_row_cache WHERE class = 'device' AND user_id = " . (int) $argv[1])->fetchColumn() < 1) {
			fwrite(STDERR, 'no cached Device count to set' . PHP_EOL);

			exit(2);
		}
	}

	/* the pages run their request when included, so load only their functions */
	if ($argv[2] != 'lib') {
		cacti_fixture_source_functions_in_place($root . '/' . $argv[2] . '.php', __NAMESPACE__);
	}

	ob_start();

	(__NAMESPACE__ . '\\' . $argv[3])();
}
