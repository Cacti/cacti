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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 4) . '/lib/api_queue.php';

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('cacti_queue_config_reader', 'cacti_queue_hook_provider', 'cacti_queue_log_writer');
});

beforeEach(function () {
	$this->saved_queue = [];

	foreach (array_keys($GLOBALS) as $key) {
		if (str_starts_with($key, 'cacti_queue_')) {
			$this->saved_queue[$key] = $GLOBALS[$key];
			unset($GLOBALS[$key]);
		}
	}

	$GLOBALS['cacti_queue_config_reader'] = static fn ($name) => $name === 'queue_default_transport' ? 'memory' : '';
	$GLOBALS['cacti_queue_hook_provider'] = static fn ($hook, $value) => $value;
	$this->transport                      = new class implements CactiQueueTransportInterface {
		public array $sent = [];

		public function send(CactiQueueEnvelope $envelope) : CactiQueueEnvelope {
			$this->sent[] = $envelope;

			return $envelope;
		}

		public function get() : iterable {
			return [];
		}

		public function ack(CactiQueueEnvelope $envelope) : void {
		}

		public function reject(CactiQueueEnvelope $envelope) : void {
		}
	};
	api_queue_register_transport('memory', fn () => $this->transport);
});

afterEach(function () {
	foreach (array_keys($GLOBALS) as $key) {
		if (str_starts_with($key, 'cacti_queue_')) {
			unset($GLOBALS[$key]);
		}
	}

	foreach ($this->saved_queue as $key => $value) {
		$GLOBALS[$key] = $value;
	}
});

it('resolves the most specific registered route and respects producer overrides', function () {
	$bus   = api_queue_bus();
	$queue = static fn ($topic, $options = []) => api_queue_stamp(api_queue_publish($topic, [], $options))->queue();
	expect($queue('job.run.daily'))->toBe('job');
	$bus->route('*', 'fallback');
	$bus->route('job.run.*', 'daily');
	$bus->route('job.*', 'general');
	expect($queue('job.run.daily.more'))->toBe('daily')
		->and($queue('job.runner'))->toBe('general')
		->and($queue('jobs.run'))->toBe('fallback')
		->and($queue('job'))->toBe('fallback');
	$bus->route(CactiQueueMessage::class, 'messages');
	$bus->route('job.run', 'specific');
	expect($queue('job.run.daily'))->toBe('messages')
		->and($queue('job.run'))->toBe('specific')
		->and($queue('job.run', ['queue' => 'manual']))->toBe('manual');
});

it('rejects invalid routing and event registrations', function () {
	$bus = api_queue_bus();
	expect(fn () => $bus->route('a.*.b', 'ok'))->toThrow(InvalidArgumentException::class, "Invalid queue topic 'a.*.b'.")
		->and(fn () => $bus->route('bad name.*', 'ok'))->toThrow(InvalidArgumentException::class, "Invalid queue topic 'bad name'.")
		->and(fn () => $bus->route('ok', 'bad name'))->toThrow(InvalidArgumentException::class, "Invalid queue queue 'bad name'.")
		->and(fn () => $bus->on('unknown', 'strlen'))->toThrow(InvalidArgumentException::class, 'Unknown queue event: unknown');
});

it('wraps producers and workers in registration order and keeps handler results local', function () {
	$trace = [];
	$bus   = api_queue_bus();

	foreach (['sending', 'sent', 'received', 'handled', 'failed'] as $event) {
		$bus->on($event, static function ($envelope, $error) use (&$trace, $event) {
			$trace[] = [$event, $envelope, $error];
		});
	}

	foreach (['outer', 'inner'] as $name) {
		$bus->useMiddleware(static function ($envelope, $next, $phase) use (&$trace, $name) {
			$trace[] = "$phase $name";
			$result  = $next($envelope);
			$trace[] = "end $name";

			return $result;
		});
	}

	api_queue_register_handler('run', static fn ($message) => $message->payload()['id']);
	$sent = api_queue_publish('run', ['id' => 42]);
	api_queue_dispatch($sent);
	$handled = $trace[11][1];
	expect($trace)->toBe([
		['sending', $sent, null], 'sending outer', 'sending inner', 'end inner', 'end outer', ['sent', $sent, null],
		['received', $sent, null], 'received outer', 'received inner', 'end inner', 'end outer', ['handled', $handled, null],
	])->and($this->transport->sent)->toBe([$sent])
		->and($handled->last(CactiQueueHandledStamp::class)->result)->toBe(42)
		->and((new CactiQueueSerializer())->encode($handled))->toBe((new CactiQueueSerializer())->encode($sent));
});

it('reports the original error even if an observer fails', function () {
	$log                               = $events = [];
	$GLOBALS['cacti_queue_log_writer'] = static function ($line) use (&$log) {
		$log[] = $line;
	};
	$bus = api_queue_bus();
	$bus->on('failed', static fn () => throw new RuntimeException('observer'));

	foreach (['failed', 'handled'] as $event) {
		$bus->on($event, static function ($envelope, $error) use (&$events, $event) {
			$events[] = [$event, $envelope, $error];
		});
	}
	$error = new RuntimeException('handler');
	api_queue_register_handler('run', static fn () => throw $error);
	$input = new CactiQueueEnvelope(new CactiQueueMessage('run', []));
	expect(fn () => $bus->handle($input))->toThrow($error)
		->and($events)->toBe([['failed', $input, $error]])
		->and($log)->toBe(['Queue failed listener failed: observer']);
});

it('restores the active envelope after a nested synchronous dispatch', function () {
	$message = new CactiQueueMessage('run', []);
	$id      = spl_object_id($message);
	$outer   = new CactiQueueEnvelope($message);
	api_queue_register_handler('run', static function ($message) use ($outer, $id) {
		if ($GLOBALS['cacti_queue_active_envelopes'][$id] !== $outer) {
			return 1;
		}

		$inner = api_queue_bus()->dispatchSync($message);
		expect($GLOBALS['cacti_queue_active_envelopes'][$id])->toBe($outer);

		return 1 + $inner->last(CactiQueueHandledStamp::class)->result;
	});
	expect(api_queue_bus()->handle($outer)->last(CactiQueueHandledStamp::class)->result)->toBe(2)
		->and(isset($GLOBALS['cacti_queue_active_envelopes'][$id]))->toBeFalse()
		->and($this->transport->sent)->toBe([]);
});

it('prevents middleware from replacing producer limits or sending twice', function () {
	$bus     = new CactiQueueMessageBus();
	$message = new CactiQueueMessage('run', []);
	$bus->useMiddleware(static fn ($envelope, $next) => $next(new CactiQueueEnvelope($envelope->getMessage())));
	expect(fn () => $bus->dispatch($message))->toThrow(LogicException::class, 'Queue middleware cannot replace the delivery policy.')
		->and($this->transport->sent)->toBe([]);
	$bus = new CactiQueueMessageBus();
	$bus->useMiddleware(static function ($envelope, $next) {
		$next($envelope);

		return $next($envelope);
	});
	expect(fn () => $bus->dispatch($message))->toThrow(LogicException::class, 'Queue middleware attempted the same delivery twice.')
		->and($this->transport->sent)->toHaveCount(1);
});

it('keeps a completed send successful when the observer and logger both fail', function () {
	$GLOBALS['cacti_queue_log_writer'] = static fn () => throw new RuntimeException('log failed');
	api_queue_bus()->on('sent', static fn () => throw new RuntimeException('observer failed'));
	$sent = api_queue_publish('run', []);
	expect($this->transport->sent)->toBe([$sent]);
});

it('enforces the payload limit after middleware transforms a message', function () {
	api_queue_bus()->useMiddleware(static function ($envelope, $next) {
		$message = new CactiQueueMessage('run', ['body' => str_repeat('a', 4096)]);

		return $next(new CactiQueueEnvelope($message, [api_queue_stamp($envelope)]));
	});
	expect(fn () => api_queue_publish('run', [], ['max_payload_bytes' => 1024]))->toThrow(LengthException::class)
		->and($this->transport->sent)->toBe([]);
});

it('skips success events when middleware consumes the envelope', function () {
	$events = [];
	$bus    = api_queue_bus();

	foreach (['sent', 'handled'] as $event) {
		$bus->on($event, static function () use (&$events, $event) {
			$events[] = $event;
		});
	}
	$bus->useMiddleware(static fn ($envelope) => $envelope);
	$input = api_queue_publish('run', []);
	expect($bus->handle($input))->toBe($input)
		->and($events)->toBe([])
		->and($this->transport->sent)->toBe([]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
