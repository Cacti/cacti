<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

namespace CactiFormSubmission;

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require dirname(__DIR__, 2) . '/bootstrap-unit.php';

function csrf_require_post() : void {
	$GLOBALS['posts']++;
}

function html_common_header(string $title) : void {
	print '<title>' . $title . '</title>';
}

function html_show_tabs_left() : void {
}

function html_graph_tabs_right() : void {
}

function draw_navigation_text() : string {
	return 'Sites';
}

function draw_login_status(bool $guest) : void {
}

function header(string $location) : void {
	$GLOBALS['destination'] = $location;
}

function raise_message(int $id) : void {
	$GLOBALS['feedback'][] = $id;
}

function db_fetch_row_prepared(string $query, array $params) : array {
	$stmt = $GLOBALS['store']->prepare($query);
	$stmt->execute($params);

	return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
}

function api_device_save(...$args) : int {
	$GLOBALS['saved'][] = $args;

	return $args[0];
}

function api_plugin_hook_function(string $name, array $args) : void {
	$GLOBALS['hooks'][] = [$name, $args];
}

function sql_save(...$args) : never {
	throw new \RuntimeException('Invalid Site reached storage');
}

function submit(array $request) : void {
	$_SESSION = $GLOBALS['_CACTI_REQUEST'] = [];
	$_REQUEST = $request;
	form_save();
}

$root     = dirname(__DIR__, 3);
$site     = ($argv[1] ?? '') === 'site';
$file     = $root . ($site ? '/sites.php' : '/host.php');
$posts    = 0;
$feedback = $saved = $hooks = [];
cacti_fixture_source_block($file, __NAMESPACE__, '~^(require_once CACTI_PATH_LIBRARY .*?CactiForm.php.*?;)~m');
cacti_fixture_source_function($file, 'form_save', __NAMESPACE__);

if ($site) {
	// A full page needs the no-script fallback. An AJAX fragment must not
	// inject a second document head or a second fallback into a running page.
	$head                = cacti_fixture_source_region($root . '/include/top_header.php', '/^(if \(!\$is_request_ajax\).*?^<\?php \} \?>)/ms', __NAMESPACE__);
	$page_title          = 'Sites';
	$using_guest_account = false;

	foreach ([false, true] as $is_request_ajax) {
		ob_start();
		require $head;
		$doc = new \DOMDocument();
		$doc->loadHTML(ob_get_clean(), LIBXML_NOERROR);

		if ($doc->getElementsByTagName('noscript')->length !== ($is_request_ajax ? 0 : 1)) {
			throw new \RuntimeException('Unexpected fallback in editor header');
		}
	}

	$fields_site_edit = cacti_fixture_source_block($file, __NAMESPACE__, '/(\$fields_site_edit = \[.*?^\];)/ms')['fields_site_edit'];
	submit(['save_component_site' => '1', 'id' => '17', 'latitude' => '91', 'name' => 'Campus']);
	$ok = $feedback  === [3] && isset($_SESSION[SESS_ERROR_FIELDS]['latitude'])
		&& $destination === 'Location: sites.php?action=edit&id=17' && $posts === 1;
} else {
	$fields_host_edit = cacti_fixture_source_block($file, __NAMESPACE__,
		'/^(\$fields_host_edit.*?)(?=^\$actions = )/ms', compact('fields_host_edit'))['fields_host_edit'];
	$store = new \PDO('sqlite::memory:');
	$store->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, snmp_port INT, snmp_timeout INT)');
	$store->exec('INSERT INTO host VALUES (7, 1161, 903)');
	$base = ['id'  => '7', 'save_component_host' => '1', 'host_template_id' => '0', 'hostname' => 'edge.local',
		'description' => 'Edge', 'snmp_port' => '161', 'snmp_timeout' => '500'];

	submit(['snmp_version' => '3', 'location' => 'Rack 4', 'snmp_community' => 'typed', 'snmp_password' => 'secret'] + $base);
	$kept   = $_SESSION[SESS_FIELD_VALUES];
	$marked = $_SESSION[SESS_ERROR_FIELDS];
	submit(['snmp_version' => '0', 'id' => '99'] + $base);
	submit(['snmp_version' => '0'] + $base);
	submit(['snmp_version' => '3', 'snmp_username' => 'operator'] + $base);

	$ok = $posts                                            === 4 && $kept['location'] === 'Rack 4' && $kept['snmp_community'] === 'typed' && !isset($kept['snmp_password'])
		&& isset($kept['_cacti_forms']['device-7']) && $marked === ['snmp_username' => 3] && $feedback === [3, 2] && count($saved) === 2
		&& $saved[0][5]                                        === 0 && [$saved[0][8], $saved[0][9]] === [1161, 903]
		&& $saved[1][6]                                        === 'operator' && [$saved[1][8], $saved[1][9]] === [161, 500]
		&& $destination                                        === 'Location: host.php?action=edit&id=7' && count($hooks) === 2;
}

if (!$ok) {
	throw new \RuntimeException('Unexpected editor result');
}

print json_encode(['ok' => true]);
