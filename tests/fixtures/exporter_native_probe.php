<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);
$root = dirname(__DIR__, 2);
require $root . '/include/config.php';

if (getenv('CACTI_SNMP_INTEGRATION') !== '1' || !str_starts_with($database_default, 'cacti_snmp_') ||
	(!str_starts_with($database_hostname, '/tmp/cacti-snmp-fixture-') && $database_hostname !== '127.0.0.1')) {
	throw new RuntimeException('Task-owned fixture database required.');
}
$endpoint = getenv('CACTI_GPU_FIXTURE_HTTP');

if (!is_string($endpoint) || !preg_match('/^http:\/\/127[.]0[.]0[.]1:[0-9]+$/D', $endpoint)) {
	throw new RuntimeException('Local disposable exporter endpoint required.');
}
$rra_path = sys_get_temp_dir() . '/cacti-snmp-fixture-rra-' . bin2hex(random_bytes(8));

if (!mkdir($rra_path, 0700)) {
	throw new RuntimeException('Cannot create fixture RRD directory.');
}
putenv('CACTI_TEST_BOOTSTRAP=0');
require $root . '/include/cli_check.php';
$config['rra_path'] = $rra_path;

foreach (['import', 'utility', 'poller', 'api_automation', 'api_device', 'api_graph', 'api_data_source', 'template', 'data_query', 'rrd'] as $library) {
	require_once $root . '/lib/' . $library . '.php';
}
require_once $root . '/install/snmp_templates.php';
require_once $root . '/lib/exporter.php';
require_once __DIR__ . '/exporter_native_acceptance.php';
$host_id          = 0;
$fixture_settings = [];

foreach (['path_php_binary' => PHP_BINARY, 'path_webroot' => $root, 'path_rrdtool' => getenv('CACTI_SNMP_RRDTOOL') ?: '/usr/bin/rrdtool'] as $key => $value) {
	$fixture_settings[$key] = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', [$key]);
	set_config_option($key, $value);
}

try {
	if (install_builtin_snmp_import('SNMP_Network.xml', 1) === false) {
		throw new RuntimeException('Native bundle import failed.');
	}
	db_execute_prepared('INSERT INTO host (description, hostname, snmp_version, snmp_community, poller_id, status, availability_method) VALUES (?, ?, 0, ?, ?, 3, 0)',
		['Exporter fixture ' . bin2hex(random_bytes(6)), '127.0.0.1', '', cacti_exporter_poller_id()]);
	$host_id = (int) db_fetch_insert_id();

	if ($host_id < 1) {
		throw new RuntimeException('Exporter-only fixture device creation failed.');
	}
	$result     = builtin_exporter_fixture_acceptance($host_id, $endpoint);
	require_once __DIR__ . '/infiniband_native_acceptance.php';
	$result['infiniband'] = builtin_infiniband_fixture_acceptance($host_id, $endpoint);
	require_once __DIR__ . '/host_fractional_native_acceptance.php';
	$result['host_fractional_upgrade'] = builtin_host_fractional_upgrade_acceptance($host_id, $endpoint);
	$assertions                        = 0;

	foreach ($result as $category => $items) {
		foreach ($items as $key => $value) {
			$assertions++;
			$expected = $category === 'indices' ? ($key === 'nvidia' ? 2 : 1) : true;

			if ($value !== $expected) {
				throw new RuntimeException('Native acceptance failed: ' . $category . '/' . $key . '=' . json_encode($value));
			}
		}
	}
	print json_encode(['native_exporter_assertions' => $assertions, 'results' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
	foreach ($fixture_settings as $key => $old) {
		if (isset($old['value'])) {
			db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$key, $old['value']]);
		} else {
			db_execute_prepared('DELETE FROM settings WHERE name = ?', [$key]);
		}
	}

	if ($host_id > 0) {
		api_device_remove($host_id);
	}
	$paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($rra_path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($paths as $path) {
		if ($path->isLink() || $path->isFile()) {
			unlink($path->getPathname());
		} elseif ($path->isDir()) {
			rmdir($path->getPathname());
		}
	}
	rmdir($rra_path);
}
