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

test('legacy hooks preserve event identity and respect stopped propagation', function () : void {
	// Keep the plugin hook stub out of the shared test process.
	$fixture = dirname(__DIR__, 2) . '/fixtures/Psr/LegacyEventHook.php';
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture), $output, $status);

	expect($status)->toBe(0)
		->and(json_decode(implode('', $output), true, 512, JSON_THROW_ON_ERROR))->toBe([true, ['legacy']]);
});
