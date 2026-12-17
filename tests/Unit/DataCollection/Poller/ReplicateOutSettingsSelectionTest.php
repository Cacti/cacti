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

/*
 * Pins which settings replicate_out() copies to a remote data collector. The
 * Spine paths stay local to each collector, as they name binaries on that
 * host, while poller_type is copied with the other settings. The query once
 * carried a second SELECT for a name both LIKE "path_spine%" and equal to
 * "poller_type", which no row satisfies; one SELECT now selects the same set.
 */

function replicate_out_settings_sql() : string {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php');

	if (!preg_match('/function replicate_out\(.*?\$data = db_fetch_assoc\(\'(SELECT \*\s+FROM settings.*?)\'\);/s', $source, $match)) {
		throw new RuntimeException('Cannot locate the replicate_out() settings query');
	}

	/* MySQL reads the double quoted values as strings, SQLite needs single quotes */
	return str_replace('"', "'", $match[1]);
}

test('replicate_out() copies poller_type and keeps the Spine paths and other excluded settings local', function () {
	$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
	$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

	$names = array('poller_type', 'path_spine', 'path_spine_config', 'path_php_binary', 'rrd_path', 'poller_lastrun_2',
		'stats_poller', 'rrdtool_version', 'poller_replicate_data_input_crc', 'install_step', 'poller_enabled',
		'md5dirsum_lib', 'log_verbosity', 'concurrent_processes');

	$insert = $pdo->prepare('INSERT INTO settings VALUES (?, ?)');

	foreach ($names as $name) {
		$insert->execute(array($name, 'x'));
	}

	$copied = $pdo->query(replicate_out_settings_sql())->fetchAll(PDO::FETCH_COLUMN);
	sort($copied);

	expect($copied)->toBe(array('concurrent_processes', 'log_verbosity', 'poller_type'));
});

test('replicate_out() selects the replicated settings with one query', function () {
	expect(replicate_out_settings_sql())->not->toContain('UNION');
});
