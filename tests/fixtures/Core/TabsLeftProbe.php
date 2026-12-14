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
 * Loads the unchanged html_show_tabs_left() into a namespace whose user holds the
 * realms in $GLOBALS['tabs_probe_realms'], and prints what it shows for the realms in
 * the JSON argument.
 *
 *   php TabsLeftProbe.php '[7, 20]'
 */

namespace CactiTabsLeft;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['tabs_probe_realms'] = array();

function is_realm_allowed($realm) {
	return in_array($realm, $GLOBALS['tabs_probe_realms'], true);
}

function get_selected_theme() {
	return 'modern';
}

function get_current_page() {
	return 'auth_profile.php';
}

function is_console_page($page) {
	return false;
}

function api_plugin_hook($name) {
}

function db_fetch_assoc($sql) {
	return array();
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function isset_request_var($name) {
	return false;
}

function get_nfilter_request_var($name) {
	return '';
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text) {
	return $text;
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/html.php', 'html_show_tabs_left', __NAMESPACE__);

/**
 * Returns what html_show_tabs_left() prints for the realms and the PHP warnings it raised.
 */
function tabs_left(array $realms) : array {
	global $config, $tabs_left;

	$config    = array('url_path' => '/cacti/', 'poller_id' => 1, 'connection' => 'online');
	$tabs_left = null;

	$GLOBALS['tabs_probe_realms'] = $realms;

	$warnings = array();

	set_error_handler(function ($errno, $errstr) use (&$warnings) {
		$warnings[] = $errstr;

		return true;
	});

	ob_start();
	html_show_tabs_left();
	$output = ob_get_clean();

	restore_error_handler();

	return array('output' => $output, 'warnings' => $warnings);
}

print json_encode(tabs_left(json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR)));
