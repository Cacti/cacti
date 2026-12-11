<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Runs the real upgrade_rrdcheck_user_log_keys(), lib/log_retention.php, the
// installer notice and the poller_maintenance.php lines through the real
// database and installer helpers. The coverage job has no MySQL server, so the
// connection below keeps the tables in sqlite and rewrites the MySQL-only
// statements those paths issue: CREATE TABLE ... LIKE, the primary key ALTER,
// a two-pair RENAME, ADD INDEX and DELETE ... ORDER BY ... LIMIT. It rejects a DROP PRIMARY
// KEY on a table without one, as MySQL does.

$source = dirname(__DIR__, 3);

require $source . '/tests/Helpers/RequestCoverage.php';
require $source . '/tests/Helpers/FakeMySQLPDO.php';
require $source . '/tests/Helpers/SourceSlice.php';

class LogRetentionConnection extends FakeMySQLPDO {
	/** @var array<int, string> */
	public array $statements = [];

	/** @var array<int, string> patterns of statements that fail when run */
	public array $failures = [];

	/** @var array<string, bool> tables that have a primary key */
	private array $primary = [];

	private int $indexes = 0;

	public function __construct() {
		parent::__construct();

		$this->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

		// A recorder stands in for PHP, so a started copy only notes its arguments.
		$statement = parent::prepare("INSERT INTO settings VALUES ('path_php_binary', ?)");
		$statement->execute([$GLOBALS['recorder']]);
	}

	/**
	 * Create a table as the 1.2.x schema defines it.
	 *
	 * @param array<int, array<int, mixed>> $rows
	 */
	public function oldTable(string $table, array $rows) : void {
		if ($table === 'user_log') {
			$this->exec('CREATE TABLE user_log (username TEXT NOT NULL, user_id INTEGER NOT NULL, time TEXT NOT NULL, result INTEGER NOT NULL, ip TEXT NOT NULL, PRIMARY KEY (username, user_id, time))');
			$this->exec('CREATE INDEX i0__user_id ON user_log (user_id)');
			$this->primary['user_log'] = true;
		} else {
			$this->exec('CREATE TABLE rrdcheck (local_data_id INTEGER NOT NULL, test_date TEXT NOT NULL, message TEXT)');
			$this->primary['rrdcheck'] = false;
		}

		foreach ($rows as $row) {
			$statement = parent::prepare('INSERT INTO ' . $table . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');
			$statement->execute($row);
		}
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		$query              = trim((string) preg_replace('/\s+/', ' ', $query));
		$this->statements[] = $query;

		foreach ($this->failures as $pattern) {
			// The database helpers report a statement that fails as it runs.
			if (preg_match($pattern, $query)) {
				return parent::prepare('SELECT abs(-9223372036854775808)', $options);
			}
		}

		if (preg_match('/^CREATE TABLE `(\w+)` LIKE `(\w+)`$/', $query, $m)) {
			$this->exec('CREATE TABLE ' . $m[1] . ' AS SELECT * FROM ' . $m[2] . ' WHERE 0');
			$this->primary[$m[1]] = $this->primary[$m[2]] ?? false;

			return parent::prepare('SELECT 1 WHERE 0', $options);
		}

		if (preg_match('/^ALTER TABLE `(\w+)` (DROP PRIMARY KEY, )?ADD COLUMN `id` bigint\(20\) unsigned NOT NULL auto_increment FIRST, ADD PRIMARY KEY \(`id`\)$/', $query, $m)) {
			if ($this->primary[$m[1]] !== (($m[2] ?? '') !== '')) {
				throw new PDOException("Incorrect primary key change on `$m[1]`");
			}

			// An empty copy: rebuilding it is what MySQL does with the ALTER.
			$columns = parent::query("SELECT name FROM pragma_table_info('$m[1]')")->fetchAll(PDO::FETCH_COLUMN);
			$this->exec('DROP TABLE ' . $m[1]);
			$this->exec('CREATE TABLE ' . $m[1] . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, ' . implode(', ', $columns) . ')');
			$this->primary[$m[1]] = true;

			return parent::prepare('SELECT 1 WHERE 0', $options);
		}

		if (preg_match('/^RENAME TABLE `(\w+)` TO `(\w+)`, `(\w+)` TO `(\w+)`$/', $query, $m)) {
			foreach ([[$m[1], $m[2]], [$m[3], $m[4]]] as [$from, $to]) {
				$this->exec("ALTER TABLE $from RENAME TO $to");
				$this->primary[$to] = $this->primary[$from];
			}

			return parent::prepare('SELECT 1 WHERE 0', $options);
		}

		// sqlite index names are global, so each gets a unique prefix that SHOW KEYS strips.
		if (preg_match('/^ALTER TABLE `(\w+)` ADD INDEX `?(\w+)`? ?\(([`\w,]+)\)$/', $query, $m)) {
			// MySQL fails the ALTER of a table that does not exist.
			if (parent::query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = '$m[1]'")->fetchAll() === []) {
				return parent::prepare('SELECT abs(-9223372036854775808)', $options);
			}

			$this->exec('CREATE INDEX i' . ++$this->indexes . '__' . $m[2] . ' ON ' . $m[1] . ' (' . str_replace('`', '', $m[3]) . ')');

			return parent::prepare('SELECT 1 WHERE 0', $options);
		}

		if (preg_match('/^SHOW KEYS FROM `(\w+)`$/', $query, $m)) {
			return parent::prepare("SELECT substr(il.name, instr(il.name, '__') + 2) AS Key_name, ii.name AS Column_name
				FROM pragma_index_list('$m[1]') AS il
				JOIN pragma_index_info(il.name) AS ii
				WHERE il.origin = 'c'", $options);
		}

		if (preg_match('/^DELETE FROM `(\w+)` WHERE (.+) ORDER BY (\S+) LIMIT (\d+)$/', $query, $m)) {
			return parent::prepare("DELETE FROM $m[1] WHERE rowid IN (SELECT rowid FROM $m[1] WHERE $m[2] ORDER BY $m[3] LIMIT $m[4])", $options);
		}

		return parent::prepare($query, $options);
	}
}

/**
 * Fail the fixture with a message unless a condition holds.
 *
 * @param bool   $condition The expected outcome
 * @param string $message   What went wrong
 *
 * @return void
 */
function log_retention_check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

/**
 * Point the database helpers at a connection and reset what the run records.
 *
 * @param LogRetentionConnection $connection The connection to use
 *
 * @return void
 */
function log_retention_use(LogRetentionConnection $connection) : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;
	global $database_upgrade_status;

	$database_sessions["$database_hostname:$database_port:$database_default"]  = $connection;
	$database_upgrade_status                                                   = [];

	// Each scenario records the copies it starts in its own file, so a
	// detached recorder that finishes late cannot reach the next scenario.
	$GLOBALS['record'] = $GLOBALS['recorder'] . '.' . ++$GLOBALS['scenario'];
	putenv('LOG_RETENTION_RECORD=' . $GLOBALS['record']);
}

/**
 * The background copies the current scenario started, as the recorder saw them.
 *
 * The recorder runs detached, so its output is awaited for up to two seconds,
 * or a tenth of a second when no copy is expected.
 *
 * @param int $expected The number of copies expected
 *
 * @return array<int, string> The arguments of each started copy
 */
function log_retention_launches(int $expected = 0) : array {
	$log = $GLOBALS['record'];

	for ($wait = 0; $wait < ($expected > 0 ? 200 : 10); $wait++) {
		clearstatcache();

		if ($expected > 0 && is_file($log) && count(file($log)) >= $expected) {
			break;
		}

		usleep(10000);
	}

	return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
}

/**
 * Run the upgrade step and return the installer status of every recorded step.
 *
 * @param LogRetentionConnection $connection The connection to upgrade
 *
 * @return array<int, int> The statuses
 */
function log_retention_upgrade(LogRetentionConnection $connection) : array {
	global $database_upgrade_status, $cacti_upgrade_version;

	log_retention_use($connection);

	// The installer prints one progress character per step, and cacti_log() echoes.
	ob_start();

	try {
		upgrade_rrdcheck_user_log_keys();
	} finally {
		ob_end_clean();
	}

	return array_column($database_upgrade_status[$cacti_upgrade_version] ?? [], 'status');
}

/**
 * Read one column of every row of a table.
 *
 * @param LogRetentionConnection $connection The connection to read
 * @param string                 $sql        The query
 *
 * @return array<int, mixed> The values
 */
function log_retention_column(LogRetentionConnection $connection, string $sql) : array {
	return $connection->query($sql)->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Whether a table exists.
 *
 * @param LogRetentionConnection $connection The connection to read
 * @param string                 $table      The table
 *
 * @return bool
 */
function log_retention_exists(LogRetentionConnection $connection, string $table) : bool {
	return log_retention_column($connection, "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '$table'") !== [];
}

define('CACTI_PATH_BASE', $source);
define('CACTI_PATH_LIBRARY', $source . '/lib');
define('CACTI_PATH_INCLUDE', $source . '/include');
define('CACTI_PATH_INSTALL', $source . '/install');
define('CACTI_PATH_CLI', $source . '/cli');
define('CACTI_PATH_LOG', sys_get_temp_dir());
define('CACTI_WEB', false);
define('CACTI_CLI', true);
define('CACTI_SERVER_OS', 'unix');
define('POLLER_ID', 1);

// Upgrades run in install mode, where schema probes are never served from
// the per-process cache. Each scenario below starts from a different schema.
define('IN_CACTI_INSTALL', 1);

require $source . '/include/global_constants.php';
require $source . '/lib/functions.php';
require $source . '/lib/database.php';
require $source . '/lib/poller.php';
require $source . '/install/functions.php';
require $source . '/install/upgrades/1_3_0.php';

// include/global_languages.php is not loaded; messages stay untranslated.
if (!function_exists('__')) {
	/**
	 * Return a message untranslated, with its arguments substituted.
	 *
	 * @param string $text    The message
	 * @param mixed  ...$args The arguments
	 *
	 * @return string The message
	 */
	function __(string $text, mixed ...$args) : string {
		return $args === [] ? $text : vsprintf($text, $args);
	}
}

$config                = ['cacti_server_os' => 'unix', 'is_web' => false];
$database_sessions     = [];
$database_hostname     = 'log-retention';
$database_port         = 3306;
$database_default      = 'cacti';
$cacti_upgrade_version = '1.3.0';
$recorder              = tempnam(sys_get_temp_dir(), 'log-retention-php-');
$copy_command          = '-q ' . CACTI_PATH_INSTALL . '/log_retention_copy.php';

$record                = '';
$scenario              = 0;

file_put_contents($recorder, "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"\$LOG_RETENTION_RECORD\"\n");
chmod($recorder, 0700);
register_shutdown_function(static function () use ($recorder) : void {
	foreach ([$recorder, ...glob($recorder . '.*')] as $file) {
		unlink($file);
	}
});

$now = time();
$day = 86400;

/**
 * A time the given number of days before the fixture's now.
 *
 * @param float $days Days back
 *
 * @return string The time as Y-m-d H:i:s
 */
function log_retention_ago(float $days) : string {
	return date('Y-m-d H:i:s', (int) ($GLOBALS['now'] - $days * 86400));
}

// A database on the 1.2.x schema: user_log rows on both sides of the default
// one year window, five of them in one second, and rrdcheck rows around a week.
$user_rows = [
	['admin', 1, log_retention_ago(800), 1, '192.0.2.1'],
	['admin', 1, log_retention_ago(400), 1, '192.0.2.1'],
	['guest', 3, log_retention_ago(200), 0, '192.0.2.3'],
	['admin', 1, log_retention_ago(30), 1, '192.0.2.1'],
	['alice', 4, log_retention_ago(10), 2, '192.0.2.4'],
	['bob', 5, log_retention_ago(10), 2, '192.0.2.5'],
	['carol', 6, log_retention_ago(10), 2, '192.0.2.6'],
	['dave', 7, log_retention_ago(10), 2, '192.0.2.7'],
	['erin', 8, log_retention_ago(10), 2, '192.0.2.8'],
	['admin', 1, log_retention_ago(1), 1, '192.0.2.1'],
];

$check_rows = [
	[11, log_retention_ago(30), 'stale'],
	[12, log_retention_ago(8), 'stale'],
	[13, log_retention_ago(6), 'kept'],
	[13, log_retention_ago(6), 'kept'],
	[14, log_retention_ago(0.5), 'kept'],
];

$connection = new LogRetentionConnection();
$connection->oldTable('user_log', $user_rows);
$connection->oldTable('rrdcheck', $check_rows);

$statuses = log_retention_upgrade($connection);

log_retention_check(!in_array(DB_STATUS_ERROR, $statuses, true), 'The upgrade recorded a failed step');
log_retention_check(log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [0] && log_retention_column($connection, 'SELECT COUNT(*) FROM rrdcheck') === [0], 'The upgrade did not leave empty tables');
log_retention_check(log_retention_column($connection, "SELECT name FROM pragma_table_info('user_log') WHERE pk = 1") === ['id'], 'user_log did not get the id primary key');
log_retention_check(log_retention_column($connection, "SELECT name FROM pragma_table_info('rrdcheck') WHERE pk = 1") === ['id'], 'rrdcheck did not get the id primary key');
log_retention_check(db_index_exists('user_log', 'username_user_id_time') && db_index_exists('rrdcheck', 'local_data_id'), 'The upgrade did not add the plain indexes');
log_retention_check(db_index_exists('user_log', 'time') && db_index_exists('rrdcheck', 'test_date'), 'The upgrade did not index the dating columns');
log_retention_check(log_retention_pending_tables() === ['user_log', 'rrdcheck'], 'The old tables were not set aside');
log_retention_check(log_retention_column($connection, 'SELECT COUNT(*) FROM user_log_pre_1_3_0') === [10], 'The old user_log lost rows');
log_retention_check(log_retention_launches(1) === [$copy_command], 'The upgrade did not start the background copy');

// The same database again: nothing is set aside twice and no copy is started.
$statuses = log_retention_upgrade($connection);

log_retention_check(log_retention_launches() === [] && array_unique($statuses) === [DB_STATUS_SKIPPED], 'A second upgrade changed the schema again');

// The copy, in batches of two rows: only the rows inside each window come back,
// the five rows of one second move together, and the old tables are dropped.
log_retention_use($connection);
$connection->exec("INSERT INTO settings VALUES ('rrdcheck_retention', '7')");

log_retention_check(log_retention_copy_pending(2), 'The copy failed');
log_retention_check(log_retention_column($connection, 'SELECT time FROM user_log ORDER BY time') === [log_retention_ago(200), log_retention_ago(30), ...array_fill(0, 5, log_retention_ago(10)), log_retention_ago(1)], 'The copy did not bring back the user_log rows of the last year');
log_retention_check(log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [8], 'The copy brought back aged or duplicate user_log rows');
log_retention_check(log_retention_column($connection, "SELECT COUNT(*) FROM rrdcheck WHERE message = 'kept'") === [3] && log_retention_column($connection, 'SELECT COUNT(*) FROM rrdcheck') === [3], 'The copy did not keep only the rrdcheck rows of the last week');
log_retention_check(!log_retention_exists($connection, 'user_log_pre_1_3_0') && !log_retention_exists($connection, 'rrdcheck_pre_1_3_0'), 'The old tables were not dropped');
log_retention_check(log_retention_launch_copy() === false && log_retention_copy_table('user_log') === 0, 'A finished copy started again');

// The process registry refuses the copy, as it does while another one runs:
// with a processes table and no lock backend, register_process_start() fails.
$connection = new LogRetentionConnection();
$connection->oldTable('user_log', $user_rows);
$connection->oldTable('rrdcheck', $check_rows);
log_retention_upgrade($connection);
$connection->exec('CREATE TABLE processes (id INTEGER)');

log_retention_check(!log_retention_copy_pending(2) && log_retention_exists($connection, 'user_log_pre_1_3_0'), 'A refused copy ran anyway');

$connection->exec('DROP TABLE processes');

// A failed batch is rolled back and keeps the old table for the next try,
// which resumes without copying a row twice. With no window every row returns
// but a zero date, which a strict SQL mode would refuse to insert.
$connection->exec("INSERT INTO settings VALUES ('user_log_retention', '0')");
$connection->exec("INSERT INTO user_log_pre_1_3_0 (username, user_id, time, result, ip) VALUES ('zero', 8, '0000-00-00 00:00:00', 1, '')");

foreach (['/^INSERT INTO `user_log` /', '/^DELETE FROM `user_log_pre_1_3_0` /'] as $failure) {
	$connection->failures = [$failure];

	log_retention_check(log_retention_copy_table('user_log', 2) === false, 'A failed batch reported success');
	log_retention_check(log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [0] && log_retention_column($connection, 'SELECT COUNT(*) FROM user_log_pre_1_3_0') === [11], 'A failed batch was not rolled back');
}

$connection->failures = ['/^INSERT INTO `rrdcheck` /'];

log_retention_check(!log_retention_copy_pending(2) && log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [10], 'A failed table stopped the others or reported success');

$connection->failures = [];

log_retention_check(log_retention_copy_pending(2) && log_retention_pending_tables() === [], 'The copy did not resume after a failure');
log_retention_check(log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [10] && log_retention_column($connection, 'SELECT COUNT(*) FROM rrdcheck') === [3], 'The resumed copy lost or duplicated rows');

// Daily maintenance: the purge removes aged rows in batches, once a day.
$connection->exec("UPDATE settings SET value = '90' WHERE name = 'user_log_retention'");
$connection->exec("INSERT INTO settings VALUES ('log_retention_lastrun', '" . ($now - $day + 60) . "')");

log_retention_maintenance($now);
log_retention_check(log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [10], 'Maintenance purged before a day had passed');

log_retention_maintenance($now + 60);
log_retention_check(log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [7], 'Maintenance did not purge user_log to 90 days');
log_retention_check(log_retention_column($connection, "SELECT value FROM settings WHERE name = 'log_retention_lastrun'") === [(string) ($now + 60)], 'Maintenance did not record its run');
log_retention_check(log_retention_purge('user_log', 1, $now + 85 * $day) === 6, 'The batched purge removed the wrong rows');

$connection->exec("UPDATE settings SET value = 'never' WHERE name = 'user_log_retention'");
log_retention_check(log_retention_days('user_log') === 365, 'An invalid window did not fall back to the default');

$connection->exec("UPDATE settings SET value = '0' WHERE name = 'user_log_retention'");
log_retention_check(log_retention_purge('user_log') === 0, 'Keep All Entries purged rows');

$connection->exec("UPDATE settings SET value = '30' WHERE name = 'user_log_retention'");
$connection->exec("INSERT INTO user_log (username, user_id, time, result, ip) VALUES ('old', 9, '2020-01-01 00:00:00', 1, '')");
$connection->failures = ['/^DELETE FROM `user_log` /'];
log_retention_check(log_retention_purge('user_log') === 0, 'A failed purge reported removed rows');
$connection->failures = [];

// A missing table is left alone.
$connection->exec('DROP TABLE rrdcheck');
log_retention_check(log_retention_purge('rrdcheck') === 0, 'A missing table was purged');

// A fresh install already has the new definition, and an upgrade whose copy
// cannot be prepared, or whose RENAME fails, keeps the old table in place.
foreach (['/^CREATE TABLE `user_log_new` LIKE/', '/^ALTER TABLE `user_log_new` /', '/^RENAME TABLE `user_log` /'] as $failure) {
	$connection = new LogRetentionConnection();
	$connection->oldTable('user_log', $user_rows);
	$connection->failures = [$failure];

	log_retention_upgrade($connection);
	log_retention_check(log_retention_launches() === [] && log_retention_column($connection, 'SELECT COUNT(*) FROM user_log') === [10], 'A failed swap replaced user_log');
}

// The installer's Complete step raises the notice while a copy is pending.
$connection = new LogRetentionConnection();
$connection->oldTable('user_log', $user_rows);
log_retention_upgrade($connection);

require __DIR__ . '/LogRetentionInstallerStubs.php';

$raised = [];
$locals = cacti_fixture_source_block($source . '/lib/installer.php', 'LogRetentionFixture',
	'~(// The upgrade may leave tables to copy back in the background\.\n\t+if \(log_retention_pending_tables\(\) !== \[\]\) \{.*?\n\t{3}\})~s',
	['output' => '']);

log_retention_check($raised === [['log_retention_copy', log_retention_notice(), MESSAGE_LEVEL_INFO]] && str_contains($locals['output'], log_retention_notice()), 'The installer did not raise the background notice');

// poller_maintenance.php loads the library and runs the daily trim.
log_retention_use($connection);
cacti_fixture_source_block($source . '/poller_maintenance.php', 'LogRetentionFixture', "~(require_once\\(CACTI_PATH_LIBRARY \\. '/log_retention\\.php'\\);)~");
cacti_fixture_source_block($source . '/poller_maintenance.php', 'LogRetentionFixture', '~(log_retention_maintenance\(\);)~');

log_retention_check(log_retention_launches(1) === [$copy_command], 'poller_maintenance.php did not start the pending copy');

print "PASS: user_log and rrdcheck are set aside, copied back inside their windows, resumed and trimmed\n";

// Last, the background entry point copies the pending table and exits. Its
// exit ends this fixture, so the result is checked as the process shuts down.
register_shutdown_function(static function () : void {
	if (log_retention_pending_tables() !== []) {
		fwrite(STDERR, "FAIL: install/log_retention_copy.php left a table pending\n");

		exit(1);
	}
});

cacti_fixture_source_block($source . '/install/log_retention_copy.php', 'LogRetentionFixture', "~(ini_set\\('max_execution_time', '0'\\);\n\nexit\\(log_retention_copy_pending\\(\\) \\? 0 : 1\\);)~");

throw new RuntimeException('install/log_retention_copy.php did not exit');
