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
 * Runs the version check and update_heartbeat as a whole, with an RRDtool in a folder whose name
 * has a space.
 */

/**
 * A script that waits for an answer RRDtool never sends is stopped after a minute, so that the test
 * fails instead of holding up the suite.
 *
 * @return array{status: int, output: string}
 */
function rrdtool_script_run(string $file, array $scenario, string ...$arguments) : array {
	$command  = [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 3) . '/Fixtures/Core/Cli/RrdtoolScripts.php', $file, json_encode($scenario, JSON_THROW_ON_ERROR), ...$arguments];
	$process  = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output   = '';
	$deadline = microtime(true) + 60;

	stream_set_blocking($pipes[1], false);

	while (!feof($pipes[1]) && microtime(true) < $deadline) {
		$read   = [$pipes[1]];
		$write  = null;
		$except = null;

		if (stream_select($read, $write, $except, 1) > 0) {
			$output .= (string) fread($pipes[1], 65536);
		}
	}

	$finished = feof($pipes[1]);

	if (!$finished) {
		proc_terminate($process, 9);
	}

	fclose($pipes[1]);
	$status = proc_close($process);

	return $finished ? ['status' => $status, 'output' => rtrim($output)] : ['status' => -1, 'output' => $output . 'The script did not finish within a minute.'];
}

beforeEach(function () : void {
	$this->directory = realpath(sys_get_temp_dir()) . '/cacti scripts ' . bin2hex(random_bytes(8));
	$this->rrdfile   = $this->directory . '/rra/5/7.rrd';

	foreach (['', '/rra', '/rra/5', '/rrd tool'] as $folder) {
		mkdir($this->directory . $folder, 0700);
	}

	file_put_contents($this->rrdfile, 'as it was');

	// Stands in for RRDtool: it logs its arguments and prints its version.
	$this->rrdtool = function () : string {
		$binary = $this->directory . '/rrd tool/rrdtool';

		file_put_contents($binary, '#!' . PHP_BINARY . "\n" . '<?php
			file_put_contents(__DIR__ . "/arguments", json_encode(array_slice($argv, 1)));
			print "RRDtool 1.7.2  Copyright by Tobias Oetiker\n";');
		chmod($binary, 0700);

		return $binary;
	};
});

afterEach(function () : void {
	$items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($items as $item) {
		$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
	}

	rmdir($this->directory);
});

test('the version check starts RRDtool', function (string $os) : void {
	$result = rrdtool_script_run('lib/functions.php', ['directory' => $this->directory, 'rrdtool' => ($this->rrdtool)(), 'os' => $os]);

	expect($result)->toBe(['status' => 0, 'output' => '"1.7.2"']);
})->with(['unix', 'win32']);

test('a heartbeat is changed in the RRDfile and then in the database', function () : void {
	$result = rrdtool_script_run('cli/update_heartbeat.php', [
		'directory' => $this->directory,
		'rrdtool'   => ($this->rrdtool)(),
		'tables'    => [
			'data_template_data'   => [['local_data_id' => 7, 'name_cache' => 'Traffic', 'name' => 'Interface', 'rrd' => $this->rrdfile, 'rrd_heartbeat' => 600, 'data_sources' => 'in-octets,out-octets']],
			'data_source_profiles' => [['id' => 1, 'heartbeat' => 900, 'name' => 'Default']]
		]
	], '--new-heartbeat=900');

	expect($result['status'])->toBe(0, $result['output'])
		->and(json_decode(file_get_contents($this->directory . '/rrd tool/arguments'), true))->toBe(['tune', $this->rrdfile, '--heartbeat', 'in-octets:900', '--heartbeat', 'out-octets:900'])
		->and($result['output'])->toContain('UPDATE data_template_rrd SET rrd_heartbeat = ? WHERE local_data_id = ? ["900",7]');
});
