<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

uses()->beforeEach(function () {
	audit_test_reset_db_mocks();
});

/*
 * Behavioral coverage for the audit_* security helper functions in
 * lib/audit.php: admin/realm authorization, request operation
 * verification, sensitive-data redaction, bounded JSON encode/decode,
 * DST-safe retention cutoffs, request status classification, UUIDv4
 * generation, event type normalization, event integrity hashing, and
 * external log formatting/delivery.
 *
 * db_* and read_config_option() calls are resolved through the fixture
 * helpers declared in tests/fixtures/Audit/bootstrap.php (audit_test_mock_db(),
 * audit_test_set_config_option()) instead of redeclaring those globals,
 * since bootstrap.php already provides guarded stubs for them.
 */

beforeEach(function () {
	$GLOBALS['__test_realms'] = [32 => false];
});

it('does not treat plain audit users as audit administrators', function () {
	expect(audit_user_is_admin())->toBeFalse();
});

it('treats Audit Log Admin realm holders as audit administrators', function () {
	$GLOBALS['__test_realms'][32] = true;

	expect(audit_user_is_admin())->toBeTrue();
});

it('captures a normalized post-condition verifier for user realm permission saves', function () {
	$verifier = audit_operation_verifier_for_request('user_admin.php', [
		'action'                     => 'save',
		'id'                         => '4',
		'save_component_realm_perms' => '1',
		'section110'                 => 'on',
		'section106'                 => 'on',
	]);

	expect($verifier)->toBe([
		'type'               => 'user_realm_permissions',
		'target_user_id'     => 4,
		'expected_realm_ids' => [106, 110],
	]);
});

it('does not verify unrelated requests with a user realm verifier', function () {
	expect(audit_operation_verifier_for_request('host.php', ['id' => '4']))->toBeNull();
});

it('does not verify invalid realm permission requests as successful', function () {
	$invalid_verifier = audit_operation_verifier_for_request('user_admin.php', [
		'id'                         => 'invalid',
		'save_component_realm_perms' => '1',
	]);

	expect($invalid_verifier['type'])->toBe('invalid');
});

it('verifies stored realm permissions against the captured verifier', function () {
	$verifier = audit_operation_verifier_for_request('user_admin.php', [
		'action'                     => 'save',
		'id'                         => '4',
		'save_component_realm_perms' => '1',
		'section110'                 => 'on',
		'section106'                 => 'on',
	]);

	$existing_users = [4];
	$user_realms    = [4 => [110, 106]];
	$user_query_ok  = true;
	$realm_query_ok = true;

	audit_test_mock_db('db_fetch_cell_prepared', '', function ($sql, $params) use (&$existing_users, &$user_query_ok) {
		if (!$user_query_ok) {
			return false;
		}

		return in_array((int) ($params[0] ?? 0), $existing_users, true) ? 1 : 0;
	});

	audit_test_mock_db('db_fetch_assoc_prepared', '', function ($sql, $params) use (&$user_realms, &$realm_query_ok) {
		if (!$realm_query_ok) {
			return false;
		}

		$user_id   = (int) ($params[0] ?? 0);
		$realm_ids = $user_realms[$user_id] ?? [];

		return array_map(fn ($realm_id) => ['realm_id' => $realm_id], $realm_ids);
	});

	// Matching stored realm permissions must produce a verified success outcome.
	expect(audit_verify_operation($verifier))->toBe(['outcome' => 'success', 'reason' => 'realm_permissions_verified']);

	// Mismatched stored realm permissions must produce a failure outcome.
	$user_realms = [4 => [106]];
	expect(audit_verify_operation($verifier))->toBe(['outcome' => 'failure', 'reason' => 'realm_permissions_mismatch']);

	// A missing target user must produce a failure outcome.
	$existing_users = [];
	expect(audit_verify_operation($verifier))->toBe(['outcome' => 'failure', 'reason' => 'target_user_not_found']);

	// A failed target-user query must preserve an unknown outcome.
	$existing_users = [4];
	$user_query_ok  = false;
	expect(audit_verify_operation($verifier))->toBe(['outcome' => 'unknown', 'reason' => 'realm_permissions_verification_failed']);
	$user_query_ok = true;

	// A failed verification query must preserve an unknown outcome.
	$realm_query_ok = false;
	expect(audit_verify_operation($verifier))->toBe(['outcome' => 'unknown', 'reason' => 'realm_permissions_verification_failed']);
});

it('does not add false entries to object data for failed automation-device queries', function () {
	audit_test_mock_db('db_fetch_assoc_prepared', '', false);

	expect(json_decode(audit_process_page_data('automation_devices.php', '1', ['42']), true))->toBe([]);
});

/** An empty external log file with a .log name in the system temp directory. */
function audit_test_external_log(): string {
	$path = sys_get_temp_dir() . '/audit-test-' . bin2hex(random_bytes(6)) . '.log';
	touch($path);

	return $path;
}

// The external log receives text any client submits, so it must never be a file the web server runs or serves.
it('refuses external log paths the web server could execute or serve', function (string $path) {
	expect(audit_external_log_path_error($path))->not->toBe('')
		->and(audit_append_external_log($path, "<?php system(\$_GET[0]);?>\n")['status'])->toBe('failed');
})->with([
	'empty'                  => [''],
	'surrounding whitespace' => [' ' . sys_get_temp_dir() . '/audit.log '],
	'PHP extension'          => [sys_get_temp_dir() . '/audit.php'],
	'no extension'           => [sys_get_temp_dir() . '/audit'],
	'relative'               => ['log/audit.log'],
	'markup in the name'     => [sys_get_temp_dir() . '/<x>.log'],
	'control character'      => [sys_get_temp_dir() . "/a\n.log"],
	'missing directory'      => ['/nonexistent-audit-dir/audit.log'],
	'Cacti directory'        => [CACTI_PATH_BASE . '/audit.log'],
	'plugin directory'       => [CACTI_PATH_BASE . '/plugins/audit/audit.log'],
	'traversal out of log/'  => [CACTI_PATH_BASE . '/log/../plugins/audit.log'],
]);

// A symlinked directory must not carry a web-served path out of the Cacti directory check.
it('checks the external log directory both as written and as resolved', function () {
	$outside = sys_get_temp_dir() . '/audit-outside-' . bin2hex(random_bytes(6));
	$plugin  = CACTI_PATH_BASE . '/plugins/audit-symlink-' . bin2hex(random_bytes(6));
	$log_dir = CACTI_PATH_BASE . '/log';
	$linked  = !file_exists($log_dir);

	mkdir($outside);
	symlink($outside, $plugin);

	if ($linked) {
		symlink($outside, $log_dir);
	}

	try {
		expect(audit_external_log_path_error($plugin . '/audit.log'))->toBe('Destination inside the Cacti directory must be in its log directory.')
			->and(audit_external_log_path_error($outside . '/audit.log'))->toBe('')
			->and(audit_external_log_path_error($log_dir . '/audit.log'))->toBe('')
			->and(audit_lexical_path('C:\\cacti\\.\\log\\..\\log//'))->toBe('C:/cacti/log')
			// realpath() of a missing directory is cast to '', which must stay empty rather than become '/'.
			->and(audit_lexical_path(''))->toBe('');
	} finally {
		unlink($plugin);

		if ($linked) {
			unlink($log_dir);
		}

		rmdir($outside);
	}
});

it('accepts a .log file in the Cacti log directory or outside the Cacti directory', function () {
	$log_dir = CACTI_PATH_BASE . '/log';
	$created = !is_dir($log_dir) && mkdir($log_dir);

	try {
		expect(audit_external_log_path_error($log_dir . '/audit.log'))->toBe('')
			->and(audit_external_log_path_error(sys_get_temp_dir() . '/audit.LOG'))->toBe('');
	} finally {
		if ($created) {
			rmdir($log_dir);
		}
	}
});

it('redacts credential-like field names the keyword list used to miss', function (string $name) {
	expect(audit_redact_sensitive_data([$name => 'hunter2']))->toBe([$name => '[REDACTED]']);
})->with(['pwd', 'dbpw', 'db_pw', 'snmp_readstring', 'snmp_writestring', 'privkey', 'ssh_priv_key', 'SAMLResponse', 'SAMLRequest', 'key', 'psk', 'pin', 'otp', 'totp']);

it('keeps fields whose names only contain a short credential word', function (string $name) {
	expect(audit_redact_sensitive_data([$name => 'value']))->toBe([$name => 'value']);
})->with(['monkey', 'keyword', 'pinned', 'description']);

// An unauthenticated POST can carry many value_<id> fields; they must not each cost a query.
it('looks up every custom data input value in one bounded query', function () {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM data_input_fields', []);

	$post = [];

	foreach (range(20001, 21200) as $id) {
		$post['value_' . $id] = 'x';
	}

	$redacted = audit_redact_sensitive_data($post);
	$queries  = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'FROM data_input_fields')));

	expect($queries)->toHaveCount(1)
		->and($queries[0]['params'])->toHaveCount(1000)
		->and(array_unique(array_values($redacted)))->toBe(['[REDACTED]']);
});

// Nesting the fields in sibling arrays must not turn the one lookup back into one per array.
it('looks up custom data input values nested across sibling arrays in one query', function () {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM data_input_fields', []);

	$post = [];

	foreach (range(22001, 22300) as $id) {
		$post['g' . $id] = ['value_' . $id => 'x', 'deeper' => ['value_' . ($id + 1000) => 'y']];
	}

	$redacted = audit_redact_sensitive_data($post);
	$queries  = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'FROM data_input_fields')));

	expect($queries)->toHaveCount(1)
		->and($queries[0]['params'])->toHaveCount(600)
		->and($redacted['g22001'])->toBe(['value_22001' => '[REDACTED]', 'deeper' => ['value_23001' => '[REDACTED]']]);
});

it('redacts a custom data input value by the name of its data input field', function () {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM data_input_fields', [
		['id' => '9001', 'name' => 'MySQL Password', 'data_name' => 'mysql_pass'],
		['id' => '9002', 'name' => 'Hostname', 'data_name' => 'hostname'],
		['id' => '9003', 'name' => 'Secret Thing', 'data_name' => 'thing'],
	]);

	expect(audit_redact_sensitive_data([
		'value_9001' => 'hunter2',
		'value_9002' => 'db.example.com',
		'value_9003' => 's3cr3t',
		'value_9004' => 'unknown field',
	]))->toBe([
		'value_9001' => '[REDACTED]',
		'value_9002' => 'db.example.com',
		'value_9003' => '[REDACTED]',
		'value_9004' => '[REDACTED]',
	]);
});

// config_insert runs before Cacti's login and realm checks, so object details must not be resolved for users Cacti will deny.
it('allows object lookups only for a logged-in user holding the page realm', function () {
	global $user_auth_realm_filenames;

	$saved_realms  = $user_auth_realm_filenames ?? null;
	$saved_session = $_SESSION ?? [];

	try {
		$user_auth_realm_filenames = ['host.php' => 3];

		$_SESSION = [];
		expect(audit_request_page_allowed('host.php'))->toBeFalse();

		$_SESSION = ['sess_user_id' => 5];
		$GLOBALS['__test_realm_checks'] = [];
		expect(audit_request_page_allowed('host.php'))->toBeTrue()
			->and(audit_request_page_allowed('unmapped.php'))->toBeFalse()
			// The user id selects core's side-effect-free check instead of the session upkeep that can exit.
			->and($GLOBALS['__test_realm_checks'])->toBe([[3, 5]]);
	} finally {
		$user_auth_realm_filenames = $saved_realms;
		$_SESSION                  = $saved_session;
	}
});

it('decodes selected items only for a user allowed to use the page', function () {
	global $user_auth_realm_filenames;

	$saved_realms  = $user_auth_realm_filenames ?? null;
	$saved_session = $_SESSION ?? [];
	$post          = ['selected_items' => serialize(['4', '7']), 'drp_action' => '1'];

	try {
		$user_auth_realm_filenames = ['host.php' => 3];
		$_SESSION                  = ['sess_user_id' => 5];

		expect(audit_request_selected_items($post, 'host.php'))->toBe([['4', '7'], '1'])
			->and(audit_request_selected_items(['selected_items' => 'not serialized'], 'host.php'))->toBe([[], false])
			->and(audit_request_selected_items($post, 'unmapped.php'))->toBe([[], false])
			->and(audit_request_selected_items(['drp_action' => '1'], 'host.php'))->toBe([[], false]);

		$_SESSION = [];
		expect(audit_request_selected_items($post, 'host.php'))->toBe([[], false]);
	} finally {
		$user_auth_realm_filenames = $saved_realms;
		$_SESSION                  = $saved_session;
	}
});

it('lets an audit administrator save a valid external log path', function () {
	$GLOBALS['__test_realms'][32] = true;
	$_SERVER['SCRIPT_NAME']                             = '/settings.php';
	$_SERVER['REQUEST_METHOD']                          = 'POST';

	try {
		audit_enforce_syslog_settings_request([
			'action'                  => 'save',
			'tab'                     => 'audit',
			'audit_log_external_path' => sys_get_temp_dir() . '/audit.log',
		]);

		audit_enforce_syslog_settings_request([
			'action'        => 'save',
			'tab'           => 'audit',
			'audit_enabled' => 'on',
		]);

		expect(true)->toBeTrue();
	} finally {
		$_SERVER['SCRIPT_NAME']    = '/index.php';
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}
});

it('marks the request event failed instead of creating a refused external log file', function (string $path, bool $refused) {
	audit_test_reset_db_mocks();

	$_SERVER['SCRIPT_NAME'] = '/plugins.php';
	audit_test_set_request(['mode' => 'enable']);
	audit_test_set_config_option('audit_enabled', 'on');
	audit_test_set_config_option('audit_log_external', 'on');
	audit_test_set_config_option('audit_log_external_path', $path);
	// PDO reports the insert id as a string
	audit_test_mock_db('db_fetch_insert_id', '', '17');

	try {
		audit_capture_request();

		$failures = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'SET external_status')));

		expect(file_exists($path))->toBeFalse()
			->and($failures)->toHaveCount(1)
			->and($failures[0]['params'][3])->toBe(17)
			->and($failures[0]['params'][1])->toBe($refused
				? audit_external_log_path_error($path)
				: 'Destination is not a regular file or is a symbolic link.');
	} finally {
		audit_test_set_request([]);
		$_SERVER['SCRIPT_NAME'] = '/index.php';
	}
})->with([
	'web-executable file'           => [CACTI_PATH_BASE . '/plugins/audit/shell.php', true],
	'missing directory, valid name' => ['/nonexistent-audit-dir/audit.log', true],
	'unwritable directory'          => ['/proc/audit-test.log', false],
]);

it('redacts sensitive request data while preserving non-secret context', function () {
	$request = [
		'username' => 'operator',
		'password' => 'top-secret',
		'nested'   => [
			'api_token'    => 'nested-secret',
			'description'  => '<script>alert(1)</script>',
			'opaque_value' => 'Bearer abcdefghijklmnopqrstuvwxyz',
		],
	];

	$redacted = audit_redact_sensitive_data($request);

	expect($redacted['password'])->toBe('[REDACTED]');
	expect($redacted['nested']['api_token'])->toBe('[REDACTED]');
	expect($redacted['nested']['opaque_value'])->toBe('[REDACTED]');
	expect($redacted['nested']['description'])->toBe('<script>alert(1)</script>');
});

it('redacts secrets from CLI arguments, including inline and URI-embedded credentials', function () {
	$arguments = audit_redact_cli_arguments([
		'cli/example.php',
		'--password=secret-one',
		'--api-token',
		'secret-two',
		'https://user:secret-three@example.com/path',
		'--description=test',
		'--proxy=http://operator:secret-four@proxy.example:8080',
		'--snmp=SnmpCommunity:secret-five',
		'--snmp=SnmpAuthPassphrase:secret-six',
		'--snmp=Version:2',
		'--snmp',
		'Community:secret-seven',
	]);

	expect($arguments[1])->toBe('--password=[REDACTED]');
	expect($arguments[3])->toBe('[REDACTED]');
	expect($arguments[4])->toBe('https://user:[REDACTED]@example.com/path');
	expect($arguments[6])->toBe('--proxy=http://operator:[REDACTED]@proxy.example:8080');
	expect($arguments[7])->toBe('--snmp=SnmpCommunity:[REDACTED]');
	expect($arguments[8])->toBe('--snmp=SnmpAuthPassphrase:[REDACTED]');
	expect($arguments[9])->toBe('--snmp=Version:2');
	expect($arguments[11])->toBe('Community:[REDACTED]');
	expect(implode(' ', $arguments))->not->toContain('secret-');
});

it('redacts the secrets of copy_user.php, whose option names do not say they are secrets', function () {
	$arguments = audit_redact_cli_arguments([
		'/var/www/html/cacti/cli/copy_user.php',
		'template',
		'newuser',
		'-p=salt-secret',
		'-T=tfa-secret',
		'-f=Full Name',
	]);

	expect($arguments)->toBe([
		'/var/www/html/cacti/cli/copy_user.php',
		'template',
		'newuser',
		'-p=[REDACTED]',
		'-T=[REDACTED]',
		'-f=Full Name',
	])
		// Another script's -p is left alone
		->and(audit_redact_cli_arguments(['cli/add_device.php', '-p=public'])[1])->toBe('-p=public');
});

it('hashes a whole-second event time the same with or without a zero fraction', function () {
	$event = ['event_uuid' => 'u', 'user_id' => '1', 'action' => 'save', 'event_time' => '2026-01-01 10:00:00'];

	// A plugin TIMESTAMP reads back with a .000000 fraction once the column is datetime(6)
	expect(audit_event_integrity_hash(array_merge($event, ['event_time' => '2026-01-01 10:00:00.000000'])))->toBe(audit_event_integrity_hash($event))
		->and(audit_event_integrity_hash(array_merge($event, ['event_time' => '2026-01-01 10:00:00.500000'])))->not->toBe(audit_event_integrity_hash($event));
});

it('names the operating system account of a CLI event and the Cacti user of any other', function () {
	audit_test_mock_db('db_fetch_cell_prepared', 'FROM user_auth', 'operator');

	$cli = ['event_type' => 'cacti.cli.executed', 'target_type' => 'cli_command', 'action' => 'cli', 'user_id' => 0, 'user_agent' => 'cacti'];

	expect(audit_event_actor_name($cli))->toBe('cacti')
		// A browser can post action=cli and choose its User-Agent
		->and(audit_event_actor_name(['event_type' => 'cacti.host.cli', 'target_type' => 'host', 'action' => 'cli', 'user_id' => 3, 'username' => 'admin', 'user_agent' => 'root']))->toBe('admin')
		->and(audit_event_is_cli(['event_type' => 'cacti.host.cli', 'target_type' => 'host', 'action' => 'cli']))->toBeFalse()
		->and(audit_event_actor_name(['action' => 'login', 'user_id' => 0, 'user_agent' => 'Mozilla']))->toBe('')
		->and(audit_event_actor_name(['action' => 'save', 'user_id' => 3, 'username' => 'joined']))->toBe('joined')
		->and(audit_event_actor_name(['action' => 'save', 'user_id' => 3]))->toBe('operator');
});

it('neutralizes spreadsheet formulas in CSV cells', function () {
	expect(audit_csv_safe_cell('=1+1'))->toBe("'=1+1");
});

it('bounds deeply nested request structures when JSON encoding', function () {
	$deep   = [];
	$cursor = &$deep;

	for ($i = 0; $i < 15; $i++) {
		$cursor['nested'] = [];
		$cursor           = &$cursor['nested'];
	}
	unset($cursor);

	expect(audit_json_encode($deep))->toContain('MAXIMUM DEPTH REACHED');
});

it('returns a controlled null result and a useful error for malformed JSON', function () {
	$invalid_json = audit_json_decode('{invalid', $json_error);

	expect($invalid_json)->toBeNull();
	expect($json_error)->not->toBeNull();
	expect($json_error)->not->toBe('');
});

it('subtracts full UTC days consistently across a DST boundary for retention cutoffs', function () {
	$now    = new DateTimeImmutable('2026-03-09 12:00:00', new DateTimeZone('America/New_York'));
	$cutoff = audit_retention_cutoff(1, $now);

	expect($cutoff->format('Y-m-d H:i:s'))->toBe('2026-03-08 16:00:00');
});

it('classifies request outcomes as completed or failed', function () {
	expect(audit_request_status(null, 302))->toBe('completed');
	expect(audit_request_status(['type' => E_ERROR], 200))->toBe('failed');
});

it('generates RFC 4122 version 4 UUIDs for event identifiers', function () {
	$uuid = audit_uuid_v4();

	expect($uuid)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('normalizes request event types for downstream consumers', function () {
	expect(audit_event_type_for_request('user_admin.php', 'Save'))->toBe('cacti.user_admin.save');
	expect(audit_event_type_for_request('host.php', 'none'))->toBe('cacti.host.submitted');
});

it('changes the integrity hash when a protected event field changes', function () {
	$hash_event = [
		'event_uuid'        => audit_uuid_v4(),
		'correlation_id'    => audit_uuid_v4(),
		'event_type'        => 'cacti.test.completed',
		'user_id'           => 1,
		'action'            => 'test',
		'event_time'        => '2026-07-24 10:00:00',
		'operation_outcome' => 'success',
		'details'           => '{}',
	];

	$first_hash                      = audit_event_integrity_hash($hash_event);
	$hash_event['operation_outcome'] = 'failure';

	expect(audit_event_integrity_hash($hash_event))->not->toBe($first_hash);
});

it('formats external log records as newline-terminated JSON or text', function () {
	$external_record = [
		'event_time'  => '2026-07-24 10:00:00',
		'action'      => "Update\nDevice",
		'post'        => '{"id":42}',
		'object_data' => '[]',
	];

	$json_record = audit_external_log_format($external_record, 'json');

	expect(substr($json_record, -1))->toBe("\n");
	expect(json_decode(trim($json_record), true))->toBe([
		'event_time'  => '2026-07-24 10:00:00',
		'action'      => "Update\nDevice",
		'post'        => ['id' => 42],
		'object_data' => [],
	]);

	expect(audit_external_log_format($external_record, 'text'))->toBe(
		'event_time="2026-07-24 10:00:00" action="Update\nDevice" post="{\"id\":42}" object_data="[]"' . "\n"
	);

	expect(audit_external_log_format(['post' => 'not-json'], 'json'))->toBe('{"post":"not-json"}' . "\n");

	// Unknown external formats must safely fall back to JSON.
	expect(audit_external_log_format($external_record, 'unsupported'))->toBe($json_record);
});

it('delivers a complete external log write and reports delivery', function () {
	$temporary_log = audit_test_external_log();

	try {
		$delivery = audit_append_external_log($temporary_log, "test-record\n");

		expect($delivery['status'])->toBe('delivered');
		expect(file_get_contents($temporary_log))->toBe("test-record\n");
	} finally {
		unlink($temporary_log);
	}
});

it('marks a finished event failed rather than writing to a refused or linked external log, and creates a missing one', function () {
	audit_test_reset_db_mocks();
	audit_test_set_config_option('audit_log_external', 'on');
	audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_log', ['request_status' => 'completed', 'external_status' => 'pending']);

	$updates = [];
	audit_test_mock_db('db_execute_prepared', 'SET external_status', function ($sql, $params) use (&$updates) {
		$updates[] = $params[1];

		return true;
	});

	$refused = CACTI_PATH_BASE . '/plugins/audit/shell.php';
	audit_test_set_config_option('audit_log_external_path', $refused);
	audit_deliver_external_event(5);

	// A CLI or authentication event may be the first to reach a new destination
	$missing = sys_get_temp_dir() . '/audit-missing-' . bin2hex(random_bytes(6)) . '.log';
	audit_test_set_config_option('audit_log_external_path', $missing);
	audit_deliver_external_event(5);

	$linked = sys_get_temp_dir() . '/audit-linked-' . bin2hex(random_bytes(6)) . '.log';
	symlink($missing, $linked);
	audit_test_set_config_option('audit_log_external_path', $linked);
	audit_deliver_external_event(5);

	try {
		expect($updates)->toBe([
			audit_external_log_path_error($refused),
			'',
			'Destination is not a regular file or is a symbolic link.',
		])->and(file_exists($refused))->toBeFalse()
			->and(is_file($missing))->toBeTrue()
			// Its group may write it when the group may write the log directory
			->and(fileperms($missing) & 0777)->toBe((fileperms(dirname($missing)) & 0020) ? 0660 : 0600);
	} finally {
		unlink($linked);
		unlink($missing);
	}
});

it('does not retry external delivery to a refused path', function () {
	audit_test_reset_db_mocks();
	audit_test_set_config_option('audit_log_external', 'on');
	audit_test_set_config_option('audit_log_external_path', CACTI_PATH_BASE . '/plugins/audit/shell.php');

	audit_retry_external_logs();

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'FROM audit_log')))->toBe([]);
});

it('does not create external records or update delivery status for missing or empty audit events', function () {
	$temporary_log = audit_test_external_log();

	try {
		audit_test_set_config_option('audit_log_external', 'on');
		audit_test_set_config_option('audit_log_external_path', $temporary_log);
		audit_test_set_config_option('audit_log_external_format', 'json');

		$external_updates = [];
		audit_test_mock_db('db_execute_prepared', '', function ($sql, $params) use (&$external_updates) {
			$external_updates[] = ['sql' => $sql, 'params' => $params];

			return true;
		});

		audit_test_mock_db('db_fetch_row_prepared', '', false);
		file_put_contents($temporary_log, '');
		audit_deliver_external_event(999);
		expect(file_get_contents($temporary_log))->toBe('');
		expect($external_updates)->toBe([]);

		audit_test_mock_db('db_fetch_row_prepared', '', []);
		audit_deliver_external_event(999);
		expect(file_get_contents($temporary_log))->toBe('');
		expect($external_updates)->toBe([]);

		audit_test_mock_db('db_fetch_row_prepared', '', [
			'request_status'  => 'completed',
			'external_status' => 'delivered',
		]);
		audit_deliver_external_event(999);
		expect(file_get_contents($temporary_log))->toBe('', 'A delivered event must not be appended to the external file again.');
		expect($external_updates)->toBe([], 'A delivered event must not update delivery status again.');
	} finally {
		unlink($temporary_log);
	}
});

it('hashes the complete details, so a change past the logging bound is still detected', function () {
	$details = json_encode(array_fill(0, 9000, 'value'));
	$event   = ['event_uuid' => 'u', 'event_time' => '2026-01-01 10:00:00', 'details' => $details];
	$changed = array_merge($event, ['details' => substr($details, 0, -2) . 'X"]']);

	expect(strlen($details))->toBeGreaterThan(65536)
		->and(audit_event_integrity_hash($changed))->not->toBe(audit_event_integrity_hash($event))
		// The plugin's bounded form cannot tell them apart, and is kept only to verify its events
		->and(audit_event_integrity_hash($changed, true))->toBe(audit_event_integrity_hash($event, true));
});

it('writes a stored payload whole to the external log, without spending the logging bounds again', function () {
	$details = [];

	for ($i = 0; $i < 990; $i++) {
		$details['field' . $i] = $i;
	}

	// The event's own fields count against the same 1,000-field budget
	$record = json_decode(audit_external_log_format(audit_external_event_data(['event_uuid' => 'u', 'details' => json_encode($details)])), true);

	expect($record['details'])->toHaveCount(990)
		->and($record)->not->toHaveKey('audit_truncated');
});

it('looks up at most 100 items of a bulk action and counts the rest', function () {
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM host', fn ($sql, $params) => [['host_id' => $params[0], 'description' => 'device']]);

	$objects = json_decode(audit_process_page_data('host.php', '1', range(1, 105)), true);

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_fetch_assoc_prepared'))->toHaveCount(100)
		->and($objects[0])->toBe(['audit_omitted_items' => 5]);
});

it('redacts the confirm field Cacti posts with every password control', function (string $name) {
	expect(audit_redact_sensitive_data([$name => 'value', $name . '_confirm' => 'value']))
		->toBe([$name => '[REDACTED]', $name . '_confirm' => '[REDACTED]']);
})->with(['key', 'psk', 'pin', 'otp', 'totp', 'api_key']);

it('redacts a setting drawn as a password field whatever it is named', function () {
	$saved = $GLOBALS['settings'] ?? null;

	$GLOBALS['settings'] = ['mail' => ['mailer_login_word' => ['method' => 'textbox_password'], 'mailer_host' => ['method' => 'textbox']]];

	try {
		expect(audit_redact_sensitive_data(['mailer_login_word' => 'x', 'mailer_login_word_confirm' => 'x', 'mailer_host' => 'smtp']))
			->toBe(['mailer_login_word' => '[REDACTED]', 'mailer_login_word_confirm' => '[REDACTED]', 'mailer_host' => 'smtp']);
	} finally {
		$GLOBALS['settings'] = $saved;
	}
});

it('keeps only the field names of a request without a signed-in user, and bounds any body', function () {
	expect(json_decode(audit_request_body(['username' => 'mallory', 'note' => 'x'], 0), true))
		->toBe(['username' => '[NOT RECORDED]', 'note' => '[NOT RECORDED]'])
		->and(json_decode(audit_request_body(['note' => 'kept'], 3), true))->toBe(['note' => 'kept']);

	$large = json_decode(audit_request_body(['a' => str_repeat('x', 40000), 'b' => str_repeat('y', 40000)], 3), true);

	expect($large['audit_truncated'])->toBe('The request body was larger than 64 KiB.')
		->and($large['fields'])->toBe(['a', 'b']);

	// Long field names alone fill the limit, so only their number is kept
	$names = [];

	for ($i = 0; $i < 100; $i++) {
		$names[sprintf('%03d', $i) . str_repeat('n', 800)] = '';
	}

	$stored = audit_request_body($names, 0);

	expect(strlen($stored))->toBeLessThanOrEqual(65536)
		->and(json_decode($stored, true))->toBe(['audit_truncated' => 'The request body was larger than 64 KiB.', 'field_count' => 100]);
});

it('records the names of the objects a bulk action selected on each audited page', function (string $page, string $table, array $row) {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', " $table\n", [$row]);

	expect(json_decode(audit_process_page_data($page, '1', ['7']), true))->toBe([[$row]])
		->and(end($GLOBALS['__test_db_calls'])['params'])->toBe(['7']);
})->with([
	'device templates'   => ['host_templates.php', 'host_template', ['name' => 'Linux Host']],
	'template export'    => ['templates_export.php', 'graph_templates', ['name' => 'Traffic']],
	'graph templates'    => ['graph_templates.php', 'graph_templates', ['name' => 'Traffic']],
	'thresholds'         => ['thold.php', 'thold_data', ['id' => 7, 'THOLD_NAME' => 'CPU', 'Data_Source' => 'cpu']],
	'data sources'       => ['data_sources.php', 'data_template_data', ['Data_Source_Name' => 'cpu', 'active' => 'on']],
	'data templates'     => ['data_templates.php', 'data_template', ['name' => 'Interface']],
	'aggregate'          => ['aggregate_templates.php', 'aggregate_graph_templates', ['name' => 'Sum']],
	'threshold template' => ['thold_templates.php', 'thold_template', ['name' => 'High CPU']],
	'users'              => ['user_admin.php', 'user_auth', ['username' => 'operator']],
	'user groups'        => ['user_group_admin.php', 'user_auth_group', ['name' => 'Operators']],
]);

it('shows the SNMP and reachability state of a discovered device in words', function () {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM automation_devices', [
		['id' => 1, 'snmp' => 1, 'up' => 1],
		['id' => 2, 'snmp' => 0, 'up' => 0],
	]);

	expect(json_decode(audit_process_page_data('automation_devices.php', '1', ['1']), true))
		->toBe([[['id' => 1, 'snmp' => 'UP', 'up' => 'Yes'], ['id' => 2, 'snmp' => 'Down', 'up' => 'No']]]);
});

it('records no objects for a request without a page', function () {
	expect(audit_process_page_data('', '1', ['7']))->toBe('[]');
});

it('judges a custom data value a Data Template posts by data name by the field of that data name', function () {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', 'AND data_name IN', [
		['name' => 'Password', 'data_name' => 'arg1'],
		['name' => 'Hostname', 'data_name' => 'host'],
	]);

	$redacted = audit_redact_sensitive_data([
		'data_input_id'  => '3',
		'value_arg1'     => 'hunter2',
		'value_host'     => 'router1',
		'value_missing'  => 'kept out',
		't_value_arg1'   => 'on',
		'nested'         => ['value_arg1' => 'hunter2'],
	]);

	$lookups = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'AND data_name IN')));

	expect($redacted)->toBe([
		'data_input_id' => '3',
		'value_arg1'    => '[REDACTED]',
		'value_host'    => 'router1',
		'value_missing' => '[REDACTED]',
		't_value_arg1'  => 'on',
		'nested'        => ['value_arg1' => '[REDACTED]'],
	])
		// one lookup for the whole tree, in the posted data input method
		->and($lookups)->toHaveCount(1)
		->and($lookups[0]['params'])->toBe([3, 'arg1', 'host', 'missing']);
});

it('redacts every value posted by data name when no data input method names its fields', function () {
	audit_test_reset_db_mocks();

	expect(audit_redact_sensitive_data(['value_host' => 'router1']))->toBe(['value_host' => '[REDACTED]'])
		->and(audit_is_sensitive_key('value_host'))->toBe(1)
		->and(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'data_input_fields')))->toBe([]);
});

it('judges custom data New Graphs posts by the data input field its key ends with', function () {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', 'WHERE id IN', [
		['id' => 7, 'name' => 'Password', 'data_name' => 'arg1'],
		['id' => 8, 'name' => 'Hostname', 'data_name' => 'host'],
	]);

	expect(audit_redact_sensitive_data(['c_1_2_3_7' => 'hunter2', 'c_1_2_3_8' => 'router1', 'c_1_2_3_9' => 'unread']))
		->toBe(['c_1_2_3_7' => '[REDACTED]', 'c_1_2_3_8' => 'router1', 'c_1_2_3_9' => '[REDACTED]']);
});

it('redacts the secret custom data add_graphs.php takes in --input-fields', function () {
	audit_test_reset_db_mocks();
	audit_test_mock_db('db_fetch_assoc_prepared', 'WHERE data_name IN', [
		['name' => 'Password', 'data_name' => 'arg1'],
		['name' => 'Hostname', 'data_name' => 'host'],
	]);

	expect(audit_redact_cli_arguments(['/cacti/cli/add_graphs.php', '--graph-type=cg', '--input-fields=5:arg1=hunter2 host=router1 unknown=x']))
		->toBe(['/cacti/cli/add_graphs.php', '--graph-type=cg', '--input-fields=5:arg1=[REDACTED] host=router1 unknown=[REDACTED]'])
		->and(audit_redact_cli_arguments(['/cacti/cli/add_graphs.php', '--input-fields', 'arg1=hunter2']))
		->toBe(['/cacti/cli/add_graphs.php', '--input-fields', 'arg1=[REDACTED]'])
		// One lookup per option, whatever the number of fields
		->and(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'WHERE data_name IN')))->toHaveCount(2);

	audit_test_reset_db_mocks();

	expect(audit_data_names_sensitivity([]))->toBe([])
		->and($GLOBALS['__test_db_calls'])->toBe([]);
});
