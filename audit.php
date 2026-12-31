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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require('./include/auth.php');

set_default_action();

switch(get_request_var('action')) {
	case 'export':
		audit_export_rows();

		break;
	case 'syslog_test':
		if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
			http_response_code(405);
			header('Allow: POST');
			exit;
		}

		if (!audit_user_is_admin() || !csrf_check(false)) {
			http_response_code(403);
			exit;
		}

		$result  = audit_syslog_test_delivery();
		$success = $result['status'] === 'sent_unconfirmed';
		audit_record_event('audit.syslog.test', [
			'event_category'    => 'audit',
			'severity'          => $success ? 'notice' : 'warning',
			'action'            => 'test',
			'target_type'       => 'syslog_receiver',
			'operation_outcome' => $success ? 'success' : 'failure',
			'outcome_reason'    => $success ? 'socket_write_completed' : ($result['error_code'] ?? 'delivery_failed'),
			'details'           => [
				'transport'  => audit_syslog_config()['transport'],
				'status'     => $result['status'],
				'error_code' => $result['error_code'] ?? ''
			]
		]);

		if ($success) {
			raise_message('audit_message', __('Syslog test record was written to the local socket. Receiver storage is unconfirmed.'), MESSAGE_LEVEL_INFO);
		} else {
			raise_message('audit_message', __('Syslog test failed: %s', $result['error'] ?? 'Unknown error'), MESSAGE_LEVEL_ERROR);
		}

		top_header();
		audit_log();
		bottom_footer();

		break;
	case 'syslog_retry':
		if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
			http_response_code(405);
			header('Allow: POST');
			exit;
		}

		if (!audit_user_is_admin() || !csrf_check(false)) {
			http_response_code(403);
			exit;
		}

		// The page retries every dead-letter delivery
		$retried = audit_syslog_retry_dead_letters();
		audit_record_event('audit.syslog.dead_letter.retried', [
			'event_category'    => 'audit',
			'severity'          => 'notice',
			'action'            => 'retry',
			'target_type'       => 'syslog_delivery',
			'operation_outcome' => 'success',
			'details'           => ['row_count' => $retried]
		]);
		raise_message('audit_message', __('Reset %d dead-letter Syslog deliveries for retry.', $retried), MESSAGE_LEVEL_INFO);

		top_header();
		audit_log();
		bottom_footer();

		break;
	case 'purge':
		if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
			http_response_code(405);
			header('Allow: POST');
			exit;
		}

		if (!audit_user_is_admin() || !csrf_check(false)) {
			http_response_code(403);
			exit;
		}

		audit_purge();

		top_header();
		audit_log();
		bottom_footer();

		break;
	case 'getdata':
		$data = db_fetch_row_prepared('SELECT *
			FROM audit_log
			WHERE id = ?',
			[get_filter_request_var('id')]);

		if (!is_array($data) || cacti_sizeof($data) === 0) {
			http_response_code(404);
			print html_escape(__('Audit event not found.'));

			break;
		}

		audit_record_event('audit.event.viewed', [
			'event_category' => 'audit',
			'target_type'    => 'audit_event',
			'target_id'      => $data['event_uuid'] != '' ? $data['event_uuid'] : $data['id'],
			'details'        => ['record_id' => $data['id']]
		]);

		$output = audit_render_event_details($data);
		print $output;

		break;
	default:
		top_header();
		audit_log();
		bottom_footer();
}

/**
 * Renders the detailed view of a single audit_log event: its page,
 * user, IP, timestamp, action/event type/uuid, request/outcome status,
 * external-file and remote-Syslog delivery status, and (for non-CLI
 * events) the decoded request attributes and any associated object-
 * change record data. Invoked from this file's dispatcher when the
 * request's 'action' is 'getdata', called via AJAX to populate the
 * event-details dialog on the audit log list.
 *
 * @param array<string,mixed> $data The audit_log row to render.
 *
 * @return string The rendered HTML detail view.
 */
function audit_render_event_details(array $data): string {
	$width  = 'wide';
	$output = '<table style="width:100%" class="' . $width . '"><tr><td>';
	$output .= '<span><b>' . __('Page:') . '</b>  <i>' . html_escape($data['page']) . '</i></span>';
	$output .= '<br><span><b>' . __('User:') . '</b>  <i>' . html_escape(audit_event_username($data)) . '</i></span>';
	$output .= '<br><span><b>' . __('IP Address:') . '</b>  <i>' . html_escape($data['ip_address']) . '</i></span>';
	$output .= '<br><span><b>' . __('Date:') . '</b>  <i>' . html_escape($data['event_time']) . '</i></span>';
	$output .= '<br><span><b>' . __('Action:') . '</b>  <i>' . html_escape($data['action']) . '</i></span>';
	$output .= '<br><span><b>' . __('Event Type:') . '</b>  <i>' . html_escape($data['event_type']) . '</i></span>';
	$output .= '<br><span><b>' . __('Event ID:') . '</b>  <i>' . html_escape($data['event_uuid']) . '</i></span>';
	$output .= '<br><span><b>' . __('Request Status:') . '</b>  <i>' . html_escape($data['request_status']) . '</i></span>';
	$output .= '<br><span><b>' . __('Operation Outcome:') . '</b>  <i>' . html_escape($data['operation_outcome']) . '</i></span>';

	if ($data['outcome_reason'] != '') {
		$output .= '<br><span><b>' . __('Outcome Reason:') . '</b>  <i>' . html_escape($data['outcome_reason']) . '</i></span>';
	}
	$output .= '<br><span><b>' . __('External File Delivery:') . '</b>  <i>' . html_escape($data['external_status']) . '</i></span>';

	if ($data['external_error'] != '') {
		$output .= '<br><span><b>' . __('External File Error:') . '</b>  <i>' . html_escape($data['external_error']) . '</i></span>';
	}

	if (db_table_exists('audit_syslog_delivery')) {
		$syslog = db_fetch_row_prepared('SELECT state, attempts, last_attempt, sent_time, last_error
			FROM audit_syslog_delivery
			WHERE audit_id = ?
			ORDER BY id DESC
			LIMIT 1',
			[$data['id']]);

		if (cacti_sizeof($syslog) > 0) {
			$state      = (string) ($syslog['state'] ?? 'unknown');
			$attempts   = (int) ($syslog['attempts'] ?? 0);
			$sent_time  = (string) ($syslog['sent_time'] ?? '');
			$last_error = (string) ($syslog['last_error'] ?? '');

			$output .= '<br><span><b>' . __('Remote Syslog Delivery:') . '</b>  <i>' . html_escape($state) . '</i></span>';
			$output .= '<br><span><b>' . __('Syslog Attempts:') . '</b>  <i>' . $attempts . '</i></span>';

			if ($sent_time != '') {
				$output .= '<br><span><b>' . __('Syslog Socket Write:') . '</b>  <i>' . html_escape($sent_time) . '</i></span>';
			}

			if ($last_error != '') {
				$output .= '<br><span><b>' . __('Syslog Error:') . '</b>  <i>' . html_escape($last_error) . '</i></span>';
			}
		}
	}
	$output .= '<hr>';

	if (audit_event_is_cli($data)) {
		$output .= '<span><b>' . __('Script:') . '</b>  <i>' . html_escape($data['post']) . '</i></span>';

		return $output . '</td></tr></table>';
	}

	$attribs = audit_json_decode($data['post'], $json_error);
	$attribs = is_array($attribs) ? $attribs : [
		__('Stored Data') => __('The stored request data is not valid JSON: %s', $json_error)
	];
	ksort($attribs);

	$columns = cacti_sizeof($attribs) > 16 ? 2 : 1;
	$output .= '<table style="width:100%">';
	$output .= $columns == 2
		? '<tr class="tableHeader"><th style="width:25%">' . __('Attrib') . '</th><th style="width:25%">' . __('Value') . '</th><th style="width:25%">' . __('Attrib') . '</th><th style="width:25%">' . __('Value') . '</th></tr>'
		: '<tr class="tableHeader"><th style="width:50%">' . __('Attrib') . '</th><th style="width:50%">' . __('Value') . '</th></tr>';

	$i = 0;

	foreach ($attribs as $field => $content) {
		if ($i % $columns == 0) {
			$output .= '<tr>';
		}

		$output .= '<td style="font-weight:bold;white-space:nowrap;">' . html_escape($field) . '</td><td>' . audit_render_value($content) . '</td>';
		$i++;

		if ($i % $columns == 0) {
			$output .= '</tr>';
		}
	}

	if ($i % $columns > 0) {
		$output .= '<td></td><td></td></tr>';
	}

	$record_data = audit_json_decode($data['object_data'], $object_error);

	if (is_array($record_data) && !empty($record_data)) {
		$output .= '<tr><td colspan="' . ($columns * 2) . '"><hr></td></tr>';
		$output .= '<tr><td colspan="' . ($columns * 2) . '"><b>' . __('Record Data:') . '</b></td></tr>';

		foreach ($record_data as $record) {
			$output .= '<tr><td colspan="' . ($columns * 2) . '"><pre>' . html_escape(json_encode($record, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) . '</pre></td></tr>';
		}
	}

	// Authentication and other recorded events keep what they record here, not in the request
	$details = audit_json_decode((string) ($data['details'] ?? ''), $details_error);

	if (is_array($details) && !empty($details)) {
		$output .= '<tr><td colspan="' . ($columns * 2) . '"><hr></td></tr>';
		$output .= '<tr><td colspan="' . ($columns * 2) . '"><b>' . __('Event Details:') . '</b></td></tr>';
		$output .= '<tr><td colspan="' . ($columns * 2) . '">' . audit_render_value(audit_redact_sensitive_data($details)) . '</td></tr>';
	}

	return $output . '</table></td></tr></table>';
}

/**
 * The user an event belongs to, for the event-details view: the operating
 * system account of a CLI event, the Cacti user of a user event, or N/A.
 * get_username() of user id 0 would name the current session user.
 *
 * @param array<string,mixed> $data The audit_log row.
 *
 * @return string
 */
function audit_event_username(array $data): string {
	$name = audit_event_actor_name($data);

	return $name !== '' ? $name : __('N/A');
}

/**
 * Renders a single request-attribute value for the event-details view,
 * pretty-printing arrays/objects as JSON and normalizing booleans/null to
 * readable strings, always HTML-escaped. Called from
 * audit_render_event_details() for each decoded attribute.
 *
 * @param mixed $value The attribute value to render.
 *
 * @return string The rendered, HTML-escaped value.
 */
function audit_render_value(mixed $value): string {
	if (is_array($value) || is_object($value)) {
		return '<pre>' . html_escape(json_encode($value, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) . '</pre>';
	}

	if (is_bool($value)) {
		$value = $value ? 'true' : 'false';
	} elseif ($value === null) {
		$value = 'null';
	}

	return html_escape((string) $value);
}

/**
 * Deletes every audit_log row that has no pending/retry remote-Syslog
 * delivery and no dead_letter delivery, preserving rows whose delivery
 * hasn't yet completed (or that ended up dead-lettered, so an
 * administrator can still retry them) and, while Remote Syslog is on,
 * completed rows still waiting to be queued, so they aren't lost before
 * being shipped, and records an audit event summarizing the purge. Invoked
 * from this file's dispatcher when the request's 'action' is 'purge'
 * (admin-only, POST + CSRF-protected).
 *
 * @return void
 */
function audit_purge(): void {
	// An event still waiting to be queued for Syslog is kept as well, including
	// a request still running.  One left started for a day was cut short and is
	// never queued, so it does not hold the purge back.
	$awaiting_syslog = audit_syslog_enabled() ? 1 : 0;

	$protected = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM audit_log
		WHERE EXISTS (
			SELECT 1
			FROM audit_syslog_delivery
			WHERE audit_syslog_delivery.audit_id = audit_log.id
			AND audit_syslog_delivery.state IN ('pending', 'retry', 'sending', 'dead_letter')
		)
		OR (? = 1 AND syslog_status = 'pending' AND (request_status <> 'started' OR event_time > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 DAY)))",
		[$awaiting_syslog]);

	db_execute_prepared("DELETE FROM audit_log
		WHERE NOT EXISTS (
			SELECT 1
			FROM audit_syslog_delivery
			WHERE audit_syslog_delivery.audit_id = audit_log.id
			AND audit_syslog_delivery.state IN ('pending', 'retry', 'sending', 'dead_letter')
		)
		AND NOT (? = 1 AND syslog_status = 'pending' AND (request_status <> 'started' OR event_time > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 DAY)))",
		[$awaiting_syslog]);
	$purged = db_affected_rows();

	audit_record_event('audit.log.purged', [
		'event_category' => 'audit',
		'severity'       => 'warning',
		'action'         => 'purge',
		'target_type'    => 'audit_log',
		'details'        => [
			'purged_count'    => $purged,
			'protected_count' => (int) $protected
		]
	]);

	cacti_log('NOTE: Audit Log Purged by ' . get_username($_SESSION['sess_user_id']), false, 'WEBUI');

	raise_message('audit_message', __('Audit Log purge by %s removed %d events and protected %d events with unfinished Syslog delivery.',
		get_username($_SESSION['sess_user_id']), $purged, (int) $protected), MESSAGE_LEVEL_INFO);
}

/**
 * Streams the currently filtered audit_log rows as a downloadable CSV
 * file (one row per event, including decoded request attributes as a
 * JSON blob), and records an audit event noting the export. Invoked from
 * this file's dispatcher when the request's 'action' is 'export'.
 *
 * @return void Outputs a CSV file directly via HTTP headers.
 */
function audit_export_rows(): void {
	audit_process_request_vars();

	// form the 'where' clause for our main sql query
	$sql_clauses = [];
	$sql_params  = [];

	if (get_request_var('filter') != '') {
		$sql_clauses[] = '(page LIKE ? OR post LIKE ?)';
		$sql_params[]  = '%' . get_request_var('filter') . '%';
		$sql_params[]  = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('event_page') != '-1') {
		$sql_clauses[] = 'page = ?';
		$sql_params[]  = get_request_var('event_page');
	}

	if (get_request_var('user_id') != '-1') {
		$sql_clauses[] = 'user_id = ?';
		$sql_params[]  = get_request_var('user_id');
	}

	$sql_where = cacti_sizeof($sql_clauses) ? 'AND ' . implode(' AND ', $sql_clauses) : '';

	// The export's own event is recorded below, so the scan stops at the last row that existed before it
	$last_id = (int) db_fetch_cell('SELECT MAX(id) FROM audit_log');

	$row_count = (int) db_fetch_cell_prepared("SELECT COUNT(*)
		FROM audit_log
		WHERE id <= ?
		$sql_where",
		array_merge([$last_id], $sql_params));

	if ($row_count == 0) {
		audit_export_record($row_count, 0, true);

		return;
	}

	// A browser that cancels the download, or a request that runs out of
	// memory, ends the export here; its result is still recorded
	$export           = new stdClass();
	$export->written  = 0;
	$export->recorded = false;

	register_shutdown_function(static function () use ($export, $row_count): void {
		if (!$export->recorded) {
			audit_export_record($row_count, $export->written, false, 'export_interrupted');
		}
	});

	header('Content-Disposition: attachment; filename=audit_export.csv');
	header('Content-Type: text/csv; charset=UTF-8');
	header('X-Content-Type-Options: nosniff');

	// The page's output buffers would hold the whole file until shutdown, so the export streams past them
	while (ob_get_level() > 0) {
		ob_end_clean();
	}

	$output = fopen('php://output', 'w');

	if ($output === false) {
		$export->recorded = true;
		audit_export_record($row_count, 0, false);

		return;
	}

	fputcsv($output, ['event_uuid', 'correlation_id', 'event_type', 'event_category', 'severity', 'page', 'user_id', 'username', 'action', 'request_status', 'operation_outcome', 'outcome_reason', 'target_type', 'target_id', 'external_status', 'external_error', 'ip_address', 'user_agent', 'http_method', 'http_status', 'event_time', 'completed_time', 'duration_ms', 'integrity_hash', 'post', 'details'], ',', '"', '');

	// A row's request data and details can each reach 64 KiB, so a batch is
	// kept to 100 rows, which bounds the memory a batch takes as well
	$batch_size = 100;
	$after      = 0;
	$complete   = true;

	do {
		// The user name is joined, so no row needs a lookup of its own
		$events = db_fetch_assoc_prepared("SELECT audit_log.*, user_auth.username
			FROM audit_log
			LEFT JOIN user_auth
			ON user_auth.id = audit_log.user_id
			WHERE audit_log.id > ?
			AND audit_log.id <= ?
			$sql_where
			ORDER BY audit_log.id
			LIMIT $batch_size",
			array_merge([$after, $last_id], $sql_params));

		if (!is_array($events)) {
			$complete = false;

			break;
		}

		foreach ($events as $event) {
			audit_export_row($output, $event);

			$after = (int) $event['id'];
			$export->written++;
		}
	} while (cacti_sizeof($events) == $batch_size);

	// A file cut short says so in its last line, rather than passing for the whole export
	if (!$complete) {
		fputcsv($output, ['# EXPORT INCOMPLETE: ' . $export->written . ' of ' . $row_count . ' events were written.'], ',', '"', '');
	}

	fclose($output);

	$export->recorded = true;
	audit_export_record($row_count, $export->written, $complete);
}

/**
 * Records an export once it has finished, or once the request that ran it
 * ended, with how many events it wrote.
 *
 * @param int    $row_count The events the filter matched.
 * @param int    $written   The events written to the file.
 * @param bool   $complete  Whether every matched event was written.
 * @param string $reason    Why an incomplete export stopped.
 *
 * @return void
 */
function audit_export_record(int $row_count, int $written, bool $complete, string $reason = 'export_incomplete'): void {
	audit_record_event('audit.log.exported', [
		'event_category'    => 'audit',
		'action'            => 'export',
		'target_type'       => 'audit_log',
		'operation_outcome' => $complete ? 'success' : 'failure',
		'outcome_reason'    => $complete ? null : $reason,
		'details'           => [
			'row_count'     => $row_count,
			'written_count' => $written,
			'filter'        => get_request_var('filter'),
			'event_page'    => get_request_var('event_page'),
			'user_id'       => get_request_var('user_id')
		]
	]);
}

/**
 * Writes one audit_log row to the CSV export, with its request attributes
 * as a JSON blob and every cell neutralised against spreadsheet formulas.
 *
 * @param resource             $output The CSV stream.
 * @param array<string, mixed> $event  The audit_log row.
 *
 * @return void
 */
function audit_export_row($output, array $event): void {
	if (audit_event_is_cli($event)) {
		$poster = $event['post'];
	} else {
		$post   = audit_json_decode($event['post'], $json_error);
		$poster = is_array($post) ? json_encode($post, JSON_INVALID_UTF8_SUBSTITUTE) : $event['post'];
	}

	fputcsv($output, array_map('audit_csv_safe_cell', [
		$event['event_uuid'],
		$event['correlation_id'],
		$event['event_type'],
		$event['event_category'],
		$event['severity'],
		$event['page'],
		$event['user_id'],
		audit_event_actor_name($event),
		$event['action'],
		$event['request_status'],
		$event['operation_outcome'],
		$event['outcome_reason'],
		$event['target_type'],
		$event['target_id'],
		$event['external_status'],
		$event['external_error'],
		$event['ip_address'],
		$event['user_agent'],
		$event['http_method'],
		$event['http_status'],
		$event['event_time'],
		$event['completed_time'],
		$event['duration_ms'],
		$event['integrity_hash'],
		$poster,
		$event['details']
	]), ',', '"', '');
}

/**
 * Validates and persists (in session) the Audit Log list's filter request
 * variables (rows, page, filter text, sort, user id, event page). Called
 * from audit_log()/audit_export_rows() before querying audit_log.
 *
 * @return void
 */
function audit_process_request_vars(): void {
	// ================= input validation and session storage =================
	$filters = [
		'rows' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'page' => [
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
			],
		'filter' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_column' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'event_time',
			'options' => ['options' => 'sanitize_search_string']
			],
		'sort_direction' => [
			'filter'  => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => ['options' => 'sanitize_search_string']
			],
		'user_id' => [
			'filter'  => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
			],
		'event_page' => [
			'filter'  => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '-1',
			'options' => ['options' => 'sanitize_search_string']
			]
	];

	validate_store_request_vars($filters, 'sess_audit');
	// ================= input validation =================
}

/**
 * Renders the main Audit Log list page: the Syslog delivery health panel,
 * the search/filter toolbar (text filter, event page, user), and the
 * paginated, sortable table of audit_log events. Invoked from this
 * file's dispatcher for the default (no 'action') request, and after the
 * syslog test/retry/purge actions complete.
 *
 * @return void Outputs the list page HTML directly.
 *
 * @global array $item_rows Rows-per-page options offered by Cacti core,
 *                           used to populate the 'rows' select list.
 */
function audit_log(): void {
	global $item_rows;

	audit_process_request_vars();
	$has_filters = get_request_var('filter') != '' ||
		get_request_var('event_page')           != '-1' ||
		(get_request_var('user_id') != '-1');
	audit_record_event($has_filters ? 'audit.log.searched' : 'audit.log.viewed', [
		'event_category' => 'audit',
		'action'         => $has_filters ? 'search' : 'view',
		'target_type'    => 'audit_log',
		'details'        => [
			'filter'     => get_request_var('filter'),
			'event_page' => get_request_var('event_page'),
			'user_id'    => get_request_var('user_id')
		]
	]);

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	if (audit_user_is_admin()) {
		audit_render_syslog_health();
	}

	html_start_box(__('Audit Log'), '100%', false, 3, 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_audit' action='audit.php' data-details-title='<?php print html_escape_attr(__('Audit Event Details')); ?>'>
			<table class='filterTable' role='presentation'>
				<tr>
					<td>
						<label for='filter'><?php print __('Search'); ?></label>
					</td>
					<td>
						<input id='filter' type='text' size='25' value='<?php print html_escape_attr(get_request_var('filter')); ?>'>
					</td>
					<td>
						<label for='event_page'><?php print __('Page'); ?></label>
					</td>
					<td>
						<select id='event_page'>
							<option value='-1'<?php print (get_request_var('event_page') == '-1' ? ' selected>' : '>') . __('All'); ?></option>
							<?php
								$pages = array_rekey(db_fetch_assoc('SELECT DISTINCT page FROM audit_log ORDER BY page'), 'page', 'page');

	if (cacti_sizeof($pages)) {
		foreach ($pages as $page) {
			print "<option value='" . html_escape_attr($page) . "'";

			if (get_request_var('event_page') == $page) {
				print ' selected';
			} print '>' . html_escape($page) . "</option>\n";
		}
	}
	?>
						</select>
					</td>
					<td>
						<label for='user_id'><?php print __('User'); ?></label>
					</td>
					<td>
						<select id='user_id'>
							<option value='-1'<?php print (get_request_var('user_id') == '-1' ? ' selected>' : '>') . __('All'); ?></option>
							<option value='0'<?php print (get_request_var('user_id') == '0' ? ' selected>' : '>') . __('cli'); ?></option>
							<?php
	// The user names are joined, so no user needs a lookup of its own
	$users = array_rekey(db_fetch_assoc('SELECT DISTINCT audit_log.user_id, user_auth.username
		FROM audit_log
		LEFT JOIN user_auth
		ON user_auth.id = audit_log.user_id
		ORDER BY audit_log.user_id'), 'user_id', 'username');

	if (cacti_sizeof($users)) {
		foreach ($users as $user => $username) {
			if ($user == 0) {
				continue;
			}
			print "<option value='" . (int) $user . "'";

			if (get_request_var('user_id') == $user) {
				print ' selected';
			} print '>' . html_escape((string) $username) . "</option>\n";
		}
	}
	?>
						</select>
					</td>
					<td>
						<label for='rows'><?php print __('Events'); ?></label>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>' : '>') . __('Default'); ?></option>
							<?php
	if (cacti_sizeof($item_rows)) {
		foreach ($item_rows as $key => $value) {
			print "<option value='" . (int) $key . "'";

			if (get_request_var('rows') == $key) {
				print ' selected';
			} print '>' . html_escape($value) . "</option>\n";
		}
	}
	?>
						</select>
					</td>
					<td>
						<span>
							<button type='submit' id='refresh' class='ui-button ui-corner-all ui-widget ui-state-active' title='<?php print html_escape_attr(__('Set/Refresh Filters')); ?>'><?php print __esc('Go'); ?></button>
							<button type='button' id='clear' class='ui-button ui-corner-all ui-widget' title='<?php print html_escape_attr(__('Clear Filters')); ?>'><?php print __esc('Clear'); ?></button>
							<button type='button' id='export' class='ui-button ui-corner-all ui-widget' title='<?php print html_escape_attr(__('Export Log Events')); ?>'><?php print __esc('Export'); ?></button>
							<?php if (audit_user_is_admin()) {?>
							<button type='button' id='purge' class='ui-button ui-corner-all ui-widget' data-confirm='<?php print html_escape_attr(__('Permanently purge all audit log events?')); ?>' title='<?php print html_escape_attr(__('Purge Log Events')); ?>'><?php print __esc('Purge'); ?></button>
							<?php }?>
						</span>
					</td>
					</tr>
				</table>
				<input type='hidden' id='page' value='<?php print (int) get_request_var('page'); ?>'>
			</form>
		</td>
	</tr>
	<?php

	html_end_box();

	// form the 'where' clause for our main sql query
	$sql_clauses = [];
	$sql_params  = [];

	if (get_request_var('filter') != '') {
		$sql_clauses[] = '(page LIKE ? OR post LIKE ?)';
		$sql_params[]  = '%' . get_request_var('filter') . '%';
		$sql_params[]  = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('event_page') != '-1') {
		$sql_clauses[] = 'page = ?';
		$sql_params[]  = get_request_var('event_page');
	}

	if (get_request_var('user_id') != '-1') {
		$sql_clauses[] = 'user_id = ?';
		$sql_params[]  = get_request_var('user_id');
	}

	$sql_where = cacti_sizeof($sql_clauses) ? 'WHERE ' . implode(' AND ', $sql_clauses) : '';

	$total_rows = db_fetch_cell_prepared("SELECT
		COUNT(*)
		FROM audit_log
		LEFT JOIN user_auth
		ON audit_log.user_id=user_auth.id
		$sql_where",
		$sql_params);

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;

	// Only what the list shows: the request data and details can be large, and the details view reads them
	$events = db_fetch_assoc_prepared("SELECT audit_log.id, audit_log.page, audit_log.user_id,
			audit_log.action, audit_log.request_status, audit_log.external_status,
			audit_log.user_agent, audit_log.ip_address, audit_log.event_time,
			audit_log.event_type, audit_log.target_type, user_auth.username
		FROM audit_log
		LEFT JOIN user_auth
		ON audit_log.user_id=user_auth.id
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$nav = html_nav_bar('audit.php?filter=' . rawurlencode(get_request_var('filter')), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 5, __('Audit Events'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	$display_text = [
		'page' => [
			'display' => __('Page Name'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The page where the event was generated.')
		],
		'username' => [
			'display' => __('User Name'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The user who generated the event.')
		],
			'action' => [
				'display' => __('Requested Action'),
				'align'   => 'left',
				'sort'    => 'ASC',
				'tip'     => __('The requested Cacti action. Hover over the action to see request data.')
			],
			'request_status' => [
				'display' => __('Request Status'),
				'align'   => 'left',
				'sort'    => 'ASC',
				'tip'     => __('Request processing state; completion does not guarantee that every operation succeeded.')
			],
			'external_status' => [
				'display' => __('External File Delivery'),
				'align'   => 'left',
				'sort'    => 'ASC',
				'tip'     => __('Delivery state for the optional external audit log file. Remote Syslog health is shown separately.')
		],
		'user_agent'  => [
			'display' => __('User Agent'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The browser type of the requester.')
		],
		'ip_address'  => [
			'display' => __('IP Address'),
			'align'   => 'right',
			'sort'    => 'ASC',
			'tip'     => __('The IP Address of the requester.')
		],
		'event_time'  => [
			'display' => __('Event Time'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The time the Event took place, in UTC.')
		]
	];

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'));

	$i = 0;

	if (cacti_sizeof($events)) {
		if (is_array($events)) {
			foreach ($events as $e) {
				if (audit_event_is_cli($e)) {
					form_alternate_row('line' . $e['id'], false);
					form_selectable_ecell($e['page'], $e['id']);
					form_selectable_ecell($e['user_agent'], $e['id']);
					form_selectable_cell('<span id="event' . (int) $e['id'] . '" class="linkEditMain" tabindex="0" role="button" aria-haspopup="dialog">' . html_escape(ucfirst($e['action'])) . '</span>', $e['id']);
					form_selectable_ecell($e['request_status'], $e['id']);
					form_selectable_ecell($e['external_status'], $e['id']);
					form_selectable_cell(__('N/A'), $e['id']);
					form_selectable_ecell($e['ip_address'], $e['id'], '', 'right');
					form_selectable_ecell($e['event_time'], $e['id'], '', 'right');
					form_end_row();
				} else {
					form_alternate_row('line' . $e['id'], false);
					form_selectable_cell(filter_value($e['page'], get_request_var('filter')), $e['id']);
					form_selectable_ecell(($e['username'] ?? '') !== '' ? $e['username'] : __('N/A'), $e['id']);
					form_selectable_cell('<span id="event' . (int) $e['id'] . '" class="linkEditMain" tabindex="0" role="button" aria-haspopup="dialog">' . html_escape(ucfirst($e['action'])) . '</span>', $e['id']);
					form_selectable_ecell($e['request_status'], $e['id']);
					form_selectable_ecell($e['external_status'], $e['id']);
					form_selectable_ecell($e['user_agent'], $e['id']);
					form_selectable_ecell($e['ip_address'], $e['id'], '', 'right');
					form_selectable_ecell($e['event_time'], $e['id'], '', 'right');
					form_end_row();
				}
			}
		}
	} else {
		print "<tr class='tableRow'><td colspan='8'><em>" . __('No Audit Log Events Found') . "</em></td></tr>\n";
	}

	html_end_box(false);

	if (cacti_sizeof($events)) {
		print $nav;
	}

	?>
	<?php print get_md5_include_js('include/js/audit.js'); ?>
	<?php
}

/**
 * Renders the "Remote Syslog Delivery" health summary box (pending/retry/
 * dead-letter/sent counts, oldest-pending age, last attempt/write times,
 * configuration errors) along with Test/Retry Dead-letter action buttons.
 * Called from audit_log() near the top of the Audit Log list page.
 *
 * @return void Outputs HTML directly.
 */
function audit_render_syslog_health(): void {
	$config    = audit_syslog_config();
	$health    = audit_syslog_health();
	$enabled   = audit_syslog_enabled();
	$unhealthy = $enabled && (
		!$config['valid'] ||
		$health['dead_letter'] >= $config['dead_letter_warning'] ||
		$health['oldest_pending_seconds'] >= $config['pending_age_warning']
	);

	html_start_box(__('Remote Syslog Delivery'), '100%', false, 3, 'center', '');

	print "<tr class='" . ($unhealthy ? 'error' : 'even') . "'>";
	print '<td><b>' . __('Status') . '</b></td>';
	print '<td>' . html_escape(!$enabled ? __('Disabled') : ($unhealthy ? __('Unhealthy') : __('Healthy'))) . '</td>';
	print '<td><b>' . __('Pending') . '</b></td><td>' . (int) $health['pending'] . '</td>';
	print '<td><b>' . __('Retry') . '</b></td><td>' . (int) $health['retry'] . '</td>';
	print '<td><b>' . __('Dead-letter') . '</b></td><td>' . (int) $health['dead_letter'] . '</td>';
	print '<td><b>' . __('Sent (Unconfirmed)') . '</b></td><td>' . (int) $health['sent_unconfirmed'] . '</td>';
	print '</tr>';

	print "<tr class='odd'>";
	print '<td><b>' . __('Oldest Pending') . '</b></td><td>' . (int) $health['oldest_pending_seconds'] . ' ' . html_escape(__('seconds')) . '</td>';
	print '<td><b>' . __('Last Attempt') . '</b></td><td>' . html_escape($health['last_attempt'] ?? __('Never')) . '</td>';
	print '<td><b>' . __('Last Socket Write') . '</b></td><td>' . html_escape($health['last_sent'] ?? __('Never')) . '</td>';
	print '<td colspan="4">';
	print "<button type='button' id='syslog_test' class='ui-button ui-corner-all ui-widget'>" . __esc('Test Syslog') . '</button> ';

	if ($health['dead_letter'] > 0) {
		print "<button type='button' id='syslog_retry' class='ui-button ui-corner-all ui-widget' data-confirm='" .
			html_escape_attr(__('Retry all dead-letter Syslog events?')) . "'>" . __esc('Retry Dead-letter') . '</button>';
	}
	print '</td></tr>';

	if ($enabled && !$config['valid']) {
		print "<tr class='error'><td colspan='10'><b>" . __esc('Configuration Error:') . '</b> ' .
			html_escape(implode(', ', $config['errors'])) . '</td></tr>';
	} elseif ($health['last_error'] !== null) {
		print "<tr class='error'><td colspan='10'><b>" . __esc('Last Error:') . '</b> ' .
			html_escape($health['last_error']) . '</td></tr>';
	}

	html_end_box();
}
