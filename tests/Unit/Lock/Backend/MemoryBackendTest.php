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

use Cacti\Lock\Backend\MemoryBackend;
use Cacti\Lock\Key;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use Cacti\Tests\Helpers\Lock\ManualClock;

require_once dirname(__DIR__, 3) . '/Helpers/Lock/Autoload.php';

mutates(MemoryBackend::class);

test('the memory backend shares and expires but cannot wait', function () {
	$capabilities = (new MemoryBackend())->capabilities();

	expect([$capabilities->shared, $capabilities->blocking, $capabilities->expiring])->toBe([true, false, true]);
});

test('one exclusive holder per name, and the holder may claim again', function () {
	$clock   = new ManualClock();
	$backend = new MemoryBackend($clock);
	$a       = Key::named('r');
	$b       = Key::named('r');
	$c       = Key::named('other');

	expect($backend->claim($a, Mode::Exclusive, Wait::no(), 30.0)?->expiresAt)->toBe(5030.0)
		->and($backend->claim($a, Mode::Exclusive, Wait::no(), 40.0)?->expiresAt)->toBe(5040.0)
		->and($backend->claim($b, Mode::Exclusive, Wait::no(), 30.0))->toBeNull()
		->and($backend->claim($b, Mode::Shared, Wait::no(), 30.0))->toBeNull()
		->and($backend->claim($c, Mode::Exclusive, Wait::no(), null)?->expiresAt)->toBeNull()
		->and($backend->holds($a))->toBeTrue()
		->and($backend->holds($b))->toBeFalse()
		->and($backend->release($b))->toBeFalse()
		->and($backend->release($a))->toBeTrue()
		->and($backend->holds($a))->toBeFalse()
		->and($backend->claim($b, Mode::Exclusive, Wait::no(), 30.0))->not->toBeNull();
});

test('shared holders keep an exclusive claim out until the last one leaves', function () {
	$backend = new MemoryBackend(new ManualClock());
	$r1      = Key::named('r');
	$r2      = Key::named('r');
	$w       = Key::named('r');

	expect($backend->claim($r1, Mode::Shared, Wait::no(), null))->not->toBeNull()
		->and($backend->claim($r2, Mode::Shared, Wait::no(), null))->not->toBeNull()
		->and($backend->claim($w, Mode::Exclusive, Wait::no(), null))->toBeNull();

	$backend->release($r1);
	expect($backend->claim($w, Mode::Exclusive, Wait::no(), null))->toBeNull();

	$backend->release($r2);
	expect($backend->claim($w, Mode::Exclusive, Wait::no(), null))->not->toBeNull()
		->and($backend->claim($r1, Mode::Shared, Wait::no(), null))->toBeNull();
});

test('a sole shared holder can turn exclusive and back', function () {
	$backend = new MemoryBackend(new ManualClock());
	$a       = Key::named('r');
	$b       = Key::named('r');

	$backend->claim($a, Mode::Shared, Wait::no(), null);

	expect($backend->claim($a, Mode::Exclusive, Wait::no(), null))->not->toBeNull()
		->and($backend->claim($b, Mode::Shared, Wait::no(), null))->toBeNull()
		->and($backend->claim($a, Mode::Shared, Wait::no(), null))->not->toBeNull()
		->and($backend->claim($b, Mode::Shared, Wait::no(), null))->not->toBeNull()
		->and($backend->claim($a, Mode::Exclusive, Wait::no(), null))->toBeNull()
		->and($backend->holds($a))->toBeTrue();
});

test('a lapsed holder no longer counts', function () {
	$clock   = new ManualClock();
	$backend = new MemoryBackend($clock);
	$a       = Key::named('r');
	$b       = Key::named('r');

	$backend->claim($a, Mode::Shared, Wait::no(), 5.0);
	$clock->advance(4.99);
	expect($backend->claim($b, Mode::Exclusive, Wait::no(), null))->toBeNull();

	$clock->advance(0.01);
	expect($backend->claim($b, Mode::Exclusive, Wait::no(), null))->not->toBeNull()
		->and($backend->holds($a))->toBeFalse();
});

test('renew extends only a live claim of the same key', function () {
	$clock   = new ManualClock();
	$backend = new MemoryBackend($clock);
	$a       = Key::named('r');
	$b       = Key::named('r');

	expect($backend->renew($a, 5.0))->toBeNull();

	$backend->claim($a, Mode::Shared, Wait::no(), 5.0);
	$clock->advance(4.0);

	expect($backend->renew($a, 10.0)?->expiresAt)->toBe(5014.0)
		->and($backend->renew($b, 10.0))->toBeNull();

	$clock->advance(10.0);

	expect($backend->renew($a, 10.0))->toBeNull();
});

test('the memory backend uses the system clock by default', function () {
	$backend = new MemoryBackend();
	$key     = Key::named('r');

	expect($backend->claim($key, Mode::Exclusive, Wait::no(), 60.0)?->expiresAt)->toBeGreaterThan(microtime(true) + 59.0);

	$backend->release($key);
});
