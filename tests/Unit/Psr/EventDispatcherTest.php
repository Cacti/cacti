<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

declare(strict_types = 1);

use Cacti\Psr\EventDispatcher;
use Cacti\Psr\ListenerProvider;
use Psr\EventDispatcher\StoppableEventInterface;

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('PSR-14 EventDispatcher and ListenerProvider respect priority and stoppable events', function () : void {
	$event = new class implements StoppableEventInterface {
		/** @var list<string> */
		public array $log    = [];
		public bool $stopped = false;

		public function isPropagationStopped() : bool {
			return $this->stopped;
		}
	};

	$provider = new ListenerProvider();
	$provider->listen($event::class, function (object $e) : void {
		$e->log[] = 'low';
	}, 1);
	$provider->listen($event::class, function (object $e) : void {
		$e->log[]   = 'high';
		$e->stopped = true;
	}, 10);

	$dispatcher = new EventDispatcher($provider);
	$dispatcher->dispatch($event);

	expect($event->log)->toBe(['high']);
});

test('listeners of equal priority run in the order they were added', function () : void {
	$event    = new ArrayObject();
	$provider = new ListenerProvider();

	foreach (['first', 'second', 'third'] as $name) {
		$provider->listen(ArrayObject::class, function (ArrayObject $e) use ($name) : void {
			$e[] = $name;
		});
	}

	$provider->listen(ArrayObject::class, function (ArrayObject $e) : void {
		$e[] = 'urgent';
	}, 5);

	(new EventDispatcher($provider))->dispatch($event);

	expect($event->getArrayCopy())->toBe(['urgent', 'first', 'second', 'third']);
});

test('listeners for a parent class or an interface receive the event', function () : void {
	$event    = new ArrayIterator();
	$provider = new ListenerProvider();

	$provider->listen(ArrayIterator::class, fn (ArrayIterator $e) => $e->offsetSet(null, 'class'));
	$provider->listen(Countable::class, fn (ArrayIterator $e) => $e->offsetSet(null, 'interface'));
	$provider->listen(RecursiveArrayIterator::class, fn (ArrayIterator $e) => $e->offsetSet(null, 'child class'));

	(new EventDispatcher($provider))->dispatch($event);

	expect($event->getArrayCopy())->toBe(['class', 'interface']);

	$child = new RecursiveArrayIterator();
	(new EventDispatcher($provider))->dispatch($child);

	expect($child->getArrayCopy())->toBe(['child class', 'class', 'interface']);
});

test('an exception from a listener reaches the caller and stops later listeners', function () : void {
	$event    = new ArrayObject();
	$provider = new ListenerProvider();

	$provider->listen(ArrayObject::class, function () : void {
		throw new RuntimeException('listener failed');
	}, 10);
	$provider->listen(ArrayObject::class, function (ArrayObject $e) : void {
		$e[] = 'after';
	});

	expect(fn () => (new EventDispatcher($provider))->dispatch($event))->toThrow(RuntimeException::class, 'listener failed')
		->and($event->getArrayCopy())->toBe([]);
});

test('legacy hooks keep the event identity, use the hook result and match parent types', function () : void {
	// The plugin hook stub is a global function, so it runs in its own process;
	// the probe also reports its coverage of lib/Psr/EventDispatcher.php.
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/Psr/LegacyEventHook.php', [], true);

	expect($verdict)->toBe([
		'identity'     => true,
		'log'          => ['legacy'],
		'replacement'  => ['same' => true, 'label' => 'from hook', 'secret' => 'from hook'],
		'foreign'      => 'kept',
		'dynamic'      => 'by hook',
		'locked'       => ['original', 'changed'],
		'parent hooks' => ['child', 'parent', 'interface'],
	]);
});
