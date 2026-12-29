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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/include/global.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

class DisabledPluginAccessStatement extends PDOStatement {
	private ?array $rows = null;

	protected function __construct() {
	}

	public function execute(?array $params = null) : bool {
		$result     = parent::execute($params);
		$this->rows = $this->columnCount() > 0 ? parent::fetchAll(PDO::FETCH_ASSOC) : null;

		return $result;
	}

	public function rowCount() : int {
		return $this->rows === null ? parent::rowCount() : count($this->rows);
	}

	public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args) : array {
		return $this->rows ?? parent::fetchAll($mode, ...$args);
	}
}

function disabled_plugin_with_db(callable $callback) : void {
	$keys = [
		'database_hostname',
		'database_port',
		'database_default',
		'database_sessions',
		'database_total_queries',
		'config',
		'database_log',
		'database_last_error',
		'affected_rows',
		'error_logged',
		'user_auth_realms',
		'user_auth_realm_filenames',
		'plugins_integrated',
	];
	$saved   = [];
	$session = $_SESSION ?? [];

	foreach ($keys as $key) {
		$saved[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
	}

	try {
		$db = new FakeMySQLPDO();
		$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DisabledPluginAccessStatement::class, []]);
		$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
		$db->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT, name TEXT, status INTEGER, author TEXT, webpage TEXT, version TEXT, last_updated TEXT)');
		$db->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
		$db->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY, name TEXT, hook TEXT, file TEXT, function TEXT, status INTEGER)');
		$db->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)');
		$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)');
		$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
		$db->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
		$db->exec('CREATE TABLE user_auth_cache (user_id INTEGER, hostname TEXT, token TEXT, time TEXT)');
		$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, realm INTEGER, reset_perms INTEGER)');
		$db->exec('CREATE TABLE poller (id INTEGER, last_status TEXT, disabled TEXT)');

		$db->exec("INSERT INTO plugin_realms VALUES (1, 'internal', 'plugins.php', 'Plugin Management')");
		$db->exec("INSERT INTO plugin_realms VALUES (5, 'monitor', 'monitor.php', 'View Monitoring')");
		$db->exec("INSERT INTO plugin_realms VALUES (6, 'thold', 'thold_graph.php', 'View Thresholds')");
		$db->exec("INSERT INTO plugin_config VALUES (1, 'monitor', 'Monitor', 4, 'Cacti', '', '2.6', '')");
		$db->exec("INSERT INTO plugin_config VALUES (2, 'thold', 'Thresholds', 1, 'Cacti', '', '1.8', '')");
		$db->exec("INSERT INTO user_auth VALUES (1, 'admin', 'on', 0, 0)");
		$db->exec('INSERT INTO user_auth_realm VALUES (101, 1), (105, 1), (106, 1), (8, 1), (15, 1)');

		$GLOBALS['database_hostname']      = 'disabled-plugin-test';
		$GLOBALS['database_port']          = 0;
		$GLOBALS['database_default']       = 'disabled-plugin-test';
		$GLOBALS['database_sessions']      = ['disabled-plugin-test:0:disabled-plugin-test' => $db];
		$GLOBALS['database_total_queries'] = 0;

		if (!is_array($GLOBALS['config'] ?? null)) {
			$GLOBALS['config'] = [];
		}

		$GLOBALS['config']['cacti_db_version'] = '1.3.0';
		$GLOBALS['plugins_integrated']         = ['spikekill', 'clog', 'realtime'];

		api_plugin_load_realms();

		$callback($db);
	} finally {
		$_SESSION = $session;

		foreach ($saved as $key => [$exists, $value]) {
			if ($exists) {
				$GLOBALS[$key] = $value;
			} else {
				unset($GLOBALS[$key]);
			}
		}
	}
}

/**
 * Runs the real include/auth.php entrypoint in an isolated PHP subprocess
 * backed by an in-memory SQLite FakeMySQLPDO database.
 *
 * @param array<string, mixed> $scenario
 *
 * @return array{exit_code: int, stdout: string, stderr: string}
 */
function disabled_plugin_run_auth_probe(array $scenario) : array {
	$root    = dirname(__DIR__, 3);
	$probe   = dirname(__DIR__, 2) . '/fixtures/Core/DisabledPluginAuthProbe.php';
	$payload = base64_encode((string) json_encode($scenario));

	$cmd  = [PHP_BINARY, $probe, $payload];
	$spec = [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	];

	$proc = proc_open($cmd, $spec, $pipes, $root);
	expect($proc)->not->toBeFalse();

	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$exit_code = proc_close($proc);

	return [
		'exit_code' => $exit_code,
		'stdout'    => $stdout === false ? '' : $stdout,
		'stderr'    => $stderr === false ? '' : $stderr,
	];
}

test('api_plugin_get_script_plugin extracts plugin directories and ignores core or sibling paths (#1406)', function () : void {
	expect(api_plugin_get_script_plugin('/var/www/cacti/plugins/monitor/monitor.php', '/plugins/monitor/monitor.php', '/var/www/cacti/plugins', '/'))->toBe('monitor')
		->and(api_plugin_get_script_plugin('/var/www/cacti/plugins/monitor/ajax/status.php', '/plugins/monitor/ajax/status.php', '/var/www/cacti/plugins', '/'))->toBe('monitor')
		->and(api_plugin_get_script_plugin('C:\\cacti\\plugins\\thold\\thold_graph.php', '/plugins/thold/thold_graph.php', 'C:\\cacti\\plugins', '/'))->toBe('thold')
		->and(api_plugin_get_script_plugin('/opt/external-plugins/monitor/monitor.php', '/cacti/plugins/monitor/monitor.php', '/var/www/cacti/plugins', '/cacti/'))->toBe('monitor')
		->and(api_plugin_get_script_plugin('/opt/external-plugins/monitor/monitor.php', '//cacti//plugins//monitor/monitor.php', '/var/www/cacti/plugins', '/cacti/'))->toBe('monitor')
		->and(api_plugin_get_script_plugin('/var/www/cacti/plugins/index.php', '/plugins/index.php', '/var/www/cacti/plugins', '/'))->toBe('')
		->and(api_plugin_get_script_plugin('/var/www/cacti/plugins_extra/monitor/monitor.php', '/plugins_extra/monitor/monitor.php', '/var/www/cacti/plugins', '/'))->toBe('')
		->and(api_plugin_get_script_plugin('/var/www/cacti/plugins.php', '/plugins.php', '/var/www/cacti/plugins', '/'))->toBe('')
		->and(api_plugin_get_script_plugin('/var/www/cacti/settings.php', '/settings.php', '/var/www/cacti/plugins', '/'))->toBe('');
});

test('api_plugin_realm_is_disabled and api_plugin_request_is_disabled block disabled plugins while preserving core, internal, and integrated realms (#1406)', function () : void {
	disabled_plugin_with_db(function (FakeMySQLPDO $db) : void {
		// Disabled plugin (status=4) is blocked by realm and by script path
		expect(api_plugin_realm_is_disabled(105, true))->toBeTrue()
			->and(api_plugin_request_is_disabled(105, CACTI_PATH_PLUGINS . '/monitor/monitor.php', '/plugins/monitor/monitor.php', true))->toBeTrue()
			// Core filename collision under disabled plugin directory (index.php -> realm 8, help.php -> realm -1)
			->and(api_plugin_request_is_disabled(8, CACTI_PATH_PLUGINS . '/monitor/index.php', '/plugins/monitor/index.php', true))->toBeTrue()
			->and(api_plugin_request_is_disabled(-1, CACTI_PATH_PLUGINS . '/monitor/help.php', '/plugins/monitor/help.php', true))->toBeTrue()
			// Uninstalled plugin directory (not present in plugin_config)
			->and(api_plugin_request_is_disabled(0, CACTI_PATH_PLUGINS . '/rogue/admin.php', '/plugins/rogue/admin.php', true))->toBeTrue()
			// Enabled plugin (status=1) is allowed
			->and(api_plugin_realm_is_disabled(106, true))->toBeFalse()
			->and(api_plugin_request_is_disabled(106, CACTI_PATH_PLUGINS . '/thold/thold_graph.php', '/plugins/thold/thold_graph.php', true))->toBeFalse()
			// Internal plugin management realm (plugins.php, realm 101) is never blocked
			->and(api_plugin_realm_is_disabled(101, true))->toBeFalse()
			->and(api_plugin_request_is_disabled(101, CACTI_PATH_BASE . '/plugins.php', '/plugins.php', true))->toBeFalse()
			// Core realms, spikekill (1043), and external links (10000+) are never blocked
			->and(api_plugin_realm_is_disabled(15, true))->toBeFalse()
			->and(api_plugin_realm_is_disabled(1043, true))->toBeFalse()
			->and(api_plugin_realm_is_disabled(10001, true))->toBeFalse()
			->and(api_plugin_request_is_disabled(15, CACTI_PATH_BASE . '/settings.php', '/settings.php', true))->toBeFalse();

		// Other non-active plugin statuses (0=not installed, 2=config issues, 3=awaiting upgrade, 7=disabled by error)
		foreach ([0, 2, 3, 7] as $inactive_status) {
			$db->prepare("UPDATE plugin_config SET status = ? WHERE directory = 'monitor'")->execute([$inactive_status]);
			expect(api_plugin_realm_is_disabled(105, true))->toBeTrue();
		}

		// Re-enabling makes the plugin accessible again
		$db->exec("UPDATE plugin_config SET status = 1 WHERE directory = 'monitor'");
		expect(api_plugin_realm_is_disabled(105, true))->toBeFalse();
	});
});

test('api_plugin_user_realm_auth denies disabled plugin realms even when cached in session (#1406)', function () : void {
	disabled_plugin_with_db(function (FakeMySQLPDO $db) : void {
		$_SESSION[SESS_USER_ID]          = 1;
		$_SESSION[SESS_USER_REALMS][101] = true;
		$_SESSION[SESS_USER_REALMS][105] = true;
		$_SESSION[SESS_USER_REALMS][106] = true;

		// Force refresh of static cache for monitor (disabled) and thold (enabled)
		api_plugin_is_enabled('monitor', true);
		api_plugin_is_enabled('thold', true);

		expect(api_plugin_user_realm_auth('monitor.php'))->toBeFalse()
			->and(api_plugin_user_realm_auth('thold_graph.php'))->toBeTrue()
			->and(api_plugin_user_realm_auth('plugins.php'))->toBeTrue();

		// Disabling thold updates the static cache and denies access immediately
		api_plugin_disable('thold');
		expect(api_plugin_user_realm_auth('thold_graph.php'))->toBeFalse();
	});
});

test('include/auth.php blocks direct web, ajax, json, and text requests to disabled plugins while allowing enabled plugins and core pages (#1406)', function () : void {
	$root   = dirname(__DIR__, 3);
	$helper = dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

	// 1. Disabled plugin HTML page is blocked with 403 and Plugin Disabled message
	$disabled_html = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
	]);
	expect($disabled_html['exit_code'])->toBe(0)
		->and($disabled_html['stdout'])->toContain('Plugin Disabled')
		->and($disabled_html['stdout'])->toContain('This plugin is currently disabled.')
		->and($disabled_html['stdout'])->not->toContain('PROBE_ALLOWED_REACHED')
		->and($disabled_html['stderr'])->toContain('HTTP_STATUS=403');

	// 2. Disabled plugin page colliding with core index.php (realm 8) is still blocked
	$disabled_collision = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins/monitor/index.php',
		'script_name'     => '/plugins/monitor/index.php',
		'monitor_status'  => 4,
	]);
	expect($disabled_collision['stdout'])->toContain('Plugin Disabled')
		->and($disabled_collision['stdout'])->not->toContain('PROBE_ALLOWED_REACHED')
		->and($disabled_collision['stderr'])->toContain('HTTP_STATUS=403');

	// 3. Disabled plugin page colliding with unrestricted help.php (realm -1) is still blocked
	$disabled_unrestricted = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins/monitor/help.php',
		'script_name'     => '/plugins/monitor/help.php',
		'monitor_status'  => 4,
	]);
	expect($disabled_unrestricted['stdout'])->toContain('Plugin Disabled')
		->and($disabled_unrestricted['stdout'])->not->toContain('PROBE_ALLOWED_REACHED')
		->and($disabled_unrestricted['stderr'])->toContain('HTTP_STATUS=403');

	// 4. Disabled plugin JSON endpoint returns 403 JSON payload
	$disabled_json = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
		'auth_json'       => true,
	]);
	$decoded = json_decode($disabled_json['stdout'], true);
	expect($decoded)->toBeArray()
		->and($decoded['status'] ?? null)->toBe('403')
		->and($decoded['statusText'] ?? null)->toBe('Plugin Disabled')
		->and($disabled_json['stderr'])->toContain('HTTP_STATUS=403');

	// 5. Disabled plugin text endpoint returns 403 fatal text
	$disabled_text = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
		'auth_text'       => true,
	]);
	expect($disabled_text['stdout'])->toContain('FATAL: This plugin is currently disabled.')
		->and($disabled_text['stdout'])->not->toContain('PROBE_ALLOWED_REACHED')
		->and($disabled_text['stderr'])->toContain('HTTP_STATUS=403');

	// 6. Disabled plugin AJAX endpoint returns disabled text without reaching body
	$disabled_ajax = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/plugins/monitor/monitor.php',
		'monitor_status'  => 4,
		'ajax'            => true,
	]);
	expect($disabled_ajax['stdout'])->toContain('This plugin is currently disabled.')
		->and($disabled_ajax['stdout'])->not->toContain('PROBE_ALLOWED_REACHED');

	// 7. Enabled plugin page is allowed through include/auth.php
	$enabled_html = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins/monitor/monitor.php',
		'script_name'     => '/plugins/monitor/monitor.php',
		'monitor_status'  => 1,
	]);
	expect($enabled_html['stdout'])->toBe('PROBE_ALLOWED_REACHED');

	// 8. Core plugins.php (internal realm 101) and settings.php (realm 15) stay accessible
	$core_plugins = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/plugins.php',
		'script_name'     => '/plugins.php',
		'monitor_status'  => 4,
	]);
	$core_settings = disabled_plugin_run_auth_probe([
		'root'            => $root,
		'helper'          => $helper,
		'script_filename' => $root . '/settings.php',
		'script_name'     => '/settings.php',
		'monitor_status'  => 4,
	]);
	expect($core_plugins['stdout'])->toBe('PROBE_ALLOWED_REACHED')
		->and($core_settings['stdout'])->toBe('PROBE_ALLOWED_REACHED');
});

test('a plugin whose directory is a symlink is recognised by the file that runs', function () : void {
	$root = sys_get_temp_dir() . '/cacti-linked-plugin-' . bin2hex(random_bytes(6));

	mkdir($root . '/cacti/plugins/inside', 0700, true);
	mkdir($root . '/elsewhere/monitor-1.0', 0700, true);
	mkdir($root . '/elsewhere/monitor-1.0-old', 0700, true);
	mkdir($root . '/cacti/install', 0700, true);
	symlink($root . '/elsewhere/monitor-1.0', $root . '/cacti/plugins/monitor');

	$scripts = [
		'/elsewhere/monitor-1.0/index.php'     => 'monitor',
		'/elsewhere/monitor-1.0-old/index.php' => '',
		'/cacti/plugins/monitor/index.php'     => 'monitor',
		'/cacti/plugins/inside/index.php'      => 'inside',
		'/cacti/plugins/index.php'             => '',
		'/cacti/install/index.php'             => '',
		'/cacti/index.php'                     => '',
	];

	try {
		foreach (array_keys($scripts) as $script) {
			touch($root . $script);
		}

		foreach ($scripts as $script => $plugin) {
			expect(api_plugin_get_script_plugin($root . $script, '/index.php', $root . '/cacti/plugins', '/'))->toBe($plugin, $script);
		}
	} finally {
		foreach (array_keys($scripts) as $script) {
			if (is_file($root . $script)) {
				unlink($root . $script);
			}
		}

		unlink($root . '/cacti/plugins/monitor');
		array_map('rmdir', [$root . '/cacti/plugins/inside', $root . '/cacti/plugins', $root . '/cacti/install', $root . '/cacti',
			$root . '/elsewhere/monitor-1.0', $root . '/elsewhere/monitor-1.0-old', $root . '/elsewhere', $root]);
	}
});
