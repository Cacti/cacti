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

use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockError;
use Cacti\Lock\Exception\LockExtendFailed;
use Cacti\Lock\Exception\LockLapsed;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Exception\LockReleaseFailed;
use Cacti\Lock\Exception\LockTampered;

test('every lock error shares one marker and its own meaning', function (string $class, string $meaning) {
	expect(new $class('x'))->toBeInstanceOf(LockError::class)
		->toBeInstanceOf($meaning);
})->with([
	'backend failure' => [LockBackendFailure::class, RuntimeException::class],
	'lapsed'          => [LockLapsed::class, RuntimeException::class],
	'release failed'  => [LockReleaseFailed::class, RuntimeException::class],
	'extend failed'   => [LockExtendFailed::class, RuntimeException::class],
	'tampered'        => [LockTampered::class, RuntimeException::class],
	'misuse'          => [LockMisuse::class, InvalidArgumentException::class],
]);
