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

/*
 * The queue API is self-contained PHP with no Composer dependency, so any
 * caller can require it without the vendor tree being current. It reads
 * settings, runs plugin hooks and logs through Cacti, so load it after
 * include/global.php (cli_check.php does), and only where it is used;
 * include/global.php deliberately does not load it.
 */

/**
 * A message that can be stored on a queue. Implementations must round trip
 * through JSON-compatible arrays; executable callbacks are never queued.
 */
interface CactiQueueMessageInterface {
	/**
	 * Return the routing topic of this message.
	 *
	 * @return string The topic, for example 'reports.generate'
	 */
	public function queueTopic() : string;

	/**
	 * Return the JSON-compatible data that represents this message.
	 *
	 * @return array The payload that will be stored on the queue
	 */
	public function toQueuePayload() : array;

	/**
	 * Rebuild a message from the data returned by toQueuePayload().
	 *
	 * @param array $payload The decoded queue payload
	 *
	 * @return static The rebuilt message
	 */
	public static function fromQueuePayload(array $payload) : static;
}

/**
 * The generic message used by api_queue_publish(): a topic plus JSON data.
 */
final class CactiQueueMessage implements CactiQueueMessageInterface {
	/**
	 * @param string $topic   The routing topic
	 * @param array  $payload JSON-compatible message data
	 */
	public function __construct(private string $topic, private array $payload) {
		api_queue_validate_name($topic, 'topic');
		api_queue_validate_json_value($payload);
	}

	/**
	 * @return string The routing topic
	 */
	public function queueTopic() : string {
		return $this->topic;
	}

	/**
	 * @return array The message data supplied by the producer
	 */
	public function payload() : array {
		return $this->payload;
	}

	/**
	 * @return array The stored representation of this message
	 */
	public function toQueuePayload() : array {
		return ['topic' => $this->topic, 'payload' => $this->payload];
	}

	/**
	 * @param array $payload The stored representation of a generic message
	 *
	 * @return static The rebuilt message
	 */
	public static function fromQueuePayload(array $payload) : static {
		if (!is_string($payload['topic'] ?? null) || !is_array($payload['payload'] ?? null)) {
			throw new InvalidArgumentException('Stored generic queue message is invalid.');
		}

		return new static($payload['topic'], $payload['payload']);
	}
}

/**
 * Marker for delivery metadata attached to a CactiQueueEnvelope.
 */
interface CactiQueueStampInterface {
}

/**
 * An immutable message plus the delivery metadata (stamps) that travel with it.
 */
final class CactiQueueEnvelope {
	/** @var array<class-string, list<CactiQueueStampInterface>> */
	private array $stamps = [];

	/**
	 * @param object                     $message The queued message
	 * @param CactiQueueStampInterface[] $stamps  Initial delivery metadata
	 */
	public function __construct(private object $message, array $stamps = []) {
		foreach ($stamps as $stamp) {
			$this->stamps[$stamp::class][] = $stamp;
		}
	}

	/**
	 * @return object The queued message
	 */
	public function getMessage() : object {
		return $this->message;
	}

	/**
	 * Return a copy of this envelope with additional stamps.
	 *
	 * @param CactiQueueStampInterface ...$stamps The stamps to add
	 *
	 * @return self The new envelope
	 */
	public function with(CactiQueueStampInterface ...$stamps) : self {
		$copy = clone $this;

		foreach ($stamps as $stamp) {
			$copy->stamps[$stamp::class][] = $stamp;
		}

		return $copy;
	}

	/**
	 * Return a copy of this envelope without any stamp of the given class.
	 *
	 * @param string $class The stamp class to remove
	 *
	 * @return self The new envelope
	 */
	public function withoutAll(string $class) : self {
		$copy = clone $this;
		unset($copy->stamps[$class]);

		return $copy;
	}

	/**
	 * Return the most recently added stamp of the given class.
	 *
	 * @template T of CactiQueueStampInterface
	 *
	 * @param class-string<T> $class The stamp class to find
	 *
	 * @return T|null The stamp, or null when none is attached
	 */
	public function last(string $class) : ?CactiQueueStampInterface {
		/** @var list<T> $stamps */
		$stamps = $this->stamps[$class] ?? [];

		return $stamps ? $stamps[array_key_last($stamps)] : null;
	}

	/**
	 * Return the stamps of one class in the order they were added, or every
	 * stamp grouped by class when no class is given.
	 *
	 * @template T of CactiQueueStampInterface
	 *
	 * @param class-string<T>|null $class The stamp class to list, or null for all stamps
	 *
	 * @return ($class is null ? list<CactiQueueStampInterface> : list<T>) The stamps
	 */
	public function all(?string $class = null) : array {
		if ($class !== null) {
			return $this->stamps[$class] ?? [];
		}

		return $this->stamps === [] ? [] : array_merge(...array_values($this->stamps));
	}
}

/**
 * Delivery policy: target queue, priority, retry bound and payload limit.
 */
final class CactiQueueStamp implements CactiQueueStampInterface {
	/**
	 * @param string $queue             The queue name
	 * @param int    $priority          0 (first) to 100 (last)
	 * @param int    $max_attempts      Deliveries before the message is dead-lettered, 1 to 100
	 * @param string $correlation_id    Optional caller identifier, at most 255 bytes
	 * @param int    $max_payload_bytes Largest encoded body accepted, at least 1024
	 */
	public function __construct(
		private string $queue,
		private int $priority = 50,
		private int $max_attempts = 5,
		private string $correlation_id = '',
		private int $max_payload_bytes = 262144
	) {
		api_queue_validate_name($queue, 'queue');
		$this->priority          = min(100, max(0, $priority));
		$this->max_attempts      = min(100, max(1, $max_attempts));
		$this->max_payload_bytes = max(1024, $max_payload_bytes);

		if (strlen($correlation_id) > 255) {
			throw new LengthException('Queue correlation_id exceeds the 255 byte limit.');
		}
	}

	/**
	 * @return string The queue name
	 */
	public function queue() : string {
		return $this->queue;
	}

	/**
	 * @return int The clamped priority
	 */
	public function priority() : int {
		return $this->priority;
	}

	/**
	 * @return int The clamped delivery attempt bound
	 */
	public function maxAttempts() : int {
		return $this->max_attempts;
	}

	/**
	 * @return string The caller supplied correlation identifier
	 */
	public function correlationId() : string {
		return $this->correlation_id;
	}

	/**
	 * @return int The largest encoded body accepted for this message
	 */
	public function maxPayloadBytes() : int {
		return $this->max_payload_bytes;
	}
}

/**
 * Requests delayed delivery.
 */
final class CactiQueueDelayStamp implements CactiQueueStampInterface {
	/**
	 * @param int $seconds Seconds before the message becomes deliverable, 0 to one year
	 */
	public function __construct(private int $seconds) {
		$this->seconds = min(31536000, max(0, $seconds));
	}

	/**
	 * @return int The clamped delay in seconds
	 */
	public function seconds() : int {
		return $this->seconds;
	}
}

/**
 * The identifier a transport assigned to a stored message.
 */
final class CactiQueueMessageIdStamp implements CactiQueueStampInterface {
	/**
	 * @param string $id The transport message identifier
	 */
	public function __construct(private string $id) {
	}

	/**
	 * @return string The transport message identifier
	 */
	public function id() : string {
		return $this->id;
	}
}

/**
 * Proof of a database reservation. Only the holder of the token can settle it.
 */
final class CactiQueueReceiptStamp implements CactiQueueStampInterface {
	/**
	 * @param int    $id      The queue_messages row id
	 * @param string $token   The reservation token written by the claim
	 * @param int    $attempt The delivery attempt, starting at 1
	 */
	public function __construct(private int $id, private string $token, private int $attempt) {
	}

	/**
	 * @return int The queue_messages row id
	 */
	public function id() : int {
		return $this->id;
	}

	/**
	 * @return string The reservation token
	 */
	public function token() : string {
		return $this->token;
	}

	/**
	 * @return int The delivery attempt, starting at 1
	 */
	public function attempt() : int {
		return $this->attempt;
	}

	/**
	 * @return int How many times this message was delivered before this attempt
	 */
	public function redeliveryCount() : int {
		return max(0, $this->attempt - 1);
	}
}

/**
 * The reason a handler failed, recorded when the delivery is rejected.
 */
final class CactiQueueFailureStamp implements CactiQueueStampInterface {
	/**
	 * @param string   $reason      The failure description
	 * @param bool     $retryable   Whether another delivery could succeed
	 * @param int|null $retry_delay Explicit retry delay in seconds
	 */
	public function __construct(private string $reason, public readonly bool $retryable = true, public readonly ?int $retry_delay = null) {
	}

	/**
	 * @return string The failure description
	 */
	public function reason() : string {
		return $this->reason;
	}
}

/**
 * A received message was not delivered because it could not be decoded.
 */
interface CactiQueueDecodeExceptionInterface extends Throwable {
}

/**
 * A stored or received message could not be decoded and was not delivered.
 */
final class CactiQueueMessageException extends RuntimeException implements CactiQueueDecodeExceptionInterface {
}

/**
 * A received message names a well-formed class that this process has not
 * registered (or cannot load). Another worker, or this one after its
 * plugins load, may know it, so the delivery is retried rather than dead.
 */
final class CactiQueueUnregisteredMessageException extends RuntimeException implements CactiQueueDecodeExceptionInterface {
}

/**
 * A reservation expired or was reclaimed before the holder settled it.
 */
final class CactiQueueStaleReceiptException extends RuntimeException {
}

/**
 * No handler is registered for a received message.
 */
final class CactiQueueNoHandlerException extends RuntimeException {
}

/**
 * A database lock conflict (deadlock, lock wait timeout or serialization
 * failure) outlasted the transport's retries, or happened inside a
 * transaction the caller opened. The queue operation itself made no change
 * and can be tried again later; a caller's own transaction may have been
 * rolled back (deadlock) or left open (lock wait timeout).
 */
final class CactiQueueTransientException extends RuntimeException {
}

/**
 * The consuming side of a queue: claim deliveries, then settle each one.
 */
interface CactiQueueReceiverInterface {
	/**
	 * Claim the next deliverable messages.
	 *
	 * @return iterable<CactiQueueEnvelope> Zero or more reserved deliveries
	 */
	public function get() : iterable;

	/**
	 * Mark a delivery as successfully handled.
	 *
	 * @param CactiQueueEnvelope $envelope A delivery returned by get()
	 *
	 * @return void
	 */
	public function ack(CactiQueueEnvelope $envelope) : void;

	/**
	 * Return a failed delivery for retry with backoff, or dead-letter it once
	 * its attempts are exhausted.
	 *
	 * @param CactiQueueEnvelope $envelope A delivery returned by get()
	 *
	 * @return void
	 */
	public function reject(CactiQueueEnvelope $envelope) : void;
}

/**
 * A complete queue transport. Provider plugins implement this interface.
 */
interface CactiQueueTransportInterface extends CactiQueueReceiverInterface {
	/**
	 * Durably store a message.
	 *
	 * @param CactiQueueEnvelope $envelope The message and its CactiQueueStamp
	 *
	 * @return CactiQueueEnvelope The envelope with a CactiQueueMessageIdStamp
	 */
	public function send(CactiQueueEnvelope $envelope) : CactiQueueEnvelope;
}

/**
 * Optional transport capability: extend a reservation for a long handler.
 */
interface CactiQueueLeaseAwareTransportInterface {
	/**
	 * @param CactiQueueEnvelope $envelope      The delivery being handled
	 * @param int                $lease_seconds The new lease length
	 *
	 * @return void
	 */
	public function touch(CactiQueueEnvelope $envelope, int $lease_seconds) : void;
}

/**
 * Optional transport capability: return expired reservations to the queue.
 * CactiQueueWorker calls it on a timer, and poller maintenance calls it for
 * the database transport, so claiming a message never has to.
 */
interface CactiQueueLeaseReaperInterface {
	/**
	 * Release expired reservations that have attempts left and dead-letter
	 * the ones that do not.
	 *
	 * @param int $limit The most reservations to process in one call
	 *
	 * @return array{released: int, dead: int} Reservations changed, by outcome
	 */
	public function reapExpired(int $limit = 1000) : array;
}

/**
 * Optional transport capability used by cli/queue_admin.php.
 */
interface CactiQueueAdminTransportInterface {
	/**
	 * @return array Message counts by status
	 */
	public function health() : array;

	/**
	 * @param int $limit The maximum number of rows to return
	 *
	 * @return array The most recent dead-letter messages
	 */
	public function dead(int $limit = 50) : array;

	/**
	 * @param string $message_id The dead-letter message to make deliverable again
	 *
	 * @return void
	 */
	public function requeue(string $message_id) : void;

	/**
	 * @param int $completed_days Retention for completed messages
	 * @param int $dead_days      Retention for dead-letter messages
	 *
	 * @return array Rows removed by status
	 */
	public function purge(int $completed_days, int $dead_days) : array;
}

/**
 * Converts envelopes to and from the body/headers form a transport stores.
 */
interface CactiQueueSerializerInterface {
	/**
	 * @param array $encodedEnvelope ['body' => string, 'headers' => array]
	 *
	 * @return CactiQueueEnvelope The decoded envelope
	 */
	public function decode(array $encodedEnvelope) : CactiQueueEnvelope;

	/**
	 * @param CactiQueueEnvelope $envelope The envelope to encode
	 *
	 * @return array ['body' => string, 'headers' => array]
	 */
	public function encode(CactiQueueEnvelope $envelope) : array;
}

/**
 * Reject a body larger than the limit.
 *
 * @param string $body  The encoded body
 * @param int    $limit The byte limit
 *
 * @return void
 */
function api_queue_validate_payload_size(string $body, int $limit) : void {
	if (strlen($body) > $limit) {
		throw new LengthException("Queue payload exceeds the $limit byte limit.");
	}
}

/**
 * Check that a string is syntactically a PHP class name.
 *
 * @param string $name The candidate class name
 *
 * @return bool True when the name is well formed
 */
function api_queue_class_name_valid(string $name) : bool {
	return preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $name) === 1;
}

/**
 * Broker headers are untrusted. Only the built-in message and classes
 * registered through api_queue_register_message_class() or as a handler
 * target qualify. A broker-supplied name is compared with the registered
 * names exactly before anything is loaded, so only a name a plugin
 * registered can ever reach an autoloader.
 *
 * @param string $type A well-formed class name
 *
 * @return bool True for the built-in message or an exactly registered class
 */
function api_queue_message_type_registered(string $type) : bool {
	if ($type === CactiQueueMessage::class || in_array($type, api_queue_message_classes(), true)) {
		return true;
	}

	// A queue_handlers hook key is a class only when that class is already
	// loaded; a topic key such as 'reports' must never reach an autoloader.
	return array_key_exists($type, api_queue_handlers()) && class_exists($type, false);
}

/**
 * Check a received message type and say why it cannot be decoded.
 *
 * @param mixed $type The type header
 *
 * @return void
 */
function api_queue_require_message_type(mixed $type) : void {
	if (!is_string($type) || !api_queue_class_name_valid($type)) {
		throw new CactiQueueMessageException('Stored queue message type is not allowed.');
	}

	if (!api_queue_message_type_registered($type) || !class_exists($type)) {
		throw new CactiQueueUnregisteredMessageException("Queue message type '$type' is not registered in this process.");
	}

	if (!is_subclass_of($type, CactiQueueMessageInterface::class)) {
		throw new CactiQueueMessageException('Stored queue message type is not allowed.');
	}
}

/**
 * Safe JSON serializer: broker data cannot instantiate arbitrary classes.
 */
final class CactiQueueSerializer implements CactiQueueSerializerInterface {
	/**
	 * @param array $encodedEnvelope ['body' => string, 'headers' => array]
	 *
	 * @return CactiQueueEnvelope The decoded envelope
	 */
	public function decode(array $encodedEnvelope) : CactiQueueEnvelope {
		$type = $encodedEnvelope['headers']['type'] ?? null;
		$body = array_key_exists('body', $encodedEnvelope) ? $encodedEnvelope['body'] : null;

		if (!is_string($body)) {
			throw new CactiQueueMessageException('Stored queue message type is not allowed.');
		}

		api_queue_require_message_type($type);

		try {
			// The consumer decides how much it will parse; a message header can lower this limit but never raise it.
			api_queue_validate_payload_size($body, api_queue_payload_limit());

			$payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

			if (!is_array($payload)) {
				throw new UnexpectedValueException('Message body must be an object or array.');
			}

			$envelope = new CactiQueueEnvelope($type::fromQueuePayload($payload));
			$metadata = $encodedEnvelope['headers']['cacti_queue'] ?? null;

			if ($metadata !== null) {
				if (!is_string($metadata)) {
					throw new UnexpectedValueException('Queue policy header must be JSON.');
				}

				$policy = json_decode($metadata, true, 512, JSON_THROW_ON_ERROR);

				if (!is_array($policy)) {
					throw new UnexpectedValueException('Queue policy header is invalid.');
				}

				if (!is_string($policy['queue'] ?? null) ||
					!is_int($policy['priority'] ?? null) || !is_int($policy['max_attempts'] ?? null) ||
					!is_string($policy['correlation_id'] ?? null) || !is_int($policy['max_payload_bytes'] ?? null)) {
					throw new UnexpectedValueException('Queue policy header is invalid.');
				}

				$stamp = new CactiQueueStamp($policy['queue'], $policy['priority'], $policy['max_attempts'],
					$policy['correlation_id'], $policy['max_payload_bytes']);
				api_queue_validate_payload_size($body, $stamp->maxPayloadBytes());
				$envelope = $envelope->with($stamp);
			}

			return $envelope;
		} catch (Throwable $e) {
			throw new CactiQueueMessageException('Stored queue message could not be decoded.', 0, $e);
		}
	}

	/**
	 * @param CactiQueueEnvelope $envelope The envelope to encode
	 *
	 * @return array ['body' => string, 'headers' => array]
	 */
	public function encode(CactiQueueEnvelope $envelope) : array {
		$message = $envelope->getMessage();

		if (!$message instanceof CactiQueueMessageInterface) {
			throw new InvalidArgumentException('Queued messages must implement CactiQueueMessageInterface.');
		}

		$body    = api_queue_json_encode($message->toQueuePayload());
		$headers = ['type' => $message::class];
		$stamp   = $envelope->last(CactiQueueStamp::class);

		if ($stamp instanceof CactiQueueStamp) {
			api_queue_validate_payload_size($body, $stamp->maxPayloadBytes());
			$headers['cacti_queue'] = api_queue_json_encode([
				'queue'             => $stamp->queue(),
				'priority'          => $stamp->priority(),
				'max_attempts'      => $stamp->maxAttempts(),
				'correlation_id'    => $stamp->correlationId(),
				'max_payload_bytes' => $stamp->maxPayloadBytes(),
			]);
		}

		return ['body' => $body, 'headers' => $headers];
	}
}

/**
 * A handler can request a specific delay, still subject to the transport's
 * delay cap and the message's attempt limit.
 */
final class CactiQueueRecoverableException extends RuntimeException {
	/**
	 * @param string   $message     The failure description
	 * @param int|null $retry_delay Seconds until redelivery, or null for normal backoff
	 */
	public function __construct(string $message, public readonly ?int $retry_delay = null) {
		parent::__construct($message);
	}
}

/**
 * The handler cannot process this message, even if it is delivered again.
 */
final class CactiQueueUnrecoverableException extends RuntimeException {
}

/**
 * Backoff for failed deliveries. Database lock retries have a separate policy.
 */
final class CactiQueueRetryStrategy {
	/**
	 * @param int                        $delay      Seconds after the first failed delivery
	 * @param float                      $multiplier Growth factor per subsequent failure
	 * @param int                        $max_delay  Maximum delay in seconds, including jitter
	 * @param float                      $jitter     Fraction of the delay to vary in either direction
	 * @param Closure(int,int): int|null $random     Draw an integer between the inclusive bounds
	 */
	public function __construct(
		private int $delay = 2,
		private float $multiplier = 2.0,
		private int $max_delay = 3600,
		private float $jitter = 0.0,
		private ?Closure $random = null
	) {
		if ($delay < 0 || $max_delay < 0 || $max_delay > 31536000) {
			throw new InvalidArgumentException('Queue retry delays must be nonnegative and the cap cannot exceed one year.');
		}

		if (!is_finite($multiplier) || $multiplier < 1) {
			throw new InvalidArgumentException('Queue retry multiplier must be finite and at least one.');
		}

		if (!is_finite($jitter) || $jitter < 0 || $jitter > 1) {
			throw new InvalidArgumentException('Queue retry jitter must be between zero and one.');
		}
	}

	/**
	 * @param int      $attempt     Number of deliveries attempted, starting at one
	 * @param int|null $retry_delay An explicit delay bypasses backoff and jitter
	 *
	 * @return int Seconds until the message becomes available
	 */
	public function delay(int $attempt, ?int $retry_delay = null) : int {
		if ($retry_delay !== null) {
			return min($this->max_delay, max(0, $retry_delay));
		}

		// The initial delay is in whole seconds. Capping the growth first
		// also keeps an immediate retry at zero when the power overflows.
		$growth  = min($this->max_delay, $this->multiplier ** ($attempt - 1));
		$seconds = (int) round(min($this->delay * $growth, $this->max_delay));
		$spread  = (int) floor($seconds * $this->jitter);

		if ($spread === 0) {
			return $seconds;
		}

		$random = $this->random ?? random_int(...);

		return $random($seconds - $spread, min($this->max_delay, $seconds + $spread));
	}
}

/**
 * The built-in transport, backed by the queue_messages table.
 *
 * Claims and the lease reaper select with FOR UPDATE SKIP LOCKED inside a
 * transaction and then update by primary key, so concurrent workers each
 * take a different row and the reaper never waits on a row a worker holds.
 * SKIP LOCKED needs MariaDB 10.6 or MySQL 8.0.1; develop requires MariaDB
 * 10.11 or MySQL 8.4.
 *
 * Claims, settlements, renewals and the reaper run on the Cacti connection
 * through PDO directly and retry a bounded number of times after a deadlock,
 * a lock wait timeout or a serialization failure, then throw
 * CactiQueueTransientException.
 */
final class CactiDatabaseQueueTransport implements CactiQueueTransportInterface, CactiQueueLeaseAwareTransportInterface, CactiQueueLeaseReaperInterface, CactiQueueAdminTransportInterface {
	/** The size of the queue_messages.metadata BLOB column. */
	private const int METADATA_LIMIT = 65535;

	/** Tries of one database operation before a lock conflict is reported. */
	private const int ATTEMPTS = 5;

	private CactiQueueSerializerInterface $serializer;

	/**
	 * @param string                             $queue          The queue this transport serves
	 * @param int                                $lease_seconds  Reservation length for claimed messages
	 * @param CactiQueueSerializerInterface|null $serializer     Defaults to CactiQueueSerializer
	 * @param CactiQueueRetryStrategy            $retry_strategy Backoff for failed deliveries
	 */
	public function __construct(
		private string $queue,
		private int $lease_seconds = 3600,
		CactiQueueSerializerInterface|null $serializer = null,
		private CactiQueueRetryStrategy $retry_strategy = new CactiQueueRetryStrategy()
	) {
		api_queue_validate_name($queue, 'queue');
		$this->lease_seconds = max(1, $lease_seconds);
		$this->serializer    = $serializer !== null ? $serializer : new CactiQueueSerializer();
	}

	/**
	 * @param CactiQueueEnvelope $envelope The message and its CactiQueueStamp
	 *
	 * @return CactiQueueEnvelope The envelope with a CactiQueueMessageIdStamp
	 */
	public function send(CactiQueueEnvelope $envelope) : CactiQueueEnvelope {
		$stamp   = api_queue_stamp($envelope);
		$message = $envelope->getMessage();

		if ($stamp->queue() !== $this->queue) {
			throw new InvalidArgumentException("Message for queue '{$stamp->queue()}' cannot be sent through '{$this->queue}'.");
		}

		// The serializer decides which messages it can store; the default one
		// accepts only CactiQueueMessageInterface messages.
		$encoded = $this->serializer->encode($envelope);
		$body    = (string) $encoded['body'];
		$headers = is_array($encoded['headers'] ?? null) ? $encoded['headers'] : [];

		// The row's own columns already hold the type and delivery policy.
		unset($headers['type'], $headers['cacti_queue']);

		// A custom serializer may skip the CactiQueueSerializer size check, and
		// a consumer refuses any body over its own limit, so check both here.
		api_queue_validate_payload_size($body, min($stamp->maxPayloadBytes(), api_queue_payload_limit()));

		$message_id = api_queue_message_id();
		$delay      = $envelope->last(CactiQueueDelayStamp::class);
		$delay      = $delay instanceof CactiQueueDelayStamp ? $delay->seconds() : 0;
		$metadata   = ['schema' => 'cacti.queue.v3', 'created_at' => gmdate('c'), 'correlation_id' => $stamp->correlationId()];
		$topic      = $message instanceof CactiQueueMessageInterface ? $message->queueTopic() : $this->queue;

		// Serializer headers beyond the message type (for example stored
		// stamps) travel in the metadata and are handed back on decode.
		if ($headers !== []) {
			$metadata['headers'] = $headers;
		}

		// The metadata column is a BLOB. Refuse oversized headers here rather
		// than let the server reject or, without a strict sql_mode, truncate them.
		$stored_metadata = api_queue_json_encode($metadata);

		if (strlen($stored_metadata) > self::METADATA_LIMIT) {
			throw new LengthException('Queue metadata exceeds the ' . self::METADATA_LIMIT . ' byte column limit.');
		}

		$stored     = db_execute_prepared('INSERT INTO queue_messages
			(message_id, queue_name, topic, message_type, payload, metadata, status, priority, available_at, attempts, max_attempts, created_at)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), 0, ?, NOW())', [
			$message_id, $this->queue, $topic, $message::class, $body,
			$stored_metadata, 'pending', $stamp->priority(), $delay, $stamp->maxAttempts(),
		]);

		if (!$stored) {
			throw new RuntimeException('Unable to persist the queue message.');
		}

		return $envelope->with(new CactiQueueMessageIdStamp($message_id));
	}

	/**
	 * Claim the next deliverable message. A message that cannot be decoded is
	 * dead-lettered and logged rather than thrown, so one bad row cannot stop
	 * the worker from reaching the messages queued behind it.
	 *
	 * @return iterable<CactiQueueEnvelope> Zero or one reserved delivery
	 */
	public function get() : iterable {
		$token = bin2hex(random_bytes(24));
		$row   = $this->claim($token);

		if (!$row) {
			return [];
		}

		try {
			// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
			$metadata = api_queue_json_decode((string) $row['metadata']); // @pest-mutate-ignore: RemoveStringCast
			$headers  = is_array($metadata['headers'] ?? null) ? $metadata['headers'] : [];
			// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
			$envelope    = $this->serializer->decode(['body' => (string) $row['payload'], 'headers' => ['type' => (string) $row['message_type']] + $headers]); // @pest-mutate-ignore: RemoveStringCast
			$correlation = $metadata['correlation_id'] ?? '';

			// send() always stores a string; anything else is corrupt metadata.
			if (!is_string($correlation)) {
				throw new UnexpectedValueException('Stored queue correlation_id must be a string.');
			}

			// Equivalent: PDO already returns these columns with these types, and this file uses coercive typing.
			$stamp    = new CactiQueueStamp((string) $row['queue_name'], (int) $row['priority'], (int) $row['max_attempts'], $correlation); // @pest-mutate-ignore: RemoveIntegerCast,RemoveStringCast
		} catch (CactiQueueUnregisteredMessageException $e) {
			// The plugin that registers this type may not be loaded here yet.
			// Retry with backoff; max_attempts still bounds the deliveries.
			$reason = $e->getMessage();
			// Equivalent: the value goes to a typed parameter, which coerces it the same way.
			$status = $this->retry('Unable to return the queue message.', fn (PDO $connection) : string => $this->release($connection, (int) $row['id'], $token, new CactiQueueFailureStamp($reason))); // @pest-mutate-ignore: RemoveIntegerCast
			// Equivalent: %s and a coercive parameter format the value the same way.
			api_queue_log(sprintf($status === 'dead' ? "Queue message '%s' on '%s' was moved to the dead-letter state: %s" : "Queue message '%s' on '%s' will be retried: %s", (string) $row['message_id'], $this->queue, $reason)); // @pest-mutate-ignore: RemoveStringCast

			return [];
		} catch (Throwable $e) {
			$previous = $e->getPrevious();
			$reason   = $e->getMessage() . ($previous !== null ? ' ' . $previous->getMessage() : '');

			// Equivalent: the value goes to a typed parameter, which coerces it the same way.
			$this->retry('Unable to dead-letter the queue message.', fn (PDO $connection) => $this->markDead($connection, (int) $row['id'], $token, $reason)); // @pest-mutate-ignore: RemoveIntegerCast
			// Equivalent: %s and a coercive parameter format the value the same way.
			api_queue_log(sprintf("Queue message '%s' on '%s' was moved to the dead-letter state: %s", (string) $row['message_id'], $this->queue, $reason)); // @pest-mutate-ignore: RemoveStringCast

			return [];
		}

		return [$envelope->with(
			$stamp,
			// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
			new CactiQueueReceiptStamp((int) $row['id'], $token, (int) $row['attempts']), // @pest-mutate-ignore: RemoveIntegerCast
			// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
			new CactiQueueMessageIdStamp((string) $row['message_id']) // @pest-mutate-ignore: RemoveStringCast
		)];
	}

	/**
	 * @param CactiQueueEnvelope $envelope A delivery returned by get()
	 *
	 * @return void
	 */
	public function ack(CactiQueueEnvelope $envelope) : void {
		$receipt = $this->receipt($envelope);
		$updated = $this->retry('Unable to acknowledge the queue message.', fn (PDO $connection) : int => $this->execute($connection, 'UPDATE queue_messages SET status = ?, completed_at = NOW(), reservation_token = NULL, reserved_until = NULL WHERE id = ? AND reservation_token = ? AND status = ?', ['completed', $receipt->id(), $receipt->token(), 'reserved'])->rowCount());
		$this->requireReceiptUpdated($updated, 'Queue message receipt is stale; acknowledgement was refused.');
	}

	/**
	 * Retry according to the transport strategy unless the handler reports a
	 * permanent failure or the message has exhausted its attempts.
	 *
	 * @param CactiQueueEnvelope $envelope A delivery returned by get()
	 *
	 * @return void
	 */
	public function reject(CactiQueueEnvelope $envelope) : void {
		$receipt = $this->receipt($envelope);
		$failure = $envelope->last(CactiQueueFailureStamp::class) ?? new CactiQueueFailureStamp('Queue handler rejected the message.');

		$this->retry('Unable to reject the queue message.', fn (PDO $connection) => $this->release($connection, $receipt->id(), $receipt->token(), $failure));
	}

	/**
	 * @param CactiQueueEnvelope $envelope      The delivery being handled
	 * @param int                $lease_seconds The new lease length
	 *
	 * @return void
	 */
	public function touch(CactiQueueEnvelope $envelope, int $lease_seconds) : void {
		$receipt = $this->receipt($envelope);
		$updated = $this->retry('Unable to renew the queue message lease.', fn (PDO $connection) : int => $this->execute($connection, 'UPDATE queue_messages SET reserved_until = GREATEST(DATE_ADD(NOW(), INTERVAL ? SECOND), DATE_ADD(reserved_until, INTERVAL 1 SECOND)) WHERE id = ? AND reservation_token = ? AND status = ?', [max(1, $lease_seconds), $receipt->id(), $receipt->token(), 'reserved'])->rowCount());
		$this->requireReceiptUpdated($updated, 'Queue message receipt is stale; lease renewal was refused.');
	}

	/**
	 * @return array Message counts by status for this queue
	 */
	public function health() : array {
		$rows   = db_fetch_assoc_prepared('SELECT status, COUNT(*) AS messages FROM queue_messages WHERE queue_name = ? GROUP BY status', [$this->queue]);
		$health = ['queue' => $this->queue, 'transport' => 'database', 'counts' => []];

		if (!is_array($rows)) {
			throw new RuntimeException('Unable to read queue health.');
		}

		foreach ($rows as $row) {
			// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
			$health['counts'][$row['status']] = (int) $row['messages']; // @pest-mutate-ignore: RemoveIntegerCast
		}

		return $health;
	}

	/**
	 * @param int $limit The maximum number of rows to return, 1 to 500
	 *
	 * @return array The most recent dead-letter messages
	 */
	public function dead(int $limit = 50) : array {
		$maximum = min(500, max(1, $limit));
		$rows    = db_fetch_assoc_prepared('SELECT message_id, topic, message_type, attempts, max_attempts, last_error, created_at, completed_at FROM queue_messages WHERE queue_name = ? AND status = ? ORDER BY completed_at DESC, id DESC LIMIT ' . $maximum, [$this->queue, 'dead']);

		if (!is_array($rows)) {
			throw new RuntimeException('Unable to read dead-letter queue messages.');
		}

		return $rows;
	}

	/**
	 * @param string $message_id The dead-letter message to make deliverable again
	 *
	 * @return void
	 */
	public function requeue(string $message_id) : void {
		if (!api_queue_is_message_id($message_id)) {
			throw new InvalidArgumentException('Queue message_id must be 32 lowercase hexadecimal characters.');
		}

		$result = db_execute_prepared('UPDATE queue_messages SET status = ?, attempts = 0, available_at = NOW(), reserved_until = NULL, reservation_token = NULL, last_error = NULL, completed_at = NULL WHERE queue_name = ? AND message_id = ? AND status = ?', ['pending', $this->queue, $message_id, 'dead']);

		// Equivalent: db_affected_rows() already returns an int.
		if (!$result || (int) db_affected_rows() !== 1) { // @pest-mutate-ignore: RemoveIntegerCast
			throw new RuntimeException('Dead-letter message was not found or could not be requeued.');
		}
	}

	/**
	 * @param int $completed_days Retention for completed messages
	 * @param int $dead_days      Retention for dead-letter messages
	 *
	 * @return array Rows removed by status
	 */
	public function purge(int $completed_days, int $dead_days) : array {
		$completed = db_execute_prepared('DELETE FROM queue_messages WHERE queue_name = ? AND status = ? AND completed_at < DATE_SUB(NOW(), INTERVAL ? DAY)', [$this->queue, 'completed', max(1, $completed_days)]);

		if (!$completed) {
			throw new RuntimeException('Unable to purge completed queue messages.');
		}

		// Equivalent: db_affected_rows() already returns an int.
		$completed_count = (int) db_affected_rows(); // @pest-mutate-ignore: RemoveIntegerCast
		$dead            = db_execute_prepared('DELETE FROM queue_messages WHERE queue_name = ? AND status = ? AND completed_at < DATE_SUB(NOW(), INTERVAL ? DAY)', [$this->queue, 'dead', max(1, $dead_days)]);

		if (!$dead) {
			throw new RuntimeException('Unable to purge dead-letter queue messages.');
		}

		// Equivalent: db_affected_rows() already returns an int.
		return ['completed' => $completed_count, 'dead' => (int) db_affected_rows()]; // @pest-mutate-ignore: RemoveIntegerCast
	}

	/**
	 * Release expired reservations that still have attempts left and
	 * dead-letter the ones that do not. Candidates are locked oldest id first
	 * with SKIP LOCKED, so a row a worker is settling is left for a later run
	 * instead of being waited on; each one is then updated by primary key.
	 *
	 * @param int $limit The most reservations to process in one call, at most 10000
	 *
	 * @return array{released: int, dead: int} Reservations changed, by outcome
	 */
	public function reapExpired(int $limit = 1000) : array {
		// A limit below one selects nothing (LIMIT 0).
		$limit = min(10000, max(0, $limit));

		return $this->retry('Unable to reap expired queue messages.', function (PDO $connection) use ($limit) : array {
			$reaped = ['released' => 0, 'dead' => 0];

			// Find candidates without locking. A locking scan of the queue_reap
			// range would also lock the first live reservation after it and
			// make that delivery's acknowledgement wait for the reaper.
			$candidates = $this->execute($connection, 'SELECT id FROM queue_messages
				WHERE queue_name = ? AND status = ? AND reserved_until < NOW()
				ORDER BY id ASC
				LIMIT ' . $limit, [$this->queue, 'reserved'])->fetchAll(PDO::FETCH_COLUMN);

			if ($candidates === []) {
				return $reaped;
			}

			// Equivalent for another start index: implode() ignores the keys.
			$placeholders = implode(', ', array_fill(0, count($candidates), '?')); // @pest-mutate-ignore: IncrementInteger,DecrementInteger

			$connection->beginTransaction();

			// Lock the candidates by primary key only, skipping any a worker holds,
			// and recheck them, since a candidate may have been settled meanwhile.
			// Without FORCE INDEX the optimizer may scan status_completed instead
			// and lock every reserved row of every queue until the commit.
			$expired = $this->execute($connection, 'SELECT id, reservation_token, attempts, max_attempts FROM queue_messages FORCE INDEX (PRIMARY)
				WHERE id IN (' . $placeholders . ') AND status = ? AND reserved_until < NOW()
				ORDER BY id ASC
				FOR UPDATE SKIP LOCKED', [...$candidates, 'reserved'])->fetchAll(PDO::FETCH_ASSOC);

			foreach ($expired as $row) {
				// The row stays locked until commit, so the guards only restate the selection.
				// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
				if ((int) $row['attempts'] >= (int) $row['max_attempts']) { // @pest-mutate-ignore: RemoveIntegerCast
					$reaped['dead'] += $this->execute($connection, 'UPDATE queue_messages SET status = ?, last_error = ?, reservation_token = NULL, reserved_until = NULL, completed_at = NOW() WHERE id = ? AND status = ? AND reservation_token <=> ?', ['dead', 'Visibility lease expired after the maximum delivery attempts.', $row['id'], 'reserved', $row['reservation_token']])->rowCount();
				} else {
					$reaped['released'] += $this->execute($connection, 'UPDATE queue_messages SET status = ?, reservation_token = NULL, reserved_until = NULL, available_at = NOW() WHERE id = ? AND status = ? AND reservation_token <=> ?', ['pending', $row['id'], 'reserved', $row['reservation_token']])->rowCount();
				}
			}

			$connection->commit();

			return $reaped;
		});
	}

	/**
	 * Reserve one deliverable row for this queue.
	 *
	 * @param string $token The reservation token to write
	 *
	 * @return array The reserved row, or an empty array when the queue is idle
	 */
	private function claim(string $token) : array {
		$id = $this->retry('Unable to claim the next queue message.', function (PDO $connection) use ($token) : int {
			$connection->beginTransaction();

			$candidate = $this->execute($connection, 'SELECT id FROM queue_messages
				WHERE queue_name = ? AND status = ? AND available_at <= NOW() AND attempts < max_attempts
				ORDER BY priority ASC, available_at ASC, id ASC
				LIMIT 1
				FOR UPDATE SKIP LOCKED', [$this->queue, 'pending'])->fetchColumn();

			// Equivalent: the closure's int return type also turns an idle queue's false into 0.
			$id = (int) $candidate; // @pest-mutate-ignore: RemoveIntegerCast

			// Equivalent for >= and > -1: no row has id 0, so that update changes nothing.
			if ($id > 0) { // @pest-mutate-ignore: GreaterToGreaterOrEqual,DecrementInteger
				$this->execute($connection, 'UPDATE queue_messages
					SET status = ?, reservation_token = ?, reserved_until = DATE_ADD(NOW(), INTERVAL ? SECOND), attempts = attempts + 1, available_at = NOW()
					WHERE id = ? AND status = ?', ['reserved', $token, $this->lease_seconds, $id, 'pending']);
			}

			$connection->commit();

			return $id;
		});

		// Equivalent without the early return: the token-scoped read of id 0 finds no row.
		if ($id === 0) { // @pest-mutate-ignore: DecrementInteger,RemoveEarlyReturn
			return []; // @pest-mutate-ignore: RemoveEarlyReturn
		}

		$row = db_fetch_row_prepared('SELECT id, message_id, queue_name, message_type, payload, metadata, priority, attempts, max_attempts FROM queue_messages WHERE id = ? AND reservation_token = ? AND status = ?', [$id, $token, 'reserved']);

		// The row can only change here through an out-of-band edit or delete
		// between the committed claim and this token-scoped read.
		return is_array($row) ? $row : [];
	}

	/**
	 * Return a failed delivery for retry or move it to the dead-letter queue.
	 *
	 * @param PDO                    $connection The Cacti database connection
	 * @param int                    $id         The queue_messages row id
	 * @param string                 $token      The reservation token
	 * @param CactiQueueFailureStamp $failure    The failure and any retry instructions
	 *
	 * @return string The new status, 'pending' or 'dead'
	 */
	private function release(PDO $connection, int $id, string $token, CactiQueueFailureStamp $failure) : string {
		$row = $this->execute($connection, 'SELECT attempts, max_attempts FROM queue_messages WHERE id = ? AND reservation_token = ?', [$id, $token])->fetch(PDO::FETCH_ASSOC);

		if (!is_array($row)) {
			throw new CactiQueueStaleReceiptException('Queue message receipt is stale or invalid.');
		}

		// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
		if (!$failure->retryable || (int) $row['attempts'] >= (int) $row['max_attempts']) { // @pest-mutate-ignore: RemoveIntegerCast
			$this->markDead($connection, $id, $token, $failure->reason());

			return 'dead';
		}

		$delay   = $this->retry_strategy->delay($row['attempts'], $failure->retry_delay);
		$updated = $this->execute($connection, 'UPDATE queue_messages SET status = ?, available_at = DATE_ADD(NOW(), INTERVAL ? SECOND), last_error = ?, reservation_token = NULL, reserved_until = NULL, completed_at = NULL WHERE id = ? AND reservation_token = ?', ['pending', $delay, api_queue_limit_error($failure->reason()), $id, $token])->rowCount();
		$this->requireReceiptUpdated($updated, 'Queue message receipt is stale; retry was refused.');

		return 'pending';
	}

	/**
	 * @param PDO    $connection The Cacti database connection
	 * @param int    $id         The queue_messages row id
	 * @param string $token      The reservation token
	 * @param string $reason     The failure to record
	 *
	 * @return void
	 */
	private function markDead(PDO $connection, int $id, string $token, string $reason) : void {
		$updated = $this->execute($connection, 'UPDATE queue_messages SET status = ?, last_error = ?, reservation_token = NULL, reserved_until = NULL, completed_at = NOW() WHERE id = ? AND reservation_token = ? AND status = ?', ['dead', api_queue_limit_error($reason), $id, $token, 'reserved'])->rowCount();
		$this->requireReceiptUpdated($updated, 'Queue message receipt is stale; dead-letter update was refused.');
	}

	/**
	 * Run one database operation on the Cacti connection with PDO errors
	 * raised as exceptions. A deadlock, lock wait timeout or serialization
	 * failure rolls back the operation's own transaction and runs it again
	 * after a short jittered delay, up to ATTEMPTS times. Inside a transaction
	 * the caller opened, the transport cannot repeat the caller's work (a
	 * deadlock has rolled it back; a lock wait timeout undid only the failed
	 * statement), so the conflict is reported at once instead.
	 *
	 * @template T
	 *
	 * @param string          $failure   The error to report when the operation fails
	 * @param Closure(PDO): T $operation The statements to run
	 *
	 * @return T The operation's result
	 */
	private function retry(string $failure, Closure $operation) : mixed {
		$connection = api_queue_connection();
		$nested     = $connection->inTransaction();
		$mode       = $connection->getAttribute(PDO::ATTR_ERRMODE);
		$done       = false;
		$result     = null;

		$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		// The loop ends through $done rather than a return inside it, and the
		// error mode is restored on both exits without a finally block, so a
		// raw Xdebug line report can mark every line of this method.
		try {
			for ($attempt = 1; !$done; $attempt++) {
				try {
					$result = $operation($connection);
					$done   = true;
				} catch (Throwable $e) {
					if (!$nested && $connection->inTransaction()) {
						api_queue_rollback();
					}

					if (!$e instanceof PDOException) {
						throw $e;
					}

					if (!api_queue_is_transient_error($e)) {
						throw new RuntimeException($failure, 0, $e);
					}

					if ($nested || $attempt >= self::ATTEMPTS) {
						throw new CactiQueueTransientException($failure, 0, $e);
					}

					api_queue_sleep(api_queue_retry_delay($attempt));
				}
			}
		} catch (Throwable $e) {
			$connection->setAttribute(PDO::ATTR_ERRMODE, $mode);

			throw $e;
		}

		$connection->setAttribute(PDO::ATTR_ERRMODE, $mode);

		return $result;
	}

	/**
	 * @param PDO    $connection The Cacti database connection
	 * @param string $sql        The statement
	 * @param array  $params     The bound values
	 *
	 * @return PDOStatement The executed statement
	 */
	private function execute(PDO $connection, string $sql, array $params) : PDOStatement {
		// retry() puts the connection in exception mode, so prepare() throws rather than returning false.
		$statement = $connection->prepare($sql) ?: throw new LogicException('PDO::prepare() failed without an exception.');
		$statement->execute($params);

		return $statement;
	}

	/**
	 * @param CactiQueueEnvelope $envelope A delivery returned by get()
	 *
	 * @return CactiQueueReceiptStamp The reservation receipt
	 */
	private function receipt(CactiQueueEnvelope $envelope) : CactiQueueReceiptStamp {
		$receipt = $envelope->last(CactiQueueReceiptStamp::class);

		if (!$receipt instanceof CactiQueueReceiptStamp) {
			throw new InvalidArgumentException('A received queue envelope is required.');
		}

		return $receipt;
	}

	/**
	 * @param int    $updated The number of rows the update changed
	 * @param string $message The stale receipt description
	 *
	 * @return void
	 */
	private function requireReceiptUpdated(int $updated, string $message) : void {
		if ($updated !== 1) {
			throw new CactiQueueStaleReceiptException($message);
		}
	}
}

/**
 * Restores the Cacti route when a broker serializer does not persist stamps.
 */
final class CactiQueueReceiver implements CactiQueueReceiverInterface, CactiQueueLeaseReaperInterface {
	/**
	 * @param string                      $queue    The queue being consumed
	 * @param CactiQueueReceiverInterface $receiver The transport to read from
	 */
	public function __construct(private string $queue, private CactiQueueReceiverInterface $receiver) {
	}

	/**
	 * @return iterable<CactiQueueEnvelope> Deliveries with a CactiQueueStamp
	 */
	public function get() : iterable {
		foreach ($this->receiver->get() as $envelope) {
			if (!$envelope->last(CactiQueueStamp::class)) {
				$envelope = $envelope->with(new CactiQueueStamp($this->queue));
			}

			yield $envelope;
		}
	}

	/**
	 * @param CactiQueueEnvelope $envelope A delivery returned by get()
	 *
	 * @return void
	 */
	public function ack(CactiQueueEnvelope $envelope) : void {
		$this->receiver->ack($envelope);
	}

	/**
	 * @param CactiQueueEnvelope $envelope A delivery returned by get()
	 *
	 * @return void
	 */
	public function reject(CactiQueueEnvelope $envelope) : void {
		$this->receiver->reject($envelope);
	}

	/**
	 * @param int $limit The most reservations to process in one call
	 *
	 * @return array{released: int, dead: int} Reservations changed, by outcome
	 */
	public function reapExpired(int $limit = 1000) : array {
		if (!$this->receiver instanceof CactiQueueLeaseReaperInterface) {
			return ['released' => 0, 'dead' => 0];
		}

		return $this->receiver->reapExpired($limit);
	}
}

/**
 * Consumes one queue: claim, handle, then acknowledge or reject each delivery.
 */
final class CactiQueueWorker {
	/** The longest wait, in seconds, after the database reports a lock conflict. */
	private const int BACKOFF_LIMIT = 60;

	private bool $stopped = false;

	private bool $failed = false;

	private int $next_reap = 0;

	private int $busy_polls = 0;

	/**
	 * @param CactiQueueReceiverInterface $receiver      The queue to consume
	 * @param Closure|null                $heartbeat     Called once per poll so a
	 *                                                   registered process stays current
	 * @param int                         $reap_interval Seconds between lease reaper runs
	 *                                                   when the receiver can reap
	 */
	public function __construct(private CactiQueueReceiverInterface $receiver, private ?Closure $heartbeat = null, private int $reap_interval = 60) {
	}

	/**
	 * Ask the worker to stop after the current delivery. Safe to call from a
	 * signal handler.
	 *
	 * @return void
	 */
	public function stop() : void {
		$this->stopped = true;
	}

	/**
	 * @return bool True when any delivery failed while running
	 */
	public function failed() : bool {
		return $this->failed;
	}

	/**
	 * Process deliveries until stopped. A lock conflict the transport could
	 * not retry away is logged and the worker waits before polling again,
	 * 2, 4, 8 ... seconds up to a minute, instead of exiting.
	 *
	 * @param bool $once          Stop after a single poll of the queue
	 * @param int  $sleep_seconds Idle wait between polls of an empty queue
	 * @param int  $time_limit    Stop after this many seconds, 0 for no limit
	 *
	 * @return void
	 */
	public function run(bool $once = false, int $sleep_seconds = 2, int $time_limit = 0) : void {
		$started = api_queue_time();

		while (!$this->stopped) {
			$busy       = false;
			$busy_error = null;
			// Equivalent for -1: only a positive backoff waits.
			$backoff = 0; // @pest-mutate-ignore: DecrementInteger

			if ($this->heartbeat !== null) {
				($this->heartbeat)();
			}

			try {
				$this->reap();

				foreach ($this->receiver->get() as $envelope) {
					$busy = true;
					$this->handle($envelope);

					if ($this->stopped) {
						break;
					}
				}

				$this->busy_polls = 0;
			} catch (CactiQueueDecodeExceptionInterface $e) {
				// A provider transport could not decode one delivery. Keep
				// consuming so the messages behind it are not starved.
				$busy         = true;
				$this->failed = true;
				api_queue_log('Queue delivery could not be decoded: ' . $e->getMessage());
			} catch (CactiQueueStaleReceiptException $e) {
				// The delivery changed hands before it reached a handler.
				$busy = true;
				api_queue_log('Queue delivery was reclaimed before it was settled: ' . $e->getMessage());
			} catch (CactiQueueTransientException $e) {
				$this->failed = true;
				$this->busy_polls++;
				// Equivalent above 6: 2^6 already exceeds BACKOFF_LIMIT.
				$doublings  = 6; // @pest-mutate-ignore: IncrementInteger
				$backoff    = min(self::BACKOFF_LIMIT, 2 ** min($doublings, $this->busy_polls));
				$busy_error = $e->getMessage();
			}

			$final = $once || ($time_limit > 0 && api_queue_time() - $started >= $time_limit);

			// A poll that ends the run is logged without a wait. A signal handler
			// can call stop() during the poll, which static analysis cannot see.
			if ($busy_error !== null && ($final || $this->stopped)) { // @phpstan-ignore booleanOr.rightAlwaysFalse
				api_queue_log('Queue database is busy: ' . $busy_error);
			}

			if ($final) {
				break;
			}

			// Equivalent as break: the loop condition ends the run either way.
			if ($this->stopped) {
				continue; // @pest-mutate-ignore: ContinueToBreak
			}

			// Stay within the time the process registry allows this worker.
			if ($time_limit > 0) {
				$backoff = min($backoff, $time_limit - (api_queue_time() - $started));
			}

			if ($busy_error !== null) {
				api_queue_log(sprintf('Queue database is busy; polling again in %d seconds: %s', $backoff, $busy_error));
			}

			if ($backoff > 0) {
				api_queue_sleep($backoff * 1000000);
			} elseif (!$busy) {
				api_queue_sleep(max(1, $sleep_seconds) * 1000000);
			}
		}
	}

	/**
	 * Run the receiver's lease reaper when it has one and the interval has
	 * passed since the last run.
	 *
	 * @return void
	 */
	private function reap() : void {
		if (!$this->receiver instanceof CactiQueueLeaseReaperInterface || api_queue_time() < $this->next_reap) {
			return;
		}

		$this->next_reap = api_queue_time() + $this->reap_interval;
		$reaped          = $this->receiver->reapExpired();

		if ($reaped['released'] > 0 || $reaped['dead'] > 0) {
			api_queue_log(sprintf('Queue reaper released %d and dead-lettered %d expired reservations.', $reaped['released'], $reaped['dead']));
		}
	}

	/**
	 * @param CactiQueueEnvelope $envelope The delivery to handle
	 *
	 * @return void
	 */
	private function handle(CactiQueueEnvelope $envelope) : void {
		try {
			api_queue_dispatch($envelope);
		} catch (Throwable $e) {
			$this->failed = true;
			api_queue_log('Queue message failed: ' . $e->getMessage());
			$failure = new CactiQueueFailureStamp(
				$e->getMessage(),
				!($e instanceof CactiQueueUnrecoverableException),
				$e instanceof CactiQueueRecoverableException ? $e->retry_delay : null
			);
			$this->settle(fn () => $this->receiver->reject($envelope->with($failure)));

			return;
		}

		$this->settle(fn () => $this->receiver->ack($envelope));
	}

	/**
	 * Acknowledge or reject a delivery. A stale receipt means the lease ran
	 * out and another worker may already own the message; with at-least-once
	 * delivery that is a duplicate to log, not a reason to stop the worker.
	 *
	 * @param callable $operation The ack or reject call
	 *
	 * @return void
	 */
	private function settle(callable $operation) : void {
		try {
			$operation();
		} catch (CactiQueueStaleReceiptException $e) {
			api_queue_log('Queue delivery was reclaimed before it was settled: ' . $e->getMessage());
		} catch (CactiQueueTransientException $e) {
			// The reservation is unchanged; its lease expires and the reaper
			// returns it, so the message is delivered again.
			$this->failed = true;
			api_queue_log('Queue delivery could not be settled and will be redelivered after its lease expires: ' . $e->getMessage());
		}
	}
}

/**
 * A handler result belongs to this process. It never enters the transport payload.
 */
final class CactiQueueHandledStamp implements CactiQueueStampInterface {
	public function __construct(public readonly mixed $result) {
	}
}

/**
 * Publish to a transport or handle locally. A received envelope always goes to
 * the handler, even when a producer route matches its topic.
 */
final class CactiQueueMessageBus {
	public const SENDING  = 'sending';
	public const SENT     = 'sent';
	public const RECEIVED = 'received';
	public const HANDLED  = 'handled';
	public const FAILED   = 'failed';

	/** @var array<string, string> */
	private array $routes = [];

	/** @var list<callable> */
	private array $middleware = [];

	/** @var array<string, list<callable>> */
	private array $listeners = [];

	/**
	 * Map an exact topic, message class, dotted prefix (reports.*) or * to a queue.
	 */
	public function route(string $pattern, string $queue) : void {
		api_queue_validate_name($queue, 'queue');

		if ($pattern !== '*' && !is_a($pattern, CactiQueueMessageInterface::class, true)) {
			api_queue_validate_name(str_ends_with($pattern, '.*') ? substr($pattern, 0, -2) : $pattern, 'topic');
		}

		$this->routes[$pattern] = $queue;
	}

	/**
	 * Middleware receives the envelope, a continuation and SENDING or RECEIVED.
	 * Return an envelope without calling the continuation to consume the delivery.
	 */
	public function useMiddleware(callable $middleware) : void {
		$this->middleware[] = $middleware;
	}

	/**
	 * Listeners observe delivery. Use middleware for changes that should abort it.
	 */
	public function on(string $event, callable $listener) : void {
		if (!in_array($event, [self::SENDING, self::SENT, self::RECEIVED, self::HANDLED, self::FAILED], true)) {
			throw new InvalidArgumentException('Unknown queue event: ' . $event);
		}

		$this->listeners[$event][] = $listener;
	}

	private function destination(CactiQueueMessageInterface $message) : string {
		$topic = $message->queueTopic();
		$queue = $this->routes[$topic] ?? $this->routes[$message::class] ?? null;

		if ($queue !== null) {
			return $queue;
		}

		while (($dot = strrpos($topic, '.')) !== false) {
			$topic = substr($topic, 0, $dot);

			if (isset($this->routes[$topic . '.*'])) {
				return $this->routes[$topic . '.*'];
			}
		}

		return $this->routes['*'] ?? $topic;
	}

	/**
	 * Dispatch asynchronously. Preserve the producer's explicit queue and limits.
	 */
	public function dispatch(CactiQueueMessageInterface $message, array $options = []) : CactiQueueEnvelope {
		$queue    = api_queue_option_string($options, 'queue', $this->destination($message));
		$limit    = api_queue_payload_limit();
		$policy   = new CactiQueueStamp($queue, (int) ($options['priority'] ?? 50), (int) ($options['max_attempts'] ?? 5), api_queue_metadata_value($options, 'correlation_id'), min($limit, (int) ($options['max_payload_bytes'] ?? $limit)));
		$envelope = new CactiQueueEnvelope($message, [$policy]);
		// Equivalent for -1: only a positive delay adds a stamp.
		$delay = (int) ($options['delay'] ?? 0); // @pest-mutate-ignore: DecrementInteger

		if ($delay > 0) {
			$envelope = $envelope->with(new CactiQueueDelayStamp($delay));
		}

		return $this->run($envelope, self::SENDING, self::SENT, static function (CactiQueueEnvelope $delivery) use ($policy) : CactiQueueEnvelope {
			// Check the final payload even for providers that do not use the default serializer.
			if ($delivery->last(CactiQueueStamp::class) !== $policy) {
				throw new LogicException('Queue middleware cannot replace the delivery policy.');
			}

			(new CactiQueueSerializer())->encode($delivery);

			return api_queue_transport($policy->queue())->send($delivery);
		});
	}

	/**
	 * Invoke a handler in this process, without publishing or claiming a receipt.
	 */
	public function dispatchSync(CactiQueueMessageInterface $message) : CactiQueueEnvelope {
		return $this->handle(new CactiQueueEnvelope($message));
	}

	/**
	 * Process a received envelope locally. The worker retains its original receipt.
	 */
	public function handle(CactiQueueEnvelope $envelope) : CactiQueueEnvelope {
		return $this->run($envelope, self::RECEIVED, self::HANDLED, 'api_queue_invoke_handler');
	}

	private function run(CactiQueueEnvelope $envelope, string $before, string $after, callable $deliver) : CactiQueueEnvelope {
		$this->notify($before, $envelope);

		$attempted = false;
		$completed = false;
		$next      = static function (CactiQueueEnvelope $current) use (&$attempted, &$completed, $deliver) : CactiQueueEnvelope {
			if ($attempted) {
				throw new LogicException('Queue middleware attempted the same delivery twice.');
			}

			$attempted = true;

			$result    = $deliver($current);
			$completed = true;

			return $result;
		};

		// Each dispatch owns its chain, including a nested dispatch on this bus.
		foreach (array_reverse($this->middleware) as $middleware) {
			$next = static fn (CactiQueueEnvelope $current) : CactiQueueEnvelope => $middleware($current, $next, $before);
		}

		try {
			$result = $next($envelope);
		} catch (Throwable $error) {
			$this->notify(self::FAILED, $envelope, $error);

			throw $error;
		}

		if ($completed) {
			$this->notify($after, $result);
		}

		return $result;
	}

	private function notify(string $event, CactiQueueEnvelope $envelope, ?Throwable $error = null) : void {
		foreach ($this->listeners[$event] ?? [] as $listener) {
			try {
				$listener($envelope, $error);
			} catch (Throwable $failure) {
				// A broken observer after a successful send must not trigger another send.
				try {
					api_queue_log("Queue $event listener failed: " . $failure->getMessage());
				} catch (Throwable) {
					// Logging is best effort. Preserve the delivery outcome.
				}
			}
		}
	}
}

/**
 * The process-local bus shared by producers, plugin registration and workers.
 */
function api_queue_bus() : CactiQueueMessageBus {
	return $GLOBALS['cacti_queue_bus'] ?? ($GLOBALS['cacti_queue_bus'] = new CactiQueueMessageBus());
}

/**
 * Publish a generic message.
 *
 * @param string $topic   The routing topic; its first segment is the default queue
 * @param array  $payload JSON-compatible message data
 * @param array  $options queue, priority, max_attempts, correlation_id, max_payload_bytes
 *                        (at most queue_max_payload_bytes), delay (seconds)
 *
 * @return CactiQueueEnvelope The stored envelope with its CactiQueueMessageIdStamp
 */
function api_queue_publish(string $topic, array $payload, array $options = []) : CactiQueueEnvelope {
	return api_queue_dispatch_message(new CactiQueueMessage($topic, $payload), $options);
}

/**
 * Publish any message that implements CactiQueueMessageInterface.
 *
 * @param CactiQueueMessageInterface $message The message to publish
 * @param array                      $options See api_queue_publish()
 *
 * @return CactiQueueEnvelope The stored envelope with its CactiQueueMessageIdStamp
 */
function api_queue_dispatch_message(CactiQueueMessageInterface $message, array $options = []) : CactiQueueEnvelope {
	return api_queue_bus()->dispatch($message, $options);
}

/**
 * Register a transport factory under a name usable in routes.
 *
 * @param string   $name    The transport name
 * @param callable $factory fn (string $queue) : CactiQueueTransportInterface
 *
 * @return void
 */
function api_queue_register_transport(string $name, callable $factory) : void {
	api_queue_validate_name($name, 'transport');
	$GLOBALS['cacti_queue_transport_factories'][$name] = $factory;
}

/**
 * Register a handler for a topic or for a message class.
 *
 * @param string   $topic_or_class A topic name or a CactiQueueMessageInterface class
 * @param callable $handler        fn (CactiQueueMessageInterface $message) : mixed
 *
 * @return void
 */
function api_queue_register_handler(string $topic_or_class, callable $handler) : void {
	if (!api_queue_class_name_valid($topic_or_class) || !class_exists($topic_or_class)) {
		api_queue_validate_name($topic_or_class, 'topic');
	} elseif (!is_subclass_of($topic_or_class, CactiQueueMessageInterface::class)) {
		throw new InvalidArgumentException('Handler must target a Cacti queue message class or topic.');
	} else {
		api_queue_register_message_class($topic_or_class);
	}

	$GLOBALS['cacti_queue_handlers'][$topic_or_class] = $handler;
}

/**
 * Allow a plugin message class to be decoded from the queue. The class is
 * not loaded here; the consumer autoloads it the first time a message of
 * exactly this name arrives. Register every class a plugin publishes in
 * each process that consumes it, including classes handled by topic.
 *
 * @param string $class The fully qualified CactiQueueMessageInterface class
 *
 * @return void
 */
function api_queue_register_message_class(string $class) : void {
	if (!api_queue_class_name_valid($class)) {
		throw new InvalidArgumentException("Invalid queue message class '$class'.");
	}

	if (!in_array($class, api_queue_message_classes(), true)) {
		$GLOBALS['cacti_queue_message_classes'][] = $class;
	}
}

/**
 * @return list<string> The registered message class names
 */
function api_queue_message_classes() : array {
	/** @var list<string> $classes */
	$classes = $GLOBALS['cacti_queue_message_classes'] ?? [];

	return $classes;
}

/**
 * @return array Registered handlers, including those added by the queue_handlers hook
 */
function api_queue_handlers() : array {
	$handlers        = $GLOBALS['cacti_queue_handlers'] ?? [];
	$plugin_handlers = api_queue_apply_hook('queue_handlers', $handlers);

	if (is_array($plugin_handlers)) {
		$handlers = $plugin_handlers;
	}

	return $handlers;
}

/**
 * Route a queue to a named transport for the rest of this process.
 *
 * @param string $queue     The queue name
 * @param string $transport The registered transport name
 *
 * @return void
 */
function api_queue_route(string $queue, string $transport) : void {
	api_queue_validate_name($queue, 'queue');
	api_queue_validate_name($transport, 'transport');
	$GLOBALS['cacti_queue_transport_routes'][$queue] = $transport;
	unset($GLOBALS['cacti_queue_transport_instances'][$queue]);
}

/**
 * Return the transport for a queue, creating and caching it on first use.
 *
 * @param string $queue The queue name
 *
 * @return CactiQueueTransportInterface The routed transport
 */
function api_queue_transport(string $queue) : CactiQueueTransportInterface {
	api_queue_validate_name($queue, 'queue');
	$instances = &$GLOBALS['cacti_queue_transport_instances'];

	if (!is_array($instances)) {
		$instances = [];
	}

	if (isset($instances[$queue])) {
		return $instances[$queue];
	}

	$factories = api_queue_transport_factories();
	$name      = api_queue_transport_name($queue);

	if (!isset($factories[$name]) || !is_callable($factories[$name])) {
		throw new RuntimeException("Queue transport '$name' is not registered.");
	}

	$transport = $factories[$name]($queue);

	if (!$transport instanceof CactiQueueTransportInterface) {
		throw new RuntimeException("Queue transport '$name' must implement CactiQueueTransportInterface.");
	}

	return $instances[$queue] = $transport;
}

/**
 * Return the transport factories by name: those registered with
 * api_queue_register_transport(), the built-in 'database' transport, and
 * those added by the queue_transports plugin hook.
 *
 * @return array<string, mixed> Factories keyed by transport name
 */
function api_queue_transport_factories() : array {
	$factories = $GLOBALS['cacti_queue_transport_factories'] ?? [];

	if (!isset($factories['database'])) {
		$factories['database'] = static fn (string $name) : CactiQueueTransportInterface => new CactiDatabaseQueueTransport($name, api_queue_lease_seconds());
	}

	$plugin_factories = api_queue_apply_hook('queue_transports', $factories);

	return is_array($plugin_factories) ? $plugin_factories : $factories;
}

/**
 * Check a queue_transport_routes value: empty, or a JSON object that maps
 * valid queue names to valid transport names, optionally only known ones.
 *
 * @param string            $value      The setting value
 * @param list<string>|null $transports The registered transport names, or null to check syntax only
 *
 * @return string The first problem found, or '' when the routes are valid
 */
function api_queue_routes_violation(string $value, ?array $transports = null) : string {
	if (trim($value) === '') {
		return '';
	}

	if (!json_validate($value)) {
		return 'Queue transport routes must be valid JSON.';
	}

	$routes = json_decode($value);

	if (!$routes instanceof stdClass) {
		return 'Queue transport routes must be a JSON object that maps queue names to transport names.';
	}

	foreach (get_object_vars($routes) as $queue => $transport) {
		// Equivalent: the value goes to a typed parameter, which coerces it the same way.
		$queue = (string) $queue; // @pest-mutate-ignore: RemoveStringCast

		if (!api_queue_name_valid($queue, 'queue')) {
			return "Queue transport routes name an invalid queue '$queue'.";
		}

		if (!is_string($transport) || !api_queue_name_valid($transport, 'transport')) {
			return "Queue '$queue' routes to an invalid transport name.";
		}

		if ($transports !== null && !in_array($transport, $transports, true)) {
			return "Queue '$queue' routes to the unregistered transport '$transport'.";
		}
	}

	return '';
}

/**
 * Validate the queue settings posted on the settings page.
 *
 * @param array $posted The posted values by setting name
 *
 * @return array<string, string> The problem for each invalid setting
 */
function api_queue_settings_violations(array $posted) : array {
	// A field the form did not post is left to its stored value.
	$routes = $posted['queue_transport_routes'] ?? null;

	if ($routes === null) {
		return [];
	}

	// Equivalent: transport names start with a letter, so array_keys() never returns an int.
	$violation = is_string($routes) ? api_queue_routes_violation($routes, array_map(strval(...), array_keys(api_queue_transport_factories()))) : 'Queue transport routes must be valid JSON.'; // @pest-mutate-ignore: UnwrapArrayMap

	return $violation === '' ? [] : ['queue_transport_routes' => $violation];
}

/**
 * Find the handler for a message. A topic handler is more specific than a
 * class handler, so it wins when both exist.
 *
 * @param object $message The received message
 *
 * @return callable|null The handler, or null when none is registered
 */
function api_queue_handler_for(object $message) : ?callable {
	$handlers = api_queue_handlers();
	$handler  = $message instanceof CactiQueueMessageInterface ? ($handlers[$message->queueTopic()] ?? null) : null;

	if (!is_callable($handler)) {
		$handler = $handlers[$message::class] ?? null;
	}

	return is_callable($handler) ? $handler : null;
}

/**
 * Run the registered handler for a received delivery.
 *
 * @param CactiQueueEnvelope $envelope The delivery to handle
 *
 * @return void
 */
function api_queue_dispatch(CactiQueueEnvelope $envelope) : void {
	api_queue_bus()->handle($envelope);
}

/**
 * Run the terminal handler and retain its result for synchronous callers.
 */
function api_queue_invoke_handler(CactiQueueEnvelope $envelope) : CactiQueueEnvelope {
	$message = $envelope->getMessage();
	$handler = api_queue_handler_for($message);

	if ($handler === null) {
		throw new CactiQueueNoHandlerException(sprintf('No queue handler is registered for %s.', $message instanceof CactiQueueMessageInterface ? $message->queueTopic() : $message::class));
	}

	// api_queue_renew() finds the delivery for the message object it is given.
	$id                                           = spl_object_id($message);
	$previous                                     = $GLOBALS['cacti_queue_active_envelopes'][$id] ?? null;
	$GLOBALS['cacti_queue_active_envelopes'][$id] = $envelope;

	try {
		return $envelope->with(new CactiQueueHandledStamp($handler($message)));
	} finally {
		if ($previous === null) {
			unset($GLOBALS['cacti_queue_active_envelopes'][$id]);
		} else {
			$GLOBALS['cacti_queue_active_envelopes'][$id] = $previous;
		}
	}
}

/**
 * Extend the lease of the delivery being handled.
 *
 * @param object   $message       The message passed to the handler, or its envelope
 * @param int|null $lease_seconds The new lease length, or the configured default
 *
 * @return void
 */
function api_queue_renew(object $message, int|null $lease_seconds = null) : void {
	$envelope = $message instanceof CactiQueueEnvelope ? $message : ($GLOBALS['cacti_queue_active_envelopes'][spl_object_id($message)] ?? null);

	if (!$envelope instanceof CactiQueueEnvelope) {
		throw new InvalidArgumentException('Lease renewal is only available while handling a received message.');
	}

	$transport = api_queue_transport(api_queue_stamp($envelope)->queue());

	if (!$transport instanceof CactiQueueLeaseAwareTransportInterface) {
		throw new LogicException('The selected queue transport does not support lease renewal.');
	}

	$transport->touch($envelope, $lease_seconds !== null ? $lease_seconds : api_queue_lease_seconds());
}

/**
 * @param CactiQueueEnvelope $envelope An envelope carrying delivery policy
 *
 * @return CactiQueueStamp The delivery policy
 */
function api_queue_stamp(CactiQueueEnvelope $envelope) : CactiQueueStamp {
	$stamp = $envelope->last(CactiQueueStamp::class);

	if (!$stamp instanceof CactiQueueStamp) {
		throw new InvalidArgumentException('Queue envelope is missing its CactiQueueStamp.');
	}

	return $stamp;
}

/**
 * @param CactiQueueEnvelope $envelope A sent or received envelope
 *
 * @return string The transport message identifier
 */
function api_queue_message_id_from_envelope(CactiQueueEnvelope $envelope) : string {
	$stamp = $envelope->last(CactiQueueMessageIdStamp::class);

	if (!$stamp instanceof CactiQueueMessageIdStamp) {
		throw new InvalidArgumentException('Queue envelope has no transport message ID.');
	}

	return $stamp->id();
}

/**
 * Override the database lease for this process, 30 seconds to one day.
 *
 * @param int $seconds The lease length
 *
 * @return void
 */
function api_queue_set_lease_seconds(int $seconds) : void {
	$GLOBALS['cacti_queue_lease_seconds'] = min(86400, max(30, $seconds));
	unset($GLOBALS['cacti_queue_transport_instances']);
}

/**
 * @return int The database lease length in seconds
 */
function api_queue_lease_seconds() : int {
	if (isset($GLOBALS['cacti_queue_lease_seconds'])) {
		// Equivalent: api_queue_set_lease_seconds() stores an int.
		return (int) $GLOBALS['cacti_queue_lease_seconds']; // @pest-mutate-ignore: RemoveIntegerCast
	}

	$value = (int) api_queue_config_option('queue_lease_seconds');

	if ($value > 0) {
		return min(86400, max(30, $value));
	}

	return 3600;
}

/**
 * @return int The largest body a consumer will decode
 */
function api_queue_payload_limit() : int {
	$value = (int) api_queue_config_option('queue_max_payload_bytes');

	if ($value > 0) {
		return min(67108864, max(1024, $value));
	}

	return 262144;
}

/**
 * @return int Days to keep completed messages
 */
function api_queue_completed_retention_days() : int {
	return api_queue_retention_days('queue_completed_retention_days', 7);
}

/**
 * @return int Days to keep dead-letter messages
 */
function api_queue_dead_retention_days() : int {
	return api_queue_retention_days('queue_dead_retention_days', 90);
}

/**
 * @param string $setting The settings name
 * @param int    $default The value used when the setting is unset
 *
 * @return int The retention in days, at most ten years
 */
function api_queue_retention_days(string $setting, int $default) : int {
	$value = (int) api_queue_config_option($setting);

	if ($value > 0) {
		return min(3650, $value);
	}

	return $default;
}

/**
 * Register a queue worker in the process registry under its own pid.
 *
 * The task id is the pid and a long-running worker never times out, so a row
 * left by a worker that died without unregistering would block a new worker
 * that reuses the pid (a restarted container often does) indefinitely. No
 * other live process on this host can own our pid, so that row is stale.
 *
 * @param string $task_name The registry task name, at most 40 characters
 * @param int    $pid       This worker's pid, used as the task id
 * @param int    $timeout   The registry timeout in seconds
 *
 * @return bool True when the worker may start
 */
function api_queue_register_worker(string $task_name, int $pid, int $timeout) : bool {
	unregister_process('queue', $task_name, $pid, $pid);

	return register_process_start('queue', $task_name, $pid, $timeout);
}

/**
 * Remove expired terminal messages across all queues for poller maintenance.
 *
 * @return array Rows removed by status
 */
function api_queue_purge_all() : array {
	if (function_exists('db_table_exists') && !db_table_exists('queue_messages')) {
		return ['completed' => 0, 'dead' => 0];
	}

	return ['completed' => api_queue_purge_status('completed', api_queue_completed_retention_days()), 'dead' => api_queue_purge_status('dead', api_queue_dead_retention_days())];
}

/**
 * Delete expired messages of one status in batches of 1000, at most 10000
 * per call so maintenance yields to other work.
 *
 * @param string $status The terminal status
 * @param int    $days   The retention in days
 *
 * @return int Rows removed
 */
function api_queue_purge_status(string $status, int $days) : int {
	$total = 0;

	do {
		$result = db_execute_prepared('DELETE FROM queue_messages WHERE status = ? AND completed_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 1000', [$status, $days]);

		if (!$result) {
			throw new RuntimeException("Unable to purge $status queue messages.");
		}

		// Equivalent: db_affected_rows() already returns an int.
		$count = (int) db_affected_rows(); // @pest-mutate-ignore: RemoveIntegerCast
		$total += $count;
	} while ($count === 1000
		// Equivalent for 9999: the total only grows in steps of 1000.
		&& $total < 10000); // @pest-mutate-ignore: DecrementInteger

	return $total;
}

/**
 * Return expired database reservations of every queue to their queues, for
 * poller maintenance. Workers also reap their own queue on a timer.
 *
 * @return array{released: int, dead: int} Reservations changed, by outcome
 */
function api_queue_reap_all() : array {
	$totals = ['released' => 0, 'dead' => 0];

	if (function_exists('db_table_exists') && !db_table_exists('queue_messages')) {
		return $totals;
	}

	$queues = db_fetch_assoc_prepared('SELECT DISTINCT queue_name FROM queue_messages WHERE status = ? AND reserved_until < NOW()', ['reserved']);

	foreach (is_array($queues) ? $queues : [] as $row) {
		// One queue that cannot be reaped must not hold back the others.
		try {
			// Equivalent: PDO already returns this column with this type, and this file uses coercive typing.
			$reaped = (new CactiDatabaseQueueTransport((string) $row['queue_name']))->reapExpired(); // @pest-mutate-ignore: RemoveStringCast
		} catch (Throwable $e) {
			// Equivalent: %s and a coercive parameter format the value the same way.
			api_queue_log(sprintf("Unable to reap expired reservations of queue '%s': %s", (string) $row['queue_name'], $e->getMessage())); // @pest-mutate-ignore: RemoveStringCast

			continue;
		}

		$totals['released'] += $reaped['released'];
		$totals['dead']     += $reaped['dead'];
	}

	return $totals;
}

/**
 * Resolve the transport name for a queue: runtime route, configured route,
 * configured default, then 'database'. Invalid names are ignored, and an
 * invalid queue_transport_routes setting is logged.
 *
 * @param string $queue The queue name
 *
 * @return string The transport name
 */
function api_queue_transport_name(string $queue) : string {
	$setting   = api_queue_config_option('queue_transport_routes');
	$violation = api_queue_routes_violation($setting);

	// Log a bad setting once per process and value, not on every publish.
	if ($violation !== '' && !isset($GLOBALS['cacti_queue_route_errors'][$setting])) {
		// Equivalent: isset() is also true for a stored false.
		$GLOBALS['cacti_queue_route_errors'][$setting] = true; // @pest-mutate-ignore: TrueToFalse
		api_queue_log('Queue transport routes are invalid and the affected queues use the default transport: ' . $violation);
	}

	$value   = json_decode($setting, true);
	$routes  = is_array($value) ? $value : [];
	$runtime = $GLOBALS['cacti_queue_transport_routes'] ?? [];

	if (is_array($runtime)) {
		$routes = array_merge($routes, $runtime);
	}

	if (isset($routes[$queue]) && is_string($routes[$queue]) && api_queue_name_valid($routes[$queue], 'transport')) {
		return $routes[$queue];
	}

	$default = api_queue_config_option('queue_default_transport');

	if (api_queue_name_valid($default, 'transport')) {
		return $default;
	}

	return 'database';
}

/**
 * @param string $topic The routing topic
 *
 * @return string The first topic segment, used as the default queue
 */
function api_queue_topic_queue(string $topic) : string {
	$pos = strpos($topic, '.');

	return $pos === false ? $topic : substr($topic, 0, $pos);
}

/**
 * Read a setting; tests may substitute $GLOBALS['cacti_queue_config_reader'].
 *
 * @param string $name The settings name
 *
 * @return string The setting value
 */
function api_queue_config_option(string $name) : string {
	$reader = $GLOBALS['cacti_queue_config_reader'] ?? null;

	return (string) (is_callable($reader) ? $reader($name) : read_config_option($name));
}

/**
 * Run a plugin hook; tests may substitute $GLOBALS['cacti_queue_hook_provider'].
 *
 * @param string $hook  The hook name
 * @param mixed  $value The value passed through the hook
 *
 * @return mixed The value returned by the hook
 */
function api_queue_apply_hook(string $hook, mixed $value) : mixed {
	$provider = $GLOBALS['cacti_queue_hook_provider'] ?? null;

	return is_callable($provider) ? $provider($hook, $value) : api_plugin_hook_function($hook, $value);
}

/**
 * Write a single-line queue log entry; tests may substitute
 * $GLOBALS['cacti_queue_log_writer'].
 *
 * @param string $message The message to log
 *
 * @return void
 */
function api_queue_log(string $message) : void {
	// Messages can carry handler exception text; keep each entry on one line.
	// Equivalent: preg_replace() returns a string for a string subject and a valid pattern.
	$message = (string) preg_replace('/[\r\n]+/', ' ', $message); // @pest-mutate-ignore: RemoveStringCast
	$writer  = $GLOBALS['cacti_queue_log_writer'] ?? null;

	if (is_callable($writer)) {
		$writer($message);
	} else {
		cacti_log($message, false, 'QUEUE');
	}
}

/**
 * Return the Cacti database connection the db_* functions use.
 *
 * @return PDO The open connection
 */
function api_queue_connection() : PDO {
	$key        = ($GLOBALS['database_hostname'] ?? '') . ':' . ($GLOBALS['database_port'] ?? '') . ':' . ($GLOBALS['database_default'] ?? '');
	$connection = $GLOBALS['database_sessions'][$key] ?? null;

	if (!$connection instanceof PDO) {
		throw new RuntimeException('No Cacti database connection is open.');
	}

	return $connection;
}

/**
 * Tell whether a database error is a lock conflict that succeeds when the
 * operation runs again: a deadlock (1213), a lock wait timeout (1205), a
 * MariaDB snapshot isolation conflict (1020, "Record has changed since last
 * read") or any serialization failure (SQLSTATE 40001). The driver error number and the
 * SQLSTATE come from the PDOException itself.
 *
 * @param Throwable $error The error to classify
 *
 * @return bool True for a transient lock conflict
 */
function api_queue_is_transient_error(Throwable $error) : bool {
	if (!$error instanceof PDOException) {
		return false;
	}

	$info     = $error->errorInfo ?? [];
	$sqlstate = (string) ($info[0] ?? $error->getCode());

	// Equivalent for -1 and 1: neither is a lock error number.
	$errno = (int) ($info[1] ?? 0); // @pest-mutate-ignore: IncrementInteger,DecrementInteger

	return $sqlstate === '40001' || in_array($errno, [1020, 1205, 1213], true);
}

/**
 * Return the wait before retrying a database operation: half to all of
 * 20 ms doubled per earlier retry, at most one second.
 *
 * @param int          $attempt The attempt that just failed, starting at 1
 * @param Closure|null $random  fn (int $low, int $high) : int, random_int() by default
 *
 * @return int The wait in microseconds
 */
function api_queue_retry_delay(int $attempt, ?Closure $random = null) : int {
	// Equivalent above 6: 20 ms * 2^6 already exceeds the one-second cap.
	$cap     = 6; // @pest-mutate-ignore: IncrementInteger
	$ceiling = min(1000000, 20000 * 2 ** min($cap, max(0, $attempt - 1)));
	$random  = $random !== null ? $random : random_int(...);

	return $random(intdiv($ceiling, 2), $ceiling);
}

/**
 * Wait; tests may substitute $GLOBALS['cacti_queue_sleeper'].
 *
 * @param int $microseconds The wait
 *
 * @return void
 */
function api_queue_sleep(int $microseconds) : void {
	$sleeper = $GLOBALS['cacti_queue_sleeper'] ?? null;

	if (is_callable($sleeper)) {
		$sleeper($microseconds);
	} else {
		usleep($microseconds);
	}
}

/**
 * Read the clock; tests may substitute $GLOBALS['cacti_queue_clock'].
 *
 * @return int The current Unix time
 */
function api_queue_time() : int {
	$clock = $GLOBALS['cacti_queue_clock'] ?? null;

	// Equivalent: the clock returns an int, and the int return type coerces it anyway.
	return is_callable($clock) ? (int) $clock() : time(); // @pest-mutate-ignore: RemoveIntegerCast
}

/**
 * Roll back a failed claim. PDO throws when no transaction is open (for
 * example after a failed commit), and the claim failure is the error worth
 * reporting, so a rollback failure is ignored.
 *
 * @return void
 */
function api_queue_rollback() : void {
	try {
		db_rollback_transaction();
	} catch (Throwable $e) {
	}
}

/**
 * @param string $name The topic, queue or transport name
 * @param string $kind 'topic', 'queue' or 'transport'
 *
 * @return bool True when the name is valid for its kind
 */
function api_queue_name_valid(string $name, string $kind) : bool {
	$maximum = $kind === 'topic' ? 128 : 64;

	return strlen($name) <= $maximum && preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*\z/', $name) === 1;
}

/**
 * @param string $name The topic, queue or transport name
 * @param string $kind 'topic', 'queue' or 'transport'
 *
 * @return void
 */
function api_queue_validate_name(string $name, string $kind) : void {
	if (!api_queue_name_valid($name, $kind)) {
		throw new InvalidArgumentException("Invalid queue $kind '$name'.");
	}
}

/**
 * Read a publish option that must be text. Numbers and booleans are written
 * as text; arrays and objects are refused rather than cast to "Array".
 *
 * @param array  $options The publish options
 * @param string $name    The option to read
 * @param string $default The value used when the option is absent
 *
 * @return string The option value
 */
function api_queue_option_string(array $options, string $name, string $default) : string {
	$value = $options[$name] ?? $default;

	if (!is_scalar($value)) {
		throw new InvalidArgumentException("Queue option $name must be a scalar value.");
	}

	// Equivalent: a scalar coerces to the string return type exactly as the cast does.
	return (string) $value; // @pest-mutate-ignore: RemoveStringCast
}

/**
 * @param array  $options The publish options
 * @param string $name    The option to read
 *
 * @return string The option value, at most 255 bytes
 */
function api_queue_metadata_value(array $options, string $name) : string {
	$value = api_queue_option_string($options, $name, '');

	if (strlen($value) > 255) {
		throw new LengthException("Queue $name exceeds the 255 byte limit.");
	}

	return $value;
}

/**
 * @param array $value JSON-compatible data
 *
 * @return string The JSON encoding
 */
function api_queue_json_encode(array $value) : string {
	api_queue_validate_json_value($value);

	try {
		return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
	} catch (JsonException $e) {
		throw new InvalidArgumentException('Queue data must be valid JSON.', 0, $e);
	}
}

/**
 * Reject values JSON cannot represent faithfully, iteratively so deep input
 * cannot exhaust the stack.
 *
 * @param mixed $value The value to check
 *
 * @return void
 */
function api_queue_validate_json_value(mixed $value) : void {
	$pending = [[$value, 0]];

	while ($pending) {
		// Depth first, so the deepest branch is checked before its siblings.
		[$current, $depth] = array_pop($pending);

		if (is_array($current)) {
			if ($depth >= 512) {
				throw new InvalidArgumentException('Queue data exceeds the maximum JSON depth.');
			}

			foreach ($current as $item) {
				$pending[] = [$item, $depth + 1];
			}

			continue;
		}

		if ($current === null || is_string($current) || is_int($current) || is_bool($current) || (is_float($current) && is_finite($current))) {
			continue;
		}

		throw new InvalidArgumentException('Queue data must contain only JSON-compatible scalar and array values.');
	}
}

/**
 * @param string $value Stored JSON
 *
 * @return array The decoded array
 */
function api_queue_json_decode(string $value) : array {
	try {
		$decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
	} catch (JsonException $e) {
		throw new RuntimeException('Stored queue data is not valid JSON.', 0, $e);
	}

	if (!is_array($decoded)) {
		throw new RuntimeException('Stored queue data must decode to an array.');
	}

	return $decoded;
}

/**
 * @return string A new random message identifier, 32 lowercase hex characters
 */
function api_queue_message_id() : string {
	return bin2hex(random_bytes(16));
}

/**
 * @param string $id A candidate message identifier
 *
 * @return bool True for a 32 character lowercase hexadecimal identifier
 */
function api_queue_is_message_id(string $id) : bool {
	return preg_match('/^[0-9a-f]{32}\z/', $id) === 1;
}

/**
 * @param string $reason A failure description
 *
 * @return string The description as valid UTF-8, cut to fit a TEXT column without splitting a character
 */
function api_queue_limit_error(string $reason) : string {
	// A handler's exception text can carry bytes from a device or a binary
	// payload. A strict server refuses invalid UTF-8 in a utf8mb4 column, and
	// that failure would leave the delivery reserved and stop the worker.
	return mb_strcut(mb_scrub($reason, 'UTF-8'), 0, 65535, 'UTF-8');
}
