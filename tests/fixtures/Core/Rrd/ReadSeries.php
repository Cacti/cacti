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

require_once CACTI_PATH_LIBRARY . '/CactiRRD.php';
require_once CACTI_PATH_LIBRARY . '/CactiFilesystem.php';

/** Run Cacti's database and transport code with a private directory and temporary tables. */
function cacti_rrd_read_fixture(callable $run, ?PDO $database = null): void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default, $database_total_queries;

	$saved     = [$config, $database_sessions, $_SESSION, $database_total_queries];
	$directory = sys_get_temp_dir() . '/cacti-read-' . bin2hex(random_bytes(8));
	$path      = $directory . '/traffic.rrd';
	$id        = random_int(100000000, 999999999);
	CactiFilesystem::mkdirPrivate($directory);

	try {
		$pdo = $database ?? new PDO('sqlite::memory:');

		if ($database === null) {
			$pdo->exec('CREATE TEMPORARY TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER)');
			$pdo->exec('CREATE TEMPORARY TABLE host (id INTEGER PRIMARY KEY, poller_id INTEGER)');
			$pdo->exec('CREATE TEMPORARY TABLE data_template_data (local_data_id INTEGER PRIMARY KEY, name VARCHAR(64), data_source_path VARCHAR(255), data_source_profile_id INTEGER)');
			$pdo->exec('CREATE TEMPORARY TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER)');
			$pdo->exec('CREATE INDEX item_source ON data_template_rrd (local_data_id)');
			$pdo->prepare('INSERT INTO data_template_rrd VALUES (1, ?), (2, ?)')->execute([$id, $id]);
			$pdo->exec('CREATE TEMPORARY TABLE data_source_profiles (id INTEGER PRIMARY KEY, step INTEGER)');
			$pdo->exec('CREATE TEMPORARY TABLE data_source_profiles_rra (data_source_profile_id INTEGER, steps INTEGER, rows INTEGER, timespan INTEGER)');
			$pdo->exec('INSERT INTO data_source_profiles VALUES (1, 60)');
			$pdo->exec('INSERT INTO data_source_profiles_rra VALUES (1, 1, 50000000, 3600)');
			$pdo->exec('CREATE TEMPORARY TABLE settings (name VARCHAR(128) PRIMARY KEY, value VARCHAR(255))');
		} else {
			$pdo->beginTransaction();
		}

		$pdo->prepare('INSERT INTO host (id, poller_id) VALUES (9, ?)')->execute([POLLER_ID]);
		$pdo->prepare('INSERT INTO data_local (id, host_id) VALUES (?, 9)')->execute([$id]);
		$pdo->prepare("INSERT INTO data_template_data (local_data_id, name, data_source_path, data_source_profile_id) VALUES (?, 'traffic', ?, 1)")->execute([$id, $path]);

		$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI] ?? [], [
			'path_rrdtool'              => '/usr/bin/rrdtool',
			'path_rrdtool_default_font' => '',
			'storage_location'          => '',
			'rrd_additional_paths'      => $directory,
			'boost_rrd_update_enable'   => '',
			'log_verbosity'             => POLLER_VERBOSITY_NONE,
		]);

		$database_sessions["$database_hostname:$database_port:$database_default"] = $pdo;
		unset($_SESSION[SESS_USER_ID]);
		$run($id, $path, $pdo);
	} finally {
		if ($database?->inTransaction()) {
			$database->rollBack();
		}

		[$config, $database_sessions, $_SESSION, $database_total_queries] = $saved;
		CactiFilesystem::remove($directory);
	}
}

/** Substitute just the external executable, keeping Cacti's process, parser and database. */
function cacti_rrd_command_fixture(string $path, string $script): void {
	global $config;

	$binary = dirname($path) . '/rrdtool';
	CactiFilesystem::dumpFile($path, '');
	CactiFilesystem::dumpFile($binary, '#!' . PHP_BINARY . "\n" . $script);
	chmod($binary, 0700);
	$config[OPTIONS_CLI]['path_rrdtool'] = $binary;
}
