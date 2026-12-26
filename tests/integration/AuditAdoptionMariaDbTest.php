<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The 1.3.0 upgrade adopts the Audit plugin's tables.  Against a real MariaDB
 * server, a database the plugin left behind, with its plugin_ prefixed event
 * table, the Audit 1.2 columns, a TIMESTAMP event time and its own user_log
 * indexes, ends with the schema cacti.sql creates, keeps its events, and does
 * not change when the upgrade runs again.
 *
 * CACTI_TEST_DB_HOST, _PORT, _USER and _PASS (or the CACTI_DQ_DB_* settings of
 * the changed-PHP workflow) select a disposable server.  The account needs
 * CREATE DATABASE; each test creates and drops its own databases.  Without
 * either host the tests are skipped.
 */

require_once dirname(__DIR__) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/install/functions.php';
require_once dirname(__DIR__, 2) . '/install/upgrades/1_3_0.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

// The full sync's Audit step, without the rest of lib/poller.php
if (!function_exists('replicate_out_audit_schema')) {
	cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/poller.php', 'replicate_out_audit_schema', '');
}

const AUDIT_ADOPTION_TABLES = ['audit_log', 'audit_syslog_delivery', 'audit_user_log_state', 'user_log'];

function audit_adoption_server() : array {
	$dq = !getenv('CACTI_TEST_DB_HOST');

	return [
		'host' => (string) getenv($dq ? 'CACTI_DQ_DB_HOST' : 'CACTI_TEST_DB_HOST'),
		'port' => (int) (getenv($dq ? 'CACTI_DQ_DB_PORT' : 'CACTI_TEST_DB_PORT') ?: 3306),
		'user' => getenv($dq ? 'CACTI_DQ_DB_USER' : 'CACTI_TEST_DB_USER') ?: 'root',
		'pass' => getenv($dq ? 'CACTI_DQ_DB_PASSWORD' : 'CACTI_TEST_DB_PASS') ?: '',
	];
}

function audit_adoption_pdo(string $database = '') : PDO {
	$server = audit_adoption_server();
	$dsn    = "mysql:host={$server['host']};port={$server['port']};charset=utf8mb4" . ($database != '' ? ";dbname=$database" : '');

	return new PDO($dsn, $server['user'], $server['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/** Columns and indexes as MariaDB reports them, for comparing two schemas. */
function audit_adoption_schema(PDO $pdo) : array {
	$schema = [];

	foreach (AUDIT_ADOPTION_TABLES as $table) {
		$columns = $pdo->query("SHOW FULL COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
		$indexes = $pdo->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
		$indexes = array_map(fn ($i) => [$i['Key_name'], $i['Seq_in_index'], $i['Column_name'], $i['Non_unique']], $indexes);

		// an index added by the upgrade is listed after the older ones
		sort($indexes);

		$schema[$table] = [
			'columns' => array_map(fn ($c) => [$c['Field'], $c['Type'], $c['Null'], $c['Default'], $c['Extra']], $columns),
			'indexes' => $indexes,
		];
	}

	return $schema;
}

/**
 * A connection on which one statement fails on execute, as a lost or refused
 * query would.
 */
class AuditAdoptionFailingPDO extends PDO {
	public static string $fail = '';

	public function prepare(string $query, array $options = []): PDOStatement|false {
		// MariaDB prepares this, then refuses it with an out of range error
		return parent::prepare(self::$fail !== '' && str_contains($query, self::$fail) ? 'SELECT ABS(-9223372036854775808)' : $query, $options);
	}
}

function audit_adoption_upgrade() : void {
	ob_start();
	upgrade_audit_1_3_0();
	ob_end_clean();
}

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (audit_adoption_server()['host'] === '' || !extension_loaded('pdo_mysql')) {
		test()->markTestSkipped('Set CACTI_TEST_DB_HOST (or CACTI_DQ_DB_HOST) to a disposable MariaDB server to run this test.');
	}

	// The upgrade runs in install mode, where the schema probes do not cache
	// what an earlier step found, so a renamed table is seen at once
	if (!defined('IN_CACTI_INSTALL')) {
		define('IN_CACTI_INSTALL', 1);
	}

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];
	$this->cli_cache  = $config[OPTIONS_CLI] ?? null;

	$this->database = 'cacti_audit_adopt_' . getmypid();
	$this->shipped  = $this->database . '_shipped';
	$this->admin    = audit_adoption_pdo();

	$schema = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');

	foreach ([$this->database, $this->shipped] as $name) {
		$this->admin->exec("DROP DATABASE IF EXISTS `$name`");
		$this->admin->exec("CREATE DATABASE `$name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
	}

	// The upgraded database is a whole Cacti one; the shipped one holds only the tables compared
	audit_adoption_pdo($this->database)->exec($schema);

	foreach (AUDIT_ADOPTION_TABLES as $table) {
		preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=[^;]*;/s', $schema, $match);

		audit_adoption_pdo($this->shipped)->exec($match[0]);
	}

	$server = audit_adoption_server();
	$conn   = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database, 'mysql', $server['port'], 1);

	expect($conn)->toBeInstanceOf(PDO::class);

	$database_hostname = $server['host'];
	$database_port     = $server['port'];
	$database_default  = $this->database;

	$this->other       = audit_adoption_pdo($this->database);
	$this->shipped_pdo = audit_adoption_pdo($this->shipped);
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	if (!isset($this->db_globals)) {
		return;
	}

	foreach ([$this->database, $this->shipped] as $name) {
		$this->admin->exec("DROP DATABASE IF EXISTS `$name`");
	}

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;

	if ($this->cli_cache === null) {
		unset($config[OPTIONS_CLI]);
	} else {
		$config[OPTIONS_CLI] = $this->cli_cache;
	}
});

test('the tables an Audit 1.2 plugin left are adopted with their events and the shipped schema', function () {
	$this->other->exec('DROP TABLE audit_syslog_delivery, audit_user_log_state, audit_log');

	// The plugin's event table, before the event model columns, under its plugin_ name
	$this->other->exec("CREATE TABLE plugin_audit_log (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		page varchar(40) DEFAULT NULL,
		user_id int(10) unsigned DEFAULT NULL,
		action varchar(20) DEFAULT NULL,
		ip_address varchar(40) DEFAULT NULL,
		user_agent varchar(256) DEFAULT NULL,
		event_time timestamp DEFAULT CURRENT_TIMESTAMP,
		post longblob,
		outcome varchar(20) NOT NULL DEFAULT 'unknown',
		PRIMARY KEY (id),
		KEY user_id (user_id), KEY page (page), KEY ip_address (ip_address), KEY event_time (event_time), KEY action (action)
	) ENGINE=InnoDB COMMENT='Audit Log for all GUI activities'");
	// The plugin wrote its TIMESTAMP in the collector's zone, UTC here
	$this->other->exec("SET time_zone = '+00:00'");
	$this->other->exec("INSERT INTO plugin_audit_log (page, user_id, action, post, outcome, event_time)
		VALUES ('host.php', 1, 'save', '{}', 'attempted', '2026-01-01 10:00:00')");

	// Its deduplication markers, tied to the events by a foreign key
	$this->other->exec("CREATE TABLE audit_user_log_state (
		source_username varchar(50) NOT NULL DEFAULT '0',
		source_user_id mediumint(8) NOT NULL DEFAULT '0',
		source_epoch bigint(20) unsigned NOT NULL,
		source_time timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
		audit_id bigint(20) unsigned NOT NULL,
		retry_count int(10) unsigned NOT NULL DEFAULT '0',
		processed_time datetime(6) NOT NULL,
		PRIMARY KEY (source_username, source_user_id, source_epoch),
		KEY pending_retry (audit_id, retry_count, processed_time),
		KEY source_time (source_time),
		CONSTRAINT fk_audit_user_log_state_event FOREIGN KEY (audit_id) REFERENCES plugin_audit_log (id)
	) ENGINE=InnoDB");
	$this->other->exec("INSERT INTO audit_user_log_state VALUES ('admin', 1, 1700000000, NOW(), 1, 0, NOW())");

	// The user_log indexes the plugin created on request
	$this->other->exec('ALTER TABLE user_log DROP INDEX audit_time, DROP INDEX audit_result_time,
		ADD INDEX plugin_audit_time (time, username, user_id), ADD INDEX plugin_audit_result_time (result, time)');

	$this->other->exec("UPDATE poller SET timezone = 'UTC' WHERE id = 1");

	audit_adoption_upgrade();

	$events = $this->other->query('SELECT id, page, event_time, request_status FROM audit_log')->fetchAll(PDO::FETCH_ASSOC);

	expect($events)->toBe([['id' => 1, 'page' => 'host.php', 'event_time' => '2026-01-01 10:00:00.000000', 'request_status' => 'started']])
		->and($this->other->query("SHOW TABLES LIKE 'plugin_audit_log'")->fetchAll())->toBe([])
		->and(audit_adoption_schema($this->other))->toBe(audit_adoption_schema($this->shipped_pdo));

	// Running the upgrade again changes nothing
	audit_adoption_upgrade();

	expect($this->other->query('SELECT id, page, event_time, request_status FROM audit_log')->fetchAll(PDO::FETCH_ASSOC))->toBe($events)
		->and(audit_adoption_schema($this->other))->toBe(audit_adoption_schema($this->shipped_pdo));
});

test('a database without the plugin keeps the shipped Audit tables', function () {
	audit_adoption_upgrade();

	expect(audit_adoption_schema($this->other))->toBe(audit_adoption_schema($this->shipped_pdo));
});

test('a prefixed marker table is left for review while the core one holds rows', function () {
	$this->other->exec('CREATE TABLE plugin_audit_user_log_state LIKE audit_user_log_state');
	$this->other->exec("INSERT INTO audit_user_log_state (source_id, source_username, source_user_id, source_epoch, audit_id, processed_time)
		VALUES (5, 'admin', 1, 1700000000, 0, NOW())");

	audit_adoption_upgrade();

	expect($this->other->query("SHOW TABLES LIKE 'plugin_audit_user_log_state'")->fetchAll())->toHaveCount(1)
		->and((int) $this->other->query('SELECT COUNT(*) FROM audit_user_log_state')->fetchColumn())->toBe(1);
});

test('an event table the plugin left half upgraded is finished and its Audit 1.2 times moved to UTC', function () {
	$this->other->exec('DROP TABLE audit_syslog_delivery, audit_log');

	// An earlier attempt added request_status but stopped before outcome was copied and dropped
	$this->other->exec("CREATE TABLE audit_log (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		page varchar(40) DEFAULT NULL,
		user_id int(10) unsigned DEFAULT NULL,
		action varchar(20) DEFAULT NULL,
		request_status varchar(20) NOT NULL DEFAULT 'unknown',
		ip_address varchar(40) DEFAULT NULL,
		user_agent varchar(256) DEFAULT NULL,
		event_time timestamp DEFAULT CURRENT_TIMESTAMP,
		post longblob,
		outcome varchar(20) NOT NULL DEFAULT 'unknown',
		PRIMARY KEY (id)
	) ENGINE=InnoDB COMMENT='Audit Log for all GUI activities'");
	$this->other->exec("INSERT INTO audit_log (page, action, outcome, event_time) VALUES ('host.php', 'save', 'request_completed', '2026-01-01 10:00:00')");

	// Audit 1.2 wrote PHP's local time; the collector has no time zone of its own
	$zone = date_default_timezone_get();
	date_default_timezone_set('Europe/Berlin');

	try {
		audit_adoption_upgrade();
	} finally {
		date_default_timezone_set($zone);
	}

	$event = $this->other->query('SELECT request_status, event_time FROM audit_log')->fetch(PDO::FETCH_ASSOC);

	// 10:00 Berlin time is 09:00 UTC
	expect($event['request_status'])->toBe('completed')
		->and($event['event_time'])->toBe('2026-01-01 09:00:00.000000')
		->and($this->other->query("SHOW TABLES LIKE 'audit_log_time_repair'")->fetchAll())->toBe([])
		->and(audit_adoption_schema($this->other)['audit_log'])->toBe(audit_adoption_schema($this->shipped_pdo)['audit_log']);
});

test('a Remote Data Collector adopts the Audit tables of its own database and leaves the main one alone', function () {
	$server    = audit_adoption_server();
	$collector = $this->database . '_collector';

	$this->admin->exec("DROP DATABASE IF EXISTS `$collector`");
	$this->admin->exec("CREATE DATABASE `$collector` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

	try {
		$local = audit_adoption_pdo($collector);
		$local->exec((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'));
		$local->exec('DROP TABLE audit_syslog_delivery, audit_log');
		$local->exec("CREATE TABLE plugin_audit_log (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			page varchar(40) DEFAULT NULL,
			user_id int(10) unsigned DEFAULT NULL,
			action varchar(20) DEFAULT NULL,
			ip_address varchar(40) DEFAULT NULL,
			user_agent varchar(256) DEFAULT NULL,
			event_time timestamp DEFAULT CURRENT_TIMESTAMP,
			post longblob,
			outcome varchar(20) NOT NULL DEFAULT 'unknown',
			PRIMARY KEY (id)
		) ENGINE=InnoDB COMMENT='Audit Log for all GUI activities'");
		$local->exec("SET time_zone = '+00:00'");
		$local->exec("INSERT INTO plugin_audit_log (page, action, outcome, event_time) VALUES ('cmd.php', 'cli', 'request_completed', '2026-01-01 10:00:00')");
		$local->exec("UPDATE poller SET timezone = 'UTC'");

		// The main database keeps a table of the same name, which the collector's upgrade must not touch
		$this->other->exec('CREATE TABLE plugin_audit_log (id int) ENGINE=InnoDB');

		$connection = db_connect_real($server['host'], $server['user'], $server['pass'], $collector, 'mysql', $server['port'], 1);

		ob_start();
		$adopted = upgrade_audit_collector_1_3_0($connection);
		ob_end_clean();

		expect($adopted)->toBeTrue()
			->and($local->query('SELECT page, request_status, event_time FROM audit_log')->fetchAll(PDO::FETCH_ASSOC))
			->toBe([['page' => 'cmd.php', 'request_status' => 'completed', 'event_time' => '2026-01-01 10:00:00.000000']])
			->and(audit_adoption_schema($local))->toBe(audit_adoption_schema($this->shipped_pdo))
			->and($this->other->query("SHOW TABLES LIKE 'plugin_audit_log'")->fetchAll())->toHaveCount(1)
			->and(audit_adoption_schema($this->other))->toBe(audit_adoption_schema($this->shipped_pdo));
	} finally {
		$this->admin->exec("DROP DATABASE IF EXISTS `$collector`");
	}
});

test('a Remote Data Collector whose Audit schema can not be finished is not reported upgraded', function () {
	$server    = audit_adoption_server();
	$collector = $this->database . '_collector';

	$this->admin->exec("DROP DATABASE IF EXISTS `$collector`");
	$this->admin->exec("CREATE DATABASE `$collector` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

	try {
		$local = audit_adoption_pdo($collector);
		$local->exec((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'));

		// Two events share a uuid, so the unique index on it can not be added
		$local->exec('ALTER TABLE audit_log DROP INDEX event_uuid');
		$local->exec("INSERT INTO audit_log (page, event_uuid, event_time) VALUES ('host.php', 'same', '2026-01-01 10:00:00'), ('tree.php', 'same', '2026-01-01 10:00:01')");

		$connection = db_connect_real($server['host'], $server['user'], $server['pass'], $collector, 'mysql', $server['port'], 1);

		ob_start();
		$adopted = upgrade_audit_collector_1_3_0($connection);
		ob_end_clean();

		expect($adopted)->toBeFalse()
			->and((int) $local->query('SELECT COUNT(*) FROM audit_log')->fetchColumn())->toBe(2);
	} finally {
		$this->admin->exec("DROP DATABASE IF EXISTS `$collector`");
	}
});

test('a Remote Data Collector whose legacy foreign key can not be looked up is not reported upgraded', function () {
	$server    = audit_adoption_server();
	$collector = $this->database . '_collector';

	$this->admin->exec("DROP DATABASE IF EXISTS `$collector`");
	$this->admin->exec("CREATE DATABASE `$collector` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

	try {
		audit_adoption_pdo($collector)->exec((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'));

		AuditAdoptionFailingPDO::$fail = 'information_schema.TABLE_CONSTRAINTS';

		$connection = new AuditAdoptionFailingPDO("mysql:host={$server['host']};port={$server['port']};dbname=$collector;charset=utf8mb4", $server['user'], $server['pass']);

		ob_start();
		$adopted = upgrade_audit_collector_1_3_0($connection);
		ob_end_clean();

		expect($adopted)->toBeFalse();
	} finally {
		AuditAdoptionFailingPDO::$fail = '';

		$this->admin->exec("DROP DATABASE IF EXISTS `$collector`");
	}
});

/**
 * A collector database built from cacti.sql, at the given version, holding
 * the plugin's event table.
 */
function audit_adoption_collector(object $test, string $version) : PDO {
	$name = $test->database . '_collector';

	$test->admin->exec("DROP DATABASE IF EXISTS `$name`");
	$test->admin->exec("CREATE DATABASE `$name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

	$local = audit_adoption_pdo($name);
	$local->exec((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'));
	$local->exec('DROP TABLE audit_syslog_delivery, audit_log');
	$local->exec("CREATE TABLE plugin_audit_log (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		page varchar(40) DEFAULT NULL,
		user_id int(10) unsigned DEFAULT NULL,
		action varchar(20) DEFAULT NULL,
		ip_address varchar(40) DEFAULT NULL,
		user_agent varchar(256) DEFAULT NULL,
		event_time timestamp DEFAULT CURRENT_TIMESTAMP,
		post longblob,
		outcome varchar(20) NOT NULL DEFAULT 'unknown',
		PRIMARY KEY (id)
	) ENGINE=InnoDB COMMENT='Audit Log for all GUI activities'");
	// The plugin wrote 10:00 UTC on collector 2, whose zone is UTC; the main server's is five hours ahead
	$local->exec("SET time_zone = '+00:00'");
	$local->exec("INSERT INTO plugin_audit_log (page, outcome, event_time) VALUES ('cmd.php', 'request_completed', '2026-01-01 10:00:00')");
	$local->exec("UPDATE poller SET timezone = '+05:00' WHERE id = 1");
	$local->exec("INSERT INTO poller (id, name, timezone) VALUES (2, 'collector', 'UTC')");
	$local->prepare('UPDATE version SET cacti = ?')->execute([$version]);

	// The main server records the collector's zone under Data Collectors
	$test->other->exec("INSERT INTO poller (id, name, timezone) VALUES (2, 'collector', 'UTC')");

	return $local;
}

test('a full sync upgrades the Audit tables of a collector older than 1.3.0, and only of such a collector', function (string $version, bool $adopted) {
	$server = audit_adoption_server();
	$local  = audit_adoption_collector($this, $version);

	try {
		$connection = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database . '_collector', 'mysql', $server['port'], 1);

		expect(replicate_out_audit_schema($connection, 2))->toBeTrue()
			->and($local->query("SHOW TABLES LIKE 'plugin_audit_log'")->fetchAll())->toHaveCount($adopted ? 0 : 1);

		if ($adopted) {
			// Converted in the collector's zone, not in the main server's
			expect($local->query('SELECT page, request_status, event_time FROM audit_log')->fetchAll(PDO::FETCH_ASSOC))
				->toBe([['page' => 'cmd.php', 'request_status' => 'completed', 'event_time' => '2026-01-01 10:00:00.000000']]);
		}
	} finally {
		$this->admin->exec('DROP DATABASE IF EXISTS `' . $this->database . '_collector`');
	}
})->with([
	'1.2 collector'       => ['1.2.30', true],
	'1.3.0 collector'     => ['1.3.0', false],
]);

test('a full sync leaves the version of a collector whose Audit tables it can not upgrade, or whose version it can not read', function () {
	$server = audit_adoption_server();
	$local  = audit_adoption_collector($this, '1.2.30');

	try {
		// Two events share a uuid, so the unique index on it can not be added
		$local->exec("ALTER TABLE plugin_audit_log ADD COLUMN event_uuid char(36) DEFAULT NULL");
		$local->exec("INSERT INTO plugin_audit_log (page, event_uuid) VALUES ('host.php', 'same'), ('tree.php', 'same')");

		$connection = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database . '_collector', 'mysql', $server['port'], 1);

		expect(replicate_out_audit_schema($connection, 2))->toBeFalse();

		$local->exec('DROP TABLE version');

		expect(replicate_out_audit_schema($connection, 2))->toBeFalse();
	} finally {
		$this->admin->exec('DROP DATABASE IF EXISTS `' . $this->database . '_collector`');
	}
});

test('a full sync reads a collector\'s Audit 1.2 times in the zone the main server records for it, and waits while that zone is unknown', function (string $collector_zone, bool $adopted, ?string $expected) {
	$server = audit_adoption_server();
	$local  = audit_adoption_collector($this, '1.2.30');
	$zone   = date_default_timezone_get();

	// The main server's PHP runs in UTC; the collector's Audit 1.2 wrote in its own zone
	$local->prepare('UPDATE poller SET timezone = ? WHERE id = 2')->execute([$collector_zone]);
	$this->other->prepare('UPDATE poller SET timezone = ? WHERE id = 2')->execute([$collector_zone]);
	date_default_timezone_set('UTC');

	try {
		$connection = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database . '_collector', 'mysql', $server['port'], 1);

		expect(replicate_out_audit_schema($connection, 2))->toBe($adopted);

		if ($expected !== null) {
			// The instant the plugin stored, 10:00 UTC, is kept
			expect($local->query('SELECT event_time FROM audit_log')->fetchColumn())->toBe($expected);
		} else {
			expect($local->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_log' AND COLUMN_NAME = 'event_time'")->fetchColumn())->toBe('timestamp');
		}
	} finally {
		date_default_timezone_set($zone);
		$this->admin->exec('DROP DATABASE IF EXISTS `' . $this->database . '_collector`');
	}
})->with([
	'collector one hour ahead' => ['+01:00', true, '2026-01-01 10:00:00.000000'],
	'collector zone unknown'   => ['', false, null],
	'zone PHP does not know'   => ['SYSTEM', false, null],
]);

test('a full sync uses the collector zone just set on the main server, and the session zone the collector wrote with', function () {
	$server = audit_adoption_server();
	$local  = audit_adoption_collector($this, '1.2.30');
	$zone   = date_default_timezone_get();

	// The collector had no zone, so its connections wrote 10:00 New York time in the server's global zone
	$local->exec("UPDATE poller SET timezone = '' WHERE id = 2");
	audit_adoption_pdo($this->database . '_collector')->exec("UPDATE plugin_audit_log SET event_time = '2026-01-01 10:00:00'");

	// The zone is then set under Data Collectors, which the collector receives only later in the sync
	$this->other->exec("UPDATE poller SET timezone = 'America/New_York' WHERE id = 2");
	date_default_timezone_set('UTC');

	try {
		$connection = db_connect_real($server['host'], $server['user'], $server['pass'], $this->database . '_collector', 'mysql', $server['port'], 1);

		expect(replicate_out_audit_schema($connection, 2))->toBeTrue()
			->and($local->query('SELECT event_time FROM audit_log')->fetchColumn())->toBe('2026-01-01 15:00:00.000000');
	} finally {
		date_default_timezone_set($zone);
		$this->admin->exec('DROP DATABASE IF EXISTS `' . $this->database . '_collector`');
	}
});
