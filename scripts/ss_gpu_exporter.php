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
require_once __DIR__ . '/../lib/gpu_exporter.php';

if (!isset($called_by_script_server)) {
	array_shift($_SERVER['argv']);
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int) $_SERVER['argv'][0] : 0;
	print ss_gpu_exporter(...$_SERVER['argv']);
}

/** Script-server indices are UUID-derived hashes, never transient GPU numbers. */
function ss_gpu_exporter(int $host_id = 0, string $profile = 'nvidia', string $cmd = 'index', string $field = '', string $index = '', ?callable $reader = null): mixed {
	if ($reader === null) {
		static $snapshots = null;

		if (!$snapshots instanceof CactiGpuExporterSnapshots) {
			$snapshots = new CactiGpuExporterSnapshots(
				static fn (int $id, string $provider): ?array => gpu_exporter_configuration($id, $provider, cacti_exporter_poller_id()),
				'gpu_exporter_fetch'
			);
		}
		$reader = [$snapshots, 'read'];
	}

	return cacti_exporter_query($host_id, $profile, $cmd, $field, $index, $reader, gpu_exporter_profiles());
}
