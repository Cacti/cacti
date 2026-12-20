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

require dirname(__DIR__, 3) . '/include/vendor/autoload.php';

function api_plugin_hook_function(string $name, object $event) : object {
	$event->log[] = $name;

	return clone $event;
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

print json_encode([$same, $event->log], JSON_THROW_ON_ERROR);
