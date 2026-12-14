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

// Run with php -n before Composer installs the application dependencies.
require dirname(__DIR__, 3) . '/lib/api_queue.php';

$GLOBALS['cacti_queue_config_reader'] = static fn (string $name) => '';
$GLOBALS['cacti_queue_hook_provider'] = static fn (string $hook, mixed $value) => $value;
$GLOBALS['cacti_queue_log_writer']    = static function (string $message) : void {
	if ($message !== 'Queue message failed: Try again') {
		throw new RuntimeException($message);
	}
};

// Keep one delivery in memory and advance to its next attempt without sleeping.
$transport = new class implements CactiQueueTransportInterface {
	public ?CactiQueueEnvelope $pending = null;
	public ?CactiQueueEnvelope $acked   = null;
	public ?int $delay                  = null;

	public function send(CactiQueueEnvelope $envelope) : CactiQueueEnvelope {
		$this->pending = $envelope->with(new CactiQueueMessageIdStamp(api_queue_message_id()));

		return $this->pending;
	}

	public function get() : iterable {
		if ($this->pending !== null) {
			$delivery      = $this->pending;
			$this->pending = null;

			yield $delivery;
		}
	}

	public function reject(CactiQueueEnvelope $envelope) : void {
		$failure = $envelope->last(CactiQueueFailureStamp::class);

		if (!$failure instanceof CactiQueueFailureStamp || !$failure->retryable || $failure->reason() !== 'Try again') {
			throw new RuntimeException('Expected a recoverable handler failure.');
		}

		$this->delay   = (new CactiQueueRetryStrategy())->delay(1, $failure->retry_delay);
		$this->pending = $envelope->withoutAll(CactiQueueFailureStamp::class);
	}

	public function ack(CactiQueueEnvelope $envelope) : void {
		$this->acked = $envelope;
	}
};

api_queue_register_transport('memory', static fn () => $transport);
api_queue_route('reports', 'memory');
$bus = api_queue_bus();
$bus->route('reports.*', 'reports');

$trace = [];

foreach (['sending', 'sent', 'received', 'failed', 'handled'] as $event) {
	$bus->on($event, static function (CactiQueueEnvelope $envelope, ?Throwable $error) use (&$trace, $event) : void {
		$trace[] = match ($event) {
			'failed'  => $error::class,
			'handled' => $envelope->last(CactiQueueHandledStamp::class)->result,
			default   => $event,
		};
	});
}

$bus->useMiddleware(static function (CactiQueueEnvelope $envelope, callable $next, string $phase) use (&$trace) : CactiQueueEnvelope {
	$trace[] = 'middleware ' . $phase;

	return $next($envelope);
});

api_queue_register_handler('reports.daily', static function (CactiQueueMessage $message) : string {
	static $attempt = 0;

	if (++$attempt === 1) {
		throw new CactiQueueRecoverableException('Try again', 7);
	}

	return $message->payload()['report'];
});

$sent   = api_queue_publish('reports.daily', ['report' => 'Daily totals']);
$id     = api_queue_message_id_from_envelope($sent);
$worker = new CactiQueueWorker($transport);
$worker->run(once: true);

if (!$worker->failed() || $transport->delay !== 7 || $transport->acked !== null) {
	throw new RuntimeException('The first attempt must request a seven-second retry without acknowledgement.');
}

$worker = new CactiQueueWorker($transport);
$worker->run(once: true);

if ($worker->failed() || $transport->pending !== null || $transport->acked === null || api_queue_message_id_from_envelope($transport->acked) !== $id) {
	throw new RuntimeException('The retry must acknowledge the original message.');
}

if ($trace !== [
	'sending', 'middleware sending', 'sent',
	'received', 'middleware received', CactiQueueRecoverableException::class,
	'received', 'middleware received', 'Daily totals',
]) {
	throw new RuntimeException('Unexpected bus sequence: ' . json_encode($trace));
}

print "Native queue bus delivery and retry passed.\n";
