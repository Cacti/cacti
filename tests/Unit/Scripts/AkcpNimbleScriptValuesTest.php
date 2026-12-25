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

require_once dirname(__DIR__, 2) . '/Helpers/ScratchScriptCoverage.php';

/*
 * Run a data collection script from a scratch tree whose include/ and lib/
 * answer the SNMP and database calls.
 */
function run_stubbed_script(string $script, string $stubs, array $arguments) : string {
	$root = sys_get_temp_dir() . '/cacti-script-' . bin2hex(random_bytes(6));

	foreach (['include', 'lib', 'scripts'] as $directory) {
		mkdir("$root/$directory", 0700, true);
	}

	file_put_contents("$root/include/cli_check.php", "<?php\n");
	file_put_contents("$root/lib/snmp.php", "<?php\nconst SNMP_POLLER = 1;\n" . $stubs);
	copy(dirname(__DIR__, 3) . "/scripts/$script", "$root/scripts/$script");
	credit_scratch_script("$root/include/cli_check.php", "$root/scripts/$script", dirname(__DIR__, 3) . "/scripts/$script");

	try {
		$process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', "$root/scripts/$script", ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$output  = (string) stream_get_contents($pipes[1]);
		$errors  = (string) stream_get_contents($pipes[2]);

		expect(proc_close($process))->toBe(0, $output . $errors);

		return $output;
	} finally {
		foreach (glob("$root/*/*") as $file) {
			unlink($file);
		}

		foreach (glob("$root/*") as $directory) {
			rmdir($directory);
		}

		rmdir($root);
	}
}

// The MIB lists sensors 5 and 9, which are not the positions 0 and 1 of the walk.
test('AKCP queries read the sensor type at the sensor index', function (string $script, string $type, string $command, string $expected) {
	$stubs = <<<'PHP'
function read_config_option($name) {
	return 1;
}

function cacti_snmp_walk($host, $community, $oid, ...$rest) {
	$values = str_ends_with($oid, '.17.1.23') ? ['5', '9'] : ['first', 'second'];

	return array_map(fn ($value) => ['value' => $value], $values);
}

function cacti_snmp_get($host, $community, $oid, ...$rest) {
	return str_ends_with($oid, '.5') || str_ends_with($oid, '.9') ? TYPE : '0';
}
PHP;

	$arguments = ['192.0.2.1', 'public', '2', '161', '500', '10', '', '', '', '', '', '', $command, 'name'];

	expect(run_stubbed_script($script, str_replace('TYPE', "'$type'", $stubs), $arguments))->toBe($expected);
})->with([
	'airflow index'     => ['query_akcp_airflow.php', '8', 'index', "5\n9\n"],
	'airflow query'     => ['query_akcp_airflow.php', '8', 'query', "5!first\n9!second\n"],
	'4-20 mA index'     => ['query_akcp_fourtwenty.php', '2', 'index', "5\n9\n"],
	'4-20 mA query'     => ['query_akcp_fourtwenty.php', '2', 'query', "5!first\n9!second\n"],
	'humidity index'    => ['query_akcp_humidity.php', '3', 'index', "5\n9\n"],
	'humidity query'    => ['query_akcp_humidity.php', '3', 'query', "5!first\n9!second\n"],
]);

test('the Nimble totals report a value that could not be read as unknown', function (string $host_id) {
	$stubs = <<<'PHP'
function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_row_prepared($sql, $params) {
	return array_fill_keys(['hostname', 'snmp_community', 'snmp_version', 'snmp_username', 'snmp_password', 'snmp_auth_protocol',
		'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'snmp_retries', 'snmp_engine_id'], '1');
}

function cacti_snmp_get($host, $community, $oid, ...$rest) {
	return str_ends_with($oid, '.4.0') ? '42' : 'U';
}
PHP;

	$expected = $host_id === '0'
		? 'iowrites:U iowritebytes:U ioreads:U ioreadbytes:U ioreadhits:U' . PHP_EOL
		: 'iowrites:42 iowritebytes:U ioreads:U ioreadbytes:U ioreadhits:U ';

	expect(run_stubbed_script('ss_nimble_alletra_total.php', $stubs, [$host_id]))->toBe($expected);
})->with(['no device' => ['0'], 'failed reads' => ['3']]);
