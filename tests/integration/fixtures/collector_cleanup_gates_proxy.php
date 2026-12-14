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

declare(strict_types = 1);

namespace Cacti\Test\CollectorCleanupGatesProxyE2e;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}

/*
 * CLI subprocess probe for CollectorCleanupGatesE2eTest that exercises
 * poller_maintenance.php's proxy queue filtering (rrdclean_proxy_name_is_allowed
 * and remove_files) against the shared file-backed SQLite database.
 */
$root = dirname(__DIR__, 3);
$db   = (string) getenv('CACTI_E2E_DB');
$rra  = (string) getenv('CACTI_E2E_RRA');

if ($db === '') {
	fwrite(STDERR, "Missing CACTI_E2E_DB\n");
	exit(1);
}

require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/tests/Helpers/FakeMySQLPDO.php';
require $root . '/include/global_constants.php';
require $root . '/include/vendor/autoload.php';
require $root . '/lib/functions.php';

$pdo = new \PDO('sqlite:' . $db);
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
$pdo->exec('PRAGMA busy_timeout = 5000');

if (!defined('CACTI_PATH_RRA')) {
	define('CACTI_PATH_RRA', $rra !== '' ? $rra : $root . '/rra');
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $root);
}

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', 'unix');
}

$GLOBALS['e2e_proxy_pdo']      = $pdo;
$GLOBALS['e2e_proxy_commands'] = [];
$GLOBALS['e2e_proxy_logs']     = [];
$GLOBALS['e2e_proxy_removed']  = [];
$GLOBALS['archived']           = 0;
$GLOBALS['purged']             = 0;

function read_config_option(string $name, bool $force = false) : mixed {
	$stmt = $GLOBALS['e2e_proxy_pdo']->prepare('SELECT value FROM settings WHERE name = ?');
	$stmt->execute([$name]);
	$val = $stmt->fetchColumn();

	return $val === false ? '' : $val;
}

function cacti_log(string $message, mixed ...$details) : void {
	$GLOBALS['e2e_proxy_logs'][] = $message;
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$stmt = $GLOBALS['e2e_proxy_pdo']->prepare($sql);

	return $stmt->execute($params);
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$stmt = $GLOBALS['e2e_proxy_pdo']->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll();
}

function maint_debug(string $message) : void {
}

function rrd_init() : string {
	return 'proxy-pipe';
}

function rrd_close(mixed $pipe) : void {
}

function rrdtool_execute(string $command, mixed ...$arguments) : bool {
	if ($command !== 'setcnn timeout off') {
		$GLOBALS['e2e_proxy_commands'][] = $command;
	}

	return true;
}

function api_data_source_remove(mixed $id) : void {
	$GLOBALS['e2e_proxy_removed'][] = (int) $id;
}

\cacti_fixture_source_function($root . '/lib/rrdcleaner.php', 'rrdclean_names_in_use', __NAMESPACE__);

foreach (['rrdclean_proxy_name_is_allowed', 'remove_files'] as $fn) {
	\cacti_fixture_source_function($root . '/poller_maintenance.php', $fn, __NAMESPACE__);
}

$rows = $pdo->query('SELECT DISTINCT id, name, local_data_id, action FROM data_source_purge_action ORDER BY id')->fetchAll();
remove_files($rows);

$remaining = (int) $pdo->query('SELECT COUNT(*) FROM data_source_purge_action')->fetchColumn();

print json_encode([
	'commands'  => $GLOBALS['e2e_proxy_commands'],
	'logs'      => $GLOBALS['e2e_proxy_logs'],
	'removed'   => $GLOBALS['e2e_proxy_removed'],
	'purged'    => $GLOBALS['purged'],
	'archived'  => $GLOBALS['archived'],
	'remaining' => $remaining,
], JSON_THROW_ON_ERROR) . "\n";
exit(0);
