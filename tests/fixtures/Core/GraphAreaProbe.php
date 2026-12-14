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
 * Runs the unchanged html_graph_area() of lib/html.php for two graphs and
 * prints the markup it draws.
 *
 *   php GraphAreaProbe.php
 */

namespace CactiGraphAreaProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', 'html_graph_area', __NAMESPACE__);

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function read_user_setting($name) {
	return $name == 'page_refresh' ? 300 : '';
}

function read_config_option($name) {
	return '';
}

function get_current_graph_start() {
	return 0;
}

function get_current_graph_end() {
	return 0;
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function is_realm_allowed($realm) {
	return true;
}

function graph_drilldown_display_class() {
	return '';
}

function graph_drilldown_icons($local_graph_id) {
}

$graphs = array(
	array('local_graph_id' => 1, 'host_id' => 1, 'disabled' => '', 'width' => 500, 'height' => 120, 'title_cache' => 'One'),
	array('local_graph_id' => 2, 'host_id' => 1, 'disabled' => '', 'width' => 500, 'height' => 120, 'title_cache' => 'Two'),
);

ob_start();

html_graph_area($graphs, '', '', '', 2);

print json_encode(array('markup' => ob_get_clean()));
