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

/**
 * Ensure poller_output_boost_processes has the run_id/child_id shape. Git-following 1.2.x
 * installs can already be stamped 1.2.32 without ever running an upgrade file that adds those
 * columns. Used as part of Cacti's lib functionality.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function boost_process_table_exists_uncached() {
	return (bool) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = ?', array('poller_output_boost_processes'));
}

/**
 * Handles the boost process column exists uncached. Used as part of Cacti's lib functionality.
 *
 * @param mixed $column The column.
 *
 * @return bool True on success, false otherwise.
 */
function boost_process_column_exists_uncached($column) {
	if (!in_array($column, array('run_id', 'child_id'), true)) {
		return false;
	}

	return (bool) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = ?
		AND COLUMN_NAME = ?', array('poller_output_boost_processes', $column));
}

/**
 * Ensure Boost children can record one completion row per run and shard. Used as part of Cacti's
 * lib functionality.
 *
 * @param bool $repair_key The repair key.
 *
 * @return bool True on success, false otherwise.
 */
function boost_ensure_process_table($repair_key = false) {
	if (!db_table_exists('poller_output_boost_processes')) {
		if (db_execute("CREATE TABLE IF NOT EXISTS `poller_output_boost_processes` (
			`sock_int_value` bigint(20) unsigned NOT NULL auto_increment,
			`run_id` char(32) NOT NULL default '',
			`child_id` int(10) unsigned NOT NULL default '0',
			`status` varchar(255) default NULL,
			PRIMARY KEY (`sock_int_value`),
			UNIQUE KEY `run_child` (`run_id`, `child_id`))
			ENGINE=MEMORY") === false && !boost_process_table_exists_uncached()) {
			cacti_log('ERROR: Unable to create poller_output_boost_processes', true, 'BOOST');

			return false;
		}

		return true;
	}

	$needs_run_id   = !db_column_exists('poller_output_boost_processes', 'run_id');
	$needs_child_id = !db_column_exists('poller_output_boost_processes', 'child_id');
	$needs_key      = $repair_key && !db_index_exists('poller_output_boost_processes', 'run_child');

	if (!$needs_run_id && !$needs_child_id && !$needs_key) {
		return true;
	}

	if ($needs_run_id) {
		if (db_execute("ALTER TABLE poller_output_boost_processes ADD `run_id` char(32) NOT NULL default '' AFTER `sock_int_value`") === false &&
			!boost_process_column_exists_uncached('run_id')) {
			cacti_log('ERROR: Unable to add run_id to poller_output_boost_processes', true, 'BOOST');

			return false;
		}
	}

	if ($needs_child_id) {
		if (db_execute("ALTER TABLE poller_output_boost_processes ADD `child_id` int(10) unsigned NOT NULL default '0' AFTER `run_id`") === false &&
			!boost_process_column_exists_uncached('child_id')) {
			cacti_log('ERROR: Unable to add child_id to poller_output_boost_processes', true, 'BOOST');

			return false;
		}
	}

	if ($needs_key) {
		if (db_execute('TRUNCATE TABLE poller_output_boost_processes') === false) {
			cacti_log('ERROR: Unable to truncate poller_output_boost_processes before adding run_child', true, 'BOOST');

			return false;
		}

		if (db_execute('ALTER TABLE poller_output_boost_processes ADD UNIQUE KEY `run_child` (`run_id`, `child_id`)') === false &&
			!db_index_exists('poller_output_boost_processes', 'run_child')) {
			cacti_log('ERROR: Unable to add run_child key to poller_output_boost_processes', true, 'BOOST');

			return false;
		}
	}

	return true;
}

/**
 * Check failure-queue existence without the process-local schema cache.
 *
 * @return bool True when the table exists.
 */
function boost_failure_table_exists_uncached() {
	return (bool) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = ?', array('poller_output_boost_failures'));
}

/**
 * Ensure the bounded, coalescing Boost RRD failure queue exists.
 *
 * The table stores at most one latest complete RRDtool command per local data ID. It does not
 * retain an unbounded history of samples and is intentionally separate from archive ownership.
 *
 * @return bool True when the queue is available, false on database failure.
 */
function boost_ensure_failure_queue() {
	if (boost_failure_table_exists_uncached()) {
		return true;
	}

	$created = db_execute("CREATE TABLE IF NOT EXISTS `poller_output_boost_failures` (
		`local_data_id` int(10) unsigned NOT NULL,
		`generation` char(32) NOT NULL default '',
		`rrd_path` varchar(255) NOT NULL default '',
		`rrd_template` text NOT NULL,
		`update_values` mediumtext NOT NULL,
		`latest_sample` bigint(20) unsigned NOT NULL default '0',
		`sample_count` int(10) unsigned NOT NULL default '0',
		`retry_count` smallint(5) unsigned NOT NULL default '0',
		`first_failed` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`last_failed` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`next_retry` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`last_error` varchar(512) NOT NULL default '',
		PRIMARY KEY (`local_data_id`),
		KEY `next_retry` (`next_retry`))
		ENGINE=InnoDB ROW_FORMAT=Dynamic") !== false;

	if (!$created && !boost_failure_table_exists_uncached()) {
		cacti_log('ERROR: Boost could not create its bounded RRD failure queue.', true, 'BOOST');

		return false;
	}

	return true;
}

/**
 * Read a bounded integer Boost failure-recovery setting.
 *
 * @param string $name Settings-table option name.
 * @param int $default Default value when no positive value is configured.
 * @param int $maximum Hard safety ceiling.
 *
 * @return int Validated positive setting.
 */
function boost_failure_limit($name, $default, $maximum) {
	$value = (int) read_config_option($name);

	if ($value < 1) {
		$value = $default;
	}

	return min($maximum, $value);
}

/**
 * Load the bounded failure queue's local data IDs once for the current process.
 *
 * Healthy archive drains must not issue a point query after every acknowledged RRD write. The
 * queue is capped at 100,000 destinations, so retaining only its integer primary keys provides a
 * bounded negative lookup cache. A failed load is treated as an empty cache; stale retry rows are
 * safe because RRDtool rejects or skips updates older than the destination's last update.
 *
 * @return bool True when the queue IDs were loaded, false when cleanup must be deferred.
 */
function boost_load_failure_queue_id_cache() {
	global $boost_failure_queue_ids;

	if (isset($boost_failure_queue_ids)) {
		return true;
	}

	$boost_failure_queue_ids = array();

	if (!boost_ensure_failure_queue()) {
		return false;
	}

	$rows = db_fetch_assoc('SELECT local_data_id
		FROM poller_output_boost_failures
		LIMIT 100001');

	if (!is_array($rows)) {
		cacti_log('WARNING: Boost could not preload failure queue IDs; superseded retry cleanup is deferred.', true, 'BOOST');

		return false;
	}

	foreach($rows as $row) {
		$local_data_id = (int) $row['local_data_id'];

		if ($local_data_id > 0) {
			$boost_failure_queue_ids[$local_data_id] = true;
		}
	}

	return true;
}

/**
 * Return whether a queued retry may exist for a local data ID.
 *
 * @param int $local_data_id Local data ID identifying the target RRD.
 *
 * @return bool True when a point lookup is required.
 */
function boost_failure_queue_id_may_exist($local_data_id) {
	global $boost_failure_queue_ids;

	if (!boost_load_failure_queue_id_cache()) {
		return false;
	}

	return isset($boost_failure_queue_ids[(int) $local_data_id]);
}

/**
 * Keep a previously loaded failure-ID cache synchronized with queue mutations.
 *
 * Mutating the cache must not trigger its initial database load. Failure handling is already a
 * cold path, while the first successful write performs the single bounded preload.
 *
 * @param int $local_data_id Local data ID identifying the target RRD.
 * @param bool $present Whether the queue contains this ID after the mutation.
 *
 * @return void No value is returned.
 */
function boost_update_failure_queue_id_cache($local_data_id, $present) {
	global $boost_failure_queue_ids;

	if (!isset($boost_failure_queue_ids)) {
		return;
	}

	$local_data_id = (int) $local_data_id;

	if ($present) {
		$boost_failure_queue_ids[$local_data_id] = true;
	} else {
		unset($boost_failure_queue_ids[$local_data_id]);
	}
}

/**
 * Persist current failure-queue depth and oldest age for status pages and automation.
 *
 * @return void No value is returned.
 */
function boost_update_failure_status() {
	if (!boost_failure_table_exists_uncached()) {
		return;
	}

	$status = db_fetch_row('SELECT COUNT(*) AS queue_depth,
		COALESCE(UNIX_TIMESTAMP(MIN(first_failed)), 0) AS oldest_failure
		FROM poller_output_boost_failures');

	if (is_array($status)) {
		set_config_option('boost_failure_queue_depth', (int) $status['queue_depth']);
		set_config_option('boost_failure_queue_oldest', (int) $status['oldest_failure']);
	}
}

/**
 * Send a rate-limited administrator warning for persistent Boost data loss or retry state.
 * The interval, status and Reset of each are managed under Console > Configuration >
 * Admin Notifications.
 *
 * @param string $message Warning text.
 * @param bool $immediate Use the five-minute urgent notification instead of the one-day notification.
 *
 * @return void No value is returned.
 */
function boost_alert_failure_queue($message, $immediate = false) {
	$diagnostic = substr($message, 0, 512);

	/* Persist every new diagnostic even when email is rate limited. */
	if ((string) read_config_option('boost_failure_last_error') !== $diagnostic) {
		set_config_option('boost_failure_last_error', $diagnostic);
	}

	if ($immediate) {
		$send = debounce_run_notification('boost_failure:urgent', 300);
	} else {
		$send = debounce_run_notification('boost_failure:queue', 86400);
	}

	if ($send) {
		admin_email(__('Cacti System Warning'), $message);
	}
}

/**
 * Coalesce one failed RRDtool command into a bounded per-RRD recovery row.
 *
 * Newer complete commands replace older commands for the same local data ID. This deliberately
 * preserves only the latest failed state, not every historical sample; overwritten history is
 * counted as discarded by the caller and RRDtool's stale-update protection prevents an old retry
 * from overtaking a newer normal write.
 *
 * @param int $local_data_id Local data ID identifying the target RRD.
 * @param string $rrd_path Absolute RRD path.
 * @param string $rrd_template RRDtool update template.
 * @param string $update_values Complete RRDtool update values.
 * @param int $latest_sample Latest timestamp represented by the command.
 * @param int $sample_count Number of timestamp updates represented by the command.
 * @param string $error RRDtool error text.
 *
 * @return array{handled: bool, queued_samples: int, discarded_samples: int} Failure disposition.
 */
function boost_queue_rrd_failure($local_data_id, $rrd_path, $rrd_template, $update_values, $latest_sample, $sample_count, $error) {
	if (!boost_ensure_failure_queue()) {
		return array('handled' => false, 'queued_samples' => 0, 'discarded_samples' => 0);
	}

	$queue_lock = boost_acquire_failure_queue_lock();

	if ($queue_lock === false) {
		cacti_log('ERROR: Boost could not serialize a failure-queue mutation; the current archive will be retained.', true, 'BOOST');

		return array('handled' => false, 'queued_samples' => 0, 'discarded_samples' => 0);
	}

	try {
		return boost_queue_rrd_failure_locked(
			$local_data_id,
			$rrd_path,
			$rrd_template,
			$update_values,
			$latest_sample,
			$sample_count,
			$error
		);
	} finally {
		boost_release_failure_queue_lock($queue_lock);
	}
}

/**
 * Mutate the bounded per-RRD failure queue while the caller holds its global admission lock.
 *
 * @param int $local_data_id Local data ID identifying the target RRD.
 * @param string $rrd_path Absolute RRD path.
 * @param string $rrd_template RRDtool update template.
 * @param string $update_values Complete RRDtool update values.
 * @param int $latest_sample Latest timestamp represented by the command.
 * @param int $sample_count Number of timestamp updates represented by the command.
 * @param string $error RRDtool error text.
 *
 * @return array{handled: bool, queued_samples: int, discarded_samples: int} Failure disposition.
 */
function boost_queue_rrd_failure_locked($local_data_id, $rrd_path, $rrd_template, $update_values, $latest_sample, $sample_count, $error) {

	$local_data_id = (int) $local_data_id;
	$latest_sample = max(0, (int) $latest_sample);
	$sample_count  = max(1, (int) $sample_count);
	$max_records   = boost_failure_limit('boost_failure_queue_max_records', 10000, 100000);
	$existing      = db_fetch_row_prepared('SELECT latest_sample, sample_count
		FROM poller_output_boost_failures
		WHERE local_data_id = ?', array($local_data_id));

	if ($existing === false) {
		return array('handled' => false, 'queued_samples' => 0, 'discarded_samples' => 0);
	}

	$exists = cacti_sizeof($existing) > 0;

	if (!$exists) {
		$depth = db_fetch_cell('SELECT COUNT(*) FROM poller_output_boost_failures');

		if ($depth === false) {
			return array('handled' => false, 'queued_samples' => 0, 'discarded_samples' => 0);
		}

		$depth = (int) $depth;

		if ($depth >= $max_records) {
			$message = sprintf('WARNING: Boost failure queue reached its %d-RRD limit. The failed update for Local Data ID %d was explicitly discarded.',
				$max_records,
				$local_data_id);
			$alert = sprintf('WARNING: Boost failure queue reached its %d-RRD limit. Additional failed updates are being explicitly discarded.',
				$max_records);

			cacti_log($message, true, 'BOOST');
			boost_alert_failure_queue($alert, true);

			return array('handled' => true, 'queued_samples' => 0, 'discarded_samples' => $sample_count);
		}
	} elseif ($latest_sample < (int) $existing['latest_sample']) {
		cacti_log(sprintf('WARNING: Boost explicitly discarded %d stale failed sample update(s) for Local Data ID %d because a newer retry payload is already queued.',
			$sample_count,
			$local_data_id), true, 'BOOST');

		return array('handled' => true, 'queued_samples' => 0, 'discarded_samples' => $sample_count);
	}

	$generation = bin2hex(random_bytes(16));
	$discarded  = $exists ? (int) $existing['sample_count'] : 0;
	$queued = db_execute_prepared('INSERT INTO poller_output_boost_failures
		(local_data_id, generation, rrd_path, rrd_template, update_values, latest_sample,
		sample_count, retry_count, first_failed, last_failed, next_retry, last_error)
		VALUES (?, ?, ?, ?, ?, ?, ?, 0, NOW(), NOW(), NOW(), ?)
		ON DUPLICATE KEY UPDATE
		generation = IF(VALUES(latest_sample) >= latest_sample, VALUES(generation), generation),
		rrd_path = IF(VALUES(latest_sample) >= latest_sample, VALUES(rrd_path), rrd_path),
		rrd_template = IF(VALUES(latest_sample) >= latest_sample, VALUES(rrd_template), rrd_template),
		update_values = IF(VALUES(latest_sample) >= latest_sample, VALUES(update_values), update_values),
		sample_count = IF(VALUES(latest_sample) >= latest_sample, VALUES(sample_count), sample_count),
		retry_count = IF(VALUES(latest_sample) >= latest_sample, 0, retry_count),
		latest_sample = GREATEST(latest_sample, VALUES(latest_sample)),
		last_failed = NOW(),
		next_retry = IF(VALUES(latest_sample) >= latest_sample, NOW(), next_retry),
		last_error = VALUES(last_error)', array(
			$local_data_id,
			$generation,
			$rrd_path,
			$rrd_template,
			$update_values,
			$latest_sample,
			$sample_count,
			substr((string) $error, 0, 512),
		), false) !== false;

	if (!$queued) {
		return array('handled' => false, 'queued_samples' => 0, 'discarded_samples' => 0);
	}

	boost_update_failure_queue_id_cache($local_data_id, true);

	boost_update_failure_status();
	$depth = (int) read_config_option('boost_failure_queue_depth');

	if ($depth === 1) {
		boost_alert_failure_queue(__('WARNING: Boost queued an RRD write failure for automatic bounded retry.'), true);
	}

	if ($discarded > 0) {
		boost_alert_failure_queue(sprintf('WARNING: Boost explicitly discarded %d older failed sample update(s) while coalescing the bounded per-RRD retry queue.', $discarded));
	}

	return array('handled' => true, 'queued_samples' => $sample_count, 'discarded_samples' => $discarded);
}

/**
 * Acquire the admission lock that makes the configured failure-queue limit strict across workers.
 *
 * @param int $timeout Maximum seconds to wait.
 *
 * @return string|false Lock name on success, false on timeout.
 */
function boost_acquire_failure_queue_lock($timeout = 5) {
	$lock_name = 'boost.failure.queue';
	$locked    = db_fetch_cell_prepared('SELECT GET_LOCK(?, ?)', array($lock_name, max(0, (int) $timeout)));

	return $locked ? $lock_name : false;
}

/**
 * Release the global failure-queue admission lock.
 *
 * @param string|false $lock_name Lock returned by boost_acquire_failure_queue_lock().
 *
 * @return void No value is returned.
 */
function boost_release_failure_queue_lock($lock_name) {
	if ($lock_name !== false) {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($lock_name));
	}
}

/**
 * Refresh the configured RRDtool capability without downgrading it during a backend outage.
 *
 * Binary detection returns false when RRDtool is temporarily unavailable. Retaining the last
 * configured capability is essential for idempotent archive replay after recovery; otherwise a
 * repaired RRDtool 1.5+ backend can lose --skip-past-updates for its first recovery run.
 *
 * @return string Configured or newly detected RRDtool capability version.
 */
function boost_refresh_rrdtool_version() {
	$configured = get_rrdtool_version();
	$installed  = get_installed_rrdtool_version();

	if ($installed === false) {
		cacti_log('WARNING: Boost could not detect the RRDtool binary version; retaining the configured capability.', true, 'BOOST');

		return $configured;
	}

	if ($installed !== $configured) {
		boost_debug('NOTE: Updating stored RRDtool version to installed version ' . $installed);
		cacti_log('NOTE: Updating stored RRDtool version to installed version ' . $installed, true, 'BOOST');
		set_config_option('rrdtool_version', $installed);

		return get_rrdtool_version(true);
	}

	return $configured;
}

/**
 * Remove a queued retry that has been superseded by a newer acknowledged normal write.
 *
 * @param int $local_data_id Local data ID identifying the target RRD.
 * @param int $latest_sample Latest timestamp acknowledged by the normal write.
 *
 * @return int Number of older queued sample updates explicitly discarded.
 */
function boost_clear_superseded_rrd_failure($local_data_id, $latest_sample) {
	if ($latest_sample < 1 || !boost_failure_queue_id_may_exist($local_data_id)) {
		return 0;
	}

	$row = db_fetch_row_prepared('SELECT generation, sample_count
		FROM poller_output_boost_failures
		WHERE local_data_id = ?
		AND latest_sample <= ?', array((int) $local_data_id, (int) $latest_sample));

	if (!cacti_sizeof($row)) {
		return 0;
	}

	$deleted = db_execute_prepared('DELETE FROM poller_output_boost_failures
		WHERE local_data_id = ?
		AND generation = ?
		AND latest_sample <= ?', array(
			(int) $local_data_id,
			$row['generation'],
			(int) $latest_sample,
		), false);

	if ($deleted === false || db_affected_rows() < 1) {
		return 0;
	}

	boost_update_failure_queue_id_cache($local_data_id, false);

	boost_update_failure_status();

	return (int) $row['sample_count'];
}

/**
 * Acquire the cross-process lock shared by normal Boost writes and failure retries.
 *
 * @param string $rrd_path Actual RRD destination path.
 * @param int $timeout Maximum seconds to wait.
 *
 * @return string|false Lock name on success, false on timeout.
 */
function boost_acquire_rrd_path_lock($rrd_path, $timeout = 5) {
	$lock_name = 'boost.rrd.' . substr(hash('sha256', $rrd_path), 0, 54);
	$locked    = db_fetch_cell_prepared('SELECT GET_LOCK(?, ?)', array($lock_name, max(0, (int) $timeout)));

	return $locked ? $lock_name : false;
}

/**
 * Release a lock returned by boost_acquire_rrd_path_lock().
 *
 * @param string|false $lock_name Lock name, or false when acquisition failed.
 *
 * @return void No value is returned.
 */
function boost_release_rrd_path_lock($lock_name) {
	if ($lock_name !== false) {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($lock_name));
	}
}

/**
 * Acquire the lock that orders the poller's buffering decision and insert against Boost clearing
 * its system flag, while a disabled Boost drains what it buffered.
 *
 * @param int $timeout Maximum seconds to wait.
 *
 * @return string|false Lock name on success, false on timeout.
 */
function boost_acquire_disabled_drain_lock($timeout = 5) {
	$lock_name = 'boost.disabled.drain';
	$locked    = db_fetch_cell_prepared('SELECT GET_LOCK(?, ?)', array($lock_name, max(0, (int) $timeout)));

	return $locked ? $lock_name : false;
}

/**
 * Release a lock returned by boost_acquire_disabled_drain_lock().
 *
 * @param string|false $lock_name Lock name, or false when acquisition failed.
 *
 * @return void No value is returned.
 */
function boost_release_disabled_drain_lock($lock_name) {
	if ($lock_name !== false) {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($lock_name));
	}
}

/**
 * Acquire exclusive ownership of archive rotation, draining, and on-demand deletion.
 *
 * The lock is connection scoped, so an unexpected process exit releases it automatically. Live
 * collectors do not acquire this lock and continue inserting into poller_output_boost.
 *
 * @param int $timeout Maximum seconds to wait.
 *
 * @return string|false Lock name on success, false on timeout.
 */
function boost_acquire_archive_lifecycle_lock($timeout = 0) {
	$lock_name = 'boost.archive.lifecycle';
	$locked    = db_fetch_cell_prepared('SELECT GET_LOCK(?, ?)', array($lock_name, max(0, (int) $timeout)));

	return $locked ? $lock_name : false;
}

/**
 * Release exclusive archive lifecycle ownership.
 *
 * @param string|false $lock_name Lock returned by boost_acquire_archive_lifecycle_lock().
 *
 * @return void No value is returned.
 */
function boost_release_archive_lifecycle_lock($lock_name) {
	if ($lock_name !== false) {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($lock_name));
	}
}

/**
 * Verify that a queued retry still targets the data source's current RRD path.
 *
 * A data source can be removed, disabled, or repointed while its failed command waits. Replaying
 * that command into the old file would race normal writes to the new destination and retain stale
 * state. A disabled data source has a data_local row but no poller_item rows, so its queued samples
 * are stale too: they are discarded, not held until the data source is re-enabled. An aggregate
 * path query distinguishes an empty current path from a database error.
 *
 * @param int $local_data_id Local data ID recorded in the failure queue.
 * @param string $rrd_path RRD path recorded with the failed command.
 * @param string|null $reason Set to 'removed', 'disabled', or 'repointed' when the destination is
 *   stale, otherwise null.
 *
 * @return bool|null True when the destination is current, false when it is stale, or null when
 *   database state could not be verified.
 */
function boost_failure_retry_destination_is_current($local_data_id, $rrd_path, &$reason = null) {
	$reason = null;
	$exists = db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE id = ?',
		array((int) $local_data_id));

	if ($exists === false) {
		return null;
	}

	if ((int) $exists === 0) {
		$reason = 'removed';

		return false;
	}

	$current_path = db_fetch_cell_prepared('SELECT COALESCE(MAX(NULLIF(rrd_path, \'\')), \'\')
		FROM poller_item
		WHERE local_data_id = ?', array((int) $local_data_id));

	if ($current_path === false) {
		return null;
	}

	/* Stream data sources are fed by a receiver and never have poller items */
	if ((string) $current_path === '') {
		$stream = boost_get_stream_rrd_metadata(array($local_data_id));

		if ($stream === false) {
			return null;
		}

		if (isset($stream[(int) $local_data_id])) {
			$current_path = $stream[(int) $local_data_id]['rrd_path'];
		}
	}

	if ((string) $current_path === (string) $rrd_path) {
		return true;
	}

	/* data_local exists but nothing polls it: the data source is disabled or not polled */
	$reason = (string) $current_path === '' ? 'disabled' : 'repointed';

	return false;
}

/**
 * Return whether one RRDtool diagnostic is confined to a destination or payload.
 *
 * Known permanent errors remain visible and enter bounded per-RRD retry handling, but they must
 * not make a run of bad files look like a backend-wide outage. Ambiguous resource and permission
 * failures remain circuit inputs so a site-wide disk or mount failure stops after a bounded probe.
 *
 * @param string $error RRDtool diagnostic.
 *
 * @return bool True for a permanent or stale destination-specific failure.
 */
function boost_is_isolated_rrd_failure($error) {
	$error = strtolower((string) $error);
	$patterns = array(
		'not an rrd file',
		'while loading header',
		'illegal attempt to update',
		'unknown ds name',
		'unknown data source',
		'invalid rrd path',
		'invalid rrd update',
		'is not a simple integer or float',
		'expected data source',
	);

	foreach($patterns as $pattern) {
		if (strpos($error, $pattern) !== false) {
			return true;
		}
	}

	return false;
}

/**
 * Decide whether an ambiguous RRDtool failure window represents a backend-wide outage.
 *
 * @param int $successes Successful commands in the current worker or retry pass.
 * @param int $failures Ambiguous failures in the current worker or retry pass.
 * @param int $consecutive_failures Consecutive ambiguous failures since the last success or
 *   isolated destination failure.
 *
 * @return bool True when the caller must stop probing the backend.
 */
function boost_backend_failure_window_open($successes, $failures, $consecutive_failures) {
	return ((int) $successes === 0 && (int) $failures >= 8) ||
		(int) $consecutive_failures >= 32;
}

/**
 * Retry a bounded number of coalesced RRD failures with exponential backoff.
 *
 * Rows older than the configured age or beyond the retry limit are explicitly discarded and an
 * administrator warning is persisted and mailed. A generation-qualified delete prevents a retry
 * from erasing a newer failure recorded concurrently by normal Boost processing.
 *
 * @param mixed $rrdtool_pipe Acknowledged RRDtool worker or proxy connection.
 *
 * @return array{attempted: int, recovered: int, pending: int, discarded: int} Retry accounting.
 */
function boost_retry_rrd_failures(&$rrdtool_pipe) {
	$stats = array('attempted' => 0, 'recovered' => 0, 'pending' => 0, 'discarded' => 0);
	$stale_discarded = array('removed' => 0, 'disabled' => 0, 'repointed' => 0);
	$backend_successes = 0;
	$backend_failures = 0;
	$consecutive_backend_failures = 0;

	if (!boost_ensure_failure_queue()) {
		return $stats;
	}

	$budget      = boost_failure_limit('boost_failure_retry_budget', 100, 1000);
	$max_retries = boost_failure_limit('boost_failure_max_retries', 8, 100);
	$max_age     = boost_failure_limit('boost_failure_max_age_days', 7, 30) * 86400;
	$expired     = db_fetch_assoc_prepared('SELECT local_data_id, generation, sample_count
		FROM poller_output_boost_failures
		WHERE retry_count >= ?
		OR first_failed < FROM_UNIXTIME(?)
		LIMIT ' . $budget, array($max_retries, time() - $max_age));

	if (is_array($expired)) {
		foreach($expired as $row) {
			if (db_execute_prepared('DELETE FROM poller_output_boost_failures
				WHERE local_data_id = ? AND generation = ?',
				array($row['local_data_id'], $row['generation']), false) !== false && db_affected_rows() > 0) {
				$stats['discarded'] += (int) $row['sample_count'];
				boost_update_failure_queue_id_cache($row['local_data_id'], false);
			}
		}
	}

	if ($stats['discarded'] > 0) {
		$message = sprintf('WARNING: Boost explicitly discarded %d coalesced failed sample updates after reaching the retry age or attempt limit.',
			$stats['discarded']);

		cacti_log($message, true, 'BOOST');
		boost_alert_failure_queue($message, true);
	}

	$rows = db_fetch_assoc('SELECT *
		FROM poller_output_boost_failures
		WHERE next_retry <= NOW()
		ORDER BY next_retry, local_data_id
		LIMIT ' . $budget);

	if (is_array($rows)) {
		foreach($rows as $row) {
			$stats['attempted']++;
			$lock_name = boost_acquire_rrd_path_lock($row['rrd_path']);

			if ($lock_name === false) {
				continue;
			}

			$stale_reason = null;
			$destination_current = boost_failure_retry_destination_is_current(
				$row['local_data_id'],
				$row['rrd_path'],
				$stale_reason
			);

			if ($destination_current !== true) {
				boost_release_rrd_path_lock($lock_name);

				if ($destination_current === false &&
					db_execute_prepared('DELETE FROM poller_output_boost_failures
						WHERE local_data_id = ? AND generation = ?',
						array($row['local_data_id'], $row['generation']), false) !== false &&
					db_affected_rows() > 0) {
					$discarded = (int) $row['sample_count'];
					$stats['discarded'] += $discarded;

					if (!isset($stale_discarded[$stale_reason])) {
						$stale_reason = 'repointed';
					}

					$stale_discarded[$stale_reason] += $discarded;
					boost_update_failure_queue_id_cache($row['local_data_id'], false);
				}

				continue;
			}

			$values = $row['update_values'];
			$result = boost_rrdtool_function_update(
				(int) $row['local_data_id'],
				$row['rrd_path'],
				$row['rrd_template'],
				$values,
				$rrdtool_pipe
			);
			boost_release_rrd_path_lock($lock_name);

			if (trim((string) $result) === 'OK') {
				$backend_successes++;
				$consecutive_backend_failures = 0;

				if (db_execute_prepared('DELETE FROM poller_output_boost_failures
					WHERE local_data_id = ? AND generation = ?',
					array($row['local_data_id'], $row['generation']), false) !== false && db_affected_rows() > 0) {
					$stats['recovered'] += (int) $row['sample_count'];
					boost_update_failure_queue_id_cache($row['local_data_id'], false);
				}
			} else {
				$retry_count = (int) $row['retry_count'] + 1;
				$backoff     = min(3600, 60 * (2 ** min(6, $retry_count - 1)));

				db_execute_prepared('UPDATE poller_output_boost_failures
					SET retry_count = ?, last_failed = NOW(),
					next_retry = DATE_ADD(NOW(), INTERVAL ? SECOND), last_error = ?
					WHERE local_data_id = ? AND generation = ?', array(
						$retry_count,
						$backoff,
						substr((string) $result, 0, 512),
						$row['local_data_id'],
						$row['generation'],
					), false);

				if (boost_is_isolated_rrd_failure($result)) {
					$consecutive_backend_failures = 0;
				} else {
					$backend_failures++;
					$consecutive_backend_failures++;

					if (boost_backend_failure_window_open(
						$backend_successes,
						$backend_failures,
						$consecutive_backend_failures
					)) {
						$message = 'WARNING: Boost stopped automatic RRD failure retries after detecting a backend-wide outage; pending destinations remain queued.';
						cacti_log($message, true, 'BOOST');
						boost_alert_failure_queue($message, true);
						break;
					}
				}
			}
		}
	}

	$stale_messages = array(
		'removed'   => 'WARNING: Boost explicitly discarded %d queued failed sample updates because their data sources were removed.',
		'disabled'  => 'WARNING: Boost explicitly discarded %d queued failed sample updates because their data sources are disabled or no longer polled. Samples for disabled data sources are not held until they are re-enabled.',
		'repointed' => 'WARNING: Boost explicitly discarded %d queued failed sample updates because their data sources were moved to different RRD paths.',
	);

	foreach($stale_messages as $stale_reason => $stale_format) {
		if ($stale_discarded[$stale_reason] > 0) {
			$message = sprintf($stale_format, $stale_discarded[$stale_reason]);
			cacti_log($message, true, 'BOOST');
			boost_alert_failure_queue($message, true);
		}
	}

	boost_update_failure_status();
	$stats['pending'] = (int) read_config_option('boost_failure_queue_depth');

	return $stats;
}

/**
 * Performs a multicolumn sort of an array. Used as part of Cacti's lib functionality.
 *
 * @return array The sorted array.
 */
function boost_array_orderby() {
	$args = func_get_args();
	$data = array_shift($args);

	foreach ($args as $n => $field) {
		if (is_string($field)) {
			$tmp = array();

			foreach ($data as $key => $row) {
                $tmp[$key] = $row[$field];
			}

			$args[$n] = $tmp;
		}
	}

	$args[] = &$data;

	call_user_func_array('array_multisort', $args);

	return array_pop($args);
}

/**
 * Converts a file size in bytes to a human-readable format. This function takes a file size in
 * bytes and converts it to a more readable format, such as Bytes, KBytes, MBytes, or GBytes,
 * depending on the size. The output is localized using the `__` and `number_format_i18n`
 * functions for internationalization support. Used as part of Cacti's lib functionality.
 *
 * @param float|int $file_size The file size in bytes.
 * @param int $digits The number of decimal places to include in the formatted output.
 *
 * @return string A human-readable string representing the file size in the appropriate unit.
 */
function boost_file_size_display($file_size, $digits = 2) {
	if ($file_size > 1024) {
		$file_size = $file_size / 1024;

		if ($file_size > 1024) {
			$file_size = $file_size / 1024;

			if ($file_size > 1024) {
				$file_size = $file_size / 1024;
				return __('%s GBytes', number_format_i18n($file_size, $digits));
			} else {
				return __('%s MBytes', number_format_i18n($file_size, $digits));
			}
		} else {
			return __('%s KBytes', number_format_i18n($file_size, $digits));
		}
	} else {
		return __('%s Bytes', number_format_i18n($file_size, $digits));
	}
}

/**
 * Retrieves the total number of rows from the database tables that match specific naming
 * patterns. This function calculates the sum of rows from tables in the current database schema
 * where the table names match either 'poller_output_boost_arch_%' or 'poller_output_boost'. Used
 * as part of Cacti's lib functionality.
 *
 * @param int $stop_after The stop after.
 *
 * @return int The total number of rows from the matching tables.
 */
function boost_get_total_rows($stop_after = 0) {
	$tables = db_fetch_assoc("SELECT TABLE_NAME
		FROM information_schema.tables
		WHERE table_schema = SCHEMA()
		AND (table_name LIKE 'poller_output_boost_arch_%'
		OR table_name = 'poller_output_boost')");
	$rows = 0;
	$stop_after = max(0, (int) $stop_after);

	if (!is_array($tables)) {
		return 0;
	}

	foreach($tables as $table) {
		$table_name = $table['TABLE_NAME'];

		if ($table_name === 'poller_output_boost' || boost_is_valid_archive_table($table_name)) {
			if ($stop_after > 0) {
				$remaining = max(1, $stop_after - $rows + 1);
				$rows += (int) db_fetch_cell("SELECT COUNT(*)
					FROM (SELECT 1 FROM `$table_name` LIMIT $remaining) AS boost_rows");
			} else {
				$rows += (int) db_fetch_cell("SELECT COUNT(*) FROM `$table_name`");
			}

			if ($stop_after > 0 && $rows > $stop_after) {
				break;
			}
		}
	}

	return $rows;
}

/**
 * Custom error handler for the application. This function handles errors based on the
 * application's logging verbosity level. It logs detailed error information to the Cacti log if
 * the verbosity level is set to debug. Certain non-critical errors are ignored to reduce noise in
 * the logs. Used as part of Cacti's lib functionality.
 *
 * @param int $errno The level of the error raised.
 * @param string $errmsg The error message.
 * @param string $filename The filename where the error was raised.
 * @param int $linenum The line number where the error was raised.
 * @param array $vars An array of variables that existed in the scope the error was triggered in.
 *
 * @return bool Bool.
 */
function boost_error_handler($errno, $errmsg, $filename, $linenum, $vars = []) {
	if (read_config_option('log_verbosity') >= POLLER_VERBOSITY_DEBUG) {
		/* define all error types */
		$errortype = array(
			E_ERROR             => 'Error',
			E_WARNING           => 'Warning',
			E_PARSE             => 'Parsing Error',
			E_NOTICE            => 'Notice',
			E_CORE_ERROR        => 'Core Error',
			E_CORE_WARNING      => 'Core Warning',
			E_COMPILE_ERROR     => 'Compile Error',
			E_COMPILE_WARNING   => 'Compile Warning',
			E_USER_ERROR        => 'User Error',
			E_USER_WARNING      => 'User Warning',
			E_USER_NOTICE       => 'User Notice'
		);

		/* E_STRICT was deprecated in PHP 8.4 and is never emitted on 8.4+ */
		if (version_compare(PHP_VERSION, '8.4', '<')) {
			$errortype[E_STRICT] = 'Runtime Notice';
		}

		if (defined('E_RECOVERABLE_ERROR')) {
			$errortype[E_RECOVERABLE_ERROR] = 'Catchable Fatal Error';
		}

		if (defined('E_DEPRECATED')) {
			$errortype[E_DEPRECATED] = 'Deprecated Warning';
		}

		/* create an error string for the log */
		$err = "ERRNO:'"  . $errno   . "' TYPE:'"    . ($errortype[$errno] ?? 'Unknown Error') .
			"' MESSAGE:'" . $errmsg  . "' IN FILE:'" . $filename .
			"' LINE NO:'" . $linenum . "'";

		// let's ignore some lesser issues
		if (substr_count($errmsg, 'date_default_timezone')) {
			return;
		}

		if (substr_count($errmsg, 'Only variables')) {
			return;
		}

		// log the error to the Cacti log
		cacti_log('PROGERR: ' . $err, false, 'BOOST');
	}

	return;
}

/**
 * Checks and ensures that the Boost RRD update system is correctly enabled. This function
 * verifies if either the `boost_rrd_update_enable` or `boost_rrd_update_system_enable`
 * configuration options are set to 'on'. If `boost_rrd_update_enable` is enabled but
 * `boost_rrd_update_system_enable` is not, it updates the database to enable the system-level
 * updates. If neither option is enabled, the function returns false. Error-handler ownership
 * remains with the caller that installed it. Used as part of Cacti's lib functionality.
 *
 * @return bool Returns true if the Boost RRD update system is correctly enabled, otherwise
 *   returns false.
 */
function boost_check_correct_enabled() {
	if ((read_config_option('boost_rrd_update_enable') == 'on') ||
		(read_config_option('boost_rrd_update_system_enable') == 'on')) {
		/* turn on the system level updates as that is what dictates "off" */
		if (read_config_option('boost_rrd_update_system_enable') != 'on') {
			db_execute("REPLACE INTO settings (name,value)
				VALUES ('boost_rrd_update_system_enable','on')");
		}
	} else {
		return false;
	}

	return true;
}

/**
 * Splits the stored Boost detail statistics into their named values, so a reader does not depend
 * on the order poller_boost.php writes them in. Used as part of Cacti's lib functionality.
 *
 * @param string $detail_stats The stats_detail_boost setting, space separated name:value pairs.
 *
 * @return array The values keyed by statistic name.
 */
function boost_parse_detail_stats($detail_stats) {
	$values = array();

	foreach (explode(' ', trim((string) $detail_stats)) as $pair) {
		$parts = explode(':', $pair, 2);

		if (count($parts) == 2 && $parts[0] != '') {
			$values[$parts[0]] = $parts[1];
		}
	}

	return $values;
}

/**
 * Writes a batch of pre-built poller_output_boost VALUE tuples, chunking on max_allowed_packet so
 * a single INSERT statement never exceeds it. Shared by cmd.php's boost_redirect writes and
 * boost_poller_on_demand() so the batched-insert logic and the duplicate-key handling live in
 * exactly one place. Duplicate (local_data_id, rrd_name, time) keys are ignored (first write
 * wins) rather than updated. In practice a collision here means the same already-collected sample
 * is being (re)written -- e.g. a batch retried after a partial failure, or two writers racing on
 * the same rounded second -- not two independently meaningful readings, since RRD only keeps one
 * value per timestamp regardless. This also matches the sibling poller_output insert, which this
 * table shadows and which has always used INSERT IGNORE.
 *
 * @param array $value_tuples Pre-built "(local_data_id,rrd_name,time,output)" VALUES tuples, e.g.
 *   "(1,'ds',NOW(),'1.23')".
 * @param mixed $conn DB connection to use, or false for the default.
 *
 * @return bool True only when every chunk was accepted by the database.
 */
function boost_flush_output_batch($value_tuples, $conn = false) {
	if (!cacti_sizeof($value_tuples)) {
		return true;
	}

	static $packet_limits = array();

	$conn_key = is_object($conn) ? cacti_object_hash($conn) : 'default';

	if (!isset($packet_limits[$conn_key])) {
		$row = db_fetch_row("SHOW VARIABLES LIKE 'max_allowed_packet'", true, $conn);
		$packet_limits[$conn_key] = !empty($row['Value']) ? (int) $row['Value'] : 1048576;
	}

	$sql_prefix = 'INSERT IGNORE INTO poller_output_boost (local_data_id, rrd_name, time, output) VALUES ';
	$overhead   = strlen($sql_prefix) + 1;
	$out_buffer = '';
	$out_length = 0;
	$rows       = 0;

	foreach ($value_tuples as $tuple) {
		$tuple_length = strlen($tuple);

		if ($out_length > 0 && ($out_length + $overhead + $tuple_length) > $packet_limits[$conn_key]) {
			try {
				$acknowledged = db_execute($sql_prefix . $out_buffer, true, $conn) !== false;
			} catch (Throwable $e) {
				$acknowledged = false;
			}

			if (!$acknowledged) {
				return false;
			} elseif (db_affected_rows($conn) < $rows) {
				cacti_log('WARNING: Boost staging ignored one or more duplicate sample keys.', false, 'BOOST');
			}

			$out_buffer = $tuple;
			$out_length = $tuple_length;
			$rows       = 1;
		} else {
			$out_buffer .= ($out_buffer != '' ? ',' : '') . $tuple;
			$out_length += $tuple_length + ($out_length > 0 ? 1 : 0);
			$rows++;
		}
	}

	if ($out_buffer != '') {
		try {
			$acknowledged = db_execute($sql_prefix . $out_buffer, true, $conn) !== false;
		} catch (Throwable $e) {
			$acknowledged = false;
		}

		if (!$acknowledged) {
			return false;
		} elseif (db_affected_rows($conn) < $rows) {
			cacti_log('WARNING: Boost staging ignored one or more duplicate sample keys.', false, 'BOOST');
		}
	}

	return true;
}

/**
 * Handles the boost validate poller ownership. Used as part of Cacti's lib functionality.
 *
 * @param mixed $results The results.
 * @param mixed $poller_id The poller ID.
 * @param bool $conn The conn.
 *
 * @return bool True on success, false otherwise.
 */
function boost_validate_poller_ownership($results, $poller_id, $conn = false) {
	$result_ids = array_map(function($result) {
		return (int) (isset($result['local_data_id']) ? $result['local_data_id'] : 0);
	}, $results);
	$local_data_ids = array_values(array_unique(array_filter($result_ids)));

	if (!cacti_sizeof($local_data_ids) || in_array(0, $result_ids, true)) {
		return false;
	}

	$assigned_ids = boost_poller_owned_local_data_ids($local_data_ids, $poller_id, $conn);

	if ($assigned_ids === false) {
		return false;
	}

	sort($assigned_ids);
	sort($local_data_ids);

	return $assigned_ids === $local_data_ids;
}

/**
 * Returns the Data Sources of a list that the Data Collector owns, either
 * through its poller items, or for a Stream Data Source, through its Device.
 *
 * @param array $local_data_ids The Data Source ids to check.
 * @param int   $poller_id      The Data Collector id.
 * @param mixed $conn           The database connection of the main Cacti server.
 *
 * @return array|false The owned Data Source ids, or false when they could not be read.
 */
function boost_poller_owned_local_data_ids($local_data_ids, $poller_id, $conn = false) {
	$assigned_ids = array();

	foreach (array_chunk($local_data_ids, 1000) as $chunk) {
		$placeholders = implode(',', array_fill(0, cacti_sizeof($chunk), '?'));
		$params       = array_merge(array($poller_id), $chunk);
		$assigned     = db_fetch_assoc_prepared("SELECT DISTINCT local_data_id
			FROM poller_item
			WHERE poller_id = ?
			AND local_data_id IN ($placeholders)", $params, true, $conn);

		if ($assigned === false) {
			return false;
		}

		$assigned_ids = array_merge($assigned_ids, array_map('intval', array_column($assigned, 'local_data_id')));
	}

	/* Stream data sources have no poller items, they belong to the poller of their Device */
	$unassigned = array_values(array_diff($local_data_ids, $assigned_ids));

	foreach (array_chunk($unassigned, 1000) as $chunk) {
		$placeholders = implode(',', array_fill(0, cacti_sizeof($chunk), '?'));
		$params       = array_merge(array($poller_id, DATA_INPUT_TYPE_STREAM, DATA_INPUT_TYPE_STREAM_QUERY), $chunk);
		$streamed     = db_fetch_assoc_prepared("SELECT DISTINCT dl.id AS local_data_id
			FROM data_local AS dl
			INNER JOIN host AS h
			ON h.id = dl.host_id
			INNER JOIN data_template_data AS dtd
			ON dtd.local_data_id = dl.id
			INNER JOIN data_input AS di
			ON di.id = dtd.data_input_id
			WHERE h.poller_id = ?
			AND di.type_id IN (?, ?)
			AND dl.id IN ($placeholders)", $params, true, $conn);

		if ($streamed === false) {
			return false;
		}

		$assigned_ids = array_merge($assigned_ids, array_map('intval', array_column($streamed, 'local_data_id')));
	}

	return $assigned_ids;
}

/**
 * Decides whether process_poller_output() writes the RRDfiles directly or leaves the samples to
 * Boost. While Boost is enabled, which a Remote Data Collector always treats it as, the
 * collectors already write every sample to poller_output_boost, so nothing is written here and
 * Boost owns the samples unless boost_check_correct_enabled() fails. When Boost was just turned
 * off on the Main Poller and its buffer or retry queue still holds samples, the samples are
 * copied to poller_output_boost so poller_boost.php writes them in order. Used as part of
 * Cacti's lib functionality.
 *
 * @param array &$results The poller_output rows being processed, each with 'local_data_id',
 *   'rrd_name', 'time' and 'output'. Emptied when the samples could not be handed to Boost, so
 *   the caller keeps them in poller_output for the next pass.
 *
 * @return bool True when the caller must update the RRDfiles itself, false when Boost owns the
 *   samples.
 */
function boost_poller_on_demand(&$results) {
	global $config;

	if (read_config_option('boost_rrd_update_enable') == 'on' || $config['poller_id'] > 1) {
		$previous_error_reporting = error_reporting();

		set_config_option('boost_rrd_update_enable', 'on');

		/* suppress warnings */
		if (defined('E_DEPRECATED')) {
			error_reporting(E_ALL ^ E_DEPRECATED);
		} else {
			error_reporting(E_ALL);
		}

		/* install the boost error handler */
		set_error_handler('boost_error_handler');

		if (boost_check_correct_enabled()) {
			$return_value = false;
		} else {
			$return_value = true;
		}

		/* restore original error handler */
		restore_error_handler();
		error_reporting($previous_error_reporting);

		return $return_value;
	} elseif ($config['poller_id'] == 1 && read_config_option('boost_rrd_update_system_enable') == 'on') {
		/**
		 * Boost was turned off with samples still buffered or queued for retry.  Keep buffering until
		 * poller_boost.php has written them, as an RRDfile that receives a newer sample first drops
		 * the older ones.  The lock keeps poller_boost.php from finding the buffer empty and clearing
		 * the system flag between this decision and the insert.
		 */
		$lock_name = boost_acquire_disabled_drain_lock();

		if ($lock_name === false) {
			cacti_log('WARNING: Boost could not lock the drain of a disabled Boost; samples stay in poller_output for a retry.', false, 'BOOST');

			$results = array();

			return false;
		}

		/**
		 * The archive lifecycle lock keeps Boost from rotating the live table between the table
		 * lookup and the row count.  Taken after the drain lock, the order poller_boost.php uses.
		 * When a Boost run holds it, an archive is being written, so keep buffering.
		 */
		$lifecycle_lock = boost_acquire_archive_lifecycle_lock(0);

		if ($lifecycle_lock !== false) {
			$drained = (boost_get_total_rows(1) == 0 && !boost_failure_queue_pending());

			boost_release_archive_lifecycle_lock($lifecycle_lock);

			if ($drained) {
				boost_release_disabled_drain_lock($lock_name);

				return true;
			}
		}

		$value_tuples = array();

		foreach ($results as $result) {
			$value_tuples[] = '(' . (int) $result['local_data_id'] . ', ' . db_qstr($result['rrd_name']) . ', ' . db_qstr($result['time']) . ', ' . db_qstr($result['output']) . ')';
		}

		if (!boost_flush_output_batch($value_tuples)) {
			/* neither write nor acknowledge them, so poller_output keeps the samples for the next pass */
			cacti_log('WARNING: Boost could not buffer samples while draining a disabled Boost; they stay in poller_output for a retry.', false, 'BOOST');

			$results = array();
		}

		boost_release_disabled_drain_lock($lock_name);

		return false;
	} else {
		return true;
	}
}

/**
 * Checks whether the Boost RRD failure queue still holds samples, due or not. Used as part of
 * Cacti's lib functionality.
 *
 * @return bool True when at least one queued retry remains.
 */
function boost_failure_queue_pending() {
	return boost_failure_table_exists_uncached() && (bool) db_fetch_cell('SELECT 1 FROM poller_output_boost_failures LIMIT 1');
}

/**
 * Checks the validity of the poller ID based on the storage location and connection type. This
 * function ensures that the poller ID is valid, particularly when running from a remote poller.
 * If the storage location is not set to RRDproxy and the connection type is 'online', the
 * function will return false for remote pollers (poller ID > 1). Used as part of Cacti's lib
 * functionality.
 *
 * @return bool Returns true if the poller ID is valid, otherwise false.
 */
function boost_poller_id_check() {
	global $config;

	$storage_location = read_config_option('storage_location');

	/* error out if running from a remote poller and the storage
	 * location is not the RRDproxy */
	if ($config['poller_id'] > 1) {
		if ($config['connection'] == 'online') {
			if ($storage_location == 0) {
				return false;
			} else {
				return true;
			}
		} else {
			return false;
		}
	}

	return true;
}

/**
 * Fetches and processes cache data for a given local data ID using the Boost plugin. This
 * function checks if the Boost plugin is enabled and properly configured. If so, it processes the
 * poller output for the specified local data ID and updates the RRD files. It also handles error
 * reporting and manages the RRDTool pipe resource. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The ID of the local data to process.
 * @param mixed $rrdtool_pipe An existing RRDTool pipe resource. If not provided, a new pipe will
 *   be initialized and closed within the function.
 *
 * @return false|null False when Boost is enabled but cannot run on this Data Collector, otherwise
 *   null. The rows are flushed, or retained for a later run, before RRDtool reads the file; the
 *   caller in rrdtool_function_fetch() does not use the result.
 */
function boost_fetch_cache_check($local_data_id, $rrdtool_pipe = false) {
	global $config;

	if (read_config_option('boost_rrd_update_enable') == 'on') {
		/* include poller processing routines */
		include_once($config['library_path'] . '/poller.php');

		/* check to see if boost can do its job */
		if (!boost_poller_id_check()) {
			return false;
		}

		$previous_error_reporting = error_reporting();

		/* suppress warnings */
		if (defined('E_DEPRECATED')) {
			error_reporting(E_ALL ^ E_DEPRECATED);
		} else {
			error_reporting(E_ALL);
		}

		/* install the boost error handler */
		set_error_handler('boost_error_handler');

		/* reuse the caller's pipe or RRDtool Proxy connection (an array) */
		if (!is_resource($rrdtool_pipe) && !is_array($rrdtool_pipe)) {
			$rrdtool_pipe = rrd_init(true, true);
			$close_pipe = true;
		} else {
			$close_pipe = false;
		}

		/* get the information to populate into the rrd files */
		if (boost_check_correct_enabled()) {
			boost_process_poller_output($local_data_id, $rrdtool_pipe);
		}

		/* restore original error handler */
		restore_error_handler();
		error_reporting($previous_error_reporting);

		/* close rrdtool */
		if ($close_pipe) {
			rrd_close($rrdtool_pipe);
		}
	}
}

/**
 * Determines whether a cached image should be returned based on the provided graph data array and
 * system configuration options. This function evaluates several conditions to decide if caching
 * is enabled and applicable: - If the graph data array contains 'export_csv' or
 * 'export_realtime', caching is disabled. - If the graph data array explicitly sets
 * 'disable_cache' to true, caching is disabled. - If the system configuration option
 * 'boost_png_cache_enable' is set to 'on' and the caching state is determined to be valid,
 * caching is enabled. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$graph_data_array Reference to the graph data array containing parameters that
 *   influence caching behavior.
 *
 * @return bool Returns true if a cached image should be returned, false otherwise.
 */
function boost_return_cached_image(&$graph_data_array) {
	if (isset($graph_data_array['export_csv'])) {
		return false;
	} elseif (isset($graph_data_array['export_realtime'])) {
		return false;
	} elseif (isset($graph_data_array['disable_cache']) && $graph_data_array['disable_cache'] == true) {
		return false;
	} elseif (read_config_option('boost_png_cache_enable') == 'on' && boost_determine_caching_state()) {
		return true;
	} else {
		return false;
	}
}

/**
 * Build an opaque cache name so graph identifiers and dimensions are not enumerable when an
 * administrator places the cache below a web root. Used as part of Cacti's lib functionality.
 *
 * @param string $cache_directory The cache directory.
 * @param int $local_graph_id The local graph ID.
 * @param mixed $rra_id The RRA ID.
 * @param int $timespan The timespan.
 * @param array $graph_data_array The graph data array.
 *
 * @return string The resulting string.
 */
function boost_graph_cache_filename($cache_directory, $local_graph_id, $rra_id, $timespan, $graph_data_array) {
	static $secret = null;

	if ($secret === null) {
		$secret = read_config_option('boost_png_cache_secret');

		if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/D', $secret)) {
			$candidate = bin2hex(random_bytes(32));
			db_execute_prepared('INSERT IGNORE INTO settings (name, value) VALUES (?, ?)', array('boost_png_cache_secret', $candidate));
			$secret = read_config_option('boost_png_cache_secret', true);

			if (!is_string($secret) || !preg_match('/^[a-f0-9]{64}$/D', $secret)) {
				$secret = $candidate;
				set_config_option('boost_png_cache_secret', $secret);
			}
		}
	}

	// the image differs by the theme it was drawn with and by that theme's
	// color mode, so both belong in the key
	$color_mode = '';

	if (isset($_COOKIE['CactiColorMode']) && in_array($_COOKIE['CactiColorMode'], array('dark', 'light', 'dark-dimmed'), true)) {
		$color_mode = $_COOKIE['CactiColorMode'];
	}

	$cache_key = serialize(array(
		'theme'          => cacti_validate_theme(isset($graph_data_array['graph_theme']) ? $graph_data_array['graph_theme'] : get_selected_theme()),
		'color_mode'     => $color_mode,
		'local_graph_id' => (int) $local_graph_id,
		'rra_id'         => (int) $rra_id,
		'timespan'       => (int) $timespan,
		'height'         => isset($graph_data_array['graph_height']) ? $graph_data_array['graph_height'] : null,
		'width'          => isset($graph_data_array['graph_width']) ? $graph_data_array['graph_width'] : null,
		'nolegend'       => isset($graph_data_array['graph_nolegend'])
	));

	return rtrim($cache_directory, '/\\') . DIRECTORY_SEPARATOR . hash_hmac('sha256', $cache_key, $secret) . '.png';
}

/**
 * Write a complete cache object and publish it with a same-directory rename. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $cache_file The cache file.
 * @param string $output The output.
 *
 * @return bool True on success, false otherwise.
 */
function boost_atomic_write_cache($cache_file, $output) {
	$temp_file = tempnam(dirname($cache_file), '.boost-');

	if ($temp_file === false) {
		cacti_log('ERROR: Boost could not create a temporary graph cache file.', false, 'BOOST');

		return false;
	}

	$fileptr = fopen($temp_file, 'wb');

	if ($fileptr === false) {
		@unlink($temp_file);
		cacti_log('ERROR: Boost could not open its temporary graph cache file.', false, 'BOOST');

		return false;
	}

	$length     = strlen($output);
	$written    = 0;
	$chunk_size = 1024 * 1024;

	while ($written < $length) {
		$chunk         = substr($output, $written, $chunk_size);
		$chunk_length  = strlen($chunk);
		$chunk_written = 0;

		while ($chunk_written < $chunk_length) {
			$result = fwrite($fileptr, substr($chunk, $chunk_written));

			if ($result === false || $result === 0) {
				fclose($fileptr);
				@unlink($temp_file);
				cacti_log('ERROR: Boost could not finish writing its graph cache file.', false, 'BOOST');

				return false;
			}

			$chunk_written += $result;
			$written       += $result;
		}
	}

	$flushed = fflush($fileptr);
	fclose($fileptr);
	if (!$flushed) {
		@unlink($temp_file);
		cacti_log('ERROR: Boost could not flush its graph cache file.', false, 'BOOST');

		return false;
	}

	if (!chmod($temp_file, 0640)) {
		/* tempnam() creates a stricter 0600 file, so publication remains safe. */
		cacti_log('WARNING: Boost could not set shared graph cache permissions; publishing with the existing stricter mode.', false, 'BOOST');
	}

	$published = @rename($temp_file, $cache_file);

	if (!$published && PHP_OS_FAMILY === 'Windows') {
		$published = boost_replace_cache_file_on_windows($temp_file, $cache_file);
	}

	if (!$published) {
		@unlink($temp_file);
		cacti_log('ERROR: Boost could not publish its graph cache file.', false, 'BOOST');

		return false;
	}

	return true;
}

/**
 * Replace an existing cache object after Windows rejects rename-over-existing. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $temp_file The temp file.
 * @param string $cache_file The cache file.
 *
 * @return bool True on success, false otherwise.
 */
function boost_replace_cache_file_on_windows($temp_file, $cache_file) {
	if (!is_file($temp_file) || !is_file($cache_file)) {
		return false;
	}

	$backup_file = tempnam(dirname($cache_file), '.boost-old-');

	if ($backup_file === false || !@unlink($backup_file) || !@rename($cache_file, $backup_file)) {
		return false;
	}

	if (@rename($temp_file, $cache_file)) {
		@unlink($backup_file);

		return true;
	}

	@rename($backup_file, $cache_file);

	return false;
}

/**
 * Checks the graph cache for a given graph and returns the cached image if valid. If the cache is
 * invalid or unavailable, it falls back to Cacti's graphing functions. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $local_graph_id The ID of the local graph to check.
 * @param mixed $rra_id The RRA ID associated with the graph.
 * @param mixed $rrdtool_pipe Optional RRDTool pipe for processing (default: null).
 * @param mixed &$graph_data_array Reference to an array containing graph data (default: empty array).
 * @param bool $return Whether to return the result (default: true).
 *
 * @return string|false Returns the cached image data if available and valid, or false otherwise.
 *
 * @throws Exception If there are issues with the cache directory or file operations.
 */
function boost_graph_cache_check($local_graph_id, $rra_id, $rrdtool_pipe, &$graph_data_array, $return = true) {
	global $config;

	/* SECURITY: Cast identifiers to integers to prevent path traversal */
	$local_graph_id = (int)$local_graph_id;
	$rra_id         = (int)$rra_id;

	/* include poller processing routines */
	include_once($config['library_path'] . '/poller.php');

	$previous_error_reporting = error_reporting();

	/* suppress warnings */
	if (defined('E_DEPRECATED')) {
		error_reporting(E_ALL ^ E_DEPRECATED);
	} else {
		error_reporting(E_ALL);
	}

	/* install the boost error handler */
	set_error_handler('boost_error_handler');

	/* check to see if boost can do its job */
	if (!boost_poller_id_check()) {
		restore_error_handler();
		error_reporting($previous_error_reporting);

		return false;
	}

	/* This is a realtime graph */
	if (isset($graph_data_array['export_realtime'])) {
		/* restore original error handler */
		restore_error_handler();
		error_reporting($previous_error_reporting);

		return false;
	}

	/* if we are just printing the rrd command return */
	if (isset($graph_data_array['print_source'])) {
		/* restore original error handler */
		restore_error_handler();
		error_reporting($previous_error_reporting);

		return false;
	}

	/* if we want to view the error message, then don't show the cache */
	if ((isset($graph_data_array['output_flag'])) &&
		($graph_data_array['output_flag'] == RRDTOOL_OUTPUT_STDERR || $graph_data_array['output_flag'] == RRDTOOL_OUTPUT_RETURN_STDERR)) {
		/* restore original error handler */
		restore_error_handler();
		error_reporting($previous_error_reporting);

		return false;
	}

	/* get the information to populate into the rrd files */
	if (boost_check_correct_enabled()) {
		/* before we make a graph, we need to check for rrd updates and perform them. */
		$local_data_ids = db_fetch_assoc_prepared('SELECT DISTINCT
			data_template_rrd.local_data_id
			FROM graph_templates_item
			INNER JOIN data_template_rrd
			ON (graph_templates_item.task_item_id = data_template_rrd.id)
			WHERE graph_templates_item.local_graph_id = ?
			AND data_template_rrd.local_data_id > 0', array($local_graph_id));

		/* first update the RRD files */
		if (cacti_sizeof($local_data_ids)) {
			$updates = 0;
			foreach($local_data_ids as $local_data_id) {
				/* count failures (-1) as updates too, so a sum cannot cancel a written data source */
				if (boost_process_poller_output($local_data_id['local_data_id'], $rrdtool_pipe) != 0) {
					$updates++;
				}
			}

			if ($updates) {
				/* restore original error handler */
				restore_error_handler();
				error_reporting($previous_error_reporting);

				return false;
			}
		}
	}

	if (isset($_SESSION['sess_current_timespan'])) {
		$timespan = $_SESSION['sess_current_timespan'];
	} else {
		$timespan = 0;
	}

	/* check the graph cache and use it if it is valid, otherwise turn over to
	 * cacti's graphing functions.
	 */
	if (boost_return_cached_image($graph_data_array)) {
		/* if timespan is greater than 1, it is a predefined, if it does not
		 * exist, it is the old fashioned MRTG type graph
		 */
		$cache_directory = read_config_option('boost_png_cache_directory');

		if ($cache_directory != '') {
			if (is_dir($cache_directory)) {
				if (is_writable($cache_directory)) {
					$cache_file = boost_graph_cache_filename($cache_directory, $local_graph_id, $rra_id, $timespan, $graph_data_array);

					if (file_exists($cache_file)) {
						$mod_time = filemtime($cache_file);
						$poller_interval = read_poller_interval();

						if (!isset($poller_interval)) {
							$poller_interval = '300';
						}

						if (($mod_time + $poller_interval) > time()) {
							if ($fileptr = fopen($cache_file, 'rb')) {
								$output = fread($fileptr, filesize($cache_file));
								fclose($fileptr);

								/* restore original error handler */
								restore_error_handler();
								error_reporting($previous_error_reporting);

								/* get access to the SNMP Cache of BOOST*/
								$mc = new MibCache('CACTI-BOOST-MIB');
								$mc->object('boostStatsTotalsImagesCacheReads')->count();
								$mc->object('boostStatsLastUpdate')->set( time() );

								return $output;
							} else {
								cacti_log("Attempting to open cache file '$cache_file' failed", false, 'BOOST', POLLER_VERBOSITY_DEBUG);
							}
						} else {
							cacti_log("Boost Cache PNG Expired.  Image '$cache_file' will be recreated", false, 'BOOST', POLLER_VERBOSITY_DEBUG);
						}
					}
				} else {
					cacti_log('ERROR: Boost Cache Directory is not writable!  Can not cache images', false, 'BOOST');
				}
			} else {
				cacti_log('ERROR: Boost Cache Directory does not exist! Can not cache images', false, 'BOOST');
			}
		} else {
			cacti_log('ERROR: Boost Cache Directory variable is not set! Can not cache images', false, 'BOOST');
		}
	}

	/* restore original error handler */
	restore_error_handler();
	error_reporting($previous_error_reporting);

	return false;
}

/**
 * Prepares the graph data array for processing by configuring error handling and determining the
 * caching state. This function temporarily suppresses warnings and installs a custom error
 * handler to manage errors during the preparation process. It also determines the caching state
 * and sets the default output flag for the graph data array if not already defined. Used as part
 * of Cacti's lib functionality.
 *
 * @param array $graph_data_array The graph data array to be prepared.
 *
 * @return array The prepared graph data array with any necessary modifications.
 */
function boost_prep_graph_array($graph_data_array) {
	$previous_error_reporting = error_reporting();

	/* suppress warnings */
	if (defined('E_DEPRECATED')) {
		error_reporting(E_ALL ^ E_DEPRECATED);
	} else {
		error_reporting(E_ALL);
	}

	/* install the boost error handler */
	set_error_handler('boost_error_handler');

	if (boost_determine_caching_state()) {
		if (!isset($graph_data_array['output_flag'])) {
			if (!isset($graph_data_array['print_source'])) {
				$graph_data_array['output_flag'] = RRDTOOL_OUTPUT_STDOUT;
			}
		}
	}

	/* restore original error handler */
	restore_error_handler();
	error_reporting($previous_error_reporting);

	return $graph_data_array;
}

/**
 * Handles the caching of graph images for the Cacti Boost plugin. This function checks if caching
 * is enabled and determines the caching state. If caching is valid, it generates a cache file
 * path based on various parameters such as graph ID, RRA ID, theme, timespan, and graph
 * dimensions. It then writes the graph image data to the cache file if the cache directory is
 * writable. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$output The graph image data to be cached.
 * @param int $local_graph_id The ID of the local graph.
 * @param int $rra_id The RRA (Round Robin Archive) ID.
 *
 * @return void No value is returned.
 *
 * @throws Exception If the cache directory is not writable, does not exist, or is not set.
 */
function boost_graph_set_file(&$output, $local_graph_id, $rra_id) {
	global $config, $boost_sock, $graph_data_array;

	/* SECURITY: Cast identifiers to integers to prevent path traversal */
	$local_graph_id = (int)$local_graph_id;
	$rra_id         = (int)$rra_id;

	/* get access to the SNMP Cache of BOOST*/
	$mc = new MibCache('CACTI-BOOST-MIB');

	$previous_error_reporting = error_reporting();

	/* suppress warnings */
	if (defined('E_DEPRECATED')) {
		error_reporting(E_ALL ^ E_DEPRECATED);
	} else {
		error_reporting(E_ALL);
	}

	/* install the boost error handler */
	set_error_handler('boost_error_handler');

	if (isset($_SESSION['sess_current_timespan'])) {
		$timespan = $_SESSION['sess_current_timespan'];
	} else {
		$timespan = 0;
	}

	/* check the graph cache and use it if it is valid, otherwise turn over to
	 * cacti's graphing functions.
	 */
	if ((read_config_option('boost_png_cache_enable')) && (boost_determine_caching_state())) {
		$cache_directory = read_config_option('boost_png_cache_directory');

		if ($cache_directory != '') {
			if (is_dir($cache_directory)) {
				$cache_file = boost_graph_cache_filename($cache_directory, $local_graph_id, $rra_id, $timespan, $graph_data_array);

				if (is_writable($cache_directory)) {
					/* if the cache file was created in a prior step, save it */
					if (strlen($output) > 10) {
						if (boost_atomic_write_cache($cache_file, $output)) {
							/* count the number of images that had to be cached */
							$mc->object('boostStatsTotalsImagesCacheWrites')->count();
							$mc->object('boostStatsLastUpdate')->set( time() );
						}
					}
				} else {
					cacti_log('ERROR: Boost Cache Directory is not writable!  Can not cache images', false, 'BOOST');
				}
			} else {
				cacti_log('ERROR: Boost Cache Directory does not exist! Can not cache images', false, 'BOOST');
			}
		} else {
			cacti_log('ERROR: Boost Cache Directory variable is not set! Can not cache images', false, 'BOOST');
		}
	}

	/* restore original error handler */
	restore_error_handler();
	error_reporting($previous_error_reporting);
}

/**
 * Allows you to time events in boost and provide stats. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $area A text string that determines what area is being measured.
 * @param int $type Either 'start' or 'end' to start or end the timing.
 *
 * @return void No value is returned.
 */
function boost_timer($area, $type) {
	global $boost_stats_log;

	/* get the time */
	$btime = microtime(true);

	if ($type == BOOST_TIMER_START) {
		$boost_stats_log[$area][BOOST_TIMER_START] = $btime;
	} elseif ($type == BOOST_TIMER_END) {
		if (isset($boost_stats_log[$area][BOOST_TIMER_START])) {
			if (!isset($boost_stats_log[$area][BOOST_TIMER_TOTAL])) {
				$boost_stats_log[$area][BOOST_TIMER_TOTAL] = 0;
				$boost_stats_log[$area][BOOST_TIMER_CYCLES] = 0;
			}
			$boost_stats_log[$area][BOOST_TIMER_TOTAL] += $btime - $boost_stats_log[$area][BOOST_TIMER_START];
			$boost_stats_log[$area][BOOST_TIMER_CYCLES]++;
			unset($boost_stats_log[$area][BOOST_TIMER_START]);
		}
	}
}

/**
 * Measures the overhead introduced by the `boost_timer` function. This function calculates the
 * time taken to execute a series of `boost_timer` start and end calls for a specified number of
 * iterations, defined by the `BOOST_TIMER_OVERHEAD_MULTIPLIER` constant. The measured overhead is
 * then returned as a floating-point value representing the elapsed time in seconds. Used as part
 * of Cacti's lib functionality.
 *
 * @return float The calculated overhead time in seconds.
 */
function boost_timer_get_overhead() {
	global $boost_stats_log;

	$start = microtime(true);
	$area = 'calibrate';
	for ($i = 0; $i < BOOST_TIMER_OVERHEAD_MULTIPLIER; $i++) {
		boost_timer($area, BOOST_TIMER_START);
		boost_timer($area, BOOST_TIMER_END);
	}
	unset($boost_stats_log[$area]);
	return (microtime(true) - $start);
}

/**
 * Returns current archive boost tables or false if no arch table is present currently. Used as
 * part of Cacti's lib functionality.
 *
 * @param mixed $table Candidate table name.
 *
 * @return bool True when the name is a well-formed boost archive table.
 */
function boost_is_valid_archive_table($table) {
	return is_string($table) && preg_match('/^poller_output_boost_arch_\d+$/D', $table) === 1;
}

/**
 * Check a dynamically rotated Boost table without db_table_exists()'s process cache.
 *
 * The master probes a candidate archive name before RENAME TABLE creates it. Reusing the cached
 * negative result would make that same table appear absent when its drain begins later in the
 * process.
 *
 * @param string $table Validated archive or interim table name.
 *
 * @return bool True when the table currently exists.
 */
function boost_dynamic_table_exists_uncached($table) {
	if (!is_string($table) ||
		preg_match('/^poller_output_boost_(?:arch_)?\d+$/D', $table) !== 1) {
		return false;
	}

	return (bool) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = ?', array($table));
}

/**
 * Compare validated Boost archive names by their numeric rotation sequence.
 *
 * Lexical ordering puts suffix 10 before suffix 2. Processing the numeric suffix first keeps
 * older samples ahead of newer archives without inspecting or globally sorting their rows.
 *
 * @param string $left First archive table name.
 * @param string $right Second archive table name.
 *
 * @return int Negative, zero, or positive according to oldest-first order.
 */
function boost_compare_archive_tables($left, $right) {
	$prefix = 'poller_output_boost_arch_';
	$left_sequence  = substr($left, strlen($prefix));
	$right_sequence = substr($right, strlen($prefix));

	if (strlen($left_sequence) !== strlen($right_sequence)) {
		return strlen($left_sequence) <=> strlen($right_sequence);
	}

	return strcmp($left_sequence, $right_sequence);
}

/**
 * Retrieves the names of the archive tables related to poller output boost. Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed $latest_table Optional. The name of the latest table to check if no other tables
 *   are found.
 *
 * @return mixed Returns an associative array of table names if found, where the keys and values
 *   are the table names. Returns false if no tables are found and the latest table is not provided
 *   or does not exist.
 */
function boost_get_arch_table_names($latest_table = '') {
	$tableData = db_fetch_assoc("SHOW tables LIKE 'poller_output_boost_arch%'");
	$tableNames = array();
	if (cacti_sizeof($tableData)) {
		foreach($tableData as $table) {
			$table = array_values($table);

			if (boost_is_valid_archive_table($table[0])) {
				$tableNames[$table[0]] = $table[0];
			} else {
				cacti_log('WARNING: Boost ignored an unexpected archive-like table name.', false, 'BOOST');
			}
		}
	}

	if (!cacti_sizeof($tableNames)) {
		$tableNames = array_rekey(
			db_fetch_assoc("SELECT TABLE_NAME AS name
				FROM information_schema.TABLES
				WHERE TABLE_SCHEMA = SCHEMA()
				AND TABLE_NAME LIKE 'poller_output_boost_arch_%'"),
			'name', 'name'
		);

		if (is_array($tableNames)) {
			$tableNames = array_filter($tableNames, 'boost_is_valid_archive_table');
		} else {
			$tableNames = array();
		}
	}

	if (!cacti_sizeof($tableNames)) {
		if (boost_is_valid_archive_table($latest_table) && boost_dynamic_table_exists_uncached($latest_table)) {
			$tableNames[$latest_table] = $latest_table;

			return $tableNames;
		} else {
			return false;
		}
	} else {
		uksort($tableNames, 'boost_compare_archive_tables');

		return $tableNames;
	}
}

/**
 * Cache unused data-source metadata within one bounded input page. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_data_id The local data ID.
 *
 * @return array An array of results.
 */
function boost_get_unused_data_source_names($local_data_id) {
	global $boost_unused_data_source_cache;

	$local_data_id = (int) $local_data_id;

	if ($local_data_id <= 0) {
		return array();
	}

	if (!isset($boost_unused_data_source_cache) || !is_array($boost_unused_data_source_cache)) {
		$boost_unused_data_source_cache = array();
	}

	if (!isset($boost_unused_data_source_cache[$local_data_id])) {
		$boost_unused_data_source_cache[$local_data_id] = array_rekey(
			db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
				FROM data_template_rrd AS dtr
				LEFT JOIN graph_templates_item AS gti
				ON dtr.id = gti.task_item_id
				WHERE dtr.local_data_id = ?
				AND gti.task_item_id IS NULL', array($local_data_id)),
			'data_source_name', 'data_source_name'
		);
	}

	return $boost_unused_data_source_cache[$local_data_id];
}

/**
 * Handles the boost get input field names. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The local data ID.
 * @param bool $templated Whether the data source is templated.
 *
 * @return array An array of results.
 */
function boost_get_input_field_names($local_data_id, $templated) {
	global $boost_input_field_cache;

	$local_data_id = (int) $local_data_id;
	$key           = $local_data_id . ':' . ($templated ? '1' : '0');

	if ($local_data_id <= 0) {
		return array();
	}

	if (!isset($boost_input_field_cache) || !is_array($boost_input_field_cache)) {
		$boost_input_field_cache = array();
	}

	if (!isset($boost_input_field_cache[$key])) {
		if ($templated) {
			$rows = db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dif.data_name
				FROM graph_templates_item AS gti
				INNER JOIN data_template_rrd AS dtr
				ON gti.task_item_id = dtr.id
				INNER JOIN data_input_fields AS dif
				ON dtr.data_input_field_id = dif.id
				WHERE dtr.local_data_id = ?', array($local_data_id));
		} else {
			$rows = db_fetch_assoc_prepared('SELECT DISTINCT dtr.data_source_name, dif.data_name
				FROM data_template_rrd AS dtr
				INNER JOIN data_input_fields AS dif
				ON dtr.data_input_field_id = dif.id
				WHERE dtr.local_data_id = ?', array($local_data_id));
		}

		$boost_input_field_cache[$key] = array_rekey($rows, 'data_name', 'data_source_name');
	}

	return $boost_input_field_cache[$key];
}

/**
 * WARNING - BULK BOOST HOT PATH. READ BEFORE MODIFYING.
 *
 * This is the Boost-side counterpart to process_poller_output() and processes
 * bulk poller output for RRD updates. Large installations exceed 2.5M poller_items
 * and several million data sources, so any inefficiency here scales directly into
 * poller slowdowns and database thrash. Future maintainers and AI assistants MUST,
 * when changing this function:
 *   - Perform the minimum number of database queries in this pass, and NEVER add
 *     a query inside the per-row loop over the result set.
 *   - Be cognizant of query shape: avoid large IN() lists (they have crashed some
 *     MariaDB/MySQL releases) and full-table scans in this path.
 *   - Avoid adding further loops over the result set; a single pass is the goal.
 *   - Cache field-name mappings statically, assuming the Data Template dictates
 *     the field names for every instance (data_template_id > 0). Non-templated
 *     (data_template_id == 0) manually created data sources are a rare exception,
 *     resolved per data source and cached.
 *
 * Grabs data from the 'poller_output' and 'poller_output_boost*' table and feeds to RRDtool for
 * processing. This function has been repurposed for a single local_data_id. In the past, it was
 * designed to handle one to many local_data_ids. The process works as follows: 1) Gather all the
 * rows for the local_data_id from the archive tables on archive table at a time. 2) Gather all
 * the rows from the main boost table 3) Delete those entries from all the aforementioned tables
 * 4) Merge the results together 5) Process the entire result set. Used as part of Cacti's lib
 * functionality.
 *
 * On-demand (WebUI) processing always wins over the scheduled Boost poller because a graph view
 * needs its data flushed immediately. No archive lifecycle or per-RRD file lock is taken here:
 * concurrent writes to the same RRD are safe because Boost passes --skip-past-updates to RRDtool
 * 1.5+, and older samples are ignored for pre-1.5 backends.
 *
 * @param int $local_data_id Local data ID to update.
 * @param mixed $rrdtool_pipe Optional RRDtool worker or proxy connection.
 *
 * @return int Number of handled rows, or -1 when processing fails.
 */
function boost_process_poller_output($local_data_id, $rrdtool_pipe = '') {
	global $config, $database_default, $boost_sock, $boost_timeout, $debug, $get_memory, $memory_used;

	$local_data_id = (int) $local_data_id;

	if ($local_data_id <= 0) {
		return -1;
	}

	boost_reset_rrd_metadata_page_cache();

	static $archive_table = false;
	static $warning_issued;

	cacti_system_zone_set();

	include_once($config['library_path'] . '/rrd.php');
	$previous_error_reporting = error_reporting();

	/* suppress warnings */
	if (defined('E_DEPRECATED')) {
		error_reporting(E_ALL ^ E_DEPRECATED);
	} else {
		error_reporting(E_ALL);
	}

	/* install the boost error handler */
	set_error_handler('boost_error_handler');


	$max_rows = (int) read_config_option('boost_rrd_update_max_records_per_select');

	if ($max_rows < 1) {
		$max_rows = 50000;
	}

	$archive_tables = boost_get_arch_table_names($archive_table);

	$results = array();

	/* avoid getting rows in the middle of poller run */
	$timestamp = db_fetch_cell('SELECT MIN(UNIX_TIMESTAMP(start_time))
		FROM poller_time
		WHERE end_time=\'0000-00-00\'');

	if (empty($timestamp)) {
		$timestamp = time() - 10;
	}

	$query_string        = '';
	$sql_params          = array();
	$locks               = false;
	$temp_table          = false;

	if (cacti_count($archive_tables)) {
		$temp_table = 'poller_output_boost_temp_' . $local_data_id . '_' . mt_rand();

		db_execute("CREATE TEMPORARY TABLE $temp_table LIKE poller_output_boost");

		foreach($archive_tables as $index => $table) {
			db_execute_prepared("INSERT IGNORE INTO $temp_table
				SELECT *
				FROM $table
				WHERE local_data_id = ?",
				array($local_data_id), false);
		}
	}

	if ($temp_table !== false) {
		db_execute_prepared("INSERT IGNORE INTO $temp_table
			SELECT *
			FROM poller_output_boost
			WHERE local_data_id = ?
			AND time < FROM_UNIXTIME(?)",
			array($local_data_id, $timestamp), false);

		$query_string = "SELECT po.local_data_id, dl.data_template_id,
			UNIX_TIMESTAMP(po.time) AS timestamp, po.rrd_name, po.output
			FROM $temp_table AS po
			INNER JOIN data_local AS dl
			ON po.local_data_id = dl.id
			WHERE po.local_data_id = ?
			AND po.time < FROM_UNIXTIME(?)
			ORDER BY time ASC, rrd_name ASC
			LIMIT " . ($max_rows + 1);
	} else {
		$query_string = 'SELECT po.local_data_id, dl.data_template_id,
			UNIX_TIMESTAMP(po.time) AS timestamp, po.rrd_name, po.output
			FROM poller_output_boost AS po
			INNER JOIN data_local AS dl
			ON po.local_data_id = dl.id
			WHERE po.local_data_id = ?
			AND po.time < FROM_UNIXTIME(?)
			ORDER BY time ASC, rrd_name ASC
			LIMIT ' . ($max_rows + 1);
	}

	$sql_params[] = $local_data_id;
	$sql_params[] = $timestamp;

	boost_timer('get_records', BOOST_TIMER_START);
	$results = db_fetch_assoc_prepared($query_string, $sql_params);
	boost_timer('get_records', BOOST_TIMER_END);

	$boost_results = cacti_sizeof($results);

	if ($temp_table !== false) {
		db_execute("DROP TEMPORARY TABLE $temp_table");
	}

	if (cacti_sizeof($results) > $max_rows) {
		cacti_log("WARNING: On-demand Boost processing for Local Data ID '$local_data_id' exceeded the $max_rows row request limit; rows were retained for scheduled processing.", false, 'BOOST');
		restore_error_handler();
		error_reporting($previous_error_reporting);

		return -1;
	}

	cacti_log('Local Data ID: ' . $local_data_id . ', Boost Results: ' . $boost_results, false, 'BOOST', POLLER_VERBOSITY_MEDIUM);
	$updates_ok = $results !== false;

	/* log memory */
	if ($get_memory) {
		$cur_memory = memory_get_usage();

		if ($cur_memory > $memory_used) {
			$memory_used = $cur_memory;
		}
	}

	if (cacti_sizeof($results)) {
		$rrdp_auto_close = false;

		if (!$rrdtool_pipe) {
			$rrdtool_pipe    = rrd_init(true, true);
			$rrdp_auto_close = true;
		}

		/* create an array keyed off of each .rrd file */
		$time           = -1;
		$outbuf         = '';
		$time_output    = '';
		$last_update    = -1;
		$multi_vals_set = false;
		$multi_fields   = array();

		$last_item = array(
			'local_data_id' => -1,
			'timestamp'     => -1,
			'rrd_name'      => ''
		);

		/* we are going to blow away all record if ok */
		$vals_in_buffer = 0;

		$upd_string_len = read_config_option('boost_rrd_update_string_length');

		/* initialize some variables */
		$rrd_tmpl     = '';
		$rrd_path     = '';
		$outlen       = 0;

		$path_template = boost_get_rrd_filename_and_template($local_data_id);

		if (cacti_sizeof($path_template)) {
			$rrd_path = $path_template['rrd_path'];
			$rrd_tmpl = $path_template['rrd_template'];
		} else {
			$rrd_path = db_fetch_cell_prepared('SELECT rrd_path
				FROM poller_item
				WHERE local_data_id = ?',
				array($local_data_id));
		}

		/* without a file, an update would report OK and the rows would be deleted unwritten */
		if ((string) $rrd_path === '') {
			cacti_log("WARNING: Boost could not resolve the RRD file of Local Data ID '$local_data_id'; its rows were retained.", false, 'BOOST');

			$updates_ok = false;
			$results    = array();
		}

		cacti_log('The RRDpath is ' . $rrd_path, false, 'BOOST', POLLER_VERBOSITY_MEDIUM);
		cacti_log('The RRDpath template is ' . $rrd_tmpl, false, 'BOOST', POLLER_VERBOSITY_MEDIUM);

		$unused_data_source_names = boost_get_unused_data_source_names($local_data_id);

		boost_timer('results_cycle', BOOST_TIMER_START);

		/* go through each poller_output_boost entries and process */
		foreach ($results as $item) {
			if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$item['rrd_name']])) {
				continue;
			}

			/**
			 * detect duplicate records, this should not happen,
			 * but adding just in case.
			 */
			if ($last_item['timestamp'] == $item['timestamp'] && $last_item['rrd_name'] == $item['rrd_name']) {
				cacti_log(sprintf('WARNING: Skipping %s:%s due to duplicate record...', $item['local_data_id'], $item['rrd_name']), false, 'BOOST');

				continue;
			}

			/* don't generate error messages if the RRD has already been updated */
			if ($item['timestamp'] <= $last_update && cacti_version_compare(get_rrdtool_version(), '1.5', '<')) {
				cacti_log("WARNING: Stale Poller Data Found! Item Time:'" . $item['timestamp'] . "', RRD Time:'" . $last_update . "' Ignoring Value!", false, 'BOOST', POLLER_VERBOSITY_HIGH);
				$value = 'DNP';
			} else {
				$value = trim($item['output']);
			}

			if ($time != $item['timestamp']) {
				if ($outlen > $upd_string_len && $vals_in_buffer > 0) {
					boost_timer('rrdupdate', BOOST_TIMER_START);
					$return_value = boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_tmpl, $outbuf, $rrdtool_pipe);
					boost_timer('rrdupdate', BOOST_TIMER_END);

					$outbuf         = '';
					$outlen         = 0;
					$vals_in_buffer = 0;

					/* check return status for delete operation */
					if (trim((string) $return_value) !== 'OK') {
						cacti_log("WARNING: RRD Update Warning '" . $return_value . "' for Local Data ID '$local_data_id'", false, 'BOOST');
						$updates_ok = false;
					}
				}

				/* a timestamp without a value makes RRDtool reject the whole update */
				$time_output = ' ' . $item['timestamp'];
				$time        = $item['timestamp'];
			}

			/* single one value output */
			if (strpos($value, 'DNP') !== false) {
				/* continue, bad time */
			} elseif ((is_numeric($value)) || ($value == 'U' && $item['rrd_name'] != '')) {
				$output      = $time_output . ':' . $value;
				$outbuf     .= $output;
				$outlen     += strlen($output);
				$time_output = '';
				$vals_in_buffer++;
			} elseif ((function_exists('is_hexadecimal')) && (is_hexadecimal($value))) {
				$output      = $time_output . ':' . hexdec($value);
				$outbuf     .= $output;
				$outlen     += strlen($output);
				$time_output = '';
				$vals_in_buffer++;
			} else {
				if (!$multi_vals_set) {
					if ($item['data_template_id'] > 0) {
						$rrd_field_names = boost_get_input_field_names($item['local_data_id'], true);
						$multi_unused    = boost_get_unused_data_source_names($item['local_data_id']);
					} else {
						$rrd_field_names = boost_get_input_field_names($item['local_data_id'], false);
						$multi_unused    = array();
					}
				}

				$multi_vals = array();

				if (strpos($value, ':') !== false) {
					foreach (preg_split('/\s+/', $value) as $pair) {
						$matches = explode(':', $pair);

						if (cacti_sizeof($matches) == 2 && isset($rrd_field_names[$matches[0]])) {
							$field = $rrd_field_names[$matches[0]];

							if (cacti_sizeof($multi_unused) && isset($multi_unused[$field])) {
								continue;
							}

							if (is_numeric($matches[1])) {
								$multi_vals[$field] = $matches[1];
							} elseif ((function_exists('is_hexadecimal')) && (is_hexadecimal($matches[1]))) {
								$multi_vals[$field] = hexdec($matches[1]);
							} else {
								$multi_vals[$field] = 'U';
							}
						}
					}
				}

				/* one named value that is not usable */
				if (!cacti_sizeof($multi_vals) && $item['rrd_name'] != '') {
					cacti_log(sprintf('WARNING: Invalid output! DS[%d] Encountered [%s] Expected [%s:value]', $item['local_data_id'], $value, $item['rrd_name']), false, 'POLLER');

					$output      = $time_output . ':U';
					$outbuf     .= $output;
					$outlen     += strlen($output);
					$time_output = '';
					$vals_in_buffer++;

					continue;
				}

				if (!cacti_sizeof($multi_vals)) {
					$expected = '';

					if (cacti_sizeof($rrd_field_names)) {
						foreach($rrd_field_names as $field) {
							if (cacti_sizeof($multi_unused) && isset($multi_unused[$field])) {
								continue;
							}

							$expected .= ($expected != '' ? ' ':'') . "$field:value";

							$multi_vals[$field] = 'U';
						}
					}

					cacti_log(sprintf('WARNING: Invalid output! MULTI DS[%d] Encountered [%s] Expected [%s]', $item['local_data_id'], $value, $expected), false, 'POLLER');
				}

				/* every sample writes all used fields in one order, as a later sample can hold a field that the first one lacks */
				if (!$multi_vals_set && cacti_sizeof($multi_vals)) {
					$multi_fields   = array_values(array_diff($rrd_field_names, array_keys($multi_unused)));
					$rrd_tmpl       = implode(':', $multi_fields);
					$multi_vals_set = true;
				}

				if (cacti_sizeof($multi_vals)) {
					foreach ($multi_fields as $field) {
						$output      = $time_output . ':' . (isset($multi_vals[$field]) ? $multi_vals[$field] : 'U');
						$outbuf     .= $output;
						$outlen     += strlen($output);
						$time_output = '';
						$vals_in_buffer++;
					}
				}
			}
		}

		/* process the last rrdupdate if applicable */
		if ($vals_in_buffer) {
			boost_timer('rrdupdate', BOOST_TIMER_START);
			$return_value = boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_tmpl, $outbuf, $rrdtool_pipe);
			boost_timer('rrdupdate', BOOST_TIMER_END);

			/* check return status for delete operation */
			if (trim((string) $return_value) !== 'OK') {
				cacti_log("WARNING: RRD Update Warning '" . $return_value . "' for Local Data ID '$local_data_id'", false, 'BOOST');
				$updates_ok = false;
			}
		}

		boost_timer('results_cycle', BOOST_TIMER_END);

		if ($rrdp_auto_close) {
			rrd_close($rrdtool_pipe);
		}
	}

	/**
	 * Flush live rows only. On-demand (WebUI) processing always wins and runs without the archive
	 * lifecycle lock, so sealed archives are left entirely to the scheduled owner: the rows read
	 * above were already written to the RRD, and --skip-past-updates makes the owner's later replay
	 * a no-op. Never deleting from an archive here means the on-demand path cannot shrink a range
	 * the scheduled poller already staged (which would fail its row-count check) nor touch a table
	 * the owner may have dropped.
	 */
	boost_timer('delete', BOOST_TIMER_START);

	/**
	 * Delete exactly the keys that were read. Collectors and poller_recovery.php keep inserting
	 * while the RRD is written, and a recovered sample can be older than $timestamp, so an
	 * open-ended time range would remove rows that were never written.
	 *
	 * Keys match on the Unix time, as FROM_UNIXTIME() goes through the session time zone and
	 * the instants of repeated local hours share one local time. The surrounding time range
	 * keeps the delete on the primary key. Its bounds go through the same conversion, which can
	 * move a bound back by as much as a zone ever turned its clocks back: the tz database's
	 * largest backward jump is 23 hours (Pacific/Kwajalein), and Antarctica/Casey went back
	 * three hours as recently as 2023. One day of slack covers every one, so the conversion
	 * cannot exclude a row that was read.
	 */
	if ($updates_ok && cacti_sizeof($results)) {
		foreach (array_chunk($results, 500) as $chunk) {
			$clauses = array();
			$keys    = array();
			$times   = array_map('intval', array_column($chunk, 'timestamp'));

			foreach ($chunk as $item) {
				$clauses[] = '(rrd_name = ? AND UNIX_TIMESTAMP(time) = ?)';
				$keys[]    = $item['rrd_name'];
				$keys[]    = (int) $item['timestamp'];
			}

			$params = array_merge(array($local_data_id, max(1, min($times) - 86400), max($times) + 86400), $keys);

			if (db_execute_prepared('DELETE FROM poller_output_boost
				WHERE local_data_id = ?
				AND time BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)
				AND (' . implode(' OR ', $clauses) . ')',
				$params, false) === false) {
				$updates_ok = false;

				break;
			}
		}
	}

	boost_timer('delete', BOOST_TIMER_END);

	if (!$updates_ok) {
		cacti_log("WARNING: Boost retained staged rows for Local Data ID '$local_data_id' because the handoff was not fully acknowledged.", false, 'BOOST');
	}

	if (cacti_version_compare(get_rrdtool_version(), '1.5', '<')) {
		db_execute_prepared('SELECT RELEASE_LOCK(?)', array('boost.single_ds.' . $local_data_id));
	}

	/* restore original error handler */
	restore_error_handler();
	error_reporting($previous_error_reporting);

	return $updates_ok ? cacti_sizeof($results) : -1;
}

/**
 * Retrieves the last update time of an RRD file using rrdtool. This function checks if the
 * provided RRD file path is valid and exists. If the file exists, it uses rrdtool to fetch the
 * last update time. If the file path is empty, it returns the current system time. Used as part
 * of Cacti's lib functionality.
 *
 * @param string $rrd_path The path to the RRD file.
 * @param mixed &$rrdtool_pipe The rrdtool pipe resource for executing commands.
 *
 * @return int|string The last update time of the RRD file as a timestamp, or the current time if
 *   the path is empty.
 */
function boost_rrdtool_get_last_update_time($rrd_path, &$rrdtool_pipe) {
	$return_value = 0;

	/* check if the rrd_path is empty
	 * It can become empty if someone has removed
	 * a Data Source while boost is running, or a Re-Index
	 * found the Data Source invalid, so it was removed
	 * from the poller_item table
	 */
	if ($rrd_path == '') {
		return time();
	}

	if (!cacti_rrdtool_valid_path($rrd_path)) {
		cacti_log('ERROR: Invalid RRD file path in boost cache.', false, 'BOOST');

		return time();
	}

	if (read_config_option('storage_location')) {
		$file_exists = rrdtool_execute_path_command('file_exists', $rrd_path, '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'BOOST');
	} else {
		$file_exists = file_exists($rrd_path);
	}

	if ($file_exists == true) {
		$return_value = rrdtool_execute_path_command('last', $rrd_path, '', true, RRDTOOL_OUTPUT_STDOUT, false, 'BOOST');
	}

	return trim($return_value);
}

/**
 * Determines the caching state for the application based on various conditions. This function
 * evaluates several factors to decide whether caching should be enabled or disabled. It considers
 * session variables, request parameters, and custom settings. Used as part of Cacti's lib
 * functionality.
 *
 * @return bool Returns `true` if caching is enabled, `false` otherwise.
 */
function boost_determine_caching_state() {
	set_default_action();

	/* turn off image caching if viewing thold vrules */
	if (isset($_SESSION['sess_config_array']['thold_draw_vrules']) && $_SESSION['sess_config_array']['thold_draw_vrules'] == 'on') {
		return false;
	}

	$action = get_request_var('action');

	/* turn off image caching for the following actions */
	if ($action == 'properties' ||
		$action == 'zoom'       ||
		$action == 'edit'       ||
		$action == 'graph_edit') {
		$cache = false;
	} else {
		$cache = true;
	}

	if (!isset($_SESSION['custom'])) {
		$custom = false;
	} else {
		$custom = $_SESSION['custom'];
	}

	if ($cache && !$custom) {
		return true;
	} else {
		return false;
	}
}

/**
 * Reset metadata retained by the current bounded input page.
 *
 * Both scheduled and on-demand Boost can process very high-cardinality sites in one PHP process.
 * Clearing these caches between pages bounds memory by the configured page size while preserving
 * reuse for every row and output field within the page.
 *
 * @return void No value is returned.
 */
function boost_reset_rrd_metadata_page_cache() {
	global $boost_rrd_metadata_cache, $boost_unused_data_source_cache, $boost_input_field_cache;

	$boost_rrd_metadata_cache       = array();
	$boost_unused_data_source_cache = array();
	$boost_input_field_cache        = array();
}

/**
 * Prime a bounded process-local cache of RRD destinations and templates.
 *
 * Scheduled Boost calls this once per bounded archive page. Fetching metadata in chunks avoids
 * two or more database round trips per data source while keeping the IN list and result memory
 * bounded. Templated sources retain the historical graph-item filter; non-templated sources do
 * not require a graph association.
 *
 * @param array $local_data_ids Local data IDs needed by the current page.
 * @param int $chunk_size Maximum IDs in one metadata query.
 *
 * @return bool True when all requested metadata was cached, false on a database failure.
 */
function boost_prime_rrd_metadata_cache($local_data_ids, $chunk_size = 500) {
	global $boost_rrd_metadata_cache, $boost_unused_data_source_cache;

	if (!isset($boost_rrd_metadata_cache) || !is_array($boost_rrd_metadata_cache)) {
		$boost_rrd_metadata_cache = array();
	}

	if (!isset($boost_unused_data_source_cache) || !is_array($boost_unused_data_source_cache)) {
		$boost_unused_data_source_cache = array();
	}

	$ids = array();

	foreach((array) $local_data_ids as $local_data_id) {
		$local_data_id = (int) $local_data_id;

		if ($local_data_id > 0 && !array_key_exists($local_data_id, $boost_rrd_metadata_cache)) {
			$ids[$local_data_id] = $local_data_id;
		}
	}

	if (!cacti_sizeof($ids)) {
		return true;
	}

	$chunk_size = max(1, min(1000, (int) $chunk_size));

	foreach(array_chunk(array_values($ids), $chunk_size) as $chunk) {
		$placeholders = implode(',', array_fill(0, cacti_sizeof($chunk), '?'));
		$rows = db_fetch_assoc_prepared("SELECT DISTINCT dl.id AS local_data_id,
			dl.data_template_id, dtr.data_source_name, pi.rrd_name, pi.rrd_path,
			CASE WHEN gti.task_item_id IS NULL THEN 1 ELSE 0 END AS unused
			FROM data_local AS dl
			INNER JOIN data_template_rrd AS dtr
			ON dtr.local_data_id = dl.id
			INNER JOIN poller_item AS pi
			ON pi.local_data_id = dtr.local_data_id
			AND (pi.rrd_name = dtr.data_source_name OR pi.rrd_name = '')
			LEFT JOIN graph_templates_item AS gti
			ON gti.task_item_id = dtr.id
			WHERE dl.id IN ($placeholders)
			ORDER BY dl.id, dtr.data_source_name", $chunk);

		if ($rows === false) {
			return false;
		}

		$build = array();

		foreach($chunk as $local_data_id) {
			$build[$local_data_id] = array(
				'rrd_path' => '',
				'ds_null'  => array(),
				'ds_nnull' => array(),
				'unused'   => array(),
			);
		}

		if (is_array($rows)) {
			foreach($rows as $row) {
				$local_data_id = (int) $row['local_data_id'];

				if (!isset($build[$local_data_id])) {
					continue;
				}

				if ((int) $row['unused'] === 1) {
					$build[$local_data_id]['unused'][$row['data_source_name']] = $row['data_source_name'];
				}

				if ((int) $row['data_template_id'] > 0 && (int) $row['unused'] === 1) {
					continue;
				}

				if ($build[$local_data_id]['rrd_path'] === '') {
					$build[$local_data_id]['rrd_path'] = $row['rrd_path'];
				}

				if ($row['rrd_name'] === '') {
					$build[$local_data_id]['ds_null'][] = $row['data_source_name'];
				} elseif ($row['rrd_name'] === $row['data_source_name']) {
					$build[$local_data_id]['ds_nnull'][] = $row['data_source_name'];
				}
			}
		}

		/* Stream data sources are fed by a receiver and never have poller items */
		$unresolved = array();

		foreach($build as $local_data_id => $metadata) {
			if ($metadata['rrd_path'] === '') {
				$unresolved[] = $local_data_id;
			}
		}

		$stream = boost_get_stream_rrd_metadata($unresolved);

		if ($stream === false) {
			return false;
		}

		foreach($build as $local_data_id => $metadata) {
			if (isset($stream[$local_data_id])) {
				$boost_rrd_metadata_cache[$local_data_id] = array(
					'rrd_path'     => $stream[$local_data_id]['rrd_path'],
					'rrd_template' => $stream[$local_data_id]['rrd_template'],
				);
				$boost_unused_data_source_cache[$local_data_id] = $stream[$local_data_id]['unused'];

				continue;
			}

			$template = cacti_sizeof($metadata['ds_nnull']) ? $metadata['ds_nnull'] : $metadata['ds_null'];
			$boost_rrd_metadata_cache[$local_data_id] = array(
				'rrd_path'     => $metadata['rrd_path'],
				'rrd_template' => implode(':', $template),
			);
			$boost_unused_data_source_cache[$local_data_id] = $metadata['unused'];
		}
	}

	return true;
}

/**
 * Pulls 1) the rrd_update template from the database in form of update decisions for multi-output
 * RRDs 2) rrd filename. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The data source to obtain information from.
 *
 * @return array An associative array containing: - 'rrd_path' (string): The path to the RRD file.
 *   - 'rrd_template' (string): The RRD template constructed from the data source names.
 */
function boost_get_rrd_filename_and_template($local_data_id) {
	global $boost_rrd_metadata_cache;

	$local_data_id = (int) $local_data_id;

	if ($local_data_id < 1) {
		return array('rrd_path' => '', 'rrd_template' => '');
	}

	if (isset($boost_rrd_metadata_cache[$local_data_id])) {
		return $boost_rrd_metadata_cache[$local_data_id];
	}

	$rrd_path     = '';
	$all_nulls    = true;
	$ds_null      = array();
	$ds_nnull     = array();

	$data_template_id = db_fetch_cell_prepared('SELECT data_template_id
		FROM data_local
		WHERE id = ?',
		array($local_data_id));

	if ($data_template_id > 0) {
		$ds_names = db_fetch_assoc_prepared("SELECT DISTINCT data_source_name, rrd_name, rrd_path
			FROM data_template_rrd AS dtr
			INNER JOIN graph_templates_item AS gti
			ON gti.task_item_id = dtr.id
			INNER JOIN poller_item AS pi
			ON pi.local_data_id = dtr.local_data_id
			AND (pi.rrd_name = dtr.data_source_name OR pi.rrd_name = '')
			WHERE dtr.local_data_id = ?
			ORDER BY data_source_name ASC",
			array($local_data_id));
	} else {
		$ds_names = db_fetch_assoc_prepared("SELECT DISTINCT data_source_name, rrd_name, rrd_path
			FROM data_template_rrd AS dtr
			INNER JOIN poller_item AS pi
			ON pi.local_data_id = dtr.local_data_id
			AND (pi.rrd_name = dtr.data_source_name OR pi.rrd_name = '')
			WHERE dtr.local_data_id = ?
			ORDER BY data_source_name ASC",
			array($local_data_id));
	}

	/* Stream data sources are fed by a receiver and never have poller items */
	if (!cacti_sizeof($ds_names)) {
		$stream = boost_get_stream_rrd_metadata(array($local_data_id));

		/* a failed lookup is not a data source without a file; cache nothing so the rows are retried */
		if ($stream === false) {
			return array();
		}

		if (isset($stream[$local_data_id])) {
			$metadata = array(
				'rrd_path'     => $stream[$local_data_id]['rrd_path'],
				'rrd_template' => $stream[$local_data_id]['rrd_template']
			);

			$boost_rrd_metadata_cache[$local_data_id] = $metadata;

			return $metadata;
		}
	}

	if (cacti_sizeof($ds_names)) {
		foreach($ds_names as $ds_name) {
			if ($rrd_path == '') {
				$rrd_path = $ds_name['rrd_path'];
			}

			if ($ds_name['rrd_name'] == '') {
				$ds_null[] = $ds_name['data_source_name'];
			} elseif ($ds_name['rrd_name'] == $ds_name['data_source_name']) {
				$ds_nnull[] = $ds_name['data_source_name'];
				$all_nulls = false;
			}
		}
	}

	if ($all_nulls) {
		$rrd_template = implode(':', $ds_null);
	} else {
		$rrd_template = implode(':', $ds_nnull);
	}

	$metadata = array('rrd_path' => $rrd_path, 'rrd_template' => trim($rrd_template));
	$boost_rrd_metadata_cache[$local_data_id] = $metadata;

	return $metadata;
}

/**
 * Retrieves the RRD path and update template of Stream data sources.
 *
 * Stream data sources (DATA_INPUT_TYPE_STREAM and DATA_INPUT_TYPE_STREAM_QUERY) are written to
 * poller_output_boost by a Stream receiver and never have poller_item rows, so their metadata
 * comes from the data source itself. Like the poller_item based lookup, a templated data source
 * leaves the data source items without a graph item out of its update template.
 *
 * @param array $local_data_ids The local data ids to resolve.
 *
 * @return array|false Keyed by local_data_id, each entry containing: - 'rrd_path' (string): The path
 *   to the RRD file. - 'rrd_template' (string): The RRD update template. - 'unused' (array): The
 *   data source names without a graph item. Data sources that are not Stream data sources are
 *   omitted. False on a database failure.
 */
function boost_get_stream_rrd_metadata($local_data_ids) {
	$ids = array();

	foreach((array) $local_data_ids as $local_data_id) {
		if ((int) $local_data_id > 0) {
			$ids[(int) $local_data_id] = (int) $local_data_id;
		}
	}

	if (!cacti_sizeof($ids)) {
		return array();
	}

	$placeholders = implode(',', array_fill(0, cacti_sizeof($ids), '?'));

	$rows = db_fetch_assoc_prepared("SELECT dl.id AS local_data_id, dl.data_template_id, dtr.data_source_name,
		MAX(dtd.data_source_path) AS data_source_path,
		MIN(CASE WHEN gti.task_item_id IS NULL THEN 1 ELSE 0 END) AS unused
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		INNER JOIN data_input AS di
		ON di.id = dtd.data_input_id
		INNER JOIN data_template_rrd AS dtr
		ON dtr.local_data_id = dl.id
		LEFT JOIN graph_templates_item AS gti
		ON gti.task_item_id = dtr.id
		WHERE dl.id IN ($placeholders)
		AND di.type_id IN (?, ?)
		AND dtd.active = 'on'
		GROUP BY dl.id, dl.data_template_id, dtr.data_source_name
		ORDER BY dl.id, dtr.data_source_name",
		array_merge(array_values($ids), array(DATA_INPUT_TYPE_STREAM, DATA_INPUT_TYPE_STREAM_QUERY)));

	if ($rows === false) {
		return false;
	}

	if (!cacti_sizeof($rows)) {
		return array();
	}

	$build = array();

	foreach($rows as $row) {
		$local_data_id = (int) $row['local_data_id'];

		if (!isset($build[$local_data_id])) {
			$build[$local_data_id] = array(
				'path'   => (string) $row['data_source_path'],
				'names'  => array(),
				'unused' => array()
			);
		}

		if ((int) $row['unused'] === 1) {
			$build[$local_data_id]['unused'][$row['data_source_name']] = $row['data_source_name'];

			if ((int) $row['data_template_id'] > 0) {
				continue;
			}
		}

		$build[$local_data_id]['names'][] = $row['data_source_name'];
	}

	$metadata = array();

	foreach($build as $local_data_id => $item) {
		$rrd_path = boost_expand_stream_rrd_path($local_data_id, $item['path']);

		/* a path that cannot be resolved is a failure, so Boost retains the rows instead of dropping them */
		if (!is_string($rrd_path) || $rrd_path === '') {
			return false;
		}

		$metadata[$local_data_id] = array(
			'rrd_path'     => $rrd_path,
			'rrd_template' => implode(':', $item['names']),
			'unused'       => $item['unused']
		);
	}

	return $metadata;
}

/**
 * Expands the data_source_path read with a batch of Stream data sources the way
 * get_data_source_path() does, without a query per data source or its unbounded
 * per-process cache. A generated path or one that escapes the RRA directory is
 * left to get_data_source_path(), which generates or contains it.
 *
 * @param int    $local_data_id The data source.
 * @param string $stored        Its data_template_data.data_source_path.
 *
 * @return string|null The RRD file, '' or null when it cannot be resolved.
 */
function boost_expand_stream_rrd_path($local_data_id, $stored) {
	global $config;

	$stored = (string) $stored;

	if ($stored === '') {
		return get_data_source_path($local_data_id, true);
	}

	$path = strpos($stored, '/') === false ? '<path_rra>/' . $stored : $stored;
	$path = str_replace('<path_rra>/', $config['rra_path'] . '/', $path);

	if (!data_source_path_within_rra($path)) {
		return get_data_source_path($local_data_id, true);
	}

	return $path;
}

/**
 * Creates an RRDTool data source file for a given local data ID. This function generates the
 * necessary RRDTool commands to create a data source file based on the provided local data ID. It
 * ensures that the file does not already exist, validates the associated RRA (Round Robin
 * Archives), and constructs the data source and RRA definitions. It also handles directory
 * creation and permission settings for structured paths. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_data_id The ID of the local data source to create.
 * @param bool $show_source If true, returns the RRDTool command instead of executing it.
 * @param mixed &$rrdtool_pipe The RRDTool pipe resource for executing commands.
 *
 * @return mixed Returns the RRDTool command string if $show_source is true, -1 if the file
 *   already exists, false if no RRA is associated with the data source, or the result of the
 *   RRDTool execution.
 */
function boost_rrdtool_function_create($local_data_id, $show_source, &$rrdtool_pipe) {
	global $config;

	/**
	 * @var array $data_source_types
	 * @var array $consolidation_functions
	 */
	include($config['include_path'] . '/global_arrays.php');

	$data_source_path = get_data_source_path($local_data_id, true);

	if (!cacti_rrdtool_valid_path($data_source_path)) {
		cacti_log("ERROR: Invalid RRD file path for local_data_id: $local_data_id.", false, 'BOOST');

		return false;
	}

	/* ok, if that passes lets check to make sure an rra does not already
	exist, the last thing we want to do is overwrite data! */
	if ($show_source != true) {
		if (read_config_option('storage_location')) {
			$file_exists = rrdtool_execute_path_command('file_exists', $data_source_path, '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'POLLER');
		} else {
			$file_exists = file_exists($data_source_path);
		}

		if ($file_exists == true) {
			return -1;
		}
	}

	/**
	 * the first thing we must do is make sure there is at least one
	 * rra associated with this data source... *
	 *
	 * UPDATE: As of version 0.6.6, we are splitting this up into two
	 * SQL strings because of the multiple DS per RRD support. This is
	 * not a big deal however since this function gets called once per
	 * data source
	 */
	$rras = db_fetch_assoc_prepared('SELECT
		dtd.rrd_step, dsp.x_files_factor, dspr.steps, dspr.rows,
		dspc.consolidation_function_id,
		(dspr.rows * dspr.steps) AS rra_order
		FROM data_template_data AS dtd
		LEFT JOIN data_source_profiles AS dsp
		ON dtd.data_source_profile_id=dsp.id
		LEFT JOIN data_source_profiles_rra AS dspr
		ON dtd.data_source_profile_id=dspr.data_source_profile_id
		LEFT JOIN data_source_profiles_cf AS dspc
		ON dtd.data_source_profile_id=dspc.data_source_profile_id
		WHERE dtd.local_data_id = ?
		AND (dspr.steps IS NOT NULL OR dspr.rows IS NOT NULL)
		ORDER BY dspc.consolidation_function_id, rra_order', array($local_data_id));

	/* if we find that this DS has no RRA associated; get out.  This would
	 * indicate that a data sources has been deleted
	 */
	if (cacti_sizeof($rras) <= 0) {
		return false;
	}

	/* create the "--step" line */
	$create_ds = RRD_NL . '--start 0 --step '. $rras[0]['rrd_step'] . ' ' . RRD_NL;

	/**
	 * We have to check for Non-Templated Data Source first as they may not include
	 * a graph.  So, for that case, we need the RRDfile to include all data sources
     */
	$data_template_id = db_fetch_cell_prepared('SELECT data_template_id
		FROM data_local
		WHERE id = ?',
		array($local_data_id));

	if ($data_template_id > 0) {
		$data_sources = db_fetch_assoc_prepared('SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.rrd_heartbeat,
			dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_type_id
			FROM data_template_rrd AS dtr
			INNER JOIN graph_templates_item AS gti
			ON dtr.id = gti.task_item_id
			WHERE dtr.local_data_id = ?
			ORDER BY local_data_template_rrd_id',
			array($local_data_id));
	} else {
		$data_sources = db_fetch_assoc_prepared('SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.rrd_heartbeat,
			dtr.rrd_minimum, dtr.rrd_maximum, dtr.data_source_type_id
			FROM data_template_rrd AS dtr
			WHERE dtr.local_data_id = ?
			ORDER BY local_data_template_rrd_id',
			array($local_data_id));
	}

	/**
	 * ONLY make a new DS entry if:
	 *
	 * - There are multiple data sources and this item is not the main one.
	 * - There are only one data source (then use it)
	 */
	if (cacti_sizeof($data_sources)) {
		foreach ($data_sources as $data_source) {
			/* use the cacti ds name by default or the user defined one, if entered */
			$data_source_name = get_data_source_item_name($data_source['id']);

			if (!cacti_rrdtool_valid_ds_name($data_source_name)) {
				cacti_log("ERROR: Invalid RRD data source name for local_data_id: $local_data_id.", false, 'BOOST');

				return false;
			}

			if (empty($data_source['rrd_maximum'])) {
				/* in case no maximum is given, use "Undef" value */
				$data_source['rrd_maximum'] = 'U';
			} elseif (strpos($data_source['rrd_maximum'], '|query_') !== false) {
				$data_local = db_fetch_row_prepared('SELECT * FROM data_local WHERE id = ?', array($local_data_id));

				$speed = rrdtool_function_interface_speed($data_local);

				if ($data_source['rrd_maximum'] == '|query_ifSpeed|' || $data_source['rrd_maximum'] == '|query_ifHighSpeed|') {
					$data_source['rrd_maximum'] = $speed;
				} else {
					$data_source['rrd_maximum'] = substitute_snmp_query_data($data_source['rrd_maximum'],$data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index']);
				}
			} elseif (($data_source['rrd_maximum'] != 'U') && (int)$data_source['rrd_maximum']<=(int)$data_source['rrd_minimum']) {
				/* max > min required, but take care of an "Undef" value */
				$data_source['rrd_maximum'] = (int)$data_source['rrd_minimum']+1;
			}

			/* min==max==0 won't work with rrdtool */
			if ($data_source['rrd_minimum'] == 0 && $data_source['rrd_maximum'] == 0) {
				$data_source['rrd_maximum'] = 'U';
			}

			if (!cacti_rrdtool_valid_bound($data_source['rrd_minimum']) || !cacti_rrdtool_valid_bound($data_source['rrd_maximum'])) {
				cacti_log("ERROR: Invalid RRD data source bounds for local_data_id: $local_data_id.", false, 'BOOST');

				return false;
			}

			$create_ds .= "DS:$data_source_name:" . $data_source_types[$data_source['data_source_type_id']] . ':' . $data_source['rrd_heartbeat'] . ':' . $data_source['rrd_minimum'] . ':' . $data_source['rrd_maximum'] . RRD_NL;
		}
	}

	$create_rra = '';
	/* loop through each available RRA for this DS */
	foreach ($rras as $rra) {
		$create_rra .= 'RRA:' . $consolidation_functions[$rra['consolidation_function_id']] . ':' . $rra['x_files_factor'] . ':' . $rra['steps'] . ':' . $rra['rows'] . RRD_NL;
	}

	/**
	 * check for structured path configuration, if in place verify directory
	 * exists and if not create it.
	 */
	if (read_config_option('extended_paths') == 'on') {
		if (read_config_option('storage_location') > 0) {
			if (rrdtool_execute_path_command('is_dir', dirname($data_source_path), '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'BOOST') === false) {
				if (rrdtool_execute_path_command('mkdir', dirname($data_source_path), '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'BOOST') === false) {
					cacti_log("ERROR: Unable to create directory '" . dirname($data_source_path) . "'", false);
				}
			}
		} elseif (!is_dir(dirname($data_source_path))) {
			if ($config['is_web'] == false || is_writable($config['rra_path'])) {
				$permissions_ok = true;

				if (!rrdtool_create_structured_directory($config['rra_path'], dirname($data_source_path), 'BOOST', $permissions_ok)) {
					cacti_log("ERROR: Unable to create directory '" . dirname($data_source_path) . "'", false);
				}
			} else {
				cacti_log("WARNING: Poller has not created structured path '" . dirname($data_source_path) . "' yet.", false);
			}
		}
	}

	if ($show_source == true) {
		return read_config_option('path_rrdtool') . ' create' . RRD_NL . "$data_source_path$create_ds$create_rra";
	} else {
		$success = rrdtool_execute("create $data_source_path $create_ds$create_rra", false, RRDTOOL_OUTPUT_STDOUT, $rrdtool_pipe, 'BOOST');

		if ($config['cacti_server_os'] != 'win32' && !read_config_option('storage_location')) {
			rrdtool_apply_file_permissions($data_source_path, 'BOOST', $config['rra_path']);
		}

		return $success;
	}
}

/**
 * A re-write of the Cacti rrdtool update command specifically designed for bulk updates. Used as
 * part of Cacti's lib functionality.
 *
 * @param int $local_data_id The data source to obtain information from.
 * @param string $rrd_path The path to the RRD file.
 * @param string $rrd_update_template The order in which values need to be added.
 * @param mixed &$rrd_update_values Values to include in the database.
 * @param mixed &$rrdtool_pipe Optional. The RRDTool pipe resource for communication.
 *
 * @return string 'OK' after an acknowledged update or removed data source; otherwise an error
 *   diagnostic that remains visible to Boost failure isolation.
 */
function boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_update_template, &$rrd_update_values, &$rrdtool_pipe) {
	global $debug;

	/* lets count the number of rrd files processed */
	$rrds_processed = 0;

	/* let's check for deleted Data Sources */
	$valid_entry = true;

	/* check for an empty rrd_path
	 * this can happen when you've removed a data source
	 * while boost is running
	 */
	if ($rrd_path == '') {
		return 'OK';
	}

	if (!is_resource($rrdtool_pipe) && !is_array($rrdtool_pipe)) {
		return 'ERROR: RRDtool worker is unavailable';
	}

	if (!cacti_rrdtool_valid_path($rrd_path)) {
		cacti_log("ERROR: Invalid RRD file path in boost update cache for local_data_id: $local_data_id.", false, 'BOOST');

		return 'ERROR: Invalid RRD path';
	}

	rrdtool_warn_outside_rra($rrd_path, 'BOOST');

	// create the rrd if one does not already exist
	if (read_config_option('storage_location')) {
		$file_exists = rrdtool_execute_path_command('file_exists', $rrd_path, '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'BOOST');
	} else {
		$file_exists = file_exists($rrd_path);
	}

	if ($file_exists == false) {
		$ds_exists = db_fetch_cell_prepared('SELECT id FROM data_local WHERE id = ?', array($local_data_id));

		// Check for a Data Source that has been removed
		if ($ds_exists) {
			boost_rrdtool_function_create($local_data_id, false, $rrdtool_pipe);

			if (read_config_option('storage_location')) {
				$valid_entry = rrdtool_execute_path_command('file_exists', $rrd_path, '', true, RRDTOOL_OUTPUT_BOOLEAN, $rrdtool_pipe, 'BOOST');
			} else {
				$valid_entry = file_exists($rrd_path);
			}
		} else {
			return 'OK';
		}

		if (!$valid_entry) {
			return 'ERROR: Unable to create RRD file';
		}
	}

	if (cacti_version_compare(get_rrdtool_version(), '1.5', '>=')) {
		$update_options = '--skip-past-updates';
	} else {
		$update_options = '';
	}

	if ($valid_entry) {
		if ($rrd_update_template != '') {
			if (!cacti_rrdtool_valid_ds_template($rrd_update_template) || cacti_has_control_chars($rrd_update_values)) {
				cacti_log("ERROR: Invalid RRD update template or value set for local_data_id: $local_data_id.", false, 'BOOST');

				return 'ERROR: Invalid RRD update template or value';
			}

			cacti_log("update $rrd_path $update_options --template $rrd_update_template $rrd_update_values", true, 'BOOST', ($debug ? POLLER_VERBOSITY_NONE : POLLER_VERBOSITY_HIGH));

			$command = "update $rrd_path $update_options --template $rrd_update_template $rrd_update_values";
		} else {
			if (cacti_has_control_chars($rrd_update_values)) {
				cacti_log("ERROR: Invalid RRD update value set for local_data_id: $local_data_id.", false, 'BOOST');

				return 'ERROR: Invalid RRD update value';
			}

			cacti_log("update $rrd_path $update_options $rrd_update_values", true, 'BOOST', ($debug ? POLLER_VERBOSITY_NONE : POLLER_VERBOSITY_HIGH));

			$command = "update $rrd_path $update_options $rrd_update_values";
		}

		$result = rrdtool_execute($command, false, RRDTOOL_OUTPUT_RETURN_STDERR, $rrdtool_pipe, 'BOOST');

		if (!rrdtool_response_ok($result) && rrdtool_add_missing_ds($local_data_id, $rrd_path, $rrd_update_template, $result, 'BOOST')) {
			$result = rrdtool_execute($command, false, RRDTOOL_OUTPUT_RETURN_STDERR, $rrdtool_pipe, 'BOOST');
		}

		if (!rrdtool_response_ok($result)) {
			return is_string($result) && $result !== '' ? $result : 'ERROR: RRDtool did not acknowledge the update';
		}

		return 'OK';
	}
}

/**
 * Adjusts the PHP memory limit based on the configuration option 'boost_poller_mem_limit'. Used
 * as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function boost_memory_limit() {
	$memory_limit = read_config_option('boost_poller_mem_limit');

	if ($memory_limit != '-1') {
		ini_set('memory_limit', $memory_limit . 'M');
	} else {
		ini_set('memory_limit', -1);
	}
}

/**
 * Executes the Boost poller bottom process. This function is responsible for initiating the Boost
 * poller process if the Boost RRD update feature is enabled in the configuration. It performs the
 * following tasks: - Reads configuration options to determine if Boost is enabled and to fetch
 * necessary paths and settings. - Updates SNMP statistics using the
 * `boost_update_snmp_statistics` function. - Validates the Boost log file and directory for
 * writability if debugging is enabled. - Constructs the command string to execute the Boost
 * poller script (`poller_boost.php`), including debug options and log redirection if applicable.
 * - Executes the Boost poller script in the background. Configuration options used: -
 * `boost_rrd_update_enable`: Determines if Boost RRD updates are enabled. - `path_boost_log`:
 * Path to the Boost log file. - `boost_debug_enabled`: Enables or disables Boost debugging. -
 * `path_php_binary`: Path to the PHP binary.
 *
 * @return void No value is returned.
 */
function boost_poller_bottom() {
	global $config;

	/* after Boost is turned off, keep launching it until the buffered samples are written */
	if (read_config_option('boost_rrd_update_enable') == 'on' || read_config_option('boost_rrd_update_system_enable') == 'on') {
		include_once($config['library_path'] . '/poller.php');

		chdir($config['base_path']);

		$redirect_args = '';

		boost_update_snmp_statistics();

		$boost_log     = read_config_option('path_boost_log');
		$boost_logdir  = dirname($boost_log);

		if ($boost_log != '') {
			if (!is_writable($boost_log) || !is_dir($boost_logdir) || !is_writable($boost_logdir)) {
				boost_debug("WARNING: Boost log '$boost_log' does not exist or is not writable!");

				cacti_log("WARNING: Boost log '$boost_log' is not writable!", false, 'BOOST');

				$boost_log = '';
			}
		}

		$command_string = read_config_option('path_php_binary');
		$safe_poller    = cacti_escapeshellarg($config['base_path'] . '/poller_boost.php');
		$safe_log       = cacti_escapeshellarg($boost_log);

		if ($boost_log != '') {
			if ($config['cacti_server_os'] == 'unix') {
				$extra_args    = "-q $safe_poller --debug";
				$redirect_args = ">> $safe_log 2>&1";
			} else {
				$extra_args    = "-q $safe_poller --debug";
				$redirect_args = ">> $safe_log";
			}
		} else {
			$extra_args = "-q $safe_poller";
		}

		exec_background($command_string, $extra_args, $redirect_args);
	}
}

/**
 * Updates SNMP statistics for the Cacti Boost system. This function gathers information about the
 * Boost table status, including the number of pending and archived records, table size, and
 * storage engine. It calculates various statistics such as the total number of records, average
 * row length, and maximum record length. The gathered data is then stored in the MIB cache for
 * SNMP monitoring. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function boost_update_snmp_statistics() {
	global $config;
	$mc = new MibCache('CACTI-BOOST-MIB');

	/* get the boost table status */
	$boost_table_status = db_fetch_assoc("SELECT *
		FROM information_schema.tables
		WHERE table_schema = SCHEMA()
		AND (table_name LIKE 'poller_output_boost_arch_%'
		OR table_name LIKE 'poller_output_boost')");

	$total_data_sources = db_fetch_cell('SELECT COUNT(*) FROM poller_item');

	$pending_records = 0;
	$arch_records = 0;
	$data_length = 0;
	$engine = '';
	$max_data_length = 0;

	if (cacti_sizeof($boost_table_status)) {
		foreach($boost_table_status as $table) {
			if ($table['TABLE_NAME'] == 'poller_output_boost') {
				$pending_records += $table['TABLE_ROWS'];
			} else {
				$arch_records += $table['TABLE_ROWS'];
			}
			$data_length += $table['DATA_LENGTH'];
			$data_length -= $table['DATA_FREE'];
			$engine = $table['ENGINE'];
			$max_data_length = $table['MAX_DATA_LENGTH'];
		}
	}

	$total_records = $pending_records + $arch_records;
	$avg_row_length = ($total_records ? intval($data_length / $total_records) : 0);

	if (strcmp($engine, 'MEMORY') == 0) {
		$max_length = db_fetch_cell('SELECT MAX(LENGTH(output)) FROM poller_output_boost');
		$max_table_allowed = $max_data_length;
		$max_table_records = ($avg_row_length ? round($max_data_length/$avg_row_length, 0) : 0);
	} else {
		$max_length = '0';
		$max_table_allowed = '-1';
		$max_table_records = '0';
	}

	$mc->object('boostApplStorageDatabaseEngine')->set( $engine );
	$mc->object('boostApplStorageMaxTableSize')->set( $max_table_allowed );
	$mc->object('boostApplStorageMaxRecords')->set( $max_table_records );
	$mc->object('boostApplLastUpdate')->set( time() );

	$mc->object('boostStatsTotalsRecords')->set( $total_records );
	$mc->object('boostStatsTotalsRecordsPending')->set( $pending_records );
	$mc->object('boostStatsTotalsRecordsArchived')->set( $arch_records );
	$mc->object('boostStatsStorageTableSize')->set( $data_length );
	$mc->object('boostStatsStorageAverageRecordSize')->set( $avg_row_length );
	$mc->object('boostStatsStorageMaxRecordLength')->set( $max_length );
	$mc->object('boostStatsTotalsDataSources')->set( $total_data_sources );

	$mc->object('boostStatsLastUpdate')->set( time() );
}

/**
 * Logs debug messages to the output or a log file based on the debug settings. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $string The message to be logged as a debug message.
 *
 * @return void No value is returned.
 */
function boost_debug($string) {
	global $debug, $child;

	$string = 'DEBUG: ' . trim($string, " \n");

	if ($debug) {
		print $string . PHP_EOL;

		if ($child) {
			cacti_log($string, false, 'BOOST CHILD');
		}
	}
}
