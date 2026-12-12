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
 * Feature: Limiting policies
 *
 * A caller builds limiters from configuration arrays and asks them whether
 * work may proceed. Time is moved by hand.
 */

declare(strict_types = 1);

use Cacti\RateLimiter\CompoundLimiter;
use Cacti\RateLimiter\Exception\LimitExceededException;
use Cacti\RateLimiter\InMemoryStorage;
use Cacti\RateLimiter\LimiterFactory;
use Cacti\Tests\Helpers\RateLimiter\ManualClock;

require_once dirname(__DIR__, 2) . '/Helpers/RateLimiter/ManualClock.php';

beforeEach(function () {
	$this->clock   = new ManualClock(1_000_000.0);
	$this->storage = new InMemoryStorage();
	$this->limiter = fn (array $config, string $key = 'client') => LimiterFactory::fromArray($config, $this->storage, $this->clock)->forKey($key);
});

it('lets a token bucket pass a burst and then one request per refill interval', function () {
	// Given a bucket of 3 tokens that gains one token every 10 seconds
	$bucket = ($this->limiter)(['name' => 'api', 'policy' => 'token_bucket', 'max' => 3, 'refill' => ['every' => '10 seconds']]);

	// When 4 requests arrive at once
	$outcomes = array_map(static fn () : bool => $bucket->attempt()->allowed(), range(1, 4));

	// Then the first 3 pass and the 4th is told to retry in 10 seconds
	expect($outcomes)->toBe([true, true, true, false])
		->and($bucket->attempt()->retryAfterSeconds($this->clock))->toBe(10);

	// And after 10 seconds exactly one more request passes
	$this->clock->advance(10.0);

	expect($bucket->attempt()->allowed())->toBeTrue()
		->and($bucket->attempt()->allowed())->toBeFalse();
});

it('lets a fixed window start over at its boundary', function () {
	// Given a limit of 2 requests per minute that has been used up
	$window = ($this->limiter)(['name' => 'jobs', 'policy' => 'fixed_window', 'max' => 2, 'window' => '1 minute']);
	$window->attempt(2);

	// When the minute ends
	$this->clock->advance(60.0);

	// Then 2 more requests pass at once
	expect($window->attempt(2)->allowed())->toBeTrue();
});

it('lets a sliding window free capacity gradually instead of all at once', function () {
	// Given a limit of 10 requests per 100 seconds that was used up at the start
	$window = ($this->limiter)(['name' => 'feed', 'policy' => 'sliding_window', 'max' => 10, 'window' => 100]);
	$window->attempt(10);

	// When the window ends, and again half way through the next one
	$this->clock->advance(100.0);
	$atBoundary = $window->attempt(0)->remaining();
	$this->clock->advance(50.0);
	$halfway = $window->attempt(0)->remaining();

	// Then nothing is free at the boundary and half is free half way through
	expect($atBoundary)->toBe(0)
		->and($halfway)->toBe(5);
});

it('refuses work when any limiter of a compound limiter refuses it', function () {
	// Given a generous per-address limit and a strict per-account limit
	$address = ($this->limiter)(['name' => 'address', 'policy' => 'sliding_window', 'max' => 100, 'window' => 600], '192.0.2.1');
	$account = ($this->limiter)(['name' => 'account', 'policy' => 'sliding_window', 'max' => 2, 'window' => 600], 'alice');
	$both    = new CompoundLimiter($address, $account);

	// When a third request arrives
	$both->attempt();
	$both->attempt();
	$third = $both->attempt();

	// Then it is refused, and orFail() turns that into an exception
	expect($third->allowed())->toBeFalse()
		->and(fn () => $third->orFail())->toThrow(LimitExceededException::class);
});

it('tells a caller who books capacity how long to wait', function () {
	// Given a limit of 1 request per 30 seconds that has just been used
	$window = ($this->limiter)(['name' => 'export', 'policy' => 'fixed_window', 'max' => 1, 'window' => 30]);
	$window->attempt();

	// When the caller books the next request and waits for it
	$booking = $window->book();
	$booking->waitUntilStart();

	// Then it waited 30 seconds and may now act
	expect($this->clock->sleeps)->toBe([30.0])
		->and($booking->waitSeconds())->toBe(0.0);
});

it('accepts everything when no limit is configured', function () {
	// Given the no_limit policy
	$open = ($this->limiter)(['name' => 'open', 'policy' => 'no_limit']);

	// When a very large request arrives
	// Then it passes
	expect($open->attempt(1_000_000)->allowed())->toBeTrue();
});
