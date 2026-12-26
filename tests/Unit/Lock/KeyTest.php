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

use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Key;

mutates(Key::class);

test('a key names a lock and carries its own random token', function () {
	$one = Key::named('poller.1');
	$two = Key::named('poller.1');

	expect($one->name)->toBe('poller.1')
		->and($one->token)->toMatch('/^[0-9a-f]{32}$/')
		->and($one->token)->not->toBe($two->token);
});

test('a lock needs a name', function () {
	Key::named('');
})->throws(LockMisuse::class, 'A lock needs a name.');
