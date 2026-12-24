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

afterEach(function () : void {
	unset($GLOBALS['cacti_tc_saved_value'], $GLOBALS['cacti_tc_absent']);
});

test('restoreGlobals() puts back a saved value and drops a key that was absent', function () : void {
	$GLOBALS['cacti_tc_saved_value'] = ['before'];
	unset($GLOBALS['cacti_tc_absent']);

	$this->saveGlobals('cacti_tc_saved_value', 'cacti_tc_absent');

	$GLOBALS['cacti_tc_saved_value'][] = 'written by the test';
	$GLOBALS['cacti_tc_absent']        = 'created by the test';

	$this->restoreGlobals();

	expect($GLOBALS['cacti_tc_saved_value'])->toBe(['before'])
		->and($GLOBALS)->not->toHaveKey('cacti_tc_absent');
});

test('a key that held null is restored as null, not removed', function () : void {
	$GLOBALS['cacti_tc_saved_value'] = null;

	$this->saveGlobals('cacti_tc_saved_value');
	$GLOBALS['cacti_tc_saved_value'] = 'changed';
	$this->restoreGlobals();

	expect($GLOBALS)->toHaveKey('cacti_tc_saved_value')
		->and($GLOBALS['cacti_tc_saved_value'])->toBeNull();
});

test('restoreGlobals() forgets what it restored', function () : void {
	$GLOBALS['cacti_tc_saved_value'] = 'first';

	$this->saveGlobals('cacti_tc_saved_value');
	$this->restoreGlobals();

	$GLOBALS['cacti_tc_saved_value'] = 'second';
	$this->restoreGlobals();

	expect($GLOBALS['cacti_tc_saved_value'])->toBe('second');
});

test('test teardown restores extra globals without a file cleanup hook', function () : void {
	$GLOBALS['cacti_tc_saved_value'] = null;
	unset($GLOBALS['cacti_tc_absent']);

	// Exercise a separate case so its teardown runs before these assertions.
	$case = new class(__FUNCTION__) extends Cacti\Tests\Helpers\CactiTestCase {};
	$case->setUp();

	try {
		$case->saveGlobals('cacti_tc_saved_value', 'cacti_tc_absent');
		$GLOBALS['cacti_tc_saved_value'] = 'changed';
		$GLOBALS['cacti_tc_absent']      = 'created';
	} finally {
		$case->tearDown();
	}

	expect($GLOBALS)->toHaveKey('cacti_tc_saved_value')
		->and($GLOBALS['cacti_tc_saved_value'])->toBeNull()
		->and($GLOBALS)->not->toHaveKey('cacti_tc_absent');
});
