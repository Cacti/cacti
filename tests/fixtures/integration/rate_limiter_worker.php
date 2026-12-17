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

/*
 * One independent database client for the rate limiter concurrency tests.
 * Each process opens its own connection, waits for a shared start time so
 * the clients overlap, and prints a JSON verdict.
 *
 *   attempt <policy> <max> <window> <key> <start>
 *   cross   <first key> <second key> <pause seconds>
 */

declare(strict_types = 1);

use Cacti\RateLimiter\DatabaseStorage;
use Cacti\RateLimiter\LimiterFactory;
use Cacti\Tests\Helpers\RateLimiter\TestDatabase;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require dirname(__DIR__, 2) . '/Helpers/RateLimiter/TestDatabase.php';

$storage = new DatabaseStorage(TestDatabase::connect(), TestDatabase::SECRET);

switch ($argv[1] ?? '') {
	case 'attempt':
		[, , $policy, $limit, $interval, $key, $start] = $argv;

		$config = ['name' => 'worker', 'policy' => $policy, 'max' => (int) $limit];
		$config += $policy === 'token_bucket' ? ['refill' => ['every' => (int) $interval]] : ['window' => (int) $interval];
		$limiter = LimiterFactory::fromArray($config, $storage)->forKey($key);

		time_sleep_until((float) $start);

		print json_encode(['accepted' => $limiter->attempt()->allowed()]);

		break;
	case 'cross':
		[, , $first, $second, $pause] = $argv;

		$attempts = 0;
		$storage->withLock($first, function () use ($storage, $second, $pause, &$attempts) : void {
			$attempts++;
			usleep((int) ((float) $pause * 1_000_000));
			$storage->withLock($second, static fn () : bool => true);
		});

		print json_encode(['attempts' => $attempts]);

		break;
	default:
		fwrite(STDERR, "Unknown mode\n");
		exit(2);
}
