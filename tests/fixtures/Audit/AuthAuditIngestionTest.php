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
 * Behavioral coverage for authentication/session auditing: result-code
 * mapping, ingestion polling (batching, retries, retention, timezone
 * stability), brute-force detection, logout/denied-access recording, and
 * uninstall-safety of late poller callbacks.
 *
 * The stubs below interpret SQL filtering/ordering/limits against
 * in-memory fixtures so tests exercise real query semantics rather than
 * fixtures returned verbatim.
 */


/*
 * The tests below exercise privileged code paths (settings saves,
 * ingestion setup) that check the Audit Log Admin realm (32); grant it here.
 */
beforeEach(function () {
	$GLOBALS['__test_realms'][32] = true;
});

/**
 * @param string $username
 * @param int    $user_id
 * @param int    $source_epoch
 *
 * @return string
 */
function audit_auth_test_source_key(string $username, int $user_id, int $source_epoch): string {
	return (string) audit_auth_test_row_id($username, $user_id, $source_epoch);
}

/**
 * The user_log id a fixture row gets when it names none, stable for its
 * (username, user_id, time) so a test can seed the marker of a row.
 *
 * @param string $username
 * @param int    $user_id
 * @param int    $source_epoch
 *
 * @return int
 */
function audit_auth_test_row_id(string $username, int $user_id, int $source_epoch): int {
	return (int) sprintf('%u', crc32($username . '|' . $user_id . '|' . $source_epoch)) + 1;
}

/**
 * Builds a fixture timestamp anchored to a fixed-but-recent UTC date.
 *
 * New-row ingestion only selects source rows newer than the retention
 * lower bound (audit_retention, default 90 days), so fixtures must stay
 * inside that window no matter when the suite runs. Absolute calendar
 * dates silently aged out of the window and made every new-row ingestion
 * scenario select nothing; deriving the date from the current time keeps
 * the fixtures permanently valid. The date is cached so every fixture and
 * assertion in a single run agrees even across a midnight boundary.
 *
 * @param string $time Time-of-day suffix, e.g. '10:00:01'.
 *
 * @return string
 */
function audit_auth_test_recent_datetime(string $time): string {
	static $date = null;

	if ($date === null) {
		$date = gmdate('Y-m-d', time() - 2 * 86400);
	}

	return $date . ' ' . $time;
}

/**
 * @param array $state
 *
 * @return array
 */
function audit_auth_test_last_event_params(array $state): array {
	$event = end($state['recorded_events']);

	expect($event)->not->toBeFalse();

	return $event['params'];
}

/**
 * Fresh stub environment for one authentication-auditing scenario. Returns
 * the mutable state array so a test can seed fixtures and inspect results.
 * Config is read/written through bootstrap.php's shared
 * $GLOBALS['__test_config_options'] store via read_config_option()/
 * set_config_option(), not through this array.
 *
 * @return array
 */
function &audit_auth_test_environment(): array {
	audit_test_reset_db_mocks();

	foreach ([
		'audit_enabled'                    => 'on',
		'audit_auth_log_enabled'           => 'on',
		'audit_auth_log_last_state'        => 'on',
		'audit_brute_force_enabled'        => 'on',
		'audit_brute_force_window_minutes' => '5',
		'audit_brute_force_threshold'      => '10',
		'audit_brute_force_last_alert'     => '',
		'audit_user_log_batch_size'        => '1000',
		'audit_user_log_watermark_epoch'   => '0',
		'audit_user_log_activation_epoch'  => '0',
		'audit_auth_ingestion_last_alert'  => '0',
		'audit_retention'                  => '90',
	] as $name => $value) {
		audit_test_set_config_option($name, $value);
	}

	$state = [
		'recorded_events'    => [],
		'user_log_rows'      => [],
		'state_rows'         => [],
		'failed_metrics'     => ['failed_attempts' => 0, 'distinct_usernames' => 0, 'distinct_ips' => 0],
		'insert_fails'       => false,
		'fail_usernames'     => [],
		'state_conflict'     => false,
		'affected_rows'      => 0,
		'log_exists'         => true,
		'fetches'            => [],
		'missing_tables'     => [],
		'fail_sql'           => [],
		'retry_claims_ready' => false,
		'fetch_fails'        => '',
		'index_actions'      => [],
		'index_setup_ok'     => true,
		'identity_ok'        => true,
		'database_epoch'     => null,
		'insert_id_override' => null,
	];

	audit_test_mock_db('db_execute', '', true);

	audit_test_mock_db('db_execute_prepared', '', function ($sql, $params) use (&$state) {
		foreach ($state['fail_sql'] as $fragment) {
			if (str_contains($sql, $fragment)) {
				return false;
			}
		}

		if (audit_test_is_settings_write($sql)) {
			return audit_test_settings_update($sql, $params);
		}

		if (str_contains($sql, 'INSERT INTO audit_log')) {
			$details  = json_decode((string) ($params[24] ?? ''), true);
			$username = is_array($details) ? (string) ($details['username'] ?? '') : '';

			if ($state['insert_fails'] || in_array($username, $state['fail_usernames'], true)) {
				$state['affected_rows'] = 0;
				audit_test_set_affected_rows(0);

				return false;
			}
			$state['recorded_events'][] = ['id' => count($state['recorded_events']) + 1, 'sql' => $sql, 'params' => $params];
			$state['affected_rows']     = 1;
			audit_test_set_affected_rows(1);

			return true;
		}

		if (str_contains($sql, 'INSERT IGNORE INTO audit_user_log_state')) {
			$source_id    = (int) $params[0];
			$username     = (string) $params[1];
			$user_id      = (int) $params[2];
			$source_epoch = (int) $params[3];
			$key          = (string) $source_id;

			if ($state['state_conflict'] || isset($state['state_rows'][$key])) {
				$state['affected_rows'] = 0;
				audit_test_set_affected_rows(0);
			} else {
				$state['state_rows'][$key] = [
					'source_id'       => $source_id,
					'source_username' => $username,
					'source_user_id'  => $user_id,
					'source_epoch'    => $source_epoch,
					'source_time'     => time(),
					'audit_id'        => 0,
					'retry_count'     => 0,
					'processed_time'  => '2026-07-25 00:00:00',
				];
				$state['affected_rows'] = 1;
				audit_test_set_affected_rows(1);
			}

			return true;
		}

		// Finishing the plugin's own marker once its event is finished
		if (str_contains($sql, 'UPDATE audit_user_log_state') && str_contains($sql, 'WHERE source_id = 0')) {
			foreach ($state['state_rows'] as $key => $marker) {
				if (($marker['source_id'] ?? null) === 0 && (int) $marker['audit_id'] === 0 && $marker['source_username'] === $params[1]
					&& (int) $marker['source_user_id'] === $params[2] && (int) $marker['source_epoch'] === $params[3]) {
					$state['state_rows'][$key]['audit_id'] = (int) $params[0];
				}
			}

			return true;
		}

		if (str_contains($sql, 'UPDATE audit_user_log_state')) {
			$is_finalize  = str_contains($sql, 'SET audit_id = ?');
			$is_retry_add = str_contains($sql, 'retry_count = retry_count + ?');

			if ($is_finalize) {
				$audit_id = (int) $params[0];
				$key      = (string) (int) $params[1];
			} elseif ($is_retry_add) {
				$audit_id = 0;
				$key      = (string) (int) $params[1];
			} else {
				$audit_id = 0;
				$key      = (string) (int) $params[0];
			}

			if (!isset($state['state_rows'][$key]) || $state['state_rows'][$key]['audit_id'] !== 0) {
				$state['affected_rows'] = 0;
				audit_test_set_affected_rows(0);

				return true;
			}

			if ($is_finalize) {
				$state['state_rows'][$key]['audit_id'] = $audit_id;
			} elseif (str_contains($sql, 'retry_count = retry_count +')) {
				$state['state_rows'][$key]['retry_count'] += $is_retry_add ? (int) $params[0] : 1;
			}

			$state['affected_rows'] = 1;
			audit_test_set_affected_rows(1);

			return true;
		}

		if (str_contains($sql, 'DELETE FROM audit_log WHERE id')) {
			$id                       = (int) ($params[0] ?? 0);
			$state['recorded_events'] = array_values(array_filter(
				$state['recorded_events'],
				static fn (array $event): bool => (int) ($event['id'] ?? 0) !== $id
			));

			return true;
		}

		if (str_contains($sql, 'INSERT INTO settings')) {
			$name = (string) ($params[0] ?? '');

			if ($name === 'audit_user_log_watermark_epoch') {
				$current = (int) ($GLOBALS['__test_config_options'][$name] ?? 0);
				$value   = (int) ($params[1] ?? 0);
				audit_test_set_config_option($name, (string) max($current, $value));

				return true;
			}
		}

		if (str_contains($sql, 'INSERT IGNORE INTO settings')) {
			$name = (string) $params[0];

			if (!array_key_exists($name, $GLOBALS['__test_config_options'])) {
				audit_test_set_config_option($name, (string) $params[1]);
				$state['affected_rows'] = 1;
				audit_test_set_affected_rows(1);
			} else {
				$state['affected_rows'] = 0;
				audit_test_set_affected_rows(0);
			}

			return true;
		}

		if (str_contains($sql, 'UPDATE settings') && str_contains($sql, 'audit_brute_force_last_alert')) {
			$name          = 'audit_brute_force_last_alert';
			$current       = $GLOBALS['__test_config_options'][$name] ?? '';
			$now           = $params[0];
			$window        = $params[2];
			$should_update = ($current === '' || $current === '0');

			if (!$should_update && $current !== '') {
				$ts            = strtotime($current);
				$now_ts        = strtotime($now);
				$should_update = ($ts !== false && $now_ts !== false && ($now_ts - $ts) >= ($window * 60));
			}

			if ($should_update) {
				audit_test_set_config_option($name, $now);
				$state['affected_rows'] = 1;
				audit_test_set_affected_rows(1);

				return true;
			}

			$state['affected_rows'] = 0;
			audit_test_set_affected_rows(0);

			return true;
		}

		if (str_contains($sql, 'DELETE FROM audit_user_log_state')) {
			$terminal = str_contains($sql, 'audit_id = 0');
			$removed  = 0;
			$limit    = preg_match('/LIMIT (\d+)/', $sql, $limit_matches) === 1 ? (int) $limit_matches[1] : PHP_INT_MAX;

			foreach ($state['state_rows'] as $key => $row) {
				$matches = $terminal
					? (int) $row['audit_id'] === 0 && (int) $row['retry_count'] >= (int) ($params[0] ?? 5)
					: (int) $row['audit_id'] > 0 && (int) $row['source_epoch'] < (int) ($params[0] ?? 0);

				if ($matches) {
					unset($state['state_rows'][$key]);
					$removed++;

					if ($removed >= $limit) {
						break;
					}
				}
			}

			$state['affected_rows'] = $removed;
			audit_test_set_affected_rows($removed);

			return true;
		}

		return true;
	});

	audit_test_mock_db('db_fetch_insert_id', '', function () use (&$state) {
		if ($state['insert_fails']) {
			return 0;
		}

		if ($state['insert_id_override'] !== null) {
			return $state['insert_id_override'];
		}

		return count($state['recorded_events']);
	});

	audit_test_mock_db('db_table_exists', '', function ($table) use (&$state) {
		if (in_array($table, $state['missing_tables'], true)) {
			return false;
		}

		// The old user_log the upgrade copies back in the background
		if ($table === 'user_log_pre_1_3_0') {
			return !empty($state['copying_user_log']);
		}

		if ($table === 'audit_log') {
			return $state['log_exists'];
		}

		return in_array($table, ['user_log', 'audit_user_log_state'], true);
	});

	audit_test_mock_db('db_index_exists', '', function () use (&$state) {
		return $state['index_setup_ok'];
	});

	audit_test_mock_db('db_fetch_row_prepared', '', function ($sql) use (&$state) {
		if (str_contains($sql, 'COUNT(*) AS failed_attempts')) {
			return $state['failed_metrics'];
		}

		return [];
	});

	audit_test_mock_db('db_fetch_assoc_prepared', '', function ($sql, $params) use (&$state) {
		if (str_contains($sql, 'information_schema.STATISTICS')) {
			return $state['identity_ok'] ? [['COLUMN_NAME' => 'id']] : [];
		}

		// The plugin's unfinished markers, with the id of the row each names
		if (str_contains($sql, 'MIN(ul.id) AS source_id')) {
			$markers = [];

			foreach ($state['state_rows'] as $marker) {
				if (($marker['source_id'] ?? null) !== 0 || (int) $marker['audit_id'] !== 0) {
					continue;
				}

				$rekeyed = array_filter($state['state_rows'], static fn (array $s): bool => (int) ($s['source_id'] ?? 0) > 0
					&& $s['source_username'] === $marker['source_username'] && (int) $s['source_user_id'] === (int) $marker['source_user_id']
					&& (int) $s['source_epoch'] === (int) $marker['source_epoch']);

				if ($rekeyed !== []) {
					continue;
				}

				foreach ($state['user_log_rows'] as $row) {
					$epoch = isset($row['source_epoch']) ? (int) $row['source_epoch'] : (int) strtotime((string) $row['time'] . ' UTC');
					$id    = (int) ($row['id'] ?? audit_auth_test_row_id((string) $row['username'], (int) $row['user_id'], $epoch));

					if ((string) $row['username'] === $marker['source_username'] && (int) $row['user_id'] === (int) $marker['source_user_id']
						&& $epoch === (int) $marker['source_epoch'] && !isset($state['state_rows'][(string) $id])) {
						$markers[] = [
							'source_username' => $marker['source_username'], 'source_user_id' => $marker['source_user_id'],
							'source_epoch'    => $marker['source_epoch'], 'source_id' => $id,
							'source_time'     => $marker['source_time'], 'retry_count' => $marker['retry_count'],
							'processed_time'  => $marker['processed_time'],
						];

						break;
					}
				}
			}

			return $markers;
		}

		if (!str_contains($sql, 'user_log AS ul')) {
			return [];
		}

		$is_pending = str_contains($sql, 'INNER JOIN user_log AS ul');

		if ($state['fetch_fails'] === ($is_pending ? 'pending' : 'new')) {
			return false;
		}

		$state['fetches'][] = ['sql' => $sql, 'params' => $params];
		$cutoff      = $is_pending ? 0 : (int) ($params[0] ?? 0);
		$max_retries = 5;
		$limit       = preg_match('/LIMIT (\d+)/', $sql, $limit_match) === 1 ? (int) $limit_match[1] : 1000;
		$filtered    = [];

		foreach ($state['user_log_rows'] as $row) {
			$source_epoch = isset($row['source_epoch'])
				? (int) $row['source_epoch']
				: (int) strtotime((string) $row['time'] . ' UTC');
			$source_id = (int) ($row['id'] ?? audit_auth_test_row_id((string) $row['username'], (int) $row['user_id'], $source_epoch));
			$state_row = $state['state_rows'][(string) $source_id] ?? null;

			// A marker the plugin wrote before user_log had an id
			$legacy = array_filter($state['state_rows'], static fn (array $s): bool => ($s['source_id'] ?? null) === 0
				&& $s['source_username'] === (string) $row['username']
				&& (int) $s['source_user_id'] === (int) $row['user_id']
				&& (int) $s['source_epoch'] === $source_epoch);

			$selected = $is_pending
				? ($state_row !== null && (int) $state_row['audit_id'] === 0 && (int) $state_row['retry_count'] < $max_retries && $state['retry_claims_ready'])
				: ($source_epoch > $cutoff && $state_row === null && $legacy === []);

			if ($selected) {
				$row['source_id']      = $source_id;
				$row['source_epoch']   = $source_epoch;
				$row['state_audit_id'] = $state_row['audit_id'] ?? null;
				$row['retry_count']    = $state_row['retry_count'] ?? 0;
				$filtered[]            = $row;
			}
		}

		usort($filtered, function ($a, $b) {
			if ($a['source_epoch'] !== $b['source_epoch']) {
				return $a['source_epoch'] <=> $b['source_epoch'];
			}

			return $a['source_id'] <=> $b['source_id'];
		});

		return array_slice($filtered, 0, $limit);
	});

	audit_test_mock_db('db_fetch_cell_prepared', '', function ($sql, $params) use (&$state) {
		if (str_contains($sql, 'SELECT UNIX_TIMESTAMP()')) {
			return $state['database_epoch'] ?? time();
		}

		if (str_contains($sql, 'FROM audit_user_log_state') && str_contains($sql, 'WHERE source_id = 0')) {
			foreach ($state['state_rows'] as $marker) {
				if (($marker['source_id'] ?? null) === 0 && (int) $marker['audit_id'] === 0 && $marker['source_username'] === $params[0]
					&& (int) $marker['source_user_id'] === $params[1] && (int) $marker['source_epoch'] === $params[2]) {
					return 1;
				}
			}

			return false;
		}

		if (str_contains($sql, 'FROM audit_log WHERE event_uuid')) {
			foreach ($state['recorded_events'] as $event) {
				if (in_array($event['params'][10] ?? null, $params, true)) {
					return (int) $event['id'];
				}
			}
		}

		if (str_contains($sql, 'COUNT(*) FROM audit_user_log_state')) {
			return count(array_filter(
				$state['state_rows'],
				static fn (array $s): bool => (int) $s['audit_id'] === 0 &&
					(int) $s['retry_count'] >= (int) ($params[0] ?? 5)
			));
		}

		return '';
	});

	return $state;
}

it('maps authentication result codes to the correct event type and outcome', function () {
	audit_auth_test_environment();

	expect(audit_user_log_event_descriptor(0, 0)['event_type'])->toBe('cacti.auth.login.failed');
	expect(audit_user_log_event_descriptor(0, 0)['outcome'])->toBe('failure');

	// result=1: credentials accepted, NOT success (Cacti writes before checks).
	expect(audit_user_log_event_descriptor(1, 5)['event_type'])->toBe('cacti.auth.login.credentials_accepted');
	expect(audit_user_log_event_descriptor(1, 5)['outcome'])->toBe('unknown');

	expect(audit_user_log_event_descriptor(2, 5)['event_type'])->toBe('cacti.auth.login.token');
	expect(audit_user_log_event_descriptor(2, 5)['outcome'])->toBe('success');

	// result=3/user_id>0: defensive, unknown outcome (no false success).
	expect(audit_user_log_event_descriptor(3, 5)['event_type'])->toBe('cacti.auth.password.changed');
	expect(audit_user_log_event_descriptor(3, 5)['outcome'])->toBe('unknown');

	// result=3/user_id=0: ambiguous.
	$ambiguous = audit_user_log_event_descriptor(3, 0);
	expect($ambiguous['event_type'])->toBe('cacti.auth.password_change_or_2fa_failed');
	expect($ambiguous['outcome'])->toBe('unknown');
	expect($ambiguous['details']['ambiguous'] ?? null)->not->toBeNull();

	// Unsupported result code: explicit unknown, not a fallthrough.
	$unknown = audit_user_log_event_descriptor(99, 5);
	expect($unknown['event_type'])->toBe('cacti.auth.login.unknown');
	expect($unknown['outcome'])->toBe('unknown');
	expect($unknown['details']['unsupported_result_code'])->toBe(99);
});

it('derives a stable deterministic UUID from the same source row', function () {
	audit_auth_test_environment();

	$source_uuid = audit_user_log_event_uuid('alice', 5, 1721926800);

	expect(audit_user_log_event_uuid('alice', 5, 1721926800))->toBe($source_uuid);
	expect(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $source_uuid))->toBe(1);
});

it('gives the same user_log row on two collectors different UUIDs and keeps the main poller\'s', function () {
	$main = audit_user_log_event_uuid('alice', 5, 1721926800, 12);

	expect(audit_user_log_event_uuid('alice', 5, 1721926800, 12, 1))->toBe($main)
		->and(audit_user_log_event_uuid('alice', 5, 1721926800, 12, 2))->not->toBe($main)
		->and(audit_user_log_event_uuid('alice', 5, 1721926800, 12, 3))->not->toBe(audit_user_log_event_uuid('alice', 5, 1721926800, 12, 2));
});

it('records one event per new user_log row and deduplicates on re-poll', function () {
	$state = &audit_auth_test_environment();

	$state['user_log_rows'] = [
		['username' => 'alice', 'user_id' => 5, 'result' => 1, 'ip' => '10.0.0.1', 'time' => audit_auth_test_recent_datetime('10:00:01')],
		['username' => 'bob',   'user_id' => 0, 'result' => 0, 'ip' => '10.0.0.2', 'time' => audit_auth_test_recent_datetime('10:00:02')],
		['username' => 'carol', 'user_id' => 7, 'result' => 2, 'ip' => '10.0.0.3', 'time' => audit_auth_test_recent_datetime('10:00:03')],
		['username' => 'dave',  'user_id' => 0, 'result' => 3, 'ip' => '10.0.0.4', 'time' => audit_auth_test_recent_datetime('10:00:04')],
	];

	audit_poll_user_log();

	expect($state['recorded_events'])->toHaveCount(4);
	expect($state['recorded_events'][0]['params'][12])->toBe('cacti.auth.login.credentials_accepted');
	expect($state['recorded_events'][1]['params'][14])->toBe('warning');
	expect($state['recorded_events'][1]['params'][18])->toBe('failure');
	expect($state['recorded_events'][3]['params'][12])->toBe('cacti.auth.password_change_or_2fa_failed');
	expect($state['recorded_events'][3]['params'][18])->toBe('unknown');
	expect($state['state_rows'])->toHaveCount(4);

	// Re-polling must not double-record (deduplication via state table).
	$state['recorded_events'] = [];
	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);
});

it('attributes each authentication event to the user_log row, not the polling session', function () {
	$state = &audit_auth_test_environment();

	$_SESSION['sess_user_id'] = 3;

	$state['user_log_rows'] = [
		['username' => 'alice', 'user_id' => 5, 'result' => 1, 'ip' => '10.0.0.1', 'time' => audit_auth_test_recent_datetime('10:00:01')],
		['username' => 'bob',   'user_id' => 0, 'result' => 0, 'ip' => '10.0.0.2', 'time' => audit_auth_test_recent_datetime('10:00:02')],
	];

	try {
		audit_poll_user_log();
	} finally {
		unset($_SESSION['sess_user_id']);
	}

	expect(array_map(fn ($event) => $event['params'][1], $state['recorded_events']))->toBe([5, 0]);
});

it('records two user_log rows of one user in the same second as two events', function () {
	$state = &audit_auth_test_environment();

	// Cacti 1.3.0 keeps both; the old (username, user_id, time) identity merged them
	$state['user_log_rows'] = [
		['id' => 501, 'username' => 'mallory', 'user_id' => 0, 'result' => 0, 'ip' => '10.0.0.7', 'time' => audit_auth_test_recent_datetime('11:00:00')],
		['id' => 502, 'username' => 'mallory', 'user_id' => 0, 'result' => 0, 'ip' => '10.0.0.8', 'time' => audit_auth_test_recent_datetime('11:00:00')],
	];

	audit_poll_user_log();

	expect($state['recorded_events'])->toHaveCount(2)
		->and($state['recorded_events'][0]['params'][10])->not->toBe($state['recorded_events'][1]['params'][10])
		->and(array_keys($state['state_rows']))->toBe([501, 502]);

	$state['recorded_events'] = [];
	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);
});

it('does not ingest again a row the plugin already recorded before user_log had an id', function () {
	$state = &audit_auth_test_environment();

	$epoch = (int) strtotime(audit_auth_test_recent_datetime('12:30:00') . ' UTC');

	$state['state_rows']['legacy'] = [
		'source_id'      => 0, 'source_username' => 'alice', 'source_user_id' => 5, 'source_epoch' => $epoch,
		'source_time'    => $epoch, 'audit_id' => 9, 'retry_count' => 0,
		'processed_time' => '2026-07-25 00:00:00',
	];
	$state['user_log_rows'] = [
		['id' => 900, 'username' => 'alice', 'user_id' => 5, 'result' => 1, 'ip' => '10.0.0.1', 'time' => audit_auth_test_recent_datetime('12:30:00')],
	];

	audit_poll_user_log();

	expect($state['recorded_events'])->toBe([]);
});

it('finishes an event the plugin left unfinished, however far below the replay floor its row is', function () {
	$state = &audit_auth_test_environment();

	$epoch = (int) strtotime('2026-07-25 08:00:00 UTC');

	// The watermark is well past the row, so only the retry can reach it
	audit_test_set_config_option('audit_user_log_watermark_epoch', (string) ($epoch + 3600));

	$state['state_rows']['legacy'] = [
		'source_id'      => 0, 'source_username' => 'carol', 'source_user_id' => 7, 'source_epoch' => $epoch,
		'source_time'    => $epoch, 'audit_id' => 0, 'retry_count' => 1,
		'processed_time' => '2026-07-25 00:00:00',
	];
	$state['user_log_rows'] = [
		['id' => 901, 'username' => 'carol', 'user_id' => 7, 'result' => 1, 'ip' => '10.0.0.7', 'time' => '2026-07-25 08:00:00', 'source_epoch' => $epoch],
	];
	$state['retry_claims_ready'] = true;

	audit_poll_user_log();

	expect($state['recorded_events'])->toHaveCount(1)
		->and($state['state_rows']['901']['audit_id'])->toBe(1)
		->and($state['state_rows']['legacy']['audit_id'])->toBe(1);
});

it('finds the event the plugin already recorded for its unfinished marker instead of recording it again', function () {
	$state = &audit_auth_test_environment();

	$epoch = (int) strtotime('2026-07-25 08:00:00 UTC');

	audit_test_set_config_option('audit_user_log_watermark_epoch', (string) ($epoch + 3600));

	// The plugin's UUID named the row by user, user id and second only
	$plugin_params            = array_fill(0, 25, null);
	$plugin_params[10]        = audit_user_log_event_uuid('dave', 8, $epoch);
	$state['recorded_events'] = [['id' => 77, 'sql' => '', 'params' => $plugin_params]];

	$state['state_rows']['legacy'] = [
		'source_id'      => 0, 'source_username' => 'dave', 'source_user_id' => 8, 'source_epoch' => $epoch,
		'source_time'    => $epoch, 'audit_id' => 0, 'retry_count' => 1,
		'processed_time' => '2026-07-25 00:00:00',
	];
	$state['user_log_rows'] = [
		['id' => 902, 'username' => 'dave', 'user_id' => 8, 'result' => 1, 'ip' => '10.0.0.8', 'time' => '2026-07-25 08:00:00', 'source_epoch' => $epoch],
		// A second row in the same second never takes the plugin's UUID
		['id' => 903, 'username' => 'dave', 'user_id' => 8, 'result' => 1, 'ip' => '10.0.0.8', 'time' => '2026-07-25 08:00:00', 'source_epoch' => $epoch],
	];
	$state['retry_claims_ready'] = true;

	audit_poll_user_log();
	audit_poll_user_log();

	expect($state['recorded_events'])->toHaveCount(1)
		->and($state['state_rows']['902']['audit_id'])->toBe(77)
		->and($state['state_rows'])->not->toHaveKey('903');
});

it('waits for the upgrade to copy the old user_log back before reading new logins', function () {
	$state = &audit_auth_test_environment();

	$state['copying_user_log'] = true;
	$state['user_log_rows']    = [
		['id' => 950, 'username' => 'erin', 'user_id' => 9, 'result' => 1, 'ip' => '10.0.0.9', 'time' => audit_auth_test_recent_datetime('12:40:00')],
	];

	audit_poll_user_log();

	// A live login read now would raise the floor above the rows still to be copied back
	expect($state['recorded_events'])->toBe([])
		->and((int) ($GLOBALS['__test_config_options']['audit_user_log_watermark_epoch'] ?? 0))->toBe(0);

	$state['copying_user_log'] = false;

	audit_poll_user_log();

	expect($state['recorded_events'])->toHaveCount(1);
});

it('keeps the marker open when the Syslog delivery of a new event cannot be queued', function () {
	$state = &audit_auth_test_environment();

	foreach (['audit_syslog_enabled' => 'on', 'audit_syslog_receiver' => '127.0.0.1', 'audit_syslog_transport' => 'udp', 'audit_syslog_format' => 'json', 'audit_syslog_facility' => 'local0', 'audit_syslog_node_id' => 'ingest-node'] as $name => $value) {
		audit_test_set_config_option($name, $value);
	}

	audit_test_mock_db('db_table_exists', 'audit_syslog_delivery', true);
	audit_test_mock_db('db_fetch_row_prepared', 'FROM audit_log', fn () => ['id' => 1, 'event_uuid' => 'ingest-uuid', 'request_status' => 'completed']);

	$state['fail_sql']      = ['INSERT IGNORE INTO audit_syslog_delivery'];
	$state['user_log_rows'] = [
		['id' => 700, 'username' => 'bob', 'user_id' => 6, 'result' => 1, 'ip' => '10.0.0.6', 'time' => audit_auth_test_recent_datetime('13:00:00')],
	];

	audit_poll_user_log();

	// The event exists, but the marker stays open so a later cycle queues it
	expect($state['recorded_events'])->toHaveCount(1)
		->and($state['recorded_events'][0]['params'][12])->toBe('cacti.auth.login.credentials_accepted')
		->and($state['state_rows']['700']['audit_id'])->toBe(0);
});

it('gates polling on audit_auth_log_enabled and fails closed when indexes are missing', function () {
	$state = &audit_auth_test_environment();

	audit_test_set_config_option('audit_auth_log_enabled', 'off');
	$state['user_log_rows'] = [
		['username' => 'eve', 'user_id' => 9, 'result' => 1, 'ip' => '10.0.0.5', 'time' => '2026-07-25 11:00:00'],
	];
	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);
	expect($state['index_actions'])->toBe([]);

	audit_test_set_config_option('audit_auth_log_enabled', 'on');
	$activation_before        = time();
	$state['index_setup_ok'] = false;
	audit_poll_user_log();
	expect($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('off');
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(0);
	$degraded_params = audit_auth_test_last_event_params($state);
	expect($degraded_params[12] ?? null)->toBe('audit.authentication.ingestion.unavailable');

	$state['index_setup_ok']  = true;
	$state['recorded_events'] = [];
	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);
	expect((int) ($GLOBALS['__test_config_options']['audit_user_log_watermark_epoch'] ?? 0))->toBeGreaterThanOrEqual($activation_before);
});

it('bounds a single poll cycle to the batch size and pages the remainder', function () {
	$state = &audit_auth_test_environment();

	audit_test_set_config_option('audit_user_log_batch_size', '1000');

	for ($i = 0; $i < 1500; $i++) {
		$state['user_log_rows'][] = [
			'username' => sprintf('user%04d', $i),
			'user_id'  => $i + 1,
			'result'   => 0,
			'ip'       => '10.0.0.10',
			'time'     => audit_auth_test_recent_datetime('12:00:00'),
		];
	}

	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(1000);
	expect($state['state_rows'])->toHaveCount(1000);

	$state['recorded_events'] = [];
	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(500);
	expect($state['state_rows'])->toHaveCount(1500);

	$state['recorded_events'] = [];
	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);
});

it('processes all rows across multiple timestamp pages in order', function () {
	$state = &audit_auth_test_environment();

	$state['user_log_rows'] = [
		['username' => 'a', 'user_id' => 1, 'result' => 1, 'ip' => '10.0.0.1', 'time' => audit_auth_test_recent_datetime('13:00:00')],
		['username' => 'b', 'user_id' => 2, 'result' => 0, 'ip' => '10.0.0.2', 'time' => audit_auth_test_recent_datetime('13:00:01')],
		['username' => 'c', 'user_id' => 3, 'result' => 2, 'ip' => '10.0.0.3', 'time' => audit_auth_test_recent_datetime('13:00:02')],
	];

	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(3);
	$first_details = json_decode($state['recorded_events'][0]['params'][24], true);
	expect($first_details['username'])->toBe('a');
});

it('does not double-record rows claimed by a concurrent poller', function () {
	$state = &audit_auth_test_environment();

	$concurrent_time                      = audit_auth_test_recent_datetime('14:00:00');
	$state['user_log_rows'] = [
		['username' => 'concurrent', 'user_id' => 42, 'result' => 1, 'ip' => '10.0.0.99', 'time' => $concurrent_time],
	];

	$concurrent_epoch                     = (int) strtotime($concurrent_time . ' UTC');
	$concurrent_key                       = audit_auth_test_source_key('concurrent', 42, $concurrent_epoch);
	$state['state_rows'][$concurrent_key] = [
		'source_username' => 'concurrent',
		'source_user_id'  => 42,
		'source_epoch'    => $concurrent_epoch,
		'source_time'     => $concurrent_epoch,
		'audit_id'        => 999,
		'retry_count'     => 0,
		'processed_time'  => audit_auth_test_recent_datetime('14:00:01'),
	];

	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);

	// Positive control: the same in-window row IS ingested once the concurrent
	// poller's claim is cleared, proving the first cycle was suppressed by
	// deduplication rather than silently aged out by the retention cutoff.
	unset($state['state_rows'][$concurrent_key]);
	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(1);
	$concurrent_details = json_decode((string) $state['recorded_events'][0]['params'][24], true);
	expect($concurrent_details['username'])->toBe('concurrent');
});

it('does not create a duplicate event when a concurrent claim is lost', function () {
	$state = &audit_auth_test_environment();

	$racing_time = audit_auth_test_recent_datetime('14:01:00');
	$state['user_log_rows'] = [
		['username' => 'racing', 'user_id' => 43, 'result' => 1, 'ip' => '10.0.0.100', 'time' => $racing_time],
	];
	$state['state_conflict'] = true;

	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);
	expect($state['state_rows'])->toBe([]);

	// Positive control: once the claim race is won, the same in-window row is
	// ingested exactly once, proving the first cycle was blocked by the lost
	// claim rather than filtered out by the retention cutoff.
	$state['state_conflict'] = false;
	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(1);
	$racing_details = json_decode((string) $state['recorded_events'][0]['params'][24], true);
	expect($racing_details['username'])->toBe('racing');
});

it('keeps a failed audit insert discoverable behind later successful rows and retries it', function () {
	$state = &audit_auth_test_environment();

	$state['user_log_rows'] = [
		['username' => 'failinsert', 'user_id' => 50, 'result' => 1, 'ip' => '10.0.0.50', 'time' => audit_auth_test_recent_datetime('15:00:00')],
		['username' => 'later',      'user_id' => 51, 'result' => 1, 'ip' => '10.0.0.51', 'time' => audit_auth_test_recent_datetime('16:00:00')],
	];
	$state['fail_usernames'] = ['failinsert'];

	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(1);
	expect($state['state_rows'])->toHaveCount(2);
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(0);

	$state['fail_usernames']     = [];
	$state['recorded_events']    = [];
	$state['retry_claims_ready'] = true;
	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(1);
	expect($state['state_rows'])->toHaveCount(2);
});

it('does not let a poison retry at its last attempt starve a healthy new row', function () {
	$state = &audit_auth_test_environment();

	audit_test_set_config_option('audit_user_log_batch_size', '2');
	$poison_epoch            = (int) strtotime('2026-07-25 16:30:00 UTC');
	$state['user_log_rows']  = [
		['username' => 'poison', 'user_id' => 52, 'result' => 1, 'ip' => '10.0.0.52', 'time' => '2026-07-25 16:30:00', 'source_epoch' => $poison_epoch],
		['username' => 'healthy', 'user_id' => 53, 'result' => 1, 'ip' => '10.0.0.53', 'time' => audit_auth_test_recent_datetime('16:31:00')],
	];
	$state['state_rows'][audit_auth_test_source_key('poison', 52, $poison_epoch)] = [
		'source_username' => 'poison', 'source_user_id' => 52, 'source_epoch' => $poison_epoch,
		'source_time'     => $poison_epoch, 'audit_id' => 0, 'retry_count' => 4,
		'processed_time'  => '2026-07-25 00:00:00',
	];
	$state['fail_usernames']     = ['poison'];
	$state['retry_claims_ready'] = true;

	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(1);
	$dropped_params = audit_auth_test_last_event_params($state);
	expect($dropped_params[12] ?? null)->toBe('cacti.auth.login.credentials_accepted');
	expect($state['state_rows'][audit_auth_test_source_key('poison', 52, $poison_epoch)]['retry_count'])->toBe(5);
	expect(count($GLOBALS['__test_logs']))->toBe(2);

	$foundPoison = false;

	foreach ($GLOBALS['__test_logs'] as $message) {
		if (str_contains($message, '"username":"poison"')) {
			$foundPoison = true;
		}
	}
	expect($foundPoison)->toBeTrue();

	audit_cleanup_user_log_state(5, null, true);
	$healthy_epoch = (int) strtotime(audit_auth_test_recent_datetime('16:31:00') . ' UTC');
	$healthy_key   = audit_auth_test_source_key('healthy', 53, $healthy_epoch);
	expect($state['state_rows'])->toHaveCount(1);
	expect(isset($state['state_rows'][$healthy_key]))->toBeTrue();

	$foundTerminal = false;

	foreach ($GLOBALS['__test_logs'] as $message) {
		if (str_contains($message, 'terminal retry marker')) {
			$foundTerminal = true;
		}
	}
	expect($foundTerminal)->toBeTrue();
});

it('honors a rate-proportional cleanup batch budget across cycles', function () {
	$state = &audit_auth_test_environment();

	// Establish a watermark well past both fixture rows so they fall below
	// the replay floor and become eligible for reclamation.
	audit_test_set_config_option('audit_user_log_watermark_epoch', '3000');

	foreach ([1000, 2000] as $old_epoch) {
		$state['state_rows'][audit_auth_test_source_key('old-' . $old_epoch, 1, $old_epoch)] = [
			'source_username' => 'old-' . $old_epoch, 'source_user_id' => 1, 'source_epoch' => $old_epoch,
			'source_time'     => 1, 'audit_id' => $old_epoch, 'retry_count' => 0,
			'processed_time'  => '2026-07-01 00:00:00',
		];
	}

	// A budget of one row per cycle reclaims exactly one stale row per call.
	audit_cleanup_user_log_state(5, 1);
	expect($state['state_rows'])->toHaveCount(1);
	audit_cleanup_user_log_state(5, 1);
	expect($state['state_rows'])->toHaveCount(0);

	$state['missing_tables'] = ['audit_user_log_state'];
	audit_cleanup_user_log_state();
});

it('finalizes a deterministic source event on crash recovery instead of duplicating it', function () {
	$state = &audit_auth_test_environment();

	$crash_epoch              = (int) strtotime('2026-07-25 16:40:00 UTC');
	$crash_uuid               = audit_user_log_event_uuid('crash-safe', 54, $crash_epoch, audit_auth_test_row_id('crash-safe', 54, $crash_epoch));
	$crash_params             = array_fill(0, 25, null);
	$crash_params[10]         = $crash_uuid;
	$state['recorded_events'] = [['id' => 77, 'sql' => '', 'params' => $crash_params]];
	$state['user_log_rows']   = [[
		'username' => 'crash-safe', 'user_id' => 54, 'result' => 1, 'ip' => '10.0.0.54',
		'time'     => '2026-07-25 16:40:00', 'source_epoch' => $crash_epoch,
	]];
	$crash_key                       = audit_auth_test_source_key('crash-safe', 54, $crash_epoch);
	$state['state_rows'][$crash_key] = [
		'source_username' => 'crash-safe', 'source_user_id' => 54, 'source_epoch' => $crash_epoch,
		'source_time'     => $crash_epoch, 'audit_id' => 0, 'retry_count' => 1,
		'processed_time'  => '2026-07-25 00:00:00',
	];
	$state['retry_claims_ready'] = true;

	audit_poll_user_log();
	expect($state['recorded_events'])->toHaveCount(1);
	expect($state['state_rows'][$crash_key]['audit_id'])->toBe(77);
});

it('excludes rows older than the retention cutoff from initial ingestion', function () {
	$state = &audit_auth_test_environment();

	audit_test_set_config_option('audit_retention', '30');
	$state['user_log_rows'] = [
		['username' => 'old', 'user_id' => 1, 'result' => 1, 'ip' => '10.0.0.1', 'time' => gmdate('Y-m-d H:i:s', time() - 60 * 86400)],
		['username' => 'recent', 'user_id' => 2, 'result' => 1, 'ip' => '10.0.0.2', 'time' => audit_auth_test_recent_datetime('00:00:00')],
	];

	audit_poll_user_log();

	$recorded_usernames = [];

	foreach ($state['recorded_events'] as $event) {
		$details = json_decode((string) ($event['params'][24] ?? ''), true);

		if (is_array($details) && isset($details['username'])) {
			$recorded_usernames[] = $details['username'];
		}
	}

	// The pre-cutoff row is dropped while the in-window row is ingested, so a
	// reject-all implementation that drops both cannot pass this scenario.
	expect($recorded_usernames)->not->toContain('old');
	expect($recorded_usernames)->toContain('recent');
});

it('normalizes event time to UTC, preserves identity across timezone rendering, and bounds replay scans', function () {
	$state = &audit_auth_test_environment();

	$stable_epoch           = time() - 60;
	$state['user_log_rows'] = [[
		'username'     => 'timezone-stable',
		'user_id'      => 70,
		'result'       => 1,
		'ip'           => '192.0.2.70',
		'time'         => '2026-08-28 01:00:00',
		'source_epoch' => $stable_epoch,
	]];

	audit_poll_user_log();
	$timezone_params = audit_auth_test_last_event_params($state);
	expect($timezone_params[6] ?? null)->toBe(gmdate('Y-m-d H:i:s', $stable_epoch));
	expect($GLOBALS['__test_config_options']['audit_user_log_watermark_epoch'] ?? null)->toBe((string) $stable_epoch);

	// The same TIMESTAMP rendered in a different session timezone retains the
	// same epoch and therefore the same durable identity.
	$state['user_log_rows'][0]['time'] = '2026-08-27 18:00:00';
	$state['recorded_events']          = [];
	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);

	// A marker older than the fixed marker horizon may be retired. Raising
	// audit retention still cannot replay it because the high-water replay
	// floor wins.
	$state['state_rows']    = [];
	$historical_epoch       = $stable_epoch - 86400;
	$state['user_log_rows'] = [[
		'username'     => 'historical',
		'user_id'      => 71,
		'result'       => 0,
		'ip'           => '192.0.2.71',
		'time'         => '2026-08-26 18:00:00',
		'source_epoch' => $historical_epoch,
	]];
	audit_test_set_config_option('audit_retention', '365');
	audit_poll_user_log();
	expect($state['recorded_events'])->toBe([]);
	$last_fetch = end($state['fetches']);
	expect(is_array($last_fetch) ? ($last_fetch['params'][0] ?? null) : null)->toBe($stable_epoch - 300);
});

it('detects a global failed-login volume anomaly with identity counts and throttling', function () {
	$state = &audit_auth_test_environment();

	// Below threshold: no emit.
	$state['failed_metrics'] = ['failed_attempts' => 9, 'distinct_usernames' => 9, 'distinct_ips' => 9];
	audit_detect_failed_login_volume();
	expect($state['recorded_events'])->toBe([]);

	// Exactly at threshold: emit.
	$state['failed_metrics'] = ['failed_attempts' => 10, 'distinct_usernames' => 7, 'distinct_ips' => 4];
	audit_detect_failed_login_volume();
	expect($state['recorded_events'])->toHaveCount(1);
	expect($GLOBALS['__test_config_options']['audit_brute_force_last_alert'] ?? '')->not->toBe('');
	expect($state['recorded_events'][0]['params'][12])->toBe('cacti.auth.failed_login_volume_anomaly');
	expect($state['recorded_events'][0]['params'][14])->toBe('critical');
	expect($state['recorded_events'][0]['params'][17])->toBe('global');
	$anomaly_details = json_decode($state['recorded_events'][0]['params'][24], true);
	expect($anomaly_details['scope'])->toBe('global');
	expect($anomaly_details['distinct_usernames'])->toBe(7);
	expect($anomaly_details['distinct_ips'])->toBe(4);

	// Within window: throttled (atomic UPDATE claims nothing).
	$state['failed_metrics']  = ['failed_attempts' => 12, 'distinct_usernames' => 8, 'distinct_ips' => 5];
	$state['recorded_events'] = [];
	audit_detect_failed_login_volume();
	expect($state['recorded_events'])->toBe([]);

	// Failed audit insert releases the slot.
	$state2 = &audit_auth_test_environment();
	audit_test_set_config_option('audit_brute_force_last_alert', '');
	$state2['failed_metrics'] = ['failed_attempts' => 10, 'distinct_usernames' => 2, 'distinct_ips' => 1];
	$state2['insert_fails']   = true;
	audit_detect_failed_login_volume();
	expect($GLOBALS['__test_config_options']['audit_brute_force_last_alert'] ?? '')->toBe('');

	// Disabled must not emit.
	$state3 = &audit_auth_test_environment();
	audit_test_set_config_option('audit_brute_force_enabled', 'off');
	$state3['failed_metrics'] = ['failed_attempts' => 50, 'distinct_usernames' => 40, 'distinct_ips' => 30];
	audit_detect_failed_login_volume();
	expect($state3['recorded_events'])->toBe([]);
});

it('records a denied-access event and redacts the referer', function () {
	$state = &audit_auth_test_environment();

	$_SESSION['sess_user_id'] = 5;
	$_SERVER['SCRIPT_NAME']   = '/cacti/host.php';
	$_SERVER['HTTP_REFERER']  = 'https://cacti.example.com/reset/secret-path?token=secret&reset_hash=abc123';

	audit_access_denied();
	expect($state['recorded_events'])->toHaveCount(1);
	expect($state['recorded_events'][0]['params'][12])->toBe('cacti.auth.authorization.denied');
	$details_json = $state['recorded_events'][0]['params'][24];
	$details      = json_decode($details_json, true);
	expect($details['referer_origin'])->toBe('https://cacti.example.com');
	expect($details_json)->not->toContain('secret');
	expect($details_json)->not->toContain('abc123');

	// Disabled must not record.
	audit_test_set_config_option('audit_auth_log_enabled', 'off');
	$state['recorded_events'] = [];
	audit_access_denied();
	expect($state['recorded_events'])->toBe([]);
});

it('records logout events pre- and post-destroy, preserving the pre-existing event on upgrades', function () {
	$state = &audit_auth_test_environment();

	$_SESSION['sess_user_id'] = 5;
	$_REQUEST['action']       = 'user';

	audit_logout_pre_session_destroy();
	expect($state['recorded_events'])->toHaveCount(1);
	expect($state['recorded_events'][0]['params'][12])->toBe('authentication.logout');

	$state['recorded_events'] = [];
	audit_logout_post_session_destroy();
	expect($state['recorded_events'])->toHaveCount(1);
	$logout_params = audit_auth_test_last_event_params($state);
	expect($logout_params[12] ?? null)->toBe('authentication.logout.completed');
	expect($logout_params[1] ?? null)->toBe(5);

	// Empty stash: no record.
	$state['recorded_events'] = [];
	audit_logout_post_session_destroy();
	expect($state['recorded_events'])->toBe([]);

	// The pre-existing pre-destroy logout event remains available when the
	// new authentication-ingestion feature is disabled.
	audit_test_set_config_option('audit_auth_log_enabled', 'off');
	$state['recorded_events'] = [];
	audit_logout_pre_session_destroy();
	expect($state['recorded_events'])->toHaveCount(1);
});

it('no-ops late poller callbacks after audit_log has been removed', function () {
	$state = &audit_auth_test_environment();

	$state['log_exists'] = false;

	expect(audit_record_event('audit.test.after_uninstall'))->toBe(0);
	audit_finalize_request(123);
	audit_deliver_external_event(123);
	audit_retry_external_logs();
});

it('requires Audit Log Admin for unauthorized auth and syslog settings saves', function () {
	audit_auth_test_environment();

	$functions_source = audit_test_read_source('lib/audit.php');

	expect($functions_source)->toContain("'audit.configuration.denied'");
	expect($functions_source)->toContain("'audit.syslog.configuration.denied'");
	expect($functions_source)->toContain('audit_admin_required');

	expect(audit_settings_field_groups(['audit_enabled' => 'off', 'audit_retention' => '30']))
		->toBe(['syslog' => false, 'auth' => true]);
	expect(audit_settings_field_groups(['audit_log_external_path' => '/tmp/audit.log']))
		->toBe(['syslog' => false, 'auth' => true]);
	expect(audit_settings_field_groups(['audit_auth_log_enabled' => 'on', 'audit_user_log_batch_size' => '100']))
		->toBe(['syslog' => false, 'auth' => true]);
	expect(audit_settings_field_groups(['audit_syslog_enabled' => 'on']))
		->toBe(['syslog' => true, 'auth' => false]);
});

it('fails closed on guard, bounds, and database-failure branches', function () {
	$state = &audit_auth_test_environment();

	audit_test_set_config_option('audit_auth_log_last_state', 'off');
	$state['identity_ok'] = false;
	audit_poll_user_log();
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(0);

	foreach ([0, -1] as $invalid_insert_id) {
		audit_auth_test_environment();
		audit_test_mock_db('db_fetch_insert_id', '', $invalid_insert_id);
		expect(audit_record_event('audit.test.invalid_insert_id'))->toBe(0);
	}

	$state2 = &audit_auth_test_environment();
	audit_test_set_config_option('audit_auth_log_last_state', 'off');
	$state2['database_epoch'] = 0;
	audit_poll_user_log();
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(0);

	$state3 = &audit_auth_test_environment();
	audit_test_set_config_option('audit_enabled', 'off');
	audit_poll_user_log();
	expect($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('off');
	expect($state3['index_actions'])->toBe([]);
	audit_detect_failed_login_volume();
	audit_access_denied();
	expect($state3['recorded_events'])->toBe([]);
	audit_logout_post_session_destroy();

	$state4 = &audit_auth_test_environment();
	$state4['missing_tables'] = ['user_log'];
	audit_poll_user_log();
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(0);

	$state5 = &audit_auth_test_environment();
	$state5['fetch_fails'] = 'pending';
	audit_poll_user_log();
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(0);
	$state5['fetch_fails'] = 'new';
	audit_poll_user_log();
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(1);

	$state6 = &audit_auth_test_environment();
	$state6['user_log_rows'] = [
		['username' => 'claim-failure', 'user_id' => 60, 'result' => 1, 'ip' => '192.0.2.60', 'time' => audit_auth_test_recent_datetime('16:00:00')],
	];
	$state6['fail_sql'] = ['INSERT IGNORE INTO audit_user_log_state'];
	audit_poll_user_log();
	expect($state6['recorded_events'])->toBe([]);
	expect(count($GLOBALS['__test_logs']))->toBeGreaterThan(0);
	expect($GLOBALS['__test_config_options']['audit_user_log_watermark_epoch'])->toBe('0');

	$state7 = &audit_auth_test_environment();
	$finalize_epoch          = (int) strtotime('2026-07-25 16:01:00 UTC');
	$state7['user_log_rows'] = [
		['username' => 'claim-finalize', 'user_id' => 61, 'result' => 1, 'ip' => '192.0.2.61', 'time' => '2026-07-25 16:01:00', 'source_epoch' => $finalize_epoch],
	];
	$state7['state_rows'][audit_auth_test_source_key('claim-finalize', 61, $finalize_epoch)] = [
		'source_username' => 'claim-finalize', 'source_user_id' => 61, 'source_epoch' => $finalize_epoch,
		'source_time'     => $finalize_epoch, 'audit_id' => 0, 'retry_count' => 4,
		'processed_time'  => '2026-07-25 00:00:00',
	];
	$state7['retry_claims_ready'] = true;
	$state7['fail_sql']           = ['SET audit_id = ?'];
	audit_poll_user_log();
	// The event whose finalization failed is kept for whichever worker or
	// retry finalizes it, followed by the dropped-row warning
	expect($state7['recorded_events'])->toHaveCount(2)
		->and($state7['recorded_events'][0]['params'][12])->toBe('cacti.auth.login.credentials_accepted');
	$finalize_dropped_params = audit_auth_test_last_event_params($state7);
	expect($finalize_dropped_params[12] ?? null)->toBe('audit.authentication.ingestion.dropped');
	expect($state7['state_rows'])->toHaveCount(1);

	$state8 = &audit_auth_test_environment();
	audit_test_set_config_option('audit_brute_force_window_minutes', '0');
	audit_test_set_config_option('audit_brute_force_threshold', '0');
	audit_detect_failed_login_volume();
	audit_test_set_config_option('audit_brute_force_window_minutes', '1441');
	audit_test_set_config_option('audit_brute_force_threshold', '1001');
	$state8['failed_metrics'] = ['failed_attempts' => 999, 'distinct_usernames' => 1, 'distinct_ips' => 1];
	audit_detect_failed_login_volume();

	$state9 = &audit_auth_test_environment();
	audit_test_set_config_option('audit_brute_force_window_minutes', '5');
	audit_test_set_config_option('audit_brute_force_threshold', '10');
	$state9['failed_metrics'] = ['failed_attempts' => 10, 'distinct_usernames' => 1, 'distinct_ips' => 1];
	$state9['fail_sql']       = ['INSERT IGNORE INTO settings'];
	audit_detect_failed_login_volume();
	expect($state9['recorded_events'])->toBe([]);

	$state10 = &audit_auth_test_environment();
	$_SERVER['HTTP_REFERER'] = 'https://cacti.example.com:8443/private?token=secret';
	audit_access_denied();
	$port_params  = audit_auth_test_last_event_params($state10);
	$port_details = json_decode((string) ($port_params[24] ?? ''), true);
	expect(is_array($port_details) ? ($port_details['referer_origin'] ?? null) : null)->toBe('https://cacti.example.com:8443');
});

/*
 * The off->on activation is held in Cacti's process registry when it admits
 * one holder across a database cluster, and in the named lock otherwise
 * (Cacti/plugin_syslog#502). Both keep the 5 second wait and give up for this
 * cycle while another poller holds the transition.
 */

/** @return array<int, string> The named lock statements this test issued. */
function audit_auth_test_named_locks(): array {
	return array_values(array_map(
		fn (array $call): string => $call['sql'],
		array_filter($GLOBALS['__test_db_calls'], fn (array $call): bool => str_contains($call['sql'], '_LOCK('))
	));
}

/** Leave activation pending and run one poll, returning any exception message. */
function audit_auth_test_activate(string $outcome = 'success'): ?string {
	audit_test_set_config_option('audit_auth_log_last_state', 'off');

	if ($outcome === 'exception') {
		audit_test_mock_db('db_fetch_cell_prepared', 'SELECT UNIX_TIMESTAMP()', fn () => throw new RuntimeException('clock read failed'));
	} elseif ($outcome === 'failure') {
		audit_test_mock_db('db_fetch_cell_prepared', 'SELECT UNIX_TIMESTAMP()', 0);
	} elseif ($outcome === 'already on') {
		// Another poller completed the transition while this one waited.
		audit_test_mock_db('db_fetch_cell_prepared', 'SELECT UNIX_TIMESTAMP()', fn () => throw new LogicException('activated twice'));
		$GLOBALS['__test_processes']['results'] = [function (): bool {
			audit_test_set_config_option('audit_auth_log_last_state', 'on');

			return true;
		}];
		audit_test_mock_db('db_fetch_cell', 'GET_LOCK', function (): int {
			audit_test_set_config_option('audit_auth_log_last_state', 'on');

			return 1;
		});
	}

	try {
		audit_poll_user_log();
	} catch (RuntimeException $error) {
		return $error->getMessage();
	}

	return null;
}

$activation_outcomes = [
	'success'    => ['success', null, 'on'],
	'already on' => ['already on', null, 'on'],
	'failure'    => ['failure', null, 'off'],
	'exception'  => ['exception', 'clock read failed', 'off'],
];

describe('auth log activation lock', function () use ($activation_outcomes) {
	afterEach(function () {
		audit_test_reset_db_mocks();
	});

	it('holds the transition in the process registry and releases it', function (string $outcome, ?string $error, string $state) {
		audit_auth_test_environment();
		audit_test_task_registry();

		expect(audit_auth_test_activate($outcome))->toBe($error)
			->and($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe($state)
			->and(audit_auth_test_named_locks())->toBe([])
			->and($GLOBALS['__test_processes']['registered'])->toBe([['audit', 'auth_log_activation', 0, getmypid(), 30]])
			->and(audit_test_task_releases())->toBe([[41, 'audit', 'auth_log_activation', 0]]);
	})->with($activation_outcomes);

	it('waits 5 seconds and retries next cycle while another poller holds the registry task', function () {
		audit_auth_test_environment();
		audit_test_task_registry([false]);

		expect(audit_auth_test_activate())->toBeNull()
			->and($GLOBALS['__test_processes']['now'] - 1000.0)->toBe(5.0)
			->and($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('off')
			->and($GLOBALS['__test_config_options']['audit_user_log_activation_epoch'])->toBe('0')
			->and(audit_auth_test_named_locks())->toBe([])
			->and(audit_test_task_releases())->toBe([]);
	});

	it('keeps the named lock without a cluster-safe registry and releases it', function (string $outcome, ?string $error, string $state) {
		audit_auth_test_environment();

		expect(audit_auth_test_activate($outcome))->toBe($error)
			->and($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe($state)
			->and(audit_auth_test_named_locks())->toBe([
				"SELECT GET_LOCK('audit_auth_log_activation', 5)",
				"SELECT RELEASE_LOCK('audit_auth_log_activation')",
			])
			->and($GLOBALS['__test_processes']['registered'])->toBe([])
			->and(audit_test_task_releases())->toBe([]);
	})->with($activation_outcomes);

	it('retries next cycle while another poller holds the named lock', function () {
		audit_auth_test_environment();
		audit_test_mock_db('db_fetch_cell', 'GET_LOCK', 0);

		expect(audit_auth_test_activate())->toBeNull()
			->and($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('off')
			->and(audit_auth_test_named_locks())->toBe(["SELECT GET_LOCK('audit_auth_log_activation', 5)"]);
	});

	// A failed epoch write must leave the claim unfinished, not publish an activation over an old floor.
	it('does not publish activation when an epoch write fails, and retries next cycle', function () {
		$state = &audit_auth_test_environment();
		audit_test_task_registry();
		audit_test_set_config_option('audit_auth_log_last_state', 'off');
		audit_test_set_config_option('audit_user_log_activation_epoch', '5');

		$failing = true;
		audit_test_mock_db('db_execute_prepared', 'GREATEST(', function (string $sql, array $params) use (&$failing): bool {
			if ($failing && $params[0] === 'audit_user_log_activation_epoch') {
				return false;
			}

			return audit_test_settings_update($sql, $params);
		});

		audit_poll_user_log();

		expect($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toStartWith('activating:')
			->and($GLOBALS['__test_config_options']['audit_user_log_activation_epoch'])->toBe('5')
			->and($state['recorded_events'])->toHaveCount(1);

		$failing = false;
		audit_poll_user_log();

		expect($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('on')
			->and($GLOBALS['__test_config_options']['audit_user_log_activation_epoch'])->not->toBe('5');
	});

	// A holder paused after its claim must not undo a successor's activation when it resumes.
	it('keeps a successor activation when a paused holder resumes after its claim', function () {
		$state = &audit_auth_test_environment();
		audit_test_task_registry();
		audit_test_set_config_option('audit_auth_log_last_state', 'off');

		$successor = time() + 100;
		$paused    = false;

		audit_test_mock_db('db_execute_prepared', 'AND value = ?', function (string $sql, array $params) use (&$paused, $successor): bool {
			audit_test_settings_update($sql, $params);

			if (!$paused) {
				// While this holder is paused its lease expires; a successor claims and publishes newer epochs.
				$paused = true;
				audit_test_set_config_option('audit_auth_log_last_state', 'on');
				audit_test_set_config_option('audit_user_log_watermark_epoch', (string) ($successor + 50));
				audit_test_set_config_option('audit_user_log_activation_epoch', (string) $successor);
			}

			return true;
		});

		audit_poll_user_log();

		expect($paused)->toBeTrue()
			->and($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('on')
			->and($GLOBALS['__test_config_options']['audit_user_log_watermark_epoch'])->toBe((string) ($successor + 50))
			->and($GLOBALS['__test_config_options']['audit_user_log_activation_epoch'])->toBe((string) $successor)
			->and($state['recorded_events'])->toBe([]);
	});

	it('never claims an epoch older than the abandoned claim it replaces', function () {
		audit_auth_test_environment();
		audit_test_task_registry();

		$abandoned = time() + 1000;
		audit_test_set_config_option('audit_auth_log_last_state', 'activating:' . $abandoned);

		audit_poll_user_log();

		expect($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('on')
			->and($GLOBALS['__test_config_options']['audit_user_log_activation_epoch'])->toBe((string) $abandoned);
	});

	// A holder that stopped between claiming and publishing must not leave an old watermark in force.
	it('redoes an unfinished activation claim instead of ingesting from an old watermark', function () {
		$state = &audit_auth_test_environment();
		audit_test_task_registry();
		audit_test_set_config_option('audit_auth_log_last_state', 'activating:123');
		audit_test_set_config_option('audit_user_log_watermark_epoch', '5');
		audit_test_set_config_option('audit_user_log_activation_epoch', '5');

		audit_poll_user_log();

		$epoch = $GLOBALS['__test_config_options']['audit_user_log_activation_epoch'];

		expect($GLOBALS['__test_config_options']['audit_auth_log_last_state'])->toBe('on')
			->and($epoch)->not->toBe('5')
			->and($GLOBALS['__test_config_options']['audit_user_log_watermark_epoch'])->toBe($epoch)
			->and($state['recorded_events'])->toBe([]);
	});

	// The lock can expire while its holder stalls; a successor that published meanwhile must keep its watermark.
	it('publishes nothing when a successor activated while this holder stalled', function () {
		audit_auth_test_environment();
		audit_test_task_registry();
		audit_test_mock_db('db_execute_prepared', 'UPDATE settings', function (): bool {
			audit_test_set_config_option('audit_auth_log_last_state', 'on');
			audit_test_set_config_option('audit_user_log_watermark_epoch', '777');
			audit_test_set_config_option('audit_user_log_activation_epoch', '777');
			audit_test_set_affected_rows(0);

			return true;
		});

		expect(audit_auth_test_activate())->toBeNull()
			->and($GLOBALS['__test_config_options']['audit_user_log_watermark_epoch'])->toBe('777')
			->and($GLOBALS['__test_config_options']['audit_user_log_activation_epoch'])->toBe('777')
			->and(audit_test_task_releases())->toBe([[41, 'audit', 'auth_log_activation', 0]]);
	});
});
it('keeps the poll batch between 1 and 5000 rows and retention at 90 days when unset', function (string $configured, string $limit) {
	audit_auth_test_environment();

	audit_test_set_config_option('audit_user_log_batch_size', $configured);
	audit_test_set_config_option('audit_retention', '0');

	audit_poll_user_log();

	$pending = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'WHERE auls.audit_id = 0')));
	$new     = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'WHERE ul.time > FROM_UNIXTIME(?)')));

	expect($pending[0]['sql'])->toContain('LIMIT ' . $limit)
		->and((int) $new[0]['params'][0])->toBeGreaterThanOrEqual(time() - 91 * 86400)
		->and((int) $new[0]['params'][0])->toBeLessThanOrEqual(time() - 89 * 86400);
})->with([
	'no batch size'  => ['0', '500'],
	'too large'      => ['9999', '2500'],
]);

it('reports ingestion unavailable while the audit_user_log_state table is missing', function () {
	$state = &audit_auth_test_environment();

	$state['missing_tables'] = ['audit_user_log_state'];

	audit_poll_user_log();

	expect(implode("\n", $GLOBALS['__test_logs']))->toContain('audit_user_log_state_missing');
});
