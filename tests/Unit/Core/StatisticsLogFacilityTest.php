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

test('DSStats and rrdcheck log their processes under their own facility', function (string $function, array $facilities) {
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Core/StatisticsLogFacilityProbe.php', $function], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$errors  = (string) stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $output . $errors)
		->and(json_decode($output, true))->toBe($facilities);
})->with([
	'DSStats launch'  => ['dsstats_launch_children', ['DSSTATS']],
	'DSStats stop'    => ['dsstats_kill_running_processes', ['DSSTATS', 'DSSTATS']],
	'rrdcheck launch' => ['rrdcheck_launch_children', ['RRDCHECK']],
	'rrdcheck stop'   => ['rrdcheck_kill_running_processes', ['RRDCHECK', 'RRDCHECK']],
]);
