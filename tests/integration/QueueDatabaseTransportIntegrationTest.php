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
require_once dirname(__DIR__, 2) . '/lib/api_queue.php';

beforeEach(function () {
	$dsn = getenv('CACTI_QUEUE_TEST_DSN');

	if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
		test()->markTestSkipped('Set CACTI_QUEUE_TEST_DSN to a dedicated MySQL/MariaDB test database.');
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
});

afterEach(function () {
	unset($GLOBALS['cacti_queue_log_writer'], $GLOBALS['cacti_queue_test_log']);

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
		->toThrow(LengthException::class, '65535 byte')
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
		->and(fn () => $transport->get())->toThrow(RuntimeException::class, 'reap expired');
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
	expect(fn () => $transport->get())->toThrow(RuntimeException::class, 'release expired');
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
	$reclaimed = queue_test_messages($transport->get());
	expect($reclaimed)->toHaveCount(1)
		->and($reclaimed[0]->last(CactiQueueReceiptStamp::class)->attempt())->toBe(2);

	$this->db->exec('UPDATE queue_messages SET reserved_until = DATE_SUB(NOW(), INTERVAL 1 SECOND)');
	expect(queue_test_messages($transport->get()))->toBe([])
		->and($this->db->query('SELECT status FROM queue_messages')->fetchColumn())->toBe('dead');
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
