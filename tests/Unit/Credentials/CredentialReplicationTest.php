<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Remote data collectors resolve credentials at poll time, so they need the
 * credential and secret provider tables.  A full synchronization copies them
 * with the other configuration tables, and a change on the main server is
 * pushed to every collector that is online.  The unchanged functions run in
 * a child process against recording stubs, so the stubs do not leak into the
 * rest of the suite.
 */

/**
 * @return list<string> The calls the stubs recorded.
 */
function credentials_replication_probe(string $body) : array {
	$root   = dirname(__DIR__, 3);
	$work   = sys_get_temp_dir() . '/cacti_crp_' . getmypid() . '_' . uniqid();
	$script = $work . '/probe.php';

	mkdir($work);
	file_put_contents($work . '/poller.php', '<?php');
	file_put_contents($script, "<?php\n"
		. '$root = ' . var_export($root, true) . ";\n"
		. "define('CACTI_PATH_LIBRARY', " . var_export($work, true) . ");\n"
		. "require \$root . '/tests/Helpers/SourceSlice.php';\n"
		. "\$GLOBALS['calls'] = [];\n"
		. "function cacti_log(\$message, \$output = false, \$environ = 'CMDPHP', \$level = 0) {}\n"
		. "function cacti_sizeof(\$array) { return is_countable(\$array) ? count(\$array) : 0; }\n"
		. $body
		. "\nprint json_encode(\$GLOBALS['calls']);\n");

	$output = [];
	$status = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $status);

	unlink($script);
	unlink($work . '/poller.php');
	rmdir($work);

	expect($status)->toBe(0, implode("\n", $output));

	return json_decode(implode("\n", $output), true);
}

test('a full synchronization copies the credential tables, and the credentials class copies only them', function () {
	$calls = credentials_replication_probe(<<<'PHP'
function db_fetch_assoc($sql, $log = true, $db_conn = false) {
	$GLOBALS['calls'][] = 'read ' . substr($sql, strlen('SELECT * FROM '));

	return [];
}
function replicate_out_table($db_conn, &$data, $table, $remote_poller_id, $truncate = true, $exclude = false) {
	$GLOBALS['calls'][] = "copy $table to $remote_poller_id";
}
cacti_fixture_source_function($root . '/lib/poller.php', 'replicate_out_full_tables', '');
replicate_out_full_tables(null, 'credentials', 2);
$GLOBALS['calls'][] = '--';
replicate_out_full_tables(null, 'all', 2);
PHP);

	$split = array_search('--', $calls, true);

	expect(array_slice($calls, 0, $split))->toBe([
		'read credential_providers',
		'copy credential_providers to 2',
		'read credentials',
		'copy credentials to 2',
	])->and(array_slice($calls, $split + 1))->toContain('copy credential_providers to 2', 'copy credentials to 2');
});

test('a credential change is pushed to every collector that is online, and only to those', function () {
	$calls = credentials_replication_probe(<<<'PHP'
function read_config_option($name, $force = false) {
	return $name === 'poller_interval' ? 300 : '';
}
function db_fetch_assoc($sql, $log = true, $db_conn = false) {
	$GLOBALS['calls'][] = str_contains($sql, 'FROM poller') ? 'read pollers' : $sql;

	return [['id' => 2, 'last_polled' => 30], ['id' => 3, 'last_polled' => 900], ['id' => 4, 'last_polled' => 599]];
}
function array_rekey($array, $key, $value) {
	return array_column($array, $value, $key);
}
function replicate_out($remote_poller_id = 1, $class = 'all') {
	$GLOBALS['calls'][] = "replicate $class to $remote_poller_id";

	return true;
}
cacti_fixture_source_function($root . '/lib/credentials.php', 'credentials_replicate_config', '');
credentials_replicate_config();
PHP);

	expect($calls)->toBe(['read pollers', 'replicate credentials to 2', 'replicate credentials to 4']);
});
