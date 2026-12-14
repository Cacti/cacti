<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiInstallerToolPathFixture;

/*
 * The installer collects the binary paths on every wizard page and stores
 * them again, so a path read from the wrong setting, or replaced by a
 * detected one, silently changed the configuration during an upgrade.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

foreach (array('install_tool_path', 'install_file_paths') as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 3) . '/install/functions.php', $function, __NAMESPACE__);
}

function config_value_exists($name) {
	return array_key_exists($name, $GLOBALS['tool_path_settings']);
}

function read_config_option($name, $force = false) {
	return $GLOBALS['tool_path_settings'][$name] ?? '';
}

function find_best_path($binary) {
	return '/detected/' . $binary;
}

function file_exists($path) {
	return in_array($path, $GLOBALS['tool_path_files'], true);
}

function get_installed_rrdtool_version() {
	return '';
}

function log_install_debug(...$args) {}
function log_install_high(...$args) {}
function clean_up_lines($value) { return $value; }
function __($text, ...$args) { return $args ? vsprintf($text, $args) : $text; }

function tool_paths(array $settings, array $files) : array {
	$GLOBALS['tool_path_settings'] = $settings;
	$GLOBALS['tool_path_files']    = $files;
	$GLOBALS['config']             = array('cacti_server_os' => 'unix', 'base_path' => '/cacti');
	$GLOBALS['settings']           = array(
		'path'    => array(
			'path_spine_config' => array('default' => ''),
			'path_cactilog'     => array('default' => ''),
			'path_stderrlog'    => array('default' => ''),
		),
		'mail'    => array('settings_sendmail_path' => array('default' => '')),
		'general' => array('rrdtool_version' => array('default' => '')),
	);

	return install_file_paths();
}

test('a configured sendmail path is kept', function () {
	$paths = tool_paths(array('settings_sendmail_path' => '/opt/mail/sendmail'), array());

	expect($paths['settings_sendmail_path']['default'])->toBe('/opt/mail/sendmail');
});

test('a configured spine is kept when another spine is installed under /usr/local', function () {
	$paths = tool_paths(array('path_spine' => '/usr/sbin/spine'), array('/usr/sbin/spine', '/usr/local/spine/bin/spine'));

	expect($paths['path_spine']['default'])->toBe('/usr/sbin/spine');
});

test('spine under /usr/local is still used when no spine was found', function () {
	$paths = tool_paths(array(), array('/usr/local/spine/bin/spine'));

	expect($paths['path_spine']['default'])->toBe('/usr/local/spine/bin/spine');
});
