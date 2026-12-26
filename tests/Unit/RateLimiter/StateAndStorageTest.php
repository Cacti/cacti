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

use Cacti\RateLimiter\BucketState;
use Cacti\RateLimiter\InMemoryStorage;
use Cacti\RateLimiter\Refill;
use Cacti\RateLimiter\StateCodec;
use Cacti\RateLimiter\WindowState;

mutates(WindowState::class, BucketState::class, StateCodec::class, InMemoryStorage::class);

describe('WindowState', function () {
	it('starts empty and records hits per window offset', function () {
		$state = WindowState::fresh('k', 60, 100.0)->withHits(0, 2)->withHits(0, 1)->withHits(2, 4);

		expect($state->key())->toBe('k')
			->and($state->intervalSeconds)->toBe(60)
			->and($state->start)->toBe(100.0)
			->and($state->count(0))->toBe(3)
			->and($state->count(1))->toBe(0)
			->and($state->count(2))->toBe(4)
			->and($state->windowStart(2))->toBe(220.0)
			->and(WindowState::fresh('k', 60, 0.0)->withHits(2, 1)->withHits(0, 1)->counts)->toBe([0 => 1, 2 => 1]);
	});

	it('takes hits off a window and drops a window left empty', function () {
		$state = WindowState::fresh('k', 60, 100.0)->withHits(0, 2)->withHits(1, 3);

		expect($state->withoutHits(0, 2)->counts)->toBe([1 => 3])
			->and($state->withoutHits(0, 1)->counts)->toBe([0 => 1, 1 => 3])
			->and($state->withoutHits(1, 5)->counts)->toBe([0 => 2]);
	});

	it('stays put while the current window is open', function () {
		$state = WindowState::fresh('k', 60, 100.0)->withHits(0, 2);

		expect($state->advance(159.99))->toBe($state);
	});

	it('moves whole windows forward and keeps only the previous and later windows', function () {
		$state = WindowState::fresh('k', 60, 100.0)->withHits(0, 2)->withHits(1, 3)->withHits(3, 1);

		$next = $state->advance(160.0);

		expect($next->start)->toBe(160.0)
			->and($next->counts)->toBe([-1 => 2, 0 => 3, 2 => 1]);

		$later = $state->advance(250.0);

		expect($later->start)->toBe(220.0)
			->and($later->counts)->toBe([-1 => 3, 1 => 1]);

		expect($state->advance(10_000.0)->counts)->toBe([]);
	});

	it('expires one window after its last recorded window', function () {
		expect(WindowState::fresh('k', 60, 100.0)->expiresAt())->toBe(160.0)
			->and(WindowState::fresh('k', 60, 100.0)->withHits(0, 1)->expiresAt())->toBe(220.0)
			->and(WindowState::fresh('k', 60, 100.0)->withHits(3, 1)->expiresAt())->toBe(400.0)
			->and((new WindowState('k', 60, 100.0, [-1 => 4]))->expiresAt())->toBe(160.0);
	});

	it('round-trips through an array', function () {
		$state = WindowState::fresh('k', 60, 100.5)->withHits(0, 2)->withHits(1, 1);

		expect(WindowState::fromArray('k', $state->toArray()))->toEqual($state)
			->and($state->toArray())->toBe(['interval' => 60, 'start' => 100.5, 'counts' => [0 => 2, 1 => 1]]);
	});

	it('refuses arrays that do not describe a window', function (array $data) {
		expect(WindowState::fromArray('k', $data))->toBeNull();
	})->with([
		'empty'            => [[]],
		'text interval'    => [['interval' => '60', 'start' => 1.0, 'counts' => []]],
		'zero interval'    => [['interval' => 0, 'start' => 1.0, 'counts' => []]],
		'text start'       => [['interval' => 60, 'start' => 'x', 'counts' => []]],
		'counts not array' => [['interval' => 60, 'start' => 1.0, 'counts' => 3]],
		'text count'       => [['interval' => 60, 'start' => 1.0, 'counts' => [0 => '3']]],
		'negative count'   => [['interval' => 60, 'start' => 1.0, 'counts' => [0 => -3]]],
		'zero count'       => [['interval' => 60, 'start' => 1.0, 'counts' => [0 => 0]]],
		'text offset'      => [['interval' => 60, 'start' => 1.0, 'counts' => ['a' => 3]]],
	]);

	it('accepts an integer start, the smallest interval and count, and sorts the windows', function () {
		expect(WindowState::fromArray('k', ['interval' => 60, 'start' => 100, 'counts' => []])?->start)->toBe(100.0)
			->and(WindowState::fromArray('k', ['interval' => 1, 'start' => 1.0, 'counts' => [2 => 1, -1 => 1]])?->counts)->toBe([-1 => 1, 2 => 1]);
	});
});

describe('BucketState', function () {
	it('starts full and gains the refill tokens for each completed period, never above its capacity', function () {
		$state = BucketState::fresh('b', 5, new Refill(10, 2), 100.0)->withTokens(0);

		expect($state->key())->toBe('b')
			->and($state->tokens)->toBe(0)
			->and($state->topUp(109.0))->toBe($state)
			->and($state->topUp(125.0)->tokens)->toBe(4)
			->and($state->topUp(125.0)->refilledAt)->toBe(120.0)
			->and($state->topUp(1_000.0)->tokens)->toBe(5)
			->and(BucketState::fresh('b', 5, new Refill(10, 2), 100.0)->tokens)->toBe(5);
	});

	it('expires once it would be full again', function () {
		$rate = new Refill(10, 2);

		expect(BucketState::fresh('b', 5, $rate, 100.0)->expiresAt())->toBe(100.0)
			->and(BucketState::fresh('b', 5, $rate, 100.0)->withTokens(0)->expiresAt())->toBe(130.0)
			->and(BucketState::fresh('b', 5, $rate, 100.0)->withTokens(-4)->expiresAt())->toBe(150.0);
	});

	it('round-trips through an array', function () {
		$state = BucketState::fresh('b', 5, new Refill(10, 2), 100.25)->withTokens(-1);

		expect($state->toArray())->toBe(['capacity' => 5, 'every' => 10, 'add' => 2, 'tokens' => -1, 'refilled_at' => 100.25])
			->and(BucketState::fromArray('b', $state->toArray()))->toEqual($state)
			->and(BucketState::fromArray('b', ['capacity' => 5, 'every' => 10, 'add' => 2, 'tokens' => 1, 'refilled_at' => 100])?->refilledAt)->toBe(100.0);
	});

	it('accepts the smallest bucket and a full bucket', function () {
		expect(BucketState::fromArray('b', ['capacity' => 1, 'every' => 1, 'add' => 1, 'tokens' => 1, 'refilled_at' => 1.0]))
			->toEqual(BucketState::fresh('b', 1, new Refill(1, 1), 1.0));
	});

	it('refuses arrays that do not describe a bucket', function (array $data) {
		expect(BucketState::fromArray('b', $data))->toBeNull();
	})->with([
		'empty'                    => [[]],
		'zero capacity, no tokens' => [['capacity' => 0, 'every' => 10, 'add' => 2, 'tokens' => 0, 'refilled_at' => 1.0]],
		'zero capacity'            => [['capacity' => 0, 'every' => 10, 'add' => 2, 'tokens' => 1, 'refilled_at' => 1.0]],
		'text capacity'            => [['capacity' => '5', 'every' => 10, 'add' => 2, 'tokens' => 1, 'refilled_at' => 1.0]],
		'text period'              => [['capacity' => 5, 'every' => '10', 'add' => 2, 'tokens' => 1, 'refilled_at' => 1.0]],
		'zero period'              => [['capacity' => 5, 'every' => 0, 'add' => 2, 'tokens' => 1, 'refilled_at' => 1.0]],
		'text add'                 => [['capacity' => 5, 'every' => 10, 'add' => '2', 'tokens' => 1, 'refilled_at' => 1.0]],
		'zero add'                 => [['capacity' => 5, 'every' => 10, 'add' => 0, 'tokens' => 1, 'refilled_at' => 1.0]],
		'text tokens'              => [['capacity' => 5, 'every' => 10, 'add' => 2, 'tokens' => '1', 'refilled_at' => 1.0]],
		'over capacity'            => [['capacity' => 5, 'every' => 10, 'add' => 2, 'tokens' => 6, 'refilled_at' => 1.0]],
		'negative period'          => [['capacity' => 5, 'every' => -10, 'add' => 2, 'tokens' => 1, 'refilled_at' => 1.0]],
		'text refill time'         => [['capacity' => 5, 'every' => 10, 'add' => 2, 'tokens' => 1, 'refilled_at' => 'x']],
	]);
});

describe('StateCodec', function () {
	it('encodes and decodes each kind of state', function () {
		$window = WindowState::fresh('w', 60, 100.0)->withHits(-1, 1)->withHits(0, 2);
		$bucket = BucketState::fresh('b', 5, new Refill(10, 2), 100.0)->withTokens(3);

		expect(StateCodec::encode($window))->toBe('{"type":"window","interval":60,"start":100.0,"counts":{"-1":1,"0":2}}')
			->and(StateCodec::decode('w', StateCodec::encode($window)))->toEqual($window)
			->and(StateCodec::encode($bucket))->toBe('{"type":"bucket","capacity":5,"every":10,"add":2,"tokens":3,"refilled_at":100.0}')
			->and(StateCodec::decode('b', StateCodec::encode($bucket)))->toEqual($bucket);
	});

	it('treats anything it cannot read as no state', function (string $payload) {
		expect(StateCodec::decode('k', $payload))->toBeNull();
	})->with([
		'empty'          => [''],
		'not json'       => ['{'],
		'scalar'         => ['5'],
		'list'           => ['[1,2]'],
		'no type'        => ['{"interval":60}'],
		'unknown type'   => ['{"type":"leaky"}'],
		'numeric type'   => ['{"type":1}'],
		'bad window'     => ['{"type":"window","interval":0,"start":1,"counts":{}}'],
		'bad bucket'     => ['{"type":"bucket"}'],
		'deep'           => [str_repeat('[', 40) . str_repeat(']', 40)],
	]);
});

describe('InMemoryStorage', function () {
	it('saves, fetches and deletes state by key', function () {
		$storage = new InMemoryStorage();
		$state   = WindowState::fresh('k', 60, 100.0);

		expect($storage->fetch('k'))->toBeNull();

		$storage->save($state);

		expect($storage->fetch('k'))->toBe($state);

		$storage->delete('k');
		$storage->delete('missing');

		expect($storage->fetch('k'))->toBeNull();
	});

	it('runs a locked operation and returns its result', function () {
		$storage = new InMemoryStorage();

		expect($storage->withLock('k', static fn () : string => 'done'))->toBe('done');
	});

	it('purges state that expired at or before the given time', function () {
		$storage = new InMemoryStorage();
		$storage->save(WindowState::fresh('a', 60, 0.0));
		$storage->save(WindowState::fresh('b', 60, 40.0));
		$storage->save(WindowState::fresh('c', 60, 41.0));

		expect($storage->purgeExpired(100.0))->toBe(2)
			->and($storage->fetch('a'))->toBeNull()
			->and($storage->fetch('b'))->toBeNull()
			->and($storage->fetch('c'))->not->toBeNull()
			->and($storage->purgeExpired(100.0))->toBe(0);
	});
});

it('refuses a lock wait below the one second that InnoDB accepts', function (int $seconds) {
	expect(fn () => new \Cacti\RateLimiter\DatabaseStorage((new ReflectionClass(PDO::class))->newInstanceWithoutConstructor(), 'secret', $seconds))
		->toThrow(\Cacti\RateLimiter\Exception\InvalidConfigurationException::class);
})->with([0, -1]);

it('accepts a lock wait of the one second that InnoDB accepts', function () {
	$connection = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();

	expect(new \Cacti\RateLimiter\DatabaseStorage($connection, 'secret', 1))->toBeInstanceOf(\Cacti\RateLimiter\DatabaseStorage::class);
});
