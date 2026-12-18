<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in 'properties' action of graph.php and prints the HTML it
 * writes and whether it closed the page with bottom_footer(). RRDtool, the
 * request and the footer are stubs. argv[1], when given, is the header request
 * variable.
 *
 *   php GraphPropertiesProbe.php [false]
 */

namespace CactiGraphPropertiesFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

const RRDTOOL_OUTPUT_RETURN_STDERR = 4;

$_SESSION = array('sess_user_id' => 1);

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function is_realm_allowed($realm) {
	return true;
}

function isempty_request_var($name) {
	return true;
}

function isset_request_var($name) {
	return $name == 'header' && isset($GLOBALS['argv'][1]);
}

function get_nfilter_request_var($name) {
	return $name == 'header' ? ($GLOBALS['argv'][1] ?? '') : '';
}

function get_request_var($name) {
	return array('local_graph_id' => 5, 'rra_id' => 0)[$name] ?? '';
}

function rrdtool_function_graph($local_graph_id, $rra_id, $graph_data_array, ...$arguments) {
	return isset($graph_data_array['print_source']) ? "/usr/bin/rrdtool graph -\n" : 'OK <done>';
}

function bottom_footer() {
	print '[footer]';
}

register_shutdown_function(static function () : void {
	print json_encode(array('html' => ob_get_clean()));
});

cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);

ob_start();

\cacti_fixture_source_block(
	$root . '/graph.php',
	__NAMESPACE__,
	"~^case 'properties':\n(.*?)^\tbreak;\n\}~ms",
	array('config' => array('poller_id' => 1), 'local_graph_id' => 5, 'graph_data_array' => array())
);
