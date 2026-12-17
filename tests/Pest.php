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

// Pest loads this file through include/tests/Pest.php and resolves relative
// paths from there, where they match nothing. Keep every path absolute.
require_once __DIR__ . '/Helpers/CactiTestCase.php';

uses(Cacti\Tests\Helpers\CactiTestCase::class)->in(__DIR__ . '/Unit', __DIR__ . '/integration');
