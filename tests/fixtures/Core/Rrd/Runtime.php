<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Loads the unchanged lib/rrd.php into a fixture process, with settings in place of the database
 * and a private directory that is removed when the process ends. lib/database.php is not loaded, so
 * a fixture may declare the db_* functions its scenario reads. Require it from the fixture's top
 * level: $root, $binary, $directory, $log and $config are left in the global scope. */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/RequestCoverage.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/functions.php';

$binary    = (string) getenv('RRDTOOL_BINARY');
$directory = sys_get_temp_dir() . '/cacti-rrd-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$log    = $directory . '/cacti.log';
$config = ['is_web' => false, 'cacti_server_os' => 'unix', 'base_path' => $root, 'config_options_array' => [
	'rrdtool_version' => '1.7.2', 'storage_location' => 0, 'path_rrdtool' => $binary,
	'path_rrdtool_default_font' => '', 'i18n_language_support' => '0',
	'log_destination' => 1, 'log_verbosity' => POLLER_VERBOSITY_LOW, 'path_cactilog' => $log,
	'selective_device_debug' => '', 'selective_plugin_debug' => '',
]];
require_once $root . '/include/global_languages.php';
require_once $root . '/lib/auth.php';
require_once $root . '/lib/plugins.php';
require_once $root . '/lib/html.php';
define('IN_CACTI_INSTALL', true);
$config += ['poller_id' => 1, 'connection' => false, 'url_path' => '/', 'library_path' => $root . '/lib', 'include_path' => $root . '/include'];
require_once $root . '/lib/rrd.php';

register_shutdown_function(static function () use ($directory) : void {
	foreach (glob($directory . '/*') as $path) {
		unlink($path);
	}

	rmdir($directory);
});

/* Creates an RRDfile in the private directory with the real RRDtool and returns its path. */
function cacti_rrd_runtime_create(string $name, string $definition) : string {
	global $binary, $directory;

	$rrd = $directory . '/' . $name;
	exec(escapeshellarg($binary) . ' create ' . escapeshellarg($rrd) . ' ' . $definition, $unused, $status);

	if ($status !== 0) {
		throw new RuntimeException('Unable to create the test RRD.');
	}

	return $rrd;
}

/* Writes a shell script that stands in for RRDtool and returns its path. */
function cacti_rrd_runtime_script(string $name, string $body) : string {
	global $directory;

	$script = $directory . '/' . $name;
	file_put_contents($script, "#!/bin/sh\n" . $body);
	chmod($script, 0700);

	return $script;
}

/* The log the run wrote, or an empty string. */
function cacti_rrd_runtime_log() : string {
	global $log;

	return is_file($log) ? file_get_contents($log) : '';
}
