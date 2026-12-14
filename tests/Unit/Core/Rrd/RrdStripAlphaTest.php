<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';

test('an unset graph item value is not numeric and raises no notice', function (mixed $value, mixed $expected): void {
	$messages = [];

	set_error_handler(static function (int $level, string $message) use (&$messages) : bool {
		$messages[] = $message;

		return true;
	});

	try {
		$result = strip_alpha($value);
	} finally {
		restore_error_handler();
	}

	expect($result)->toBe($expected)->and($messages)->toBe([]);
})->with([
	'null'   => [null, false],
	'empty'  => ['', false],
	'number' => ['12.5', '12.5'],
	'units'  => ['12.5 ms', '12.5']
]);
