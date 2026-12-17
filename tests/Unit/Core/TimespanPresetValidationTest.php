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

/*
 * The graph timespan and timeshift presets arrive as request values and are
 * kept in the session.  A value that is not a number, such as the literal
 * "undefined" a script can send, is filtered to an empty request value; it
 * must not reach the session, where the next page would hand it to
 * get_timespan() as its integer preset.
 */

namespace TimespanPresetValidationTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

beforeAll(function () : void {
	// Start request coverage before the source slice loads so its lines are credited to lib/timespan_settings.php.
	require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
	cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/timespan_settings.php', 'process_span_shift', __NAMESPACE__);
});

function read_user_setting(string $name) : string {
	return $GLOBALS['timespan_default'] ?? '7';
}

// The request filter answers 0 for a value it rejects and blanks the request value.
function gfrv(string $name) : mixed {
	$value = $GLOBALS['timespan_request'][$name] ?? '';

	if (!is_numeric($value)) {
		if (array_key_exists($name, $GLOBALS['timespan_request'])) {
			$GLOBALS['timespan_request'][$name] = '';
		}

		return 0;
	}

	return $value;
}

function isrv(string $name) : bool {
	return isset($GLOBALS['timespan_request'][$name]);
}

function grv(string $name) : mixed {
	return $GLOBALS['timespan_request'][$name] ?? '';
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['timespan_request'][$name] = $value;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('timespan_request');
});

beforeEach(function () : void {
	$GLOBALS['timespan_request'] = [];
	unset($_SESSION['sess_current_timespan']);
});

afterEach(function () : void {
	unset($GLOBALS['timespan_default']);
	unset($_SESSION['sess_current_timespan']);
});

$presets = [0 => 'Custom', 1 => 'Last Half Hour', 7 => 'Last Day', 9 => 'Last Week'];

test('a preset that is not a number falls back to the default', function (mixed $sent) use ($presets) : void {
	$GLOBALS['timespan_request'] = ['predefined_timespan' => $sent];

	process_span_shift('timespan', $presets);

	expect($_SESSION['sess_current_timespan'])->toBe('7')
		->and(grv('predefined_timespan'))->toBe('7');
})->with(['undefined', '', 'abc']);

test('a session that already holds an empty preset recovers on the next request', function () use ($presets) : void {
	$_SESSION['sess_current_timespan'] = '';

	process_span_shift('timespan', $presets);

	expect($_SESSION['sess_current_timespan'])->toBe('7');
});

test('a valid preset is kept, from the request and from the session', function () use ($presets) : void {
	$GLOBALS['timespan_request'] = ['predefined_timespan' => '9'];
	process_span_shift('timespan', $presets);

	expect($_SESSION['sess_current_timespan'])->toBe('9');

	$GLOBALS['timespan_request'] = [];
	process_span_shift('timespan', $presets);

	expect($_SESSION['sess_current_timespan'])->toBe('9');
});

test('the custom preset 0 is still accepted', function () use ($presets) : void {
	$GLOBALS['timespan_request'] = ['predefined_timespan' => '0'];
	process_span_shift('timespan', $presets);

	expect($_SESSION['sess_current_timespan'])->toBe('0');
});

test('a stored default that is not a number is not used as the fallback', function () use ($presets) : void {
	$GLOBALS['timespan_default'] = '';
	$GLOBALS['timespan_request'] = ['predefined_timespan' => 'undefined'];

	process_span_shift('timespan', $presets);

	expect($_SESSION['sess_current_timespan'])->toBe(7);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
