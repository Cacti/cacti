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

namespace Cacti\Psr;

use Closure;
use Psr\EventDispatcher\ListenerProviderInterface;

/**
 * PSR-14 listener provider supporting priority-ordered event listeners.
 */
final class ListenerProvider implements ListenerProviderInterface {
	/** @var array<string, list<array{priority: int, listener: Closure}>> */
	private array $listeners = [];

	public function listen(string $eventClass, callable $listener, int $priority = 0) : self {
		$this->listeners[$eventClass][] = [
			'priority' => $priority,
			'listener' => Closure::fromCallable($listener),
		];

		usort(
			$this->listeners[$eventClass],
			static fn (array $a, array $b) : int => $b['priority'] <=> $a['priority']
		);

		return $this;
	}

	/**
	 * @return iterable<callable(object): void>
	 */
	public function getListenersForEvent(object $event) : iterable {
		$class   = $event::class;
		$parents = class_parents($event) ?: [];
		$ifaces  = class_implements($event) ?: [];
		$types   = array_unique(array_merge([$class], array_values($parents), array_values($ifaces)));

		$matched = [];

		foreach ($types as $type) {
			foreach ($this->listeners[$type] ?? [] as $entry) {
				$matched[] = $entry;
			}
		}

		usort($matched, static fn (array $a, array $b) : int => $b['priority'] <=> $a['priority']);

		foreach ($matched as $entry) {
			yield $entry['listener'];
		}
	}
}
