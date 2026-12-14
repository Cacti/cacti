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

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

test('starting RRDtool restores the caller language and number format', function (): void {
	$previous = [getenv('LANG'), getenv('LC_NUMERIC'), $GLOBALS['config'][OPTIONS_CLI]['path_rrdtool'] ?? null];

	putenv('LANG=de_DE.UTF-8');
	putenv('LC_NUMERIC=de_DE.UTF-8');
	$GLOBALS['config'][OPTIONS_CLI]['path_rrdtool'] = '/bin/cat';

	try {
		$process = __rrd_init(true, 'en');

		expect(getenv('LANG'))->toBe('de_DE.UTF-8')
			->and(getenv('LC_NUMERIC'))->toBe('de_DE.UTF-8');

		__rrd_close($process);
	} finally {
		putenv($previous[0] === false ? 'LANG' : 'LANG=' . $previous[0]);
		putenv($previous[1] === false ? 'LC_NUMERIC' : 'LC_NUMERIC=' . $previous[1]);
		$GLOBALS['config'][OPTIONS_CLI]['path_rrdtool'] = $previous[2];
	}
});

test('the proxy connection logs under its default context', function (): void {
	$script = <<<'PHP'
	require $argv[1] . '/tests/Helpers/RequestCoverage.php';
	require $argv[1] . '/tests/Helpers/SourceSlice.php';
	function read_config_option(string $name) : string { return '1'; }
	function __rrd_proxy_init(string $logopt = 'WEBLOG') : string { return $logopt; }
	cacti_fixture_source_function($argv[1] . '/lib/rrd.php', 'rrd_init', '');
	print rrd_init(false) . rrd_init();
	PHP;

	$process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 4)], [1 => ['pipe', 'w']], $pipes);

	expect(stream_get_contents($pipes[1]))->toBe('WEBLOGWEBLOG')
		->and(proc_close($process))->toBe(0);
});

test('a local start passes its arguments on to the RRDtool process', function (): void {
	$script = <<<'PHP'
	require $argv[1] . '/tests/Helpers/RequestCoverage.php';
	require $argv[1] . '/tests/Helpers/SourceSlice.php';
	function read_config_option(string $name) : string { return ''; }
	function __rrd_init(bool $output_to_term = true, mixed $lang = false) : string { return json_encode(func_get_args()); }
	cacti_fixture_source_function($argv[1] . '/lib/rrd.php', 'rrd_init', '');
	print rrd_init(false) . rrd_init(true, 'en');
	PHP;

	$process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 4)], [1 => ['pipe', 'w']], $pipes);

	expect(stream_get_contents($pipes[1]))->toBe('[false][true,"en"]')
		->and(proc_close($process))->toBe(0);
});
