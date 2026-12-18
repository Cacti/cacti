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
 * Runs the version check, update_heartbeat and rrdresize as a whole, with an RRDtool in a folder
 * whose name has a space. A file that RRDtool cannot handle must be logged and left as it was.
 */

/**
 * A script that waits for an answer RRDtool never sends is stopped after a minute, so that the test
 * fails instead of holding up the suite.
 *
 * @return array{status: int, output: string}
 */
function rrdtool_script_run(string $file, array $scenario, string ...$arguments) : array {
	$command  = [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 3) . '/fixtures/Core/Cli/RrdtoolScripts.php', $file, json_encode($scenario, JSON_THROW_ON_ERROR), ...$arguments];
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

	foreach (['', '/rra', '/rra/5', '/backup', '/rrd tool'] as $folder) {
		mkdir($this->directory . $folder, 0700);
	}

	file_put_contents($this->rrdfile, 'as it was');

	// Stands in for RRDtool: it logs its arguments, and as a pipe it answers each command with its reply.
	$this->rrdtool = function (array $replies = []) : string {
		$binary = $this->directory . '/rrd tool/rrdtool';

		file_put_contents($binary, '#!' . PHP_BINARY . "\n" . '<?php
			$replies = ' . var_export($replies, true) . ';

			if ($argv[1] !== "-") {
				file_put_contents(__DIR__ . "/arguments", json_encode(array_slice($argv, 1)));
				print "RRDtool 1.7.2  Copyright by Tobias Oetiker\n";

				exit(0);
			}

			while (($line = fgets(STDIN)) !== false) {
				preg_match("/^ *(\w+)/", $line, $command);

				if (!isset($replies[$command[1]])) {
					exit(1);
				}

				if ($command[1] === "restore" && str_starts_with($replies["restore"], "OK")) {
					preg_match_all("/\'([^\']*)\'/", $line, $paths);
					copy($paths[1][0], $paths[1][1]);
				}

				print $replies[$command[1]];
			}');
		chmod($binary, 0700);

		return $binary;
	};

	// One Data Source whose heartbeat differs from the template, and one archive of two rows.
	$this->resize = function (array $replies, array $archives = [['consolidation_function_id' => 1, 'rows' => 2, 'x_files_factor' => '0.5', 'steps' => 1]], int $heartbeat = 900) : array {
		$done = "OK u:0.00 s:0.00 r:0.00\n";
		$ds   = 'ds[in-octets].';
		$info = "filename = \"7.rrd\"\nstep = 300\nlast_update = 1700000100\n{$ds}index = 0\n{$ds}type = \"GAUGE\"\n{$ds}minimal_heartbeat = 600\n{$ds}min = NaN\n{$ds}max = NaN\n{$ds}last_ds = \"2\"\n{$ds}value = 0\n{$ds}unknown_sec = 0\n"
			. "rra[0].cf = \"AVERAGE\"\nrra[0].rows = 2\nrra[0].pdp_per_row = 1\nrra[0].xff = 0.5\n" . $done;
		$dump = '<rrd><rra><database><row><v>1</v></row><row><v>2</v></row></database></rra><rra/></rrd>' . "\n" . $done;

		return rrdtool_script_run('cli/rrdresize.php', [
			'directory' => $this->directory,
			'rrdtool'   => ($this->rrdtool)(array_filter(array_merge(['info' => $info, 'dump' => $dump, 'restore' => $done], $replies))),
			'tables'    => [
				'data_local'             => [['host_id' => 5]],
				'data_template_data'     => [['id' => 1, 'local_data_id' => 7, 'data_template_id' => 3]],
				'data_template_rrd'      => [['id' => 1, 'rrd_maximum' => 'U', 'rrd_minimum' => 'U', 'rrd_heartbeat' => $heartbeat, 'data_source_type_id' => 1, 'data_source_name' => 'in-octets']],
				'data_template_data_rra' => $archives
			]
		], '--data-template-id=3', '--backup=' . $this->directory . '/backup');
	};

	$this->log = fn () : string => implode('', array_map(file_get_contents(...), glob($this->directory . '/backup/*/tmp_rrdresize.log')));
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

test('rrdresize replaces an RRDfile and keeps a backup', function () : void {
	$result = ($this->resize)([]);

	expect($result['status'])->toBe(0, $result['output'])
		->and(file_get_contents($this->rrdfile))->toContain('<name> in-octets </name>', '<minimal_heartbeat>900</minimal_heartbeat>')
		->and(array_map(file_get_contents(...), glob($this->directory . '/backup/*/5/7.rrd')))->toBe(['as it was'])
		->and(($this->log)())->not->toContain('[ERROR]');
});

test('rrdresize logs an RRDfile it cannot rebuild and leaves it alone', function (array $replies, string $message) : void {
	$result = ($this->resize)($replies);

	expect($result['status'])->toBe(0, $result['output'])
		->and(($this->log)())->toContain('[ERROR] ' . $message . ': ' . $this->rrdfile)
		->and(file_get_contents($this->rrdfile))->toBe('as it was');
})->with([
	'no information'     => [['info' => "ERROR: opening '7.rrd': No such file or directory\n"], 'Unable to fetch RRDtool Info'],
	'RRDtool has ended'  => [['info' => null], 'Unable to fetch RRDtool Info'],
	'a failed dump'      => [['dump' => "ERROR: short read\n"], 'Unable to dump RRDfile'],
	'an unreadable dump' => [['dump' => "<rrd>\nOK u:0.00 s:0.00 r:0.00\n"], 'Unable to read the dump of RRDfile'],
	'a failed restore'   => [['restore' => "ERROR: invalid XML\n"], 'Unable to restore RRDfile']
]);

test('rrdresize sends no command after RRDtool stopped answering', function () : void {
	$result = rrdtool_script_run('cli/rrdresize.php', ['directory' => $this->directory, 'rrdtool' => '', 'closed_pipe' => true]);

	expect($result)->toBe(['status' => 0, 'output' => 'ERROR: RRDtool is not running']);
});

test('rrdresize does not replace an RRDfile with one that has no archives', function (int $heartbeat) : void {
	($this->resize)([], [], $heartbeat);

	expect(file_get_contents($this->rrdfile))->toBe('as it was')
		->and(($this->log)())->toContain('[ERROR] No archive settings found for RRDfile: ' . $this->rrdfile);
})->with(['a Data Source that differs from its template' => 900, 'a Data Source that matches it' => 600]);
