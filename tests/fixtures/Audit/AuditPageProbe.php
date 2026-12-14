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
 * Runs audit.php, unchanged, for one request against the Audit Log
 * stand-ins and prints what the page did as JSON for AuditPageTest.php.  The
 * page declares its functions and can exit, so each scenario has a process
 * of its own.
 *
 * Usage: php AuditPageProbe.php <scenario>
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/AuditPageStubs.php';

$scenario = $argv[1] ?? 'list';

audit_test_set_config_option('audit_enabled', 'on');
audit_test_set_config_option('num_rows_table', '30');
$_SESSION['sess_user_id']   = 1;
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['SCRIPT_NAME']     = '/cacti/audit.php';
$GLOBALS['__test_realms']   = [31 => true, 32 => true];
$GLOBALS['__test_request']  = [];

/**
 * An audit_log row as the page reads it.
 *
 * @param array<string,mixed> $overrides
 *
 * @return array<string,mixed>
 */
function audit_page_event(array $overrides = []): array {
	return array_merge([
		'id'                => 5,
		'page'              => 'host.php',
		'user_id'           => 3,
		'username'          => 'operator',
		'action'            => 'save',
		'request_status'    => 'completed',
		'ip_address'        => '192.0.2.10',
		'user_agent'        => 'Mozilla',
		'event_time'        => '2026-01-01 10:00:00.000000',
		'post'              => json_encode(['description' => '<b>edge</b>', 'nested' => ['a' => 1], 'enabled' => true, 'missing' => null]),
		'object_data'       => json_encode([['host_id' => 4, 'description' => 'edge']]),
		'details'           => json_encode(['username' => 'operator', 'password' => 'secret']),
		'external_status'   => 'failed',
		'external_error'    => 'disk full',
		'event_uuid'        => 'b4a3d9e1-1111-4abc-8def-000000000005',
		'correlation_id'    => 'c0ffee00-0000-4000-8000-000000000001',
		'event_type'        => 'cacti.host.save',
		'event_category'    => 'configuration',
		'severity'          => 'info',
		'actor_type'        => 'user',
		'target_type'       => 'host',
		'target_id'         => '4',
		'operation_outcome' => 'success',
		'outcome_reason'    => 'verified',
		'http_method'       => 'POST',
		'http_status'       => 200,
		'completed_time'    => '2026-01-01 10:00:01.000000',
		'duration_ms'       => 12,
		'integrity_hash'    => str_repeat('a', 64),
	], $overrides);
}

/**
 * A CLI run as the CLI capture records it.
 *
 * @return array<string,mixed>
 */
function audit_page_cli_event(): array {
	return audit_page_event([
		'id'          => 6,
		'page'        => 'add_device.php',
		'user_id'     => 0,
		'username'    => null,
		'action'      => 'cli',
		'user_agent'  => 'cacti',
		'post'        => 'add_device.php --description=x',
		'event_type'  => 'cacti.cli.executed',
		'target_type' => 'cli_command',
	]);
}

function audit_page_post(array $request): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$GLOBALS['__test_request'] = $request;
}

switch ($scenario) {
	case 'list':
		// Remote Syslog is on but has no receiver, so its health box reports the error
		audit_test_set_config_option('audit_syslog_enabled', 'on');
		audit_test_mock_db('db_fetch_row', 'FROM audit_syslog_delivery', ['pending' => 2, 'dead_letter' => 1, 'oldest_pending_seconds' => 9999]);
		audit_test_mock_db('db_fetch_assoc', 'DISTINCT page', [['page' => 'host.php'], ['page' => 'add_device.php']]);
		audit_test_mock_db('db_fetch_assoc', 'DISTINCT audit_log.user_id', [['user_id' => 0, 'username' => null], ['user_id' => 3, 'username' => 'operator']]);
		audit_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', 2);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.id', [audit_page_event(), audit_page_event(['id' => 7, 'username' => null]), audit_page_cli_event()]);

		break;
	case 'search':
		$GLOBALS['__test_request'] = ['filter' => 'host', 'event_page' => 'host.php', 'user_id' => '0', 'rows' => '10'];
		$GLOBALS['__test_realms']  = [31 => true, 32 => false];
		audit_test_mock_db('db_fetch_cell', 'last_error', 'refused');
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.id', []);

		break;
	case 'getdata':
		$GLOBALS['__test_request'] = ['action' => 'getdata', 'id' => '5'];
		$post                      = [];

		// More than 16 request attributes are laid out in two columns
		for ($i = 0; $i < 18; $i++) {
			$post['field' . $i] = 'value' . $i;
		}

		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_syslog_delivery', ['state' => 'retry', 'attempts' => 2, 'sent_time' => '2026-01-01 10:00:02', 'last_error' => 'refused']);
		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_log', audit_page_event(['post' => json_encode($post)]));

		break;
	case 'getdata_cli':
		$GLOBALS['__test_request'] = ['action' => 'getdata', 'id' => '6'];
		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_log', audit_page_cli_event());

		break;
	case 'getdata_invalid':
		$GLOBALS['__test_request'] = ['action' => 'getdata', 'id' => '5'];
		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_syslog_delivery', []);
		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_log', audit_page_event(['post' => '{not json', 'object_data' => '', 'details' => '', 'outcome_reason' => '', 'external_error' => '']));

		break;
	case 'getdata_missing':
		$GLOBALS['__test_request'] = ['action' => 'getdata', 'id' => '99'];
		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_log', []);

		break;
	case 'purge':
		audit_page_post(['action' => 'purge']);
		audit_test_set_affected_rows(3);
		audit_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', 1);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.id', []);

		break;
	case 'purge_get':
		$GLOBALS['__test_request'] = ['action' => 'purge'];

		break;
	case 'purge_denied':
		audit_page_post(['action' => 'purge']);
		$GLOBALS['__test_realms'][32] = false;

		break;
	case 'syslog_test':
		audit_page_post(['action' => 'syslog_test']);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.id', []);

		break;
	case 'syslog_test_get':
		$GLOBALS['__test_request'] = ['action' => 'syslog_test'];

		break;
	case 'syslog_test_denied':
		audit_page_post(['action' => 'syslog_test']);
		$GLOBALS['audit_page_csrf'] = false;

		break;
	case 'syslog_retry':
		audit_page_post(['action' => 'syslog_retry']);
		audit_test_set_affected_rows(4);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.id', []);

		break;
	case 'syslog_retry_get':
		$GLOBALS['__test_request'] = ['action' => 'syslog_retry'];

		break;
	case 'syslog_retry_denied':
		audit_page_post(['action' => 'syslog_retry']);
		$GLOBALS['__test_realms'][32] = false;

		break;
	case 'export':
		$GLOBALS['__test_request'] = ['action' => 'export', 'filter' => 'host', 'event_page' => 'host.php', 'user_id' => '3'];
		audit_test_mock_db('db_fetch_cell', 'MAX(id)', 6);
		audit_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', 2);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.*', [audit_page_event(['details' => '=cmd']), audit_page_cli_event()]);

		stream_wrapper_unregister('php');
		stream_wrapper_register('php', AuditPageOutputStream::class);

		break;
	case 'export_failed':
		$GLOBALS['__test_request'] = ['action' => 'export'];
		audit_test_mock_db('db_fetch_cell', 'MAX(id)', 6);
		audit_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', 2);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.*', false);

		stream_wrapper_unregister('php');
		stream_wrapper_register('php', AuditPageOutputStream::class);

		break;
	case 'export_cancelled':
		// The browser goes away after the first batch, which ends the request
		$GLOBALS['__test_request'] = ['action' => 'export'];
		audit_test_mock_db('db_fetch_cell', 'MAX(id)', 300);
		audit_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', 300);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.*', function () {
			static $batches = 0;

			if ($batches++ > 0) {
				exit;
			}

			return array_map(fn ($id) => audit_page_event(['id' => $id]), range(1, 100));
		});

		stream_wrapper_unregister('php');
		stream_wrapper_register('php', AuditPageOutputStream::class);

		break;
	case 'export_empty':
		$GLOBALS['__test_request'] = ['action' => 'export'];
		audit_test_mock_db('db_fetch_cell', 'MAX(id)', 0);
		audit_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', 0);

		break;
	case 'search_selected':
		// Remote Syslog is configured and its last delivery failed
		$GLOBALS['__test_request'] = ['event_page' => 'host.php', 'user_id' => '3'];
		audit_test_set_config_option('audit_syslog_enabled', 'on');
		audit_test_set_config_option('audit_syslog_receiver', '127.0.0.1');
		audit_test_mock_db('db_fetch_cell', 'last_error', 'refused');
		audit_test_mock_db('db_fetch_assoc', 'DISTINCT page', [['page' => 'host.php'], ['page' => 'tree.php']]);
		audit_test_mock_db('db_fetch_assoc', 'DISTINCT audit_log.user_id', [['user_id' => 3, 'username' => 'operator'], ['user_id' => 4, 'username' => null]]);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.id', []);

		break;
	case 'getdata_odd':
		$GLOBALS['__test_request'] = ['action' => 'getdata', 'id' => '5'];
		$post                      = ['enabled' => true, 'missing' => null];

		// An odd number of request attributes leaves the last row half full
		for ($i = 0; $i < 15; $i++) {
			$post['field' . $i] = 'value' . $i;
		}

		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_syslog_delivery', []);
		audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_log', audit_page_event(['post' => json_encode($post)]));

		break;
	case 'syslog_test_sent':
		// A receiver on this host takes the test record
		$receiver = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);

		audit_test_set_config_option('audit_syslog_receiver', '127.0.0.1');
		audit_test_set_config_option('audit_syslog_port', substr(strrchr(stream_socket_get_name($receiver, false), ':'), 1));
		audit_page_post(['action' => 'syslog_test']);
		audit_test_mock_db('db_fetch_assoc_prepared', 'SELECT audit_log.id', []);

		break;
	case 'export_unwritable':
		$GLOBALS['__test_request'] = ['action' => 'export'];
		audit_test_mock_db('db_fetch_cell', 'MAX(id)', 6);
		audit_test_mock_db('db_fetch_cell_prepared', 'COUNT(*)', 2);

		// php://output can not be opened
		stream_wrapper_unregister('php');
		stream_wrapper_register('php', AuditPageClosedStream::class);
		set_error_handler(fn () => true, E_WARNING);

		break;
	default:
		fwrite(STDERR, "Unknown scenario $scenario\n");
		exit(2);
}

// The page may exit, so what it did is reported on shutdown, after the page's own shutdown work
register_shutdown_function(static fn () => register_shutdown_function(static function (): void {
	$output = '';

	while (ob_get_level() > 0) {
		$output = ob_get_clean() . $output;
	}

	if (in_array('php', stream_get_wrappers(), true)) {
		@stream_wrapper_restore('php');
	}

	print json_encode([
		'status'   => http_response_code(),
		'output'   => $output,
		'export'   => $GLOBALS['audit_page_export'] ?? '',
		'events'   => array_values(array_map(fn ($call) => $call['params'][12] ?? null, array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'INSERT INTO audit_log')))),
		'outcomes' => array_values(array_map(fn ($call) => $call['params'][18] ?? null, array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'INSERT INTO audit_log')))),
		'reasons'  => array_values(array_map(fn ($call) => $call['params'][19] ?? null, array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'INSERT INTO audit_log')))),
		'details'  => array_values(array_map(fn ($call) => json_decode((string) ($call['params'][24] ?? ''), true), array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'INSERT INTO audit_log')))),
		'sql'      => array_values(array_map(fn ($call) => $call['fn'] . ' ' . preg_replace('/\s+/', ' ', $call['sql']), $GLOBALS['__test_db_calls'])),
	]);
}));

ob_start();
chdir(__DIR__ . '/page-root');

require CACTI_PATH_BASE . '/audit.php';
