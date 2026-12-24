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

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 3) . '/include/vendor/autoload.php';

/*
 * The hooks below stand in for plugins.  'legacy' mutates the event and
 * returns a copy, 'replace' returns a new event of the same class, 'foreign'
 * returns an unrelated object, and the others record that they ran.
 */
function api_plugin_hook_function(string $name, mixed $data) : mixed {
	switch ($name) {
		case 'legacy':
			$data->log[] = $name;

			return clone $data;
		case 'replace':
			return new ReplaceableEvent('from hook');
		case 'foreign':
			return new stdClass();
		case 'dynamic':
			$copy        = new stdClass();
			$copy->added = 'by hook';

			return $copy;
		case 'locked':
			return new LockedEvent('changed', 'changed');
		default:
			$data->log[] = $name;

			return $data;
	}
}

class ReplaceableEvent {
	private string $secret;

	public function __construct(public string $label) {
		$this->secret = $label;
	}

	public function secret() : string {
		return $this->secret;
	}
}

/** A readonly property keeps its value; a plain one takes the hook's. */
final class LockedEvent {
	public function __construct(public readonly string $fixed, public string $open) {
	}
}

interface HookedEvent {
}

class ParentEvent implements HookedEvent {
	/** @var list<string> */
	public array $log = [];
}

final class ChildEvent extends ParentEvent {
}

$event = new class implements StoppableEventInterface {
	public array $log    = [];
	public bool $stopped = false;

	public function isPropagationStopped() : bool {
		return $this->stopped;
	}
};

$provider   = new ListenerProvider();
$dispatcher = new EventDispatcher($provider, [$event::class => 'legacy']);
$same       = $dispatcher->dispatch($event) === $event;

$event->stopped = true;
$dispatcher->dispatch($event);
$event->stopped = false;
$provider->listen($event::class, static function (object $event) : void {
	$event->stopped = true;
});
$dispatcher->dispatch($event);

$replaceable = new ReplaceableEvent('original');
$returned    = (new EventDispatcher(new ListenerProvider(), [ReplaceableEvent::class => 'replace']))->dispatch($replaceable);

$foreign = new ReplaceableEvent('kept');
(new EventDispatcher(new ListenerProvider(), [ReplaceableEvent::class => 'foreign']))->dispatch($foreign);

// state the hook adds to an event that declares no such property is adopted too
$dynamic = new stdClass();
(new EventDispatcher(new ListenerProvider(), [stdClass::class => 'dynamic']))->dispatch($dynamic);

$locked = new LockedEvent('original', 'original');
(new EventDispatcher(new ListenerProvider(), [LockedEvent::class => 'locked']))->dispatch($locked);

$child = new ChildEvent();
(new EventDispatcher(new ListenerProvider(), [
	HookedEvent::class => 'interface',
	ParentEvent::class => 'parent',
	ChildEvent::class  => 'child',
]))->dispatch($child);

print json_encode([
	'identity'     => $same,
	'log'          => $event->log,
	'replacement'  => ['same' => $returned === $replaceable, 'label' => $replaceable->label, 'secret' => $replaceable->secret()],
	'foreign'      => $foreign->label,
	'dynamic'      => $dynamic->added ?? null,
	'locked'       => [$locked->fixed, $locked->open],
	'parent hooks' => $child->log,
], JSON_THROW_ON_ERROR);
