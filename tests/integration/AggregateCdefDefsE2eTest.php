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

declare(strict_types = 1);

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

/**
 * Locate an executable rrdtool binary on the runner, or return empty string when absent.
 *
 * @return string
 */
function aggregate_cdef_e2e_find_rrdtool() : string {
	$candidates = [];

	foreach (['RRDTOOL_BINARY', 'RRDTOOL_TEST_BINARY'] as $env) {
		$value = getenv($env);

		if (is_string($value) && $value !== '') {
			$candidates[] = $value;
		}
	}

	$path = getenv('PATH');

	if (is_string($path) && $path !== '') {
		foreach (explode(PATH_SEPARATOR, $path) as $dir) {
			if ($dir !== '') {
				$candidates[] = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'rrdtool';
			}
		}
	}

	foreach (['/usr/bin/rrdtool', '/usr/local/bin/rrdtool', '/opt/homebrew/bin/rrdtool'] as $fallback) {
		$candidates[] = $fallback;
	}

	foreach ($candidates as $candidate) {
		if (is_file($candidate) && is_executable($candidate)) {
			return $candidate;
		}
	}

	return '';
}

/**
 * Remove a temporary directory and all files created inside it.
 *
 * @param string $directory Temporary directory root.
 *
 * @return void
 */
function aggregate_cdef_e2e_cleanup_dir(string $directory) : void {
	if (!is_dir($directory)) {
		return;
	}

	$entries = scandir($directory);

	if ($entries === false) {
		return;
	}

	foreach ($entries as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$target = $directory . DIRECTORY_SEPARATOR . $entry;

		if (is_dir($target)) {
			aggregate_cdef_e2e_cleanup_dir($target);
		} else {
			unlink($target);
		}
	}

	rmdir($directory);
}

/**
 * Build a fresh persisted SQLite + RRA workspace seeded by an isolated PHP subprocess.
 *
 * @param string $rrdtoolBinary Executable rrdtool path, or empty string for fallback mode.
 *
 * @return array{root: string, sqlite: string, rra: string, rrdtool: string, start: int, end: int}
 */
function aggregate_cdef_e2e_create_workspace(string $rrdtoolBinary) : array {
	$root = sys_get_temp_dir() . '/cacti-agg-cdef-e2e-' . bin2hex(random_bytes(6));
	$rra  = $root . '/rra';

	if (!mkdir($rra, 0700, true) && !is_dir($rra)) {
		throw new RuntimeException('Unable to create temporary E2E workspace.');
	}

	$sqlite = $root . '/aggregate.sqlite';
	$step   = 60;
	$end    = (int) (floor(time() / $step) * $step) - 120;
	$start  = $end - 240;

	$seed = cacti_test_isolated_probe(
		__DIR__ . '/fixtures/aggregate_cdef_defs_e2e.php',
		['seed', $sqlite, $rra, $rrdtoolBinary, (string) $start, (string) $end]
	);

	if (($seed['seeded'] ?? false) !== true || !is_file($sqlite)) {
		aggregate_cdef_e2e_cleanup_dir($root);

		throw new RuntimeException('E2E SQLite workspace failed to initialize.');
	}

	return [
		'root'    => $root,
		'sqlite'  => $sqlite,
		'rra'     => $rra,
		'rrdtool' => $rrdtoolBinary,
		'start'   => $start,
		'end'     => $end,
	];
}

/**
 * Run a named E2E render scenario in a fresh isolated PHP subprocess against the persisted SQLite DB.
 *
 * @param array{root: string, sqlite: string, rra: string, rrdtool: string, start: int, end: int} $workspace
 * @param string                                                                                  $scenario
 *
 * @return array<string, mixed>
 */
function aggregate_cdef_e2e_run(array $workspace, string $scenario) : array {
	return cacti_test_isolated_probe(
		__DIR__ . '/fixtures/aggregate_cdef_defs_e2e.php',
		[
			$scenario,
			$workspace['sqlite'],
			$workspace['rra'],
			$workspace['rrdtool'],
			(string) $workspace['start'],
			(string) $workspace['end'],
		]
	);
}

$aggregateCdefE2eWorkspace = null;

beforeAll(function () use (&$aggregateCdefE2eWorkspace) : void {
	$aggregateCdefE2eWorkspace = aggregate_cdef_e2e_create_workspace(aggregate_cdef_e2e_find_rrdtool());
});

afterAll(function () use (&$aggregateCdefE2eWorkspace) : void {
	if (is_array($aggregateCdefE2eWorkspace) && isset($aggregateCdefE2eWorkspace['root'])) {
		aggregate_cdef_e2e_cleanup_dir($aggregateCdefE2eWorkspace['root']);
	}
});

test('multi-member aggregate graph resolves per-member and totalling CDEFs end to end', function () use (&$aggregateCdefE2eWorkspace) : void {
	$verdict = aggregate_cdef_e2e_run($aggregateCdefE2eWorkspace, 'render-aggregate');

	expect($verdict['aggregate_map_queries'])->toBe(1)
		->and($verdict['defs'])->toHaveCount(6)
		->and($verdict['defs'][0])->toStartWith('DEF:a=')
		->and($verdict['defs'][1])->toStartWith('DEF:b=')
		->and($verdict['defs'][2])->toStartWith('DEF:c=')
		->and($verdict['defs'][3])->toStartWith('DEF:d=')
		->and($verdict['defs'][4])->toStartWith('DEF:e=')
		->and($verdict['defs'][5])->toStartWith('DEF:f=')
		->and($verdict['cdefs'])->toHaveCount(4)
		->and($verdict['cdefs'][0])->toBe('CDEF:cdefb=b,a,-')
		->and($verdict['cdefs'][1])->toBe('CDEF:cdefd=d,c,-')
		->and($verdict['cdefs'][2])->toBe('CDEF:cdeff=f,e,-');

	// Totalling item (b,a,-) sums b,d,f minus the sum of a,c,e using unknown-safe TIME guards.
	expect($verdict['cdefs'][3])->toMatch(
		'/^CDEF:cdefg=TIME,\d+,GT,b,b,UN,0,b,IF,IF,TIME,\d+,GT,d,d,UN,0,d,IF,IF,TIME,\d+,GT,f,f,UN,0,f,IF,IF,\+,\+,TIME,\d+,GT,a,a,UN,0,a,IF,IF,TIME,\d+,GT,c,c,UN,0,c,IF,IF,TIME,\d+,GT,e,e,UN,0,e,IF,IF,\+,\+,-$/'
	);

	if ($verdict['rrdtool_executed']) {
		expect($verdict['graphv_exit_code'])->toBe(0, $verdict['graphv_stderr'])
			->and($verdict['graphv_stderr'])->toBe('')
			->and($verdict['graphv_has_image_size'])->toBeTrue()
			->and($verdict['graphv_has_png'])->toBeTrue()
			->and($verdict['cacti_graphv_ok'])->toBeTrue()
			->and(array_values($verdict['xport_values']))->toBe([10, 15, 100, 150, 1000, 1500, 1665]);
	}
});

test('non-aggregate graph leaves member-local CDEF DEF names untouched', function () use (&$aggregateCdefE2eWorkspace) : void {
	$verdict = aggregate_cdef_e2e_run($aggregateCdefE2eWorkspace, 'render-non-aggregate');

	expect($verdict['aggregate_map_queries'])->toBe(1)
		->and($verdict['defs'])->toHaveCount(2)
		->and($verdict['cdefs'])->toBe(['CDEF:cdefc=b,a,-']);

	if ($verdict['rrdtool_executed']) {
		expect($verdict['graphv_exit_code'])->toBe(0, $verdict['graphv_stderr'])
			->and($verdict['graphv_has_image_size'])->toBeTrue()
			->and($verdict['cacti_graphv_ok'])->toBeTrue()
			->and(array_values($verdict['xport_values']))->toBe([100, 150]);
	}
});

test('non-member names like CDEF identifiers remain untouched in aggregate CDEF resolution', function () use (&$aggregateCdefE2eWorkspace) : void {
	$verdict = aggregate_cdef_e2e_run($aggregateCdefE2eWorkspace, 'render-untouched');

	expect($verdict['aggregate_map_queries'])->toBe(1)
		->and($verdict['defs'])->toHaveCount(4)
		->and($verdict['cdefs'])->toBe(['CDEF:cdefd=cdefe,0,EQ,d,j,IF']);
});

test('skipped member DEFs become unknown instead of reading another member DEF', function () use (&$aggregateCdefE2eWorkspace) : void {
	$verdict = aggregate_cdef_e2e_run($aggregateCdefE2eWorkspace, 'render-skipped');

	expect($verdict['aggregate_map_queries'])->toBe(1)
		->and($verdict['defs'])->toHaveCount(2)
		->and($verdict['cdefs'])->toHaveCount(3)
		->and($verdict['cdefs'][0])->toBe('CDEF:cdefa=a,POP,UNKN,a,-')
		->and($verdict['cdefs'][1])->toBe('CDEF:cdefb=b,POP,UNKN,b,-')
		->and($verdict['cdefs'][2])->toMatch(
			'/^CDEF:cdefc=a,POP,UNKN,TIME,\d+,GT,a,a,UN,0,a,IF,IF,TIME,\d+,GT,b,b,UN,0,b,IF,IF,\+,-$/'
		);

	if ($verdict['rrdtool_executed']) {
		expect($verdict['graphv_exit_code'])->toBe(0, $verdict['graphv_stderr'])
			->and($verdict['graphv_has_image_size'])->toBeTrue()
			->and($verdict['cacti_graphv_ok'])->toBeTrue()
			->and(array_values($verdict['xport_values']))->toBe(['NaN', 'NaN', 'NaN']);
	}
});

test('shared data source resolves only when every owning member agrees on the DEF', function () use (&$aggregateCdefE2eWorkspace) : void {
	$verdict = aggregate_cdef_e2e_run($aggregateCdefE2eWorkspace, 'render-shared');

	expect($verdict['aggregate_map_queries'])->toBe(1)
		->and($verdict['defs'])->toHaveCount(3)
		->and($verdict['cdefs'])->toBe([
			'CDEF:cdefa=a,8,*',
			'CDEF:cdefb=a,a,POP,UNKN,+',
		]);

	if ($verdict['rrdtool_executed']) {
		expect($verdict['graphv_exit_code'])->toBe(0, $verdict['graphv_stderr'])
			->and($verdict['graphv_has_image_size'])->toBeTrue()
			->and($verdict['cacti_graphv_ok'])->toBeTrue()
			->and(array_values($verdict['xport_values']))->toBe([80, 'NaN', 25, 250]);
	}
});

test('multi-CF member graphs align DEF indices with RRDtool RRA availability', function () use (&$aggregateCdefE2eWorkspace) : void {
	$verdict = aggregate_cdef_e2e_run($aggregateCdefE2eWorkspace, 'render-multi-cf');

	expect($verdict['aggregate_map_queries'])->toBe(1);

	if ($verdict['rrdtool_executed']) {
		// Member 1 RRD contains AVERAGE and MAX (a=in:AVG, b=out:AVG, c=in:MAX);
		// Member 2 RRD contains AVERAGE only (d=in:AVG, e=out:AVG), so member 2 diff is e,d,-.
		expect($verdict['defs'])->toHaveCount(5)
			->and($verdict['cdefs'])->toBe(['CDEF:cdefe=e,d,-'])
			->and($verdict['graphv_exit_code'])->toBe(0, $verdict['graphv_stderr'])
			->and($verdict['graphv_has_image_size'])->toBeTrue()
			->and($verdict['cacti_graphv_ok'])->toBeTrue()
			->and(array_values($verdict['xport_values']))->toBe([10, 25, 10, 100, 150]);
	} else {
		// Without rrdtool info, both members fall back to AVERAGE (a=in, b=out, c=in, d=out).
		expect($verdict['defs'])->toHaveCount(4)
			->and($verdict['cdefs'])->toBe(['CDEF:cdefe=d,c,-']);
	}
});

test('fallback mode without rrdtool validates generated aggregate DEF and CDEF command arguments cleanly', function () : void {
	$fallbackWorkspace = aggregate_cdef_e2e_create_workspace('');

	try {
		$verdict = aggregate_cdef_e2e_run($fallbackWorkspace, 'render-aggregate');

		expect($verdict['rrdtool_executed'])->toBeFalse()
			->and($verdict['graphv_exit_code'])->toBeNull()
			->and($verdict['aggregate_map_queries'])->toBe(1)
			->and($verdict['defs'])->toHaveCount(6)
			->and($verdict['cdefs'])->toHaveCount(4)
			->and($verdict['cdefs'][0])->toBe('CDEF:cdefb=b,a,-')
			->and($verdict['cdefs'][1])->toBe('CDEF:cdefd=d,c,-')
			->and($verdict['cdefs'][2])->toBe('CDEF:cdeff=f,e,-')
			->and($verdict['cdefs'][3])->toMatch(
				'/^CDEF:cdefg=TIME,\d+,GT,b,b,UN,0,b,IF,IF,TIME,\d+,GT,d,d,UN,0,d,IF,IF,TIME,\d+,GT,f,f,UN,0,f,IF,IF,\+,\+,TIME,\d+,GT,a,a,UN,0,a,IF,IF,TIME,\d+,GT,c,c,UN,0,c,IF,IF,TIME,\d+,GT,e,e,UN,0,e,IF,IF,\+,\+,-$/'
			);
	} finally {
		aggregate_cdef_e2e_cleanup_dir($fallbackWorkspace['root']);
	}
});
