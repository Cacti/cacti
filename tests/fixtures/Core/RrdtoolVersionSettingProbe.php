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
 * The RRDtool Version setting is chosen from $rrdtool_versions. Runs the
 * unchanged Installer::setRRDVersion() and the settings.php block that shows
 * the stored version, and prints what each stores or shows.
 *
 *   php RrdtoolVersionSettingProbe.php '{"mode":"installer","version":"1.8"}'
 */

namespace CactiRrdtoolVersionSettingProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

foreach (array('get_supported_rrdtool_version', 'cacti_version_compare', 'version_to_decimal') as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

/* a copy of include/global_arrays.php */
$GLOBALS['rrdtool_versions'] = array(
	'1.3.0'  => 'RRDtool 1.3+',
	'1.4.0'  => 'RRDtool 1.4+',
	'1.5.0'  => 'RRDtool 1.5+',
	'1.6.0'  => 'RRDtool 1.6+',
	'1.7.0'  => 'RRDtool 1.7+',
	'1.7.1'  => 'RRDtool 1.7.1+',
	'1.7.2'  => 'RRDtool 1.7.2+',
	'1.8.0'  => 'RRDtool 1.8+',
	'1.9.0'  => 'RRDtool 1.9+',
	'1.10.0' => 'RRDtool 1.10+',
	'1.11.0' => 'RRDtool 1.11+',
);

$GLOBALS['stored'] = array();

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function log_install_debug($section, $text) {
}

function log_install_medium($section, $text) {
}

function set_install_config_option($name, $value) {
	$GLOBALS['stored'][$name] = $value;
}

/* builds an Installer class from the unchanged methods of lib/installer.php, on their own lines */
function installer_with_methods($file, array $methods) {
	$source = file_get_contents($file);
	$class  = '<?php namespace ' . __NAMESPACE__ . '; class Installer { const STEP_BINARY_LOCATIONS = 5; public $paths = array(); public $errors = array(); public function addError($step, $field, $source, $message) { $this->errors[] = $message; } ';
	$line   = 1;
	$found  = array();

	foreach ($methods as $method) {
		$start = strpos($source, "\tprivate function $method(");
		$end   = strpos($source, "\n\t}\n", $start) + 3;

		$found[substr_count($source, "\n", 0, $start) + 1] = substr($source, $start, $end - $start);
	}

	ksort($found);

	foreach ($found as $method_line => $method_source) {
		$class .= str_repeat("\n", $method_line - $line) . $method_source;
		$line   = $method_line + substr_count($method_source, "\n");
	}

	$temporary = tempnam(sys_get_temp_dir(), 'cacti-installer-');
	file_put_contents($temporary, $class . "\n}\n");
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($file);

	require $temporary;
	unlink($temporary);
}

switch ($scenario['mode']) {
	case 'installer':
		installer_with_methods($root . '/lib/installer.php', array('sanitizeRRDVersion', 'setRRDVersion'));

		$installer = new Installer();
		$method    = new \ReflectionMethod($installer, 'setRRDVersion');

		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		$method->invoke($installer, $scenario['version']);

		print json_encode(array('stored' => $GLOBALS['stored'], 'shown' => $installer->paths['rrdtool_version']['default'] ?? null));

		break;
	case 'settings':
		$form_array = array('rrdtool_version' => array('method' => 'drop_array', 'array' => $GLOBALS['rrdtool_versions'], 'value' => $scenario['version']));

		$vars = \cacti_fixture_source_block($root . '/settings.php', __NAMESPACE__,
			"/^(\t\/\* a version stored outside the list.*?\n\t\}\n)/ms", array('form_array' => $form_array));

		print json_encode(array('shown' => $vars['form_array']['rrdtool_version']['value']));

		break;
}
