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
 * Bounds, fallbacks and early returns of lib/audit.php that the scenario
 * tests do not reach.
 */

/**
 * A session store that keeps nothing on disk.
 */
final class AuditTestMemorySession implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface {
	/** @var array<string,string> */
	private array $data = [];

	public function open(string $path, string $name): bool {
		return true;
	}

	public function close(): bool {
		return true;
	}

	public function read(string $id): string {
		return $this->data[$id] ?? '';
	}

	public function write(string $id, string $data): bool {
		$this->data[$id] = $data;

		return true;
	}

	public function destroy(string $id): bool {
		unset($this->data[$id]);

		return true;
	}

	public function gc(int $max_lifetime): int|false {
		return 0;
	}

	public function create_sid(): string {
		return bin2hex(random_bytes(16));
	}

	public function validateId(string $id): bool {
		return isset($this->data[$id]);
	}

	public function updateTimestamp(string $id, string $data): bool {
		return true;
	}
}

/**
 * A writable log file in Cacti's log directory, removed after the test.
 *
 * @return string
 */
function audit_edge_test_log(): string {
	$path = CACTI_PATH_BASE . '/log/audit-edge-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.log';

	touch($path);
	$GLOBALS['__test_edge_files'][] = $path;

	return $path;
}

beforeEach(function () {
	audit_test_reset_db_mocks();

	$GLOBALS['__test_edge_files'] = [];
	$GLOBALS['__test_realms'][32] = true;
});

afterEach(function () {
	foreach ($GLOBALS['__test_edge_files'] as $path) {
		if (file_exists($path)) {
			chmod($path, 0600);
			unlink($path);
		}
	}

	unset($GLOBALS['__test_edge_files']);
});

it('remembers in the session that the Audit Log schema is ready', function () {
	$saved = $_SESSION ?? [];

	session_set_save_handler(new AuditTestMemorySession(), true);
	session_start(['use_cookies' => 0, 'cache_limiter' => '']);

	try {
		audit_test_mock_db('db_table_exists', 'audit_log', true);
		audit_test_mock_db('db_fetch_cell', 'syslog_status', 'syslog_status');
		unset($_SESSION['audit_event_schema_ready']);

		expect(audit_event_schema_ready())->toBeTrue()
			->and($_SESSION['audit_event_schema_ready'])->toBeTrue();
	} finally {
		session_destroy();

		$_SESSION = $saved;

		unset($GLOBALS['audit_event_schema_ready'], $GLOBALS['audit_log_table_available']);
	}
});

it('stops logging the fields of a structure after the first thousand', function () {
	$bounded = audit_bound_log_data(array_fill(0, 1005, 'x'));

	expect($bounded)->toHaveCount(1001)
		->and($bounded['audit_truncated'])->toBe('Additional fields were omitted.');
});

it('redacts the value that follows a secret option of a known CLI script', function () {
	expect(audit_redact_cli_arguments(['/var/www/cacti/cli/copy_user.php', '--template=admin', '-p', 'salt', '-t', 'totp']))
		->toBe(['/var/www/cacti/cli/copy_user.php', '--template=admin', '-p', '[REDACTED]', '-t', '[REDACTED]']);
});

it('stores an encoding error instead of data JSON can not hold', function () {
	expect(json_decode(audit_json_encode(['reading' => INF]), true))->toHaveKey('audit_encoding_error');
});

it('carries a fraction that rounds up into the next second', function () {
	expect(audit_utc_time(1.9999999))->toBe('1970-01-01 00:00:02.000000');
});

it('writes nested, empty and boolean values of a text record as text', function () {
	expect(audit_external_log_format(['details' => ['a' => 1], 'reason' => null, 'admin' => true, 'cli' => false], 'text'))
		->toBe("details=\"{\\\"a\\\":1}\" reason=\"\" admin=\"true\" cli=\"false\"\n");
});

it('refuses to append to a directory or a file it can not write', function () {
	$directory = CACTI_PATH_BASE . '/log/audit-edge-' . getmypid() . '.log';

	mkdir($directory);

	try {
		expect(audit_append_external_log($directory, "x\n"))
			->toBe(['status' => 'failed', 'error' => 'Destination is not a regular file or is a symbolic link.']);
	} finally {
		rmdir($directory);
	}

	$readonly = audit_edge_test_log();
	chmod($readonly, 0400);

	if (is_writable($readonly)) {
		$this->markTestSkipped('The file stays writable for this user.');
	}

	// file_put_contents() warns as it fails
	set_error_handler(fn () => true);

	try {
		$delivery = audit_append_external_log($readonly, "x\n");
	} finally {
		restore_error_handler();
	}

	expect($delivery)->toBe(['status' => 'failed', 'error' => 'Unable to append a complete record.']);
});

it('retries waiting external log events as text and stops at the first that still fails', function () {
	$path = audit_edge_test_log();

	audit_test_set_config_option('audit_log_external', 'on');
	audit_test_set_config_option('audit_log_external_path', $path);
	audit_test_set_config_option('audit_log_external_format', 'text');
	audit_test_mock_db('db_table_exists', 'audit_log', true);
	audit_test_mock_db('db_fetch_assoc', "external_status IN ('pending', 'failed')", [
		['id' => 1, 'page' => 'host.php', 'event_time' => '2026-01-01 00:00:00'],
		['id' => 2, 'page' => 'host.php', 'event_time' => '2026-01-01 00:00:01'],
		['id' => 3, 'page' => 'host.php', 'event_time' => '2026-01-01 00:00:02'],
	]);

	// The destination goes read-only after the first record
	audit_test_mock_db('db_execute_prepared', 'external_status', function ($sql, $params) use ($path) {
		$GLOBALS['__test_edge_statuses'][] = $params[0];
		chmod($path, 0400);

		return true;
	});

	$GLOBALS['__test_edge_statuses'] = [];

	set_error_handler(fn () => true);

	try {
		audit_retry_external_logs();
	} finally {
		restore_error_handler();
	}

	$statuses = $GLOBALS['__test_edge_statuses'];
	unset($GLOBALS['__test_edge_statuses']);

	expect(file_get_contents($path))->toContain('page="host.php"')
		->and($statuses[0])->toBe('delivered');

	if (!is_writable($path)) {
		expect($statuses)->toBe(['delivered', 'failed']);
	}
});

it('verifies nothing for a request it could not describe', function () {
	expect(audit_operation_verifier_for_request('user_admin.php', ['save_component_realm_perms' => '1', 'id' => 'x']))
		->toBe(['type' => 'invalid', 'outcome_reason' => 'realm_permissions_request_invalid'])
		->and(audit_verify_operation(null))->toBe(['outcome' => 'unknown', 'reason' => null])
		->and(audit_verify_operation(['type' => 'invalid']))->toBe(['outcome' => 'unknown', 'reason' => 'verification_request_invalid'])
		->and(audit_verify_operation(['type' => 'other']))->toBe(['outcome' => 'unknown', 'reason' => 'verification_type_unsupported']);

	audit_test_mock_db('db_fetch_cell_prepared', 'FROM user_auth WHERE id', false);

	expect(audit_verify_operation(['type' => 'user_realm_permissions', 'target_user_id' => 3, 'expected_realm_ids' => [1]]))
		->toBe(['outcome' => 'unknown', 'reason' => 'realm_permissions_verification_failed']);
});

it('records the verified outcome of a completed request and seals the event with its hash', function () {
	$GLOBALS['audit_event_schema_ready'] = true;

	audit_test_mock_db('db_fetch_cell_prepared', 'FROM user_auth WHERE id', 1);
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM user_auth_realm', [['realm_id' => 1], ['realm_id' => 7]]);
	audit_test_mock_db('db_fetch_row_prepared', 'SELECT * FROM audit_log WHERE id', ['id' => 11, 'page' => 'user_admin.php', 'event_time' => '2026-01-01 00:00:00']);

	error_clear_last();
	audit_finalize_request(11, null, ['type' => 'user_realm_permissions', 'target_user_id' => 3, 'expected_realm_ids' => [1, 7]]);

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'UPDATE audit_log')));

	expect($updates[0]['params'][1])->toBe('realm_permissions_verified')
		->and($updates[0]['params'][2])->toBe('success')
		->and($updates[1]['sql'])->toContain('SET integrity_hash = ?')
		->and($updates[1]['params'][1])->toBe(11);
});

it('records no logout confirmation while authentication auditing is off', function () {
	audit_test_set_config_option('audit_enabled', 'on');
	audit_test_set_config_option('audit_auth_log_enabled', '');

	audit_logout_post_session_destroy();

	expect($GLOBALS['__test_db_calls'])->toBe([]);
});

it('alerts about unavailable ingestion at most once an hour', function () {
	audit_test_set_config_option('audit_auth_ingestion_last_alert', (string) (time() - 60));

	audit_report_ingestion_unavailable('user_log_missing');

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'INSERT INTO audit_log')))->toBe([]);
});

it('skips a held task whose key names no task id', function () {
	$GLOBALS['audit_task_lock_rows'] = ['malformed' => 1];

	try {
		audit_task_release_all();

		expect($GLOBALS['__test_db_calls'])->toBe([]);
	} finally {
		unset($GLOBALS['audit_task_lock_rows']);
	}
});

it('leaves the plugin markers alone when they can not be read', function () {
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM audit_user_log_state AS legacy', false);

	audit_user_log_rekey_legacy_markers();

	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
});

it('reports no failed login volume while authentication auditing or its detection is off', function (string $auth, string $detection) {
	audit_test_set_config_option('audit_enabled', 'on');
	audit_test_set_config_option('audit_auth_log_enabled', $auth);
	audit_test_set_config_option('audit_brute_force_enabled', $detection);

	audit_detect_failed_login_volume();

	expect($GLOBALS['__test_db_calls'])->toBe([]);
})->with([
	'authentication auditing off' => ['', 'on'],
	'detection off'               => ['on', ''],
]);

it('records a denied Syslog configuration when a non-admin saves Syslog settings', function () {
	$GLOBALS['__test_realms'][32]        = false;
	$GLOBALS['audit_event_schema_ready'] = true;
	audit_test_set_config_option('audit_enabled', 'on');

	$server = $_SERVER;

	$_SERVER['SCRIPT_NAME']    = '/cacti/settings.php';
	$_SERVER['REQUEST_METHOD'] = 'POST';

	try {
		audit_enforce_syslog_settings_request(['action' => 'save', 'tab' => 'audit', 'audit_syslog_enabled' => 'on'], []);
	} catch (AuditTestRedirect $redirect) {
		// The refused save returns to the settings tab
	} finally {
		$_SERVER = $server;
	}

	$inserts = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'INSERT INTO audit_log')));

	expect($inserts)->not->toBe([])
		->and(implode(' ', array_map('strval', array_filter($inserts[0]['params'], 'is_scalar'))))->toContain('audit.syslog.configuration.denied');
});

it('purges the expired events once a day, a batch at a time, at the end of a poller cycle', function () {
	audit_test_set_config_option('audit_last_check', '2000-01-01');
	audit_test_set_config_option('audit_retention', '30');

	$batches = [10000, 7];

	audit_test_mock_db('db_execute_prepared', 'DELETE FROM audit_log', function () use (&$batches) {
		audit_test_set_affected_rows(array_shift($batches) ?? 0);

		return true;
	});

	audit_poller_bottom();

	$deletes = array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'DELETE FROM audit_log'));

	expect($deletes)->toHaveCount(2)
		->and(implode("\n", $GLOBALS['__test_logs']))->toContain('Purged 10007 Audit Log Records')
		->and($GLOBALS['__test_config_options']['audit_last_check'])->toBe(gmdate('Y-m-d'));

	// The next cycle of the same day purges nothing
	$GLOBALS['__test_db_calls'] = [];

	audit_poller_bottom();

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'DELETE FROM audit_log')))->toBe([]);
});

it('leaves a value that is not a structure as it is', function () {
	expect(audit_redact_sensitive_data('plain'))->toBe('plain');
});

it('records no delivery status without the audit_log table', function () {
	audit_test_mock_db('db_table_exists', 'audit_log', false);

	audit_set_external_status(4, 'delivered');

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'UPDATE')))->toBe([]);
});

it('can not verify a permissions save with a malformed realm or an unreadable realm list', function () {
	expect(audit_operation_verifier_for_request('user_admin.php', ['save_component_realm_perms' => '1', 'id' => '3', 'section0x' => 'on']))
		->toBe(['type' => 'invalid', 'outcome_reason' => 'realm_permissions_request_invalid']);

	audit_test_mock_db('db_fetch_cell_prepared', 'FROM user_auth WHERE id', 1);
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM user_auth_realm', [['realm_id' => 'x']]);

	expect(audit_verify_operation(['type' => 'user_realm_permissions', 'target_user_id' => 3, 'expected_realm_ids' => [1]]))
		->toBe(['outcome' => 'unknown', 'reason' => 'realm_permissions_verification_failed']);
});

it('reports no failed login volume without the user_log table', function () {
	foreach (['audit_enabled', 'audit_auth_log_enabled', 'audit_brute_force_enabled'] as $name) {
		audit_test_set_config_option($name, 'on');
	}

	audit_test_mock_db('db_table_exists', 'user_log', false);

	audit_detect_failed_login_volume();

	expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->toBe(['db_table_exists']);
});

it('leaves a settings request that saves nothing to settings.php', function () {
	$server = $_SERVER;

	$_SERVER['SCRIPT_NAME']    = '/cacti/settings.php';
	$_SERVER['REQUEST_METHOD'] = 'POST';

	try {
		audit_enforce_syslog_settings_request(['action' => 'save', 'tab' => 'general', 'audit_syslog_enabled' => 'on'], []);

		expect($GLOBALS['__test_db_calls'])->toBe([]);
	} finally {
		$_SERVER = $server;
	}
});

it('gives a log file root creates the owner and group of its directory, writable by that group when the directory is', function (int $mode, int $expected) {
	$directory = CACTI_PATH_BASE . '/log/audit-adopt-' . getmypid();

	mkdir($directory);
	chmod($directory, $mode);

	try {
		$path = $directory . '/audit.log';

		expect(audit_external_log_ready($path))->toBeTrue();

		touch($directory . '/root.log');
		audit_external_log_adopt_directory($directory . '/root.log', 0);

		clearstatcache();

		expect(fileperms($path) & 0777)->toBe($expected);

		foreach ([$path, $directory . '/root.log'] as $file) {
			expect(fileowner($file))->toBe(fileowner($directory))
				->and(filegroup($file))->toBe(filegroup($directory));
		}
	} finally {
		array_map('unlink', glob($directory . '/*.log'));
		rmdir($directory);
	}
})->with([
	'group may write the directory' => [0775, 0660],
	'only its owner may'            => [0755, 0600],
]);
