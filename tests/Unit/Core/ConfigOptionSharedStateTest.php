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
 * State shared between processes through the settings table (issue#9106):
 * read_config_option($name, true) must see a value another connection wrote
 * after this process cached the old one, and set_config_option_if_exists()
 * must update only a row that is already there.
 *
 * Two PDO connections to one SQLite file stand in for two processes here;
 * tests/integration/DbPluginHelpersMariaDbTest.php repeats the cross-connection
 * read against MariaDB.
 */

require_once dirname(__DIR__, 2) . '/Helpers/UnitStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/database.php';
require_once dirname(__DIR__, 3) . '/lib/functions.php';

beforeEach(function (): void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];
	$this->cli_cache  = $config[OPTIONS_CLI] ?? null;

	$this->file = tempnam(sys_get_temp_dir(), 'cacti_settings_');

	$this->conn = new PDO('sqlite:' . $this->file);
	$this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
	$this->conn->exec("INSERT INTO settings VALUES ('shared_state_test', 'old')");

	// A second connection, as another process would have.
	$this->other = new PDO('sqlite:' . $this->file);

	$database_hostname = 'unit_test_host';
	$database_port     = '0';
	$database_default  = 'unit_test_db';
	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;

	$config[OPTIONS_CLI] = [];
});

afterEach(function (): void {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
	$config[OPTIONS_CLI] = $this->cli_cache;

	$this->conn  = null;
	$this->other = null;
	unlink($this->file);
});

test('a forced read sees a value another connection wrote after it was cached', function (): void {
	expect(read_config_option('shared_state_test'))->toBe('old');

	$this->other->exec("UPDATE settings SET value = 'new' WHERE name = 'shared_state_test'");

	expect(read_config_option('shared_state_test'))->toBe('old')
		->and(read_config_option('shared_state_test', true))->toBe('new')
		->and(read_config_option('shared_state_test'))->toBe('new');
});

test('updating an existing setting stores the value and drops the cached copy', function (): void {
	global $config;

	expect(read_config_option('shared_state_test'))->toBe('old')
		->and(set_config_option_if_exists('shared_state_test', 'running'))->toBeTrue()
		->and($config[OPTIONS_CLI])->not->toHaveKey('shared_state_test')
		->and($this->other->query("SELECT value FROM settings WHERE name = 'shared_state_test'")->fetchColumn())->toBe('running')
		->and(read_config_option('shared_state_test'))->toBe('running');
});

test('a setting that already holds the value still counts as existing', function (): void {
	expect(set_config_option_if_exists('shared_state_test', 'old'))->toBeTrue();
});

test('a missing setting is not created', function (): void {
	global $config;

	$config[OPTIONS_CLI]['shared_state_missing'] = 'cached';

	expect(set_config_option_if_exists('shared_state_missing', 'x'))->toBeFalse()
		->and($this->other->query("SELECT COUNT(*) FROM settings WHERE name = 'shared_state_missing'")->fetchColumn())->toBe(0)
		->and($config[OPTIONS_CLI]['shared_state_missing'])->toBe('cached');
});

test('a row another connection deleted is not recreated', function (): void {
	$this->other->exec("DELETE FROM settings WHERE name = 'shared_state_test'");

	expect(set_config_option_if_exists('shared_state_test', 'done'))->toBeFalse()
		->and($this->other->query('SELECT COUNT(*) FROM settings')->fetchColumn())->toBe(0);
});

test('a failed update returns false', function (): void {
	$this->conn->exec("CREATE TRIGGER reject_settings BEFORE UPDATE ON settings BEGIN SELECT RAISE(FAIL, 'update rejected'); END");

	expect(set_config_option_if_exists('shared_state_test', 'x'))->toBeFalse();
});
