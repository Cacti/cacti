<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Run rrdtool_function_update() against a real RRDtool through the pipe a caller opens.
 * Usage: UpdatePipeAcknowledgement.php <write-only|acknowledged> <template> */
$root = dirname(__DIR__, 4);
require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';

$binary    = getenv('RRDTOOL_BINARY');
$directory = sys_get_temp_dir() . '/cacti-update-ack-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$log = $directory . '/cacti.log';
$config = ['is_web' => false, 'cacti_server_os' => 'unix', 'base_path' => $root, 'config_options_array' => [
	'rrdtool_version' => '1.7.2', 'storage_location' => 0, 'path_rrdtool' => $binary,
	'path_rrdtool_default_font' => '', 'i18n_language_support' => '0',
	'log_destination' => 1, 'log_verbosity' => POLLER_VERBOSITY_LOW, 'path_cactilog' => $log,
	'selective_device_debug' => '', 'selective_plugin_debug' => '',
]];
require $root . '/include/global_languages.php';
require $root . '/lib/auth.php';
require $root . '/lib/plugins.php';
require $root . '/lib/html.php';
define('IN_CACTI_INSTALL', true);
$config += ['poller_id' => 1, 'connection' => false, 'url_path' => '/'];
require $root . '/lib/rrd.php';

$pipe = false;

try {
	$rrd = $directory . '/user_rt_7.rrd';
	exec(escapeshellarg($binary) . ' create ' . escapeshellarg($rrd) . ' --start 1700000000 --step 10 DS:traffic_in:GAUGE:600:0:U RRA:LAST:0.5:1:100', $unused, $status);
	if ($status !== 0) {
		throw new RuntimeException('Unable to create the test RRD.');
	}

	// poller_realtime.php opens its pipe with rrd_init(); the main poller asks for acknowledgements.
	$pipe = ($argv[1] ?? '') === 'acknowledged' ? rrd_init(false, true) : rrd_init(false);
	$updates = [$rrd => ['local_data_id' => 7, 'data_template_id' => 0, 'times' => [
		1700000010 => [$argv[2] ?? 'traffic_in' => 1],
		1700000020 => [$argv[2] ?? 'traffic_in' => 2],
		1700000030 => [$argv[2] ?? 'traffic_in' => 3],
	]]];
	$count = rrdtool_function_update($updates, $pipe, array(), $updated);
	rrd_close($pipe);
	$pipe = false;

	$last = array();
	exec(escapeshellarg($binary) . ' lastupdate ' . escapeshellarg($rrd), $last);

	echo json_encode([
		'count'      => $count,
		'updated'    => array_keys($updated[7] ?? array()),
		'lastupdate' => trim(end($last)),
		'log'        => is_file($log) ? file_get_contents($log) : '',
	], JSON_THROW_ON_ERROR), "\n";
} finally {
	if ($pipe !== false) {
		rrd_close($pipe);
	}
	foreach (glob($directory . '/*') as $path) {
		unlink($path);
	}
	rmdir($directory);
}
