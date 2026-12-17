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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * RRDtool and the Data Source page accept a hyphen in a Data Source name. DSStats prints each value
 * as 'name-metric_mode=value', so the name ends at the last hyphen before the equal sign.
 */

require_once dirname(__DIR__, 3) . '/Helpers/DsstatsTestDatabase.php';

beforeEach(function () : void {
	$this->rrdtool = trim((string) shell_exec('command -v rrdtool 2>/dev/null'));
	$this->pdo     = dsstats_test_connect(['path_rrdtool' => $this->rrdtool]);
	$this->rrdfile = tempnam(sys_get_temp_dir(), 'dsstats');
});

afterEach(function () : void {
	dsstats_test_restore();

	unlink($this->rrdfile);
});

test('each value is stored under its own Data Source name', function (string $name, string $value) : void {
	$this->pdo->exec("INSERT INTO data_source_stats_command_cache VALUES (31, 'DEF:aa_a=\"f.rrd\":$name:AVERAGE')");

	$pipe = dsstats_test_rrdtool("0x0\n$name-avg_avg=$value\n$name-peak_max=$value\nOK u:0.00 s:0.00 r:0.00\n");

	expect(dsstats_obtain_data_source_avgpeak_values(31, $this->rrdfile, 'daily', 0, true, $pipe))->toBe([
		'avg' => [$name => ['avg' => $value]],
		'max' => [$name => ['peak' => $value]]
	]);
})->with([
	'no hyphen'        => 'traffic_in',
	'a hyphen'         => 'in-octets',
	'several hyphens'  => 'if-in-octets',
	'a closing hyphen' => 'octets-',
	'a leading status' => 'OK',
	'a status prefix'  => 'OK-octets'
])->with([
	'a positive value'          => '1.000000',
	'a negative value'          => '-1.500000',
	'a negative small exponent' => '-1.5e-05'
]);

test('RRDtool statistics keep two hyphenated Data Sources apart', function () : void {
	if ($this->rrdtool === '' || CACTI_SERVER_OS != 'unix') {
		$this->markTestSkipped('RRDtool is not installed');
	}

	$now    = time() - (time() % 300);
	$values = [];

	for ($time = $now - 3600; $time <= $now; $time += 300) {
		$values[] = $time . ':10:-20';
	}

	exec(escapeshellarg($this->rrdtool) . ' create ' . escapeshellarg($this->rrdfile) . ' --start ' . ($now - 3900) .
		' --step 300 DS:in-octets:GAUGE:600:U:U DS:in-errors:GAUGE:600:U:U RRA:AVERAGE:0.5:1:600 RRA:MAX:0.5:1:600');
	exec(escapeshellarg($this->rrdtool) . ' update ' . escapeshellarg($this->rrdfile) . ' ' . implode(' ', $values));

	$rrd_process = dsstats_rrdtool_init();
	$statistics  = dsstats_obtain_data_source_avgpeak_values(32, $this->rrdfile, 'daily', 0, true, $rrd_process);

	dsstats_rrdtool_close($rrd_process);

	expect(array_keys($statistics['avg']))->toBe(['in-octets', 'in-errors'])
		->and((float) $statistics['avg']['in-octets']['avg'])->toBe(10.0)
		->and((float) $statistics['avg']['in-errors']['avg'])->toBe(-20.0);
});
