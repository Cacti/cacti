<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\GraphPermissionGates;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Coverage probe for the graph permission gates (#9017).
 *
 * Runs the unchanged "print RRDtool graph source" overrides of the graph
 * entry points, and the checked-in report, graph properties and tree node
 * handlers of lib/html_graph.php and lib/html_tree.php, against fixture
 * realms. Graph source is only printed for the Graph Properties realm (27),
 * graphs are only added to a report by a report user, and only the graphs
 * that user may view. The refusals exit, so each runs in its own process and
 * is verified once the request has ended.
 *
 *   php GraphPermissionGates.php [gates|reports-denied|properties-denied|tree-denied]
 */

$mode = $argv[1] ?? 'gates';
$root = realpath(dirname(__DIR__, 3));

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function is_realm_allowed(int $realm) : bool {
	return in_array($realm, $GLOBALS['fixture_realms'], true);
}

function is_view_allowed(string $view) : bool {
	return in_array($view, $GLOBALS['fixture_views'], true);
}

function is_graph_allowed(int $local_graph_id) : bool {
	return $local_graph_id !== 4;
}

function csrf_require_post() : void {
	$GLOBALS['fixture_csrf']++;
}

function ierv(string $name) : bool {
	return empty($GLOBALS['fixture_request'][$name]);
}

function isrv(string $name) : bool {
	return isset($GLOBALS['fixture_request'][$name]);
}

function grv(string $name) : mixed {
	return $GLOBALS['fixture_request'][$name] ?? '';
}

function gfrv(string $name) : mixed {
	return $GLOBALS['fixture_request'][$name] ?? '';
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function reports_add_graphs(mixed $report_id, int $local_graph_id, mixed $timespan, mixed $align) : bool {
	$GLOBALS['fixture_added'][] = [$report_id, $local_graph_id, $timespan, $align];

	return true;
}

function raise_message(mixed $id) : void {
	$GLOBALS['fixture_messages'][] = $id;
}

function header(string $header) : void {
	$GLOBALS['fixture_headers'][] = $header;
}

function http_response_code(?int $code = null) : int|bool {
	if ($code !== null) {
		$GLOBALS['fixture_http_code'] = $code;
	}

	return $GLOBALS['fixture_http_code'] ?? 200;
}

$GLOBALS['fixture_realms']    = [];
$GLOBALS['fixture_views']     = [];
$GLOBALS['fixture_request']   = [];
$GLOBALS['fixture_csrf']      = 0;
$GLOBALS['fixture_added']     = [];
$GLOBALS['fixture_messages']  = [];
$GLOBALS['fixture_headers']   = [];
$GLOBALS['fixture_http_code'] = 200;

$refusals = [
	'reports-denied'    => [$root . '/lib/html_graph.php', 'html_graph_get_reports', ''],
	'properties-denied' => [$root . '/lib/html_graph.php', 'html_graph_properties', '<strong><font class="txtErrorTextBox">You are not permitted to access this section of Cacti.</font></strong>'],
	'tree-denied'       => [$root . '/lib/html_tree.php', 'html_tree_get_node', ''],
];

if (isset($refusals[$mode])) {
	[$file, $function, $expected] = $refusals[$mode];

	\cacti_fixture_source_function($file, $function, __NAMESPACE__);
	$GLOBALS['fixture_request'] = ['graph_list' => '3', 'report_id' => 1];

	ob_start();
	register_shutdown_function(static function () use ($mode, $expected) : void {
		$output = ob_get_clean();

		check($GLOBALS['fixture_http_code'] === 403, $mode . ': the request was not refused');
		check($output === $expected, $mode . ': the refusal printed ' . var_export($output, true));
		check($GLOBALS['fixture_added'] === [] && $GLOBALS['fixture_headers'] === [], $mode . ': the refused request still ran');
		print json_encode(['passed' => $mode], JSON_THROW_ON_ERROR) . "\n";
	});

	(__NAMESPACE__ . '\\' . $function)();

	throw new \RuntimeException($mode . ': the request was not refused');
}

check($mode === 'gates', 'Unknown mode ' . $mode);

// 1. The graph entry points only print the RRDtool graph source for the Graph Properties realm.
$showSource = "/^(\\t*\\/\\/ print RRDtool graph source\\?\\n\\t*if \\(!ierv\\('show_source'\\) && is_realm_allowed\\(27\\)\\) \\{\\n.*?\\n\\t*\\}\\n)/ms";

foreach (['graph_image.php', 'graph_json.php', 'graph_xport.php', 'graph_realtime.php'] as $page) {
	foreach ([[[], ''], [[], 'true'], [[27], 'true']] as [$realms, $show]) {
		$GLOBALS['fixture_realms']  = $realms;
		$GLOBALS['fixture_request'] = ['show_source' => $show];
		$vars                       = \cacti_fixture_source_block($root . '/' . $page, __NAMESPACE__, $showSource, ['graph_data_array' => ['graph_start' => 0]]);
		$printed                    = $vars['graph_data_array']['print_source'] ?? null;

		check($printed === ($realms !== [] && $show !== '' ? 'true' : null), $page . ' printed the graph source for realms ' . json_encode($realms) . ' and show_source ' . var_export($show, true));
	}
}

// 2. A report user adds only the graphs they may view, and stops at the first one refused.
\cacti_fixture_source_function($root . '/lib/html_graph.php', 'html_graph_get_reports', __NAMESPACE__);

foreach ([[21], [22]] as $realms) {
	$GLOBALS['fixture_realms']   = $realms;
	$GLOBALS['fixture_request']  = ['graph_list' => '3, 5', 'report_id' => 9, 'timespan' => 7, 'align' => 1];
	$GLOBALS['fixture_added']    = [];
	$GLOBALS['fixture_messages'] = [];
	html_graph_get_reports();
	check($GLOBALS['fixture_added'] === [[9, 3, 7, 1], [9, 5, 7, 1]], 'A report user did not add the graphs with realms ' . json_encode($realms));
	check($GLOBALS['fixture_messages'] === ['reports_graphs_added'], 'Adding the graphs was not reported');
}

foreach (['3,4,5' => [[9, 3, 7, 1]], '0,3' => [], 'x' => []] as $list => $added) {
	$GLOBALS['fixture_request']['graph_list'] = $list;
	$GLOBALS['fixture_added']                 = [];
	$GLOBALS['fixture_messages']              = [];
	html_graph_get_reports();
	check($GLOBALS['fixture_added'] === $added, 'Graph list ' . $list . ' added ' . json_encode($GLOBALS['fixture_added']));
	check($GLOBALS['fixture_messages'] === ['reports_add_error'], 'Graph list ' . $list . ' was not refused');
}

unset($GLOBALS['fixture_request']['graph_list']);
$GLOBALS['fixture_messages'] = [];
html_graph_get_reports();
check($GLOBALS['fixture_messages'] === ['reports_no_graph'], 'A request without graphs was not refused');
check($GLOBALS['fixture_csrf'] === 6, 'Adding graphs to a report did not require a CSRF protected POST');
check($GLOBALS['fixture_http_code'] === 200 && count($GLOBALS['fixture_headers']) === 6, 'A report user was refused');

print json_encode(['passed' => $mode], JSON_THROW_ON_ERROR) . "\n";
