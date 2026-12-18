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
 * Runs the paging, sorting and filter helpers and the list page snippets the
 * management lists draw with, and prints what each produced as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require __DIR__ . '/ListPageRegressionsStubs.php';

$root = dirname(__DIR__, 3);

$config = ['is_web' => false, 'base_path' => $root, 'config_options_array' => ['log_validation' => '', 'i18n_language_support' => '0']];

require_once $root . '/include/global_constants.php';
require_once $root . '/lib/functions.php';
require_once $root . '/lib/html_utility.php';
require_once $root . '/lib/html.php';
require_once $root . '/include/global_languages.php';

$_SERVER['SCRIPT_NAME'] = 'graphs.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('INET_ATON', function ($value) {
	$long = filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? ip2long($value) : false;

	return $long === false ? null : $long;
}, 1);
$pdo->sqliteCreateFunction('NOW', function () {
	return date('Y-m-d H:i:s');
}, 0);

$GLOBALS['list_probe_pdo']     = $pdo;
$GLOBALS['list_probe_request'] = [];

$result = [];

/* ---------- a page past the last one ---------- */

$nav = function (...$args) {
	return preg_replace('/\s+/', ' ', html_nav_bar(...$args));
};

$result['nav'] = [
	'past_last'  => $nav('host.php?filter=ab', 15, 99999, 30, 92, 9, 'Devices', 'page', 'main'),
	'in_range'   => $nav('host.php?filter=ab', 15, 2, 30, 92, 9, 'Devices', 'page', 'main'),
	'all_on_one' => $nav('tree.php', 15, 5, 30, 3, 11, 'Trees', 'page', 'main'),
	'empty'      => $nav('tree.php', 15, 5, 30, 0, 11, 'Trees', 'page', 'main'),
];

/* ---------- host name sorting ---------- */

$pdo->exec('CREATE TABLE automation_devices (hostname TEXT)');
$pdo->exec("INSERT INTO automation_devices VALUES ('vrlchost01'), ('10.0.0.10'), ('alpha'), ('10.0.0.2'), ('mid')");

foreach (['ASC', 'DESC'] as $direction) {
	$result['sort'][$direction] = $pdo->query('SELECT hostname FROM automation_devices ORDER BY ' . cacti_build_sort_fragment('hostname', $direction))->fetchAll(PDO::FETCH_COLUMN); // NOSONAR: the ORDER BY fragment is built from the fixed column and direction above, not input
}

$result['sort']['column'] = cacti_build_sort_fragment('h.description', 'desc');

/* ---------- regular expression filters ---------- */

$no_http_headers = true;

foreach (['rlike' => true, 'log' => false] as $case => $rlike) {
	$_SESSION = [];
	$_REQUEST = $_GET = ['rfilter' => 'Adams NAS - C(PU|ontext)'];

	$GLOBALS['_CACTI_REQUEST'] = [];

	validate_store_request_vars(['rfilter' => ['filter' => FILTER_VALIDATE_IS_REGEX, 'rlike' => $rlike, 'default' => '']], 'sess_probe');

	$result['regex'][$case] = [
		'value' => get_request_var('rfilter'),
		'told'  => str_contains(json_encode($_SESSION), 'alternation'),
	];
}

/* ---------- text box markup ---------- */

$_SESSION = [];

cacti_fixture_source_function($root . '/lib/html_form.php', 'form_text_box', '');

ob_start();
form_text_box('location', '', '', 40, 20);
$result['text_box'] = ob_get_clean();

/* ---------- page snippets ---------- */

function list_probe_block(string $file, string $pattern, array $locals = []) : array {
	return cacti_fixture_source_block($GLOBALS['root'] . '/' . $file, 'ListPageProbe', $pattern, $locals);
}

function list_probe_output(string $file, string $pattern, array $locals = []) : string {
	ob_start();
	list_probe_block($file, $pattern, $locals);

	return ob_get_clean();
}

/* the paging links keep the search */
$GLOBALS['list_probe_request'] = ['filter' => 'r2L%dev&x#y+z', 'page' => 1, 'mib' => ''];

$nav_locals = ['rows' => 30, 'total_rows' => 100, 'display_text' => [], 'id' => 1, 'config' => ['url_path' => '/cacti/']];
$nav_line   = '/^\s*(\$nav = html_nav_bar\([^\n]*get_request_var\(\'filter\'\)[^\n]*;)$/m';

$nav_pages = [
	'automation_graph_rules.php', 'automation_snmp.php', 'automation_tree_rules.php', 'cdef.php', 'color.php',
	'data_input.php', 'data_queries.php', 'data_source_profiles.php', 'data_templates.php', 'gprint_presets.php',
	'graph_templates.php', 'host.php', 'host_templates.php', 'managers.php', 'plugins.php', 'pollers.php',
	'rrdcheck.php', 'rrdcleaner.php', 'sites.php', 'tree.php', 'user_admin.php', 'user_group_admin.php', 'vdef.php',
];

foreach ($nav_pages as $page) {
	$url = list_probe_block($page, $nav_line, $nav_locals)['nav'];

	parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

	$result['paging'][$page] = $query['filter'] ?? null;
}

$url = list_probe_block('managers.php', '/^\s*(\$nav = html_nav_bar\([^\n]*tab=notifications[^\n]*;)$/m', $nav_locals)['nav'];

parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

$result['paging']['managers.php notifications'] = $query['filter'] ?? null;

/* the searches that reach an RLIKE clause ask for the RLIKE check */
$regex_filters = '/^[\t ]+(\$filters = array\((?:(?!\n\t+\);).)*?FILTER_VALIDATE_IS_REGEX(?:(?!\n\t+\);).)*\n\t+\);)/ms';

foreach (['aggregate_graphs.php', 'data_debug.php', 'data_sources.php', 'graph_view.php', 'graphs.php', 'lib/html_graph.php', 'lib/html_tree.php'] as $page) {
	$result['rlike_filters'][$page] = list_probe_block($page, $regex_filters)['filters']['rfilter']['rlike'] ?? false;
}

/* the empty list row spans the header */
foreach ([
	'color.php'      => 'No Colors Found',
	'managers.php'   => 'No SNMP Notification Receivers',
	'rrdcleaner.php' => 'No unused RRD Files',
] as $page => $message) {
	$header = list_probe_block($page, '/^\t(\$display_text = array\((?:(?!\n\t\);).)*?' . '\n\t\);)/ms')['display_text'];

	$row = list_probe_output($page, '/^\t\t(print [^\n]*' . preg_quote($message, '/') . '[^\n]*;)$/m', ['display_text' => $header]);

	preg_match("/colspan='(\d+)'/", $row, $colspan);

	$result['colspan'][$page] = ['header' => count($header) + 1, 'row' => (int) ($colspan[1] ?? 1)];
}

/* the Change Graph Template action follows the template filter, also a stored one */
$actions = '/^(\$graph_actions = array\(.*?^\$graph_actions = api_plugin_hook_function\(\'graphs_action_array\', \$graph_actions\);)$/ms';

foreach ([
	'requested' => [['template_id' => 'cg_5'], []],
	'stored'    => [[], ['sess_graph_template_id' => 'cg_5']],
	'all'       => [['template_id' => '-1'], ['sess_graph_template_id' => 'cg_5']],
	'cleared'   => [['clear' => '1'], ['sess_graph_template_id' => 'cg_5']],
	'none'      => [[], []],
] as $case => [$request, $session]) {
	$GLOBALS['list_probe_request'] = $request;
	$_SESSION                      = $session;

	$result['template_action'][$case] = array_key_exists(2, list_probe_block('graphs.php', $actions)['graph_actions']);
}

/* an unpublished tree is stored with a value its char(2) column holds */
$pdo->exec("CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, enabled TEXT DEFAULT 'on', last_modified TEXT, modified_by INTEGER)");
$pdo->exec('INSERT INTO graph_tree (id) VALUES (3), (4)');

$_SESSION = ['sess_user_id' => 1];

foreach (['true', 'false'] as $enabled) {
	$GLOBALS['list_probe_request'] = ['enabled' => $enabled];

	$result['tree']['save_' . $enabled] = list_probe_block('tree.php', '/^\t\t(\$save\[\'enabled\'\] [^\n]*;)$/m', ['save' => []])['save']['enabled'];
}

list_probe_block('tree.php', '/\t\t\t\t(db_execute_prepared\("UPDATE graph_tree\s+SET enabled=\'(?!on\')[^\']*\',.*?\);)/s', ['selected_items' => [3, 4]]);

$result['tree']['unpublished'] = $pdo->query('SELECT enabled FROM graph_tree ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

/* the users list Group filter names each group */
$pdo->exec('CREATE TABLE user_auth_group (id INTEGER, name TEXT, description TEXT)');
$pdo->exec("INSERT INTO user_auth_group VALUES (5, 'r2L_group1', 'r2L grp'), (6, 'New Group 1', 'r2L grp'), (7, 'Operators', '')");

$result['groups'] = list_probe_block('user_admin.php', '/(\$groups = array_rekey\(\s*db_fetch_assoc\(\'SELECT id, \w+\s+FROM user_auth_group.*?\);)/s')['groups'];

/* the Place Device on Report confirmation names Devices */
$result['report_confirm'] = list_probe_output('host.php', '/(print "<tr>\s*<td class=\'textArea\'>\s*<p>" \. __\(\'Click [^)]*Report below\.\'\).*?;)\n/s', ['host_list' => '<li>probe</li>']);

/* the SNMP Options list counts networks and items of an option once each */
$pdo->exec('CREATE TABLE automation_snmp (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec('CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, snmp_id INTEGER)');
$pdo->exec('CREATE TABLE automation_snmp_items (id INTEGER PRIMARY KEY, snmp_id INTEGER, snmp_version INTEGER)');
$pdo->exec("INSERT INTO automation_snmp VALUES (1, 'a'), (2, 'b'), (3, 'c')");
$pdo->exec('INSERT INTO automation_networks VALUES (1, 1), (2, 1), (3, 2)');
$pdo->exec('INSERT INTO automation_snmp_items VALUES (1, 1, 2), (2, 1, 2), (3, 1, 3), (4, 2, 1)');

$result['snmp_groups'] = array_map(function ($row) {
	return array_map('intval', array_intersect_key($row, array_flip(['id', 'networks', 'totals', 'v1entries', 'v2entries', 'v3entries'])));
}, list_probe_block('automation_snmp.php', '/^\t(\$snmp_groups = db_fetch_assoc\(".*?"\);)$/ms', ['sql_where' => '', 'sql_order' => 'ORDER BY networks DESC, asnmp.id', 'sql_limit' => ''])['snmp_groups']);

print json_encode($result, JSON_THROW_ON_ERROR);
