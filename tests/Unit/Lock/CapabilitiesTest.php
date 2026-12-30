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

use Cacti\Lock\Capabilities;

mutates(Capabilities::class);

test('capabilities default to none', function () {
	expect(new Capabilities())
		->shared->toBeFalse()
		->blocking->toBeFalse()
		->expiring->toBeFalse();
});

test('each capability can be switched on', function () {
	expect(new Capabilities(shared: true, blocking: true, expiring: true))
		->shared->toBeTrue()
		->blocking->toBeTrue()
		->expiring->toBeTrue();
});
