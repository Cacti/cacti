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
 * Runs one step of the installer's background run against fakes and prints
 * what the step returned. Usage: InstallFailureProbe.php <scenario>
 */

$root = dirname(__DIR__, 3);

require $root . '/include/global_constants.php';
require $root . '/lib/html.php';
require $root . '/lib/installer.php';
require $root . '/tests/Helpers/SourceSlice.php';

/* the real lookup of the log file, so the probe follows its fallback too */
cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_log_file', '');

$config   = array('base_path' => $root);
$scenario = $argv[1] ?? '';
$settings = array();
$tailed   = array();
$executed = array();
$imported = array();
$progress = array();

$plugins_integrated = array();

$fail_template = in_array($scenario, array('template', 'install-template'), true);
$fail_database = in_array($scenario, array('csrf-database', 'install-csrf'), true);

define('CACTI_VERSION', '1.2.32');

function __($text, ...$args) { return $args ? vsprintf($text, $args) : $text; }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function log_install_always(...$args) {}
function log_install_medium(...$args) {}
function log_install_high(...$args) {}
function log_install_debug(...$args) {}
function clean_up_lines($text) { return $text; }
function repair_automation() {}
function array_rekey($array, $key, $value) { return array(); }

function db_execute($sql, ...$args) {
	$GLOBALS['executed'][] = $sql;

	return true;
}

function db_execute_prepared(...$args) { return true; }
function db_fetch_cell_prepared(...$args) { return false; }

function read_config_option($name, $force = false) {
	return $GLOBALS['settings'][$name] ?? '';
}

function set_config_option($name, $value, $remote = false) {
	/* a database that keeps nothing, so the secret can not be read back */
	if (!$GLOBALS['fail_database']) {
		$GLOBALS['settings'][$name] = $value;
	}
}

function set_install_config_option($name, $value) {
	$GLOBALS['settings'][$name] = $value;

	if ($name == 'install_progress') {
		$GLOBALS['progress'][] = $value;
	}
}

function db_fetch_assoc($sql) {
	if (strpos($sql, 'install_tp_') === false) {
		return array();
	}

	return array(array('value' => 'Good.xml.gz'), array('value' => 'Tampered.xml.gz'));
}

function import_package_get_details($file) {
	return array('class' => 'device');
}

function import_package($file, ...$args) {
	$GLOBALS['imported'][] = basename($file);

	return ($GLOBALS['fail_template'] && basename($file) === 'Tampered.xml.gz') ? false : array();
}

function csrf_generate_secret() { return str_repeat('a', 64); }
function cacti_csrf_secret_is_valid($secret) { return is_string($secret) && strlen($secret) == 64; }
function cacti_csrf_external_secret_path($path) { return $path; }
function cacti_csrf_external_path_is_safe($path) { return $GLOBALS['scenario'] === 'csrf-create'; }
function cacti_csrf_read_external_secret($path) { return ''; }
function csrf_write_secret_atomic($path, $secret) { return false; }

function tail_file($file, $lines, $type, $filter, &$page_nr, &$total_rows) {
	$GLOBALS['tailed'][] = $file;

	return array();
}

function installer_call($installer, $method) {
	return (new ReflectionMethod(Installer::class, $method))->invoke($installer);
}

$installer = (new ReflectionClass(Installer::class))->newInstanceWithoutConstructor();

foreach (array('profile' => 1, 'defaultAutomation' => array(), 'errors' => array(), 'stepError' => false) as $name => $value) {
	(new ReflectionProperty(Installer::class, $name))->setValue($installer, $value);
}

switch ($scenario) {
	case 'template':
	case 'template-ok':
		print json_encode(array('failure' => installer_call($installer, 'installTemplate')));

		break;
	case 'csrf-external':
	case 'csrf-create':
		$config['path_csrf_secret'] = $root . '/csrf-secret.php';

		print json_encode(array('failure' => installer_call($installer, 'setCSRFSecret')));

		break;
	case 'csrf-database':
	case 'csrf-ok':
		print json_encode(array('failure' => installer_call($installer, 'setCSRFSecret')));

		break;
	case 'install-template':
	case 'install-csrf':
		/* a new install whose template fails, and an upgrade whose CSRF secret is not stored */
		$mode = $scenario == 'install-template' ? Installer::MODE_INSTALL : Installer::MODE_UPGRADE;

		(new ReflectionProperty(Installer::class, 'mode'))->setValue($installer, $mode);
		installer_call($installer, 'install');

		print json_encode(array(
			'error'    => $settings['install_error'] ?? null,
			'errors'   => $installer->getErrors(),
			'step'     => $installer->getStep(),
			'imported' => $imported,
			'stamped'  => in_array('TRUNCATE TABLE version', $executed, true),
			'server'   => in_array(Installer::PROGRESS_PROFILE_START, $progress, true),
			'upgraded' => isset($settings['install_cache_db']),
		));

		break;
	case 'log':
		$settings['path_cactilog'] = '/var/log/cacti/cacti.log';
		Installer::getInstallLog();

		print json_encode(array('tailed' => $tailed));

		break;
	case 'log-default':
		Installer::getInstallLog();

		print json_encode(array('tailed' => $tailed, 'default' => $root . '/log/cacti.log'));

		break;
	default:
		throw new RuntimeException('Unknown scenario');
}
