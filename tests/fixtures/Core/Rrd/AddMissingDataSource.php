<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Update an RRDfile that lacks a Data Source Cacti defines, through rrdtool_function_update() or
 * boost_rrdtool_function_update() against a real RRDtool, with 'Add Missing Data Sources' on or off.
 * Usage: AddMissingDataSource.php <poller|boost|edges|append> <on|off> [defined|undefined|two|numeric|old] */
$root = dirname(__DIR__, 4);
require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';

$path    = $argv[1] ?? 'poller';
$setting = ($argv[2] ?? 'off') === 'on' ? 'on' : '';
$mode    = $argv[3] ?? 'defined';
$defined = $mode !== 'undefined';
$names   = $mode === 'two' ? array('extra', 'extra2') : ($mode === 'numeric' ? array('123') : array('extra'));

$binary    = getenv('RRDTOOL_BINARY');
$directory = sys_get_temp_dir() . '/cacti-add-ds-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$log = $directory . '/cacti.log';
$config = ['is_web' => false, 'cacti_server_os' => 'unix', 'base_path' => $root, 'config_options_array' => [
	'rrdtool_version' => $mode === 'old' ? '1.4.9' : '1.7.2', 'storage_location' => 0, 'path_rrdtool' => $binary,
	'path_rrdtool_default_font' => '', 'i18n_language_support' => '0',
	'log_destination' => 1, 'log_verbosity' => POLLER_VERBOSITY_LOW, 'path_cactilog' => $log,
	'selective_device_debug' => '', 'selective_plugin_debug' => '',
	'rrd_add_missing_ds' => $setting,
]];
require $root . '/include/global_languages.php';
require $root . '/lib/auth.php';
require $root . '/lib/plugins.php';
require $root . '/lib/html.php';
$data_source_types = array(1 => 'GAUGE', 2 => 'COUNTER', 3 => 'DERIVE', 4 => 'ABSOLUTE', 5 => 'COMPUTE', 6 => 'DCOUNTER', 7 => 'DDERIVE');
define('IN_CACTI_INSTALL', true);
$config += ['poller_id' => 1, 'connection' => false, 'url_path' => '/'];

$GLOBALS['fixture_ds_row'] = $defined ? array('data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => 'U') : array();

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array()) {
		if (strpos($sql, 'FROM data_local') !== false) {
			return array('host_id' => 3, 'snmp_query_id' => 4, 'snmp_index' => '5');
		}

		if (isset($GLOBALS['fixture_ds_rows'][$params[1] ?? ''])) {
			return $GLOBALS['fixture_ds_rows'][$params[1]];
		}

		return strpos($sql, 'data_template_rrd') !== false && in_array($params[1] ?? '', array('extra', 'extra2', '123'), true) ? $GLOBALS['fixture_ds_row'] : array();
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array()) {
		return strpos($sql, 'ifHighSpeed') !== false ? '10' : false;
	}
}

if (!function_exists('substitute_snmp_query_data')) {
	function substitute_snmp_query_data($string, $host_id, $snmp_query_id, $snmp_index) {
		return $string === '|query_ifMaxValue|' ? '5000' : ($string === '|query_ifZero|' ? '0' : $string);
	}
}

require $root . '/lib/rrd.php';

if ($path === 'append') {
	$rrd = $directory . '/append.rrd';
	$cmd = escapeshellarg($binary);
	$file = escapeshellarg($rrd);

	try {
		exec("$cmd create $file --start 1700000040 --step 60 DS:old:GAUGE:120:U:U RRA:AVERAGE:0.5:1:1000 RRA:MAX:0.5:2:1000", $output, $status);
		if ($status !== 0) {
			throw new RuntimeException('Could not create the two-archive fixture');
		}

		exec("$cmd update $file 1700000100:42", $output, $status);
		if ($status !== 0) {
			throw new RuntimeException('Could not seed the original sample');
		}

		$ds = ['name' => 'extra', 'type' => 'GAUGE', 'heartbeat' => 120, 'min' => 0, 'max' => 100];
		$result = rrd_datasource_add([$rrd], [$ds], false);
		exec("$cmd lastupdate $file", $before);
		exec("$cmd update $file 1700000160:43:12", $output, $status);
		exec("$cmd lastupdate $file", $after);
		print json_encode([$result, trim(end($before)), $status, trim(end($after))], JSON_THROW_ON_ERROR);
	} finally {
		foreach (glob($directory . '/*') as $temporary) {
			unlink($temporary);
		}
		rmdir($directory);
	}

	exit;
}

if ($path === 'boost') {
	require $root . '/lib/boost.php';
}

if ($path === 'edges') {
	$GLOBALS['fixture_ds_rows'] = array(
		'speed'   => array('data_source_type_id' => 2, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifSpeed|'),
		'field'   => array('data_source_type_id' => 3, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifMaxValue|'),
		'gauge'   => array('data_source_type_id' => 1, 'rrd_heartbeat' => 300, 'rrd_minimum' => '10', 'rrd_maximum' => '5'),
		'counter' => array('data_source_type_id' => 2, 'rrd_heartbeat' => 300, 'rrd_minimum' => '10', 'rrd_maximum' => '5'),
		'badtype' => array('data_source_type_id' => 99, 'rrd_heartbeat' => 300, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'),
		'qzero'   => array('data_source_type_id' => 2, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => '|query_ifZero|'),
		'spaced'  => array('data_source_type_id' => 1, 'rrd_heartbeat' => ' 300 ', 'rrd_minimum' => ' 5 ', 'rrd_maximum' => ' 10 '),
		'badhb'   => array('data_source_type_id' => 1, 'rrd_heartbeat' => '6e2', 'rrd_minimum' => '0', 'rrd_maximum' => 'U'),
		'compute' => array('data_source_type_id' => 5, 'rrd_heartbeat' => 600, 'rrd_minimum' => '0', 'rrd_maximum' => 'U'),
		'sci'     => array('data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '-1e3', 'rrd_maximum' => '1e12'),
		'half'    => array('data_source_type_id' => 1, 'rrd_heartbeat' => 600, 'rrd_minimum' => '.5', 'rrd_maximum' => '5.'),
	);

	try {
		$rrd = $directory . '/edges_7.rrd';
		exec(escapeshellarg($binary) . ' create ' . escapeshellarg($rrd) . ' --start 1700000000 --step 10 DS:traffic_in:GAUGE:600:0:U RRA:LAST:0.5:1:100', $unused, $status);

		$specs = array();
		foreach (array('speed', 'field', 'gauge', 'counter', 'badtype', 'nothing', 'qzero', 'spaced', 'badhb', 'compute', 'sci', 'half') as $name) {
			$specs[$name] = rrdtool_missing_ds_spec(7, $name);
		}

		$missing_error = "ERROR: unknown DS name 'extra'";

		if ($mode === 'old') {
			echo json_encode(['added' => rrdtool_add_missing_ds(7, $rrd, 'traffic_in:extra', $missing_error), 'log' => is_file($log) ? file_get_contents($log) : ''], JSON_THROW_ON_ERROR), "\n";

			exit(0);
		}

		symlink($rrd, $directory . '/link.rrd');

		$edges = array(
			'symlink'    => rrdtool_add_missing_ds(7, $directory . '/link.rrd', 'traffic_in:extra', $missing_error),
			'link_kept'  => is_link($directory . '/link.rrd'),
			'newline'    => cacti_rrdtool_valid_ds_name("extra\n"),
			'unreadable' => rrdtool_add_missing_ds(7, $directory . '/missing.rrd', 'traffic_in:extra', $missing_error),
			'none'       => rrdtool_add_missing_ds(7, $rrd, 'traffic_in', $missing_error),
			'no_tmpl'    => rrdtool_add_missing_ds(7, $rrd, '', $missing_error),
		);

		chmod($rrd, 0400);
		$edges['read_only'] = rrdtool_add_missing_ds(7, $rrd, 'traffic_in:extra2', $missing_error);
		chmod($rrd, 0600);

		$owner   = array('uid' => fileowner($rrd), 'gid' => filegroup($rrd), 'mode' => 0640);
		$restore = array('mode' => rrdtool_restore_file_ownership($rrd, $owner));
		clearstatcache(true, $rrd);
		$restore['mode_now'] = sprintf('%o', fileperms($rrd) & 0777);
		$restore['group']    = rrdtool_restore_file_ownership($rrd, array('uid' => fileowner($rrd), 'gid' => 0, 'mode' => 0640));
		$restore['owner']    = rrdtool_restore_file_ownership($rrd, array('uid' => fileowner($rrd) + 1, 'gid' => filegroup($rrd), 'mode' => 0640));
		$restore['gone']     = rrdtool_restore_file_ownership($directory . '/gone.rrd', array('uid' => 0, 'gid' => 0, 'mode' => 0640));
		$restore['root']     = function_exists('posix_getuid') && posix_getuid() == 0;


		echo json_encode(['specs' => $specs, 'edges' => $edges, 'restore' => $restore, 'root' => $restore['root'], 'log' => is_file($log) ? file_get_contents($log) : ''], JSON_THROW_ON_ERROR), "\n";
	} finally {
		foreach (glob($directory . '/*') as $file) {
			unlink($file);
		}
		rmdir($directory);
	}

	exit(0);
}

$pipe = false;

try {
	$rrd = $directory . '/add_ds_7.rrd';
	exec(escapeshellarg($binary) . ' create ' . escapeshellarg($rrd) . ' --start 1700000000 --step 10 DS:traffic_in:GAUGE:600:0:U RRA:LAST:0.5:1:100', $unused, $status);
	if ($status !== 0) {
		throw new RuntimeException('Unable to create the test RRD.');
	}

	$pipe    = rrd_init(false, true);
	$results = array();

	foreach (array(1700000010 => 1, 1700000020 => 2) as $time => $value) {
		if ($path === 'boost') {
			$values    = $time . ':' . implode(':', array_fill(0, count($names) + 1, $value));
			$results[] = trim(boost_rrdtool_function_update(7, $rrd, 'traffic_in:' . implode(':', $names), $values, $pipe));
		} else {
			$updates   = [$rrd => ['local_data_id' => 7, 'data_template_id' => 0, 'times' => [$time => array_fill_keys(array_merge(array('traffic_in'), $names), $value)]]];
			$results[] = rrdtool_function_update($updates, $pipe, array(), $updated);
		}
	}

	rrd_close($pipe);
	$pipe = false;

	$info = array();
	exec(escapeshellarg($binary) . ' info ' . escapeshellarg($rrd), $info);
	$extra = array_values(preg_grep('/^ds\[extra\]\.(type|minimal_heartbeat|min|max) /', $info));
	$extra2 = array_values(preg_grep('/^ds\[extra2\]\.type /', $info));

	$last = array();
	exec(escapeshellarg($binary) . ' lastupdate ' . escapeshellarg($rrd), $last);

	$notemplate = null;

	if ($path === 'boost') {
		$pipe       = rrd_init(false, true);
		$values     = '1700000030:' . implode(':', array_fill(0, count(rrdtool_file_ds_names($rrd)), 3));
		$notemplate = trim(boost_rrdtool_function_update(7, $rrd, '', $values, $pipe));
		rrd_close($pipe);
		$pipe = false;
	}

	echo json_encode([
		'results'    => $results,
		'extra'      => $extra,
		'extra2'     => $extra2,
		'notemplate' => $notemplate,
		'lastupdate' => trim(end($last)),
		'log'        => is_file($log) ? file_get_contents($log) : '',
	], JSON_THROW_ON_ERROR), "\n";
} finally {
	if ($pipe !== false) {
		rrd_close($pipe);
	}
	foreach (glob($directory . '/*') as $file) {
		unlink($file);
	}
	rmdir($directory);
}
