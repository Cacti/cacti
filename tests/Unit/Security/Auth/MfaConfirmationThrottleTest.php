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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeEach(function () {
	$this->result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/MfaConfirmationThrottleProbe.php');
});

test('identity confirmation stops checking passwords once the account and address limit is reached', function () {
	expect($this->result['password_statuses'])->toBe(['403' => 30])
		->and($this->result['password_checked'])->toBe(10)
		->and($this->result['correct_while_throttled'])->toBe('403')
		->and($this->result['checked_after_correct'])->toBe(10)
		->and($this->result['throttle_log'])->toBe(21);
});

test('the per-account confirmation limit follows the account to another client address', function () {
	// The 30 attempts above used up the account's count for any address, so a
	// new address, whose own count is empty, is refused as well.
	expect($this->result['correct_other_address'])->toBe('403');
});

test('a successful confirmation clears the count and cancelling is not counted', function () {
	expect($this->result['mistakes_then_success'])->toBe(['403' => 24, 'redirect' => 3])
		->and($this->result['correct_after_cancels'])->toBe('redirect');
});
