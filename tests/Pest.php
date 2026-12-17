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

require_once __DIR__ . '/Helpers/CactiTestCase.php';
require_once __DIR__ . '/Expectations.php';

uses(Cacti\Tests\Helpers\CactiTestCase::class)->in('Unit', 'integration');

// Pest binds this trait to include/tests, which does not exist here. Do not
// point Pest at tests/ instead: it would then include every file in Helpers/,
// and some of those are scripts that exit.
uses(Pest\Arch\Concerns\Architectable::class)->in('Unit/Core/Architecture');

// Component groups, for example: pest --configuration=tests/phpunit.xml --group=csrf
uses()->group('clock')->in('Unit/Clock');
uses()->group('csrf')->in('Unit/Security/Csrf');
uses()->group('html-sanitizer')->in('Unit/HtmlSanitizer');
uses()->group('installer')->in('Unit/Installer');
uses()->group('rate-limiter')->in('Unit/RateLimiter');
uses()->group('rrd')->in('Unit/Core/Rrd');
uses()->group('security')->in('Unit/Security');
