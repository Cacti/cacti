<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * cacti_log() already folds line breaks for the log file. The syslog copy
 * must be folded the same way so one call writes one syslog record.
 */

namespace CactiSyslogFixture {
	function openlog(string $prefix, int $flags, int $facility) : bool {
		return true;
	}

	function closelog() : bool {
		return true;
	}

	function syslog(int $priority, string $message) : bool {
		$GLOBALS['cacti_syslog_records'][] = [$priority, $message];

		return true;
	}
}

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_log', 'CactiSyslogFixture');
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_log_write', 'CactiSyslogFixture');

	// Globals these tests write that CactiTestCase does not restore by itself.
	beforeEach(function () : void {
		$this->saveGlobals('cacti_syslog_records');
	});

	beforeEach(function () {
		global $config;

		$this->saved_options = $config[OPTIONS_CLI] ?? [];

		$config[OPTIONS_CLI]['log_destination']        = 3;
		$config[OPTIONS_CLI]['selective_debug']        = '';
		$config[OPTIONS_CLI]['selective_plugin_debug'] = '';
		$config[OPTIONS_CLI]['log_verbosity']          = POLLER_VERBOSITY_LOW;
		$config[OPTIONS_CLI]['log_perror']             = 'on';
		$config[OPTIONS_CLI]['log_pwarn']              = 'on';
		$config[OPTIONS_CLI]['log_pstats']             = 'on';

		$GLOBALS['cacti_syslog_records'] = [];
	});

	afterEach(function () {
		global $config;

		$config[OPTIONS_CLI] = $this->saved_options;
	});

	test('each syslog severity receives the message on one line', function (string $label, int $priority) {
		CactiSyslogFixture\cacti_log($label . ": first\r\n  second\nthird", false, 'TEST', POLLER_VERBOSITY_LOW);

		expect($GLOBALS['cacti_syslog_records'])->toBe([[$priority, 'TEST: ' . $label . ': first second third']]);
	})->with([
		['ERROR', LOG_CRIT],
		['WARNING', LOG_WARNING],
		['STATS', LOG_INFO],
	]);

	test('the library logger sends every syslog severity without failing', function (string $label) {
		expect(cacti_log($label . ": first\nsecond", false, 'TEST', POLLER_VERBOSITY_LOW))->not->toBeFalse();
	})->with(['ERROR', 'WARNING', 'STATS']);

	afterEach(function () : void {
		$this->restoreGlobals();
	});
}
