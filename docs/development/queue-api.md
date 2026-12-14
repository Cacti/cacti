# Queue API

Cacti's queue API is a small, self-contained queue interface in `lib/api_queue.php`. It has no Composer dependency. The built-in database transport works without another service; plugins can provide RabbitMQ, Apache Kafka, Redis Streams, Amazon SQS, or another broker without changing producers and handlers.

The API requires Cacti develop and PHP 8.3 or later. Provider plugins implement `CactiQueueTransportInterface` (`send`, `get`, `ack`, `reject`); Cacti supplies routing, safe serialization, handler registration, database defaults, and worker lifecycle management. Cacti does not load the file on every page: require it where it is used.

## Publishing and handling messages

Messages contain JSON-compatible data, never executable PHP callbacks or shell commands.

```php
require_once(CACTI_PATH_LIBRARY . '/api_queue.php');

api_queue_publish('reports.generate', ['report_id' => 42], [
	'priority'       => 75,
	'max_attempts'   => 5,
	'correlation_id' => 'web-request-123',
]);

api_queue_register_handler(
	'reports.generate',
	static function (CactiQueueMessage $message) : void {
		generate_report((int) $message->payload()['report_id']);
	}
);
```

Topics and queue names must use lowercase letters and numbers separated by `.`, `_`, or `-`. Without a route or explicit override, the queue is the first segment of the topic (`reports.generate` uses `reports`). Payloads default to the 256 KiB `queue_max_payload_bytes` limit, delayed delivery is capped at one year, and lower numeric priority values run first.

Run a worker for each queue:

```console
php cli/queue_worker.php --queue=reports
php cli/queue_worker.php --queue=reports --once
```

Without `--once` or a positive `--time-limit`, the worker runs until it receives SIGTERM or SIGINT. Run it under the operating system's service manager and restart it on failure. The worker is `CactiQueueWorker`: it claims a delivery, runs its handler, then acknowledges or rejects it, with Cacti logging, signal handling, and database visibility leases around it. A message that cannot be decoded is dead-lettered and logged, and a stale receipt after a lease expiry is logged as a duplicate delivery; neither stops the worker. When the database keeps reporting lock conflicts, the worker logs them and waits 2, 4, 8 and up to 60 seconds before polling again instead of exiting; a delivery that could not be acknowledged for that reason keeps its reservation and is delivered again after its lease expires. Other errors still end the worker, so the service manager restarts it with a fresh connection.

The repository includes `service/cacti-queue@.service` as a hardened systemd template. It runs as `apache:apache`, matching the existing Cacti daemon service, and starts after a local `mariadb.service`, `mysqld.service` or `mysql.service` when one exists. It does not start a database server; add `Wants=` for a local server in a drop-in if the worker should start it. The file system is read-only to the worker apart from Cacti's `log` and `rra` directories (`ReadWritePaths=`), and the worker has no capabilities, no device access, only UNIX and IP sockets, and the `@system-service` system calls; `systemd-analyze security` rates it 2.7 (OK). `MemoryDenyWriteExecute=` is not set because PHP's PCRE JIT, on by default, and an enabled opcache JIT need writable executable memory. Override the account, the PHP and Cacti paths and `ReadWritePaths=` with a drop-in (`systemctl edit cacti-queue@.service`) for installations that differ, including any directory a handler writes to, then enable one instance per queue (for example, `cacti-queue@reports.service`).

A worker decodes only `CactiQueueMessage` and message classes registered in that worker: with `api_queue_register_message_class()`, as the target of `api_queue_register_handler()`, or as a class key returned by the `queue_handlers` hook (such a class must already be loaded; a hook key is never autoloaded). The broker-supplied type must match a registered name exactly before Cacti calls `class_exists()`, so a registered class may be autoloaded but no other name ever reaches an autoloader. A plugin message class that is handled by topic must still be registered with `api_queue_register_message_class()`.

A message whose type is a well-formed class name that the worker has not registered, or whose registered class cannot be loaded, may be meant for a plugin that is not loaded in that process yet. The database transport returns it to the queue with the usual retry backoff and dead-letters it after `max_attempts` deliveries, logging each attempt. A malformed type, a registered class that does not implement `CactiQueueMessageInterface`, or a body that cannot be decoded is dead-lettered on its first delivery. Provider transports receive `CactiQueueUnregisteredMessageException` for the retryable case and `CactiQueueMessageException` otherwise; both implement `CactiQueueDecodeExceptionInterface`.

The consumer, not the message, sets the payload limit. Every raw body is checked against the `queue_max_payload_bytes` setting (Maximum Message Size on the Queue settings tab; default 262144, minimum 1024, maximum 67108864) before it is decoded, for the database and provider transports alike. A message header can lower that limit for its own body but cannot raise it. Producers use the same setting: `api_queue_publish()` and `api_queue_dispatch_message()` default `max_payload_bytes` to it and clamp a larger value down to it, and the database transport's `send()` refuses a larger body, so a message that consumers would refuse fails when it is published instead of being dead-lettered later.

Workers acknowledge successful handling. Exceptions cause retries with exponential backoff (2^attempts seconds, at most one hour) until `max_attempts`, after which the database transport records the message as `dead`. A received envelope's `CactiQueueReceiptStamp` reports the attempt number and `redeliveryCount()`. Database workers claim with `SELECT ... FOR UPDATE SKIP LOCKED` inside a transaction, so concurrent workers take different messages without waiting on each other. Claiming does not reclaim expired leases. The lease reaper (`CactiDatabaseQueueTransport::reapExpired()`) does that: each worker runs it for its own queue on its first poll and then at most every `--reap-interval` seconds (default 60), and primary-poller maintenance runs it for every queue. The reaper first finds expired reservations, oldest id first, without locking them (through the `queue_reap` index), then locks only those rows by primary key with `FOR UPDATE SKIP LOCKED` and updates each one by primary key. It skips a row a worker is settling instead of waiting on it, and it never locks a live reservation, so acknowledgements do not wait for it. Expired leases are returned to the queue only while delivery attempts remain; exhausted messages are moved to the dead-letter state. Delivery is at least once, so handlers must be idempotent.

Claims, acknowledgements, rejections, lease renewals and the reaper retry a deadlock (error 1213), a lock wait timeout (1205), a MariaDB snapshot isolation conflict (1020) or any serialization failure (SQLSTATE 40001) up to five times, waiting a jittered 10 ms to 1 s between tries, and then throw `CactiQueueTransientException`. They read the error from the `PDOException` and do not depend on `lib/database.php`'s own retry. A conflict inside a transaction the caller opened is reported at once, because the transport cannot repeat the caller's work: after a deadlock the server has rolled that transaction back, and after a lock wait timeout only the failed statement was undone and the caller's transaction is still open.

The database visibility lease defaults to 3600 seconds and can be changed with `queue_lease_seconds` or `--lease=seconds`. Set it above the longest normal handler duration. A long-running handler must call `api_queue_renew($message)` periodically (typically before one third of the lease elapses); stale acknowledgements, retries, and renewals fail instead of silently changing a reclaimed message.

Primary-poller maintenance first returns expired reservations of every queue (a queue that cannot be reaped is logged and skipped), then removes completed messages after 7 days and dead messages after 90 days in bounded batches of at most 10,000 rows per run. Completed payloads and metadata remain available during retention for diagnosis. Override the windows with `queue_completed_retention_days` and `queue_dead_retention_days`. Inspect health and dead letters, requeue a repaired message, or run retention explicitly with:

```console
php cli/queue_admin.php --queue=reports --health
php cli/queue_admin.php --queue=reports --dead --limit=50
php cli/queue_admin.php --queue=reports --requeue=550e8400e29b41d4a716446655440000
php cli/queue_admin.php --queue=reports --purge
```

## Message bus

Register routes, middleware and observers on `api_queue_bus()` during process startup. Producers and workers each have their own bus. The existing `api_queue_publish()` and `api_queue_dispatch_message()` functions use it automatically.

```php
$bus = api_queue_bus();
$bus->route('reports.*', 'batch');
$bus->route('reports.preview', 'interactive');

$bus->useMiddleware(static function (CactiQueueEnvelope $envelope, callable $next, string $phase) : CactiQueueEnvelope {
	if ($phase === CactiQueueMessageBus::RECEIVED) {
		check_report_permissions($envelope->getMessage());
	}

	return $next($envelope);
});

$bus->on(CactiQueueMessageBus::FAILED, static function (CactiQueueEnvelope $envelope, Throwable $error) : void {
	api_queue_log($error->getMessage());
});
```

`dispatch()` sends a message to a transport. The first matching destination wins in this order.

1. The producer's explicit `queue` option.
2. An exact topic, then the concrete message class.
3. The longest dotted prefix, then `*`.
4. The first topic segment.

The queue selects a provider using the transport routes below. A worker calls `handle()` locally, so receiving a routed message cannot publish it again. Use `dispatchSync($message)` to invoke the handler immediately. Read its return value from `$envelope->last(CactiQueueHandledStamp::class)?->result`. The serializer omits this stamp.

Middleware runs in registration order on both paths. Pass the envelope to `$next` once and return its result. Preserve the producer's queue stamp when changing a message. Returning without calling `$next` consumes the message. A worker acknowledges this outcome. Throw an exception to reject delivery.

Observers receive the envelope and an optional error. The bus emits `sending` or `received` before middleware, then `sent` or `handled` after a successful delivery. A thrown error emits `failed` and propagates to the caller. Observer errors are logged on a best-effort basis. These events describe dispatch and handling. The worker settles its receipt afterwards.

## Delivery retries

The database transport retries ordinary handler failures after 2, 4, 8 and then progressively more seconds up to one hour. Pass a `retry_strategy` to `CactiDatabaseQueueTransport` to change the schedule. For example, `new CactiQueueRetryStrategy(delay: 5, multiplier: 2, max_delay: 300, jitter: 0.1)` varies each delay by up to ten percent within a five-minute cap.

Throw `CactiQueueRecoverableException('Provider busy', 30)` to request a specific delay in seconds, subject to the cap. Throw `CactiQueueUnrecoverableException` to dead-letter immediately. The delivery count always respects `max_attempts`. Provider plugins can inspect `retryable` and `retry_delay` on the failure stamp when rejecting a delivery.

## Provider plugins

A plugin registers a named factory through the `queue_transports` hook. The resulting object must implement `CactiQueueTransportInterface`. Encode and decode broker data with `CactiQueueSerializer` or an equivalently strict JSON serializer implementing `CactiQueueSerializerInterface`; do not use native PHP object serialization for broker data.

The database transport also takes a serializer: `new CactiDatabaseQueueTransport($queue, $lease, $serializer)`. It stores whatever object that serializer can encode. The default `CactiQueueSerializer` accepts only `CactiQueueMessageInterface` messages; a custom serializer may accept any other object it can encode and decode safely. The row keeps the message class in `message_type` and the delivery policy in its own columns. Any other serializer headers are stored in the row's metadata and passed back to `decode()` along with `type`. The encoded metadata must fit the 65535-byte `metadata` column, so `send()` throws a `LengthException` for larger headers. Keep headers small; put large data in the body.

```php
function rabbitmq_queue_transports(array $transports) : array {
	$transports['rabbitmq'] = static function (string $queue) : CactiQueueTransportInterface {
		return create_rabbitmq_transport($queue, new CactiQueueSerializer());
	};

	return $transports;
}

api_plugin_register_hook(
	'rabbitmq',
	'queue_transports',
	'rabbitmq_queue_transports',
	'queue.php'
);
```

A RabbitMQ or SQS adapter maps one Cacti queue to a broker queue. A Kafka adapter normally maps the Cacti queue to a Kafka topic and uses the message topic as a header; its `ack` operation commits the consumer offset. Broker-specific connection, serialization, and redelivery details remain inside the adapter.

Handlers may also be contributed through the `queue_handlers` hook by returning the topic-to-callable map with plugin handlers added.
When both a topic handler and a message-class handler are registered for the same message, the more specific topic handler takes precedence and only that handler runs.
A custom message class is accepted from a broker only after it is registered with `api_queue_register_message_class()`, `api_queue_register_handler()` or the `queue_handlers` hook. Only an exactly registered name is ever autoloaded.

## Routing

`queue_default_transport` selects the default provider and `queue_transport_routes` contains an optional JSON object for per-queue routing:

```json
{
	"reports": "rabbitmq",
	"discovery": "kafka"
}
```

Routes may also be set at runtime with `api_queue_route()`. If no route is configured, Cacti uses the built-in `database` transport.

The settings page refuses to save routes that are not a JSON object, that name an invalid queue or transport, or that route to a transport not registered in the web process (the built-in `database` transport, `api_queue_register_transport()`, or the `queue_transports` hook). Offer provider transports through the hook so they can be routed from the settings page. If the stored value is still invalid at runtime, for example after a direct database edit, Cacti logs the problem once per process and the affected queues use the default transport.

One installation may route different queues to different providers at the same time. Transport implementations should provide durable publication, make acknowledgement explicit, and reclaim deliveries whose lease or broker visibility timeout expires. Providers may additionally implement `CactiQueueAdminTransportInterface` to expose non-sensitive health and dead-letter operations through `queue_admin.php`.

## Verification

The PHP 8.3 CI job runs the queue unit suite and the database integration suite on MariaDB 12.3 and MySQL 8.4 with Xdebug, publishes a text report, and enforces 100% line coverage for `lib/api_queue.php`.

Run the full producer-to-worker path in disposable PHP and MySQL 8.4 containers with:

```console
tests/e2e/queue/run.sh
```

The E2E test installs a test-only plugin handler, publishes two messages through `api_queue_publish()`, starts two concurrent worker processes, and verifies distinct handling, lease renewal, acknowledgement state, admin health, and invalid CLI argument handling. Its Compose project, database, network, and volumes are removed on exit.
