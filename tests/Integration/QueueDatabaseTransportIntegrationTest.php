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

require_once dirname(__DIR__) . '/Helpers/UnitStubs.php';

defined('IN_CACTI_INSTALL') || define('IN_CACTI_INSTALL', true);

require_once dirname(__DIR__, 2) . '/lib/functions.php';

defined('POLLER_VERBOSITY_DEBUG') || define('POLLER_VERBOSITY_DEBUG', 5);

require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/plugins.php';
require_once dirname(__DIR__, 2) . '/lib/api_queue.php';

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('affected_rows', 'database_details', 'database_log', 'database_total_queries', 'error_logged');
});

beforeEach(function () {
	$dsn = getenv('CACTI_QUEUE_TEST_DSN');

	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
		return;
	}

	preg_match('/host=([^;]+)/', $dsn, $host_match);
	preg_match('/port=([^;]+)/', $dsn, $port_match);
	preg_match('/dbname=([^;]+)/', $dsn, $database_match);
	$host     = $host_match[1] ?? '127.0.0.1';
	$port     = $port_match[1] ?? '3306';
	$database = $database_match[1] ?? 'cacti_queue_test';

	if (!preg_match('/(?:^|_)test(?:_|$)/i', $database)) {
		throw new RuntimeException('CACTI_QUEUE_TEST_DSN must name a dedicated test database.');
	}

	$username       = (string) (getenv('CACTI_QUEUE_TEST_USER') ?: 'root');
	$password       = (string) (getenv('CACTI_QUEUE_TEST_PASSWORD') ?: '');
	$this->db       = new PDO($dsn, $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$this->dsn      = $dsn;
	$this->username = $username;
	$this->password = $password;

	$GLOBALS['database_hostname']                          = $host;
	$GLOBALS['database_port']                              = $port;
	$GLOBALS['database_default']                           = $database;
	$GLOBALS['database_sessions']["$host:$port:$database"] = $this->db;
	$GLOBALS['config']                                     = ['DEBUG_SQL_CONNECT' => false, 'DEBUG_SQL_CMD' => false];
	$GLOBALS['database_total_queries']                     = 0;
	$GLOBALS['database_log']                               = false;
	$GLOBALS['error_logged']                               = [];
	$GLOBALS['affected_rows']                              = [];
	$GLOBALS['database_details']                           = [];
	$GLOBALS['cacti_queue_test_log']                       = [];
	$GLOBALS['cacti_queue_log_writer']                     = static function (string $message) : void {
		$GLOBALS['cacti_queue_test_log'][] = $message;
	};

	$table_exists = $this->db->query("SHOW TABLES LIKE 'queue_messages'")->fetchColumn();

	if ($table_exists !== false) {
		$rows = (int) $this->db->query('SELECT COUNT(*) FROM queue_messages')->fetchColumn();

		if ($rows > 0) {
			throw new RuntimeException('Refusing to replace a non-empty queue_messages table.');
		}

		$this->db->exec('DROP TABLE queue_messages');
	}

	// Test the schema a fresh install creates, not a copy that can drift from it.
	$this->db->exec(queue_test_table_definition());
})->skip(fn () => !is_string(getenv('CACTI_QUEUE_TEST_DSN')) || !str_starts_with(getenv('CACTI_QUEUE_TEST_DSN'), 'mysql:'), 'Set CACTI_QUEUE_TEST_DSN to a dedicated MySQL/MariaDB test database.');

afterEach(function () {
	unset($GLOBALS['cacti_queue_log_writer'], $GLOBALS['cacti_queue_test_log'], $GLOBALS['cacti_queue_sleeper'], $GLOBALS['cacti_queue_test_sleeps']);

	if (isset($this->other) && $this->other instanceof PDO && $this->other->inTransaction()) {
		$this->other->rollBack();
	}

	if (isset($this->db) && $this->db instanceof PDO) {
		$this->db->exec('DROP TABLE IF EXISTS queue_messages');
	}
});

it('stores serializer headers with the message and hands them back on delivery', function () {
	$serializer = new class () implements CactiQueueSerializerInterface {
		public array $decoded = [];

		public function encode(CactiQueueEnvelope $envelope) : array {
			return ['body' => json_encode($envelope->getMessage()->getArrayCopy(), JSON_THROW_ON_ERROR), 'headers' => ['type' => $envelope->getMessage()::class, 'version' => '7', 'stamps' => '[1]']];
		}

		public function decode(array $encodedEnvelope) : CactiQueueEnvelope {
			$this->decoded[] = $encodedEnvelope['headers'];

			return new CactiQueueEnvelope(new ArrayObject(json_decode($encodedEnvelope['body'], true, 512, JSON_THROW_ON_ERROR)));
		}
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60, $serializer);
	$transport->send(new CactiQueueEnvelope(new ArrayObject(['a' => 1]), [new CactiQueueStamp('reports')]));

	$row      = $this->db->query('SELECT topic, message_type, metadata FROM queue_messages')->fetch(PDO::FETCH_ASSOC);
	$messages = queue_test_messages($transport->get());

	expect($row['topic'])->toBe('reports')
		->and($row['message_type'])->toBe(ArrayObject::class)
		->and(json_decode($row['metadata'], true)['headers'])->toBe(['version' => '7', 'stamps' => '[1]'])
		->and($serializer->decoded)->toBe([['type' => ArrayObject::class, 'version' => '7', 'stamps' => '[1]']])
		->and($messages[0]->getMessage()->getArrayCopy())->toBe(['a' => 1]);
});

it('refuses serializer headers that do not fit the metadata column', function () {
	$overhead  = strlen(json_encode(['schema' => 'cacti.queue.v3', 'created_at' => gmdate('c'), 'correlation_id' => '', 'headers' => ['pad' => '']], JSON_UNESCAPED_SLASHES));
	$transport = static fn (int $bytes) : CactiDatabaseQueueTransport => new CactiDatabaseQueueTransport('reports', 60, new class ($bytes) implements CactiQueueSerializerInterface {
		public function __construct(private int $bytes) {
		}

		public function encode(CactiQueueEnvelope $envelope) : array {
			return ['body' => '{}', 'headers' => ['pad' => str_repeat('h', $this->bytes)]];
		}

		public function decode(array $encodedEnvelope) : CactiQueueEnvelope {
			return new CactiQueueEnvelope(new ArrayObject());
		}
	});

	expect(fn () => $transport(65535 - $overhead + 1)->send(new CactiQueueEnvelope(new ArrayObject(), [new CactiQueueStamp('reports')])))
		->toThrow(LengthException::class, 'Queue metadata exceeds the 65535 byte column limit.')
		->and((int) $this->db->query('SELECT COUNT(*) FROM queue_messages')->fetchColumn())->toBe(0);

	$transport(65535 - $overhead)->send(new CactiQueueEnvelope(new ArrayObject(), [new CactiQueueStamp('reports')]));

	expect((int) $this->db->query('SELECT LENGTH(metadata) FROM queue_messages')->fetchColumn())->toBe(65535);
});

it('keeps the stored message type when stored headers name another type', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope(['x' => 1]));
	$this->db->exec('UPDATE queue_messages SET metadata = JSON_SET(CONVERT(metadata USING utf8mb4), "$.headers", JSON_OBJECT("type", "stdClass"))');

	$messages = queue_test_messages($transport->get());

	expect($messages[0]->getMessage())->toBeInstanceOf(CactiQueueMessage::class);
});

it('stores no header metadata for the default serializer', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));

	expect(json_decode((string) $this->db->query('SELECT metadata FROM queue_messages')->fetchColumn(), true))->not->toHaveKey('headers');
});

it('returns no messages when the queue is idle', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);

	expect(queue_test_messages($transport->get()))->toBe([]);
});

it('claims lower numeric priorities first', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);

	foreach ([90, 10, 50] as $index => $priority) {
		$transport->send(queue_test_envelope([], $priority));
	}

	$claimed = [];

	while ($messages = queue_test_messages($transport->get())) {
		$claimed[] = api_queue_stamp($messages[0])->priority();
		$transport->ack($messages[0]);
	}

	expect($claimed)->toBe([10, 50, 90]);
});

it('claims, renews, rejects stale receipts, and acknowledges a message', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope(['report_id' => 42], 50, 3));

	$messages = queue_test_messages($transport->get());
	expect($messages)->toHaveCount(1)
		->and($messages[0]->last(CactiQueueReceiptStamp::class)->attempt())->toBe(1)
		->and(queue_test_messages($transport->get()))->toBe([]);

	$transport->touch($messages[0], 120);
	$receipt = $messages[0]->last(CactiQueueReceiptStamp::class);
	$stale   = $messages[0]->withoutAll(CactiQueueReceiptStamp::class)->with(new CactiQueueReceiptStamp($receipt->id(), str_repeat('0', 48), 1));
	expect(fn () => $transport->ack($stale))->toThrow(RuntimeException::class, 'stale');
	expect(fn () => $transport->reject($stale))->toThrow(CactiQueueStaleReceiptException::class, 'stale');

	$transport->ack($messages[0]);
	$row = $this->db->query('SELECT status, payload FROM queue_messages')->fetch(PDO::FETCH_ASSOC);
	expect($row['status'])->toBe('completed')
		->and(json_decode($row['payload'], true))->toBe(['topic' => 'reports.generate', 'payload' => ['report_id' => 42]]);

	$this->db->exec('UPDATE queue_messages SET completed_at = DATE_SUB(NOW(), INTERVAL 2 DAY)');
	expect($transport->purge(1, 90))->toBe(['completed' => 1, 'dead' => 0]);
});

it('retries a recoverable rejection and reports queue health', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([], 50, 3));
	$message = queue_test_messages($transport->get())[0];
	$transport->reject($message->with(new CactiQueueFailureStamp('try again')));

	$row = $this->db->query('SELECT status, attempts, last_error FROM queue_messages')->fetch(PDO::FETCH_ASSOC);
	expect($row)->toMatchArray(['status' => 'pending', 'attempts' => 1, 'last_error' => 'try again'])
		->and($transport->health()['counts']['pending'])->toBe(1);
});

it('dead-letters exhausted and corrupt messages and can requeue them', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([], 50, 1));
	$message = queue_test_messages($transport->get())[0];
	$transport->reject($message->with(new CactiQueueFailureStamp('handler failed')));

	expect($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('dead')
		->and($transport->dead())->toHaveCount(1);

	$transport->requeue(api_queue_message_id_from_envelope($message));
	expect($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('pending');

	$this->db->exec('DELETE FROM queue_messages');
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, available_at)
		VALUES ('550e8400e29b41d4a716446655440002', 'reports', 'reports.generate', 'CactiQueueMessage', '{', '{}', 'pending', NOW())");
	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('dead')
		->and($GLOBALS['cacti_queue_test_log'][0])->toContain('550e8400e29b41d4a716446655440002');
});

it('returns a message of an unregistered type to the queue for a bounded retry', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, available_at, max_attempts)
		VALUES ('550e8400e29b41d4a716446655440040', 'reports', 'reports.generate', 'CactiNotYetLoadedQueueMessage', '{}', '{}', 'pending', NOW(), 2)");
	$reason = "Queue message type 'CactiNotYetLoadedQueueMessage' is not registered in this process.";

	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT status, attempts, last_error, available_at > NOW() AS backed_off FROM queue_messages')->fetch(PDO::FETCH_ASSOC))
		->toMatchArray(['status' => 'pending', 'attempts' => 1, 'last_error' => $reason, 'backed_off' => 1])
		->and($GLOBALS['cacti_queue_test_log'])->toBe(["Queue message '550e8400e29b41d4a716446655440040' on 'reports' will be retried: $reason"]);

	$this->db->exec('UPDATE queue_messages SET available_at = NOW()');

	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT status, attempts FROM queue_messages')->fetch(PDO::FETCH_ASSOC))->toMatchArray(['status' => 'dead', 'attempts' => 2])
		->and($GLOBALS['cacti_queue_test_log'][1])->toBe("Queue message '550e8400e29b41d4a716446655440040' on 'reports' was moved to the dead-letter state: $reason");
});

it('rejects invalid and missing dead-letter identifiers', function () {
	$transport = new CactiDatabaseQueueTransport('reports');

	expect(fn () => $transport->requeue('not-a-uuid'))->toThrow(InvalidArgumentException::class, 'hexadecimal')
		->and(fn () => $transport->requeue('550e8400e29b41d4a716446655440000'))->toThrow(RuntimeException::class, 'not found');
});

it('dead-letters invalid delivery metadata instead of leaving a poison reservation', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$this->db->exec("UPDATE queue_messages SET metadata = '{'");

	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT status, last_error FROM queue_messages')->fetch(PDO::FETCH_ASSOC))->toMatchArray(['status' => 'dead', 'last_error' => 'Stored queue data is not valid JSON. Syntax error'])
		->and(queue_test_messages($transport->get()))->toBe([]);
});

it('fails closed when persistence or claim database operations fail', function () {
	$transport = new CactiDatabaseQueueTransport('reports');
	$this->db->exec('DROP TABLE queue_messages');

	expect(fn () => $transport->send(queue_test_envelope([])))->toThrow(RuntimeException::class, 'persist')
		->and(fn () => $transport->get())->toThrow(RuntimeException::class, 'claim')
		->and(fn () => $transport->reapExpired())->toThrow(RuntimeException::class, 'reap expired');
});

it('fails closed when claiming or releasing a lease is refused', function () {
	$transport = new CactiDatabaseQueueTransport('reports');
	$transport->send(queue_test_envelope([]));
	$this->db->exec("CREATE TRIGGER queue_fail_reserved BEFORE UPDATE ON queue_messages FOR EACH ROW
		BEGIN IF NEW.status = 'reserved' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'claim refused'; END IF; END");
	expect(fn () => $transport->get())->toThrow(RuntimeException::class, 'claim');
	$this->db->exec('DROP TRIGGER queue_fail_reserved');

	$this->db->exec("UPDATE queue_messages SET status = 'reserved', reserved_until = DATE_SUB(NOW(), INTERVAL 1 SECOND), attempts = 1, max_attempts = 2");
	$this->db->exec("CREATE TRIGGER queue_fail_pending BEFORE UPDATE ON queue_messages FOR EACH ROW
		BEGIN IF NEW.status = 'pending' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'release refused'; END IF; END");
	expect(fn () => $transport->reapExpired())->toThrow(RuntimeException::class, 'reap expired')
		->and($this->db->inTransaction())->toBeFalse()
		->and($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('reserved');
});

it('fails closed when queue diagnostics cannot be read', function () {
	$transport = new CactiDatabaseQueueTransport('reports');
	$this->db->exec('DROP TABLE queue_messages');

	expect(fn () => $transport->health())->toThrow(RuntimeException::class, 'Unable to read queue health')
		->and(fn () => $transport->dead())->toThrow(RuntimeException::class, 'Unable to read dead-letter queue messages')
		->and(api_queue_purge_all())->toBe(['completed' => 0, 'dead' => 0])
		->and(fn () => api_queue_purge_status('completed', 7))->toThrow(RuntimeException::class, 'Unable to purge');
});

it('fails closed when terminal purges are refused', function () {
	$transport = new CactiDatabaseQueueTransport('reports');
	$this->db->exec("INSERT INTO queue_messages (message_id, queue_name, topic, message_type, payload, metadata, status, completed_at)
		VALUES ('550e8400e29b41d4a716446655440010', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'completed', DATE_SUB(NOW(), INTERVAL 8 DAY))");
	$this->db->exec("CREATE TRIGGER queue_fail_completed_delete BEFORE DELETE ON queue_messages FOR EACH ROW
		BEGIN IF OLD.status = 'completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'completed purge refused'; END IF; END");
	expect(fn () => $transport->purge(7, 90))->toThrow(RuntimeException::class, 'completed');
	$this->db->exec('DROP TRIGGER queue_fail_completed_delete');
	$this->db->exec("UPDATE queue_messages SET status = 'dead', completed_at = DATE_SUB(NOW(), INTERVAL 91 DAY)");
	$this->db->exec("CREATE TRIGGER queue_fail_dead_delete BEFORE DELETE ON queue_messages FOR EACH ROW
		BEGIN IF OLD.status = 'dead' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'dead purge refused'; END IF; END");
	expect(fn () => $transport->purge(7, 90))->toThrow(RuntimeException::class, 'dead');
});

it('reclaims an expired lease and reaps it after exhausting attempts', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([], 50, 2));
	queue_test_messages($transport->get());
	$this->db->exec('UPDATE queue_messages SET reserved_until = DATE_SUB(NOW(), INTERVAL 1 SECOND)');
	expect($transport->reapExpired())->toBe(['released' => 1, 'dead' => 0]);
	$reclaimed = queue_test_messages($transport->get());
	expect($reclaimed)->toHaveCount(1)
		->and($reclaimed[0]->last(CactiQueueReceiptStamp::class)->attempt())->toBe(2);

	$this->db->exec('UPDATE queue_messages SET reserved_until = DATE_SUB(NOW(), INTERVAL 1 SECOND)');
	expect($transport->reapExpired())->toBe(['released' => 0, 'dead' => 1])
		->and($this->db->query('SELECT status, last_error FROM queue_messages')->fetch(PDO::FETCH_ASSOC))
		->toMatchArray(['status' => 'dead', 'last_error' => 'Visibility lease expired after the maximum delivery attempts.']);
});

it('leaves expired leases to the reaper instead of reclaiming them on every claim', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	queue_test_messages($transport->get());
	$this->db->exec('UPDATE queue_messages SET reserved_until = DATE_SUB(NOW(), INTERVAL 1 SECOND)');

	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('reserved');
});

it('reaps only expired leases of its own queue, oldest id first and up to the limit', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, reserved_until, reservation_token, attempts, max_attempts)
		VALUES
		('550e8400e29b41d4a716446655440020', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('a', 48), 1, 5),
		('550e8400e29b41d4a716446655440021', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('b', 48), 5, 5),
		('550e8400e29b41d4a716446655440022', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('c', 48), 1, 5),
		('550e8400e29b41d4a716446655440023', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_ADD(NOW(), INTERVAL 1 MINUTE), REPEAT('d', 48), 1, 5),
		('550e8400e29b41d4a716446655440024', 'discovery', 'discovery.run', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('e', 48), 1, 5),
		('550e8400e29b41d4a716446655440025', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'pending', NULL, NULL, 0, 5)");
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$status    = fn () : array => $this->db->query('SELECT message_id, status, reservation_token, reserved_until IS NULL AS cleared FROM queue_messages ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

	expect($transport->reapExpired(2))->toBe(['released' => 1, 'dead' => 1])
		->and(array_column($status(), 'status'))->toBe(['pending', 'dead', 'reserved', 'reserved', 'reserved', 'pending'])
		->and($status()[0]['reservation_token'])->toBeNull()
		->and((int) $status()[0]['cleared'])->toBe(1)
		->and($transport->reapExpired())->toBe(['released' => 1, 'dead' => 0])
		->and(array_column($status(), 'status'))->toBe(['pending', 'dead', 'pending', 'reserved', 'reserved', 'pending'])
		->and($transport->reapExpired(0))->toBe(['released' => 0, 'dead' => 0]);
});

it('skips a reservation another session holds while reaping', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope(['n' => 1]));
	$transport->send(queue_test_envelope(['n' => 2]));
	queue_test_messages($transport->get());
	queue_test_messages($transport->get());
	$this->db->exec('UPDATE queue_messages SET reserved_until = DATE_SUB(NOW(), INTERVAL 1 SECOND)');

	$this->db->exec('SET SESSION innodb_lock_wait_timeout = 1');
	$this->other = new PDO($this->dsn, $this->username, $this->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$this->other->beginTransaction();
	$first = (int) $this->db->query('SELECT MIN(id) FROM queue_messages')->fetchColumn();
	$this->other->query("SELECT id FROM queue_messages WHERE id = $first FOR UPDATE")->fetchAll();

	$started = microtime(true);

	expect($transport->reapExpired())->toBe(['released' => 1, 'dead' => 0])
		->and(microtime(true) - $started)->toBeLessThan(1.0)
		->and($this->db->query("SELECT status FROM queue_messages WHERE id = $first")->fetchColumn())->toBe('reserved');
});

it('reaps expired leases of every queue for poller maintenance', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, reserved_until, reservation_token, attempts, max_attempts)
		VALUES
		('550e8400e29b41d4a716446655440030', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('a', 48), 1, 5),
		('550e8400e29b41d4a716446655440031', 'discovery', 'discovery.run', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('b', 48), 1, 1),
		('550e8400e29b41d4a716446655440032', 'discovery', 'discovery.run', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_ADD(NOW(), INTERVAL 1 MINUTE), REPEAT('c', 48), 1, 1)");

	expect(api_queue_reap_all())->toBe(['released' => 1, 'dead' => 1])
		->and(api_queue_reap_all())->toBe(['released' => 0, 'dead' => 0]);

	$this->db->exec('DROP TABLE queue_messages');

	expect(api_queue_reap_all())->toBe(['released' => 0, 'dead' => 0]);
});

it('keeps reaping other queues when one queue cannot be reaped', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, reserved_until, reservation_token, attempts, max_attempts)
		VALUES
		('550e8400e29b41d4a716446655440050', 'Bad Queue', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('a', 48), 1, 5),
		('550e8400e29b41d4a716446655440051', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('b', 48), 1, 5)");

	expect(api_queue_reap_all())->toBe(['released' => 1, 'dead' => 0])
		->and($this->db->query("SELECT status FROM queue_messages WHERE queue_name = 'reports'")->fetchColumn())->toBe('pending')
		->and($GLOBALS['cacti_queue_test_log'])->toBe(["Unable to reap expired reservations of queue 'Bad Queue': Invalid queue queue 'Bad Queue'."]);
});

it('renews an expired lease from now by at least one second', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	$this->db->exec('SET timestamp = 1800000000');
	$this->db->exec('UPDATE queue_messages SET reserved_until = FROM_UNIXTIME(1799999990)');

	$transport->touch($message, 0);

	expect((int) $this->db->query('SELECT UNIX_TIMESTAMP(reserved_until) FROM queue_messages')->fetchColumn())->toBe(1800000001);
});

it('refuses to renew a reservation it no longer holds', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	$transport->ack($message);

	expect(fn () => $transport->touch($message, 60))->toThrow(CactiQueueStaleReceiptException::class, 'lease renewal was refused');
});

it('caps the retry delay at one hour', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([], 50, 20));
	$message = queue_test_messages($transport->get())[0];
	$this->db->exec('UPDATE queue_messages SET attempts = 12');
	$this->db->exec('SET timestamp = 1800000000');

	$transport->reject($message);

	expect((int) $this->db->query('SELECT UNIX_TIMESTAMP(available_at) FROM queue_messages')->fetchColumn())->toBe(1800003600);
});

it('reaps nothing for a limit below one and at most 10000 reservations a call', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, reserved_until, reservation_token, attempts, max_attempts)
		SELECT CONCAT('0000000000000000', LPAD(sequence_number, 16, '0')),
			'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'reserved', DATE_SUB(NOW(), INTERVAL 1 MINUTE), REPEAT('a', 48), 1, 5
		FROM (
			SELECT ones.d + tens.d * 10 + hundreds.d * 100 + thousands.d * 1000 + ten_thousands.d * 10000 AS sequence_number
			FROM (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) ones
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) tens
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) hundreds
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) thousands
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1) ten_thousands
		) numbered
		ORDER BY sequence_number
		LIMIT 10001");
	$transport = new CactiDatabaseQueueTransport('reports', 60);

	expect($transport->reapExpired(-5))->toBe(['released' => 0, 'dead' => 0])
		->and($transport->reapExpired(20000))->toBe(['released' => 10000, 'dead' => 0])
		->and($transport->reapExpired(1))->toBe(['released' => 1, 'dead' => 0])
		->and($transport->reapExpired(20000))->toBe(['released' => 0, 'dead' => 0]);
});

it('reports transport errors with exception code 0', function () {
	$GLOBALS['cacti_queue_sleeper'] = static function (int $microseconds) : void {
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	$errors  = [];

	foreach (['45000', '40001'] as $sqlstate) {
		$this->db->exec('DROP TRIGGER IF EXISTS queue_test_fail');
		queue_test_fail_updates($this->db, 'completed', $sqlstate, $sqlstate === '45000' ? '1644' : '1213', 99);

		try {
			$transport->ack($message);
		} catch (RuntimeException $e) {
			$errors[] = [$e::class, $e->getCode()];
		}
	}

	expect($errors)->toBe([[RuntimeException::class, 0], [CactiQueueTransientException::class, 0]]);
});

it('refuses a retry or dead-letter when another session changes the reservation mid-rejection', function (bool $exhausted, string $refusal) {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([], 50, 3));
	$message = queue_test_messages($transport->get())[0];
	$id      = $message->last(CactiQueueReceiptStamp::class)->id();

	if ($exhausted) {
		$this->db->exec('UPDATE queue_messages SET attempts = max_attempts');
	}

	$writer = proc_open([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Integration/queue_row_writer.php', (string) $id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(trim((string) fgets($pipes[1])))->toBe('locked');

	try {
		$transport->reject($message);
		$error = null;
	} catch (Throwable $e) {
		$error = $e;
	}

	$result = trim((string) stream_get_contents($pipes[1]));
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($writer);

	expect($result)->toBe('changed')
		->and($error)->toBeInstanceOf(CactiQueueStaleReceiptException::class)
		->and($error->getMessage())->toBe($refusal)
		->and($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('reserved');
})->with([
	'retry'       => [false, 'Queue message receipt is stale; retry was refused.'],
	'dead-letter' => [true, 'Queue message receipt is stale; dead-letter update was refused.'],
]);

it('reserves a claim for at least one second from now', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 0);
	$transport->send(queue_test_envelope([]));
	$this->db->exec('SET timestamp = 1800000000');
	$this->db->exec('UPDATE queue_messages SET available_at = FROM_UNIXTIME(1800000000)');

	$message = queue_test_messages($transport->get())[0];

	expect((int) $this->db->query('SELECT UNIX_TIMESTAMP(reserved_until) FROM queue_messages')->fetchColumn())->toBe(1800000001)
		->and(strlen($message->last(CactiQueueReceiptStamp::class)->token()))->toBe(48);
});

it('stores a message without a delay as available now under its topic', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$this->db->exec('SET timestamp = 1800000000');

	$transport->send(queue_test_envelope([]));

	expect($this->db->query('SELECT UNIX_TIMESTAMP(available_at) AS available, topic FROM queue_messages')->fetch(PDO::FETCH_ASSOC))
		->toEqual(['available' => 1800000000, 'topic' => 'reports.generate']);
});

it('stores an empty body for a serializer that returns none', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60, new class implements CactiQueueSerializerInterface {
		public function encode(CactiQueueEnvelope $envelope) : array {
			return ['body' => null, 'headers' => []];
		}

		public function decode(array $encodedEnvelope) : CactiQueueEnvelope {
			return new CactiQueueEnvelope(new ArrayObject());
		}
	});

	$transport->send(new CactiQueueEnvelope(new ArrayObject(), [new CactiQueueStamp('reports')]));

	expect($this->db->query('SELECT payload FROM queue_messages')->fetchColumn())->toBe('');
});

it('hands back the stored correlation identifier, or none', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(new CactiQueueEnvelope(new CactiQueueMessage('reports.generate', []), [new CactiQueueStamp('reports', correlation_id: 'request-7')]));
	$transport->send(queue_test_envelope([]));
	$this->db->exec("UPDATE queue_messages SET metadata = '{}' WHERE id = (SELECT id FROM (SELECT MAX(id) AS id FROM queue_messages) newest)");

	$first  = queue_test_messages($transport->get())[0];
	$second = queue_test_messages($transport->get())[0];

	expect(api_queue_stamp($first)->correlationId())->toBe('request-7')
		->and(api_queue_stamp($second)->correlationId())->toBe('');
});

it('records the decoding failure alone when it has no underlying cause', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, available_at)
		VALUES ('550e8400e29b41d4a716446655440060', 'reports', 'reports.generate', 'not a class', '{}', '{}', 'pending', NOW())");

	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT last_error FROM queue_messages')->fetchColumn())->toBe('Stored queue message type is not allowed.');
});

it('reports the health of its queue by status', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));

	expect((new CactiDatabaseQueueTransport('idle', 60))->health())->toBe(['queue' => 'idle', 'transport' => 'database', 'counts' => []])
		->and($transport->health())->toBe(['queue' => 'reports', 'transport' => 'database', 'counts' => ['pending' => 1]]);
});

it('lists between one and 500 dead letters', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, completed_at)
		SELECT CONCAT('0000000000000000', LPAD(sequence_number, 16, '0')),
			'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'dead', NOW()
		FROM (
			SELECT ones.d + tens.d * 10 + hundreds.d * 100 AS sequence_number
			FROM (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) ones
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) tens
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5) hundreds
		) numbered
		ORDER BY sequence_number
		LIMIT 502");
	$transport = new CactiDatabaseQueueTransport('reports', 60);

	expect($transport->dead(0))->toHaveCount(1)
		->and($transport->dead(2))->toHaveCount(2)
		->and($transport->dead(499))->toHaveCount(499)
		->and($transport->dead(501))->toHaveCount(500);
});

it('keeps terminal messages for at least one day and exactly the retention asked for', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, completed_at)
		VALUES
		('550e8400e29b41d4a716446655440070', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'completed', DATE_SUB(NOW(), INTERVAL 12 HOUR)),
		('550e8400e29b41d4a716446655440071', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'dead', DATE_SUB(NOW(), INTERVAL 12 HOUR)),
		('550e8400e29b41d4a716446655440072', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'dead', DATE_SUB(NOW(), INTERVAL 36 HOUR))");
	$transport = new CactiDatabaseQueueTransport('reports', 60);

	expect($transport->purge(0, 0))->toBe(['completed' => 0, 'dead' => 1])
		->and($transport->purge(7, 1))->toBe(['completed' => 0, 'dead' => 0])
		->and((int) $this->db->query('SELECT COUNT(*) FROM queue_messages')->fetchColumn())->toBe(2);
});

it('dead-letters a delivery whose stored correlation identifier is not a string', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$this->db->exec("UPDATE queue_messages SET metadata = '{\"correlation_id\":[\"x\"]}'");

	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT status, last_error FROM queue_messages')->fetch(PDO::FETCH_ASSOC))
		->toBe(['status' => 'dead', 'last_error' => 'Stored queue correlation_id must be a string.']);
});

it('acknowledges live deliveries while another process reaps expired leases', function () {
	$GLOBALS['cacti_queue_test_sleeps'] = [];
	$GLOBALS['cacti_queue_sleeper']     = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_sleeps'][] = $microseconds;
	};
	$reports = new CactiDatabaseQueueTransport('reports', 60);
	$other   = new CactiDatabaseQueueTransport('other', 60);

	for ($n = 0; $n < 20; $n++) {
		$reports->send(queue_test_envelope(['n' => $n]));
	}

	$other->send(new CactiQueueEnvelope(new CactiQueueMessage('other.run', []), [new CactiQueueStamp('other')]));
	$live = [queue_test_messages($reports->get())[0], queue_test_messages($other->get())[0]];

	for ($n = 1; $n < 20; $n++) {
		queue_test_messages($reports->get());
	}

	// Every reports reservation but the first has expired; the first is live.
	$this->db->exec("UPDATE queue_messages SET reserved_until = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE queue_name = 'reports' AND id <> " . $live[0]->last(CactiQueueReceiptStamp::class)->id());
	$this->db->exec('SET SESSION innodb_lock_wait_timeout = 1');

	// Slow each release so the reaper holds its row locks for seconds.
	$this->db->exec("CREATE TRIGGER queue_test_slow_reap BEFORE UPDATE ON queue_messages FOR EACH ROW
		BEGIN IF NEW.status = 'pending' AND OLD.status = 'reserved' THEN SET @queue_test_slept = SLEEP(0.2); END IF; END");

	$reaper  = proc_open([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Integration/queue_reaper_process.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	// MySQL shows the trigger's statement while it sleeps, MariaDB the UPDATE.
	$waiting = $this->db->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND (INFO LIKE '%queue_test_slept%' OR INFO LIKE 'UPDATE queue_messages SET status = %pending%')");
	$until   = microtime(true) + 10;

	do {
		usleep(20000);
		$waiting->execute();
		$seen = (int) $waiting->fetchColumn() > 0;
	} while (!$seen && microtime(true) < $until);

	$started = microtime(true);

	foreach ($live as $message) {
		($message->last(CactiQueueStamp::class)->queue() === 'reports' ? $reports : $other)->ack($message);
	}

	$elapsed = microtime(true) - $started;
	$result  = json_decode((string) stream_get_contents($pipes[1]), true);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($reaper);

	expect($seen)->toBeTrue()
		->and($elapsed)->toBeLessThan(1.0)
		->and($GLOBALS['cacti_queue_test_sleeps'])->toBe([])
		->and($result)->toBe(['released' => 19, 'dead' => 0])
		->and((int) $this->db->query("SELECT COUNT(*) FROM queue_messages WHERE status = 'completed'")->fetchColumn())->toBe(2);
});

it('retries a settlement after a transient lock conflict', function (string $sqlstate, string $errno) {
	$GLOBALS['cacti_queue_test_sleeps'] = [];
	$GLOBALS['cacti_queue_sleeper']     = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_sleeps'][] = $microseconds;
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	queue_test_fail_updates($this->db, 'completed', $sqlstate, $errno, 2);

	$transport->ack($message);

	expect($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('completed')
		->and($GLOBALS['cacti_queue_test_sleeps'])->toHaveCount(2);
})->with([
	'deadlock'                   => ['40001', '1213'],
	'deadlock error number only' => ['HY000', '1213'],
	'lock wait timeout'          => ['HY000', '1205'],
	'record changed'             => ['HY000', '1020'],
	'serialization failure'      => ['40001', '1644'],
]);

it('gives up after bounded retries with a transient error instead of a stale receipt', function () {
	$GLOBALS['cacti_queue_test_sleeps'] = [];
	$GLOBALS['cacti_queue_sleeper']     = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_sleeps'][] = $microseconds;
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	queue_test_fail_updates($this->db, 'completed', '40001', '1213', 99);

	try {
		$transport->ack($message);
		$error = null;
	} catch (Throwable $e) {
		$error = $e;
	}

	expect($error)->toBeInstanceOf(CactiQueueTransientException::class)
		->and($error->getMessage())->toBe('Unable to acknowledge the queue message.')
		->and($error->getPrevious())->toBeInstanceOf(PDOException::class)
		->and($GLOBALS['cacti_queue_test_sleeps'])->toHaveCount(4)
		->and($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('reserved');
});

it('retries claims, rejections, renewals and dead-lettering after a deadlock', function () {
	$GLOBALS['cacti_queue_test_sleeps'] = [];
	$GLOBALS['cacti_queue_sleeper']     = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_sleeps'][] = $microseconds;
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([], 50, 2));

	queue_test_fail_updates($this->db, 'reserved', '40001', '1213', 1);
	$message = queue_test_messages($transport->get())[0];
	expect($this->db->inTransaction())->toBeFalse();

	$this->db->exec('DROP TRIGGER queue_test_fail');
	queue_test_fail_updates($this->db, 'reserved', '40001', '1213', 1);
	$transport->touch($message, 120);

	$this->db->exec('DROP TRIGGER queue_test_fail');
	queue_test_fail_updates($this->db, 'pending', '40001', '1213', 1);
	$transport->reject($message);

	$this->db->exec('UPDATE queue_messages SET available_at = NOW()');
	$this->db->exec('DROP TRIGGER queue_test_fail');
	$again = queue_test_messages($transport->get())[0];
	queue_test_fail_updates($this->db, 'dead', '40001', '1213', 1);
	$transport->reject($again);

	$this->db->exec('DROP TRIGGER queue_test_fail');
	$transport->send(queue_test_envelope([], 50, 2));
	$this->db->exec("UPDATE queue_messages SET status = 'reserved', reservation_token = REPEAT('f', 48), reserved_until = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE status = 'pending'");
	queue_test_fail_updates($this->db, 'pending', '40001', '1213', 1);

	expect($transport->reapExpired())->toBe(['released' => 1, 'dead' => 0])
		->and($this->db->query('SELECT status FROM queue_messages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe(['dead', 'pending'])
		->and($GLOBALS['cacti_queue_test_sleeps'])->toHaveCount(5)
		->and($this->db->inTransaction())->toBeFalse();
});

it('reports a non-transient settlement failure without retrying it', function () {
	$GLOBALS['cacti_queue_test_sleeps'] = [];
	$GLOBALS['cacti_queue_sleeper']     = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_sleeps'][] = $microseconds;
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	queue_test_fail_updates($this->db, 'completed', '45000', '1644', 99);

	expect(fn () => $transport->ack($message))->toThrow(RuntimeException::class, 'Unable to acknowledge the queue message.')
		->and($GLOBALS['cacti_queue_test_sleeps'])->toBe([]);
});

it('does not retry inside a transaction the caller opened', function () {
	$GLOBALS['cacti_queue_test_sleeps'] = [];
	$GLOBALS['cacti_queue_sleeper']     = static function (int $microseconds) : void {
		$GLOBALS['cacti_queue_test_sleeps'][] = $microseconds;
	};
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	queue_test_fail_updates($this->db, 'completed', '40001', '1213', 1);
	$this->db->beginTransaction();

	expect(fn () => $transport->ack($message))->toThrow(CactiQueueTransientException::class)
		->and($GLOBALS['cacti_queue_test_sleeps'])->toBe([])
		->and($this->db->inTransaction())->toBeTrue();

	$this->db->rollBack();
});

it('raises database errors on a connection in silent error mode and restores the mode', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([]));
	$message = queue_test_messages($transport->get())[0];
	queue_test_fail_updates($this->db, 'completed', '45000', '1644', 99);
	$this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

	try {
		expect(fn () => $transport->ack($message))->toThrow(RuntimeException::class, 'Unable to acknowledge')
			->and($this->db->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT);

		// A successful operation restores the mode as well.
		$this->db->exec('DROP TRIGGER queue_test_fail');
		$transport->ack($message);

		expect($this->db->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT)
			->and($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('completed');
	} finally {
		$this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	}
});

it('drains a queue with concurrent workers without failed acknowledgements', function () {
	$messages = 300;
	$workers  = 6;
	$this->db->exec('DROP TABLE IF EXISTS queue_test_handled');
	$this->db->exec('CREATE TABLE queue_test_handled (n int NOT NULL, worker int NOT NULL) ENGINE=InnoDB');

	$transport = new CactiDatabaseQueueTransport('reports', 300);

	for ($n = 0; $n < $messages; $n++) {
		$transport->send(queue_test_envelope(['n' => $n], $n % 3 * 10));
	}

	// Expired reservations give the reapers work while the workers acknowledge.
	$this->db->exec("UPDATE queue_messages SET status = 'reserved', attempts = 1, reservation_token = REPEAT('e', 48), reserved_until = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id % 5 = 0");
	$this->db->exec('UPDATE queue_messages SET attempts = max_attempts WHERE id % 25 = 0');
	$exhausted = (int) $this->db->query('SELECT COUNT(*) FROM queue_messages WHERE attempts = max_attempts')->fetchColumn();

	$processes = [];

	for ($worker = 1; $worker <= $workers; $worker++) {
		$process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Integration/queue_worker_process.php', (string) $worker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		expect($process)->toBeResource();
		$processes[] = [$process, $pipes];
	}

	$summaries = [];

	foreach ($processes as [$process, $pipes]) {
		$output = stream_get_contents($pipes[1]);
		$errors = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$summaries[] = ['exit' => proc_close($process), 'summary' => json_decode((string) $output, true), 'errors' => $errors];
	}

	try {
		$handled = $this->db->query('SELECT COUNT(*) AS handled, COUNT(DISTINCT n) AS distinct_n FROM queue_test_handled')->fetch(PDO::FETCH_ASSOC);
		$status  = $this->db->query('SELECT status, COUNT(*) AS messages FROM queue_messages GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
		$retries = (int) $this->db->query("SELECT COUNT(*) FROM queue_messages WHERE status = 'completed' AND attempts > 2")->fetchColumn();

		foreach ($summaries as $result) {
			expect($result['exit'])->toBe(0, $result['errors'])
				->and($result['summary']['failed'])->toBeFalse()
				->and($result['summary']['left'])->toBe(0)
				->and($result['summary']['log'])->each->toStartWith('Queue reaper released');
		}

		expect(array_sum(array_map(fn (array $result) : int => $result['summary']['handled'], $summaries)))->toBe($messages - $exhausted)
			->and((int) $handled['handled'])->toBe($messages - $exhausted)
			->and((int) $handled['distinct_n'])->toBe($messages - $exhausted)
			->and($status)->toEqual(['completed' => $messages - $exhausted, 'dead' => $exhausted])
			->and($retries)->toBe(0);
	} finally {
		$this->db->exec('DROP TABLE queue_test_handled');
	}
});

it('purges terminal rows across queues in bounded maintenance batches', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, completed_at)
		VALUES
		('550e8400e29b41d4a716446655440004', 'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'completed', DATE_SUB(NOW(), INTERVAL 8 DAY)),
		('550e8400e29b41d4a716446655440005', 'discovery', 'discovery.run', 'CactiQueueMessage', '{}', '{}', 'dead', DATE_SUB(NOW(), INTERVAL 91 DAY))");

	expect(api_queue_purge_all())->toBe(['completed' => 1, 'dead' => 1])
		->and((int) $this->db->query('SELECT COUNT(*) FROM queue_messages')->fetchColumn())->toBe(0);
});

it('caps each retention purge so maintenance yields to other work', function () {
	$this->db->exec("INSERT INTO queue_messages
		(message_id, queue_name, topic, message_type, payload, metadata, status, completed_at)
		SELECT CONCAT('0000000000000000', LPAD(sequence_number, 16, '0')),
			'reports', 'reports.generate', 'CactiQueueMessage', '{}', '{}', 'completed', DATE_SUB(NOW(), INTERVAL 8 DAY)
		FROM (
			SELECT ones.d + tens.d * 10 + hundreds.d * 100 + thousands.d * 1000 + ten_thousands.d * 10000 AS sequence_number
			FROM (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) ones
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) tens
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) hundreds
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
				UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) thousands
			CROSS JOIN (SELECT 0 d UNION ALL SELECT 1) ten_thousands
		) numbered
		ORDER BY sequence_number
		LIMIT 10001");

	expect(api_queue_purge_status('completed', 7))->toBe(10000)
		->and((int) $this->db->query('SELECT COUNT(*) FROM queue_messages')->fetchColumn())->toBe(1);
});

it('skips a row another worker holds instead of waiting for its lock', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope(['n' => 1], 10));
	$transport->send(queue_test_envelope(['n' => 2], 20));

	// Without SKIP LOCKED the claim would wait on the locked first row and
	// fail with a lock wait timeout instead of taking the second row.
	$this->db->exec('SET SESSION innodb_lock_wait_timeout = 1');
	$this->other = new PDO($this->dsn, $this->username, $this->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$this->other->beginTransaction();
	// Lock by primary key so only that one row is locked, as a worker's claim does.
	$first = (int) $this->db->query('SELECT id FROM queue_messages WHERE priority = 10')->fetchColumn();
	$this->other->query("SELECT id FROM queue_messages WHERE id = $first FOR UPDATE")->fetchAll();

	$started  = microtime(true);
	$messages = queue_test_messages($transport->get());

	expect($messages)->toHaveCount(1)
		->and($messages[0]->getMessage()->payload())->toBe(['n' => 2])
		->and(microtime(true) - $started)->toBeLessThan(1.0);

	$this->other->rollBack();
	$next = queue_test_messages($transport->get());

	expect($next)->toHaveCount(1)
		->and($next[0]->getMessage()->payload())->toBe(['n' => 1])
		->and($next[0]->last(CactiQueueReceiptStamp::class)->redeliveryCount())->toBe(0);
});

it('does not leave a transaction open after a claim', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);

	queue_test_messages($transport->get());
	$transport->send(queue_test_envelope([]));
	queue_test_messages($transport->get());

	expect($this->db->inTransaction())->toBeFalse();
});

it('retries with exponential backoff and reports redeliveries', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([], 50, 3));
	$transport->reject(queue_test_messages($transport->get())[0]);

	$delay = (int) $this->db->query('SELECT TIMESTAMPDIFF(SECOND, NOW(), available_at) FROM queue_messages')->fetchColumn();
	expect($delay)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2)
		->and($this->db->query('SELECT last_error FROM queue_messages')->fetchColumn())->toBe('Queue handler rejected the message.');

	$this->db->exec('UPDATE queue_messages SET available_at = NOW()');
	$again = queue_test_messages($transport->get())[0];
	expect($again->last(CactiQueueReceiptStamp::class)->redeliveryCount())->toBe(1);
});

it('stores delayed messages until they become available', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$transport->send(queue_test_envelope([])->with(new CactiQueueDelayStamp(3600)));

	expect(queue_test_messages($transport->get()))->toBe([]);

	$this->db->exec('UPDATE queue_messages SET available_at = NOW()');
	expect(queue_test_messages($transport->get()))->toHaveCount(1);
});

it('drives a worker through claim, handling, retry and dead-lettering', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	$calls     = 0;
	api_queue_register_handler('reports.generate', static function (CactiQueueMessage $message) use (&$calls) : void {
		$calls++;
		api_queue_renew($message, 120);

		throw new RuntimeException('always fails');
	});
	api_queue_register_transport('integration', static fn () => $transport);
	api_queue_route('reports', 'integration');
	$transport->send(queue_test_envelope([], 50, 2));

	(new CactiQueueWorker($transport))->run(true);
	$this->db->exec('UPDATE queue_messages SET available_at = NOW()');
	(new CactiQueueWorker($transport))->run(true);

	expect($calls)->toBe(2)
		->and($this->db->query('SELECT status, attempts, last_error FROM queue_messages')->fetch(PDO::FETCH_ASSOC))
		->toMatchArray(['status' => 'dead', 'attempts' => 2, 'last_error' => 'always fails']);

	unset($GLOBALS['cacti_queue_handlers'], $GLOBALS['cacti_queue_transport_factories'], $GLOBALS['cacti_queue_transport_routes'], $GLOBALS['cacti_queue_transport_instances']);
});

it('settles handler retry signals against the stored delivery limit', function (Throwable $failure, int $limit, ?int $delay) {
	// Freeze the database clock so the exact retry time is observable.
	$this->db->exec('SET timestamp = 1700000000');
	$transport = new CactiDatabaseQueueTransport('reports', retry_strategy: new CactiQueueRetryStrategy(11, 2, 60));
	api_queue_register_handler('reports.generate', static fn () => throw $failure);

	try {
		$transport->send(queue_test_envelope([], 50, $limit));
		(new CactiQueueWorker($transport))->run(true);

		$row = $this->db->query('SELECT status, attempts, last_error, reservation_token,
			TIMESTAMPDIFF(SECOND, NOW(), available_at) AS delay_seconds
			FROM queue_messages')->fetch(PDO::FETCH_ASSOC);

		expect($row['status'])->toBe($delay === null ? 'dead' : 'pending')
			->and((int) $row['attempts'])->toBe(1)
			->and($row['last_error'])->toBe('handler failed')
			->and($row['reservation_token'])->toBeNull();

		if ($delay !== null) {
			expect((int) $row['delay_seconds'])->toBe($delay);
		}
	} finally {
		unset($GLOBALS['cacti_queue_handlers']);
	}
})->with([
	'normal failure'      => [new RuntimeException('handler failed'), 2, 11],
	'normal backoff'      => [new CactiQueueRecoverableException('handler failed'), 2, 11],
	'explicit delay'      => [new CactiQueueRecoverableException('handler failed', 31), 2, 31],
	'immediate retry'     => [new CactiQueueRecoverableException('handler failed', 0), 2, 0],
	'capped delay'        => [new CactiQueueRecoverableException('handler failed', 61), 2, 60],
	'attempts exhausted'  => [new CactiQueueRecoverableException('handler failed', 9), 1, null],
	'permanent failure'   => [new CactiQueueUnrecoverableException('handler failed'), 2, null],
]);

it('settles a failed delivery whose error text is not valid UTF-8', function () {
	$transport = new CactiDatabaseQueueTransport('reports', 60);
	api_queue_register_handler('reports.generate', static function () : void {
		throw new RuntimeException("device answered \xFF\xFE binary");
	});
	api_queue_register_transport('integration', static fn () => $transport);
	api_queue_route('reports', 'integration');
	$transport->send(queue_test_envelope([], 50, 2));

	(new CactiQueueWorker($transport))->run(true);

	$row = $this->db->query('SELECT status, attempts, last_error FROM queue_messages')->fetch(PDO::FETCH_ASSOC);

	expect($row['status'])->toBe('pending')
		->and(mb_check_encoding((string) $row['last_error'], 'UTF-8'))->toBeTrue()
		->and($row['last_error'])->toContain('device answered');

	unset($GLOBALS['cacti_queue_handlers'], $GLOBALS['cacti_queue_transport_factories'], $GLOBALS['cacti_queue_transport_routes'], $GLOBALS['cacti_queue_transport_instances']);
});

it('fails closed and rolls back when the claim query fails', function () {
	$transport = new CactiDatabaseQueueTransport('reports');
	$transport->send(queue_test_envelope([]));
	// The reaper does not read priority, so only the claim SELECT fails.
	$this->db->exec('ALTER TABLE queue_messages DROP INDEX queue_ready, DROP COLUMN priority');

	expect(fn () => $transport->get())->toThrow(RuntimeException::class, 'claim')
		->and($this->db->inTransaction())->toBeFalse();
});

it('starts a worker whose pid a dead worker left in the process registry', function () {
	// include/global.php resolves these for the CLI; the registry only logs through them.
	foreach (['CACTI_WEB' => false, 'POLLER_ID' => 1, 'CACTI_PATH_LOG' => sys_get_temp_dir()] as $name => $value) {
		defined($name) || define($name, $value);
	}

	require_once dirname(__DIR__, 2) . '/lib/poller.php';

	// The table below is the cacti.sql definition, whose zero-date default a
	// strict server refuses. Cacti's own connection drops these modes
	// (db_connect_real() in lib/database.php); this plain PDO has to as well.
	$modes = array_diff(explode(',', (string) $this->db->query('SELECT @@sql_mode')->fetchColumn()), ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE']);
	$this->db->prepare('SET SESSION sql_mode = ?')->execute([implode(',', $modes)]);

	$this->db->exec('DROP TABLE IF EXISTS processes');
	$this->db->exec("CREATE TABLE processes (
		id bigint unsigned NOT NULL AUTO_INCREMENT,
		pid int unsigned NOT NULL default 0,
		tasktype varchar(20) NOT NULL default '',
		taskname varchar(40) NOT NULL default '',
		taskid int unsigned NOT NULL default 0,
		timeout int unsigned default 300,
		started timestamp NOT NULL default current_timestamp(),
		last_update timestamp NOT NULL default '0000-00-00 00:00:00',
		PRIMARY KEY (pid, tasktype, taskname, taskid),
		KEY id (id)
	) ENGINE=MEMORY");

	$pid     = (int) getmypid();
	$timeout = 2147483647;
	$stale   = $this->db->prepare("INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started, last_update)
		VALUES ('queue', 'reports', ?, ?, ?, DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY))");
	$stale->execute([$pid, $pid, $timeout]);
	// A worker on another queue is a different task and must be left alone.
	$this->db->exec("INSERT INTO processes (tasktype, taskname, taskid, pid, timeout) VALUES ('queue', 'other', 1, 1, 300)");

	try {
		expect(api_queue_register_worker('reports', $pid, $timeout))->toBeTrue()
			->and((int) $this->db->query("SELECT COUNT(*) FROM processes WHERE taskname = 'reports' AND started > DATE_SUB(NOW(), INTERVAL 1 HOUR)")->fetchColumn())->toBe(1)
			->and((int) $this->db->query("SELECT COUNT(*) FROM processes WHERE taskname = 'other'")->fetchColumn())->toBe(1);
	} finally {
		$this->db->exec('DROP TABLE processes');
	}
});

it('ignores a rollback when no claim transaction is open', function () {
	expect($this->db->inTransaction())->toBeFalse();

	api_queue_rollback();

	expect($this->db->inTransaction())->toBeFalse();
});

it('ignores a rollback that fails for a reason other than a lost connection', function () {
	$failing = new class($this->dsn, $this->username, $this->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
		public function rollBack() : bool {
			$error            = new PDOException('Lock wait timeout exceeded');
			$error->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];

			throw $error;
		}

		public function realRollBack() : bool {
			return parent::rollBack();
		}
	};

	$key = $GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default'];

	$GLOBALS['database_sessions'][$key] = $failing;
	$failing->beginTransaction();

	try {
		// The claim failure is the error worth reporting, so this must not throw
		api_queue_rollback();

		expect($failing->inTransaction())->toBeTrue();
	} finally {
		$failing->realRollBack();
		$GLOBALS['database_sessions'][$key] = $this->db;
	}
});

/**
 * Make updates that set a status fail with a database error a number of
 * times. The countdown lives in a session variable of the test connection.
 *
 * @param PDO    $db       The test connection
 * @param string $status   The new status whose updates fail
 * @param string $sqlstate The SQLSTATE to raise
 * @param string $errno    The server error number to raise
 * @param int    $times    How many updates fail before they succeed
 *
 * @return void
 */
function queue_test_fail_updates(PDO $db, string $status, string $sqlstate, string $errno, int $times) : void {
	$db->exec('SET @queue_test_failures = ' . $times);
	$db->exec("CREATE TRIGGER queue_test_fail BEFORE UPDATE ON queue_messages FOR EACH ROW
		BEGIN
			IF NEW.status = '$status' AND @queue_test_failures > 0 THEN
				SET @queue_test_failures = @queue_test_failures - 1;
				SIGNAL SQLSTATE '$sqlstate' SET MYSQL_ERRNO = $errno, MESSAGE_TEXT = 'injected database error';
			END IF;
		END");
}

/**
 * Return the queue_messages definition from cacti.sql.
 *
 * @return string The CREATE TABLE statement
 */
function queue_test_table_definition() : string {
	$schema = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');

	if (preg_match('/^CREATE TABLE `queue_messages` \(.*?\) ENGINE=InnoDB[^;]*;/ms', $schema, $match) !== 1) {
		throw new RuntimeException('cacti.sql has no queue_messages table.');
	}

	return $match[0];
}

/**
 * Collect deliveries returned by get() into an array.
 *
 * @param iterable<CactiQueueEnvelope> $messages
 *
 * @return CactiQueueEnvelope[]
 */
function queue_test_messages(iterable $messages) : array {
	return is_array($messages) ? $messages : iterator_to_array($messages);
}

/**
 * Build a reports.generate envelope for the reports queue.
 *
 * @param array $payload
 * @param int   $priority
 * @param int   $max_attempts
 *
 * @return CactiQueueEnvelope
 */
function queue_test_envelope(array $payload, int $priority = 50, int $max_attempts = 5) : CactiQueueEnvelope {
	return new CactiQueueEnvelope(
		new CactiQueueMessage('reports.generate', $payload),
		[new CactiQueueStamp('reports', $priority, $max_attempts)]
	);
}

afterEach(function () : void {
	$this->restoreGlobals();
});
