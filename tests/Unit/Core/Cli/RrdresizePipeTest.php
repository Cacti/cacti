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
 * rrdresize sends every command to one RRDtool process. It must read each reply up to its status
 * line: an error has no 'OK' line, and a path or a Data Source name can contain 'OK u'.
 */

namespace RrdresizePipeFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['rrdresize_pipe_log'][] = $message;
}

beforeAll(function () : void {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cli/rrdresize.php', 'rrdtool_pipe_execute', __NAMESPACE__);

	foreach (['cacti_rrdtool_read_answer', 'cacti_escapeshellarg'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', $function, __NAMESPACE__);
	}
});

beforeEach(function () : void {
	$GLOBALS['rrdresize_pipe_log'] = [];

	// Answers each command with the next reply, and ends when no command follows for two seconds,
	// so a reader that misses the end of a reply fails instead of hanging the suite.
	$this->start = function (array $replies) : array {
		$code = '$replies = ' . var_export($replies, true) . '; foreach ($replies as $reply) { $read = [STDIN]; $write = $except = null;'
			. ' if (!stream_select($read, $write, $except, 2) || fgets(STDIN) === false) { exit; } echo $reply; } sleep(4);';

		$this->process = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'a']], $pipes);
		stream_set_blocking($pipes[0], false);
		stream_set_blocking($pipes[1], false);

		return $pipes;
	};
});

afterEach(function () : void {
	if (isset($this->process) && is_resource($this->process)) {
		proc_terminate($this->process);
		proc_close($this->process);
	}
});

test('a reply ends at its status line and the next command gets its own reply', function (string $reply, string $expected) : void {
	$pipes = ($this->start)([$reply, "next\nOK u:0.00 s:0.00 r:0.00\n"]);

	expect(rrdtool_pipe_execute("info a.rrd\r\n", $pipes))->toBe($expected)
		->and(rrdtool_pipe_execute("last a.rrd\r\n", $pipes))->toBe("next\n");
})->with([
	'output'                      => ["<rrd>\n</rrd>\nOK u:0.01 s:0.00 r:0.01\n", "<rrd>\n</rrd>\n"],
	'Windows line ends'           => ["<rrd>\r\n</rrd>\r\nOK u:0.01 s:0.00 r:0.01\r\n", "<rrd>\r\n</rrd>\r\n"],
	'no output'                   => ["OK u:0.01 s:0.00 r:0.01\n", ''],
	'a status without times'      => ["<rrd>\n</rrd>\nOK\n", "<rrd>\n</rrd>\n"],
	'an error'                    => ["ERROR: opening 'a.rrd': No such file or directory\n", "ERROR: opening 'a.rrd': No such file or directory\n"],
	'an error after some output'  => ["<rrd>\nERROR: short read\n", "ERROR: short read\n"],
	'a path that contains OK u'   => ["filename = \"/rra/OK u/a.rrd\"\nstep = 300\nOK u:0.00 s:0.00 r:0.00\n", "filename = \"/rra/OK u/a.rrd\"\nstep = 300\n"],
	'names that contain a status' => ["ds[LOOKUPS].index = 0\nds[ERROR].index = 1\nOK u:0.00 s:0.00 r:0.00\n", "ds[LOOKUPS].index = 0\nds[ERROR].index = 1\n"]
]);

test('only a failed command counts as an error, not output that names one', function (string $variable) : void {
	$source = file_get_contents(dirname(__DIR__, 4) . '/cli/rrdresize.php');

	// the check that directly follows the command, as the script runs it
	expect(preg_match('/\\$' . $variable . ' = rrdtool_pipe_execute\([^;]+;\s+if \((.+)\) \{\n/', $source, $matches))->toBe(1);

	$failed = eval('return static fn (string $' . $variable . ') : bool => ' . $matches[1] . ';');

	expect($failed("ERROR: opening 'a.rrd': No such file or directory\n"))->toBeTrue()
		->and($failed("ds[ERROR].index = 0\n"))->toBeFalse()
		->and($failed("<rrd><name> ERROR </name></rrd>\n"))->toBeFalse();
})->with(['output', 'file_dump', 'file_restore']);

test('a path with a space stays one argument of the command', function (string $variable, int $paths) : void {
	$source = file_get_contents(dirname(__DIR__, 4) . '/cli/rrdresize.php');

	expect(preg_match('/\\$' . $variable . ' = rrdtool_pipe_execute\((.+?),\s+\$rrdtool_pipes\);/s', $source, $matches))->toBe(1);

	$file    = $tmp_xml_file = $tmp_rrd_file = '/var/lib/rra files/1.rrd';
	$command = eval('namespace ' . __NAMESPACE__ . '; return ' . $matches[1] . ';');

	expect(substr_count($command, "'/var/lib/rra files/1.rrd'"))->toBe($paths);
})->with([['output', 1], ['file_dump', 1], ['file_restore', 2]]);

test('a failed dump or restore is logged, because its message is shown only in debug mode', function (string $variable) : void {
	$source = file_get_contents(dirname(__DIR__, 4) . '/cli/rrdresize.php');

	expect($source)->toMatch('/if \(str_starts_with\(\$' . $variable . ', \'ERROR:\'\)\) \{[^}]+f_log\(\'\[ERROR\][^}]+continue;/');
})->with(['output', 'file_dump', 'file_restore']);

test('an RRDtool that stops answering is reported as an error for every later command', function () : void {
	$pipes = ($this->start)([]);
	$start = microtime(true);

	expect(rrdtool_pipe_execute("info a.rrd\r\n", $pipes, 1))->toStartWith('ERROR:')
		->and(rrdtool_pipe_execute("info b.rrd\r\n", $pipes, 1))->toStartWith('ERROR:')
		->and(microtime(true) - $start)->toBeLessThan(2)
		->and($GLOBALS['rrdresize_pipe_log'])->toHaveCount(1)
		->and($GLOBALS['rrdresize_pipe_log'][0])->toContain('did not respond within 1 seconds');
});
