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

use Cacti\Clock\Clock;
use Cacti\Clock\MockClock;

require_once dirname(__DIR__, 3) . '/lib/reports.php';
require_once dirname(__DIR__, 3) . '/lib/rrd.php';

beforeEach(function () {
	$this->session                                           = $_SESSION ?? [];
	$this->separators                                        = $GLOBALS['datechar'] ?? null;
	$GLOBALS['datechar']                                     = ['-', '/', '.'];
	$this->settings                                          = $GLOBALS['config'][OPTIONS_CLI] ?? [];
	$GLOBALS['config'][OPTIONS_CLI]['reports_log_verbosity'] = '0';
});

afterEach(function () {
	$_SESSION                       = $this->session;
	$GLOBALS['datechar']            = $this->separators;
	$GLOBALS['config'][OPTIONS_CLI] = $this->settings;
});

test('core, reports and legends preserve the configured date order and separator', function () {
	global $config;

	$graph = ['graph_start' => 946728000, 'graph_end' => 946731600];

	foreach (['m-d-Y', 'M-d-Y', 'd-m-Y', 'd-M-Y', 'Y-m-d', 'Y-M-d'] as $id => $pattern) {
		foreach (['-', '/', '.'] as $separator => $character) {
			$config[OPTIONS_CLI]['default_date_format'] = (string) $id;
			$config[OPTIONS_CLI]['default_datechar']    = (string) $separator;
			$_SESSION[OPTIONS_USER]                     = $config[OPTIONS_CLI];
			$expected                                   = str_replace('-', $character, $pattern) . ' H:i:s';

			expect(date_time_format())->toBe($expected)
				->and(reports_date_time_format())->toBe($expected)
				->and(rrdtool_function_format_graph_date($graph))->toContain(str_replace(':', '\\:', date($expected, $graph['graph_start'])));
		}
	}
});

test('reports use the core fallback for an unknown date format', function () {
	$GLOBALS['config'][OPTIONS_CLI]['default_date_format'] = '99';
	$GLOBALS['config'][OPTIONS_CLI]['default_datechar']    = '1';

	expect(date_time_format())->toBe('Y/m/d H:i:s')
		->and(reports_date_time_format())->toBe('Y/m/d H:i:s');
});

test('graph legends use the core fallback for an unknown date format', function () {
	$GLOBALS['config'][OPTIONS_CLI]['default_date_format'] = '99';
	$GLOBALS['config'][OPTIONS_CLI]['default_datechar']    = '1';
	$_SESSION[OPTIONS_USER]                                = $GLOBALS['config'][OPTIONS_CLI];
	$graph                                                 = ['graph_start' => 0, 'graph_end' => 3600];

	expect(rrdtool_function_format_graph_date($graph))->toContain('From ' . date('Y/m/d', 0));
});

test('an unknown separator falls back to slash without losing format zero', function () {
	$GLOBALS['config'][OPTIONS_CLI]['default_date_format'] = '0';
	$GLOBALS['config'][OPTIONS_CLI]['default_datechar']    = '99';

	expect(reports_date_time_format())->toBe('m/d/Y H:i:s');
});

test('the localized date helper preserves Unix epoch zero', function () {
	expect(__date('Y-m-d', 0))->toBe(date('Y-m-d', 0));
});

test('localized formats leave escaped names and literal markers alone', function () {
	$format = '\D \M \F \l #1 Y';
	expect(__date($format, 946728000))->toBe(date($format, 946728000));
});

test('the bootstrap constant agrees with the default used after settings load', function () {
	expect(CACTI_DATE_TIME_FORMAT)->toBe('Y-m-d H:i:s');
});

test('invalid settings use the same fallback in all contexts', function () {
	foreach (['', '99', false, []] as $value) {
		$GLOBALS['config'][OPTIONS_CLI]['default_date_format'] = $value;
		$GLOBALS['config'][OPTIONS_CLI]['default_datechar']    = $value;

		expect(date_time_format())->toBe('Y/m/d H:i:s')
			->and(reports_date_time_format())->toBe('Y/m/d H:i:s');
	}
});

test('CLI uses current site preferences even with session data', function () {
	$GLOBALS['config'][OPTIONS_CLI]['default_date_format'] = '0';
	$GLOBALS['config'][OPTIONS_CLI]['default_datechar']    = '0';
	$_SESSION[OPTIONS_USER]                                = ['default_date_format' => '2', 'default_datechar' => '2'];

	expect(cacti_date(0, 'UTC'))->toBe('01-01-1970')
		->and(cacti_time(-1, 'UTC'))->toBe('23:59:59')
		->and(cacti_datetime(-1, 'UTC'))->toBe('12-31-1969 23:59:59');

	$GLOBALS['config'][OPTIONS_CLI]['default_date_format'] = '4';
	$GLOBALS['config'][OPTIONS_CLI]['default_datechar']    = '2';

	expect(cacti_date_format(0, timezone: 'UTC'))->toBe('1970.01.01 00:00:00')
		->and(cacti_date_format(0, 'long', 'UTC', 'en-US'))->toBe('Thursday, 1970 January 01 00:00:00');
});

test('explicit zones preserve instants across gaps, overlaps and calendar boundaries', function () {
	$state = [date_default_timezone_get(), getenv('TZ')];
	$zone  = new DateTimeZone('America/New_York');

	foreach ([
		['2024-03-10 06:59:59', $zone, '2024-03-10 01:59:59 -05:00'],
		['2024-03-10 07:00:00', $zone, '2024-03-10 03:00:00 -04:00'],
		['2024-11-03 05:30:00', $zone, '2024-11-03 01:30:00 -04:00'],
		['2024-11-03 06:30:00', $zone, '2024-11-03 01:30:00 -05:00'],
		['2024-02-28 18:15:00', 'Asia/Kathmandu', '2024-02-29 00:00:00 +05:45'],
		['2024-01-01 03:29:59', 'America/St_Johns', '2023-12-31 23:59:59 -03:30'],
	] as [$utc, $timezone, $expected]) {
		$timestamp = (new DateTimeImmutable($utc . ' UTC'))->getTimestamp();

		expect(cacti_date_format($timestamp, 'Y-m-d H:i:s P', $timezone))->toBe($expected);
	}

	expect(cacti_timezone($zone))->toBe($zone)
		->and(fn () => cacti_timezone('Invalid/Zone'))->toThrow(DateInvalidTimeZoneException::class)
		->and([date_default_timezone_get(), getenv('TZ')])->toBe($state);
});

test('timestamps beyond 2038 retain their full value', function () {
	expect(cacti_date_format(2147483648, 'Y-m-d H:i:s', 'UTC'))->toBe('2038-01-19 03:14:08');
})->skip(PHP_INT_SIZE < 8, 'Requires 64-bit integers');

test('localized names follow the display zone and preserve escaped characters', function () {
	expect(cacti_date_format(0, 'l F \D #1', '-03:30', 'fr-FR'))->toBe('mercredi décembre D #1')
		->and(cacti_date_format(0, 'l F', 'UTC', 'de-DE'))->toBe('Donnerstag Januar')
		->and(cacti_date_format(0, 'D M', 'UTC', 'en-US'))->toBe('Thu Jan')
		->and(__date('D M F l', 0))->toBe(date('D M F l', 0));
});

test('unusable locales and unavailable tokenization fall back to native names', function () {
	expect(cacti_date_format(0, 'F', 'UTC', str_repeat('a', INTL_MAX_LOCALE_LEN + 1)))->toBe('January');

	// The backtracking limit has no effect on a compiled pattern, and this
	// process may already have compiled it, so tokenize in a child without JIT.
	$code  = 'require ' . var_export(CACTI_PATH_INCLUDE . '/vendor/autoload.php', true) . '; require ' . var_export(CACTI_PATH_LIBRARY . '/CactiDate.php', true) . '; echo cacti_date_format(0, "F", "UTC", "fr-FR", false);';
	$month = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d pcre.jit=0 -d pcre.backtrack_limit=0 -r ' . escapeshellarg($code) . ' 2>&1');

	expect($month)->toBe('January');
});

test('relative displays and graph ranges use one overridable clock', function () {
	global $days_from_time_settings;
	$settings = $days_from_time_settings;

	// Pest loads the bootstrap in a separate scope.
	require CACTI_PATH_INCLUDE . '/global_arrays.php';

	$clock                                                 = Clock::get();
	$GLOBALS['config'][OPTIONS_CLI]['default_date_format'] = '4';
	$GLOBALS['config'][OPTIONS_CLI]['default_datechar']    = '0';

	try {
		Clock::set(new MockClock('@946728000'));
		$range    = ['graph_start' => -3600, 'graph_end' => -1];
		$absolute = ['graph_start' => 946724400, 'graph_end' => 946727999];
		$mixed    = ['graph_start' => -3600, 'graph_end' => 1];
		$missing  = [];

		expect(cacti_now())->toBe(946728000)
			->and(cacti_duration(0))->toBe('0s')
			->and(cacti_time_ago(946727939))->toBe('1m:1s ago')
			->and(cacti_time_ago(1, now: 0))->toBe('in 1s')
			->and(rrdtool_function_format_graph_date($range))->toBe(rrdtool_function_format_graph_date($absolute))
			->and(rrdtool_function_format_graph_date($mixed))->toBe('')
			->and(rrdtool_function_format_graph_date($missing))->toBe('');
	} finally {
		Clock::set($clock);
		$days_from_time_settings = $settings;
	}
});

test('an unsupported ICU zone cannot cache a fallback for the next named zone', function () {
	// Some ICU builds cannot convert PHP's abbreviation-only DateTimeZone.
	expect(cacti_date_format(1705320000, 'F', 'EDT', 'fr-FR'))->toBe('janvier');

	expect(cacti_date_format(1705320000, 'F', 'America/New_York', 'fr-FR'))->toBe('janvier');
});
