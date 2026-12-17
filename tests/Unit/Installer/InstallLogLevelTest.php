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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once CACTI_PATH_BASE . '/install/functions.php';

describe('log_install_level_name', function () : void {
	it('names each verbosity level the installer log uses', function (int $level, string $name) : void {
		expect(log_install_level_name($level))->toBe($name);
	})->with([
		'none'   => [POLLER_VERBOSITY_NONE, 'always'],
		'low'    => [POLLER_VERBOSITY_LOW, 'general'],
		'medium' => [POLLER_VERBOSITY_MEDIUM, 'info'],
		'high'   => [POLLER_VERBOSITY_HIGH, 'notice'],
		'debug'  => [POLLER_VERBOSITY_DEBUG, 'debug'],
	]);

	it('reports the number for a level it has no name for', function (int $level) : void {
		expect(log_install_level_name($level))->toBe('Unknown (' . $level . ')');
	})->with([
		'zero'        => 0,
		'negative'    => -4,
		'devdbg'      => POLLER_VERBOSITY_DEVDBG,
		'far too big' => 99,
	]);
});

describe('log_install_level_sanitize', function () : void {
	it('passes a level inside the supported range through unchanged', function (mixed $level, int $expected) : void {
		ob_start();
		$result = log_install_level_sanitize($level);
		$output = ob_get_clean();

		expect($result)->toBe($expected)->and($output)->toBe('');
	})->with([
		'lowest'             => [POLLER_VERBOSITY_NONE, POLLER_VERBOSITY_NONE],
		'middle'             => [POLLER_VERBOSITY_MEDIUM, POLLER_VERBOSITY_MEDIUM],
		'highest'            => [POLLER_VERBOSITY_DEBUG, POLLER_VERBOSITY_DEBUG],
		'string from the db' => ['4', POLLER_VERBOSITY_HIGH],
	]);

	it('uses the default for a level that is unset', function (mixed $level) : void {
		ob_start();
		$result = log_install_level_sanitize($level, POLLER_VERBOSITY_LOW);
		ob_end_clean();

		expect($result)->toBe(POLLER_VERBOSITY_LOW);
	})->with([
		'zero'         => 0,
		'zero string'  => '0',
		'null'         => null,
	]);

	it('defaults to the lowest level when the caller gives no default', function () : void {
		expect(log_install_level_sanitize(null))->toBe(POLLER_VERBOSITY_NONE);
	});

	it('clamps a level that is out of range and says so', function (int $level, int $expected, string $message) : void {
		ob_start();
		$result = log_install_level_sanitize($level);
		$output = ob_get_clean();

		expect($result)->toBe($expected)->and($output)->toBe($message . PHP_EOL);
	})->with([
		'below the range' => [-3, POLLER_VERBOSITY_NONE, 'Level too low - "-3"'],
		'above the range' => [9, POLLER_VERBOSITY_DEBUG, 'Level too high - "9"'],
		'devdbg'          => [POLLER_VERBOSITY_DEVDBG, POLLER_VERBOSITY_DEBUG, 'Level too high - "6"'],
	]);
});
