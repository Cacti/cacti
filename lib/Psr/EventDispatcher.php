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
use ReflectionClass;

/**
 * PSR-14 EventDispatcher with optional bridging to legacy Cacti plugin hooks.
 *
 * Nothing in core dispatches through it yet; it is the foundation that core
 * events will be built on.
 */
final class EventDispatcher implements EventDispatcherInterface {
	private ListenerProviderInterface $provider;

	/** @var array<string, string> */
	private array $legacyHooks;

	/**
	 * A hook mapped to a parent class or an interface runs for every event of
	 * that type, as a listener would.  When several match, the hook for the
	 * event's own class runs first, then its parents, then its interfaces.
	 *
	 * @param array<string, string> $legacyHooks Map of event FQCN => Cacti plugin hook name.
	 */
	public function __construct(ListenerProviderInterface $provider, array $legacyHooks = []) {
		$this->provider    = $provider;
		$this->legacyHooks = $legacyHooks;
	}

	public function dispatch(object $event) : object {
		foreach ($this->provider->getListenersForEvent($event) as $listener) {
			if (self::stopped($event)) {
				return $event;
			}

			$listener($event);
		}

		if ($this->legacyHooks === [] || !function_exists('api_plugin_hook_function')) {
			return $event;
		}

		$types = array_merge([$event::class], array_values(class_parents($event) ?: []), array_values(class_implements($event) ?: []));
		$hooks = array_unique(array_filter(array_map(fn (string $type) : ?string => $this->legacyHooks[$type] ?? null, $types)));

		foreach ($hooks as $hook) {
			if (self::stopped($event)) {
				return $event;
			}

			$result = api_plugin_hook_function($hook, $event);

			/* Cacti hooks return the data they were given, changed.  A hook
			   that returns a new event of the same class has its state copied
			   onto this one, because PSR-14 requires dispatch to return the
			   object it was passed. */
			if (is_object($result) && $result !== $event && $result::class === $event::class) {
				self::adoptState($event, $result);
			}
		}

		return $event;
	}

	private static function stopped(object $event) : bool {
		return $event instanceof StoppableEventInterface && $event->isPropagationStopped();
	}

	/**
	 * Copy every non-static property of $source onto $target, private and
	 * inherited ones included.  Readonly properties keep their value.
	 */
	private static function adoptState(object $target, object $source) : void {
		for ($class = new ReflectionClass($source::class); $class !== false; $class = $class->getParentClass()) {
			foreach ($class->getProperties() as $property) {
				if ($property->isStatic() || $property->isReadOnly() || $property->getDeclaringClass()->getName() !== $class->getName()) {
					continue;
				}

				if ($property->isInitialized($source)) {
					$property->setValue($target, $property->getValue($source));
				}
			}
		}

		// properties added at run time, such as on stdClass-style events
		foreach (get_object_vars($source) as $name => $value) {
			if (!property_exists($source::class, $name)) {
				$target->{$name} = $value;
			}
		}
	}
}
