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
 * Loads the unchanged draw_navigation_text() into a namespace with one External Link,
 * id 2 'Ops <Board>' shown as a tab and id 3 'Ops <Console>' shown in the console, and
 * prints what it returns for the page, address and type in the JSON argument, with the
 * number of link queries and PHP warnings.
 *
 *   php ExternalLinkTitleProbe.php '["link.php", "/cacti/link.php?id=2", "title"]'
 */

namespace CactiExternalLinkTitle;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['link_probe'] = array('page' => 'link.php', 'request' => array(), 'queries' => 0);

function get_current_page() {
	return $GLOBALS['link_probe']['page'];
}

function api_plugin_hook_function($name, $data = null) {
	return $data;
}

function isset_request_var($name) {
	return isset($GLOBALS['link_probe']['request'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['link_probe']['request'][$name]);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['link_probe']['request'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return get_request_var($name, $default);
}

function get_filter_request_var($name, $filter = 0, $options = array()) {
	return get_request_var($name);
}

function get_selected_theme() {
	return 'modern';
}

function db_fetch_row_prepared($sql, $params = array()) {
	$GLOBALS['link_probe']['queries']++;

	return array(2 => array('title' => 'Ops <Board>', 'style' => 'TAB'), 3 => array('title' => 'Ops <Console>', 'style' => 'CONSOLE'))[$params[0]] ?? array();
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

$root = dirname(__DIR__, 3);

\cacti_fixture_source_function($root . '/lib/functions.php', 'resolve_navigation_variables', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/functions.php', 'draw_navigation_text', __NAMESPACE__);

/**
 * Returns the page title or breadcrumb draw_navigation_text() gives a request for the page and address.
 */
function link_title($page, $uri, $type) {
	global $navigation, $config;

	$config     = array('url_path' => '/cacti/');
	$navigation = array(
		'about.php:' => array('title' => 'About Cacti', 'mapping' => '', 'level' => '0'),
		'link.php:'  => array('title' => 'External Link', 'mapping' => '', 'level' => '0'),
	);

	$GLOBALS['link_probe']['page']    = $page;
	$GLOBALS['link_probe']['queries'] = 0;
	$_SERVER['REQUEST_URI']           = $uri;

	/* the request holds what PHP parses from the address, the last of a repeated id wins */
	parse_str((string) parse_url($uri, PHP_URL_QUERY), $GLOBALS['link_probe']['request']);

	return draw_navigation_text($type);
}

$warnings = 0;

set_error_handler(function () use (&$warnings) {
	$warnings++;

	return true;
});

$text = link_title(...json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR));

print json_encode(array('text' => $text, 'queries' => $GLOBALS['link_probe']['queries'], 'warnings' => $warnings));
