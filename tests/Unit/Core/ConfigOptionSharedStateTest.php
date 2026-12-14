<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * set_config_option_if_exists() (issue#9106) must update only a settings row
 * that is already there.  Two PDO connections to one SQLite file stand in for
 * two processes.  read_config_option() relies on rowCount() for SELECT, which
 * SQLite does not report, so the forced read across connections is covered by
 * tests/integration/DbPluginHelpersMariaDbTest.php.
 */

require_once dirname(__DIR__, 3) . '/lib/database.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->db_globals = [$database_sessions, $database_hostname, $database_port, $database_default];
	$this->cli_cache  = $config['config_options_array'] ?? null;
	$this->base_path  = $config['base_path'] ?? null;

	// Failed statements are logged under base_path.
	$config['base_path'] = sys_get_temp_dir() . '/cacti_settings_log_' . getmypid();
	if (!is_dir($config['base_path'] . '/log')) {
		mkdir($config['base_path'] . '/log', 0700, true);
	}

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

	$config['config_options_array'] = [];
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	[$database_sessions, $database_hostname, $database_port, $database_default] = $this->db_globals;
	$config['config_options_array'] = $this->cli_cache;
	$config['base_path']            = $this->base_path;

	$this->conn  = null;
	$this->other = null;
	unlink($this->file);
});

test('updating an existing setting stores the value and drops the cached copy', function () {
	global $config;

	$config['config_options_array']['shared_state_test'] = 'old';

	expect(set_config_option_if_exists('shared_state_test', 'running'))->toBeTrue()
		->and($config['config_options_array'])->not->toHaveKey('shared_state_test')
		->and($this->other->query("SELECT value FROM settings WHERE name = 'shared_state_test'")->fetchColumn())->toBe('running');
});

test('a web request drops the cached copy from the session', function () {
	global $config;

	// Later tests check isset($_SESSION), so leave it as it was found.
	$session = $GLOBALS['_SESSION'] ?? null;

	$config['is_web']                                   = true;
	$_SESSION['sess_config_array']['shared_state_test'] = 'old';

	try {
		expect(set_config_option_if_exists('shared_state_test', 'running'))->toBeTrue()
			->and($_SESSION['sess_config_array'])->not->toHaveKey('shared_state_test');
	} finally {
		$config['is_web'] = false;

		if ($session === null) {
			unset($GLOBALS['_SESSION']);
		} else {
			$GLOBALS['_SESSION'] = $session;
		}
	}
});

test('a setting that already holds the value still counts as existing', function () {
	expect(set_config_option_if_exists('shared_state_test', 'old'))->toBeTrue();
});

test('a missing setting is not created', function () {
	global $config;

	$config['config_options_array']['shared_state_missing'] = 'cached';

	expect(set_config_option_if_exists('shared_state_missing', 'x'))->toBeFalse()
		->and($this->other->query("SELECT COUNT(*) FROM settings WHERE name = 'shared_state_missing'")->fetchColumn())->toBe(0)
		->and($config['config_options_array']['shared_state_missing'])->toBe('cached');
});

test('a row another connection deleted is not recreated', function () {
	$this->other->exec("DELETE FROM settings WHERE name = 'shared_state_test'");

	expect(set_config_option_if_exists('shared_state_test', 'done'))->toBeFalse()
		->and($this->other->query('SELECT COUNT(*) FROM settings')->fetchColumn())->toBe(0);
});

test('a failed update returns false', function () {
	$this->conn->exec("CREATE TRIGGER reject_settings BEFORE UPDATE ON settings BEGIN SELECT RAISE(FAIL, 'update rejected'); END");

	expect(set_config_option_if_exists('shared_state_test', 'x'))->toBeFalse();
});
