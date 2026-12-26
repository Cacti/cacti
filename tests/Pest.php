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
require_once __DIR__ . '/Datasets/SecurityPayloads.php';

// Pest loads this file through include/tests/Pest.php and resolves relative
// paths from there, where they match nothing. Keep every path absolute.
uses(Cacti\Tests\Helpers\CactiTestCase::class)->in(__DIR__ . '/Unit', __DIR__ . '/Integration', __DIR__ . '/Fuzz');

// Pest binds plugin traits below include/, its project root, so bind this one
// here. Do not move the root with --test-directory: Pest would then include
// every file in Helpers/, and some of those are scripts that exit.
uses(Pest\Arch\Concerns\Architectable::class)->in(__DIR__ . '/Architecture');

// Component groups, for example: pest --configuration=tests/phpunit.xml --group=csrf
uses()->group('clock')->in(__DIR__ . '/Unit/Clock');
uses()->group('csrf')->in(__DIR__ . '/Unit/Security/Csrf');
uses()->group('html-sanitizer')->in(__DIR__ . '/Unit/HtmlSanitizer');
uses()->group('installer')->in(__DIR__ . '/Unit/Installer');
uses()->group('rate-limiter')->in(__DIR__ . '/Unit/RateLimiter');
uses()->group('rrd')->in(__DIR__ . '/Unit/Core/Rrd');
uses()->group('security')->in(__DIR__ . '/Unit/Security');
uses()->group('aggregate')->in(__DIR__ . '/Unit/Ui/Aggregate', __DIR__ . '/Unit/Security/SqlInjection/AggregateSequenceSqliTest.php');
uses()->group('cdef-database')->in(__DIR__ . '/Integration/CdefDatabaseIntegrationTest.php', __DIR__ . '/Integration/CdefConsumerIntegrationTest.php', __DIR__ . '/Integration/CdefRepairContractTest.php');
uses()->group('data-query-database')->in(__DIR__ . '/Integration/DataQueryReindexTest.php');
