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
 * get_daysfromtime() turns seconds into "1d:2h:3m" text, get_timeinstate()
 * picks which clock a device's "time in state" comes from, and
 * date_time_format() builds the date format from the two display settings.
 */

/**
 * Set a config option for the running process without touching the database.
 */
function duration_test_set_option(string $name, mixed $value) : void {
	$var = CACTI_WEB ? '_SESSION' : 'config';
	$key = CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI;

	$GLOBALS[$var][$key][$name] = $value;
}

/**
 * The unit bootstrap loads include/global_arrays.php outside the global scope,
 * so read the real unit table out of that file and publish it as the global
 * that get_daysfromtime() reads.
 */
function duration_test_unit_table() : array {
	$source = (string) file_get_contents(dirname(__DIR__, 3) . '/include/global_arrays.php');

	if (!preg_match('/^\$days_from_time_settings = (\[.*?^\]);$/ms', $source, $match)) {
		throw new RuntimeException('days_from_time_settings not found in global_arrays.php');
	}

	$file = tempnam(sys_get_temp_dir(), 'dft');
	file_put_contents($file, '<?php return ' . $match[1] . ';');

	try {
		return require $file;
	} finally {
		unlink($file);
	}
}

beforeEach(function () : void {
	$this->savedTable                       = $GLOBALS['days_from_time_settings'] ?? null;
	$GLOBALS['days_from_time_settings']     = duration_test_unit_table();

	$var = CACTI_WEB ? '_SESSION' : 'config';
	$key = CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI;

	$this->savedOptions  = $GLOBALS[$var][$key] ?? null;
	$GLOBALS[$var][$key] = is_array($this->savedOptions) ? $this->savedOptions : [];
	duration_test_set_option('poller_interval', 300);
});

afterEach(function () : void {
	if ($this->savedTable === null) {
		unset($GLOBALS['days_from_time_settings']);
	} else {
		$GLOBALS['days_from_time_settings'] = $this->savedTable;
	}

	$var = CACTI_WEB ? '_SESSION' : 'config';
	$key = CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI;

	if ($this->savedOptions === null) {
		unset($GLOBALS[$var][$key]);
	} else {
		$GLOBALS[$var][$key] = $this->savedOptions;
	}
});

describe('get_daysfromtime', function () : void {
	it('starts at the largest non-zero unit and keeps the smaller ones', function (int $seconds, string $expected) : void {
		expect(get_daysfromtime($seconds))->toBe($expected);
	})->with([
		'under a minute'    => [59, ''],
		'one minute'        => [60, '1m'],
		'hour and minute'   => [3700, '1h:1m'],
		'exact hour'        => [3600, '1h:0m'],
		'day hour minute'   => [90061, '1d:1h:1m'],
		'a year and a day'  => [31536000 + 86400, '1y:1d:0h:0m'],
		'zero'              => [0, ''],
	]);

	it('adds seconds when asked', function () : void {
		expect(get_daysfromtime(90061, true))->toBe('1d:1h:1m:1s')
			->and(get_daysfromtime(5, true))->toBe('5s');
	});

	it('shows every unit from the largest when asked for all', function () : void {
		expect(get_daysfromtime(3700, false, '', DAYS_FORMAT_SHORT, true))->toBe('0y:0d:1h:1m');
	});

	it('pads each value', function () : void {
		expect(get_daysfromtime(3700, false, '0'))->toBe('01h:01m');
	});

	it('rounds a fractional time up', function () : void {
		expect(get_daysfromtime(59.2))->toBe('1m');
	});

	it('uses the long text formats', function () : void {
		expect(get_daysfromtime(90060, false, '', DAYS_FORMAT_MEDIUM_LOG))->toBe('1 days, 1 hrs, 1 mins');
	});

	it('falls back to the short format for an unknown format number', function () : void {
		expect(get_daysfromtime(3700, false, '', 99))->toBe('1h:1m');
	});
});

describe('get_timeinstate', function () : void {
	/** A device row with every field the function may read. */
	function duration_test_host(array $override = []) : array {
		return $override + [
			'availability_method'     => 2,
			'status'                  => 3,
			'status_event_count'      => 0,
			'status_rec_date'         => '1970-01-01 00:00:00',
			'total_polls'             => 0,
			'snmp_sysUpTimeInstance'  => 0,
		];
	}

	it('reports N/A for a device that is not polled', function () : void {
		expect(get_timeinstate(duration_test_host(['availability_method' => 0, 'instate' => 5000])))->toBe('N/A');
	});

	it('uses the stored instate value first', function () : void {
		expect(get_timeinstate(duration_test_host(['instate' => 3700])))->toBe('1h:1m');
	});

	it('counts events times the polling interval for an up or recovering device', function (int $status) : void {
		$host = duration_test_host(['status' => $status, 'status_event_count' => 3]);

		expect(get_timeinstate($host))->toBe('15m');
	})->with(['up' => 1, 'recovering' => 2, 'disabled' => 5]);

	it('counts polls times the interval for a down device that never changed state', function () : void {
		expect(get_timeinstate(duration_test_host(['status' => 0, 'total_polls' => 10])))->toBe('50m');
	});

	it('measures from the last status change when there is one', function () : void {
		$host = duration_test_host(['status_rec_date' => date('Y-m-d H:i:s', time() - 7205)]);

		expect(get_timeinstate($host))->toBe('2h:0m');
	});

	it('falls back to the SNMP uptime in hundredths of a second', function () : void {
		$host = duration_test_host(['status' => 1, 'snmp_sysUpTimeInstance' => 360000]);

		expect(get_timeinstate($host))->toBe('1h:0m');
	});

	it('treats an absurd duration as unknown', function () : void {
		expect(get_timeinstate(duration_test_host(['instate' => 3e13])))->toBe('N/A');
	});

	it('says since install when the date is asked for and nothing is known', function () : void {
		expect(get_timeinstate(duration_test_host(['availability_method' => 0]), true))->toBe('Since Install');
	});

	it('gives the start date when the date is asked for', function () : void {
		$format = defined('CACTI_DATE_TIME_FORMAT') ? CACTI_DATE_TIME_FORMAT : 'Y-m-d H:i:s';
		$result = get_timeinstate(duration_test_host(['instate' => 3600]), true);

		expect([$result])->toBeIn([[date($format, time() - 3600)], [date($format, time() - 3601)], [date($format, time() - 3599)]]);
	});
});

describe('date_time_format', function () : void {
	it('builds the format from the date order and separator settings', function (int $order, int $char, string $expected) : void {
		duration_test_set_option('default_date_format', $order);
		duration_test_set_option('default_datechar', $char);

		expect(date_time_format())->toBe($expected);
	})->with([
		'month day year slash'  => [GD_MO_D_Y, GDC_SLASH, 'm/d/Y H:i:s'],
		'month name hyphen'     => [GD_MN_D_Y, GDC_HYPHEN, 'M-d-Y H:i:s'],
		'day month dot'         => [GD_D_MO_Y, GDC_DOT, 'd.m.Y H:i:s'],
		'day month name slash'  => [GD_D_MN_Y, GDC_SLASH, 'd/M/Y H:i:s'],
		'year month day hyphen' => [GD_Y_MO_D, GDC_HYPHEN, 'Y-m-d H:i:s'],
		'year month name dot'   => [GD_Y_MN_D, GDC_DOT, 'Y.M.d H:i:s'],
		'unknown order'         => [99, GDC_SLASH, 'Y/m/d H:i:s'],
		'unknown separator'     => [GD_Y_MO_D, 99, 'Y/m/d H:i:s'],
	]);
});
