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

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;

/**
 * PSR-14 EventDispatcher with optional bridging to legacy Cacti plugin hooks.
 */
final class EventDispatcher implements EventDispatcherInterface {
	private ListenerProviderInterface $provider;

	/** @var array<string, string> */
	private array $legacyHooks;

	/**
	 * @param array<string, string> $legacyHooks Map of event FQCN => Cacti plugin hook name.
	 */
	public function __construct(ListenerProviderInterface $provider, array $legacyHooks = []) {
		$this->provider    = $provider;
		$this->legacyHooks = $legacyHooks;
	}

	public function dispatch(object $event) : object {
		foreach ($this->provider->getListenersForEvent($event) as $listener) {
			if ($event instanceof StoppableEventInterface && $event->isPropagationStopped()) {
				return $event;
			}

			$listener($event);
		}

		if ($event instanceof StoppableEventInterface && $event->isPropagationStopped()) {
			return $event;
		}

		$hook = $this->legacyHooks[$event::class] ?? null;

		if ($hook !== null && function_exists('api_plugin_hook_function')) {
			// PSR-14 permits mutation, but dispatch must return the original event.
			api_plugin_hook_function($hook, $event);
		}

		return $event;
	}
}
