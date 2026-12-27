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

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';

it('counts only arrays through both public helpers', function (mixed $value, int $size) : void {
	expect(cacti_sizeof($value))->toBe($size)
		->and(cacti_count($value))->toBe($size);
})->with([
	'list'             => [[1, 2, 3], 3],
	'map'              => [['a' => null, 'b' => false], 2],
	'empty'            => [[], 0],
	'query failure'    => [false, 0],
	'missing'          => [null, 0],
	'text'             => ['not an array', 0],
	'countable object' => [fn () => new ArrayObject([1]), 0],
]);
