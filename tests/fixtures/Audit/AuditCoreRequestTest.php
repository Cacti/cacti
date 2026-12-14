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
 * Behaviour that changed when the Audit plugin moved into core:
 * audit_capture_request() now runs for every request and CLI process, and
 * Cacti 1.3.0 keys user_log on an id, which authentication ingestion now
 * identifies each row by.
 */

uses()->beforeEach(function () {
	audit_test_reset_db_mocks();
});

beforeEach(function () {
	$this->server = $_SERVER;
});

afterEach(function () {
	$_SERVER = $this->server;
});

/**
 * @return list<string>
 */
function audit_core_test_called(string $fn): array {
	return array_column(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === $fn), 'sql');
}

test('a data collection process is never audited and costs no schema lookup', function (string $script) {
	audit_test_set_config_option('audit_enabled', 'on');

	if (!str_starts_with($script, '/')) {
		chdir(CACTI_PATH_BASE);
	}

	unset($_SERVER['REQUEST_METHOD']);
	$_SERVER['SCRIPT_NAME'] = $script;
	$_SERVER['argv']        = [$script, '--poller=1'];

	audit_capture_request();

	expect($GLOBALS['__test_db_calls'])->toBe([]);
})->with([
	'poller'          => [CACTI_PATH_BASE . '/poller.php'],
	'cmd.php'         => [CACTI_PATH_BASE . '/cmd.php'],
	'realtime'        => [CACTI_PATH_BASE . '/cmd_realtime.php'],
	'script server'   => [CACTI_PATH_BASE . '/script_server.php'],
	'input script'    => [CACTI_PATH_BASE . '/scripts/ss_fping.php'],
	'service check'   => [CACTI_PATH_BASE . '/service_check.php'],
	'MIB cache'       => [CACTI_PATH_BASE . '/snmpagent_mibcache.php'],
	'relative path'   => ['./poller.php'],
	'installer child' => [CACTI_PATH_BASE . '/install/background.php'],
]);

test('plugin pollers and background workers are not audited', function (string $relative) {
	$script = CACTI_PATH_BASE . '/' . $relative;
	$made   = !is_dir(dirname($script));

	if ($made) {
		mkdir(dirname($script), 0700, true);
	}

	touch($script);

	try {
		$_SERVER['argv'] = [$script];

		expect(audit_cli_request_excluded())->toBeTrue();
	} finally {
		unlink($script);

		if ($made) {
			rmdir(dirname($script));
		}
	}
})->with([
	'plugin poller'  => ['plugins/audittestplugin/poller_audittest.php'],
	'process worker' => ['plugins/audittestplugin/audittest_process.php'],
]);

test('administrative scripts are audited even when their name mentions the poller', function (string $script) {
	expect(audit_cli_request_excluded())->toBeFalse();

	$_SERVER['argv'] = [$script];

	expect(audit_cli_request_excluded())->toBeFalse();
})->with([
	'migrate_poller' => [CACTI_PATH_BASE . '/cli/migrate_poller.php'],
	'reindex'        => [CACTI_PATH_BASE . '/cli/poller_reindex_hosts.php'],
	'outside Cacti'  => ['/usr/local/bin/poller.php'],
]);

test('a web request never takes the CLI capture path even when argv is populated from the query string', function () {
	$_SERVER['argv'] = ['key=reset-token-value'];

	expect(audit_cli_arguments_capturable('apache2handler'))->toBeFalse()
		->and(audit_cli_arguments_capturable('fpm-fcgi'))->toBeFalse()
		->and(audit_cli_arguments_capturable('cli'))->toBeTrue();

	$_SERVER['argv'] = [];

	expect(audit_cli_arguments_capturable('cli'))->toBeFalse();
});

test('a CLI script is not audited while the Audit Log is disabled', function () {
	audit_test_set_config_option('audit_enabled', '');

	unset($_SERVER['REQUEST_METHOD']);
	$_SERVER['SCRIPT_NAME'] = '/var/www/html/cacti/cli/add_device.php';
	$_SERVER['argv']        = ['/var/www/html/cacti/cli/add_device.php', '--description=x'];

	audit_capture_request();

	expect($GLOBALS['__test_db_calls'])->toBe([]);
});

test('a CLI script is audited with its secrets redacted while the Audit Log is enabled', function () {
	audit_test_set_config_option('audit_enabled', 'on');

	unset($_SERVER['REQUEST_METHOD']);
	$_SERVER['SCRIPT_NAME'] = '/var/www/html/cacti/cli/add_device.php';
	$_SERVER['argv']        = ['/var/www/html/cacti/cli/add_device.php', '--community=secret'];

	$GLOBALS['__test_execution_user'] = 'cacti-runner';

	audit_capture_request();

	unset($GLOBALS['__test_execution_user']);

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'INSERT INTO audit_log')));

	expect($inserts)->toHaveCount(1)
		->and($inserts[0]['params'][0])->toBe('add_device.php')
		->and($inserts[0]['params'][2])->toBe('cli')
		->and($inserts[0]['params'][5])->toBe('cacti-runner')
		->and($inserts[0]['params'][7])->not->toContain('secret');
});

test('a CLI run whose event insert fails reads no insert id that an earlier event left', function () {
	audit_test_set_config_option('audit_enabled', 'on');
	audit_test_mock_db('db_execute_prepared', 'INSERT INTO audit_log', false);
	audit_test_mock_db('db_fetch_insert_id', '', 41);

	unset($_SERVER['REQUEST_METHOD']);
	$_SERVER['SCRIPT_NAME'] = '/var/www/html/cacti/cli/add_device.php';
	$_SERVER['argv']        = ['/var/www/html/cacti/cli/add_device.php', '--description=x'];

	audit_capture_request();

	expect(audit_core_test_called('db_fetch_insert_id'))->toBe([]);
});

test('a posted Syslog or authentication checkbox counts as enabling it, whatever its value', function (array $post) {
	$GLOBALS['__test_realms'][32] = true;

	$_SERVER['SCRIPT_NAME']    = '/cacti/settings.php';
	$_SERVER['REQUEST_METHOD'] = 'POST';

	audit_test_mock_db('db_fetch_assoc_prepared', 'information_schema.STATISTICS', []);

	// settings.php stores a posted checkbox as on, so a blank receiver or a missing index must still be refused
	expect(fn () => audit_enforce_syslog_settings_request(array_merge(['action' => 'save', 'tab' => 'audit'], $post), []))
		->toThrow(AuditTestRedirect::class, 'settings.php?tab=audit');
})->with([
	'syslog with an empty value'         => [['audit_syslog_enabled' => '', 'audit_syslog_receiver' => '']],
	'syslog with off'                    => [['audit_syslog_enabled' => 'off', 'audit_syslog_receiver' => '']],
	'authentication with an empty value' => [['audit_auth_log_enabled' => '']],
]);

test('a CLI event is finalized on the connection it was written to, not the one the script switched to', function () {
	$key      = ($GLOBALS['database_hostname'] ?? '') . ':' . ($GLOBALS['database_port'] ?? '') . ':' . ($GLOBALS['database_default'] ?? '');
	$saved    = $GLOBALS['database_sessions'] ?? null;
	$seen     = [];

	$GLOBALS['database_sessions'][$key] = 'main';

	audit_test_mock_db('db_execute_prepared', 'UPDATE audit_log', function () use (&$seen, $key) {
		$seen[] = $GLOBALS['database_sessions'][$key];

		return true;
	});

	try {
		audit_finalize_on_connection('local', 5, microtime(true));

		expect($seen)->not->toBe([])
			->and(array_unique($seen))->toBe(['local'])
			->and($GLOBALS['database_sessions'][$key])->toBe('main');
	} finally {
		$GLOBALS['database_sessions'] = $saved;
	}
});

test('a page that rendered and closed its database connection still finalizes its event', function () {
	$key   = ($GLOBALS['database_hostname'] ?? '') . ':' . ($GLOBALS['database_port'] ?? '') . ':' . ($GLOBALS['database_default'] ?? '');
	$saved = $GLOBALS['database_sessions'] ?? null;
	$seen  = [];

	// bottom_footer() calls db_close(), which empties the default session before shutdown
	$GLOBALS['database_sessions'][$key] = null;

	audit_test_mock_db('db_execute_prepared', 'UPDATE audit_log', function () use (&$seen, $key) {
		$seen[] = $GLOBALS['database_sessions'][$key];

		return true;
	});

	try {
		audit_finalize_on_connection('captured', 5, microtime(true));

		expect($seen)->not->toBe([])
			->and(array_unique($seen))->toBe(['captured'])
			->and($GLOBALS['database_sessions'][$key])->toBeNull();
	} finally {
		$GLOBALS['database_sessions'] = $saved;
	}
});

test('a save of the Audit settings tab routed through the query string still needs Audit Log Admin', function (array $post, array $query) {
	$GLOBALS['__test_realms'][32] = false;

	$_SERVER['SCRIPT_NAME']    = '/cacti/settings.php';
	$_SERVER['REQUEST_METHOD'] = 'POST';

	expect(fn () => audit_enforce_syslog_settings_request($post, $query))
		->toThrow(AuditTestRedirect::class, 'settings.php?tab=audit');

	$GLOBALS['__test_realms'][32] = true;

	audit_enforce_syslog_settings_request($post, $query);
})->with([
	'action and tab in the query' => [[], ['action' => 'save', 'tab' => 'audit']],
	'tab in the query'            => [['action' => 'save'], ['tab' => 'audit']],
	'fields in the query'         => [['action' => 'save', 'tab' => 'audit'], ['audit_enabled' => '']],
	// settings.php sanitizes the tab and takes element 0 of an array action
	'tab that sanitizes to audit' => [['action' => 'save', 'tab' => '(audit)'], []],
	'quoted tab'                  => [['action' => 'save', 'tab' => "'audit'"], []],
	'array action'                => [['action' => ['save'], 'tab' => 'audit'], []],
	'reordered array action'      => [['action' => [1 => 'ignored', 0 => 'save'], 'tab' => 'audit'], []],
]);

test('the user_log rows are identified by the id Cacti 1.3.0 keys them on', function (array $rows, bool $supported) {
	audit_test_mock_db('db_fetch_assoc_prepared', 'information_schema.STATISTICS', $rows);

	expect(audit_user_log_identity_supported())->toBe($supported);
})->with([
	'id primary key' => [[
		['COLUMN_NAME' => 'id'],
	], true],
	'earlier tuple key' => [[
		['COLUMN_NAME' => 'username'],
		['COLUMN_NAME' => 'user_id'],
		['COLUMN_NAME' => 'time'],
	], false],
	'query failed' => [[], false],
]);

test('authentication auditing reads user_log through the core Audit indexes', function () {
	audit_test_mock_db('db_index_exists', 'user_log|audit_time', true);

	expect(audit_user_log_indexes_available())->toBeFalse();

	audit_test_mock_db('db_index_exists', 'user_log|audit_result_time', true);

	expect(audit_user_log_indexes_available())->toBeTrue()
		->and(audit_user_log_indexes_available(1))->toBeFalse()
		->and(implode(',', audit_core_test_called('db_index_exists')))->not->toContain('plugin_audit');
});
