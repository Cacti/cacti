<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/bootstrap-unit.php';

// generate_data_source_path() keeps the layout for the process, so this runs in its own
$db = new FakeMySQLPDO();
$db->exec('CREATE TABLE host (id INTEGER, description TEXT)');
$db->exec('CREATE TABLE data_local (id INTEGER, host_id INTEGER, snmp_query_id INTEGER)');
$db->exec('CREATE TABLE data_template_data (local_data_id INTEGER, data_source_path TEXT)');
$db->exec("INSERT INTO host VALUES (150, 'router')");
$db->exec('INSERT INTO data_local VALUES (9, 150, 0)');

$database_sessions["$database_hostname:$database_port:$database_default"] = $db;

$config[OPTIONS_CLI]['extended_paths']      = 'on';
$config[OPTIONS_CLI]['extended_paths_type'] = 'hash_device';

$paths = [];

foreach (['0.5', '2.5', '20', '0', '-3', 'many', '', '1,000', '1'] as $setting) {
	$config[OPTIONS_CLI]['extended_paths_hashes'] = $setting;

	$paths[] = generate_data_source_path(9);
}

print json_encode($paths, JSON_THROW_ON_ERROR);
