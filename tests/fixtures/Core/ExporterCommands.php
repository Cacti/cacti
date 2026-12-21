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
*/

/*
 * Run one of the exporter command line scripts without Cacti's database.
 *
 *   php ExporterCommands.php cli/configure_gpu_exporter.php --host-id=7 --profile=nvidia --remove
 *   php ExporterCommands.php scripts/ss_gpu_exporter.php 7 nvidia index
 *
 * The script runs at its own line numbers, so Xdebug credits them to the
 * checked-in file. Only cli_check.php (it opens the database) is replaced, and
 * the paths relative to the script are made absolute. The database is an
 * in-memory SQLite copy of the three columns of host and settings that the
 * scripts read, behind the MySQL statements of cacti_exporter_write_setting().
 *
 * The environment selects the scenario:
 *   CACTI_FIXTURE_POLLER      collector identity; "none" leaves it undefined
 *   CACTI_FIXTURE_DB          "none" has no connection, "broken" has no settings table,
 *                             "failing" refuses to commit and cannot roll back
 *   CACTI_FIXTURE_SETTINGS    a JSON object of settings that already exist, name => value
 *   CACTI_FIXTURE_SAPI        "web" runs the script as a web server would, to see it refuse
 *   CACTI_FIXTURE_DST         "old" lacks the DDERIVE data source type
 *   CACTI_FIXTURE_INFINIBAND  "ok" or "fail" replaces the sysfs collector
 *   CACTI_FIXTURE_DUMP        after the script ends, print the settings table as JSON on a last line
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

/** The MySQL statements of cacti_exporter_write_setting(), run by SQLite. */
class ExporterCommandsPDO extends PDO {
	public function __construct() {
		parent::__construct('sqlite::memory:');
		$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
	}

	public function prepare(string $query, array $options = []) : PDOStatement|false {
		$query = str_replace(' FOR UPDATE', '', $query);
		$query = str_replace('ON DUPLICATE KEY UPDATE value = VALUES(value)', 'ON CONFLICT(name) DO UPDATE SET value = excluded.value', $query);

		return parent::prepare($query, $options);
	}

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
		if ($query === 'SHOW CREATE TABLE settings') {
			$query = "SELECT 'settings', 'CREATE TABLE `settings` (`name` varchar(50)) ENGINE=InnoDB'";
		}

		return parent::query($query);
	}

	public function commit() : bool {
		return getenv('CACTI_FIXTURE_DB') === 'failing' ? false : parent::commit();
	}

	public function rollBack() : bool {
		if (getenv('CACTI_FIXTURE_DB') === 'failing') {
			throw new PDOException('connection lost');
		}

		return parent::rollBack();
	}
}

$database = new ExporterCommandsPDO();
$database->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, poller_id INTEGER)');
$database->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$database->exec("INSERT INTO host VALUES (7, '" . gethostname() . "', 1), (8, 'elsewhere', 2)");

foreach (json_decode(getenv('CACTI_FIXTURE_SETTINGS') ?: '{}', true, 512, JSON_THROW_ON_ERROR) as $name => $value) {
	$database->prepare('INSERT INTO settings VALUES (?, ?)')->execute([$name, $value]);
}

if (getenv('CACTI_FIXTURE_DB') === 'broken') {
	$database->exec('DROP TABLE settings');
}

// where cacti_exporter_write_setting() finds the connection of this collector
$database_hostname = 'localhost';
$database_port     = '3306';
$database_default  = 'cacti';
$database_sessions = getenv('CACTI_FIXTURE_DB')  === 'none' ? [] : ["$database_hostname:$database_port:$database_default" => $database];
$data_source_types = getenv('CACTI_FIXTURE_DST') === 'old' ? [7 => 'DERIVE'] : [7 => 'DDERIVE'];

if (getenv('CACTI_FIXTURE_POLLER') !== 'none') {
	define('POLLER_ID', (int) (getenv('CACTI_FIXTURE_POLLER') ?: 1));
}
define('COPYRIGHT_YEARS', '2004-2026');

function get_cacti_cli_version() : string {
	return '1.3.0';
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	fwrite(STDERR, "LOG: $message\n");
}

function db_fetch_row_prepared(string $sql, array $params = []) : array|false {
	global $database;

	$statement = $database->prepare($sql);
	$statement->execute($params);

	return $statement->fetch(PDO::FETCH_ASSOC);
}

$script = $argv[1] ?? '';

if (!is_file($root . '/' . $script)) {
	throw new RuntimeException('Name a script of this repository: ' . $script);
}
$infiniband = getenv('CACTI_FIXTURE_INFINIBAND');
$swap       = [];

foreach (file($root . '/' . $script, FILE_IGNORE_NEW_LINES) as $number => $line) {
	if (str_contains($line, 'include/cli_check.php')) {
		// cli_check.php would load global.php and open the database
		$swap[$number + 1] = '$no_http_headers = true;';
	} elseif ($infiniband !== false && str_contains($line, 'lib/infiniband_sysfs.php')) {
		$swap[$number + 1] = '$loaded = true;';
	} elseif (str_contains($line, "__DIR__ . '/../")) {
		// a copy of the script has nothing beside it
		$swap[$number + 1] = str_replace("__DIR__ . '/../", var_export($root, true) . " . '/", $line);
	}
}

if (getenv('CACTI_FIXTURE_SAPI') === 'web') {
	// the script sees a web SAPI and answers with its own refusal; the status it sets is printed
	require $root . '/tests/fixtures/Core/ExporterWebSapi.php';

	// a namespace may follow only a declare statement, which the command line scripts open with
	foreach (file($root . '/' . $script, FILE_IGNORE_NEW_LINES) as $number => $line) {
		if (str_starts_with($line, 'declare(strict_types')) {
			$swap[$number + 1] = $line . ' namespace CactiExporterWebSapi;';

			break;
		}
	}
}

if ($infiniband === 'ok') {
	function infiniband_sysfs_collect() : string {
		return str_repeat("# TYPE fixture gauge\n", 3000) . "# EOF\n";
	}
} elseif ($infiniband === 'fail') {
	function infiniband_sysfs_collect() : string {
		throw new RuntimeException('no adapter');
	}
}

// The scripts end in exit() before cacti_fixture_map_require() can remove its copy.
// Coverage is recorded by earlier shutdown functions, so remove it last.
register_shutdown_function(static function () : void {
	foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	}
});

if (getenv('CACTI_FIXTURE_DUMP') === '1') {
	register_shutdown_function(static function () use ($database) : void {
		try {
			$settings = $database->query('SELECT name, value FROM settings ORDER BY name')->fetchAll();
		} catch (PDOException $error) {
			// the "broken" scenario has no settings table
			$settings = null;
		}
		print "\n" . json_encode($settings, JSON_THROW_ON_ERROR) . "\n";
	});
}

// the scripts read $_SERVER['argv'], with the script itself first
$_SERVER['argv']    = array_slice($argv, 1);
$_SERVER['argv'][0] = $root . '/' . $script;

cacti_fixture_map_require($root . '/' . $script, $swap);
