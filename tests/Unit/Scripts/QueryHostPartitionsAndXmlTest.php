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

function run_query_host_partitions_probe(string $arg, string $sau, string $snmpValue) : string {
	$source = dirname(__DIR__, 3) . '/scripts/query_host_partitions.php';
	$code   = file_get_contents($source);
	expect($code)->not->toBeFalse();

	$code = preg_replace('/^<\?php\b/', '<?php namespace CactiQueryHostPartitionsProbe;', $code, 1);
	$code = preg_replace('/^include\(dirname\(__FILE__\)\s*\.\s*\'\/\.\.\/(?:include\/cli_check|lib\/snmp)\.php\'\);$/m', '', $code);

	$script = sys_get_temp_dir() . '/cacti-qhp-script-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
	$runner = sys_get_temp_dir() . '/cacti-qhp-runner-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
	file_put_contents($script, $code);

	$runnerCode = '<?php' . "\n"
		. 'namespace CactiQueryHostPartitionsProbe;' . "\n"
		. 'const SNMP_POLLER = 0;' . "\n"
		. 'function db_fetch_cell_prepared($sql, $params = array()) { return ' . var_export($sau, true) . '; }' . "\n"
		. 'function cacti_snmp_get($h, $c, $o, $v, $u, $p, $ap, $pp, $ppr, $ctx, $port, $t, $r, $e) { return ' . var_export($snmpValue, true) . '; }' . "\n"
		. '$_SERVER["argv"] = array("query_host_partitions.php", "127.0.0.1", "1", "2:161:500:1:10:public", "get", ' . var_export($arg, true) . ', "1");' . "\n"
		. 'require ' . var_export($script, true) . ';' . "\n";
	file_put_contents($runner, $runnerCode);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);

	unlink($script);
	unlink($runner);

	expect($exitCode)->toBe(0, implode("\n", $output));

	return implode("\n", $output);
}

test('query_host_partitions.php prints U instead of throwing a PHP 8 TypeError when SNMP fails (#8805)', function (string $arg, string $sau, string $value, string $expected) : void {
	expect(run_query_host_partitions_probe($arg, $sau, $value))->toBe($expected);
})->with([
	'failed total get'  => ['total', '4096', 'U', 'U'],
	'empty used get'    => ['used', '4096', '', 'U'],
	'missing sau'       => ['total', '', '100', 'U'],
	'valid total math'  => ['total', '4096', '10', '40960'],
	'valid used math'   => ['used', '512', '4', '2048'],
]);

test('host MIB CPU and partition script queries quote path_php_binary for Windows paths with spaces (#8807)', function (string $file) : void {
	$xml = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
	expect($xml)->not->toBeFalse()
		->and($xml)->toContain('<script_path>"|path_php_binary|" -q |path_cacti|/scripts/');
})->with([
	'resource/script_queries/host_cpu.xml',
	'resource/script_queries/host_disk.xml',
]);
