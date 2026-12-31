<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\DatabaseReconnect;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Issue #9779: a lost connection must be replaced by a new one, and only the
 * lost one may be closed.  db_check_reconnect() probes the connection with a
 * query of its own; when the probe fails too, it must not start a second
 * reconnect.  Child process only: the stubs below stand in for the library
 * helpers and for sleep(), and SQLite connections stand in for MariaDB ones
 * that report error 2006.
 */

const POLLER_VERBOSITY_DEBUG = 5;

define('CACTI_PATH_INCLUDE', sys_get_temp_dir() . '/cacti-no-config-' . getmypid());

$root = dirname(__DIR__, 3);

class LostConnectionException extends \PDOException {
	public function __construct() {
		parent::__construct('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');

		$this->code      = 'HY000';
		$this->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
	}
}

class Statement extends \PDOStatement {
	/** @var array<int, array{0: string, 1: string}> the connection name and the SQL of each statement run */
	public static array $log = [];

	public ?Connection $conn = null;

	public string $sql = '';

	protected function __construct() {
	}

	public function execute(?array $params = null) : bool {
		self::$log[] = [$this->conn->name, $this->sql];

		if ($this->conn->lost) {
			throw new LostConnectionException();
		}

		return parent::execute($params);
	}
}

class Connection extends \PDO {
	public bool $lost = false;

	public function __construct(public string $name) {
		parent::__construct('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

		$this->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [Statement::class]);
	}

	public function prepare(string $query, array $options = []) : \PDOStatement|false {
		// SQLite cannot parse KILL; run a harmless statement and keep the original text
		$statement = parent::prepare(str_starts_with($query, 'KILL') ? 'SELECT 1' : $query, $options);

		if ($statement instanceof Statement) {
			$statement->conn = $this;
			$statement->sql  = $query;
		}

		return $statement;
	}

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs) : \PDOStatement|false {
		if ($this->lost) {
			throw new LostConnectionException();
		}

		return parent::query($query);
	}
}

function cacti_object_hash(object $object) : string {
	return spl_object_hash($object);
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function clean_up_lines(string $string) : string {
	return preg_replace('/\s+/', ' ', trim($string));
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	$GLOBALS['fixture_logs'][] = $message;
}

function syslog(int $priority, string $message) : bool {
	return true;
}

// the real sleep() would wait 5 seconds, and a reconnect that loops must end the test
function sleep(int $seconds) : int {
	$GLOBALS['fixture_sleeps']++;

	if ($GLOBALS['fixture_sleeps'] > $GLOBALS['fixture_sleep_limit']) {
		throw new \RuntimeException('reconnect did not end');
	}

	return 0;
}

// stands in for the server: hands out the next prepared connection, a new one per call from a closure, or none
function db_connect_real(string $device, string $user, string $pass, string $db_name, string $db_type, int $port, int $retries, bool $ssl, string $key, string $cert, string $ca, string $capath, bool $verify) : mixed {
	global $database_sessions, $database_details;

	$GLOBALS['fixture_connects'][] = "$device:$port:$db_name";

	$connection = $GLOBALS['fixture_next_connection'];
	$connection = $connection instanceof \Closure ? $connection() : $connection;

	if ($connection !== false) {
		$database_sessions["$device:$port:$db_name"]    = $connection;
		$database_details[spl_object_hash($connection)] = [
			'database_conn'                   => $connection,
			'database_hostname'               => $device,
			'database_username'               => $user,
			'database_password'               => $pass,
			'database_default'                => $db_name,
			'database_type'                   => $db_type,
			'database_port'                   => $port,
			'database_retries'                => $retries,
			'database_ssl'                    => $ssl,
			'database_ssl_key'                => $key,
			'database_ssl_cert'               => $cert,
			'database_ssl_ca'                 => $ca,
			'database_ssl_capath'             => $capath,
			'database_ssl_verify_server_cert' => $verify,
		];
	}

	return $connection;
}

foreach (['db_current_connection', 'db_config_server', 'db_check_reconnect', 'db_close', 'db_execute', 'db_execute_prepared', 'db_fetch_cell', 'db_fetch_cell_prepared', 'db_strip_control_chars'] as $function) {
	\cacti_fixture_source_function($root . '/lib/database.php', $function, __NAMESPACE__);
}

// db_execute_prepared() looks its return function up by name, in the global namespace
\cacti_fixture_source_function($root . '/lib/database.php', 'db_fetch_cell_return', '');
\cacti_fixture_source_function($root . '/lib/database.php', 'db_warning_handler', '');

global $database_sessions, $database_details, $database_hostname, $database_username, $database_password, $database_default, $database_type, $database_port, $database_retries;
global $database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca, $database_ssl_capath, $database_ssl_verify_server_cert, $database_persist, $database_total_queries, $database_log, $database_last_error, $config, $error_logged;

$results = [];

function scenario() : array {
	global $database_sessions, $database_details, $database_hostname, $database_username, $database_password, $database_default, $database_type, $database_port, $database_retries;
	global $database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca, $database_ssl_capath, $database_ssl_verify_server_cert, $database_persist, $database_last_error, $config, $error_logged, $affected_rows;

	$config                          = [];
	$error_logged                    = [];
	$affected_rows                   = [];
	$database_persist                = false;
	$database_last_error             = '';
	$database_hostname               = 'main';
	$database_username               = 'cacti';
	$database_password               = 'secret';
	$database_default                = 'cacti';
	$database_type                   = 'mysql';
	$database_port                   = 3306;
	$database_retries                = 2;
	$database_ssl                    = false;
	$database_ssl_key                = '';
	$database_ssl_cert               = '';
	$database_ssl_ca                 = '';
	$database_ssl_capath             = '';
	$database_ssl_verify_server_cert = false;

	$main   = new Connection('main');
	$remote = new Connection('remote');

	$database_sessions = ['main:3306:cacti' => $main, 'remote:3306:cacti' => $remote];
	$database_details  = [];

	foreach (['main' => $main, 'remote' => $remote] as $host => $connection) {
		$database_details[spl_object_hash($connection)] = [
			'database_conn'                   => $connection,
			'database_hostname'               => $host,
			'database_username'               => $host . '_user',
			'database_password'               => $host . '_secret',
			'database_default'                => 'cacti',
			'database_type'                   => 'mysql',
			'database_port'                   => 3306,
			'database_retries'                => 2,
			'database_ssl'                    => false,
			'database_ssl_key'                => '',
			'database_ssl_cert'               => '',
			'database_ssl_ca'                 => '',
			'database_ssl_capath'             => '',
			'database_ssl_verify_server_cert' => false,
		];
	}

	Statement::$log                     = [];
	$GLOBALS['fixture_logs']            = [];
	$GLOBALS['fixture_sleeps']          = 0;
	$GLOBALS['fixture_sleep_limit']     = 3;
	$GLOBALS['database_replaced']       = null;
	$GLOBALS['fixture_connects']        = [];
	$GLOBALS['fixture_next_connection'] = false;

	return [$main, $remote];
}

function killed(string $name) : bool {
	foreach (Statement::$log as [$connection, $sql]) {
		if ($connection === $name && str_starts_with($sql, 'KILL')) {
			return true;
		}
	}

	return false;
}

// a lost data collector connection is replaced by a new one to the same server, and the main one stays open
[$main, $remote] = scenario();
$remote->lost    = true;
$new             = new Connection('remote2');

$GLOBALS['fixture_next_connection'] = $new;

$handle = $remote;
$value  = db_fetch_cell_prepared('SELECT ?', [7], '', true, $handle);

$results['the statement runs again on the new connection']  = $value == 7 && in_array(['remote2', 'SELECT ?'], Statement::$log, true);
$results['one reconnect attempt, one wait']                 = $GLOBALS['fixture_sleeps']                               === 1 && $GLOBALS['fixture_connects'] === ['remote:3306:cacti'];
$results['the main connection is not closed']               = !killed('main') && $database_sessions['main:3306:cacti'] === $main;
$results['the new connection takes the lost one\'s place']  = $database_sessions['remote:3306:cacti']                  === $new;
$results['the lost connection is forgotten']                = !isset($database_details[spl_object_hash($remote)]);
$results['the main settings are not replaced']              = $database_hostname === 'main' && $database_username === 'cacti';

// the caller still holds the lost connection, as it passes its handle by value
db_execute_prepared('SELECT 10', [], true, $remote);

$results['the next statement runs on the new connection']   = in_array(['remote2', 'SELECT 10'], Statement::$log, true);
$results['the next statement does not reach the main one']  = !in_array(['main', 'SELECT 10'], Statement::$log, true) && $GLOBALS['fixture_connects'] === ['remote:3306:cacti'];

// the lost connection is the default one
[$main, $remote] = scenario();
$main->lost      = true;
$new             = new Connection('main2');

$GLOBALS['fixture_next_connection'] = $new;

$value = db_fetch_cell('SELECT 8');

$results['the default connection is replaced']   = $value == 8 && $database_sessions['main:3306:cacti'] === $new;
$results['the other connection stays open']      = $database_sessions['remote:3306:cacti']              === $remote && !killed('remote');

// no new connection can be made
[$main, $remote] = scenario();
$remote->lost    = true;

$handle = $remote;
$value  = db_fetch_cell_prepared('SELECT ?', [9], '', false, $handle);

$results['without a new connection the statement fails']     = $value                                                   === false && str_contains($database_last_error, 'Error 2006: ');
$results['the failure is logged']                            = count($GLOBALS['fixture_logs'])                          === 1 && str_contains($GLOBALS['fixture_logs'][0], 'could not be replaced');
$results['it waits once and does not try again']             = $GLOBALS['fixture_sleeps']                               === 1 && count($GLOBALS['fixture_connects']) === 1;
$results['the main connection is open and not closed']       = !killed('main') && $database_sessions['main:3306:cacti'] === $main;

// the collector is still down, and the caller goes on with its next statement
$GLOBALS['fixture_next_connection'] = new Connection('main2');

$value = db_execute_prepared('SELECT 11', [], true, $remote);

$results['after a failed reconnect the next statement fails at once']   = $value === false && $GLOBALS['fixture_sleeps'] === 1;
$results['after a failed reconnect no statement reaches the main one']  = !in_array('SELECT 11', array_column(Statement::$log, 1), true) && $GLOBALS['fixture_connects'] === ['remote:3306:cacti'];

// every new connection is lost too
[$main, $remote] = scenario();
$remote->lost    = true;

$GLOBALS['fixture_sleep_limit']     = 5;
$GLOBALS['fixture_next_connection'] = static function () : Connection {
	$connection       = new Connection('remote2');
	$connection->lost = true;

	return $connection;
};

$value = db_execute_prepared('SELECT 12', [], true, $remote);

$results['it gives up after five losses']            = $value === false && $GLOBALS['fixture_sleeps'] === 5;
$results['it does not log that replacing it failed'] = count($GLOBALS['fixture_logs']) === 1 && str_contains($GLOBALS['fixture_logs'][0], 'was lost 5 times');

// a connection that is still up is left alone
[$main, $remote] = scenario();

$handle = $remote;

$results['a working connection is kept'] = db_check_reconnect($handle) === true && $handle === $remote && $GLOBALS['fixture_connects'] === [];

print json_encode($results, JSON_THROW_ON_ERROR) . "\n";
