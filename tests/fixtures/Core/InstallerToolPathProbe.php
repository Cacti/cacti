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
 * Runs the unchanged install_file_paths() of install/functions.php with the
 * stored settings and the files that exist given, and prints the paths the
 * installer would offer.
 *
 *   php InstallerToolPathProbe.php '{"settings":{"path_spine":"/usr/sbin/spine"},"files":["/usr/sbin/spine"]}'
 */

namespace CactiInstallerToolPathProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (array('install_tool_path', 'install_file_paths') as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 3) . '/install/functions.php', $function, __NAMESPACE__);
}

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

function config_value_exists($name) {
	return array_key_exists($name, $GLOBALS['scenario']['settings']);
}

function read_config_option($name, $force = false) {
	return $GLOBALS['scenario']['settings'][$name] ?? '';
}

function find_best_path($binary) {
	return '/detected/' . $binary;
}

function file_exists($path) {
	return in_array($path, $GLOBALS['scenario']['files'], true);
}

function get_installed_rrdtool_version() {
	return '';
}

function log_install_debug(...$args) {}
function log_install_high(...$args) {}
function clean_up_lines($value) { return $value; }
function __($text, ...$args) { return $args ? vsprintf($text, $args) : $text; }

$config   = array('cacti_server_os' => 'unix', 'base_path' => '/cacti');
$settings = array(
	'path'    => array(
		'path_spine_config' => array('default' => ''),
		'path_cactilog'     => array('default' => ''),
		'path_stderrlog'    => array('default' => ''),
	),
	'mail'    => array('settings_sendmail_path' => array('default' => '')),
	'general' => array('rrdtool_version' => array('default' => '')),
);

print json_encode(array_map(static function ($field) {
	return $field['default'] ?? null;
}, install_file_paths()));
