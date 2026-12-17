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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('create sets the owner of a regular RRDfile only, without following links', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/CreateOwnership.php');

	expect($result['regular']['owner'])->toBe(['lchown /regular', 'lchgrp /regular', 'lchown /regular/ds_1.rrd', 'lchgrp /regular/ds_1.rrd'])
		->and($result['regular']['log'])->toBe([])
		->and($result['symlink']['owner'])->toBe(['lchown /symlink', 'lchgrp /symlink'])
		->and($result['symlink']['log'])->toHaveCount(1)
		->and($result['shared']['owner'])->toBe(['lchown /shared', 'lchgrp /shared'])
		->and($result['shared']['log'])->toHaveCount(1);
});

test('a directory another process created first is not an error', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/CreateOwnership.php');

	expect($result['race']['log'])->toBe([])
		->and($result['race']['owner'])->toContain('lchown /race', 'lchown /race/ds_1.rrd');
});
