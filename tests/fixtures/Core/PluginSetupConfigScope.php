<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Issue #8914: legacy plugin setup.php files use $config at file level, so the
 * plugin list must include them with $config in scope. Runs the unchanged
 * plugin_get_install_links() from plugins.php without its auth/dispatch shell.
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

$base   = sys_get_temp_dir() . '/cacti-plugin-scope-' . bin2hex(random_bytes(6));
$plugin = 'scopefx' . bin2hex(random_bytes(3));
$path   = $base . '/plugins/' . $plugin;
mkdir($path, 0700, true);

define('CACTI_PATH_BASE', $base);
define('CACTI_PATH_PLUGINS', $base . '/plugins');
define('CACTI_PATH_URL', '/cacti/');

$config = ['base_path' => $base];

cacti_fixture_source_function($root . '/plugins.php', 'plugin_get_install_links', __NAMESPACE__);

function __esc(string $format, mixed ...$args) : string {
	return htmlspecialchars(vsprintf($format, $args), ENT_QUOTES);
}

function htmle(string $value) : string {
	return htmlspecialchars($value, ENT_QUOTES);
}

function plugin_required_installed(array $plugin, string $table) : string {
	return '';
}

set_error_handler(static function (int $severity, string $message, string $file, int $line) : bool {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

try {
	file_put_contents($path . '/INFO', "[info]\nname = $plugin\nversion = 1.0\n");
	file_put_contents($path . '/helper.php', '<?php function ' . $plugin . '_helper() { return true; }');
	file_put_contents($path . '/setup.php', '<?php include_once($config["base_path"] . "/plugins/' . $plugin . '/helper.php");' .
		' function plugin_' . $plugin . '_has_data() { return ' . $plugin . '_helper(); }' .
		' function plugin_' . $plugin . '_remove_data() { }');

	$links = plugin_get_install_links(['plugin' => $plugin, 'status' => 0], 'plugin_config');

	if (!str_contains($links, 'action=remove_data&amp;plugin=' . $plugin)) {
		throw new RuntimeException('Legacy setup.php did not see $config while building install links');
	}
} finally {
	restore_error_handler();

	foreach (['setup.php', 'helper.php', 'INFO'] as $file) {
		@unlink($path . '/' . $file);
	}
	@rmdir($path);
	@rmdir($base . '/plugins');
	@rmdir($base);
}

print json_encode(['passed' => 'plugin-setup-config-scope'], JSON_THROW_ON_ERROR) . PHP_EOL;
