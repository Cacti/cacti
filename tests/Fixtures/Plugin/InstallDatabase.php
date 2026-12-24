<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

declare(strict_types = 1);

require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

/**
 * Seed one plugin hook in an isolated SQLite database. CactiTestCase owns
 * session and connection cleanup. Callers save the database diagnostic globals.
 *
 * @param int $hookStatus Initial status before installation or configuration.
 */
function plugin_install_database(string $name, int $hookStatus) : FakeMySQLPDO {
	$db = new class extends FakeMySQLPDO {
		public function prepare(string $query, array $options = []) : PDOStatement|false {
			return parent::prepare(str_replace('NOW()', 'CURRENT_TIMESTAMP', $query), $options);
		}
	};
	$db->exec('CREATE TABLE user_auth (id INTEGER, username TEXT)');
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$db->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT, name TEXT, author TEXT, webpage TEXT, version TEXT, last_updated TEXT, status INTEGER DEFAULT 0)');
	$db->exec('CREATE TABLE plugin_hooks (name TEXT, status INTEGER)');
	$db->exec('CREATE TABLE poller (id INTEGER, last_status TEXT, disabled TEXT)');
	$db->prepare('INSERT INTO plugin_hooks VALUES (?, ?)')->execute([$name, $hookStatus]);
	$GLOBALS['database_hostname']      = 'config-lifecycle-test';
	$GLOBALS['database_port']          = 0;
	$GLOBALS['database_default']       = 'config-lifecycle-test';
	$GLOBALS['database_sessions']      = ['config-lifecycle-test:0:config-lifecycle-test' => $db];
	$GLOBALS['database_total_queries'] = 0;
	$_SESSION[SESS_MESSAGES]           = [];

	return $db;
}
