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

/*
 * RRDtool run through a pipe appends a status line to the graph or dump it
 * returns. The caller needs the data without that line and the timings in
 * globals.
 */

namespace RrdTrimOutputFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

beforeAll(function () : void {
	foreach (['Unix' => 'unix', 'Win' => 'win32'] as $suffix => $os) {
		// The OS test is a constant, so each platform gets a namespace of its own.
		define(__NAMESPACE__ . '\\' . $suffix . '\\CACTI_SERVER_OS', $os);
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_trim_output', __NAMESPACE__ . '\\' . $suffix);
	}
});

beforeEach(function () : void {
	foreach (['user_time', 'system_time', 'real_time'] as $name) {
		$this->saved[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
		unset($GLOBALS[$name]);
	}
});

afterEach(function () : void {
	foreach ($this->saved as $name => [$present, $value]) {
		if ($present) {
			$GLOBALS[$name] = $value;
		} else {
			unset($GLOBALS[$name]);
		}
	}
});

describe('on a Unix server', function () : void {
	it('strips the status line and publishes the timings', function () : void {
		$output = "PNGDATA\nOK u:0.01 s:0.02 r:0.35\n";

		Unix\rrdtool_trim_output($output);

		expect($output)->toBe("PNGDATA\n")
			->and((float) $GLOBALS['user_time'])->toBe(0.01)
			->and((float) $GLOBALS['system_time'])->toBe(0.02)
			->and((float) $GLOBALS['real_time'])->toBe(0.35);
	});

	it('cuts at the last status line when the data holds the same text', function () : void {
		$output = "binary OK u:9 s:9 r:9 inside\nOK u:1.5 s:0 r:2\n";

		Unix\rrdtool_trim_output($output);

		expect($output)->toBe("binary OK u:9 s:9 r:9 inside\n")
			->and((float) $GLOBALS['real_time'])->toBe(2.0);
	});

	it('leaves output without a status line and the timings untouched', function (string $input) : void {
		$output = $input;

		Unix\rrdtool_trim_output($output);

		expect($output)->toBe($input)
			->and([$GLOBALS['user_time'] ?? null, $GLOBALS['system_time'] ?? null, $GLOBALS['real_time'] ?? null])->toBe([null, null, null]);
	})->with([
		'empty'           => [''],
		'plain data'      => ["1,2,3\n"],
		'bare OK'         => ["OK\n"],
		'status mid-text' => ['xOK uptime'],
	]);

	it('reduces output that is only a status line to nothing', function () : void {
		$output = "OK u:0.00 s:0.00 r:0.00\n";

		Unix\rrdtool_trim_output($output);

		expect($output)->toBe('');
	});
});

describe('on a Windows server', function () : void {
	it('removes the trailing OK marker and whitespace', function (string $input, string $expected) : void {
		$output = $input;

		Win\rrdtool_trim_output($output);

		expect($output)->toBe($expected);
	})->with([
		'newline'    => ["DATA OK\r\n", 'DATA'],
		'no marker'  => ['DATA', 'DATA'],
		'empty'      => ['', ''],
	]);
});
