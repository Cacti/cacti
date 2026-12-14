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
 * Runs an unchanged action block of graph_view.php with the given request and
 * permissions, and prints the page output and the user settings it saved.
 *
 *   php GraphViewActionProbe.php '{"action":"save","request":{...},"views":[...]}'
 */

namespace CactiGraphViewActionProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['probe'] = array('request' => $scenario['request'] ?? array(), 'saved' => array(), 'read' => array(), 'error' => '');

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function __($text) {
	return $text;
}

function is_view_allowed($realm) {
	return in_array($realm, $GLOBALS['probe']['views'], true);
}

function isset_request_var($name) {
	return isset($GLOBALS['probe']['request'][$name]);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}

/* validates as lib/html_utility.php does, and stops the request on a failure */
function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
	if (!isset($GLOBALS['probe']['request'][$name])) {
		return '';
	}

	if (filter_var($GLOBALS['probe']['request'][$name], $filter, $options) === false) {
		$GLOBALS['probe']['error'] = $name;

		exit;
	}

	return $GLOBALS['probe']['request'][$name];
}

function set_graph_config_option($name, $value) {
	$GLOBALS['probe']['saved'][$name] = $value;
}

/* a stored value, else the caller's fallback, else the declared default, as lib/functions.php does */
function read_user_setting($name, $default = false) {
	$GLOBALS['probe']['read'][] = array($name, $default);

	return $GLOBALS['probe']['settings'][$name] ?? ($default !== false ? $default : ($GLOBALS['probe']['declared'][$name] ?? null));
}

function html_validate_tree_vars() {
}

function top_graph_header() {
	print '[header]';
}

function bottom_footer() {
	print '[footer]';
}

$GLOBALS['probe']['views']    = $scenario['views'] ?? array();
$GLOBALS['probe']['settings'] = $scenario['settings'] ?? array();
$GLOBALS['probe']['declared'] = $scenario['declared'] ?? array();
$_SESSION                     = array();

ob_start();

register_shutdown_function(static function () : void {
	$output = ob_get_clean();

	print json_encode(array(
		'output' => $output,
		'saved'  => $GLOBALS['probe']['saved'],
		'read'   => $GLOBALS['probe']['read'],
		'error'  => $GLOBALS['probe']['error'],
	));
});

$action = preg_quote($scenario['action'], '/');

\cacti_fixture_source_block($root . '/graph_view.php', __NAMESPACE__, "/^case '$action':\n(.*?)^\tbreak;\n/ms");
