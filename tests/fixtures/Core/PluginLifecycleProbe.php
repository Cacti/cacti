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
 * Runs the unchanged plugin management code for one case per process and
 * prints a JSON verdict. The plugins live in a temporary plugins directory and
 * plugin_config is an array, so a broken setup.php, an INFO file and the
 * Plugins page actions can be exercised without a database.
 *
 *   include                  api_plugin_include_setup() on a good, broken and missing setup.php
 *   include_scope            api_plugin_include_setup() of a setup.php that reads $config at file scope
 *   uninstall_broken         api_plugin_uninstall() of a plugin whose setup.php does not parse
 *   install_broken           api_plugin_install() of the same plugin
 *   check_config_broken      api_plugin_check_config() of the same plugin
 *   can_install              api_plugin_can_install() with a missing and an old dependency
 *   required_by              api_plugin_required_by() reading the INFO requirements
 *   required_by_status       api_plugin_required_by() with dependents awaiting configuration or upgrade
 *   required_installed       plugins.php plugin_required_installed() for a capitalised name
 *   console_page             is_console_page() with each kind of plugin answer
 *   page <mode> <id> [header] the plugins.php action block
 */

namespace PluginLifecycleProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

define('CACTI_VERSION', '1.2.32');

$plugin_dir = sys_get_temp_dir() . '/cacti-plugin-lifecycle-' . getmypid();
register_shutdown_function(static function () use ($plugin_dir) : void {
	foreach (glob($plugin_dir . '/*/*') as $file) {
		unlink($file);
	}
	foreach (glob($plugin_dir . '/*') as $dir) {
		rmdir($dir);
	}
	if (is_dir($plugin_dir)) {
		rmdir($plugin_dir);
	}
});

$GLOBALS['probe'] = array(
	'dir'      => $plugin_dir,
	'config'   => array(),
	'messages' => array(),
	'log'      => array(),
	'calls'    => array(),
	'request'  => array(),
	'redirect' => null
);

function make_plugin($name, $info, $setup) {
	$dir = $GLOBALS['probe']['dir'] . '/' . $name;
	mkdir($dir, 0700, true);

	if ($info !== null) {
		file_put_contents($dir . '/INFO', "[info]\nname = $name\nversion = 1.0\n" . $info);
	}

	if ($setup !== null) {
		file_put_contents($dir . '/setup.php', $setup);
	}
}

function __($text, ...$args) {
	return $args ? vsprintf($text, $args) : $text;
}
function raise_message($id, $message = '', $level = MESSAGE_LEVEL_NONE) {
	$GLOBALS['probe']['messages'][$id] = $message;
}
function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['probe']['log'][] = $message;
}
function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}
function cacti_version_compare($version1, $version2, $operator = '>') {
	return version_compare((string) $version1, (string) $version2, $operator);
}
function cacti_plugin_path($plugin, $relative = '') {
	$path = $GLOBALS['probe']['dir'] . '/' . $plugin . ($relative !== '' ? '/' . $relative : '');

	return file_exists($path) ? $path : false;
}
function db_fetch_assoc($sql) {
	/* apply the query's status condition, so a narrower one is noticed */
	if (preg_match('/status >= (-?\d+)/', $sql, $match)) {
		$matches = function ($status) use ($match) { return $status >= (int) $match[1]; };
	} elseif (preg_match('/status IN \(([^)]*)\)/', $sql, $match)) {
		$matches = function ($status) use ($match) { return in_array($status, array_map('intval', explode(',', $match[1])), true); };
	} else {
		throw new \RuntimeException('Unexpected plugin_config query');
	}

	$rows = array();
	foreach ($GLOBALS['probe']['config'] as $directory => $status) {
		if ($matches($status)) {
			$rows[] = array('directory' => $directory);
		}
	}
	sort($rows);

	return $rows;
}
function db_fetch_row_prepared($sql, $params = array()) {
	$status = $GLOBALS['probe']['config'][$params[0]] ?? null;

	return $status === null ? array() : array('directory' => $params[0], 'status' => $status);
}
function db_fetch_cell_prepared($sql, $params = array()) {
	if (strpos($sql, 'SELECT version') !== false) {
		return isset($GLOBALS['probe']['config'][$params[0]]) ? $GLOBALS['probe']['version'][$params[0]] : false;
	}

	return false;
}
function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe']['calls'][] = trim(preg_replace('/\s+/', ' ', $sql));
}
function record() {
	$GLOBALS['probe']['calls'][] = substr(strrchr('\\' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'], '\\'), 1);
}
function api_plugin_hooks_found($plugin) { record(); return true; }
function api_plugin_realms_found($plugin) { record(); return true; }
function api_plugin_remove_hooks($plugin) { record(); }
function api_plugin_remove_realms($plugin) { record(); }
function api_plugin_db_changes_remove($plugin) { record(); }
function api_plugin_replicate_config() { record(); }
if (($argv[1] ?? '') === 'page') {
	function api_plugin_install($plugin) { record(); }
	function api_plugin_uninstall($plugin, $tables = true) { record(); }
	function api_plugin_movedown($plugin) { record(); }
}
function isset_request_var($name) {
	return array_key_exists($name, $GLOBALS['probe']['request']);
}
function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}
function get_request_var($name, $default = '') {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}
function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
	return $GLOBALS['probe']['request'][$name] ?? '';
}
function sanitize_search_string($string) {
	return $string;
}
function csrf_require_post() {
}
function api_plugin_hook_function($name, $data = null) {
	return array_key_exists('answer', $GLOBALS['probe']) ? $GLOBALS['probe']['answer'] : $data;
}
class Redirect extends \RuntimeException {
}
function header($value, $replace = true, $response_code = 0) {
	throw new Redirect($value);
}

$lib     = $root . '/lib/plugins.php';
$page    = $root . '/plugins.php';
$case    = $argv[1] ?? '';
$verdict = array();

make_plugin('good', 'compat = 1.2.0', "<?php\nfunction plugin_good_check_config() { return true; }\n");
make_plugin('broken', 'compat = 1.2.0', "<?php\nfunction plugin_broken_uninstall( {\n");
make_plugin('monitor', "compat = 1.2.0\nrequires = thold:1.2.1", "<?php\n");
make_plugin('tholdx', "compat = 1.2.0\nrequires = tholdextra", "<?php\n");
make_plugin('thold', 'compat = 1.2.0', "<?php\n");
make_plugin('dep', "compat = 1.2.0\nrequires = missing:1.0 old:2.0", "<?php\n");
make_plugin('newer', 'compat = 9.9.9', "<?php\n");
/* its INFO file names another plugin, the setup functions match the directory */
make_plugin('mismatch', "compat = 1.2.0\nname = other", "<?php\nfunction plugin_mismatch_install() {}\n");
make_plugin('scoped', 'compat = 1.2.0', "<?php\n\$GLOBALS['probe']['scoped'] = isset(\$config) ? \$config['url_path'] : null;\n");

$config = array('url_path' => '/cacti/');

foreach (array('api_plugin_include_setup', 'api_plugin_check_config', 'api_plugin_get_dependencies', 'api_plugin_installed', 'api_plugin_minimum_version', 'api_plugin_required_by') as $function) {
	cacti_fixture_source_function($lib, $function, __NAMESPACE__);
}

switch ($case) {
	case 'include':
		$verdict['good']    = api_plugin_include_setup('good');
		$verdict['broken']  = api_plugin_include_setup('broken');
		$verdict['missing'] = api_plugin_include_setup('nothere');

		break;
	case 'include_scope':
		$verdict['loaded'] = api_plugin_include_setup('scoped');
		$verdict['config'] = $GLOBALS['probe']['scoped'];

		break;
	case 'uninstall_broken':
		cacti_fixture_source_function($lib, 'api_plugin_uninstall', __NAMESPACE__);
		api_plugin_uninstall('broken');

		break;
	case 'install_broken':
		cacti_fixture_source_function($lib, 'api_plugin_install', __NAMESPACE__);
		cacti_fixture_source_function($lib, 'api_plugin_can_install', __NAMESPACE__);
		$verdict['installed'] = api_plugin_install('broken');

		break;
	case 'check_config_broken':
		$verdict['broken'] = api_plugin_check_config('broken');
		$verdict['good']   = api_plugin_check_config('good');

		break;
	case 'can_install':
		cacti_fixture_source_function($lib, 'api_plugin_can_install', __NAMESPACE__);
		$GLOBALS['probe']['config']  = array('old' => 4);
		$GLOBALS['probe']['version'] = array('old' => '1.0');
		$message = '';
		$verdict['proceed'] = api_plugin_can_install('dep', $message);
		$verdict['message'] = $message;

		break;
	case 'required_by':
		$GLOBALS['probe']['config'] = array('monitor' => 1, 'tholdx' => 4, 'good' => 1, 'thold' => 1);
		$verdict['thold']   = api_plugin_required_by('thold');
		$verdict['monitor'] = api_plugin_required_by('monitor');

		break;
	case 'required_by_status':
		make_plugin('awaitcfg', "compat = 1.2.0\nrequires = thold", "<?php\n");
		make_plugin('awaitupg', "compat = 1.2.0\nrequires = thold", "<?php\n");
		make_plugin('notinst', "compat = 1.2.0\nrequires = thold", "<?php\n");
		$GLOBALS['probe']['config'] = array('awaitcfg' => 2, 'awaitupg' => 3, 'notinst' => 0, 'thold' => 1);
		$verdict['thold'] = api_plugin_required_by('thold');

		break;
	case 'required_installed':
		cacti_fixture_source_function($lib, 'api_plugin_can_install', __NAMESPACE__);
		cacti_fixture_source_function($page, 'plugin_required_installed', __NAMESPACE__);
		$GLOBALS['probe']['config'] = array();
		$verdict['message'] = plugin_required_installed(array('directory' => 'monitor', 'infoname' => 'Monitor'), 'temp');

		break;
	case 'console_page':
		$GLOBALS['menu'] = array();
		cacti_fixture_source_function($root . '/lib/html.php', 'is_console_page', __NAMESPACE__);
		foreach (array('false' => false, 'null' => null, 'true' => true, 'same' => 'clog.php', 'changed' => 'index.php') as $label => $answer) {
			$GLOBALS['probe']['answer'] = $answer;
			$verdict[$label] = is_console_page('clog.php');
		}

		break;
	case 'page':
		foreach (array('plugin_is_compatible', 'plugin_load_info_file', 'plugin_load_info_defaults') as $function) {
			cacti_fixture_source_function($lib, $function, __NAMESPACE__);
		}
		$GLOBALS['probe']['config']  = array('monitor' => 1, 'thold' => 1, 'good' => 1);
		$GLOBALS['probe']['request'] = array('mode' => $argv[2], 'id' => $argv[3]);
		if (!empty($argv[4])) {
			$GLOBALS['probe']['request']['header'] = 'false';
		}
		$_SESSION['sess_plugins_state'] = -99;

		try {
			cacti_fixture_source_block($page, __NAMESPACE__, '/^(if \(isset_request_var\(\'mode\'\).*?^\})$/ms', array(
				'pluginslist'        => array('monitor', 'thold', 'good'),
				'plugins_integrated' => array('spikekill'),
				'modes'              => array('install', 'uninstall', 'movedown')
			));
		} catch (Redirect $e) {
			$GLOBALS['probe']['redirect'] = $e->getMessage();
		}

		break;
	default:
		fwrite(STDERR, "unknown case $case\n");
		exit(1);
}

print json_encode($verdict + array(
	'messages' => $GLOBALS['probe']['messages'],
	'log'      => $GLOBALS['probe']['log'],
	'calls'    => $GLOBALS['probe']['calls'],
	'redirect' => $GLOBALS['probe']['redirect']
));
