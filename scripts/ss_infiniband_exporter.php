#!/usr/bin/env php
<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

global $config;

if (!isset($called_by_script_server)) {
	require_once __DIR__ . '/../include/cli_check.php';
}
require_once __DIR__ . '/../lib/infiniband_exporter.php';

if (!isset($called_by_script_server)) {
	array_shift($_SERVER['argv']);
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int) $_SERVER['argv'][0] : 0;
	print ss_infiniband_exporter(...$_SERVER['argv']);
}

function ss_infiniband_exporter(int $host_id = 0, string $profile = 'local_ib', string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	if ($reader === null) {
		static $snapshots = null;

		if (!$snapshots instanceof CactiExporterSnapshots) {
			$snapshots = new CactiExporterSnapshots(
				static fn (int $id, string $provider): ?array => cacti_exporter_configuration($id, $provider, cacti_exporter_poller_id(), 'path_ib_exporter_'),
				'cacti_exporter_fetch', 'infiniband_exporter_parse', 'infiniband_exporter_profiles'
			);
		}
		$reader = [$snapshots, 'read'];
	}

	return cacti_exporter_query($host_id, $profile, $cmd, $field, $index, $reader, infiniband_exporter_profiles());
}
