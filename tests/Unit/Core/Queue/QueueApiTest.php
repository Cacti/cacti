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

/**
 * In-memory transport that records what the queue API sends and settles.
 */
class CactiTestQueueTransport implements CactiQueueTransportInterface {
	/** @var CactiQueueEnvelope[] */
	public array $sent         = [];
	public array $received     = [];
	public array $acknowledged = [];
	public array $rejected     = [];

	/**
	 * Record the envelope and stamp it with a new message id.
	 *
	 * @param CactiQueueEnvelope $envelope
	 *
	 * @return CactiQueueEnvelope
	 */
	public function send(CactiQueueEnvelope $envelope) : CactiQueueEnvelope {
		$this->sent[] = $envelope;

		return $envelope->with(new CactiQueueMessageIdStamp(api_queue_message_id()));
	}

	/**
	 * Hand out the queued deliveries once.
	 *
	 * @return iterable<CactiQueueEnvelope>
	 */
	public function get() : iterable {
		$received       = $this->received;
		$this->received = [];

		return $received;
	}

	/**
	 * Record an acknowledged delivery.
	 *
	 * @param CactiQueueEnvelope $envelope
	 *
	 * @return void
	 */
	public function ack(CactiQueueEnvelope $envelope) : void {
		$this->acknowledged[] = $envelope;
	}

	/**
	 * Record a rejected delivery.
	 *
	 * @param CactiQueueEnvelope $envelope
	 *
	 * @return void
	 */
	public function reject(CactiQueueEnvelope $envelope) : void {
		$this->rejected[] = $envelope;
	}
}

/**
 * Test transport that also records lease renewals.
 */
final class CactiTestLeaseQueueTransport extends CactiTestQueueTransport implements CactiQueueLeaseAwareTransportInterface {
	public array $touched = [];

	/**
	 * Record a lease renewal.
	 *
	 * @param CactiQueueEnvelope $envelope
	 * @param int                $lease_seconds
	 *
	 * @return void
	 */
	public function touch(CactiQueueEnvelope $envelope, int $lease_seconds) : void {
		$this->touched[] = [$envelope, $lease_seconds];
	}
}

/**
 * Receiver that can reap, counts polls and can fail with a transient error.
 */
final class CactiTestReapingReceiver implements CactiQueueReceiverInterface, CactiQueueLeaseReaperInterface {
	public int $polls = 0;

	public int $reaps = 0;

	public int $failures = 0;

	/** @var list<bool> Whether each poll fails, overriding $failures when set */
	public array $pattern = [];

	public array $limits = [];

	public array $result = ['released' => 0, 'dead' => 0];

	public ?Closure $onPoll = null;

	/**
	 * Count the poll and fail while failures remain.
	 *
	 * @return iterable<CactiQueueEnvelope>
	 */
	public function get() : iterable {
		$this->polls++;

		if ($this->onPoll !== null) {
			($this->onPoll)($this->polls);
		}

		$fail = $this->pattern !== [] ? ($this->pattern[$this->polls - 1] ?? false) : $this->polls <= $this->failures;

		if ($fail) {
			throw new CactiQueueTransientException('database busy');
		}

		return [];
	}

	/**
	 * @param CactiQueueEnvelope $envelope
	 *
	 * @return void
	 */
	public function ack(CactiQueueEnvelope $envelope) : void {
	}

	/**
	 * @param CactiQueueEnvelope $envelope
	 *
	 * @return void
	 */
	public function reject(CactiQueueEnvelope $envelope) : void {
	}

	/**
	 * Count the reap.
	 *
	 * @param int $limit
	 *
	 * @return array{released: int, dead: int}
	 */
	public function reapExpired(int $limit = 1000) : array {
		$this->reaps++;
		$this->limits[] = $limit;

		return $this->result;
	}
}

/**
 * A class with no handler method, for handler registration tests.
 */
final class InvalidCactiQueueHandlerTarget {
}

/**
 * A message class the serializer may rebuild from its payload.
 */
final class RegisteredCactiQueueMessage implements CactiQueueMessageInterface {
	/**
	 * @param array $payload
	 */
	public function __construct(private array $payload) {
	}

	/**
	 * @return string
	 */
	public function queueTopic() : string {
		return 'registered.message';
	}

	/**
	 * @return array
	 */
	public function toQueuePayload() : array {
		return $this->payload;
	}

	/**
	 * Rebuild the message from its payload.
	 *
	 * @param array $payload
	 *
	 * @return static
	 */
	public static function fromQueuePayload(array $payload) : static {
		return new static($payload);
	}
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('cacti_queue_clock', 'cacti_queue_config_reader', 'cacti_queue_hook_provider', 'cacti_queue_log_writer', 'cacti_queue_sleeper', 'cacti_queue_test_hooks', 'cacti_queue_test_log', 'cacti_queue_test_now', 'cacti_queue_test_settings', 'cacti_queue_transport_instances', 'cacti_queue_transport_routes');
});

beforeEach(function () {
	queue_api_test_reset_runtime();
	$GLOBALS['cacti_queue_config_reader'] = static fn (string $name) : string => (string) ($GLOBALS['cacti_queue_test_settings'][$name] ?? '');
	$GLOBALS['cacti_queue_hook_provider'] = static function (string $hook, mixed $value) : mixed {
		$callback = $GLOBALS['cacti_queue_test_hooks'][$hook] ?? null;

		return is_callable($callback) ? $callback($value) : $value;
	};
	$GLOBALS['cacti_queue_test_log']   = [];
	$GLOBALS['cacti_queue_log_writer'] = static function (string $message) : void {
		$GLOBALS['cacti_queue_test_log'][] = $message;
	};
	$this->transport = new CactiTestQueueTransport();
	api_queue_register_transport('test', fn (string $queue) => $this->transport);
	api_queue_route('reports', 'test');
});

afterEach(function () {
	queue_api_test_reset_runtime();
});

it('publishes a portable JSON envelope to the routed transport', function () {
	$envelope = api_queue_publish('reports.generate', ['report_id' => 42], [
		'priority'       => 75,
		'correlation_id' => 'request-1',
	]);

	$message = $envelope->getMessage();
	$stamp   = api_queue_stamp($envelope);
	expect($this->transport->sent)->toHaveCount(1)
		->and($message)->toBeInstanceOf(CactiQueueMessage::class)
		->and($message->queueTopic())->toBe('reports.generate')
		->and($message->payload())->toBe(['report_id' => 42])
		->and($stamp->queue())->toBe('reports')
		->and($stamp->priority())->toBe(75)
		->and(api_queue_message_id_from_envelope($envelope))->toMatch('/^[0-9a-f]{32}$/');
});

it('preserves delivery policy across broker serialization and reception', function () {
	$serializer = new CactiQueueSerializer();
	$envelope   = api_queue_publish('reports.generate', ['id' => 4], [
		'priority' => 12, 'max_attempts' => 9, 'correlation_id' => 'request-42', 'max_payload_bytes' => 4096,
	]);
	$this->transport->received = [$serializer->decode($serializer->encode($envelope))];
	$receiver                  = new CactiQueueReceiver('reports', $this->transport);
	$received                  = iterator_to_array($receiver->get());
	$stamp                     = api_queue_stamp($received[0]);
	expect($stamp->queue())->toBe('reports')
		->and($stamp->priority())->toBe(12)
		->and($stamp->maxAttempts())->toBe(9)
		->and($stamp->correlationId())->toBe('request-42')
		->and($stamp->maxPayloadBytes())->toBe(4096);
});

it('rejects malformed broker policy headers', function () {
	$serializer = new CactiQueueSerializer();
	$envelope   = api_queue_publish('reports.generate', []);
	$encoded    = $serializer->encode($envelope);
	$policy     = json_decode($encoded['headers']['cacti_queue'], true, 512, JSON_THROW_ON_ERROR);
	$headers    = [[], '{', 'null', '{}', json_encode(array_replace($policy, ['queue' => '../invalid'])),
		json_encode(array_replace($policy, ['correlation_id' => str_repeat('x', 256)]))];

	foreach ($headers as $header) {
		$encoded['headers']['cacti_queue'] = $header;
		expect(fn () => $serializer->decode($encoded))->toThrow(CactiQueueMessageException::class);
	}
});

it('enforces serialized broker payload limits before publishing and after reception', function () {
	$serializer = new CactiQueueSerializer();
	$message    = new CactiQueueMessage('reports.generate', ['value' => str_repeat('x', 2048)]);
	$stamp      = new CactiQueueStamp('reports', max_payload_bytes: 1024);
	$envelope   = new CactiQueueEnvelope($message, [$stamp]);
	expect(fn () => $serializer->encode($envelope))->toThrow(LengthException::class);
	$encoded                           = $serializer->encode(new CactiQueueEnvelope($message));
	$encoded['headers']['cacti_queue'] = json_encode([
		'queue'          => 'reports', 'priority' => 50, 'max_attempts' => 5,
		'correlation_id' => '', 'max_payload_bytes' => 1024,
	]);
	expect(fn () => $serializer->decode($encoded))->toThrow(CactiQueueMessageException::class);
});

it('enforces database payload limits when a custom serializer bypasses the broker guard', function () {
	$serializer = new class implements CactiQueueSerializerInterface {
		public function encode(CactiQueueEnvelope $envelope) : array {
			return ['body' => str_repeat('x', 2048), 'headers' => []];
		}

		public function decode(array $encodedEnvelope) : CactiQueueEnvelope {
			return new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []));
		}
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60, $serializer);
	$envelope  = new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []),
		[new CactiQueueStamp('reports', max_payload_bytes: 1024)]);
	expect(fn () => $transport->send($envelope))->toThrow(LengthException::class);
});

it('never lets a producer ask for more than consumers will decode', function () {
	$GLOBALS['cacti_queue_test_settings']['queue_max_payload_bytes'] = '2048';

	api_queue_publish('reports.generate', ['n' => 1], ['max_payload_bytes' => 1048576]);

	expect(api_queue_stamp($this->transport->sent[0])->maxPayloadBytes())->toBe(2048)
		->and(fn () => api_queue_publish('reports.generate', ['value' => str_repeat('x', 4096)], ['max_payload_bytes' => 1048576]))
		->toThrow(LengthException::class, 'exceeds the 2048 byte limit');
});

it('uses the consumer payload limit as the producer default and keeps a smaller producer limit', function (string $setting, array $options, int $limit) {
	$GLOBALS['cacti_queue_test_settings']['queue_max_payload_bytes'] = $setting;

	api_queue_publish('reports.generate', [], $options);

	expect(api_queue_stamp($this->transport->sent[0])->maxPayloadBytes())->toBe($limit);
})->with([
	'configured default'     => ['4096', [], 4096],
	'built-in default'       => ['', [], 262144],
	'smaller producer limit' => ['4096', ['max_payload_bytes' => 1500], 1500],
	'equal producer limit'   => ['4096', ['max_payload_bytes' => 4096], 4096],
]);

it('refuses at send a body larger than consumers will decode', function () {
	$GLOBALS['cacti_queue_test_settings']['queue_max_payload_bytes'] = '2048';
	$serializer                                                      = new class implements CactiQueueSerializerInterface {
		public function encode(CactiQueueEnvelope $envelope) : array {
			return ['body' => str_repeat('x', 2049), 'headers' => []];
		}

		public function decode(array $encodedEnvelope) : CactiQueueEnvelope {
			return new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []));
		}
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60, $serializer);
	$envelope  = new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [new CactiQueueStamp('reports', max_payload_bytes: 1048576)]);

	expect(fn () => $transport->send($envelope))->toThrow(LengthException::class, 'exceeds the 2048 byte limit');
});

it('offers payload limit settings that the consumer applies unchanged', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/include/global_settings.php');

	expect(preg_match("/'queue_max_payload_bytes' => \\[(.*?)\\n\\t\\],/s", $source, $match))->toBe(1)
		->and($match[1])->toContain("'default'       => '262144'");

	preg_match_all('/^\\t{3}(\\d+)\\s+=>/m', $match[1], $options);

	expect($options[1])->not->toBeEmpty()
		->and($options[1])->toContain('262144');

	foreach ($options[1] as $bytes) {
		$GLOBALS['cacti_queue_test_settings']['queue_max_payload_bytes'] = $bytes;
		expect(api_queue_payload_limit())->toBe((int) $bytes);
	}
});

it('routes different queues to different transports in one installation', function () {
	$notifications = new CactiTestQueueTransport();
	$poller        = new CactiTestQueueTransport();
	api_queue_register_transport('rabbitmq', static fn (string $queue) => $notifications);
	api_queue_register_transport('sqs', static fn (string $queue) => $poller);
	api_queue_route('notifications', 'rabbitmq');
	api_queue_route('poller', 'sqs');

	api_queue_publish('notifications.send', ['id' => 1]);
	api_queue_publish('poller.query', ['host_id' => 2]);

	expect($notifications->sent)->toHaveCount(1)
		->and($poller->sent)->toHaveCount(1)
		->and(api_queue_stamp($notifications->sent[0])->queue())->toBe('notifications')
		->and(api_queue_stamp($poller->sent[0])->queue())->toBe('poller');
});

it('caps delayed delivery at one year', function () {
	$envelope = api_queue_publish('reports.generate', [], ['delay' => PHP_INT_MAX]);

	$delay = $envelope->last(CactiQueueDelayStamp::class);
	expect($delay)->toBeInstanceOf(CactiQueueDelayStamp::class)
		->and($delay->seconds())->toBe(31536000)
		->and((new CactiQueueDelayStamp(-5))->seconds())->toBe(0);
});

it('clamps delivery policy and rejects oversized correlation identifiers', function () {
	$stamp = new CactiQueueStamp('reports', -1, 101, 'request', 1);

	expect($stamp->priority())->toBe(0)
		->and($stamp->maxAttempts())->toBe(100)
		->and($stamp->correlationId())->toBe('request')
		->and($stamp->maxPayloadBytes())->toBe(1024);

	expect(fn () => new CactiQueueStamp('reports', correlation_id: str_repeat('x', 256)))
		->toThrow(LengthException::class, 'correlation_id');
});

it('validates and round trips safe queue messages', function () {
	$serializer = new CactiQueueSerializer();
	$encoded    = $serializer->encode(new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['id' => 4])));
	$message    = $serializer->decode($encoded)->getMessage();

	expect($message)->toBeInstanceOf(CactiQueueMessage::class)
		->and($message->queueTopic())->toBe('reports.generate')
		->and($message->payload())->toBe(['id' => 4]);
});

it('rejects unsafe or malformed serialized messages', function (array $encoded) {
	(new CactiQueueSerializer())->decode($encoded);
})->with([
	'missing type'  => [['body' => '{}', 'headers' => []]],
	'invalid json'  => [['body' => '{', 'headers' => ['type' => CactiQueueMessage::class]]],
	'scalar body'   => [['body' => '1', 'headers' => ['type' => CactiQueueMessage::class]]],
	'invalid shape' => [['body' => '{}', 'headers' => ['type' => CactiQueueMessage::class]]],
])->throws(CactiQueueMessageException::class);

it('rejects untrusted message types without invoking an autoloader', function (mixed $type) {
	$requested = [];
	$spy       = static function (string $class) use (&$requested) : void {
		$requested[] = $class;

		if ($class === 'CactiUnregisteredAutoloadable') {
			class_alias(InvalidCactiQueueHandlerTarget::class, $class);
		}
	};
	$failure = null;

	spl_autoload_register($spy, true, true);

	try {
		(new CactiQueueSerializer())->decode(['body' => '{}', 'headers' => ['type' => $type]]);
	} catch (Throwable $e) {
		$failure = $e;
	} finally {
		spl_autoload_unregister($spy);
	}

	expect($failure)->toBeInstanceOf(CactiQueueMessageException::class)
		->and($failure->getMessage())->toContain('is not allowed')
		->and($requested)->toBe([]);
})->with([
	'path traversal'                => ['../../x'],
	'dot segments'                  => ['Foo\\..\\Bar'],
	'leading separator'             => ['\\CactiQueueMessage'],
	'trailing newline'              => [CactiQueueMessage::class . "\n"],
	'registered topic, not a class' => ['reports.generate'],
	'array'                         => [['x']],
	'integer'                       => [7],
]);

it('reports an unregistered message type as retryable without autoloading it', function () {
	$requested = [];
	$spy       = static function (string $class) use (&$requested) : void {
		$requested[] = $class;

		if ($class === 'CactiUnregisteredAutoloadable') {
			class_alias(InvalidCactiQueueHandlerTarget::class, $class);
		}
	};
	$failure = null;

	spl_autoload_register($spy, true, true);

	try {
		(new CactiQueueSerializer())->decode(['body' => '{}', 'headers' => ['type' => 'CactiUnregisteredAutoloadable']]);
	} catch (Throwable $e) {
		$failure = $e;
	} finally {
		spl_autoload_unregister($spy);
	}

	expect($failure)->toBeInstanceOf(CactiQueueUnregisteredMessageException::class)
		->and($failure)->toBeInstanceOf(CactiQueueDecodeExceptionInterface::class)
		->and($failure->getMessage())->toBe("Queue message type 'CactiUnregisteredAutoloadable' is not registered in this process.")
		->and($requested)->toBe([]);
});

it('does not treat a topic handler name as a message class', function () {
	$requested = [];
	$spy       = static function (string $class) use (&$requested) : void {
		$requested[] = $class;
	};
	api_queue_register_handler('reports', static function () : void {
	});

	spl_autoload_register($spy, true, true);

	try {
		$decode = fn () => (new CactiQueueSerializer())->decode(['body' => '{}', 'headers' => ['type' => 'reports']]);

		expect($decode)->toThrow(CactiQueueUnregisteredMessageException::class)
			->and($requested)->toBe([]);
	} finally {
		spl_autoload_unregister($spy);
	}
});

it('autoloads exactly the message classes registered through the plugin API', function () {
	$requested = [];
	$loader    = static function (string $class) use (&$requested) : void {
		$requested[] = $class;

		if ($class === 'CactiAutoloadedQueueMessage') {
			eval('final class CactiAutoloadedQueueMessage implements CactiQueueMessageInterface {
				public function __construct(private array $payload) {}
				public function queueTopic() : string { return "autoloaded.message"; }
				public function toQueuePayload() : array { return $this->payload; }
				public static function fromQueuePayload(array $payload) : static { return new static($payload); }
			}');
		}
	};

	spl_autoload_register($loader, true, true);

	try {
		api_queue_register_message_class('CactiAutoloadedQueueMessage');
		expect($requested)->toBe([]);

		$envelope = (new CactiQueueSerializer())->decode(['body' => '{"a":1}', 'headers' => ['type' => 'CactiAutoloadedQueueMessage']]);
	} finally {
		spl_autoload_unregister($loader);
	}

	expect($envelope->getMessage()->toQueuePayload())->toBe(['a' => 1])
		->and($requested)->toBe(['CactiAutoloadedQueueMessage'])
		->and(api_queue_message_classes())->toBe(['CactiAutoloadedQueueMessage']);
});

it('decodes a registered message class whose handler is registered by topic', function () {
	$handled = [];
	api_queue_register_message_class(RegisteredCactiQueueMessage::class);
	api_queue_register_handler('registered.message', static function (RegisteredCactiQueueMessage $message) use (&$handled) : void {
		$handled[] = $message->toQueuePayload();
	});
	$encoded = (new CactiQueueSerializer())->encode(new CactiQueueEnvelope(new RegisteredCactiQueueMessage(['a' => 1])));

	api_queue_dispatch((new CactiQueueSerializer())->decode($encoded)->with(new CactiQueueStamp('registered')));

	expect($handled)->toBe([['a' => 1]]);
});

it('treats a registered class that cannot be loaded as not yet registered', function () {
	api_queue_register_message_class('CactiMissingQueueMessage');

	expect(fn () => (new CactiQueueSerializer())->decode(['body' => '{}', 'headers' => ['type' => 'CactiMissingQueueMessage']]))
		->toThrow(CactiQueueUnregisteredMessageException::class, "'CactiMissingQueueMessage' is not registered");
});

it('dead-letters a registered class that is not a queue message', function () {
	api_queue_register_message_class(InvalidCactiQueueHandlerTarget::class);

	expect(fn () => (new CactiQueueSerializer())->decode(['body' => '{}', 'headers' => ['type' => InvalidCactiQueueHandlerTarget::class]]))
		->toThrow(CactiQueueMessageException::class, 'is not allowed');
});

it('registers message classes by name without loading them', function () {
	$requested = [];
	$spy       = static function (string $class) use (&$requested) : void {
		$requested[] = $class;
	};

	spl_autoload_register($spy, true, true);

	try {
		api_queue_register_message_class('Vendor\\Plugin\\ReportMessage');
		api_queue_register_message_class('Vendor\\Plugin\\ReportMessage');
		$malformed = fn () => api_queue_register_message_class('../../x');

		expect($malformed)->toThrow(InvalidArgumentException::class, 'Invalid queue message class')
			->and(api_queue_message_classes())->toBe(['Vendor\\Plugin\\ReportMessage'])
			->and($requested)->toBe([]);
	} finally {
		spl_autoload_unregister($spy);
	}
});

it('records a class handler target as a registered message class', function () {
	api_queue_register_handler(RegisteredCactiQueueMessage::class, static function () : void {
	});
	api_queue_register_handler('reports.generate', static function () : void {
	});

	expect(api_queue_message_classes())->toBe([RegisteredCactiQueueMessage::class]);
});

it('decodes only message classes registered with a handler', function () {
	$encoded = (new CactiQueueSerializer())->encode(new CactiQueueEnvelope(new RegisteredCactiQueueMessage(['a' => 1])));
	expect(fn () => (new CactiQueueSerializer())->decode($encoded))->toThrow(CactiQueueUnregisteredMessageException::class);

	api_queue_register_handler(RegisteredCactiQueueMessage::class, static function () : void {
	});

	expect((new CactiQueueSerializer())->decode($encoded)->getMessage())->toBeInstanceOf(RegisteredCactiQueueMessage::class);
});

it('does not autoload when registering a handler for a malformed name', function () {
	$requested = [];
	$spy       = static function (string $class) use (&$requested) : void {
		$requested[] = $class;
	};
	$failure = null;

	spl_autoload_register($spy, true, true);

	try {
		api_queue_register_handler('../../x', static function () : void {
		});
	} catch (Throwable $e) {
		$failure = $e;
	} finally {
		spl_autoload_unregister($spy);
	}

	expect($failure)->toBeInstanceOf(InvalidArgumentException::class)
		->and($requested)->toBe([]);
});

it('applies the consumer payload limit to the raw body regardless of the message header', function () {
	$GLOBALS['cacti_queue_test_settings']['queue_max_payload_bytes'] = '2048';
	$serializer                                                      = new CactiQueueSerializer();
	$message                                                         = new CactiQueueMessage('reports.generate', ['value' => str_repeat('x', 4096)]);
	$encoded                                                         = $serializer->encode(new CactiQueueEnvelope($message, [new CactiQueueStamp('reports', max_payload_bytes: 1048576)]));
	expect(json_decode($encoded['headers']['cacti_queue'], true)['max_payload_bytes'])->toBe(1048576)
		->and(fn () => $serializer->decode($encoded))->toThrow(CactiQueueMessageException::class);

	// The database transport hands the stored row to decode() without any header.
	$stored = ['body' => $encoded['body'], 'headers' => ['type' => CactiQueueMessage::class]];
	expect(fn () => $serializer->decode($stored))->toThrow(CactiQueueMessageException::class);

	$GLOBALS['cacti_queue_test_settings']['queue_max_payload_bytes'] = '8192';
	expect($serializer->decode($stored)->getMessage())->toBeInstanceOf(CactiQueueMessage::class);
});

it('rejects an oversized body before decoding it', function () {
	$GLOBALS['cacti_queue_test_settings']['queue_max_payload_bytes'] = '1024';
	$body                                                            = '{"topic":"reports.generate","payload":{"v":"' . str_repeat('x', 2048) . '"}}';

	expect(fn () => (new CactiQueueSerializer())->decode(['body' => $body, 'headers' => ['type' => CactiQueueMessage::class]]))
		->toThrow(CactiQueueMessageException::class);
});

it('rejects malformed broker envelopes without emitting a warning', function () {
	/* A broker may hand back an envelope missing either key, so decode() must
	   reach its own exception rather than trip an undefined index first. */
	$warnings = [];

	set_error_handler(static function (int $severity, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		expect(fn () => (new CactiQueueSerializer())->decode(['headers' => ['type' => CactiQueueMessage::class]]))
			->toThrow(CactiQueueMessageException::class, 'is not allowed')
			->and(fn () => (new CactiQueueSerializer())->decode([]))
			->toThrow(CactiQueueMessageException::class, 'is not allowed');
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe([]);
});

it('rejects objects without an explicit queue message contract', function () {
	(new CactiQueueSerializer())->encode(new CactiQueueEnvelope(new stdClass()));
})->throws(InvalidArgumentException::class, 'CactiQueueMessageInterface');

it('validates database transport envelopes before persistence', function () {
	$transport = new CactiDatabaseQueueTransport('reports');
	$invalid   = new CactiQueueEnvelope(new stdClass(), [new CactiQueueStamp('reports')]);
	$wrong     = new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [new CactiQueueStamp('poller')]);
	$large     = new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['value' => str_repeat('x', 2048)]), [new CactiQueueStamp('reports', max_payload_bytes: 1024)]);

	expect(fn () => $transport->send($invalid))->toThrow(InvalidArgumentException::class, 'CactiQueueMessageInterface')
		->and(fn () => $transport->send($wrong))->toThrow(InvalidArgumentException::class, 'cannot be sent')
		->and(fn () => $transport->send($large))->toThrow(LengthException::class, 'exceeds')
		->and(fn () => $transport->ack(new CactiQueueEnvelope(new stdClass())))->toThrow(InvalidArgumentException::class, 'received queue envelope');
});

it('dispatches only to a registered topic handler', function () {
	$handled = null;
	api_queue_register_handler('reports.generate', function (CactiQueueMessage $message) use (&$handled) : void {
		$handled = $message->payload();
	});
	$envelope = new CactiQueueEnvelope(
		new CactiQueueMessage('reports.generate', ['report_id' => 42]),
		[new CactiQueueStamp('reports')]
	);

	api_queue_dispatch($envelope);

	expect($handled)->toBe(['report_id' => 42]);
});

it('registers handlers by message class and clears active handler state', function () {
	$handled = false;
	api_queue_register_handler(CactiQueueMessage::class, function (CactiQueueMessage $message) use (&$handled) : void {
		$handled = true;
		expect($GLOBALS['cacti_queue_active_envelopes'][spl_object_id($message)] ?? null)->toBeInstanceOf(CactiQueueEnvelope::class);
	});
	$message  = new CactiQueueMessage('reports.generate', []);
	$envelope = new CactiQueueEnvelope($message, [new CactiQueueStamp('reports')]);

	api_queue_dispatch($envelope);

	expect($handled)->toBeTrue()
		->and($GLOBALS['cacti_queue_active_envelopes'] ?? [])->not->toHaveKey(spl_object_id($message));
});

it('prefers a topic handler over a class handler', function () {
	$handled = [];
	api_queue_register_handler(CactiQueueMessage::class, function () use (&$handled) : void {
		$handled[] = 'class';
	});
	api_queue_register_handler('reports.generate', function () use (&$handled) : void {
		$handled[] = 'topic';
	});
	$envelope = new CactiQueueEnvelope(
		new CactiQueueMessage('reports.generate', []),
		[new CactiQueueStamp('reports')]
	);

	api_queue_dispatch($envelope);

	expect($handled)->toBe(['topic']);
});

it('rejects handler classes that are not queue messages', function () {
	api_queue_register_handler(InvalidCactiQueueHandlerTarget::class, static fn () => null);
})->throws(InvalidArgumentException::class, 'Handler must target');

it('rejects invalid routing names', function () {
	api_queue_publish('reports/execute', []);
})->throws(InvalidArgumentException::class, 'Invalid queue topic');

it('rejects routing names with a trailing newline', function () {
	api_queue_publish("reports.generate\n", []);
})->throws(InvalidArgumentException::class, 'Invalid queue topic');

it('ignores an invalid configured runtime transport name', function () {
	$GLOBALS['cacti_queue_transport_routes']['reports'] = "rabbitmq\n";

	expect(api_queue_transport_name('reports'))->toBe('database');
});

it('caches transports and fails closed for invalid providers', function () {
	expect(api_queue_transport('reports'))->toBe(api_queue_transport('reports'));

	api_queue_route('unknown', 'missing');
	expect(fn () => api_queue_transport('unknown'))->toThrow(RuntimeException::class, 'not registered');

	api_queue_register_transport('invalid', static fn () => new stdClass());
	api_queue_route('broken', 'invalid');
	expect(fn () => api_queue_transport('broken'))->toThrow(RuntimeException::class, 'TransportInterface');
});

it('accepts transport and handler providers contributed by plugin hooks', function () {
	$transport                                             = new CactiTestQueueTransport();
	$GLOBALS['cacti_queue_test_hooks']['queue_transports'] = static function (array $factories) use ($transport) : array {
		$factories['plugin'] = static fn () => $transport;

		return $factories;
	};
	$GLOBALS['cacti_queue_test_hooks']['queue_handlers'] = static function (array $handlers) : array {
		$handlers['plugin.handle'] = static fn () => 'handled';

		return $handlers;
	};
	api_queue_route('plugin', 'plugin');

	expect(api_queue_transport('plugin'))->toBe($transport)
		->and(api_queue_handlers())->toHaveKey('plugin.handle');
});

it('adapts broker receivers and restores missing Cacti routing stamps', function () {
	$message                     = new CactiQueueMessage('reports.generate', []);
	$envelope                    = new CactiQueueEnvelope($message);
	$this->transport->received[] = $envelope;
	$receiver                    = new CactiQueueReceiver('reports', $this->transport);
	$received                    = iterator_to_array($receiver->get())[0];

	expect(api_queue_stamp($received)->queue())->toBe('reports');
	$receiver->ack($received);
	$receiver->reject($received);
	expect($this->transport->acknowledged)->toBe([$received])
		->and($this->transport->rejected)->toBe([$received]);

	$this->transport->received[] = $received;
	expect(iterator_to_array($receiver->get())[0])->toBe($received);
});

it('rejects payloads over the configured limit', function () {
	api_queue_publish('reports.generate', ['value' => str_repeat('x', 2048)], ['max_payload_bytes' => 1024]);
})->throws(LengthException::class);

it('rejects payloads that cannot be represented as JSON data', function () {
	api_queue_publish('reports.generate', ['callback' => static fn () => true]);
})->throws(InvalidArgumentException::class, 'Queue data must contain only JSON-compatible');

it('rejects non-finite floating point payload values', function () {
	api_queue_publish('reports.generate', ['value' => INF]);
})->throws(InvalidArgumentException::class, 'Queue data must contain only JSON-compatible');

it('fails closed when no handler is registered', function () {
	$envelope = new CactiQueueEnvelope(
		new CactiQueueMessage('reports.unknown', []),
		[new CactiQueueStamp('reports')]
	);
	api_queue_dispatch($envelope);
})->throws(CactiQueueNoHandlerException::class);

it('uses unique random message identifiers', function () {
	expect(api_queue_message_id())->not->toBe(api_queue_message_id());
});

it('fails closed for invalid renewal and envelope helpers', function () {
	expect(fn () => api_queue_renew(new stdClass()))->toThrow(InvalidArgumentException::class, 'while handling')
		->and(fn () => api_queue_renew(new CactiQueueEnvelope(new stdClass(), [new CactiQueueStamp('reports')])))->toThrow(LogicException::class, 'does not support')
		->and(fn () => api_queue_stamp(new CactiQueueEnvelope(new stdClass())))->toThrow(InvalidArgumentException::class, 'missing')
		->and(fn () => api_queue_message_id_from_envelope(new CactiQueueEnvelope(new stdClass())))->toThrow(InvalidArgumentException::class, 'no transport');
});

it('renews leases through the optional Cacti transport capability', function () {
	$transport = new CactiTestLeaseQueueTransport();
	api_queue_register_transport('lease', static fn () => $transport);
	api_queue_route('reports', 'lease');
	$envelope = new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [new CactiQueueStamp('reports')]);

	api_queue_renew($envelope, 90);

	expect($transport->touched)->toBe([[$envelope, 90]]);
});

it('recognizes 32 character lowercase hexadecimal message identifiers', function () {
	expect(api_queue_is_message_id('550e8400e29b41d4a716446655440000'))->toBeTrue()
		->and(api_queue_is_message_id(api_queue_message_id()))->toBeTrue()
		->and(api_queue_is_message_id("550e8400e29b41d4a716446655440000\n"))->toBeFalse()
		->and(api_queue_is_message_id('550E8400E29B41D4A716446655440000'))->toBeFalse()
		->and(api_queue_is_message_id('550e8400-e29b-41d4-a716-446655440000'))->toBeFalse();
});

it('validates metadata and stored JSON edge cases', function () {
	expect(fn () => api_queue_metadata_value(['id' => str_repeat('x', 256)], 'id'))->toThrow(LengthException::class)
		->and(fn () => api_queue_json_decode('{'))->toThrow(RuntimeException::class, 'not valid JSON')
		->and(fn () => api_queue_json_decode('1'))->toThrow(RuntimeException::class, 'decode to an array');

	$nested = [];

	for ($depth = 0; $depth < 513; $depth++) {
		$nested = [$nested];
	}
	expect(fn () => api_queue_validate_json_value($nested))->toThrow(InvalidArgumentException::class, 'maximum JSON depth');
	expect(fn () => api_queue_json_encode(["\xB1\x31"]))->toThrow(InvalidArgumentException::class, 'valid JSON');
});

it('uses configured routes, defaults, leases, and retention limits', function () {
	unset($GLOBALS['cacti_queue_transport_routes']['reports']);
	$GLOBALS['cacti_queue_test_settings'] = [
		'queue_transport_routes'          => '{"reports":"rabbitmq","bad":"invalid/name"}',
		'queue_default_transport'         => 'sqs',
		'queue_lease_seconds'             => '12',
		'queue_completed_retention_days'  => '5000',
	];

	expect(api_queue_transport_name('reports'))->toBe('rabbitmq')
		->and(api_queue_transport_name('bad'))->toBe('sqs')
		->and(api_queue_transport_name('other'))->toBe('sqs')
		->and($GLOBALS['cacti_queue_test_log'])->toBe(["Queue transport routes are invalid and the affected queues use the default transport: Queue 'bad' routes to an invalid transport name."])
		->and(api_queue_lease_seconds())->toBe(30)
		->and(api_queue_completed_retention_days())->toBe(3650)
		->and(api_queue_dead_retention_days())->toBe(90);

	$GLOBALS['cacti_queue_test_settings']['queue_default_transport'] = 'invalid/name';
	expect(api_queue_transport_name('other'))->toBe('database');
});

it('validates configured queue transport routes', function (string $value, string $violation) {
	$GLOBALS['cacti_queue_test_hooks']['queue_transports'] = static fn (array $factories) : array => $factories + ['rabbitmq' => static fn () => null];

	expect(api_queue_routes_violation($value, array_keys(api_queue_transport_factories())))->toBe($violation);
})->with([
	'no routes'           => ['', ''],
	'blank'               => ["  \n", ''],
	'empty object'        => ['{}', ''],
	'known transports'    => ['{"reports":"rabbitmq","discovery":"database","x":"test"}', ''],
	'not JSON'            => ['{"reports":', 'Queue transport routes must be valid JSON.'],
	'JSON list'           => ['["rabbitmq"]', 'Queue transport routes must be a JSON object that maps queue names to transport names.'],
	'JSON scalar'         => ['"rabbitmq"', 'Queue transport routes must be a JSON object that maps queue names to transport names.'],
	'invalid queue'       => ['{"Reports Queue":"database"}', "Queue transport routes name an invalid queue 'Reports Queue'."],
	'non-string target'   => ['{"reports":5}', "Queue 'reports' routes to an invalid transport name."],
	'invalid target name' => ['{"reports":"Rabbit MQ"}', "Queue 'reports' routes to an invalid transport name."],
	'unknown transport'   => ['{"reports":"kafka"}', "Queue 'reports' routes to the unregistered transport 'kafka'."],
]);

it('checks only the route syntax when no transport list is given', function () {
	expect(api_queue_routes_violation('{"reports":"kafka"}'))->toBe('')
		->and(api_queue_routes_violation('{"reports":"Kafka"}'))->toBe("Queue 'reports' routes to an invalid transport name.");
});

it('lists the built-in, registered and plugin transports', function () {
	$GLOBALS['cacti_queue_test_hooks']['queue_transports'] = static fn (array $factories) : array => $factories + ['rabbitmq' => static fn () => null];

	expect(array_keys(api_queue_transport_factories()))->toBe(['test', 'database', 'rabbitmq']);

	$GLOBALS['cacti_queue_test_hooks']['queue_transports'] = static fn (array $factories) : string => 'broken';

	expect(array_keys(api_queue_transport_factories()))->toBe(['test', 'database']);
});

it('reports invalid queue routes posted on the settings page', function () {
	expect(api_queue_settings_violations(['queue_transport_routes' => '{"reports":"kafka"}', 'queue_lease_seconds' => '60']))
		->toBe(['queue_transport_routes' => "Queue 'reports' routes to the unregistered transport 'kafka'."])
		->and(api_queue_settings_violations(['queue_transport_routes' => '{"reports":"test"}']))->toBe([])
		->and(api_queue_settings_violations(['queue_transport_routes' => ['x']]))->toBe(['queue_transport_routes' => 'Queue transport routes must be valid JSON.'])
		->and(api_queue_settings_violations(['queue_lease_seconds' => '60']))->toBe([])
		->and(api_queue_settings_violations(['queue_transport_routes' => null]))->toBe([]);
});

it('logs invalid configured routes once per value and falls back to the default transport', function () {
	unset($GLOBALS['cacti_queue_transport_routes']['reports']);
	$GLOBALS['cacti_queue_test_settings']['queue_transport_routes'] = '{"reports":';

	expect(api_queue_transport_name('reports'))->toBe('database')
		->and(api_queue_transport_name('reports'))->toBe('database')
		->and($GLOBALS['cacti_queue_test_log'])->toBe(['Queue transport routes are invalid and the affected queues use the default transport: Queue transport routes must be valid JSON.']);

	$GLOBALS['cacti_queue_test_settings']['queue_transport_routes'] = '[]';
	api_queue_transport_name('reports');

	$GLOBALS['cacti_queue_test_settings']['queue_transport_routes'] = '{}';
	api_queue_transport_name('reports');

	expect($GLOBALS['cacti_queue_test_log'])->toHaveCount(2)
		->and($GLOBALS['cacti_queue_test_log'][1])->toContain('must be a JSON object');
});

it('validates queue settings before the settings page saves them', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/settings.php');

	expect($source)->toContainInOrder(
		"require_once(CACTI_PATH_LIBRARY . '/api_queue.php');",
		'$violations += api_queue_settings_violations($snapshot);',
		'if (cacti_sizeof($violations) > 0) {'
	);
});

it('falls back to the Cacti configuration and plugin hook APIs', function () {
	require_once dirname(__DIR__, 4) . '/lib/functions.php';
	require_once dirname(__DIR__, 4) . '/lib/database.php';
	require_once dirname(__DIR__, 4) . '/lib/plugins.php';
	unset($GLOBALS['cacti_queue_config_reader'], $GLOBALS['cacti_queue_hook_provider']);

	expect(api_queue_config_option('queue_missing_setting'))->toBeString()
		->and(api_queue_apply_hook('queue_missing_hook', ['unchanged' => true]))->toBe(['unchanged' => true]);
});

it('clamps the database visibility lease to safe limits', function () {
	expect(api_queue_lease_seconds())->toBe(3600);

	api_queue_set_lease_seconds(1);
	expect(api_queue_lease_seconds())->toBe(30);

	api_queue_set_lease_seconds(100000);
	expect(api_queue_lease_seconds())->toBe(86400);
});

it('does not embed executable command dispatch in the queue API', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/api_queue.php');

	expect($source)->not->toContain('run_command')
		->and($source)->not->toContain('eval(')
		->and($source)->not->toContain('unserialize(');
});

it('guards queue command entry points against web execution', function () {
	$root = dirname(__DIR__, 4);

	foreach (['queue_worker.php', 'queue_admin.php'] as $script) {
		$source = file_get_contents("$root/cli/$script");

		expect($source)->toContain("php_sapi_name() !== 'cli'")
			->and($source)->toContain("defined('CACTI_CLI')");
	}
});

it('keeps envelopes immutable and returns the most recent stamp', function () {
	$first    = new CactiQueueStamp('reports', 10);
	$second   = new CactiQueueStamp('reports', 20);
	$envelope = new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [$first]);
	$updated  = $envelope->with($second);

	expect($envelope->last(CactiQueueStamp::class))->toBe($first)
		->and($updated->last(CactiQueueStamp::class))->toBe($second)
		->and($updated->withoutAll(CactiQueueStamp::class)->last(CactiQueueStamp::class))->toBeNull()
		->and($updated->last(CactiQueueStamp::class))->toBe($second)
		->and($updated->last(CactiQueueReceiptStamp::class))->toBeNull();
});

it('lists the stamps of one class in order, or every stamp', function () {
	$envelope = (new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [new CactiQueueDelayStamp(1)]))
		->with(new CactiQueueFailureStamp('a'), new CactiQueueDelayStamp(2));

	expect(array_map(fn ($s) => $s->seconds(), $envelope->all(CactiQueueDelayStamp::class)))->toBe([1, 2])
		->and($envelope->all(CactiQueueMessageIdStamp::class))->toBe([])
		->and($envelope->all())->toHaveCount(3)
		->and((new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', [])))->all())->toBe([]);
});

it('reports the redelivery count of a receipt', function () {
	expect((new CactiQueueReceiptStamp(1, 'token', 1))->redeliveryCount())->toBe(0)
		->and((new CactiQueueReceiptStamp(1, 'token', 4))->redeliveryCount())->toBe(3);
});

it('acknowledges handled deliveries and rejects failed ones with the failure reason', function () {
	api_queue_register_handler('reports.generate', static function () : void {
	});
	api_queue_register_handler('reports.fail', static function () : void {
		throw new RuntimeException("handler\nbroke");
	});
	$ok                        = new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [new CactiQueueStamp('reports')]);
	$bad                       = new CactiQueueEnvelope(new CactiQueueMessage('reports.fail', []), [new CactiQueueStamp('reports')]);
	$this->transport->received = [$ok, $bad];
	$worker                    = new CactiQueueWorker(new CactiQueueReceiver('reports', $this->transport));

	$worker->run(true);

	expect($this->transport->acknowledged)->toBe([$ok])
		->and($this->transport->rejected)->toHaveCount(1)
		->and($this->transport->rejected[0]->last(CactiQueueFailureStamp::class)->reason())->toBe("handler\nbroke")
		->and($worker->failed())->toBeTrue()
		->and($GLOBALS['cacti_queue_test_log'])->toBe(['Queue message failed: handler broke']);
});

it('takes a retry delay only from a recoverable failure', function () {
	api_queue_register_handler('reports.recover', static function () : void {
		throw new CactiQueueRecoverableException('busy', 21);
	});
	api_queue_register_handler('reports.other', static function () : void {
		// A failure that is not recoverable must not lend its own delay to the retry.
		throw new class('other failure') extends RuntimeException {
			public ?int $retry_delay = 99;
		};
	});
	$recover                   = new CactiQueueEnvelope(new CactiQueueMessage('reports.recover', []), [new CactiQueueStamp('reports')]);
	$other                     = new CactiQueueEnvelope(new CactiQueueMessage('reports.other', []), [new CactiQueueStamp('reports')]);
	$this->transport->received = [$recover, $other];

	(new CactiQueueWorker(new CactiQueueReceiver('reports', $this->transport)))->run(true);

	expect($this->transport->rejected)->toHaveCount(2)
		->and($this->transport->rejected[0]->last(CactiQueueFailureStamp::class)->retry_delay)->toBe(21)
		->and($this->transport->rejected[1]->last(CactiQueueFailureStamp::class)->retry_delay)->toBeNull();
});

it('heartbeats its registered process once per poll', function () {
	$beats  = 0;
	$worker = new CactiQueueWorker($this->transport, static function () use (&$beats) : void {
		$beats++;
	});

	$worker->run(true);

	expect($beats)->toBe(1);
});

it('rejects a delivery that has no handler instead of stopping the worker', function () {
	$this->transport->received = [new CactiQueueEnvelope(new CactiQueueMessage('reports.unknown', []), [new CactiQueueStamp('reports')])];
	$worker                    = new CactiQueueWorker($this->transport);

	$worker->run(true);

	expect($this->transport->rejected)->toHaveCount(1)
		->and($worker->failed())->toBeTrue();
});

it('logs a stale receipt as a duplicate delivery and keeps consuming', function () {
	$transport = new class extends CactiTestQueueTransport {
		public function ack(CactiQueueEnvelope $envelope) : void {
			parent::ack($envelope);

			throw new CactiQueueStaleReceiptException('lease expired');
		}
	};
	api_queue_register_handler('reports.generate', static function () : void {
	});
	$transport->received = [
		new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['n' => 1]), [new CactiQueueStamp('reports')]),
		new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['n' => 2]), [new CactiQueueStamp('reports')]),
	];
	$worker = new CactiQueueWorker($transport);

	$worker->run(true);

	expect($transport->acknowledged)->toHaveCount(2)
		->and($worker->failed())->toBeFalse()
		->and($GLOBALS['cacti_queue_test_log'][0])->toBe('Queue delivery was reclaimed before it was settled: lease expired');
});

it('survives an undecodable provider delivery and keeps polling', function () {
	$receiver = new class implements CactiQueueReceiverInterface {
		public int $polls = 0;

		public function get() : iterable {
			$this->polls++;

			if ($this->polls === 1) {
				throw new CactiQueueMessageException('poison');
			}

			return [];
		}

		public function ack(CactiQueueEnvelope $envelope) : void {
		}

		public function reject(CactiQueueEnvelope $envelope) : void {
		}
	};
	$worker = new CactiQueueWorker($receiver);

	$worker->run(false, 1, 1);

	expect($receiver->polls)->toBeGreaterThan(1)
		->and($worker->failed())->toBeTrue()
		->and($GLOBALS['cacti_queue_test_log'][0])->toContain('could not be decoded: poison');
});

it('keeps polling after a provider delivery of an unregistered type', function () {
	$receiver = new class implements CactiQueueReceiverInterface {
		public int $polls = 0;

		public function get() : iterable {
			$this->polls++;

			if ($this->polls === 1) {
				throw new CactiQueueUnregisteredMessageException('not registered');
			}

			return [];
		}

		public function ack(CactiQueueEnvelope $envelope) : void {
		}

		public function reject(CactiQueueEnvelope $envelope) : void {
		}
	};
	$worker = new CactiQueueWorker($receiver);
	$GLOBALS['cacti_queue_sleeper'] = static function (int $microseconds) : void {
	};

	$worker->run(false, 1, 1);

	expect($receiver->polls)->toBeGreaterThan(1)
		->and($worker->failed())->toBeTrue()
		->and($GLOBALS['cacti_queue_test_log'][0])->toBe('Queue delivery could not be decoded: not registered');
});

it('stops after the current delivery when asked to stop', function () {
	$worker   = null;
	$receiver = new class implements CactiQueueReceiverInterface {
		public array $acknowledged = [];

		public function get() : iterable {
			return [
				new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['n' => 1]), [new CactiQueueStamp('reports')]),
				new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['n' => 2]), [new CactiQueueStamp('reports')]),
			];
		}

		public function ack(CactiQueueEnvelope $envelope) : void {
			$this->acknowledged[] = $envelope;
		}

		public function reject(CactiQueueEnvelope $envelope) : void {
		}
	};
	api_queue_register_handler('reports.generate', static function () use (&$worker) : void {
		$worker->stop();
	});
	$worker = new CactiQueueWorker($receiver);

	$worker->run();

	expect($receiver->acknowledged)->toHaveCount(1);
});

it('reaps expired leases on the first poll and then at most once per interval', function () {
	$receiver = new CactiTestReapingReceiver();
	$worker   = new CactiQueueWorker($receiver, null, 30);
	$GLOBALS['cacti_queue_clock'] = static fn () : int => $GLOBALS['cacti_queue_test_now'];

	foreach ([1000, 1001, 1029, 1030, 1031, 1059, 1060] as $now) {
		$GLOBALS['cacti_queue_test_now'] = $now;
		$worker->run(true);
	}

	expect($receiver->reaps)->toBe(3)
		->and($receiver->polls)->toBe(7)
		->and($GLOBALS['cacti_queue_test_log'])->toBe([]);
});

it('logs what the reaper released and dead-lettered', function (array $reaped, array $log) {
	$receiver         = new CactiTestReapingReceiver();
	$receiver->result = $reaped;

	(new CactiQueueWorker($receiver))->run(true);

	expect($GLOBALS['cacti_queue_test_log'])->toBe($log);
})->with([
	'released' => [['released' => 1, 'dead' => 0], ['Queue reaper released 1 and dead-lettered 0 expired reservations.']],
	'dead'     => [['released' => 0, 'dead' => 1], ['Queue reaper released 0 and dead-lettered 1 expired reservations.']],
]);

it('forwards reaping through the receiver adapter only when the transport can reap', function () {
	$reaper = new CactiTestReapingReceiver();

	expect((new CactiQueueReceiver('reports', $reaper))->reapExpired(7))->toBe(['released' => 0, 'dead' => 0])
		->and($reaper->limits)->toBe([7])
		->and((new CactiQueueReceiver('reports', $this->transport))->reapExpired())->toBe(['released' => 0, 'dead' => 0]);
});

it('backs off and keeps polling when the database stays busy', function () {
	$receiver           = new CactiTestReapingReceiver();
	$receiver->failures = 8;
	$sleeps             = [];
	$GLOBALS['cacti_queue_sleeper'] = static function (int $microseconds) use (&$sleeps) : void {
		$sleeps[] = $microseconds;
	};
	$worker           = new CactiQueueWorker($receiver);
	$receiver->onPoll = static function (int $poll) use ($worker) : void {
		if ($poll === 10) {
			$worker->stop();
		}
	};

	$worker->run(false, 1, 0);

	expect($receiver->polls)->toBe(10)
		->and($sleeps)->toBe([2000000, 4000000, 8000000, 16000000, 32000000, 60000000, 60000000, 60000000, 1000000])
		->and($worker->failed())->toBeTrue()
		->and($GLOBALS['cacti_queue_test_log'][0])->toBe('Queue database is busy; polling again in 2 seconds: database busy')
		->and($GLOBALS['cacti_queue_test_log'])->toHaveCount(8);
});

it('never backs off past its time limit', function () {
	$receiver                        = new CactiTestReapingReceiver();
	$receiver->failures              = 99;
	$sleeps                          = [];
	$GLOBALS['cacti_queue_test_now'] = 1000;
	$GLOBALS['cacti_queue_clock']    = static fn () : int => $GLOBALS['cacti_queue_test_now'];
	$GLOBALS['cacti_queue_sleeper']  = static function (int $microseconds) use (&$sleeps) : void {
		$sleeps[] = $microseconds;
		$GLOBALS['cacti_queue_test_now'] += intdiv($microseconds, 1000000);
	};
	$worker = new CactiQueueWorker($receiver);

	$worker->run(false, 1, 10);

	expect($sleeps)->toBe([2000000, 4000000, 4000000])
		->and($receiver->polls)->toBe(4);
});

it('keeps consuming when a provider delivery was reclaimed before it was handled', function () {
	$receiver = new class implements CactiQueueReceiverInterface {
		public int $polls = 0;

		public function get() : iterable {
			$this->polls++;

			if ($this->polls === 1) {
				throw new CactiQueueStaleReceiptException('reclaimed');
			}

			return [];
		}

		public function ack(CactiQueueEnvelope $envelope) : void {
		}

		public function reject(CactiQueueEnvelope $envelope) : void {
		}
	};
	$GLOBALS['cacti_queue_sleeper'] = static function (int $microseconds) : void {
	};
	$worker = new CactiQueueWorker($receiver);

	$worker->run(false, 1, 1);

	expect($receiver->polls)->toBeGreaterThan(1)
		->and($worker->failed())->toBeFalse()
		->and($GLOBALS['cacti_queue_test_log'][0])->toBe('Queue delivery was reclaimed before it was settled: reclaimed');
});

it('shortens the last backoff to the time left and then idles for the poll interval', function () {
	$receiver                        = new CactiTestReapingReceiver();
	$receiver->failures              = 1;
	$sleeps                          = [];
	$GLOBALS['cacti_queue_test_now'] = 1000;
	$GLOBALS['cacti_queue_clock']    = static fn () : int => $GLOBALS['cacti_queue_test_now'];
	$GLOBALS['cacti_queue_sleeper']  = static function (int $microseconds) use (&$sleeps) : void {
		$sleeps[] = $microseconds;
		$GLOBALS['cacti_queue_test_now'] += intdiv($microseconds, 1000000);
	};

	(new CactiQueueWorker($receiver))->run(false, 3, 1);

	$GLOBALS['cacti_queue_test_now'] = 1000;
	(new CactiQueueWorker(new CactiTestReapingReceiver()))->run(false, 3, 4);

	$GLOBALS['cacti_queue_test_now'] = 1000;
	(new CactiQueueWorker(new CactiTestReapingReceiver()))->run(false, 0, 1);

	expect($sleeps)->toBe([1000000, 3000000, 3000000, 1000000])
		->and($GLOBALS['cacti_queue_test_log'][0])->toBe('Queue database is busy; polling again in 1 seconds: database busy');
});

it('polls again at once after a provider delivery was reclaimed', function () {
	$receiver = new class implements CactiQueueReceiverInterface {
		public int $polls = 0;

		public function get() : iterable {
			$this->polls++;

			if ($this->polls === 1) {
				throw new CactiQueueStaleReceiptException('reclaimed');
			}

			return [];
		}

		public function ack(CactiQueueEnvelope $envelope) : void {
		}

		public function reject(CactiQueueEnvelope $envelope) : void {
		}
	};
	$GLOBALS['cacti_queue_test_now'] = 1000;
	$GLOBALS['cacti_queue_clock']    = static fn () : int => $GLOBALS['cacti_queue_test_now'];
	$GLOBALS['cacti_queue_sleeper']  = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_now'] += intdiv($microseconds, 1000000);
	};

	(new CactiQueueWorker($receiver))->run(false, 1, 2);

	// The reclaimed poll does not wait, so two idle waits leave room for four polls.
	expect($receiver->polls)->toBe(4);
});

it('uses the default priority and attempt bound for a publish without options', function () {
	api_queue_publish('reports.generate', []);

	$stamp = api_queue_stamp($this->transport->sent[0]);

	expect($stamp->priority())->toBe(50)
		->and($stamp->maxAttempts())->toBe(5);
});

it('finds the Cacti connection under its host, port and database', function () {
	$saved = [$GLOBALS['database_sessions'] ?? null, $GLOBALS['database_hostname'] ?? null, $GLOBALS['database_port'] ?? null, $GLOBALS['database_default'] ?? null];
	$pdo   = new PDO('sqlite::memory:');
	unset($GLOBALS['database_hostname'], $GLOBALS['database_port'], $GLOBALS['database_default']);
	$GLOBALS['database_sessions'] = ['::' => $pdo];

	try {
		expect(api_queue_connection())->toBe($pdo);
	} finally {
		[$GLOBALS['database_sessions'], $GLOBALS['database_hostname'], $GLOBALS['database_port'], $GLOBALS['database_default']] = $saved;
	}
});

it('does not back off after a single poll', function () {
	$receiver           = new CactiTestReapingReceiver();
	$receiver->failures = 1;
	$sleeps             = [];
	$GLOBALS['cacti_queue_sleeper'] = static function (int $microseconds) use (&$sleeps) : void {
		$sleeps[] = $microseconds;
	};
	$worker = new CactiQueueWorker($receiver);

	$worker->run(true);

	expect($sleeps)->toBe([])
		->and($worker->failed())->toBeTrue();
});

it('resets the backoff once the database answers again', function () {
	$receiver           = new CactiTestReapingReceiver();
	$receiver->failures = 2;
	$receiver->pattern  = [true, true, false, true, false];
	$sleeps             = [];
	$GLOBALS['cacti_queue_sleeper'] = static function (int $microseconds) use (&$sleeps) : void {
		$sleeps[] = $microseconds;
	};
	$worker           = new CactiQueueWorker($receiver);
	$receiver->onPoll = static function (int $poll) use ($worker) : void {
		if ($poll === 5) {
			$worker->stop();
		}
	};

	$worker->run(false, 1, 0);

	expect($sleeps)->toBe([2000000, 4000000, 1000000, 2000000]);
});

it('keeps consuming when a delivery cannot be settled because the database is busy', function () {
	$transport = new class extends CactiTestQueueTransport {
		public function ack(CactiQueueEnvelope $envelope) : void {
			parent::ack($envelope);

			throw new CactiQueueTransientException('Unable to acknowledge the queue message.');
		}
	};
	api_queue_register_handler('reports.generate', static function () : void {
	});
	$transport->received = [
		new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['n' => 1]), [new CactiQueueStamp('reports')]),
		new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', ['n' => 2]), [new CactiQueueStamp('reports')]),
	];
	$worker = new CactiQueueWorker($transport);

	$worker->run(true);

	expect($transport->acknowledged)->toHaveCount(2)
		->and($worker->failed())->toBeTrue()
		->and($GLOBALS['cacti_queue_test_log'][0])->toBe('Queue delivery could not be settled and will be redelivered after its lease expires: Unable to acknowledge the queue message.');
});

it('recognizes deadlocks, lock wait timeouts and serialization failures as transient', function (array $error_info, bool $transient) {
	$error            = new PDOException('database error');
	$error->errorInfo = $error_info;

	expect(api_queue_is_transient_error($error))->toBe($transient);
})->with([
	'deadlock'              => [['40001', 1213, 'Deadlock'], true],
	'deadlock number only'  => [['HY000', 1213, 'Deadlock'], true],
	'lock wait timeout'     => [['HY000', 1205, 'Lock wait timeout'], true],
	'record changed'        => [['HY000', 1020, 'Record has changed since last read'], true],
	'number as text'        => [['HY000', '1213', 'Deadlock'], true],
	'serialization failure' => [['40001', 1644, 'Serialization'], true],
	'syntax error'          => [['42000', 1064, 'Syntax'], false],
	'duplicate key'         => [['23000', 1062, 'Duplicate'], false],
	'no driver detail'      => [[], false],
]);

it('reads the SQLSTATE from the exception code when PDO gives no error detail', function () {
	$error = new class ('database error') extends PDOException {
		public function __construct(string $message) {
			parent::__construct($message);
			$this->code = '40001';
		}
	};

	expect(api_queue_is_transient_error($error))->toBeTrue()
		->and(api_queue_is_transient_error(new PDOException('database error', 40001)))->toBeTrue()
		->and(api_queue_is_transient_error(new RuntimeException('database error', 1213)))->toBeFalse()
		->and(api_queue_is_transient_error(new RuntimeException('database error', 40001)))->toBeFalse();
});

it('waits a jittered, growing and capped delay between retries', function (int $attempt, int $minimum, int $maximum) {
	expect(api_queue_retry_delay($attempt, static fn (int $low, int $high) : int => $low))->toBe($minimum)
		->and(api_queue_retry_delay($attempt, static fn (int $low, int $high) : int => $high))->toBe($maximum)
		->and(api_queue_retry_delay($attempt))->toBeGreaterThanOrEqual($minimum)->toBeLessThanOrEqual($maximum);
})->with([
	'first retry'  => [1, 10000, 20000],
	'second retry' => [2, 20000, 40000],
	'fourth retry' => [4, 80000, 160000],
	'capped'       => [8, 500000, 1000000],
	'far past cap' => [60, 500000, 1000000],
	'no attempt'   => [0, 10000, 20000],
]);

it('sleeps through the injected sleeper or the real clock', function () {
	$slept = [];
	$GLOBALS['cacti_queue_sleeper'] = static function (int $microseconds) use (&$slept) : void {
		$slept[] = $microseconds;
	};
	api_queue_sleep(5);
	unset($GLOBALS['cacti_queue_sleeper']);

	$started = hrtime(true);
	api_queue_sleep(1000);

	expect($slept)->toBe([5])
		->and(hrtime(true) - $started)->toBeGreaterThanOrEqual(1000000);
});

it('reads the time from the injected clock or the system clock', function () {
	$GLOBALS['cacti_queue_clock'] = static fn () : int => 42;
	expect(api_queue_time())->toBe(42);

	unset($GLOBALS['cacti_queue_clock']);
	expect(api_queue_time())->toBeGreaterThanOrEqual(time() - 1)->toBeLessThanOrEqual(time());
});

it('requires an open Cacti database connection for the database transport', function () {
	$saved = $GLOBALS['database_sessions'] ?? null;
	$GLOBALS['database_sessions'] = [];

	try {
		expect(fn () => api_queue_connection())->toThrow(RuntimeException::class, 'No Cacti database connection is open.');
	} finally {
		$GLOBALS['database_sessions'] = $saved;
	}
});

it('writes single-line queue log entries through cacti_log by default', function () {
	require_once dirname(__DIR__, 4) . '/lib/functions.php';
	unset($GLOBALS['cacti_queue_log_writer']);

	expect(fn () => api_queue_log("line one\nline two"))->not->toThrow(Throwable::class);
});

it('has no Composer dependency and is not loaded on every page', function () {
	$root = dirname(__DIR__, 4);

	expect(file_get_contents("$root/lib/api_queue.php"))->not->toContain('Symfony\\')
		->and(file_get_contents("$root/include/global.php"))->not->toContain('api_queue.php');
});

it('validates message payloads when a generic message is built', function () {
	expect(fn () => new CactiQueueMessage('reports.generate', ['value' => NAN]))->toThrow(InvalidArgumentException::class, 'JSON-compatible')
		->and(fn () => CactiQueueMessage::fromQueuePayload(['payload' => []]))->toThrow(InvalidArgumentException::class, 'Stored generic queue message is invalid.')
		->and(fn () => CactiQueueMessage::fromQueuePayload(['topic' => 'reports.generate']))->toThrow(InvalidArgumentException::class, 'Stored generic queue message is invalid.');
});

it('clamps every delivery policy bound exactly', function (int $priority, int $attempts, int $expected_priority, int $expected_attempts) {
	$stamp = new CactiQueueStamp('reports', $priority, $attempts);

	expect([$stamp->priority(), $stamp->maxAttempts()])->toBe([$expected_priority, $expected_attempts]);
})->with([
	'lowest'       => [0, 1, 0, 1],
	'below lowest' => [-1, 0, 0, 1],
	'highest'      => [100, 100, 100, 100],
	'over highest' => [101, 101, 100, 100],
]);

it('accepts a 255 byte correlation identifier and refuses 256 bytes', function () {
	expect((new CactiQueueStamp('reports', correlation_id: str_repeat('x', 255)))->correlationId())->toHaveLength(255)
		->and(fn () => new CactiQueueStamp('reports', correlation_id: str_repeat('x', 256)))->toThrow(LengthException::class)
		->and(api_queue_metadata_value(['id' => str_repeat('x', 255)], 'id'))->toHaveLength(255)
		->and(api_queue_metadata_value([], 'id'))->toBe('')
		->and(fn () => api_queue_metadata_value(['id' => str_repeat('x', 256)], 'id'))->toThrow(LengthException::class, 'Queue id exceeds the 255 byte limit.');
});

it('never reports a negative redelivery count', function () {
	expect((new CactiQueueReceiptStamp(1, 'token', 0))->redeliveryCount())->toBe(0);
});

it('accepts a body exactly at the payload limit', function () {
	expect(fn () => api_queue_validate_payload_size(str_repeat('x', 1024), 1024))->not->toThrow(LengthException::class)
		->and(fn () => api_queue_validate_payload_size(str_repeat('x', 1025), 1024))->toThrow(LengthException::class, 'Queue payload exceeds the 1024 byte limit.');
});

it('decodes stored JSON up to 511 levels deep and no deeper', function () {
	$nest = static fn (int $levels) : string => str_repeat('[', $levels) . '1' . str_repeat(']', $levels);
	$body = static fn (int $levels) : string => '{"topic":"reports.generate","payload":' . $nest($levels - 1) . '}';
	$decode = static fn (string $body, ?string $policy = null) : CactiQueueEnvelope => (new CactiQueueSerializer())->decode(['body' => $body, 'headers' => ['type' => CactiQueueMessage::class] + ($policy === null ? [] : ['cacti_queue' => $policy])]);
	$policy = static fn (int $levels) : string => '{"queue":"reports","priority":50,"max_attempts":5,"correlation_id":"","max_payload_bytes":262144,"x":' . $nest($levels - 1) . '}';

	expect($decode($body(511))->getMessage())->toBeInstanceOf(CactiQueueMessage::class)
		->and(fn () => $decode($body(512)))->toThrow(CactiQueueMessageException::class)
		->and($decode('{"topic":"reports.generate","payload":[]}', $policy(511))->last(CactiQueueStamp::class)->queue())->toBe('reports')
		->and(fn () => $decode('{"topic":"reports.generate","payload":[]}', $policy(512)))->toThrow(CactiQueueMessageException::class)
		->and(api_queue_json_decode($nest(511)))->toBeArray()
		->and(fn () => api_queue_json_decode($nest(512)))->toThrow(RuntimeException::class, 'not valid JSON');
});

it('refuses a policy header with any field of the wrong type', function (string $field, mixed $value) {
	$policy = ['queue' => 'reports', 'priority' => 50, 'max_attempts' => 5, 'correlation_id' => '', 'max_payload_bytes' => 262144];
	$policy[$field] = $value;

	expect(fn () => (new CactiQueueSerializer())->decode(['body' => '{"topic":"reports.generate","payload":[]}', 'headers' => ['type' => CactiQueueMessage::class, 'cacti_queue' => json_encode($policy)]]))
		->toThrow(CactiQueueMessageException::class);
})->with([
	'queue'             => ['queue', 5],
	'priority'          => ['priority', '50'],
	'max_attempts'      => ['max_attempts', '5'],
	'correlation_id'    => ['correlation_id', 5],
	'max_payload_bytes' => ['max_payload_bytes', '262144'],
	'list'              => ['queue', null],
]);

it('reports decoding and encoding failures with exception code 0', function () {
	$codes = [];

	foreach ([
		static fn () => (new CactiQueueSerializer())->decode(['body' => '{', 'headers' => ['type' => CactiQueueMessage::class]]),
		static fn () => api_queue_json_encode(["\xB1\x31"]),
		static fn () => api_queue_json_decode('{'),
	] as $failure) {
		try {
			$failure();
		} catch (Throwable $e) {
			$codes[] = $e->getCode();
		}
	}

	expect($codes)->toBe([0, 0, 0]);
});

it('validates JSON data before encoding it', function () {
	expect(fn () => api_queue_json_encode(['value' => new stdClass()]))->toThrow(InvalidArgumentException::class, 'JSON-compatible')
		->and(fn () => api_queue_validate_json_value([['ok'], new stdClass()]))->toThrow(InvalidArgumentException::class, 'JSON-compatible')
		->and(fn () => api_queue_validate_json_value([[new stdClass()], 'ok']))->toThrow(InvalidArgumentException::class, 'JSON-compatible');
});

it('accepts data nested 512 arrays deep and refuses 513', function () {
	$nest = static function (int $levels) : array {
		$value = [];

		for ($level = 1; $level < $levels; $level++) {
			$value = [$value];
		}

		return $value;
	};

	expect(fn () => api_queue_validate_json_value($nest(512)))->not->toThrow(InvalidArgumentException::class)
		->and(fn () => api_queue_validate_json_value($nest(513)))->toThrow(InvalidArgumentException::class, 'maximum JSON depth');
});

it('cuts a failure reason to 65535 bytes from its start', function () {
	$reason = 'A' . str_repeat('b', 70000);
	$cut    = api_queue_limit_error($reason);

	expect(strlen($cut))->toBe(65535)
		->and($cut[0])->toBe('A');
});

it('validates names against the length allowed for their kind', function () {
	$name = static fn (int $length) : string => 'a' . str_repeat('b', $length - 1);

	expect(api_queue_name_valid($name(128), 'topic'))->toBeTrue()
		->and(api_queue_name_valid($name(129), 'topic'))->toBeFalse()
		->and(api_queue_name_valid($name(64), 'queue'))->toBeTrue()
		->and(api_queue_name_valid($name(65), 'queue'))->toBeFalse()
		->and(api_queue_name_valid($name(64), 'transport'))->toBeTrue()
		->and(api_queue_name_valid($name(65), 'transport'))->toBeFalse();
});

it('validates queue and transport names at every registration point', function () {
	expect(fn () => api_queue_register_transport('Bad Name', static fn () => null))->toThrow(InvalidArgumentException::class, "Invalid queue transport 'Bad Name'.")
		->and(fn () => api_queue_route('Bad Queue', 'database'))->toThrow(InvalidArgumentException::class, "Invalid queue queue 'Bad Queue'.")
		->and(fn () => api_queue_route('reports', 'Bad Name'))->toThrow(InvalidArgumentException::class, "Invalid queue transport 'Bad Name'.")
		->and(fn () => api_queue_transport('Bad Queue'))->toThrow(InvalidArgumentException::class, "Invalid queue queue 'Bad Queue'.");
});

it('rebuilds a corrupted transport cache and refuses a transport factory that cannot be called', function () {
	$GLOBALS['cacti_queue_transport_instances'] = 'corrupted';

	expect(api_queue_transport('reports'))->toBe($this->transport);

	$GLOBALS['cacti_queue_test_hooks']['queue_transports'] = static fn (array $factories) : array => ['broken' => 'not a function'] + $factories;
	api_queue_route('other', 'broken');

	expect(fn () => api_queue_transport('other'))->toThrow(RuntimeException::class, "Queue transport 'broken' is not registered.");
});

it('routes a publish to the queue it names and uses the first topic segment otherwise', function () {
	$other = new CactiTestQueueTransport();
	api_queue_register_transport('other', static fn () => $other);
	api_queue_route('archive', 'other');
	api_queue_route('single', 'test');

	api_queue_publish('reports.generate', [], ['queue' => 'archive']);
	api_queue_publish('single', []);

	expect(api_queue_stamp($other->sent[0])->queue())->toBe('archive')
		->and(api_queue_stamp($this->transport->sent[0])->queue())->toBe('single')
		->and(api_queue_topic_queue('single'))->toBe('single');
});

it('names the queue after the first segment of a dotted topic', function () {
	expect(api_queue_topic_queue('reports.generate'))->toBe('reports')
		->and(api_queue_topic_queue('reports.generate.daily'))->toBe('reports')
		->and(api_queue_topic_queue('a.b'))->toBe('a');
});

it('adds a delay stamp only for a positive delay', function () {
	api_queue_publish('reports.generate', []);
	api_queue_publish('reports.generate', [], ['delay' => 0]);
	api_queue_publish('reports.generate', [], ['delay' => 1]);

	expect($this->transport->sent[0]->all(CactiQueueDelayStamp::class))->toBe([])
		->and($this->transport->sent[1]->all(CactiQueueDelayStamp::class))->toBe([])
		->and($this->transport->sent[2]->last(CactiQueueDelayStamp::class)->seconds())->toBe(1)
		->and(api_queue_stamp($this->transport->sent[0])->correlationId())->toBe('');
});

it('dispatches a message that is not a queue message contract to its class handler', function () {
	$handled                                               = [];
	$handler                                             = static function (ArrayObject $message) use (&$handled) : void {
		$handled[] = $message->getArrayCopy();
	};
	$GLOBALS['cacti_queue_test_hooks']['queue_handlers'] = static fn (array $handlers) : array => $handlers + [ArrayObject::class => $handler];

	api_queue_dispatch(new CactiQueueEnvelope(new ArrayObject(['a' => 1]), [new CactiQueueStamp('reports')]));

	expect($handled)->toBe([['a' => 1]])
		->and(fn () => api_queue_dispatch(new CactiQueueEnvelope(new ArrayIterator([]), [new CactiQueueStamp('reports')])))
		->toThrow(CactiQueueNoHandlerException::class, 'No queue handler is registered for ArrayIterator.')
		->and(fn () => api_queue_dispatch(new CactiQueueEnvelope(new CactiQueueMessage('reports.unknown', []), [new CactiQueueStamp('reports')])))
		->toThrow(CactiQueueNoHandlerException::class, 'No queue handler is registered for reports.unknown.');
});

it('reads numeric settings strictly and clamps them exactly', function (string $setting, string $value, int $expected) {
	$GLOBALS['cacti_queue_test_settings'][$setting] = $value;

	$readers = [
		'queue_lease_seconds'            => 'api_queue_lease_seconds',
		'queue_max_payload_bytes'        => 'api_queue_payload_limit',
		'queue_completed_retention_days' => 'api_queue_completed_retention_days',
	];
	$read = $readers[$setting]();

	expect($read)->toBe($expected);
})->with([
	'lease not a number'       => ['queue_lease_seconds', 'abc', 3600],
	'lease one second'         => ['queue_lease_seconds', '1', 30],
	'lease thirty seconds'     => ['queue_lease_seconds', '30', 30],
	'lease one day'            => ['queue_lease_seconds', '86400', 86400],
	'lease over one day'       => ['queue_lease_seconds', '86401', 86400],
	'payload not a number'     => ['queue_max_payload_bytes', 'abc', 262144],
	'payload one byte'         => ['queue_max_payload_bytes', '1', 1024],
	'payload minimum'          => ['queue_max_payload_bytes', '1024', 1024],
	'payload maximum'          => ['queue_max_payload_bytes', '67108864', 67108864],
	'payload over maximum'     => ['queue_max_payload_bytes', '67108865', 67108864],
	'retention not a number'   => ['queue_completed_retention_days', 'abc', 7],
	'retention unset'          => ['queue_completed_retention_days', '', 7],
	'retention one day'        => ['queue_completed_retention_days', '1', 1],
]);

it('treats a configured transport route only when it names a valid transport', function () {
	unset($GLOBALS['cacti_queue_transport_routes']['reports']);
	$GLOBALS['cacti_queue_test_settings'] = ['queue_transport_routes' => '{"reports":"Bad Name","list":["x"]}', 'queue_default_transport' => 'fallback'];

	expect(api_queue_transport_name('reports'))->toBe('fallback')
		->and(api_queue_transport_name('list'))->toBe('fallback')
		->and(api_queue_transport_name('absent'))->toBe('fallback');
});

it('does not idle after a poll that delivered or failed to decode a message', function () {
	api_queue_register_handler('reports.generate', static function () : void {
	});
	$receiver = new class implements CactiQueueReceiverInterface {
		public int $polls = 0;

		public function get() : iterable {
			$this->polls++;

			if ($this->polls === 1) {
				return [new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [new CactiQueueStamp('reports')])];
			}

			if ($this->polls === 2) {
				throw new CactiQueueMessageException('poison');
			}

			return [];
		}

		public function ack(CactiQueueEnvelope $envelope) : void {
		}

		public function reject(CactiQueueEnvelope $envelope) : void {
		}
	};
	$GLOBALS['cacti_queue_test_now'] = 1000;
	$GLOBALS['cacti_queue_clock']    = static fn () : int => $GLOBALS['cacti_queue_test_now'];
	$GLOBALS['cacti_queue_sleeper']  = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_now'] += intdiv($microseconds, 1000000);
	};

	(new CactiQueueWorker($receiver))->run(false, 1, 1);

	// The two busy polls do not wait; the third poll's idle wait ends the run after a fourth poll.
	expect($receiver->polls)->toBe(4);
});

it('reads settings and writes the log through Cacti when no test double is installed', function () {
	require_once dirname(__DIR__, 4) . '/lib/functions.php';
	unset($GLOBALS['cacti_queue_config_reader'], $GLOBALS['cacti_queue_log_writer']);
	$log     = tempnam(sys_get_temp_dir(), 'queue-log-');
	$options = $GLOBALS['config']['config_options_array'] ?? null;

	$GLOBALS['config']['config_options_array'] = ['queue_probe' => 'seven', 'log_destination' => 1, 'log_verbosity' => 2, 'path_cactilog' => $log];

	try {
		ob_start();
		api_queue_log("line one\nline two");
		$printed = (string) ob_get_clean();
		$setting = api_queue_config_option('queue_probe');
		$written = (string) file_get_contents($log);
	} finally {
		$GLOBALS['config']['config_options_array'] = $options;
		unlink($log);
	}

	expect($setting)->toBe('seven')
		->and($printed)->toBe('')
		->and($written)->toContain('QUEUE line one line two');
});

it('reads non-numeric publish options as zero', function () {
	api_queue_publish('reports.generate', [], ['priority' => 'high', 'max_attempts' => 'many', 'delay' => 'soon', 'max_payload_bytes' => 'big']);

	$stamp = api_queue_stamp($this->transport->sent[0]);

	expect([$stamp->priority(), $stamp->maxAttempts(), $stamp->maxPayloadBytes()])->toBe([0, 1, 1024])
		->and($this->transport->sent[0]->all(CactiQueueDelayStamp::class))->toBe([]);
});

it('validates the queue name before resolving any transport for it', function () {
	$GLOBALS['cacti_queue_test_settings']['queue_default_transport'] = 'test';

	expect(fn () => api_queue_transport('Bad Queue'))->toThrow(InvalidArgumentException::class, "Invalid queue queue 'Bad Queue'.");
});

it('reports excessive depth before any other problem in the deepest branch', function () {
	$deep = [];

	for ($level = 0; $level < 600; $level++) {
		$deep = [$deep];
	}

	expect(fn () => api_queue_validate_json_value([NAN, $deep]))->toThrow(InvalidArgumentException::class, 'Queue data exceeds the maximum JSON depth.');
});

it('validates nested data without raising warnings', function () {
	$warnings = [];
	set_error_handler(static function (int $level, string $message) use (&$warnings) : bool {
		$warnings[] = $message;

		return true;
	});

	try {
		api_queue_validate_json_value(['a' => [1, 2]]);
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe([]);
});

it('refuses a queue or correlation identifier option that is not a scalar', function (string $option) {
	expect(fn () => api_queue_publish('reports.generate', [], [$option => ['x']]))
		->toThrow(InvalidArgumentException::class, "Queue option $option must be a scalar value.")
		->and($this->transport->sent)->toBe([]);
})->with(['queue', 'correlation_id']);

it('reads scalar queue and correlation identifier options as strings', function () {
	api_queue_publish('reports.generate', [], ['correlation_id' => 7]);

	expect(api_queue_stamp($this->transport->sent[0])->correlationId())->toBe('7')
		->and(api_queue_option_string([], 'queue', 'reports'))->toBe('reports')
		->and(api_queue_option_string(['queue' => 5], 'queue', 'reports'))->toBe('5');
});

it('logs a busy database on the final poll before the worker stops', function () {
	$once           = new CactiTestReapingReceiver();
	$once->failures = 1;
	(new CactiQueueWorker($once))->run(true);

	$stopping           = new CactiTestReapingReceiver();
	$stopping->failures = 1;
	$worker             = new CactiQueueWorker($stopping);
	$stopping->onPoll   = static function () use ($worker) : void {
		$worker->stop();
	};
	$worker->run(false, 1, 0);

	$GLOBALS['cacti_queue_test_now'] = 1000;
	$GLOBALS['cacti_queue_clock']    = static fn () : int => $GLOBALS['cacti_queue_test_now'];
	$late                            = new CactiTestReapingReceiver();
	$late->failures                  = 1;
	$late->onPoll                    = static function () : void {
		$GLOBALS['cacti_queue_test_now'] = 1005;
	};
	(new CactiQueueWorker($late))->run(false, 1, 5);

	expect($GLOBALS['cacti_queue_test_log'])->toBe([
		'Queue database is busy: database busy',
		'Queue database is busy: database busy',
		'Queue database is busy: database busy',
	]);
});

/**
 * Clear the queue API's process globals so each test starts from defaults.
 *
 * @return void
 */
function queue_api_test_reset_runtime() : void {
	unset(
		$GLOBALS['cacti_queue_transport_factories'],
		$GLOBALS['cacti_queue_transport_instances'],
		$GLOBALS['cacti_queue_transport_routes'],
		$GLOBALS['cacti_queue_send_bus'],
		$GLOBALS['cacti_queue_active_envelopes'],
		$GLOBALS['cacti_queue_test_settings'],
		$GLOBALS['cacti_queue_test_hooks'],
		$GLOBALS['cacti_queue_config_reader'],
		$GLOBALS['cacti_queue_hook_provider'],
		$GLOBALS['cacti_queue_handlers'],
		$GLOBALS['cacti_queue_message_classes'],
		$GLOBALS['cacti_queue_route_errors'],
		$GLOBALS['cacti_queue_lease_seconds'],
		$GLOBALS['cacti_queue_log_writer'],
		$GLOBALS['cacti_queue_test_log'],
		$GLOBALS['cacti_queue_sleeper'],
		$GLOBALS['cacti_queue_clock'],
		$GLOBALS['cacti_queue_test_now']
	);
}

afterEach(function () : void {
	$this->restoreGlobals();
});
