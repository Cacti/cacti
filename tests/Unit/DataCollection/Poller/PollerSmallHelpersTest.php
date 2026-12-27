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

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 4) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 4) . '/lib/database.php';
require_once dirname(__DIR__, 4) . '/lib/poller.php';

describe('file_escaped', function () : void {
	it('is true only for a name wrapped in double quotes', function (string $name, bool $expected) : void {
		expect(file_escaped($name))->toBe($expected);
	})->with([
		'quoted'          => ['"/usr/bin/rrdtool"', true],
		'quoted spaces'   => ['"C:/Program Files/rrd.exe"', true],
		'bare'            => ['/usr/bin/rrdtool', false],
		'opening only'    => ['"/usr/bin/rrdtool', false],
		'closing only'    => ['/usr/bin/rrdtool"', false],
		'single quotes'   => ["'/usr/bin/rrdtool'", false],
		'empty'           => ['', false],
	]);
});

describe('script_server_timeout', function () : void {
	it('uses an explicit positive timeout as given', function (float $timeout) : void {
		expect(script_server_timeout($timeout))->toBe($timeout);
	})->with([
		'fraction' => 0.5,
		'seconds'  => 12.0,
	]);

	it('falls back to 25 seconds when nothing usable is configured', function (float $timeout) : void {
		expect(script_server_timeout($timeout))->toBe(25.0);
	})->with([
		'zero'     => 0.0,
		'negative' => -3.0,
		'nan'      => NAN,
		'infinite' => INF,
	]);
});
