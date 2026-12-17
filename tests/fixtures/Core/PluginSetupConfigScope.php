<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Issue #8914: legacy plugin setup.php files use $config at file level, so
 * every Cacti function that includes them must keep $config in scope. Runs the
 * unchanged plugin list and plugin lifecycle functions against such a plugin,
 * and checks that a failing install hook logs where it failed.
 */

namespace CactiPluginSetupScopeFixture;

use ErrorException;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

$base = sys_get_temp_dir() . '/cacti-plugin-scope-' . bin2hex(random_bytes(6));
mkdir($base . '/plugins', 0700, true);

define('CACTI_PATH_BASE', $base);
define('CACTI_PATH_PLUGINS', $base . '/plugins');
define('CACTI_PATH_URL', '/cacti/');

$config = ['base_path' => $base];
$logged = [];

// The namespaced slices resolve their unqualified catch (Throwable) here.
class_alias('Throwable', __NAMESPACE__ . '\\Throwable');

cacti_fixture_source_function($root . '/plugins.php', 'plugin_get_install_links', __NAMESPACE__);

foreach (['api_plugin_install', 'api_plugin_uninstall', 'api_plugin_remove_data'] as $function) {
	cacti_fixture_source_function($root . '/lib/plugins.php', $function, __NAMESPACE__);
}

function __(string $format, mixed ...$args) : string {
	return vsprintf($format, $args);
}

function __esc(string $format, mixed ...$args) : string {
	return htmlspecialchars(vsprintf($format, $args), ENT_QUOTES);
}

function htmle(string $value) : string {
	return htmlspecialchars($value, ENT_QUOTES);
}

function cacti_log(string $message, mixed ...$args) : void {
	$GLOBALS['logged'][] = $message;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function raise_message(string $name, string $message, int $level) : void {
}

function get_username() : string {
	return 'fixture';
}

function plugin_required_installed(array $plugin, string $table) : string {
	return '';
}

function api_plugin_get_dependencies(string $plugin) : array {
	return [];
}

function api_plugin_can_install(string $plugin, string &$message) : bool {
	return true;
}

function api_plugin_hooks_found(string $plugin) : bool {
	return false;
}

function api_plugin_realms_found(string $plugin) : bool {
	return false;
}

function api_plugin_db_changes_remove(string $plugin) : void {
}

function api_plugin_disable_hooks_all(string $plugin) : void {
}

function api_plugin_unregister_notification(string $plugin, string $pattern = '') : void {
	$GLOBALS['unregistered_notifications'][] = $plugin;
}

function db_fetch_assoc_prepared(string $query, array $params, bool $log = true) : array {
	return [];
}

function db_execute_prepared(string $query, array $params = []) : bool {
	return true;
}

// Each case needs its own plugin because Cacti loads setup.php with require_once.
function legacy_plugin(string $label, string $functions) : string {
	$plugin = 'scope' . $label . bin2hex(random_bytes(3));
	$path   = CACTI_PATH_PLUGINS . '/' . $plugin;
	mkdir($path);
	file_put_contents($path . '/INFO', "[info]\nname = $plugin\nversion = 1.0\n");
	file_put_contents($path . '/helper.php', '<?php function ' . $plugin . '_helper() { return true; }');
	file_put_contents($path . '/setup.php', '<?php include_once($config["base_path"] . "/plugins/' . $plugin . '/helper.php");' .
		' $GLOBALS["' . $plugin . '_base"] = $config["base_path"];' . str_replace('__PLUGIN__', $plugin, $functions));

	return $plugin;
}

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

set_error_handler(static function (int $severity, string $message, string $file, int $line) : bool {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

try {
	$plugin = legacy_plugin('list', ' function plugin___PLUGIN___has_data() { return __PLUGIN___helper(); } function plugin___PLUGIN___remove_data() { }');
	$links  = plugin_get_install_links(['plugin' => $plugin, 'status' => 0], 'plugin_config');
	check(str_contains($links, 'action=remove_data&amp;plugin=' . $plugin), 'Plugin list did not load a legacy setup.php with $config');

	foreach (['uninstall' => 'api_plugin_uninstall', 'removedata' => 'api_plugin_remove_data'] as $label => $function) {
		$plugin = legacy_plugin($label, ' function plugin___PLUGIN___remove_data() { }');
		(__NAMESPACE__ . '\\' . $function)($plugin);
		check(($GLOBALS[$plugin . '_base'] ?? null) === $base, $function . ' did not expose $config to setup.php');
		check($label !== 'uninstall' || in_array($plugin, $GLOBALS['unregistered_notifications'] ?? [], true), 'api_plugin_uninstall did not unregister the plugin notifications');
	}

	$plugin = legacy_plugin('install', ' function plugin___PLUGIN___version() { return ["longname" => "Scope", "author" => "Cacti", "version" => "1.0"]; }' .
		' function plugin___PLUGIN___install() { throw new \Error("Fixture install failure"); }');
	check(api_plugin_install($plugin) === false, 'A throwing install hook must fail the installation');
	check(($GLOBALS[$plugin . '_base'] ?? null) === $base, 'api_plugin_install did not expose $config to setup.php');
	check(in_array("ERROR: Plugin '$plugin' install hook threw Error: Fixture install failure in /plugins/$plugin/setup.php on line 1.", $logged, true),
		'Install hook failure must log its message, file and line');
} finally {
	restore_error_handler();

	foreach (glob(CACTI_PATH_PLUGINS . '/*/*') ?: [] as $file) {
		unlink($file);
	}

	foreach (glob(CACTI_PATH_PLUGINS . '/*') ?: [] as $directory) {
		rmdir($directory);
	}
	rmdir(CACTI_PATH_PLUGINS);
	rmdir($base);
}

print json_encode(['passed' => 'plugin-setup-config-scope'], JSON_THROW_ON_ERROR) . PHP_EOL;
