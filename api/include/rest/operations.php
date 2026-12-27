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

/*
 * Long-running operations (AIP-151). A method that takes longer than a
 * request answers at once with an Operation; the work is queued and done
 * by the Cacti poller (poller_bottom), or straight away by a background
 * worker the request starts. Clients poll GET /v1/operations/{id}.
 */

/**
 * Operation states that are final.
 *
 * @return array<string>
 */
function rest_api_operation_final_states() : array {
	return ['succeeded', 'failed', 'cancelled'];
}

/**
 * Handlers of the operation verbs: the function that does the work and
 * whether it needs a poller cycle to have run first. A handler returns the
 * response, or null when what it waits for has not happened yet; the
 * operation then stays queued for the next run.
 *
 * @return array<string,RestApiOperationHandler>
 */
function rest_api_operation_handlers() : array {
	return [
		'device.reindex' => ['handler' => 'rest_api_op_device_reindex', 'after_poll' => false],
		'device.poll'    => ['handler' => 'rest_api_op_device_poll', 'after_poll' => true],
	];
}

/**
 * Queue an operation.
 *
 * @param int                 $user_id Owner.
 * @param int                 $key_id  Key that started it.
 * @param string              $verb    Verb, such as device.reindex.
 * @param string              $target  Resource name the operation acts on.
 * @param array<string,mixed> $params  Parameters for the handler.
 *
 * @return int Operation id.
 */
function rest_api_operation_create(int $user_id, int $key_id, string $verb, string $target, array $params = []) : int {
	db_execute_prepared("INSERT INTO rest_api_operations
		(user_id, key_id, verb, target, params, state, created)
		VALUES (?, ?, ?, ?, ?, 'queued', NOW())",
		[$user_id, $key_id, $verb, $target, json_encode($params)]);

	return rest_api_int(db_fetch_insert_id());
}

/**
 * Read an operation row.
 *
 * @param int $id Operation id.
 *
 * @return array<string,scalar|null>
 */
function rest_api_operation_row(int $id) : array {
	return rest_api_row(db_fetch_row_prepared('SELECT *
		FROM rest_api_operations
		WHERE id = ?',
		[$id]));
}

/**
 * The google.longrunning.Operation of a row. The metadata says what is
 * being done; a finished operation has either error or response.
 *
 * @param array<string,mixed> $row Row of rest_api_operations, or a formatted resource row.
 *
 * @return array<string,mixed>
 */
function rest_api_operation_document(array $row) : array {
	$state = rest_api_str($row['state'] ?? 'queued');
	$time  = function (mixed $value): ?string {
		if (!is_string($value) || $value === '' || str_starts_with($value, '0000')) {
			return null;
		}

		$ts = strtotime($value);

		return $ts === false ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
	};

	$doc = [
		'name'     => 'operations/' . rest_api_int($row['id'] ?? 0),
		'metadata' => [
			'@type'           => 'type.googleapis.com/cacti.restapi.v1.OperationMetadata',
			'verb'            => rest_api_str($row['verb'] ?? ''),
			'target'          => rest_api_str($row['target'] ?? ''),
			'state'           => $state,
			'progressPercent' => rest_api_int($row['progress'] ?? 0),
			'cancelRequested' => ($row['cancel_requested'] ?? '') === 'on' || ($row['cancel_requested'] ?? false) === true,
			'createTime'      => $time($row['created'] ?? null),
			'startTime'       => $time($row['started'] ?? null),
			'endTime'         => $time($row['ended'] ?? null),
		],
		'done' => in_array($state, rest_api_operation_final_states(), true),
	];

	if ($state === 'failed' || $state === 'cancelled') {
		$error = json_decode(rest_api_str($row['error'] ?? ''), true);

		$doc['error'] = is_array($error) ? $error : ['code' => 2, 'message' => 'The operation failed', 'status' => 'UNKNOWN'];
	} elseif ($state === 'succeeded') {
		$result = json_decode(rest_api_str($row['result'] ?? ''), true);

		$doc['response'] = is_array($result) ? $result : [];
	}

	return $doc;
}

/**
 * The caller operations are shown to: set once a request is authenticated,
 * null outside a request (the poller, the CLI).
 *
 * @param int|null    $user_id Caller to set; null to read.
 * @param string|null $scopes  Scopes of the caller's key.
 * @param bool        $reset   Forget the caller.
 *
 * @return array{user_id:int,scopes:string}|null
 */
function rest_api_operation_viewer(?int $user_id = null, ?string $scopes = null, bool $reset = false) : ?array {
	static $viewer = null;

	if ($reset) {
		$viewer = null;
	} elseif ($user_id !== null) {
		$viewer = ['user_id' => $user_id, 'scopes' => (string) $scopes];
	}

	return $viewer;
}

/**
 * The response of a finished operation as the viewer may read it now. The
 * stored response is the target as its owner saw it when the operation
 * finished; another key of that user, or the user once their access has
 * changed, must not read more through it than through the target itself.
 * So the target is read again with the viewer's scopes, permissions and
 * fields. When it cannot be read only its type and name are returned.
 *
 * @param array<mixed> $response Stored response.
 * @param string       $target   Resource name of the target, such as devices/12.
 *
 * @return array<string,mixed>
 */
function rest_api_operation_response(array $response, string $target) : array {
	$type    = isset($response['@type']) ? ['@type' => $response['@type']] : [];
	$minimal = $type + ['name' => $target];
	$viewer  = rest_api_operation_viewer();
	$slash   = strrpos($target, '/');

	if ($viewer === null || $slash === false) {
		return $minimal;
	}

	$res = rest_api_resource(substr($target, 0, $slash));

	if ($res === null || !rest_api_resource_allowed($res, $viewer['user_id'], $viewer['scopes'])) {
		return $minimal;
	}

	try {
		$data = rest_api_run_query($res, $viewer['user_id'], [], [['id', 'eq', [substr($target, $slash + 1)]]], true)['data'];
	} catch (Rest_Api_Error $e) {
		return $minimal;
	}

	return $type + (is_array($data) ? $data : []);
}

/**
 * An operation as the API returns it: rest_api_operation_document() with
 * the response read again for the caller (rest_api_operation_response()).
 *
 * @param array<string,mixed> $row Row of rest_api_operations, or a formatted resource row.
 *
 * @return array<string,mixed>
 */
function rest_api_operation_document_for_viewer(array $row) : array {
	$doc = rest_api_operation_document($row);

	if (isset($doc['response']) && is_array($doc['response'])) {
		$doc['response'] = rest_api_operation_response($doc['response'], rest_api_str($row['target'] ?? ''));
	}

	return $doc;
}

/**
 * The google.rpc.Status of a failed operation, in the form Operation.error
 * carries it (numeric code, as in google.longrunning).
 *
 * @param Rest_Api_Error $e Error.
 *
 * @return array<string,mixed>
 */
function rest_api_operation_error(Rest_Api_Error $e) : array {
	$codes = ['CANCELLED' => 1, 'UNKNOWN' => 2, 'INVALID_ARGUMENT' => 3, 'DEADLINE_EXCEEDED' => 4, 'NOT_FOUND' => 5, 'PERMISSION_DENIED' => 7, 'FAILED_PRECONDITION' => 9, 'ABORTED' => 10, 'UNIMPLEMENTED' => 12, 'INTERNAL' => 13, 'UNAVAILABLE' => 14];
	$body  = rest_api_error_body($e)['error'];

	return [
		'code'    => $codes[rest_api_str($body['status'])] ?? 2,
		'message' => $body['message'],
		'details' => $body['details'],
	];
}

/**
 * Finish an operation.
 *
 * @param int                      $id     Operation id.
 * @param string                   $state  succeeded, failed or cancelled.
 * @param array<string,mixed>|null $result Response for succeeded.
 * @param array<string,mixed>|null $error  Status for failed or cancelled.
 *
 * @return void
 */
function rest_api_operation_finish(int $id, string $state, ?array $result = null, ?array $error = null) : void {
	db_execute_prepared('UPDATE rest_api_operations
		SET state = ?, progress = IF(? = \'succeeded\', 100, progress), result = ?, error = ?, ended = NOW()
		WHERE id = ?',
		[$state, $state, $result === null ? null : json_encode($result), $error === null ? null : json_encode($error), $id]);
}

/**
 * Record progress of a running operation, and tell the handler whether the
 * client asked to cancel it.
 *
 * @param int $id      Operation id.
 * @param int $percent Progress, 0 to 100.
 *
 * @return bool True when cancellation was requested.
 */
function rest_api_operation_progress(int $id, int $percent) : bool {
	db_execute_prepared('UPDATE rest_api_operations
		SET progress = ?
		WHERE id = ?',
		[max(0, min(99, $percent)), $id]);

	return db_fetch_cell_prepared('SELECT cancel_requested
		FROM rest_api_operations
		WHERE id = ?',
		[$id]) === 'on';
}

/**
 * Cancel an operation (AIP-151 CancelOperation). A queued operation ends
 * at once; a running one is asked to stop at its next step; a finished
 * one is left as it is.
 *
 * @param int $id Operation id.
 *
 * @return void
 */
function rest_api_operation_cancel(int $id) : void {
	$error = json_encode(['code' => 1, 'message' => 'The operation was cancelled']);

	// one statement, so a worker putting a running operation back in the queue cannot slip in between; state is set last, as MySQL assigns left to right
	db_execute_prepared("UPDATE rest_api_operations
		SET cancel_requested = IF(state = 'running', 'on', cancel_requested),
			error = IF(state = 'queued', ?, error),
			ended = IF(state = 'queued', NOW(), ended),
			state = IF(state = 'queued', 'cancelled', state)
		WHERE id = ?
		AND state IN ('queued', 'running')",
		[$error, $id]);
}

/**
 * Run queued operations within a time budget. The poller runs those that
 * wait for it (after_poll true), a background worker the others.
 *
 * @param int                                        $budget     Seconds to spend.
 * @param bool                                       $after_poll A poller cycle has just finished.
 * @param array<string,RestApiOperationHandler>|null $handlers   Handlers by verb; null for rest_api_operation_handlers().
 *
 * @return int Operations finished.
 */
function rest_api_operations_run(int $budget = 60, bool $after_poll = false, ?array $handlers = null) : int {
	$start    = time();
	$finished = 0;
	$handlers = $handlers ?? rest_api_operation_handlers();

	// an operation left running by a worker that died is failed after an hour
	db_execute_prepared("UPDATE rest_api_operations
		SET state = 'failed', error = ?, ended = NOW()
		WHERE state = 'running'
		AND started < NOW() - INTERVAL 1 HOUR",
		[json_encode(['code' => 4, 'message' => 'The operation did not finish within an hour'])]);

	$waiting = array_keys(array_filter($handlers, function (array $handler): bool {
		return $handler['after_poll'];
	}));

	// one that waits for the poller, such as device.poll, gives up after an hour
	if (cacti_sizeof($waiting)) {
		db_execute_prepared("UPDATE rest_api_operations
			SET state = 'failed', error = ?, ended = NOW()
			WHERE state = 'queued'
			AND created < NOW() - INTERVAL 1 HOUR
			AND verb IN (" . implode(',', array_fill(0, count($waiting), '?')) . ')',
			array_merge([json_encode(['code' => 4, 'message' => 'No poller cycle completed the operation within an hour'])], $waiting));
	}

	$verbs = array_keys(array_filter($handlers, function (array $handler) use ($after_poll): bool {
		return $after_poll === $handler['after_poll'];
	}));

	if (!cacti_sizeof($verbs)) {
		return 0;
	}

	$skip = [0];

	while (time() - $start < $budget) {
		$row = rest_api_row(db_fetch_row_prepared("SELECT *
			FROM rest_api_operations
			WHERE state = 'queued'
			AND verb IN (" . implode(',', array_fill(0, count($verbs), '?')) . ')
			AND id NOT IN (' . implode(',', array_fill(0, count($skip), '?')) . ')
			ORDER BY id
			LIMIT 1',
			array_merge($verbs, $skip)));

		if ($row === []) {
			break;
		}

		$id = rest_api_int($row['id']);

		// claim it; another worker may have taken it first
		db_execute_prepared("UPDATE rest_api_operations
			SET state = 'running', started = NOW()
			WHERE id = ?
			AND state = 'queued'",
			[$id]);

		if (db_affected_rows() < 1) {
			continue;
		}

		// cancelled while it waited in the queue, by a request that found it running
		if (($row['cancel_requested'] ?? '') === 'on') {
			rest_api_operation_finish($id, 'cancelled', null, ['code' => 1, 'message' => 'The operation was cancelled']);

			$finished++;

			continue;
		}

		$params = json_decode(rest_api_str($row['params'] ?? ''), true);
		$params = is_array($params) ? $params : [];

		try {
			$result = call_user_func($handlers[(string) $row['verb']]['handler'], $id, $row, $params);

			if ($result === null) {
				// not yet: back in the queue, and left alone for the rest of this run; a cancel asked for meanwhile ends it instead
				db_execute_prepared("UPDATE rest_api_operations
					SET error = IF(cancel_requested = 'on', ?, error),
						ended = IF(cancel_requested = 'on', NOW(), NULL),
						started = IF(cancel_requested = 'on', started, NULL),
						state = IF(cancel_requested = 'on', 'cancelled', 'queued')
					WHERE id = ?
					AND state = 'running'",
					[json_encode(['code' => 1, 'message' => 'The operation was cancelled']), $id]);

				$skip[] = $id;

				continue;
			}

			rest_api_operation_finish($id, 'succeeded', is_array($result) ? $result : []);
		} catch (Rest_Api_Error $e) {
			rest_api_operation_finish($id, $e->reason === 'CANCELLED' ? 'cancelled' : 'failed', null, rest_api_operation_error($e));
		} catch (Throwable $e) {
			cacti_log('ERROR: RESTAPI operation ' . $id . ' failed: ' . $e->getMessage(), false, 'RESTAPI');

			rest_api_operation_finish($id, 'failed', null, ['code' => 13, 'message' => 'The operation failed. See the Cacti log for details.']);
		}

		$finished++;
	}

	return $finished;
}

/**
 * The background worker: run the operations that need not wait for the
 * poller, registered in Cacti's process table so that only one runs at a
 * time and Cacti can see and end it. A request that finds a worker running
 * starts none; the running one picks up its operation. Before exiting the
 * worker looks once more for work queued while it was finishing, so that
 * work does not wait for the next poller cycle. The caller loads Cacti's
 * lib/poller.php; without its process table the worker runs once.
 *
 * @param int $budget Seconds to spend.
 *
 * @return int Operations finished.
 */
function rest_api_operations_worker(int $budget = 300) : int {
	$registry = function_exists('register_process_start');
	$finished = 0;
	$start    = time();

	do {
		// an operation is failed after an hour, so a worker is only taken over once nothing it holds can still be running
		if ($registry && !register_process_start('rest_api', 'operations', 0, 3600)) {
			return $finished;
		}

		try {
			$finished += rest_api_operations_run(max(1, $budget - (time() - $start)), false);
		} finally {
			if ($registry) {
				unregister_process('rest_api', 'operations', 0, (int) getmypid());
			}
		}
	} while ($registry && time() - $start < $budget && rest_api_operations_waiting());

	return $finished;
}

/**
 * True when an operation that need not wait for the poller is queued.
 *
 * @param array<string,RestApiOperationHandler>|null $handlers Handlers by verb; null for rest_api_operation_handlers().
 *
 * @return bool
 */
function rest_api_operations_waiting(?array $handlers = null) : bool {
	$verbs = array_keys(array_filter($handlers ?? rest_api_operation_handlers(), function (array $handler): bool {
		return !$handler['after_poll'];
	}));

	if (!cacti_sizeof($verbs)) {
		return false;
	}

	return rest_api_int(db_fetch_cell_prepared("SELECT COUNT(*)
		FROM rest_api_operations
		WHERE state = 'queued'
		AND verb IN (" . implode(',', array_fill(0, count($verbs), '?')) . ')',
		$verbs)) > 0;
}

/**
 * True when a background worker is registered, within its time and still
 * alive. A worker killed by a fatal error or the OOM killer leaves its row
 * behind; that one does not count, so a new worker is started and Cacti's
 * register_process_start() clears the row. Without Cacti's process check
 * the worker is started and register_process_start() decides.
 *
 * @return bool
 */
function rest_api_operations_worker_running() : bool {
	if (!function_exists('register_process_start') || !db_table_exists('processes')) {
		return false;
	}

	$pid = rest_api_int(db_fetch_cell("SELECT pid
		FROM processes
		WHERE tasktype = 'rest_api'
		AND taskname = 'operations'
		AND UNIX_TIMESTAMP(started) + timeout > UNIX_TIMESTAMP()"));

	return $pid > 0 && function_exists('cacti_process_still_running') && cacti_process_still_running($pid);
}

/**
 * Start a background worker for operations that need not wait for the
 * poller, so they begin at once. The poller picks up anything left.
 *
 * @return void
 */
function rest_api_operations_kick() : void {
	global $config;

	$php = rest_api_str(read_config_option('path_php_binary'));

	if ($php === '' || !function_exists('exec_background') || rest_api_operations_worker_running()) {
		return;
	}

	exec_background($php, '-q ' . cacti_escapeshellarg($config['base_path'] . '/cli/rest_api.php') . ' --run-operations');
}

/**
 * Hourly housekeeping and the operations that wait for a poller run.  A
 * failure is logged, never passed on to the poller.
 *
 * @return void
 */
function rest_api_poller_bottom() : void {
	try {
		rest_api_maintenance();
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI maintenance failed: ' . $e->getMessage(), false, 'RESTAPI');
	}

	try {
		rest_api_operations_run(60, true);

		// a slow one must not hold up the poller
		if (rest_api_operations_waiting()) {
			rest_api_operations_kick();
		}
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI operations failed: ' . $e->getMessage(), false, 'RESTAPI');
	}
}
