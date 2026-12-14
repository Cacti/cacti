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
 * Behavioral coverage for the audit_* Syslog delivery queue in
 * lib/audit.php/lib/audit_syslog.php: enqueueing a delivery row for a
 * finalized event, retry-identity/backoff calculation, failed-delivery
 * state transitions (retry, dead-letter, sent), atomic poller claims and
 * stale-claim recovery, manual dead-letter retry, and the poller's
 * stop-after-one-transient-failure batching guard.
 *
 * db_*, read_config_option(), and db_affected_rows() calls are resolved
 * through the fixture helpers declared in tests/fixtures/Audit/bootstrap.php instead
 * of redeclaring those globals, since bootstrap.php already provides
 * guarded stubs for them.
 */

$audit_queue_settings = [
	'audit_syslog_enabled'             => 'on',
	'audit_syslog_receiver'            => '127.0.0.1',
	'audit_syslog_port'                => '514',
	'audit_syslog_transport'           => 'udp',
	'audit_syslog_format'              => 'json',
	'audit_syslog_facility'            => 'local0',
	'audit_syslog_application'         => 'cacti-audit',
	'audit_syslog_node_id'             => 'queue-test-node',
	'audit_syslog_timeout'             => '5',
	'audit_syslog_udp_max_size'        => '8192',
	'audit_syslog_retry_base'          => '5',
	'audit_syslog_retry_max'           => '60',
	'audit_syslog_max_attempts'        => '5',
	'audit_syslog_batch_size'          => '10',
	'audit_syslog_pending_age_warning' => '900',
	'audit_syslog_dead_letter_warning' => '1',
	'audit_syslog_tls_ca_file'         => '',
	'audit_syslog_tls_client_cert'     => '',
	'audit_syslog_tls_client_key'      => '',
];

beforeEach(function () use ($audit_queue_settings) {
	audit_test_reset_db_mocks();

	foreach ($audit_queue_settings as $name => $value) {
		audit_test_set_config_option($name, $value);
	}

	audit_test_mock_db('db_table_exists', '', function ($table) {
		return in_array($table, ['audit_log', 'audit_syslog_delivery'], true);
	});

	audit_test_mock_db('db_fetch_row_prepared', '', function ($sql, $params) {
		return [
			'id'             => (int) $params[0],
			'event_uuid'     => '32e0a97d-d9e8-4abc-8f41-2bbbc50793ca',
			'request_status' => 'completed',
		];
	});
});

/**
 * Registers db_execute_prepared/db_execute fixtures that append every call
 * to $calls, mirroring the original script-level $audit_queue_calls log.
 *
 * @param array $calls Reference to the array calls should be appended to.
 *
 * @return void
 */
function audit_queue_test_track_calls(array &$calls): void {
	audit_test_mock_db('db_execute_prepared', '', function ($sql, $params) use (&$calls) {
		$calls[] = ['sql' => $sql, 'params' => $params];

		return true;
	});

	audit_test_mock_db('db_execute', '', function ($sql, $params) use (&$calls) {
		$calls[] = ['sql' => $sql, 'params' => []];

		return true;
	});
}

it('enqueues a Syslog delivery row with the event, uuid, node identity, and pending state', function () {
	$calls = [];
	audit_queue_test_track_calls($calls);

	audit_enqueue_syslog_event(42);

	expect($calls)->toHaveCount(2, 'Finalization must enqueue one Syslog delivery row and mark the event queued.');
	expect($calls[1]['sql'])->toContain("SET syslog_status = 'queued'");

	// A delivery queued before the destination changed is reused, not joined by a second one
	expect($calls[0]['sql'])->toContain("WHERE NOT EXISTS (\n\t\t\tSELECT 1\n\t\t\tFROM audit_syslog_delivery\n\t\t\tWHERE audit_id = ?\n\t\t)")
		->and(end($calls[0]['params']))->toBe(42);
	expect($calls[0]['sql'])->toContain('INSERT IGNORE INTO audit_syslog_delivery');
	expect($calls[0]['params'][0])->toBe(42, 'Queue insertion must retain the audit event ID.');
	expect($calls[0]['params'][1])->toBe('32e0a97d-d9e8-4abc-8f41-2bbbc50793ca', 'Queue insertion must retain the stable event UUID.');
	expect($calls[0]['params'][3])->toBe('queue-test-node', 'Queue insertion must snapshot the stable node identity.');
	expect($calls[0]['params'][5])->toBe('pending', 'A valid enabled destination must enqueue in pending state.');
});

it('reports failure and queues nothing when the event lookup fails, so ingestion retries', function ($lookup) {
	$calls = [];
	audit_queue_test_track_calls($calls);

	audit_test_mock_db('db_fetch_row_prepared', '', fn () => $lookup);

	expect(audit_enqueue_syslog_event(42))->toBeFalse()
		->and($calls)->toBe([]);
})->with([
	'query failure' => [false],
	'missing row'   => [[]],
]);

it('queues a completed event whose enqueue never happened on the next poller pass', function () {
	$calls = [];
	audit_queue_test_track_calls($calls);

	audit_test_mock_db('db_fetch_assoc_prepared', "WHERE syslog_status = 'pending'", fn () => [['id' => 7], ['id' => 9]]);

	expect(audit_syslog_reconcile_pending(10))->toBe(2);

	$inserts = array_values(array_filter($calls, fn ($call) => str_contains($call['sql'], 'INSERT IGNORE INTO audit_syslog_delivery')));

	expect(array_column(array_column($inserts, 'params'), 0))->toBe([7, 9]);
});

it('stops reconciling at the first event that still cannot be queued', function () {
	audit_test_mock_db('db_fetch_assoc_prepared', "WHERE syslog_status = 'pending'", fn () => [['id' => 7], ['id' => 9]]);
	audit_test_mock_db('db_execute_prepared', '', fn () => false);

	expect(audit_syslog_reconcile_pending(10))->toBe(0);
});

it('writes a new event with Syslog intent only while Remote Syslog is enabled', function () {
	expect(audit_syslog_intent_status())->toBe('pending');

	audit_test_set_config_option('audit_syslog_enabled', '');

	expect(audit_syslog_intent_status())->toBe('disabled');
});

it('captures the retry node/poller identity and computes bounded exponential retry delay', function () {
	$config         = audit_syslog_config();
	$retry_identity = audit_syslog_delivery_config($config, [
		'delivery_node_id'   => 'original-node',
		'delivery_poller_id' => '3',
	]);

	expect($retry_identity['node_id'] === 'original-node' && $retry_identity['poller_id'] === '3')
		->toBeTrue('Retries must use the node and poller identity captured when the event was queued.');

	expect(audit_syslog_retry_delay(1, $config))->toBe(5, 'The first retry must use the base delay.');
	expect(audit_syslog_retry_delay(2, $config))->toBe(10, 'Retry delay must increase exponentially.');
	expect(audit_syslog_retry_delay(10, $config))->toBe(60, 'Retry delay must be capped by the configured maximum.');
});

it('transitions failed deliveries between retry, dead-letter, and sent states', function () {
	$config  = audit_syslog_config();
	$failure = [
		'status'     => 'failed',
		'permanent'  => false,
		'error_code' => 'connection_failed',
		'error'      => "receiver unavailable\nwith control text",
	];

	$calls    = [];
	$delivery = ['delivery_id' => 9, 'attempts' => 0, 'claim_token' => str_repeat('a', 32)];
	audit_queue_test_track_calls($calls);
	audit_syslog_update_delivery($delivery, $failure, $config);
	expect($calls[0]['params'][0])->toBe('retry', 'A transient failure before maximum attempts must enter retry state.');

	// A sender that outlived its lease must not overwrite a later claim
	expect($calls[0]['sql'])->toContain('AND claim_token = ?')
		->and(end($calls[0]['params']))->toBe(str_repeat('a', 32));
	expect($calls[0]['params'][2])->toBe(1, 'A failed delivery must increment attempts.');
	expect($calls[0]['params'][3] === 5 && $calls[0]['params'][4] === 5)->toBeTrue('A transient failure must schedule the bounded exponential delay.');
	expect($calls[0]['params'][5])->not->toContain("\n");

	$calls                = [];
	$delivery['attempts'] = 4;
	audit_queue_test_track_calls($calls);
	audit_syslog_update_delivery($delivery, $failure, $config);
	expect($calls[0]['params'][0])->toBe('dead_letter', 'The configured final failed attempt must enter dead-letter state.');

	$calls                   = [];
	$permanent               = $failure;
	$permanent['permanent']  = true;
	$permanent['error_code'] = 'udp_message_too_large';
	$delivery['attempts']    = 0;
	audit_queue_test_track_calls($calls);
	audit_syslog_update_delivery($delivery, $permanent, $config);
	expect($calls[0]['params'][0])->toBe('dead_letter', 'A permanent formatting failure must enter dead-letter immediately.');

	$calls   = [];
	$success = ['status' => 'sent_unconfirmed', 'error_code' => '', 'error' => '', 'permanent' => false];
	audit_queue_test_track_calls($calls);
	audit_syslog_update_delivery($delivery, $success, $config);
	expect($calls[0]['sql'])->toContain("state = 'sent_unconfirmed'")
		->and($calls[0]['sql'])->toContain('AND claim_token = ?')
		->and(end($calls[0]['params']))->toBe(str_repeat('a', 32));
});

it('claims a due delivery atomically and refuses rows another poller claimed', function () {
	$calls = [];
	audit_queue_test_track_calls($calls);
	audit_test_set_affected_rows(1);

	$token = audit_syslog_claim_delivery(['delivery_id' => 12, 'attempts' => 2]);

	expect($token)->toMatch('/^[0-9a-f]{32}$/');
	expect($calls[0]['params'])->toBe([$token, 12, 2]);
	expect($calls[0]['sql'])->toContain('claim_token = ?');
	expect($calls[0]['sql'])->toContain("state = 'sending'");
	expect($calls[0]['sql'])->toContain("state IN ('pending', 'retry')");
	expect($calls[0]['sql'])->toContain('next_attempt <= UTC_TIMESTAMP(6)');

	// A poller that selected the row before another poller's failed attempt
	// counted must not claim it: its result would rewrite attempts from the
	// stale count, undoing the backoff and the attempt limit.
	expect($calls[0]['sql'])->toContain('AND attempts = ?');

	audit_test_set_affected_rows(0);

	expect(audit_syslog_claim_delivery(['delivery_id' => 12, 'attempts' => 1]))->toBeNull();
});

it('does not take a claim whose UPDATE failed, whatever the affected-row count says', function () {
	// Error logging can run queries of its own and leave a count of 1 behind
	audit_test_mock_db('db_execute_prepared', 'UPDATE audit_syslog_delivery', false);
	audit_test_set_affected_rows(1);

	expect(audit_syslog_claim_delivery(['delivery_id' => 12, 'attempts' => 2]))->toBeNull();
});

it('does not move the authentication auditing state when its UPDATE failed', function () {
	audit_test_mock_db('db_execute_prepared', 'UPDATE settings', false);
	audit_test_set_affected_rows(1);

	expect(audit_swap_auth_log_state('off', 'on'))->toBeFalse();
});

it('reclaims claims left stale by a stopped poller', function () {
	$calls = [];
	audit_queue_test_track_calls($calls);

	audit_syslog_reclaim_stale_deliveries(5);

	expect($calls[0]['sql'])->toContain("THEN 'dead_letter' ELSE 'retry'");
	expect($calls[0]['sql'])->toContain("WHERE state = 'sending'");
	expect($calls[0]['sql'])->toContain('INTERVAL 10 MINUTE');
	expect($calls[0]['sql'])->toContain('next_attempt = UTC_TIMESTAMP(6)');
	expect($calls[0]['params'])->toBe([5]);
});

it('skips a delivery when another poller wins the atomic claim', function () {
	$calls = [];
	audit_queue_test_track_calls($calls);
	audit_test_mock_db('db_fetch_assoc_prepared', 'FROM audit_syslog_delivery AS d', [[
		'delivery_id'       => 12,
		'attempts'          => 0,
		'delivery_event_uuid' => '32e0a97d-d9e8-4abc-8f41-2bbbc50793ca',
		'delivery_node_id'  => 'queue-test-node',
		'delivery_poller_id' => '',
		'request_status'    => 'completed',
	]]);
	audit_test_set_affected_rows(0);

	audit_process_syslog_queue();

	$claim_calls = array_values(array_filter($calls, function ($call) {
		return str_contains($call['sql'], "SET state = 'sending'");
	}));

	expect($claim_calls)->toHaveCount(1);
	expect(array_slice($claim_calls[0]['params'], 1))->toBe([12, 0]);
	expect($calls)->toHaveCount(2, 'The poller must skip sending and updating when it loses the claim.');
});

it('manually retries de-duplicated positive dead-letter delivery IDs and reports the affected row count', function () {
	$calls = [];
	audit_queue_test_track_calls($calls);
	audit_test_set_affected_rows(2);

	$retried = audit_syslog_retry_dead_letters(['2', 2, 0, -1, '7']);

	expect($retried)->toBe(2, 'Manual retry must report the affected row count.');
	expect($calls[0]['params'])->toBe([2, 7], 'Manual retry must accept only unique positive selected delivery IDs.');
	expect($calls[0]['sql'])->toContain("WHERE state = 'dead_letter'");
});

it('retries no dead letter when a selection holds no valid id, and every one only when nothing was selected', function () {
	$calls = [];
	audit_queue_test_track_calls($calls);
	audit_test_set_affected_rows(3);

	expect(audit_syslog_retry_dead_letters([0, -1, 'x']))->toBe(0)
		->and($calls)->toBe([]);

	expect(audit_syslog_retry_dead_letters())->toBe(3)
		->and($calls[0]['sql'])->not->toContain('AND id IN');
});

it('fails a TCP write that would run past the batch deadline', function () {
	$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	try {
		$result = audit_syslog_write($pair[0], 'record', 'tcp', microtime(true) - 1);

		expect($result['status'])->toBe('failed')
			->and($result['error'])->toBe('Syslog write timed out.');

		expect(audit_syslog_write($pair[0], 'record', 'tcp', microtime(true) + 5)['status'])->toBe('sent_unconfirmed');
	} finally {
		fclose($pair[0]);
		fclose($pair[1]);
	}
});

it('stops poller batches after one transient receiver failure to bound outage latency', function () {
	$syslog_source = audit_test_read_source('lib/audit_syslog.php');

	expect($syslog_source)->toContain(
		"\$result['status'] !== 'sent_unconfirmed' && empty(\$result['permanent'])"
	);
});

it('stops sending once the batch has used its time budget, leaving the rest pending', function () {
	$source = file_get_contents(CACTI_PATH_BASE . '/lib/audit_syslog.php');
	$start  = strpos($source, 'function audit_process_syslog_queue(');
	$body   = substr($source, $start, strpos($source, "\n}\n", $start) - $start);

	expect($body)->toContain('$deadline = microtime(true) + (int) $config[\'timeout\'];')
		->and(strpos($body, 'if (microtime(true) >= $deadline) {'))->toBeLessThan(strpos($body, 'audit_syslog_claim_delivery($delivery)'));
});
