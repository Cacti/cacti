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
 * Executes a data query for a given host and SNMP query ID. This function handles various
 * scenarios such as host status, poller assignment, and data query type. It also manages
 * re-indexing, orphaned data, and updates related caches. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $host_id The ID of the host for which the data query is being run.
 * @param int $snmp_query_id The ID of the SNMP query to execute.
 * @param bool $automation Whether the query is being run as part of an automation process.
 *   Default is false.
 * @param bool $force Whether to force the re-indexing and cache updates. Default is false.
 *
 * @return mixed Returns false if the query fails. Returns null when an SNMP, script or script
 *   server query completed successfully but legitimately returned no indexes. Returns true when the
 *   host is down/disabled, or the result of the query execution otherwise.
 *
 * @global array $config      Global configuration array.
 * @global array $input_types Global array of input types.
 * @throws Exception If there are issues with database queries or remote calls.
 */
function run_data_query($host_id, $snmp_query_id, $automation = false, $force = false) {
	global $config, $input_types;

	if (read_config_option('data_source_trace') == 'on') {
		cacti_log("Running Re-Index for Device[$host_id], DQ[$snmp_query_id]", false, 'DSTRACE');
	}

	/* required for upgrading old versions of cacti */
	if (!db_column_exists('host', 'poller_id')) {
		return false;
	}

	/* don't run/rerun the query if the host is down, or disabled */
	$status = db_fetch_row_prepared('SELECT status, disabled, poller_id
		FROM host
		WHERE id = ?',
		array($host_id));

	if (!cacti_sizeof($status)) {
		return false;
	} elseif ($status['status'] == HOST_DOWN || $status['disabled'] == 'on') {
		return true;
	}

	$poller_id = $status['poller_id'];

	if ($poller_id != $config['poller_id']) {
		$hostname = db_fetch_cell_prepared('SELECT hostname
			FROM poller
			WHERE id = ?',
			array($poller_id));

		$url = $config['url_path'] . 'remote_agent.php?action=runquery&host_id=' . $host_id . '&data_query_id=' . $snmp_query_id;

		$response = call_remote_data_collector($poller_id, $url);

		if ($response != '') {
			$response = json_decode($response, true);

			if (isset($response['data_query'])) {
				$_SESSION['debug_log']['data_query'] = $response['data_query'];
			}

			if (is_array($response) && array_key_exists('result', $response)) {
				$result = $response['result'];

				/* the remote poller ran the query cleanly, but there was nothing to index */
				if ($result === null) {
					return null;
				}

				if (!$result) {
					return false;
				}

				automation_execute_data_query($host_id, $snmp_query_id);
				query_debug_timer_offset('data_query', __esc('Automation Execution for Data Query complete'));

				api_plugin_hook_function('run_data_query', array('host_id' => $host_id, 'snmp_query_id' => $snmp_query_id));
				query_debug_timer_offset('data_query', __esc('Plugin Hooks complete'));

				return $result;
			}
		}

		return false;
	}

	include_once($config['library_path'] . '/poller.php');
	include_once($config['library_path'] . '/api_data_source.php');
	include_once($config['library_path'] . '/utility.php');

	query_debug_timer_start();

	// Load the XML structure for custom settings detection
	$query_array = get_data_query_array($snmp_query_id);

	query_debug_timer_offset('data_query', __esc('Running Data Query [%s].', $snmp_query_id));

	$type_id = db_fetch_cell_prepared('SELECT data_input.type_id
		FROM snmp_query
		INNER JOIN data_input
		ON snmp_query.data_input_id = data_input.id
		WHERE snmp_query.id = ?',
		array($snmp_query_id));

	if (isset($input_types[$type_id])) {
		query_debug_timer_offset('data_query', __esc('Found Type = \'%s\' [%s].', $type_id, $input_types[$type_id]));
	}

	if ($type_id == DATA_INPUT_TYPE_SNMP_QUERY) {
		$result = query_snmp_host($host_id, $snmp_query_id);
	} elseif ($type_id == DATA_INPUT_TYPE_SCRIPT_QUERY) {
		$result = query_script_host($host_id, $snmp_query_id);
	} elseif ($type_id == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER) {
		$result = query_script_host($host_id, $snmp_query_id);
	} else {
		$result = false;
		$arguments = array(
			'result' => $result,
			'host_id' => $host_id,
			'snmp_query_id' => $snmp_query_id
		);

		$arguments = api_plugin_hook_function('run_data_query', $arguments);

		if (isset($arguments['result']) && $arguments['result'] !== false) {
			$result = $arguments['result'];
		} else {
			query_debug_timer_offset('data_query', __esc('Unknown Type = \'%s\'.', $type_id));
		}
	}

	// If re-indexing fails, or there is legitimately nothing to index, don't continue
	if (!$result) {
		if ($result === null) {
			data_query_remote_result(null);
			return null;
		}

		return false;
	}

	// SNMP Queries can specify the index as a 'source' column
	if (!isset($query_array['index_order'])) {
		$index_is_source = true;
	} else {
		$index_is_source = false;
	}

	$old_sort_field = get_best_data_query_index_type($host_id, $snmp_query_id);

	/* update the sort cache if there is a sort field */
	if ($index_is_source == false) {
		$new_sort_field = update_data_query_sort_cache($host_id, $snmp_query_id);
	} else {
		$new_sort_field = $old_sort_field;
	}

	if ($new_sort_field === false) {
		cacti_log('ERROR: Re-Indexing failed due to a NULL sort field for Device[' . $host_id . '] and DQ[' . $snmp_query_id . '].  Can not continue with Re-Index.', false, 'REINDEX');
		return false;
	}

	$remap = false;
	if ($index_is_source == false) {
		if (query_check_suitable($new_sort_field, $old_sort_field, $host_id, $snmp_query_id)) {
			if ($old_sort_field != $new_sort_field) {
				if ($old_sort_field != '') {
					query_debug_timer_offset('data_query', __esc('WARNING: Sort Field Association has Changed.  Re-mapping issues may occur!'));

					cacti_log('WARNING: Sort Field has Changed for Device[' . $host_id . '] and DQ[' . $snmp_query_id . '].  Old Sort:' . $old_sort_field . ', New Sort:' . $new_sort_field . '.  Re-mapping issues may occur!', false, 'REINDEX');
				}

				$remap = true;
			}
		} else {
			$new_sort_field = $old_sort_field;
		}
	}

	query_debug_timer_offset('data_query', __esc('Update Data Query Sort Cache complete'));

	$local_data = data_query_local_data($host_id, $snmp_query_id, $old_sort_field, $new_sort_field);
	if ($local_data === false) {
		return false;
	}

	$changed_ids    = array();
	$orphaned_ids   = array();
	$push_out       = array();
	$cached_indexes = null;

	if (cacti_sizeof($local_data)) {
		query_debug_timer_offset('data_query', __esc('Found %s Local Data ID\'s to Verify', cacti_sizeof($local_data)));

		foreach($local_data as $data_source) {
			$previous_sort_field = $data_source['index_type'];
			$forced_type         = $previous_sort_field != $old_sort_field;
			$current_index       = $data_source['current_index'];
			$new_field_value     = $data_source['new_field_value'];
			$remap_source        = $remap && $new_sort_field != $previous_sort_field;

			if ($current_index != '') {
				// Non blank index found
				// Check to see if the index changed
				if ($current_index != $data_source['snmp_index']) {
					query_debug_timer_offset('data_query', __esc('Index Change Detected! CurrentIndex: %s, PreviousIndex: %s', $current_index, $data_source['query_index']));

					db_execute_prepared('UPDATE data_local
						SET snmp_index = ?,
						orphan = 0
						WHERE id = ?',
						array($current_index, $data_source['local_data_id']));

					$changed_ids[] = $data_source['local_data_id'];
				} elseif ($data_source['orphan'] == 1) {
					db_execute_prepared('UPDATE data_local
						SET orphan = 0
						WHERE id = ?',
						array($data_source['local_data_id']));

					$push_out[$data_source['local_data_id']] = $data_source['local_data_id'];
				}
			} elseif ($data_source['snmp_index'] != '' && data_query_index_cached($host_id, $snmp_query_id, $data_source['snmp_index'], $cached_indexes)) {
				// The identity value no longer matches, but the device still reports this index and
				// the data source still collects from it, so it is not an orphan.
				if ($data_source['orphan'] == 1) {
					db_execute_prepared('UPDATE data_local
						SET orphan = 0
						WHERE id = ?',
						array($data_source['local_data_id']));

					$push_out[$data_source['local_data_id']] = $data_source['local_data_id'];
				}
			} elseif ($data_source['snmp_index'] != '' && !$forced_type) {
				if (isset($query_array['index_transient']) && $query_array['index_transient'] == 'true') {
					// Found removed index, but this is expected, so no action taken
					query_debug_timer_offset('data_query', __esc('Transient Index Removal Detected! PreviousIndex: %s.  No action taken.', $data_source['query_index']));
				} else {
					// Found a deleted index, masking off to prevent issues
					query_debug_timer_offset('data_query', __esc('Index Removal Detected! PreviousIndex: %s', $data_source['query_index']));

					// Set the index to Null, note that the Data Source still has the value
					db_execute_prepared('UPDATE data_local
						SET orphan = 1
						WHERE id = ?',
						array($data_source['local_data_id']));

					$orphaned_ids[] = $data_source['local_data_id'];
				}
			}

			if ($remap_source && trim($new_field_value) != '' && $new_sort_field != '') {
				db_execute_prepared('UPDATE data_input_data
					SET value = ?
					WHERE data_input_field_id = ?
					AND data_template_data_id = ?',
					array($new_field_value, $data_source['data_input_field_id'], $data_source['data_template_data_id']));

				db_execute_prepared('UPDATE data_input_data
					SET value = ?
					WHERE data_input_field_id = ?
					AND data_template_data_id = ?',
					array($new_sort_field, $data_source['previous_field_id'], $data_source['previous_template_id']));
			}
		}

		/* if we've resolved orphan issues, push out the data source */
		if (cacti_sizeof($push_out)) {
			foreach($push_out as $po_local_data_id) {
				push_out_host($host_id, $po_local_data_id);
			}
		}

		query_debug_timer_offset('data_query', __esc('Verification of %s Local Data ID\'s Complete', cacti_sizeof($local_data)));

		if (cacti_sizeof($changed_ids) || cacti_sizeof($orphaned_ids)) {
			query_debug_timer_offset('data_query', __esc('Found Changed %s and %s Orphaned Local Data ID\'s to Re-map.', cacti_sizeof($changed_ids), cacti_sizeof($orphaned_ids)));
			data_query_remap_indexes($changed_ids);
			data_query_remap_indexes($orphaned_ids);
			query_debug_timer_offset('data_query', __esc('Done remapping Graphs to their new Indexes'));
		}

		if ((cacti_sizeof($changed_ids) || cacti_sizeof($orphaned_ids)) && !$force) {
			/* update title cache for graph and data source */
			update_data_source_title_cache_from_host($host_id, $snmp_query_id, array_merge($changed_ids, $orphaned_ids));
			query_debug_timer_offset('data_query', __esc('Done updating Data Source Title Cache'));

			update_graph_title_cache_from_host($host_id, $snmp_query_id, array_merge($changed_ids, $orphaned_ids));
			query_debug_timer_offset('data_query', __esc('Done updating Graph Title Cache'));
		} elseif ($force) {
			/* update title cache for graph and data source */
			update_data_source_title_cache_from_host($host_id, $snmp_query_id);
			query_debug_timer_offset('data_query', __esc('Done updating Data Source Title Cache'));

			update_graph_title_cache_from_host($host_id, $snmp_query_id);
			query_debug_timer_offset('data_query', __esc('Done updating Graph Title Cache'));
		}
	}

	query_debug_timer_offset('data_query', __esc('Index Association with Local Data complete'));

	// Finish propagating changed indexes even if the baseline needs a retry.
	if (!update_reindex_cache($host_id, $snmp_query_id)) {
		$result = false;
	}

	/* update the auto reindex cache */
	if (cacti_sizeof($changed_ids)) {
		query_debug_timer_offset('data_query', __esc('Update Re-Index Cache complete. There were %s index changes, and %s orphaned indexes.', cacti_sizeof($changed_ids), cacti_sizeof($orphaned_ids)));

		/* update the poller cache */
		update_poller_cache_from_query($host_id, $snmp_query_id, $changed_ids);
		query_debug_timer_offset('data_query', __esc('Update Poller Cache for Query complete'));
	} else {
		query_debug_timer_offset('data_query', __esc('No Index Changes Detected, Skipping Re-Index and Poller Cache Re-population'));
	}

	if (cacti_sizeof($orphaned_ids) &&
		(isset($query_array['index_orphan_removal']) && $query_array['index_orphan_removal'] == 'true')) {
		$poller_ids = array_rekey(
			db_fetch_assoc_prepared('SELECT DISTINCT poller_id
				FROM poller_item
				WHERE local_data_id IN (' . implode(', ', $orphaned_ids) . ')'),
			'poller_id', 'poller_id'
		);

		if (cacti_sizeof($poller_ids)) {
			foreach ($poller_ids as $poller_id) {
				api_data_source_cache_crc_update($poller_id);
			}
		}
	}

	if ($config['poller_id'] == 1) {
		/* perform any automation on reindex */
		automation_execute_data_query($host_id, $snmp_query_id);
		query_debug_timer_offset('data_query', __esc('Automation Executing for Data Query complete'));

		api_plugin_hook_function('run_data_query', array('host_id' => $host_id, 'snmp_query_id' => $snmp_query_id));
		query_debug_timer_offset('data_query', __esc('Plugin hooks complete'));
	} elseif ($config['connection'] == 'online') {
		poller_push_reindex_data_to_poller($host_id, $snmp_query_id);

		automation_execute_data_query($host_id, $snmp_query_id);
		query_debug_timer_offset('data_query', __esc('Automation Execution for Data Query complete'));

		api_plugin_hook_function('run_data_query', array('host_id' => $host_id, 'snmp_query_id' => $snmp_query_id));
		query_debug_timer_offset('data_query', __esc('Plugin Hooks complete'));

		data_query_remote_result($result);
	}

	// Remove orphans only if the data query expressly calls for it
	if (cacti_sizeof($orphaned_ids) &&
		(isset($query_array['index_orphan_removal']) && $query_array['index_orphan_removal'] == 'true')) {
		data_query_remove_disabled_items($orphaned_ids);
	}

	return (isset($result) ? $result : true);
}

/**
 * Prints the data query result for the main poller when this online remote poller ran the
 * data query on its behalf. Used as part of Cacti's lib functionality.
 *
 * @param mixed $result The result of the data query, null when it legitimately found nothing.
 *
 * @return void No value is returned.
 */
function data_query_remote_result($result) {
	global $config;

	if ($config['poller_id'] == 1 || !isset($config['connection']) || $config['connection'] != 'online') {
		return;
	}

	if (!isset($_SESSION)) {
		$config['debug_log']['result'] = $result;
		print json_encode($config['debug_log']);
	} else {
		$_SESSION['debug_log']['result'] = $result;
		print json_encode($_SESSION['debug_log']);

		kill_session_var('debug_log');
	}
}

/**
 * Fetches every data source of a device and data query with the cached index that currently
 * holds its identity value. Used as part of Cacti's lib functionality.
 *
 * The identity match runs in SQL so the comparison keeps the database collation and NULL
 * semantics of the previous per-source lookups, which compared host_snmp_cache columns with a
 * bound value. Comparing two columns directly fails with "Illegal mix of collations" when
 * data_input_data and host_snmp_cache differ, as they can after a partial character set
 * conversion, so the data source side is converted to the cache column's character set and
 * collation. The cache column stays bare, so its field_value index remains usable, and no index
 * hint is given because upgraded installs can lack that index. When several cached
 * identities match, one with the same upper and lower case comes first, then the lowest index.
 *
 * @param int    $host_id        The id of the device that owns the data sources.
 * @param int    $snmp_query_id  The id of the data query that owns the data sources.
 * @param string $old_sort_field The sort field used for data sources that have no index type.
 * @param string $new_sort_field The sort field whose value is returned for remapping.
 *
 * @return array|false One row per data source with its current_index and new_field_value,
 *   or false when the query fails.
 */
function data_query_local_data($host_id, $snmp_query_id, $old_sort_field, $new_sort_field) {
	$collations = data_query_cache_collations();

	$index_type     = 'CASE WHEN type_field.id IS NULL THEN ? ELSE index_type.value END';
	$cache_type     = data_query_cache_compare($index_type, 'field_name', $collations);
	$cache_identity = data_query_cache_compare('did.value', 'field_value', $collations);

	return db_fetch_assoc_prepared('SELECT dl.id AS local_data_id, dl.host_id,
		dl.snmp_query_id, dl.snmp_index, dl.orphan,
		did.data_input_field_id, did.data_template_data_id, did.value AS query_index,
		' . $index_type . ' AS index_type,
		index_type.data_input_field_id AS previous_field_id,
		index_type.data_template_data_id AS previous_template_id,
		COALESCE(cache.snmp_index, "") AS current_index,
		COALESCE(new_cache.field_value, "") AS new_field_value
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd ON dl.id = dtd.local_data_id
		INNER JOIN data_input_fields AS dif ON dtd.data_input_id = dif.data_input_id
		LEFT JOIN data_input_data AS did
		ON dtd.id = did.data_template_data_id AND dif.id = did.data_input_field_id
		LEFT JOIN data_input_fields AS type_field
		ON type_field.data_input_id = dtd.data_input_id AND type_field.data_name = "index_type"
		LEFT JOIN data_input_data AS index_type
		ON index_type.data_template_data_id = dtd.id AND index_type.data_input_field_id = type_field.id
		LEFT JOIN host_snmp_cache AS cache
		ON cache.host_id = dl.host_id AND cache.snmp_query_id = dl.snmp_query_id
		AND cache.field_name = ' . $cache_type . '
		AND cache.snmp_index = (
			SELECT COALESCE(
				MIN(CASE WHEN HEX(identity_cache.field_value) = HEX(' . $cache_identity . ') THEN identity_cache.snmp_index END),
				MIN(identity_cache.snmp_index)
			)
			FROM host_snmp_cache AS identity_cache
			WHERE identity_cache.host_id = dl.host_id AND identity_cache.snmp_query_id = dl.snmp_query_id
			AND identity_cache.field_name = ' . $cache_type . '
			AND identity_cache.field_value = ' . $cache_identity . '
		)
		LEFT JOIN host_snmp_cache AS new_cache
		ON new_cache.host_id = dl.host_id AND new_cache.snmp_query_id = dl.snmp_query_id
		AND new_cache.field_name = ? AND new_cache.snmp_index = cache.snmp_index
		WHERE dif.data_name = "index_value" AND dl.snmp_query_id = ? AND dl.host_id = ?',
		array($old_sort_field, $old_sort_field, $old_sort_field, $new_sort_field, $snmp_query_id, $host_id));
}

/**
 * Checks whether the device's data query cache still holds an index. Used as part of Cacti's
 * lib functionality.
 *
 * The cached indexes are read once, on the first data source whose identity value is not in the
 * cache, so a re-index where every identity matches does not run the query.
 *
 * @param int        $host_id        The id of the device that owns the cache.
 * @param int        $snmp_query_id  The id of the data query that owns the cache.
 * @param string     $snmp_index     The index to look for.
 * @param array|null $cached_indexes The lookup of cached indexes, built on first use.
 *
 * @return bool True when the cache holds the index.
 */
function data_query_index_cached($host_id, $snmp_query_id, $snmp_index, &$cached_indexes) {
	if ($cached_indexes === null) {
		$indexes = db_fetch_assoc_prepared('SELECT DISTINCT snmp_index
			FROM host_snmp_cache
			WHERE host_id = ?
			AND snmp_query_id = ?',
			array($host_id, $snmp_query_id));

		$cached_indexes = data_query_index_lookup(cacti_sizeof($indexes) ? array_column($indexes, 'snmp_index') : array());
	}

	return data_query_index_exists($snmp_index, $cached_indexes);
}

/**
 * Returns the character set and collation of the host_snmp_cache columns that data source
 * identities are matched against. Used as part of Cacti's lib functionality.
 *
 * The names are read from the live schema rather than assumed, because upgraded installs can
 * carry a different collation than cacti.sql. Only plain identifiers are returned, since the
 * names are placed in SQL text.
 *
 * @return array A map of column name to an array with 'charset' and 'collation' keys. A column
 *   whose names cannot be read is left out.
 */
function data_query_cache_collations() {
	$columns = db_fetch_assoc_prepared('SELECT COLUMN_NAME AS column_name,
		CHARACTER_SET_NAME AS charset_name, COLLATION_NAME AS collation_name
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = "host_snmp_cache"
		AND COLUMN_NAME IN ("field_name", "field_value")');

	$collations = array();

	if (cacti_sizeof($columns)) {
		foreach ($columns as $column) {
			if (preg_match('/^[A-Za-z0-9_]+$/', (string) $column['charset_name']) &&
				preg_match('/^[A-Za-z0-9_]+$/', (string) $column['collation_name'])) {
				$collations[$column['column_name']] = array(
					'charset'   => $column['charset_name'],
					'collation' => $column['collation_name']
				);
			}
		}
	}

	return $collations;
}

/**
 * Wraps an SQL expression so it compares with a host_snmp_cache column the way a bound value
 * does: in that column's character set and collation. Used as part of Cacti's lib functionality.
 *
 * @param string $expression The SQL expression on the data source side of the comparison.
 * @param string $column     The host_snmp_cache column it is compared with.
 * @param array  $collations The map returned by data_query_cache_collations().
 *
 * @return string The converted expression, or the expression unchanged when the column's
 *   collation is unknown.
 */
function data_query_cache_compare($expression, $column, $collations) {
	if (!isset($collations[$column])) {
		return $expression;
	}

	return 'CONVERT(' . $expression . ' USING ' . $collations[$column]['charset'] . ') COLLATE ' . $collations[$column]['collation'];
}

/**
 * Removes disabled items from the database based on the provided orphaned IDs. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $orphaned_ids An array of orphaned `local_data_id` values to be removed.
 *
 * @return void No value is returned.
 */
function data_query_remove_disabled_items($orphaned_ids) {
	if (cacti_sizeof($orphaned_ids)) {
		db_execute_prepared('DELETE FROM poller_item
			WHERE local_data_id IN (' . implode(', ', $orphaned_ids) . ')');

		if (read_config_option('boost_rrd_update_enable') != 'on') {
			db_execute_prepared('DELETE FROM poller_output_boost
				WHERE local_data_id IN (' . implode(', ', $orphaned_ids) . ')');
		}

		/* Enabled Boost owns its live and sealed rows until scheduled processing. Missing data-source
		 * metadata is handled as an explicit discard there, and the child barrier drops the archive.
		 * Disabled Boost retains the legacy live-table delete above. */
	}
}

/**
 * Checks if a new sort field is suitable for updating the sort field of a host's SNMP query. Used
 * as part of Cacti's lib functionality.
 *
 * @param string $new_sort_field The new sort field to validate.
 * @param string $old_sort_field The current sort field to compare against.
 * @param int $host_id The ID of the host associated with the SNMP query.
 * @param int $snmp_query_id The ID of the SNMP query being validated.
 *
 * @return bool Returns true if the new sort field is suitable and the sort field can be updated;
 *   otherwise, returns false if the new sort field is not suitable.
 */
function query_check_suitable($new_sort_field, $old_sort_field, $host_id, $snmp_query_id) {
	if ($new_sort_field == $old_sort_field) {
		query_debug_timer_offset('data_query', __esc('Checking for Sort Field change.  No changes detected.'));

		return true;
	}

	query_debug_timer_offset('data_query', __esc('Detected New Sort Field: \'%s\' Old Sort Field \'%s\'', $new_sort_field, $old_sort_field));

	$new_sort_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND field_name = ?',
		array($host_id, $snmp_query_id, $new_sort_field));

	$old_sort_count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND field_name = ?',
		array($host_id, $snmp_query_id, $old_sort_field));

	if ($new_sort_count < $old_sort_count) {
		query_debug_timer_offset('data_query', __esc('ERROR: New Sort Field not suitable.  Sort Field will not change.'));

		/* update the cache */
		db_execute_prepared('UPDATE host_snmp_query
			SET sort_field = ?
			WHERE host_id = ?
			AND snmp_query_id = ?',
			array($old_sort_field, $host_id, $snmp_query_id));

		return false;
	}

	query_debug_timer_offset('data_query', __esc('New Sort Field validated.  Sort Field be updated.'));

	return true;
}

/**
 * Remaps SNMP indexes for local data entries and updates associated graph templates. Used as part
 * of Cacti's lib functionality.
 *
 * @param array $local_data An array of local data IDs to process.
 *
 * @return void No value is returned.
 */
function data_query_remap_indexes($local_data) {
	if (cacti_sizeof($local_data)) {
		foreach($local_data as $id) {
			$index = db_fetch_cell_prepared('SELECT snmp_index
				FROM data_local
				WHERE id = ?',
				array($id));

			$local_graph_ids = array_rekey(
				db_fetch_assoc_prepared('SELECT DISTINCT gti.local_graph_id
					FROM graph_templates_item AS gti
					INNER JOIN data_template_rrd AS dtr
					ON gti.task_item_id=dtr.id
					WHERE dtr.local_data_id = ?',
					array($id)),
				'local_graph_id', 'local_graph_id'
			);

			if (cacti_sizeof($local_graph_ids)) {
				db_execute_prepared('UPDATE graph_local
					SET snmp_index = ?
					WHERE id IN(' . implode(', ', $local_graph_ids) . ')',
					array($index));
			}
		}
	}
}

/**
 * Updates the input method for a given SNMP query ID by changing the associated data input ID in
 * the database. This function ensures that the data templates and their associated data inputs
 * are updated correctly when the input method changes. Used as part of Cacti's lib functionality.
 *
 * @param int $snmp_query_id The ID of the SNMP query to update.
 * @param int $previous_input_id The previous data input ID associated with the SNMP query.
 * @param int $new_input_id The new data input ID to associate with the SNMP query (optional).
 *
 * @return void No value is returned.
 */
function data_query_update_input_method($snmp_query_id, $previous_input_id, $new_input_id = '') {
	$change_data_input = false;

	if ($previous_input_id != $new_input_id) {
		$change_data_input = true;
	}

	$data_templates = array_rekey(
		db_fetch_assoc_prepared('SELECT DISTINCT data_template_id
			FROM data_local
			WHERE snmp_query_id = ?',
			array($snmp_query_id)),
		'data_template_id', 'data_template_id'
	);

	if (cacti_sizeof($data_templates)) {
		// Look for messed up templates
		$data_inputs = db_fetch_assoc_prepared('SELECT DISTINCT data_input_id
			FROM data_template_data
			WHERE data_template_id IN (' . implode(', ', array_fill(0, cacti_sizeof($data_templates), '?')) . ')',
			array_keys($data_templates));

		if (cacti_sizeof($data_inputs) > 1) {
			$change_data_input = true;
		} elseif (cacti_sizeof($data_inputs) && $new_input_id != '' && $data_inputs[0]['data_input_id'] != $new_input_id) {
			$change_data_input = true;
		}

		if ($change_data_input) {
			if (cacti_sizeof($data_templates)) {
				db_execute_prepared('UPDATE data_template_data
					SET data_input_id = ?
					WHERE data_input_id = ?
					AND data_template_id IN (' . implode(', ', array_keys($data_templates)) . ')',
					array($new_input_id, $previous_input_id));

				push_out_data_input_method($new_input_id);
			}
		}
	}
}

/**
 * Retrieves the data query array for a given SNMP query ID. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $snmp_query_id The ID of the SNMP query to retrieve the data query array for.
 *
 * @return array The parsed data query array. Returns an empty array if the XML file cannot be
 *   found.
 *
 * @throws Exception If there is an error during the XML file processing.
 */
function get_data_query_array($snmp_query_id) {
	global $config, $data_query_xml_arrays;

	include_once($config['library_path'] . '/xml.php');

	/* load the array into memory if it hasn't been done yet */
	if (!isset($data_query_xml_arrays[$snmp_query_id])) {
		$xml_file_path = db_fetch_cell_prepared('SELECT xml_path FROM snmp_query WHERE id = ?', array($snmp_query_id));

		$search        = array('<path_cacti>', '<path_snmpget>', '<path_php_binary>');
		$replace       = array($config['base_path'], read_config_option('path_snmpget'), read_config_option('path_php_binary'));
		$xml_file_path = str_replace($search, $replace, $xml_file_path);

		/* Reject paths that resolve outside the Cacti resource tree.
		 * xml_path may be absolute after <path_cacti> substitution above,
		 * so we validate against the actual filesystem location rather than
		 * just the token value. */
		$allowed_base = $config['base_path'] . '/resource';
		if (!cacti_path_is_within($xml_file_path, $allowed_base)) {
			cacti_log("SECURITY: xml_path '$xml_file_path' for snmp_query id $snmp_query_id resolves outside '$allowed_base' -- access denied.", false, 'SYSTEM');
			return array();
		}

		if (!file_exists($xml_file_path)) {
			query_debug_timer_offset('data_query', __esc('Could not find data query XML file at \'%s\'', $xml_file_path));
			return array();
		}

		query_debug_timer_offset('data_query', __esc('Found data query XML file at \'%s\'', $xml_file_path));

		/* a file that exists but cannot be read is no data query, as a missing one */
		$lines = file($xml_file_path);

		if ($lines === false) {
			query_debug_timer_offset('data_query', __esc('Could not read data query XML file at \'%s\'', $xml_file_path));
			return array();
		}

		$data = implode('', $lines);

		$xml_data = xml2array($data);

		/* snmp queries doe not require index_order
		 * get it from the fields if not set
		 */
		calculate_or_set_index_order($xml_data);

		/* store the array value to the global array for future reference */
		$data_query_xml_arrays[$snmp_query_id] = $xml_data;
	}

	return $data_query_xml_arrays[$snmp_query_id];
}

/**
 * Executes a data query script for a specified host and SNMP query ID. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $host_id The ID of the host for which the data query is executed.
 * @param int $snmp_query_id The ID of the SNMP query associated with the data query.
 *
 * @return bool|null Returns true on successful execution and data retrieval, null when the
 *   index script exits with code 0 without returning any indexes, or false on failure,
 *   including any script that exits with a non-zero code.
 */
function query_script_host($host_id, $snmp_query_id) {
	global $data_query_rewrite_indexes_cache;

	$data_query_rewrite_indexes_cache = array();
	$script_queries = get_data_query_array($snmp_query_id);

	/* invalid xml check */
	if ((!is_array($script_queries)) || (cacti_sizeof($script_queries) == 0)) {
		query_debug_timer_offset('data_query', __esc('Error parsing XML file into an array.'));
		return false;
	}

	query_debug_timer_offset('data_query', __esc('XML file parsed ok.'));

	/* are we talking to script server? */
	if (isset($script_queries['script_server'])) {
		$script_queries['script_path'] = "\"|path_php_binary|\" -q " . $script_queries['script_path'];
	}

	if (!verify_index_order($script_queries)) {
		query_debug_timer_offset('data_query', __('Invalid field &lt;index_order&gt;%s&lt;/index_order&gt;', $script_queries['index_order']));
		query_debug_timer_offset('data_query', __('Must contain &lt;direction&gt;input&lt;/direction&gt; or &lt;direction&gt;input-output&lt;/direction&gt; fields only'));
		return false;
	}

	// We get the current sort field.  If for some reason the query
	// fails for this field, or the snmp indexes we will give up.
	$sort_field = get_best_data_query_index_type($host_id, $snmp_query_id);

	/* provide data for arg_num_indexes, if given */
	if (isset($script_queries['arg_num_indexes'])) {
		$script_path = get_script_query_path((isset($script_queries['arg_prepend']) ? $script_queries['arg_prepend'] . ' ': '') . $script_queries['arg_num_indexes'], $script_queries['script_path'], $host_id);

		if ($script_path === false) {
			return false;
		}

		/* fetch specified index at specified OID */
		$script_num_index_array = exec_into_array($script_path);

		// if the number of indexes does not exist use emulation
		if (!cacti_sizeof($script_num_index_array)) {
			query_debug_timer_offset('data_query', __esc('Data Query returned no indexes.'));
			query_debug_timer_offset('data_query', __('&lt;arg_num_indexes&gt; exists in XML file but no data returned., \'Index Count Changed\' not supported'));
		}

		query_debug_timer_offset('data_query', __esc('Executing script for num of indexes \'%s\'', $script_path));

		foreach ($script_num_index_array as $element) {
			query_debug_timer_offset('data_query', __esc('Found number of indexes: %s' , $element));
		}
	} else {
		if (isset($script_queries['script_server'])) {
			query_debug_timer_offset('data_query', __('&lt;arg_num_indexes&gt; missing in XML file, \'Index Count Changed\' not supported'));
		} else {
			query_debug_timer_offset('data_query', __('&lt;arg_num_indexes&gt; missing in XML file, \'Index Count Changed\' emulated by counting arg_index entries'));
		}
	}

	/* provide data for index, mandatory */
	$script_path = get_script_query_path((isset($script_queries['arg_prepend']) ? $script_queries['arg_prepend'] . ' ': '') . $script_queries['arg_index'], $script_queries['script_path'], $host_id);

	if ($script_path === false) {
		return false;
	}

	/* fetch specified index */
	$exit_code          = 0;
	$script_index_array = exec_into_array($script_path, $exit_code);

	/* a non-zero exit is a failure even when the script printed some indexes */
	if ($exit_code != 0) {
		cacti_log(sprintf('WARNING: Device[%s] DQ[%s] index script exited with code %s.  Retaining the previous data query cache.', $host_id, $snmp_query_id, $exit_code), false, 'REINDEX');
		query_debug_timer_offset('data_query', __esc('ERROR: Data Query index script exited with code %s.', $exit_code));
		return false;
	}

	/* a clean exit with no output means the device has nothing to index, not a failure */
	if (!cacti_sizeof($script_index_array)) {
		query_debug_timer_offset('data_query', __esc('Data Query returned no indexes.'));
		return null;
	}

	query_debug_timer_offset('data_query', __esc('Executing script for list of indexes \'%s\', Index Count: %s', $script_path, cacti_sizeof($script_index_array)));

	debug_log_insert_section_start('data_query', __esc('Click to show Data Query output for \'index\''), true);

	foreach ($script_index_array as $element) {
		debug_log_insert('data_query', __esc('Found index: %s', $element));
	}

	debug_log_insert_section_end('data_query');

	$empty_types = array();

	/* set an array to host all updates */
	$output_array = array();

	foreach ($script_queries['fields'] as $field_name => $field_array) {
		if ($field_array['direction'] == 'input' || $field_array['direction'] == 'input-output') {
			$rewrite_value = isset($field_array['rewrite_value']) ? $field_array['rewrite_value'] : null;
			$script_path = get_script_query_path((isset($script_queries['arg_prepend']) ? $script_queries['arg_prepend'] . ' ': '') . $script_queries['arg_query'] . ' ' . $field_array['query_name'], $script_queries['script_path'], $host_id);

			if ($script_path === false) {
				return false;
			}

			debug_log_insert_section_start('data_query', __esc('Click to show Data Query output for field \'%s\'', $field_name), true);

			$exit_code         = 0;
			$script_data_array = exec_into_array($script_path, $exit_code);

			if ($exit_code != 0) {
				debug_log_insert_section_end('data_query');
				cacti_log(sprintf('WARNING: Device[%s] DQ[%s] query script for field [%s] exited with code %s.  Retaining the previous data query cache.', $host_id, $snmp_query_id, $field_name, $exit_code), false, 'REINDEX');
				query_debug_timer_offset('data_query', __esc('ERROR: Data Query script for field %s exited with code %s.', $field_name, $exit_code));
				return false;
			}

			if (!cacti_sizeof($script_data_array) && $field_name == $sort_field) {
				query_debug_timer_offset('data_query', __esc('Sort field returned no data for field name %s, skipping', $field_name));
			} else {
				debug_log_insert('data_query', __esc('Executing script query \'%s\'', $script_path));

				if (cacti_sizeof($script_data_array)) {
					foreach ($script_data_array as $element) {
						// We have two spellings for 'delimiter' so keep both for backward compatibility
						if (isset($script_queries['output_delimeter']) && preg_match("/(.*?)" . preg_quote($script_queries['output_delimeter'], '/') . "(.*)/", $element, $matches)) {
							$script_index = $matches[1];
							$field_value  = $matches[2];

							$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $field_value, $script_index, '');

							debug_log_insert('data_query', __esc('Found item [%s=\'%s\'] index: %s', $field_name, $field_value, $script_index));
						} elseif (isset($script_queries['output_delimiter']) && preg_match("/(.*?)" . preg_quote($script_queries['output_delimiter'], '/') . "(.*)/", $element, $matches)) {
							$script_index = $matches[1];
							$field_value  = $matches[2];

							$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $field_value, $script_index, '');

							debug_log_insert('data_query', __esc('Found item [%s=\'%s\'] index: %s', $field_name, $field_value, $script_index));
						}
					}
				}
			}

			debug_log_insert_section_end('data_query');
		}
	}

	if (!cacti_sizeof($output_array) || !data_query_identity_complete($host_id, $snmp_query_id, $script_index_array, $sort_field, $script_queries['fields'])) {
		return false;
	}

	return data_query_update_host_cache_from_buffer($host_id, $snmp_query_id, $output_array, $empty_types);
}

/**
 * Starts the query debug timer by recording the current time. Used as part of Cacti's lib
 * functionality.
 *
 * @return void No value is returned.
 */
function query_debug_timer_start() {
	global $query_debug_timer, $query_debug_start;

	/* record the start time */
	$query_debug_timer = microtime(true);
	$query_debug_start = $query_debug_timer;
}

/**
 * Logs the time offset for debugging purposes. Used as part of Cacti's lib functionality.
 *
 * @param string $section The section or context of the debug log entry.
 * @param string $message A descriptive message to include in the debug log.
 *
 * @return float The time delta (in seconds) since the last recorded timestamp.
 */
function query_debug_timer_offset($section, $message) {
	global $query_debug_timer, $query_debug_start;

	if (empty($query_debug_timer)) {
		query_debug_timer_start();
	}

	/* record the start time */
	$cur_time = microtime(true);
	$delta = $cur_time - $query_debug_timer;
	$total = $cur_time - $query_debug_start;
	$query_debug_timer = $cur_time;

	debug_log_insert($section, __('Total: %f, Delta: %f, %s', round($total, 2), round($delta, 2), $message));

	return $delta;
}

/**
 * Stops the query debug timer, calculates the elapsed time, and logs the result. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $section The section or context in which the debug timer is being stopped.
 * @param string $message A custom message to include in the debug log entry.
 *
 * @return float The delta time (time elapsed since the last checkpoint) in seconds.
 */
function query_debug_timer_stop($section, $message) {
	global $query_debug_timer, $query_debug_start;

	/* record the start time */
	$cur_time = microtime(true);
	$delta = $cur_time - $query_debug_timer;
	$total = $cur_time - $query_debug_start;
	unset($query_debug_timer);
	unset($query_debug_start);

	debug_log_insert($section, __('Total: %f, Delta: %f, %s', round($total, 2), round($delta, 2), $message));

	return $delta;
}

/**
 * An empty index walk is ambiguous: the table may be empty, or the walk may have
 * failed.  Inspect the status the walk left on the session and report an empty
 * table only when the agent replied without error, or replied that the index OID
 * has no instances or lies past the end of its MIB view.  The binary compatibility
 * session cannot report a walk status, so its empty walks remain failures.
 *
 * @param object $session The SNMP session used for the index walk.
 *
 * @return bool True when the agent confirmed the index table is empty.
 */
function data_query_snmp_walk_empty($session) {
	if (get_parent_class($session) === false) {
		return false;
	}

	$errno = $session->getErrno();

	/* the native SNMP class constants are unavailable without php-snmp; their values are stable */
	if ($errno == (class_exists('SNMP') ? \SNMP::ERRNO_NOERROR : 0)) {
		return true;
	}

	if ($errno != (class_exists('SNMP') ? \SNMP::ERRNO_ERROR_IN_REPLY : 8)) {
		return false;
	}

	$error = strtolower((string) $session->getError());

	foreach (array('no such instance', 'no such object', 'nosuchname', 'end of mib', 'no more variables') as $reply) {
		if (strpos($error, $reply) !== false) {
			return true;
		}
	}

	return false;
}

/**
 * Shorten an IP address that was parsed from an OID. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $ip_value The address to shorten.
 * @param string $value The value to keep when the address has no binary form.
 *
 * @return string The short form, or $value for an address such as one with a zone.
 */
function data_query_shorten_ip($ip_value, $value) {
	$packed = @inet_pton($ip_value);

	return $packed === false ? $value : inet_ntop($packed);
}

/**
 * Queries SNMP data for a specific host and SNMP query ID. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $host_id The ID of the host to query.
 * @param int $snmp_query_id The ID of the SNMP query to execute.
 *
 * @return bool|null Returns true on success, null when the agent responded but the index
 *   table is empty, or false on failure.
 *
 * @throws Exception If there are issues with the SNMP session or query execution.
 */
function query_snmp_host($host_id, $snmp_query_id) {
	global $config, $data_query_rewrite_indexes_cache;

	include_once($config['library_path'] . '/snmp.php');

	$host = db_fetch_row_prepared('SELECT hostname, snmp_community, snmp_version,
		snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase,
		snmp_priv_protocol, snmp_context, snmp_engine_id, snmp_port, snmp_timeout,
		ping_retries, max_oids, bulk_walk_size
		FROM host
		WHERE id = ?',
		array($host_id));

	$snmp_queries = get_data_query_array($snmp_query_id);

	// We get the current sort field.  If for some reason the query
	// fails for this field, or the snmp indexes we will give up.
	$sort_field = get_best_data_query_index_type($host_id, $snmp_query_id);

	if (!cacti_sizeof($host) || $host['hostname'] == '') {
		query_debug_timer_offset('data_query', __esc('Invalid host_id: %s', $host_id));
		return false;
	}

	/* invalid xml check */
	if ((!is_array($snmp_queries)) || (cacti_sizeof($snmp_queries) == 0)) {
		query_debug_timer_offset('data_query', __esc('Error parsing XML file into an array.'));
		return false;
	}

	query_debug_timer_offset('data_query', __('XML file parsed ok.'));

	if (!verify_index_order($snmp_queries)) {
		query_debug_timer_offset('data_query', __('Invalid field &lt;index_order&gt;%s&lt;/index_order&gt;', $snmp_queries['index_order']));
		query_debug_timer_offset('data_query', __('Must contain &lt;direction&gt;input&lt;/direction&gt; or &lt;direction&gt;input-output&lt;/direction&gt; fields only'));
		return false;
	}

	if ($host['bulk_walk_size'] <= 0) {
		$walk_size  = 5;
		$walk_sizes = array(1, 5, 10, 15, 20, 25, 30, 40, 50, 60);
		$low_total  = INF;
		$selected_session = false;
		$selected_indexes = array();
		$index_table_empty = false;

		query_debug_timer_offset('data_query', __esc('Auto Bulk Walk Size Selected.'));

		foreach($walk_sizes as $size) {
			$session = cacti_snmp_session($host['hostname'], $host['snmp_community'],
				$host['snmp_version'], $host['snmp_username'], $host['snmp_password'],
				$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
				$host['snmp_context'], $host['snmp_engine_id'],  $host['snmp_port'],
				$host['snmp_timeout'], $host['ping_retries'], $host['max_oids'], $size);

			if ($session === false) {
				debug_log_insert('data_query', __esc('Failed to load SNMP session.'));
				break;
			}

			/* fetch specified index at specified OID, measuring time */
			$start = microtime(true);
			$snmp_indexes = cacti_snmp_session_walk($session, $snmp_queries['oid_index']);
			$end   = microtime(true);

			query_debug_timer_offset('data_query', __esc('Tested Bulk Walk Size %d with a response of %2.4f.', $size, $end - $start));

			$total = $end - $start;
			if (!cacti_sizeof($snmp_indexes) || $total > $low_total) {
				if ($selected_session === false && !cacti_sizeof($snmp_indexes)) {
					$index_table_empty = data_query_snmp_walk_empty($session);
				}

				$session->close();
				break;
			} else {
				if ($selected_session !== false) {
					$selected_session->close();
				}
				$selected_session = $session;
				$selected_indexes = $snmp_indexes;
				$walk_size = $size;
				$low_total = $total;
			}
		}

		if ($selected_session === false) {
			if ($index_table_empty) {
				query_debug_timer_offset('data_query', __esc('No SNMP data returned, the agent reports an empty index table.  Nothing to index.'));

				return null;
			}

			query_debug_timer_offset('data_query', __esc('No SNMP data returned'));

			return false;
		}

		// Keep the successful trial and its results, not the rejected final trial.
		$session      = $selected_session;
		$snmp_indexes = $selected_indexes;

		query_debug_timer_offset('data_query', __esc('Bulk Walk Size selected was %d.', $walk_size));

		if ($host['bulk_walk_size'] == 0) {
			query_debug_timer_offset('data_query', __esc('Saving Bulk Walk Size to Device.'));

			$host['bulk_walk_size'] = $walk_size;

			db_execute_prepared('UPDATE host
				SET bulk_walk_size = ?
				WHERE id = ?',
				array($walk_size, $host_id));
		}
	} else {
		$walk_size = $host['bulk_walk_size'];

		query_debug_timer_offset('data_query', __esc('Bulk Walk Size is fixed at %d.', $walk_size));

		$session = cacti_snmp_session($host['hostname'], $host['snmp_community'],
			$host['snmp_version'], $host['snmp_username'], $host['snmp_password'],
			$host['snmp_auth_protocol'], $host['snmp_priv_passphrase'], $host['snmp_priv_protocol'],
			$host['snmp_context'], $host['snmp_engine_id'],  $host['snmp_port'],
			$host['snmp_timeout'], $host['ping_retries'], $host['max_oids'], $walk_size);

		if ($session === false) {
			debug_log_insert('data_query', __esc('Failed to load SNMP session.'));

			return false;
		}

		/* fetch specified index at specified OID */
		$snmp_indexes = cacti_snmp_session_walk($session, $snmp_queries['oid_index']);

		/* read the walk status before another request replaces it */
		$index_table_empty = !cacti_sizeof($snmp_indexes) && data_query_snmp_walk_empty($session);
	}

	/* provide data for oid_num_indexes, if given */
	if (isset($snmp_queries['oid_num_indexes'])) {
		$snmp_num_indexes = cacti_snmp_session_get($session, $snmp_queries['oid_num_indexes']);

		query_debug_timer_offset('data_query', __esc('Executing SNMP get for num of indexes @ \'%s\' Index Count: %s' , $snmp_queries['oid_num_indexes'] , $snmp_num_indexes));
	} else {
		query_debug_timer_offset('data_query', __('&lt;oid_num_indexes&gt; missing in XML file, \'Index Count Changed\' emulated by counting oid_index entries'));
	}

	query_debug_timer_offset('data_query', __esc('Executing SNMP walk for list of indexes @ \'%s\' Index Count: %s', $snmp_queries['oid_index'] , cacti_sizeof($snmp_indexes)));

	/* no data found; get out */
	if (!cacti_sizeof($snmp_indexes)) {
		$session->close();

		if ($index_table_empty) {
			query_debug_timer_offset('data_query', __esc('No SNMP data returned, the agent reports an empty index table.  Nothing to index.'));

			return null;
		}

		query_debug_timer_offset('data_query', __esc('No SNMP data returned'));

		return false;
	} else {
		/* show list of indices found */
		foreach ($snmp_indexes as $oid => $value) {
			query_debug_timer_offset('data_query', __esc('Index found at OID: \'%s\' value: \'%s\'', $oid , $value));
		}
	}

	/* the last octet of the oid is the index by default */
	$index_parse_regexp = '/.*\.([0-9]+)$/';

	/* Filtered index by value */
	if (isset($snmp_queries['value_index_parse'])) {
		$raw_pattern = str_replace('VALUE/REGEXP:', '', $snmp_queries['value_index_parse']);
		$value_parse_regexp = '/' . str_replace('/', '\/', $raw_pattern) . '/';

		/* SECURITY: Prevent Regex Denial of Service (ReDoS) on imported patterns */
		$old_backtrack = ini_get('pcre.backtrack_limit');
		$old_recursion = ini_get('pcre.recursion_limit');
		ini_set('pcre.backtrack_limit', '10000');
		ini_set('pcre.recursion_limit', '10000');

		foreach ($snmp_indexes as $oid => $value) {
			$matched = @preg_match($value_parse_regexp, $value);

			if ($matched === false) {
				cacti_log('ERROR: Malformed or complex regex in Data Query (ReDoS prevented): ' . $value_parse_regexp, true, 'REINDEX');
				unset($snmp_indexes[$oid]);
			} elseif (!$matched) {
				unset($snmp_indexes[$oid]);
			}
		}

		ini_set('pcre.backtrack_limit', $old_backtrack);
		ini_set('pcre.recursion_limit', $old_recursion);
		query_debug_timer_offset('data_query', __esc('List of indexes filtered by value @ \'%s\' Index Count: %s', $snmp_queries['oid_index'] , cacti_sizeof($snmp_indexes)));

		/* show list of indices found */
		foreach ($snmp_indexes as $oid => $value) {
			query_debug_timer_offset('data_query', __esc('Filtered Index by value found at OID: \'%s\' value: \'%s\'', $oid , $value));
		}
	}

	/* parse the index if required */
	if (isset($snmp_queries['oid_index_parse'])) {
		$index_parse_regexp = '/' . str_replace('OID/REGEXP:', '', $snmp_queries['oid_index_parse']) . '/';

		$parsed_indexes = array();
		foreach ($snmp_indexes as $oid => $value) {
			if (preg_match($index_parse_regexp, $oid)) {
				$parsed_indexes[$oid] = preg_replace($index_parse_regexp, "\\1", $oid);
			}
		}

		$snmp_indexes = $parsed_indexes;
		query_debug_timer_offset('data_query', __esc('Filtering list of indexes @ \'%s\' Index Count: %s', $snmp_queries['oid_index'] , cacti_sizeof($snmp_indexes)));

		/* show list of indices found */
		foreach ($snmp_indexes as $oid => $value) {
			query_debug_timer_offset('data_query', __esc('Filtered Index found at OID: \'%s\' value: \'%s\'', $oid , $value));
		}
	}

	$snmp_index_lookup = data_query_index_lookup($snmp_indexes);

	/* set an array to host all updates */
	$output_array = array();

	/* invalidate rewrite_index cache */
	$data_query_rewrite_indexes_cache = array();

	$fields_processed = array();

	$empty_types = array();

	rewrite_snmp_enum_value(null);

	foreach ($snmp_queries['fields'] as $field_name => $field_array) {
		if (($field_array['direction'] == 'input' || $field_array['direction'] == 'input-output') && $field_array['source'] != 'index' && $field_array['method'] != 'get' &&
			(isset($field_array['rewrite_index']) || isset($field_array['oid_suffix']))) {
			$field_array['method'] = 'get';
			debug_log_insert('data_query', __esc('Fixing wrong \'method\' field for \'%s\' since \'rewrite_index\' or \'oid_suffix\' is defined',$field_name));
		}

		$rewrite_value = isset($field_array['rewrite_value']) ? $field_array['rewrite_value'] : null;

		if ((!isset($field_array['oid'])) && ($field_array['source'] == 'index')) {
			foreach ($snmp_indexes as $oid => $value) {
				query_debug_timer_offset('data_query', __esc('Inserting index data for field \'%s\' [value=\'%s\']' , $field_name, $value));

				$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $value, $value, '');
			}
		} elseif (($field_array['method'] == 'get') && ($field_array['direction'] == 'input' || $field_array['direction'] == 'input-output')) {
			query_debug_timer_offset('data_query', __esc('Located input field \'%s\' [get]',$field_name));

			if ($field_array['source'] == 'value' && !isset($field_array['rewrite_index'])) {
				$oid_rewrite_pattern = null;
				$oid_rewrite_replacement = null;

				if (isset($field_array['oid_rewrite_pattern']) && isset($field_array['oid_rewrite_replacement'])) {
					$oid_rewrite_pattern = '/' . str_replace('OID/REGEXP:', '', $field_array['oid_rewrite_pattern']) . '/';
					$oid_rewrite_replacement = $field_array['oid_rewrite_replacement'];
					query_debug_timer_offset('data_query', __esc('Found OID rewrite rule: \'s/%s/%s/\'', $oid_rewrite_pattern,$oid_rewrite_replacement));
				}

				foreach ($snmp_indexes as $oid => $index) {
					$oid = $field_array['oid'] . '.' . $index;
					$oid .= isset($field_array['oid_suffix']) ? ('.' . $field_array['oid_suffix']) : '';

					/* rewrite the oid if required */
					if (isset($oid_rewrite_pattern)) {
						$orig_oid = $oid;
						$oid = preg_replace($oid_rewrite_pattern, $oid_rewrite_replacement, $oid);
						query_debug_timer_offset('data_query', __esc('oid_rewrite at OID: \'%s\' new OID: \'%s\'', $orig_oid , $oid));
					}

					if (isset($field_array['output_format'])) {
						if ($field_array['output_format'] == 'hex') {
							$value_output_format = SNMP_STRING_OUTPUT_HEX;
						} elseif ($field_array['output_format'] == 'ascii') {
							$value_output_format = SNMP_STRING_OUTPUT_ASCII;
						} else {
							$value_output_format = SNMP_STRING_OUTPUT_GUESS;
						}

						$value = cacti_snmp_get($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
							$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'],
							$host['snmp_priv_passphrase'], $host['snmp_priv_protocol'], $host['snmp_context'],
							$host['snmp_port'], $host['snmp_timeout'], read_config_option('snmp_retries'), SNMP_POLLER, $host['snmp_engine_id'],
							$value_output_format);
					} else {
						$value = cacti_snmp_session_get($session, $oid);
					}

					query_debug_timer_offset('data_query', __esc('Executing SNMP get for data @ \'%s\' [value=\'%s\']', $oid, $value));

					$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $value, $index, $oid);
				}
			} elseif (isset($field_array['rewrite_index'])) {
				$rewritten_indexes = array();

				if (isset($field_array['rewrite_index'])) {
					$rewritten_indexes = data_query_rewrite_indexes($errmsg, $host_id, $snmp_query_id, $field_array['rewrite_index'], $snmp_indexes, $fields_processed);
					if (cacti_sizeof($errmsg)) {
						foreach ($errmsg as $message) {
							debug_log_insert('data_query', __esc('Field \'%s\' %s', $field_name,$message));
						}
					}
				}

				$values = array();

				foreach ($snmp_indexes as $index_oid => $index) {
					$oid = $field_array['oid'];
					if (isset($field_array['rewrite_index'])) {
						if (isset($rewritten_indexes[$index])) {
							$oid_suffix = $rewritten_indexes[$index];
						} else {
							// we failed to build rewritten index. warnings are sent already, just skip this index silently
							continue;
						}
						$oid .= '.' . $oid_suffix;
					} else {
						$oid .= '.' . $index;
					}

					$oid .= isset($field_array['oid_suffix']) ? ('.' . $field_array['oid_suffix']) : '';
					$value = null;
					if (substr($field_array['source'], 0, 11) == 'OID/REGEXP:') {
						$value = preg_replace('/' . str_replace('OID/REGEXP:', '', $field_array['source']) . '/', "\\1", $oid);
					} elseif (substr($field_array['source'], 0, 15) == 'OID2HEX/REGEXP:') {
						$value = preg_replace('/' . str_replace('OID2HEX/REGEXP:', '', $field_array['source']) . '/', "\\1", $oid);

						$parts    = explode('.', $value);
						$ip_value = '';

						foreach($parts as $idx => $part) {
							if (is_numeric($part)) {
								$parts[$idx] = substr(strtoupper('00' . dechex($part)), -2);
							} else {
								$parts[$idx] = substr(strtoupper('00' . $part), -2);
							}

							if ($idx % 2 == 0 && $idx > 0) {
								$ip_value .= ':' . $parts[$idx];
							} else {
								$ip_value .= $parts[$idx];
							}
						}
						$value    = implode(':', $parts);

						// Check for ip address and shorten
						if (is_ipaddress($ip_value)) {
							$value = data_query_shorten_ip($ip_value, $value);
						}
					}

					$values[] = array('value' => $value, 'index' => $index, 'oid' => $oid);
				}

				if (cacti_sizeof($values) > 0 && (substr($field_array['source'], 0, 13) == 'VALUE/REGEXP:' || $field_array['source'] == 'value')) {
					$oids = array();
					foreach ($values as $key => $value) {
						$oids[] = $value['oid'];
					}

					debug_log_insert('data_query', __esc('Executing SNMP get for %s oids (%s)' , cacti_count($oids), implode(', ', $oids)));

					$value_output_format = SNMP_STRING_OUTPUT_GUESS;
					if (isset($field_array['output_format'])) {
						if ($field_array['output_format'] == 'hex') {
							$value_output_format = SNMP_STRING_OUTPUT_HEX;
						} elseif ($field_array['output_format'] == 'ascii') {
							$value_output_format = SNMP_STRING_OUTPUT_ASCII;
						} else {
							$value_output_format = SNMP_STRING_OUTPUT_GUESS;
						}
					}

					if (!empty($value_output_format)) {
						foreach ($oids as $oid) {
							$results[$oid] = cacti_snmp_get($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
								$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'],
								$host['snmp_priv_passphrase'], $host['snmp_priv_protocol'], $host['snmp_context'],
								$host['snmp_port'], $host['snmp_timeout'], read_config_option('snmp_retries'), SNMP_POLLER, $host['snmp_engine_id'],
								$value_output_format);
						}
					} else {
						$results = cacti_snmp_session_walk($session, $oids);
					}

					if (!cacti_sizeof($results) && $field_name == $sort_field) {
						query_debug_timer_offset('data_query', __esc('Sort field returned no data for OID[%s], skipping.', $oid));
					} elseif (cacti_sizeof($results)) {
						foreach ($results as $key => $value) {
							debug_log_insert('data_query',
								__esc('Found result for data @ \'%s\' [value=\'%s\']',
								$key, $value));
						}

						foreach (array_keys($values) as $key) {
							if (isset($results[$values[$key]['oid']])) {
								$values[$key]['value'] = $results[$values[$key]['oid']];
								debug_log_insert('data_query',
									__esc('Setting result for data @ \'%s\' [key=\'%s\', value=\'%s\']',
									$values[$key]['oid'], $key, $values[$key]['value']));
							} else {
								debug_log_insert('data_query',
									__esc('Skipped result for data @ \'%s\' [key=\'%s\', value=\'%s\']',
									$values[$key]['oid'], $key, $values[$key]['value']));
							}
						}

						foreach ($values as $key => $value) {
							if (substr($field_array['source'], 0, 13) == 'VALUE/REGEXP:') {
								$values[$key]['value'] = preg_replace('/' . str_replace('VALUE/REGEXP:', '', $field_array['source']) . '/', "\\1", $values[$key]['value']);
							}
						}
					}
				}

				foreach ($values as $item) {
					debug_log_insert('data_query', __esc('Got SNMP get result for data @ \'%s\' [value=\'%s\'] (index: %s)', $item['oid'], $item['value'], $item['index']));
					$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $item['value'], $item['index'], $item['oid']);
				}

				$values = null;
			} elseif (substr($field_array['source'], 0, 13) == 'VALUE/REGEXP:') {
				foreach ($snmp_indexes as $oid => $index) {
					$oid = $field_array['oid'] .  '.' . $index;
					$oid .= isset($field_array['oid_suffix']) ? ('.' . $field_array['oid_suffix']) : '';

					if (isset($field_array['output_format'])) {
						if ($field_array['output_format'] == 'hex') {
							$value_output_format = SNMP_STRING_OUTPUT_HEX;
						} elseif ($field_array['output_format'] == 'ascii') {
							$value_output_format = SNMP_STRING_OUTPUT_ASCII;
						} else {
							$value_output_format = SNMP_STRING_OUTPUT_GUESS;
						}

						$value = cacti_snmp_get($host['hostname'], $host['snmp_community'], $oid, $host['snmp_version'],
							$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'],
							$host['snmp_priv_passphrase'], $host['snmp_priv_protocol'], $host['snmp_context'],
							$host['snmp_port'], $host['snmp_timeout'], read_config_option('snmp_retries'), SNMP_POLLER, $host['snmp_engine_id'],
							$value_output_format);
					} else {
						$value = cacti_snmp_session_get($session, $oid);
					}

					$value = preg_replace('/' . str_replace('VALUE/REGEXP:', '', $field_array['source']) . '/', "\\1", $value);

					query_debug_timer_offset('data_query', __esc('Executing SNMP get for data @ \'%s\' [value=\'$value\']', $oid, $value));

					$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $value, $index, $oid);
				}
			}
		} elseif ($field_array['method'] == 'walk' && ($field_array['direction'] == 'input' || $field_array['direction'] == 'input-output')) {
			debug_log_insert_section_start('data_query', __esc('Click to show Data Query output for field \'%s\'', $field_name), true);

			query_debug_timer_offset('data_query', __esc('Located input field \'%s\' [walk]', $field_name));

			if (isset($field_array['output_format'])) {
				if ($field_array['output_format'] == 'hex') {
					$value_output_format = SNMP_STRING_OUTPUT_HEX;
				} elseif ($field_array['output_format'] == 'ascii') {
					$value_output_format = SNMP_STRING_OUTPUT_ASCII;
				} else {
					$value_output_format = SNMP_STRING_OUTPUT_GUESS;
				}

				$data = cacti_snmp_walk($host['hostname'], $host['snmp_community'], $field_array['oid'], $host['snmp_version'],
					$host['snmp_username'], $host['snmp_password'], $host['snmp_auth_protocol'],
					$host['snmp_priv_passphrase'], $host['snmp_priv_protocol'], $host['snmp_context'],
					$host['snmp_port'], $host['snmp_timeout'], $host['ping_retries'], $walk_size, 'SNMP',
					$host['snmp_engine_id'], $value_output_format);

				$snmp_data = array();
				if (cacti_sizeof($data)) {
					foreach ($data as $d) {
						$snmp_data[$d['oid']] = $d['value'];
					}
				} elseif ($field_name == $sort_field) {
					query_debug_timer_offset('data_query', __esc('Sort field returned no data for OID[%s], skipping.', $field_array['oid']));
					continue;
				}
			} else {
				$snmp_data = cacti_snmp_session_walk($session, $field_array['oid']);

				if (!cacti_sizeof($snmp_data) && $field_name == $sort_field) {
					query_debug_timer_offset('data_query', __esc('Sort field returned no data for OID[%s], skipping.', $field_array['oid']));
					continue;
				}
			}

			query_debug_timer_offset('data_query', __esc('Executing SNMP walk for data @ \'%s\'', $field_array['oid']));

			if (preg_match('/^VALUE\/TABLE:(.*)/',$field_array['source'],$matches)) {
				preg_match_all('/([^:]+):([^:]+)/',$matches[1],$match_temp);
				$const_table = array_combine($match_temp[1],$match_temp[2]);
			}

			if (preg_match('/^value/i', $field_array['source'])) {
				if (cacti_sizeof($snmp_data)) {
					foreach ($snmp_data as $oid => $value) {
						$index_regex = (isset($field_array['oid_index_parse']) ? $field_array['oid_index_parse'] : $index_parse_regexp) . (isset($field_array['oid_suffix']) ? ('.' . $field_array['oid_suffix']) : '');
						if (!preg_match($index_regex, $oid)) {
							continue;
						}

						$snmp_index = preg_replace($index_regex,"\\1", $oid);

						if (isset($snmp_queries['value_index_parse'])) {
							if (!data_query_index_exists($snmp_index, $snmp_index_lookup)) {
								debug_log_insert('data_query', __esc('No index[%s] in value_index_parse, skipping.', $snmp_index));
								unset($snmp_data[$oid]);
								continue;
							}
						}

						$oid = $field_array['oid'] . ".$snmp_index" . (isset($field_array['oid_suffix']) ? ('.' . $field_array['oid_suffix']) : '');
						if ($field_name == 'ifOperStatus' || $field_name == 'ifAdminStatus') {
							switch(true) {
								case preg_match('/^(down|2)/i',$value):
									$value = 'Down';
									break;
								case preg_match('/^(up|1)/i',$value):
									$value = 'Up';
									break;
								case preg_match('/^(notpresent|6)/i',$value):
									$value = 'notPresent';
									break;
								default:
									$value = 'Testing';
							}
							$mode = 'value';
						} elseif (preg_match('/VALUE\/REGEXP:(.*)/', $field_array['source'], $matches)) {
							$modified_value = preg_replace('/' . $matches[1] . '/', "\\1", $value);
							$mode = 'regexp value parse';
						} elseif (preg_match('/^VALUE\/TEST:(.*):(.*):(.*)/', $field_array['source'], $matches)) {
							$modified_value = (strcmp($matches[1], $value) !== 0) ? $matches[3]:$matches[2];
							$mode = 'test value parse';
						} elseif (preg_match('/^VALUE\/TABLE:(.*)/',$field_array['source'])) {
							$modified_value = (array_key_exists($value, $const_table)) ? $const_table[$value]:'N/A';
							$mode = 'table value parse';
						} elseif (preg_match('/^VALUE\/HEX2IP:(\d+):(\d+)/', $field_array['source'], $matches)) {
							#$modified_value = substr(str_replace(':','',$value),$matches[1],$matches[2]);
							$modified_value = substr(preg_replace('/(:|HEX-)/','', $value), $matches[1], $matches[2]);
							$modified_value = implode('.', unpack ('C*', pack('H*', $modified_value)));
							$mode = 'hex2ip value parse';
						} else {
							$mode = 'value';
						}

						$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, isset($modified_value)?$modified_value:$value , $snmp_index, $oid);
						debug_log_insert('data_query', __esc('Found item [%s=\'%s\'] index: %s [from %s]', $field_name, isset($modified_value) ? "$modified_value ($value)":$value, $snmp_index, $mode));
						unset($modified_value);
					}
				}
			} elseif (substr($field_array['source'], 0, 11) == 'OID/REGEXP:') {
				if (cacti_sizeof($snmp_data)) {
					foreach ($snmp_data as $oid => $value) {
						$parse_value = preg_replace('/' . str_replace('OID/REGEXP:', '', $field_array['source']) . '/', "\\1", $oid);

						if (isset($snmp_queries['oid_index_parse'])) {
							$snmp_index = preg_replace($index_parse_regexp, "\\1", $oid);
						} elseif ((isset($value)) && ($value != '')) {
							$snmp_index = $value;
						}

						if (isset($snmp_queries['value_index_parse'])) {
							if (!data_query_index_exists($snmp_index, $snmp_index_lookup)) {
								debug_log_insert('data_query', __esc('No index[%s] in value_index_parse, skipping.', $snmp_index));
								unset($snmp_data[$oid]);
								continue;
							}
						}

						$oid = $field_array['oid'] .  '.' . $parse_value;

						/* rewrite octet strings */
						if (preg_match('/^\d{1,3}(\.\d{1,3}){2,}$/', $parse_value)) {
							$octets = explode('.', $parse_value);
							$size = array_shift($octets);

							if (cacti_count($octets) == $size) {
								$decoded = '';
								$isascii = true;

								foreach ($octets as $octet) {
									if (($octet <= 31) || ($octet >= 127)) {
										$isascii = false;
									} else {
										$decoded .= chr($octet);
									}
								}
								if ($isascii) {
									query_debug_timer_offset('data_query', __esc('Found OCTET STRING \'%s\' decoded value: \'%s\'', $parse_value, $decoded));
									$parse_value = $decoded;
								}
							}
						}

						debug_log_insert('data_query', __esc('Found item [%s=\'%s\'] index: %s [from regexp oid parse]', $field_name, $parse_value, $snmp_index));

						$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $parse_value, $snmp_index, $oid);
					}
				}
			} elseif (substr($field_array['source'], 0, 15) == 'OID2HEX/REGEXP:') {
				if (cacti_sizeof($snmp_data)) {
					foreach ($snmp_data as $oid => $value) {
						$parse_value = preg_replace('/' . str_replace('OID2HEX/REGEXP:', '', $field_array['source']) . '/', "\\1", $oid);

						if (isset($snmp_queries['oid_index_parse'])) {
							$snmp_index = preg_replace($index_parse_regexp, "\\1", $oid);
						} elseif ((isset($value)) && ($value != '')) {
							$snmp_index = $value;
						}

						if (isset($snmp_queries['value_index_parse'])) {
							if (!data_query_index_exists($snmp_index, $snmp_index_lookup)) {
								debug_log_insert('data_query', __esc('No index[%s] in value_index_parse, skipping.', $snmp_index));
								unset($snmp_data[$oid]);
								continue;
							}
						}

						$oid      = $field_array['oid'] .  '.' . $parse_value;
						$ip_value = '';

						// Check for an IPv6 Address or Hex String
						$parts = explode('.', $parse_value);
						foreach($parts as $idx => $part) {
							if (is_numeric($part)) {
								$parts[$idx] = substr(strtoupper('00' . dechex($part)), -2);
							} else {
								$parts[$idx] = substr(strtoupper('00' . $part), -2);
							}

							if ($idx % 2 == 0 && $idx > 0) {
								$ip_value .= ':' . $parts[$idx];
							} else {
								$ip_value .= $parts[$idx];
							}
						}
						$parse_value = implode(':', $parts);

						// Check for ip address and shorten
						if (is_ipaddress($ip_value)) {
							$parse_value = data_query_shorten_ip($ip_value, $parse_value);
						}

						debug_log_insert('data_query', __esc('Found item [%s=\'%s\'] index: %s [from regexp oid parse]', $field_name, $parse_value, $snmp_index));

						$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $parse_value, $snmp_index, $oid);
					}
				}
			} elseif (substr($field_array['source'], 0, 16) == 'OIDVALUE/REGEXP:') {
				$regex_array = explode(':', str_replace('OIDVALUE/REGEXP:', '', $field_array['source']));

				if (cacti_sizeof($snmp_data)) {
					foreach($snmp_data as $oid => $value) {
						$parse_value = preg_replace('/' . $regex_array[0] . '/', $regex_array[1], $oid);

						if (isset($snmp_queries['oid_index_parse'])) {
							$snmp_index = preg_replace($index_parse_regexp, "\\1", $oid);
						} elseif ((isset($value)) && ($value != '')) {
							$snmp_index = $value;
						}

						if (isset($snmp_queries['value_index_parse'])) {
							if (!data_query_index_exists($snmp_index, $snmp_index_lookup)) {
								debug_log_insert('data_query', __esc('No index[%s] in value_index_parse, skipping.', $snmp_index));
								unset($snmp_data[$oid]);
								continue;
							}
						}

						$oid = $field_array['oid'];

						debug_log_insert('data_query', __esc('Found item [%s=\'%s\'] index: %s [from regexp oid value parse]', $field_name, $parse_value, $snmp_index));

						$output_array[] = data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $parse_value, $snmp_index, $oid);
					}
				}
			}

			debug_log_insert_section_end('data_query');
		}

		$fields_processed[] = $field_name;
	}

	$session->close();

	if (!cacti_sizeof($output_array) || !data_query_identity_complete($host_id, $snmp_query_id, $snmp_indexes, $sort_field, $snmp_queries['fields'])) {
		return false;
	}

	return data_query_update_host_cache_from_buffer($host_id, $snmp_query_id, $output_array, $empty_types);
}

/**
 * Formats a data query record for insertion into the database. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $host_id The ID of the host associated with the data query.
 * @param int $snmp_query_id The ID of the SNMP query being processed.
 * @param string $field_name The name of the field being queried.
 * @param mixed $rewrite_value Optional value used to rewrite the SNMP field value.
 * @param string $value The value retrieved from the SNMP query.
 * @param string $snmp_index The SNMP index associated with the value.
 * @param string $oid The Object Identifier (OID) for the SNMP query.
 *
 * @return string A formatted string representing the data query record, ready for database
 *   insertion.
 */
function data_query_format_record($host_id, $snmp_query_id, $field_name, $rewrite_value, $value, $snmp_index, $oid) {
	global $data_query_rewrite_indexes_cache;
	if ($rewrite_value !== null) {
		$value = rewrite_snmp_enum_value($field_name, $value, $rewrite_value);
	}

	$hash = "$host_id@$snmp_query_id@$field_name";
	if (!isset($data_query_rewrite_indexes_cache[$hash])) {
		$data_query_rewrite_indexes_cache[$hash] = array();
	}

	$data_query_rewrite_indexes_cache[$hash][$snmp_index] = $value;
	if (mb_detect_encoding($value) === false) {
		$value = bin2hex($value);
	}

	return "($host_id, $snmp_query_id, " . db_qstr($field_name) . ', ' . db_qstr($value) . ', ' . db_qstr($snmp_index) . ', ' . db_qstr($oid) . ', 1)';
}

/**
 * Groups SNMP indexes into lookup buckets that reproduce the loose comparison of in_array(), so
 * index membership can be checked without a linear scan. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $indexes The indexes to group.
 *
 * @return array A map of bucket key to an index, or to an array of indexes that share the key.
 */
function data_query_index_lookup($indexes) {
	$lookup = array();
	foreach ($indexes as $index) {
		$key = data_query_index_key($index);
		if (!isset($lookup[$key])) {
			$lookup[$key] = $index;
		} else {
			if (!is_array($lookup[$key])) {
				$lookup[$key] = array($lookup[$key]);
			}
			$lookup[$key][] = $index;
		}
	}

	return $lookup;
}

/**
 * Returns the lookup bucket key for an SNMP index. Numeric spellings that compare equal, such
 * as "1" and "1.0", share a bucket; nonnumeric and multi-part indexes remain exact. Used as part
 * of Cacti's lib functionality.
 *
 * @param mixed $index The index to classify.
 *
 * @return string The bucket key.
 */
function data_query_index_key($index) {
	if (is_numeric($index)) {
		$number = (float) $index;
		return 'n:' . ($number == 0 ? '0' : sprintf('%.17g', $number));
	}

	return 's:' . $index;
}

/**
 * Checks whether an SNMP index is present in a lookup built by data_query_index_lookup(), using
 * the same loose comparison as in_array(). Used as part of Cacti's lib functionality.
 *
 * @param mixed $index  The index to look for.
 * @param array $lookup The lookup buckets.
 *
 * @return bool True when the index is present.
 */
function data_query_index_exists($index, $lookup) {
	$key = data_query_index_key($index);
	if (!isset($lookup[$key])) {
		return false;
	}

	// Float rounding can put distinct large integers in the same bucket.
	return is_array($lookup[$key]) ? in_array($index, $lookup[$key]) : $index == $lookup[$key];
}

/**
 * Checks that a new walk collected the identity of every data source whose index is still
 * present, before the walk replaces the previous host_snmp_cache. Used as part of Cacti's lib
 * functionality.
 *
 * A partial walk of an identity column, such as an ifXTable timeout, would otherwise orphan
 * data sources whose index still exists. Only the indexes that existing, non-orphaned data
 * sources reference are checked. A newly discovered index without the field, an index that is
 * gone, and a field that the data query XML no longer collects do not block the refresh, so
 * discovery and the sort field remap can continue.
 *
 * @param int    $host_id       The id of the device being queried.
 * @param int    $snmp_query_id The id of the data query being refreshed.
 * @param array  $indexes       The indexes returned by the current walk or script.
 * @param string $sort_field    The sort field used for data sources that have no index type.
 * @param array  $xml_fields    The field definitions of the data query XML.
 *
 * @return bool True when the new cache may replace the previous one, false to retain it.
 */
function data_query_identity_complete($host_id, $snmp_query_id, $indexes, $sort_field, $xml_fields) {
	global $data_query_rewrite_indexes_cache;

	if (!cacti_sizeof($indexes)) {
		return false;
	}

	$sources = db_fetch_assoc_prepared('SELECT DISTINCT COALESCE(did.value, ?) AS field_name, dl.snmp_index
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dl.id
		LEFT JOIN data_input_fields AS dif
		ON dif.data_input_id = dtd.data_input_id AND dif.data_name = "index_type"
		LEFT JOIN data_input_data AS did
		ON did.data_template_data_id = dtd.id AND did.data_input_field_id = dif.id
		WHERE dl.host_id = ? AND dl.snmp_query_id = ? AND dl.orphan = 0 AND dl.snmp_index != ""',
		array($sort_field, $host_id, $snmp_query_id));

	if ($sources === false) {
		return false;
	}

	$walked    = data_query_index_lookup($indexes);
	$collected = array();

	foreach ($sources as $source) {
		$name = $source['field_name'];

		// No walk can supply a field the XML does not collect; the remap and orphan logic owns it.
		if (!isset($xml_fields[$name]['direction']) ||
			($xml_fields[$name]['direction'] != 'input' && $xml_fields[$name]['direction'] != 'input-output')) {
			continue;
		}

		if (!data_query_index_exists($source['snmp_index'], $walked)) {
			continue;
		}

		if (!isset($collected[$name])) {
			$values = $data_query_rewrite_indexes_cache["$host_id@$snmp_query_id@$name"] ?? array();
			$valid_indexes = array();
			foreach ($values as $index => $value) {
				if ($value !== false && $value !== null) {
					$valid_indexes[] = $index;
				}
			}
			$collected[$name] = data_query_index_lookup($valid_indexes);
		}

		if (!data_query_index_exists($source['snmp_index'], $collected[$name])) {
			cacti_log("ERROR: Device[$host_id] DQ[$snmp_query_id] identity field [$name] is missing for index [" . $source['snmp_index'] . ']. Retaining the previous data query cache.', false, 'REINDEX');
			return false;
		}
	}

	return true;
}

/**
 * Validates if a given string contains only Unicode letters, numbers, whitespace, and a specific
 * set of special characters. Used as part of Cacti's lib functionality.
 *
 * @param string $value The input string to validate.
 *
 * @return int Returns 1 if the string matches the pattern, 0 if it does not.
 */
function data_query_ctype_print_unicode($value) {
	$pattern = "~^[\pL\pN\s\"\~" . preg_quote("!#$%&'()*+,-./:;<=>?@[\]^_`{|}´") . "]+$~u";

	return preg_match($pattern, $value);
}

/**
 * Updates the SNMP host cache for a specific host and SNMP query using the provided data buffer.
 * Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The ID of the host whose SNMP cache is being updated.
 * @param int $snmp_query_id The ID of the SNMP query associated with the cache entries.
 * @param mixed &$output_array An array of records to be inserted or updated in the cache. Each record
 *   should be a string formatted as: "(host_id, snmp_query_id, field_name, field_value, snmp_index,
 *   oid, present)".
 * @param mixed &$empty_types An array of field names to be marked as present in the cache.
 *
 * @return bool Whether the cache update succeeded.
 */
function data_query_update_host_cache_from_buffer($host_id, $snmp_query_id, &$output_array, &$empty_types) {
	global $database_last_error;

	$attempts = 3;

	for ($attempt = 1; $attempt <= $attempts; $attempt++) {
		$database_last_error = '';
		$started             = false;

		try {
			if (!db_begin_transaction()) {
				return false;
			}
			$started = true;

			// Serialize replacements even when the cache does not contain any rows yet.
			if (!db_fetch_cell_prepared('SELECT host_id FROM host_snmp_query
				WHERE host_id = ? AND snmp_query_id = ? FOR UPDATE',
				array($host_id, $snmp_query_id), '', false)) {
				throw new RuntimeException('Data query association is unavailable');
			}

			// Do not retry an individual statement after InnoDB rolls back a deadlock.
			if (!db_execute_prepared('UPDATE host_snmp_cache SET present = 0
				WHERE host_id = ? AND snmp_query_id = ?', array($host_id, $snmp_query_id), false)) {
				throw new RuntimeException('Unable to mark cache rows');
			}

			$sql_prefix = 'INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid, present) VALUES';
			$sql_suffix = ' ON DUPLICATE KEY UPDATE field_value=VALUES(field_value), oid=VALUES(oid), present=VALUES(present)';
			$max_packet = 256000 - 1024;
			$overhead   = strlen($sql_prefix) + strlen($sql_suffix);
			$buffer     = '';

			foreach ($output_array as $record) {
				$delim = $buffer === '' ? ' ' : ', ';
				if ($buffer !== '' && $overhead + strlen($buffer) + strlen($delim) + strlen($record) > $max_packet) {
					if (!db_execute($sql_prefix . $buffer . $sql_suffix, false)) {
						throw new RuntimeException('Unable to write cache batch');
					}
					$buffer = '';
					$delim  = ' ';
				}
				$buffer .= $delim . $record;
			}

			if ($buffer !== '' && !db_execute($sql_prefix . $buffer . $sql_suffix, false)) {
				throw new RuntimeException('Unable to write cache batch');
			}

			foreach ($empty_types as $field) {
				if (!db_execute_prepared('UPDATE host_snmp_cache SET present = 1
					WHERE host_id = ? AND snmp_query_id = ? AND field_name = ?',
					array($host_id, $snmp_query_id, $field), false)) {
					throw new RuntimeException('Unable to retain cache field');
				}
			}

			if (!db_execute_prepared('DELETE FROM host_snmp_cache
				WHERE host_id = ? AND snmp_query_id = ? AND present = 0',
				array($host_id, $snmp_query_id), false) || !db_commit_transaction()) {
				throw new RuntimeException('Unable to commit cache replacement');
			}

			return true;
		} catch (Throwable $e) {
			if ($started) {
				try {
					db_rollback_transaction();
				} catch (Throwable $rollback_error) {
					// A deadlock or disconnected server can already have rolled it back.
				}
			}

			// Parallel discovery of neighbouring devices can deadlock on gap locks; run the whole transaction again.
			$retry = $attempt < $attempts && preg_match('/(?:Error|error:|failure:) (?:1205|1213)\b/', (string) $database_last_error);

			cacti_log(($retry ? 'WARNING' : 'ERROR') . ": Device[$host_id] DQ[" . $snmp_query_id . '] host_snmp_cache refresh failed: ' . $e->getMessage() .
				($retry ? " (lock conflict, retrying, attempt $attempt of $attempts)" : ''), false, 'REINDEX');

			if (!$retry) {
				return false;
			}

			usleep(random_int(100000, 300000) * $attempt);
		}
	}

	return false;
}

/**
 * Returns array of rewritten indexes. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$errmsg Array that will contain warnings if any.
 * @param int $host_id The ID of the host for which the SNMP query is being processed.
 * @param int $snmp_query_id The ID of the SNMP query being processed.
 * @param string $rewrite_index Value of <rewrite_index> from data query XML.
 * @param array|string $snmp_indexes Array of snmp indexes as it used in query_snmp_host() or
 *   single index.
 * @param array|bool $fields_processed Array of field names that are already processed in
 *   query_snmp_host(), refusing non-processed (e.g. stale) fields to be used as index rewrite
 *   source.
 *
 * @return array|string|null (array) of original snmp indexes associated with rewritten ones.
 *
 * @throws Exception This function does not explicitly throw exceptions, but database or other errors
 */

function data_query_rewrite_indexes(&$errmsg, $host_id, $snmp_query_id, $rewrite_index, $snmp_indexes, $fields_processed = false) {
	global $data_query_rewrite_indexes_cache;

	$errmsg = array();
	$oid_items = explode('.', $rewrite_index);
	$chain_indexes = array();

	if (!is_array($data_query_rewrite_indexes_cache))
		$data_query_rewrite_indexes_cache = array();

	if (cacti_sizeof($oid_items)) {
		foreach ($oid_items as $item) {
			$matches = array();
			if (preg_match('/^\|query_([^|]+)\|$/', $item, $matches)) {
				$iv = $matches[1];
				if (is_array($fields_processed) && !in_array($iv, $fields_processed)) {
					$errmsg[] = "rewrite_index='$rewrite_index': '$iv' is not processed yet, could not use it as index source";
						continue;
				}

				if (!isset($chain_indexes[$iv])) {
					$hash =  "$host_id@$snmp_query_id@$iv";
					if (!isset($data_query_rewrite_indexes_cache[$hash])) {
						$data_query_rewrite_indexes_cache[$hash] = array();

						/* the table still holds the last run, so a field that returned nothing in this run has no values */
						$field_values = is_array($fields_processed) ? array() : db_fetch_assoc_prepared("SELECT snmp_index, field_value
							FROM host_snmp_cache
							WHERE host_id = ?
							AND snmp_query_id = ?
							AND field_name = ?",
							array($host_id, $snmp_query_id, $iv));

						if (cacti_sizeof($field_values)) {
							foreach ($field_values as $field_item) {
								$data_query_rewrite_indexes_cache[$hash][$field_item['snmp_index']] = $field_item['field_value'];
							}
						} else {
							$errmsg[] = " field '$iv' was not found either in cache nor in DB";
						}
					}
					$chain_indexes[$iv] = $data_query_rewrite_indexes_cache[$hash];
				}
			}
		}
	}

	$out = array();
	$numeric_output = false;
	if (!is_array($snmp_indexes)) {
		$snmp_indexes = array($snmp_indexes);
		$numeric_output = true;
	}
	foreach ($snmp_indexes as $oid => $num_index) {
		$index = $rewrite_index;
		foreach ($chain_indexes as $key => $values) {
			if (isset($values[$num_index]) && preg_match('/^[0-9.]+$/', $values[$num_index])) {
				$index = str_replace("|query_$key|", trim($values[$num_index]), $index);
			} else {
				$errmsg[] = "@'" . $num_index . "': could not load value of '$key'";
			}
		}

		$index = str_replace('|index|', trim($num_index), $index);
		if (!preg_match('/^[0-9.]*$/', $index)) {
			$errmsg[] = "@'" . $num_index ."': some portions of rewrite_index field were not parsed: '$index'";
			continue;
		}
		if ($numeric_output) {
			return $index;
		}
		$out[$num_index] = $index;
	}
	if ($numeric_output) {
		return null;
	}
	return $out;
}

/**
 * Returns rewritten $value based on rewrite map. Used as part of Cacti's lib functionality.
 *
 * @param string|null $field_name Name of field being rewritten, used for cache purposes.
 * @param string|null $value Value to be translated.
 * @param mixed $map Translation map in serialize()/array form.
 *
 * @return string|null Rewritten value if possible, original one otherwise.
 *
 * @throws Exception If the translation map cannot be parsed.
 */
function rewrite_snmp_enum_value($field_name, $value = null, $map = null) {
	static $mapcache = array();

	if ($field_name === null) {
		$mapcache = array();

		return null;
	}

	if (is_array($map)) { # produced from XML, needs to be reformatted
		$newmap = array();

		foreach ($map as $index => $item) {
			if (!isset($item['match']) || !isset($item['replace'])) {
				debug_log_insert('data_query', __esc('Bogus rewrite_value item found, index=\'%s\'', $index));
				continue;
			}

			$newmap[$item['match']] = $item['replace'];
		}

		$map = $newmap;
	} else {
		$map = cacti_unserialize($map);
	}

	if ($map === false || !is_array($map)) {
		debug_log_insert('data_query', __esc('Could not parse translation map (rewrite_value)'));
		return $value;
	}

	if (!isset($mapcache[$field_name])) {
		$mapcache[$field_name] = array();
		foreach ($map as $src => $dst) {
			if (preg_match('/^REGEXP(NC)?:(.*)$/', $src, $matches)) {
				if ($matches[1] == 'NC') {
					$src = '/' . str_replace('/', '\/', $matches[2]) . '/i';
				} else {
					$src = '/' . str_replace('/', '\/', $matches[2]) . '/';
				}
			} else {
				/* the text itself always matches, and older XML files also use it as an expression */
				$literal = preg_quote($src, '/');
				$pattern = str_replace('/', '\/', $src);

				if (@preg_match('/^(?:' . $pattern . ')$/', '') === false) {
					$src = '/^' . $literal . '$/';
				} else {
					$src = '/^(?:' . $pattern . '|' . $literal . ')$/';
				}
			}

			$mapcache[$field_name][$src] = $dst;
		}
	}

	foreach ($mapcache[$field_name] as $src => $dst) {
		if (preg_match($src, $value)) {
			$nvalue = preg_replace($src, $dst, $value);
			debug_log_insert('data_query', __esc('rewrite_value: \'%s\' => \'%s\'', $value, $nvalue));
			$value = $nvalue;
			break;
		}
	}

	return $value;
}

/**
 * Returns an array containing the data query ID and index value given a data query index
 * type/value combination and a host ID. Used as part of Cacti's lib functionality.
 *
 * @param string $index_type The name of the index to match.
 * @param string $index_value The value of the index to match.
 * @param int $host_id (int) the host ID to match.
 * @param int $data_query_id (int) the data query ID to match.
 *
 * @return string|null (array) the data query ID and index that matches the three arguments.
 */
function data_query_index($index_type, $index_value, $host_id, $data_query_id) {
	return db_fetch_cell_prepared("SELECT snmp_index
		FROM host_snmp_cache
		WHERE field_name = ?
		AND field_value = ?
		AND host_id = ?
		AND snmp_query_id = ?
		ORDER BY HEX(field_value) = HEX(?) DESC, snmp_index",
		array($index_type, $index_value, $host_id, $data_query_id, $index_value));
}

/**
 * Returns an array containing data query information for a given data source. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $data_template_data_id The ID of the data source to retrieve information for.
 *
 * @return array (array) an array that looks like: Array ( [index_type] => ifIndex [index_value]
 *   => 3 [output_type] => 13 ).
 */
function data_query_field_list($data_template_data_id) {
	if (!is_numeric($data_template_data_id)) {
		return 0;
	}

	$field = db_fetch_assoc_prepared("SELECT dif.type_code, did.value
		FROM data_input_fields AS dif
		INNER JOIN data_input_data AS did
		ON dif.id=did.data_input_field_id
		WHERE did.data_template_data_id = ?
		AND dif.type_code IN ('index_type','index_value','output_type')", array($data_template_data_id));

	$field = array_rekey($field, 'type_code', 'value');

	if ((!isset($field['index_type'])) || (!isset($field['index_value'])) || (!isset($field['output_type']))) {
		return 0;
	} else {
		return $field;
	}
}

/**
 * Encodes a data query index value so that it can be included inside of a form. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $index The index name to encode.
 *
 * @return string The encoded data query index.
 */
function encode_data_query_index($index) {
	return md5($index);
}

/**
 * Decodes a data query index value so that it can be read from a form. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $encoded_index The index that was encoded with encode_data_query_index() the id
 *   of the host that this index belongs to.
 * @param int $data_query_id The id of the data query that this index belongs to.
 * @param int $host_id The ID of the host associated with the SNMP index.
 *
 * @return mixed The decoded data query index.
 */
function decode_data_query_index($encoded_index, $data_query_id, $host_id) {
	/* yes, i know MySQL has a MD5() function that would make this a bit quicker. however i would like to
	keep things abstracted for now so Cacti works with ADODB fully when i get around to porting my db calls */
	$indexes = db_fetch_assoc_prepared('SELECT snmp_index
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		GROUP BY snmp_index', array($host_id, $data_query_id));

	if (cacti_sizeof($indexes)) {
		foreach ($indexes as $index) {
			if (encode_data_query_index($index['snmp_index']) == $encoded_index) {
				return $index['snmp_index'];
			}
		}
	}
}

/**
 * Updates the local data query cache for each graph AND data source tied to this host/data query.
 * Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The id of the host to refresh.
 * @param int $data_query_id The id of the data query to refresh.
 *
 * @return void No value is returned.
 */
function update_data_query_cache($host_id, $data_query_id) {
	$graphs = db_fetch_assoc_prepared('SELECT *
		FROM graph_local
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $data_query_id));

	if (cacti_sizeof($graphs)) {
		foreach ($graphs as $graph) {
			update_graph_data_query_cache($graph['id'], $host_id, $data_query_id, $graph['snmp_index']);
		}
	}

	query_debug_timer_offset('data_query', __esc('Update graph data query cache complete'));

	$data_sources = db_fetch_assoc_prepared('SELECT *
		FROM data_local
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $data_query_id));

	if (cacti_sizeof($data_sources) > 0) {
		foreach ($data_sources as $data_source) {
			$changed = update_data_source_data_query_cache($data_source['id'], $host_id, $data_query_id, $data_source['snmp_index']);
			if ($changed) {
				update_poller_cache($data_source, true);
			}
		}
	}

	query_debug_timer_offset('data_query', __esc('Re-Indexing Data Query complete'));
}

/**
 * Updates the local data query cache for a particular graph. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_graph_id The id of the graph to update the data query cache for.
 * @param int $host_id The ID of the host associated with the graph. If not provided, it will be
 *   fetched from the database.
 * @param int $data_query_id The ID of the data query. If not provided, it will be fetched based
 *   on the graph's output type.
 * @param string $previous_index The previous index value. If the current index differs from this
 *   value, the graph's index will be updated.
 *
 * @return void No value is returned.
 */
function update_graph_data_query_cache($local_graph_id, $host_id = '', $data_query_id = '', $previous_index = '') {
	global $data_query_id_cache;

	if ((!is_array($data_query_id_cache)) || cacti_sizeof($data_query_id_cache) == 0) {
		$data_query_id_cache = array_rekey(
			db_fetch_assoc('SELECT id, snmp_query_id
				FROM snmp_query_graph'),
			'id', 'snmp_query_id'
		);
	}

	if (empty($host_id)) {
		$host_id = db_fetch_cell_prepared('SELECT host_id
			FROM graph_local
			WHERE id = ?',
			array($local_graph_id));
	}

	$field = data_query_field_list(db_fetch_cell_prepared('SELECT dtd.id
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON gti.task_item_id=dtr.id
		INNER JOIN data_template_data AS dtd
		ON dtr.local_data_id=dtd.local_data_id
		WHERE gti.local_graph_id = ?
		LIMIT 1',
		array($local_graph_id)));

	if (empty($field)) {
		return;
	}

	if (empty($data_query_id)) {
		$data_query_id = db_fetch_cell_prepared('SELECT snmp_query_id
			FROM snmp_query_graph
			WHERE id = ?',
			array($field['output_type']));
	}

	$current_index = data_query_index($field['index_type'], $field['index_value'], $host_id, $data_query_id);

	if ($data_query_id != 0 && $current_index != '' && $current_index != $previous_index) {
		/* set the index to the new index */
		db_execute_prepared('UPDATE graph_local
			SET snmp_query_id = ?,
			snmp_index = ?
			WHERE id = ?',
			array($data_query_id, $current_index, $local_graph_id));

		/* update graph title cache */
		update_graph_title_cache($local_graph_id);
	}
}

/**
 * Updates the local data query cache for a particular data source. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_data_id The id of the data source to update the data query cache for.
 * @param int $host_id The ID of the host associated with the data source. If not provided, it
 *   will be fetched from the database.
 * @param int $data_query_id The ID of the SNMP query. If not provided, it will be determined
 *   based on the data source's output type.
 * @param string $previous_index The previous index value. If the current index matches the
 *   previous index, no update will occur.
 *
 * @return bool Returns true if the data query cache was updated successfully, false otherwise.
 */
function update_data_source_data_query_cache($local_data_id, $host_id = '', $data_query_id = '', $previous_index = '') {
	global $data_query_id_cache;

	if ((!is_array($data_query_id_cache)) || cacti_sizeof($data_query_id_cache) == 0) {
		$data_query_id_cache = array_rekey(
			db_fetch_assoc('SELECT id, snmp_query_id
				FROM snmp_query_graph'),
			'id', 'snmp_query_id'
		);
	}

	if (empty($host_id)) {
		$host_id = db_fetch_cell_prepared('SELECT host_id
			FROM data_local
			WHERE id = ?',
			array($local_data_id));
	}

	$field = data_query_field_list(db_fetch_cell_prepared('SELECT
		data_template_data.id
		FROM data_template_data
		WHERE data_template_data.local_data_id = ?',
		array($local_data_id)));

	if (empty($field)) {
		return false;
	}

	if (empty($data_query_id)) {
		$data_query_id = db_fetch_cell_prepared('SELECT snmp_query_id
			FROM snmp_query_graph
			WHERE id = ?',
			array($field['output_type']));
	}

	$current_index = data_query_index($field['index_type'], $field['index_value'], $host_id, $data_query_id);

	if ($data_query_id != 0 && $current_index != '' && $current_index != $previous_index) {
		/* set the index to the new index */
		db_execute_prepared('UPDATE data_local
			SET snmp_query_id = ?,
			snmp_index = ?,
			orphan = 0
			WHERE id = ?',
			array($data_query_id, $current_index, $local_data_id));

		/* update data source title cache */
		update_data_source_title_cache($local_data_id);

		return true;
	}

	return false;
}

/**
 * Obtains a list of indexes for a host/data query that is sorted by the chosen index field and
 * formatted using the data query index title format. Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The id of the host which contains the data query.
 * @param int $data_query_id The id of the data query to retrieve a list of indexes for.
 *
 * @return array An array formatted like the following: $arr[snmp_index] = 'formatted data query
 *   index string'.
 */
function get_formatted_data_query_indexes($host_id, $data_query_id) {
	global $config;

	include_once($config['library_path'] . '/sort.php');

	if (empty($data_query_id)) {
		return array('' => __('Unknown Index'));
	}

	/* from the xml; cached in 'host_snmp_query' */
	if ($host_id > 0) {
		$sort_cache = db_fetch_row_prepared('SELECT sort_field, title_format
			FROM host_snmp_query
			WHERE host_id = ?
			AND snmp_query_id = ?',
			array($host_id, $data_query_id));
	} else {
		$sort_cache = db_fetch_row_prepared('SELECT sort_field, title_format
			FROM host_snmp_query
			WHERE snmp_query_id = ?
			LIMIT 1',
			array($data_query_id));
	}

	/* in case no unique index is available, fallback to first field in XML */
	if (empty($sort_cache['sort_field'])) {
		$snmp_queries = get_data_query_array($data_query_id);
		$sort_cache = array('sort_field' => '', 'title_format' => '');
		if (cacti_sizeof($snmp_queries) && isset($snmp_queries['index_order'])) {
			$i = explode(':', $snmp_queries['index_order']);
			if (cacti_sizeof($i) > 0) {
				$sort_cache['sort_field'] = array_shift($i);
			}
		}
	}

	/* get a list of data query indexes AND the field value that we are supposed
	to sort */
	if ($host_id > 0) {
		$sort_field_data = array_rekey(db_fetch_assoc_prepared('SELECT gl.snmp_index, hsc.field_value
			FROM graph_local AS gl
			INNER JOIN host_snmp_cache AS hsc
			ON gl.host_id=hsc.host_id
			AND gl.snmp_query_id=hsc.snmp_query_id
			AND gl.snmp_index=hsc.snmp_index
			WHERE gl.snmp_query_id = ?
			AND gl.host_id = ?
			AND hsc.field_name = ?
			GROUP BY gl.snmp_index',
			array($data_query_id, $host_id, $sort_cache['sort_field'])), 'snmp_index', 'field_value');
	} else {
		$sort_field_data = array_rekey(db_fetch_assoc_prepared('SELECT DISTINCT gl.snmp_index, hsc.field_value
			FROM graph_local AS gl
			INNER JOIN host_snmp_cache AS hsc
			ON gl.host_id=hsc.host_id
			AND gl.snmp_query_id=hsc.snmp_query_id
			AND gl.snmp_index=hsc.snmp_index
			WHERE gl.snmp_query_id = ?
			AND hsc.field_name = ?
			GROUP BY gl.snmp_index',
			array($data_query_id, $sort_cache['sort_field'])), 'snmp_index', 'field_value');
	}

	/* sort the data using the 'data query index' sort algorithm */
	uasort($sort_field_data, 'usort_data_query_index');

	$sorted_results = array();

	foreach ($sort_field_data as $snmp_index => $sort_field_value) {
		$sorted_results[$snmp_index] = substitute_snmp_query_data($sort_cache['title_format'], $host_id, $data_query_id, $snmp_index);
	}

	return $sorted_results;
}

/**
 * Obtains a single index for a host/data query/data query index that is formatted using the data
 * query index title format. Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The id of the host which contains the data query.
 * @param int $data_query_id The id of the data query which contains the data query index.
 * @param string $data_query_index The index to retrieve the formatted name for.
 *
 * @return string A string containing the formatted name for the given data query index.
 */
function get_formatted_data_query_index($host_id, $data_query_id, $data_query_index) {
	/* from the xml; cached in 'host_snmp_query' */
	$sort_cache = db_fetch_row_prepared('SELECT sort_field, title_format
		FROM host_snmp_query
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $data_query_id));

	return substitute_snmp_query_data($sort_cache['title_format'], $host_id, $data_query_id, $data_query_index);
}

/**
 * Calculates or sets the 'index_order' key in the provided raw XML array. Used as part of Cacti's
 * lib functionality.
 *
 * @param mixed &$raw_xml The raw XML data array passed by reference. It may be modified to include the
 *   'index_order' key if it is not already set.
 *
 * @return void No value is returned.
 */
function calculate_or_set_index_order(&$raw_xml) {
	if (!isset($raw_xml['index_order']) && isset($raw_xml['fields']) && is_array($raw_xml['fields'])) {
		foreach($raw_xml['fields'] as $name => $attribs) {
			/* only an input field can be a sort field, as verify_index_order() requires */
			if (isset($attribs['source']) && $attribs['source'] == 'index' &&
				isset($attribs['direction']) && ($attribs['direction'] == 'input' || $attribs['direction'] == 'input-output')) {
				$raw_xml['index_order']         = $name;
				$raw_xml['index_order_derived'] = true;
				break;
			}
		}
	}
}

/**
 * Builds an ordered list of data query index types that are valid given a list of data query
 * indexes that will be checked against the data query cache. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $host_id The id of the host which contains the data query.
 * @param int $data_query_id The id of the data query to build the type list from.
 *
 * @return array An array of data query types either ordered or unordered depending on whether the
 *   xml file has a manual ordering preference specified.
 *
 * @throws Exception If database queries fail or unexpected conditions occur.
 */
function get_ordered_index_type_list($host_id, $data_query_id) {
	$raw_xml = get_data_query_array($data_query_id);

	/* invalid xml check */
	if ((!is_array($raw_xml)) || (cacti_sizeof($raw_xml) == 0)) {
		return array();
	}

	$order_found     = true;
	$order_unknown   = false;
	$nonunique       = false;
	$oid_index       = false;
	$avail_indexes   = array();

	/* an index_order that the XML file does not name is only a first choice, so
	 * every input field is checked, as when the XML file names no order */
	$derived = !empty($raw_xml['index_order_derived']);

	if (isset($raw_xml['oid_index'])) {
		$oid_index = $raw_xml['oid_index'];
	}

	if (isset($raw_xml['index_order_type'])) {
		switch ($raw_xml['index_order_type']) {
		/* the type names the display order of the fields, it does not limit
		 * which field may be the sort field */
		case 'numeric':
		case 'alpha':
		case 'alphabetic':
		case 'alphanumeric':
			break;
		default:
			cacti_log('WARNING: Unknown index_order_type of ' . $raw_xml['index_order_type'] . " found for Device[$host_id], DQ[$data_query_id].  Permitted types are [alpha:numeric:alphanumeric].  Data collection can be impacted.", false, 'REINDEX');
			$order_unknown = true;

		}

		if ($derived) {
			$order_found = false;
		} elseif (isset($raw_xml['index_order'])) {
			$avail_indexes = explode(':', $raw_xml['index_order']);
		}

		if (read_config_option('data_source_trace') == 'on') {
			cacti_log("Available Sort Fields for Re-Index for Device[$host_id], DQ[$data_query_id] are [" . ($raw_xml['index_order'] ?? '') . "]", false, 'DSTRACE');
		}

	} elseif (!isset($raw_xml['arg_index'])) {
		cacti_log("WARNING: Missing index_order_type XML tag for Device[$host_id], DQ[$data_query_id].  Permitted types [alpha:numeric:alphanumeric].  If a monitored object changes it's index, those changes will not be detected.", false, 'REINDEX');
		$order_found = false;
	}

	if (cacti_sizeof($avail_indexes) == 1) {
		if (read_config_option('data_source_trace') == 'on') {
			cacti_log("Only One possible Sort Field found during Re-Index for Device[$host_id], DQ[$data_query_id]", false, 'DSTRACE');
		}

		return $avail_indexes;
	}

	$xml_outputs = array();

	/* check for nonunique query parameter, set value */
	if (isset($raw_xml['index_type']) && $raw_xml['index_type'] == 'nonunique') {
		$nonunique = true;

		if (read_config_option('data_source_trace') == 'on') {
			cacti_log("Non-Uniqueue Specified during Re-Index for Device[$host_id], DQ[$data_query_id]", false, 'DSTRACE');
		}
	}

	$num_indexes = db_fetch_cell_prepared('SELECT COUNT(DISTINCT snmp_index)
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $data_query_id));

	/* list each of the input fields for this snmp query */
	foreach ($raw_xml['fields'] as $field_name => $field_array) {
		if ($field_array['direction'] == 'input' || $field_array['direction'] == 'input-output') {
			if (isset($field_array['oid']) && $oid_index == $field_array['oid']) {
				// this is a suitable sort_field
				if (read_config_option('data_source_trace') == 'on') {
					cacti_log("Field Name '$field_name' is an SNMP index and suitable Re-Index for Device[$host_id], DQ[$data_query_id]", false, 'DSTRACE');
				}

				array_push($xml_outputs, $field_name);
				continue;
			} elseif ($order_found && array_search($field_name, $avail_indexes) === false) {
				// This is not a suitable index field
				if (read_config_option('data_source_trace') == 'on') {
					cacti_log("Field Name '$field_name' found not suitable during Re-Index for Device[$host_id], DQ[$data_query_id]", false, 'DSTRACE');
				}

				continue;
			}

			// Check for a non-unique sort field
			$unique = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM (
					SELECT field_value, COUNT(*) AS totals
					FROM host_snmp_cache
					WHERE host_id = ?
					AND snmp_query_id = ?
					AND field_name = ?
					GROUP BY field_value
					HAVING totals > 1
				) AS totals',
				array($host_id, $data_query_id, $field_name));

			$total_unique = db_fetch_cell_prepared('SELECT COUNT(DISTINCT field_value)
				FROM host_snmp_cache
				WHERE host_id = ?
				AND snmp_query_id = ?
				AND field_name = ?',
				array($host_id, $data_query_id, $field_name));

			/* If the entries are not unique and non-unique is
			 * not specified, skip this sort field
			 */
			if ($unique > 0 && !$nonunique) {
				if (read_config_option('data_source_trace') == 'on') {
					cacti_log("Field Name '$field_name' found not suitable.  Non-unique and nonunique not specified during Re-Index for Device[$host_id], DQ[$data_query_id]", false, 'DSTRACE');
				}

				continue;
			}

			if ($total_unique != $num_indexes) {
				if (read_config_option('data_source_trace') == 'on') {
					cacti_log("Field Name '$field_name' found not suitable.  The Sort field does not have sufficient values for Device[$host_id], DQ[$data_query_id]", false, 'DSTRACE');
				}

				continue;
			}

			if (read_config_option('data_source_trace') == 'on') {
				cacti_log("Field Name '$field_name' found suitable during Re-Index for Device[$host_id], DQ[$data_query_id]", false, 'DSTRACE');
			}

			array_push($xml_outputs, $field_name);
		}
	}

	$return_array = array();

	// Reorder the sort fields by desired order
	if (cacti_sizeof($avail_indexes)) {
		foreach($avail_indexes as $index) {
			if (array_search($index, $xml_outputs) !== false) {
				$return_array[] = $index;
			}
		}
	} else {
		$return_array = $xml_outputs;
	}

	/* the derived field stays the first choice when it is suitable */
	if ($derived && in_array($raw_xml['index_order'], $return_array, true)) {
		$return_array = array_values(array_unique(array_merge(array($raw_xml['index_order']), $return_array)));
	}

	return $return_array;
}

/**
 * Updates the sort cache for a particular host/data query combination. this works by fetching a
 * list of valid data query index types and choosing the first one in the list. the user can
 * optionally override how the cache is updated in the data query xml file. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $host_id The id of the host which contains the data query.
 * @param int $data_query_id The id of the data query update the sort cache for.
 *
 * @return string|false Returns the sort field if the update is successful, or `false` if no valid
 *   index types are found.
 */
function update_data_query_sort_cache($host_id, $data_query_id) {
	$raw_xml = get_data_query_array($data_query_id);

	/* get a list of valid data query types */
	$valid_index_types = get_ordered_index_type_list($host_id, $data_query_id);

	/* something is probably wrong with the data query */
	if (cacti_sizeof($valid_index_types) == 0) {
		$sort_field = '';
		return false;
	} else {
		/* grab the first field off the list */
		$sort_field = $valid_index_types[0];
	}

	/* An index_order that the XML file does not name is only a first choice.
	 * The data sources of a device are tied to the field that it already uses,
	 * and they follow another object after a renumbering when it changes. */
	if (!empty($raw_xml['index_order_derived'])) {
		$stored_field = (string) db_fetch_cell_prepared('SELECT sort_field
			FROM host_snmp_query
			WHERE host_id = ?
			AND snmp_query_id = ?',
			array($host_id, $data_query_id));

		/* only while it is still an input field with a unique value for each index */
		if (in_array($stored_field, $valid_index_types, true)) {
			$sort_field = $stored_field;
		}
	}

	/* substitute variables */
	if (cacti_sizeof($raw_xml) && isset($raw_xml['index_title_format'])) {
		$title_format = str_replace('|chosen_order_field|', "|query_$sort_field|", $raw_xml['index_title_format']);
	} else {
		$title_format = "|query_$sort_field|";
	}

	/* update the cache */
	/* TODO: if both $sort field and $title_format are empty, this yields funny results */
	db_execute_prepared('UPDATE host_snmp_query
		SET sort_field = ?,
		title_format = ?
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($sort_field, $title_format, $host_id, $data_query_id));

	return $sort_field;
}

/**
 * Updates the sort cache for all data queries associated with a particular host. see
 * update_data_query_sort_cache() for details about updating the cache. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $host_id The id of the host to update the cache for.
 *
 * @return void No value is returned.
 */
function update_data_query_sort_cache_by_host($host_id) {
	$data_queries = db_fetch_assoc_prepared('SELECT snmp_query_id
		FROM host_snmp_query
		WHERE host_id = ?',
		array($host_id));

	if (cacti_sizeof($data_queries) > 0) {
		foreach ($data_queries as $data_query) {
			update_data_query_sort_cache($host_id, $data_query['snmp_query_id']);
		}
	}
}

/**
 * Returns the best available data query index type using the sort cache. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $host_id The id of the host which contains the data query.
 * @param int $data_query_id The id of the data query to fetch the best data query index type for.
 *
 * @return mixed A string containing best data query index type. this will be one of the valid
 *   input field names as specified in the data query xml file.
 *
 * @throws Exception If there is an issue with database operations or XML parsing.
 */
function get_best_data_query_index_type($host_id, $data_query_id) {
	$index_type = db_fetch_cell_prepared('SELECT sort_field
		FROM host_snmp_query
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $data_query_id));

	if ($index_type == '') {
		$raw_xml = get_data_query_array($data_query_id);

		if (cacti_sizeof($raw_xml)) {
			if (isset($raw_xml['index_order']) && $raw_xml['index_order'] != '') {
				$order = explode(':', $raw_xml['index_order']);

				db_execute_prepared('UPDATE host_snmp_query
					SET sort_field = ?
					WHERE host_id = ?
					AND snmp_query_id = ?',
					array($order[0], $host_id, $data_query_id));

				return $order[0];
			} elseif (isset($raw_xml['fields']) && cacti_sizeof($raw_xml['fields'])) {
				foreach($raw_xml['fields'] as $key => $attribs) {
					break;
				}

				db_execute_prepared('UPDATE host_snmp_query
					SET sort_field = ?
					WHERE host_id = ?
					AND snmp_query_id = ?',
					array($key, $host_id, $data_query_id));

				return $key;
			} else {
				return false;
			}
		} else {
			cacti_log('ERROR: Cacti Data Query DQ[' . $data_query_id . '] XML file may be missing or not readable.');
			return false;
		}
	}

	return $index_type;
}

/**
 * Builds the complete script query executable path. Used as part of Cacti's lib functionality.
 *
 * @param string $args The variable that contains any arguments to be appended to the argument
 *   list (variables will be substituted in this function).
 * @param string $script_path The path on the disk to the script file.
 * @param int $host_id The id of the host that this script query belongs to.
 *
 * @return string A full path to the script query script containing all arguments.
 */
function get_script_query_path($args, $script_path, $host_id) {
	global $config;

	include_once($config['library_path'] . '/variables.php');

	/* get any extra arguments that need to be passed to the script */
	if ($args != '') {
		$parts = preg_split("/[\s,]*\\\"([^\\\"]+)\\\"[\s,]*|" . "[\s,]*'([^']+)'[\s,]*|" . "[\s,]+/", $args, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);

		$extra_arguments = '';
		foreach ($parts as $index => $part) {
			/* only the hostname/IP placeholders are stripped of '%'; SNMP
			 * community and credential substitutions may legitimately
			 * contain one, so they keep their value unmodified. */
			$strip_env = (strpos($part, '|host_hostname|') !== false || strpos($part, '|host_management_ip|') !== false);

			$part = substitute_host_data($part, '|', '|', $host_id, true);

			/* GHSA-rjvj-r52f-8v5q: on Windows the data-query script runs through
			 * cmd.exe, which ignores the \" escape and toggles quoting on every
			 * ", so cacti_escapeshellarg cannot neutralize & | ^ < > ( ). A rogue
			 * monitored device can supply an SNMP index or system field (sysName
			 * etc.) that lands here; those values never legitimately contain
			 * cmd.exe metacharacters, so strip them before quoting. */
			if ($config['cacti_server_os'] == 'win32') {
				$part = str_replace(array('"', '&', '|', '^', '<', '>', '(', ')'), '', $part);

				if ($strip_env) {
					$part = str_replace('%', '', $part);
				}
			}

			/* an empty substitution still takes its argument position */
			if ($part === '') {
				$part = ($config['cacti_server_os'] == 'win32' ? '""' : "''");
			} else {
				$part = cacti_escapeshellarg($part);
			}

			$extra_arguments .= ($index > 0 ? ' ':'') . $part;
		}
	} else {
		$extra_arguments = '';
	}

	/* SECURITY: The base script path MUST be sanitized to prevent RCE from malicious templates */
	$parsed_script_path = substitute_script_query_path($script_path);

	/* Deleting punctuation could select a different script. Keep Windows
	 * command text intact, including quoted paths with spaces and parentheses. */
	if ($config['cacti_server_os'] == 'win32') {
		$unquoted = preg_replace('/"[^"]*"/', '', $parsed_script_path);
		if (preg_match('/[\x00-\x1f\x7f&|<>^%!;$`#*?\[\]{}]/', $parsed_script_path)
			|| strpbrk($unquoted, '()"') !== false) {
			cacti_log('ERROR: Invalid Data Query script path rejected.', false, 'REINDEX');
			return false;
		}

		$safe_script_path = $parsed_script_path;
	} else {
		$safe_script_path = cacti_escapeshellcmd($parsed_script_path);
	}

	/* The shell removes quotes, so validate the path it will see. */
	if (strpos(str_replace('"', '', $safe_script_path), '..') !== false) {
		cacti_log('FATAL: Malicious path traversal detected in Data Query script path: ' . $parsed_script_path, true, 'REINDEX');

		return false;
	}

	/* get a complete path for our target script */
	return $safe_script_path . ' ' . $extra_arguments;
}


/**
 * Verify a given index_order. Used as part of Cacti's lib functionality.
 *
 * @param array $raw_xml Parsed XML array.
 *
 * @return bool Index_order field valid.
 */
function verify_index_order($raw_xml) {
	/* invalid xml check */
	if ((!is_array($raw_xml)) || (cacti_sizeof($raw_xml) == 0)) {
		query_debug_timer_offset('data_query', __esc('Error parsing XML file into an array.'));
		return false;
	}

	$xml_inputs = array();

	/* list each of the input fields for this snmp query */
	foreach ($raw_xml['fields'] as $field_name => $field_array) {
		if (is_array($field_array) && isset($field_array['direction'])) {
			if ($field_array['direction'] == 'input' || $field_array['direction'] == 'input-output') {
				/* create a list of all values for this index */
				array_push($xml_inputs, $field_name);
			}
		}
	}

	$all_index_order_fields_found = true;

	/* the xml file contains an ordered list of 'indexable' fields */
	if (isset($raw_xml['index_order'])) {
		$index_order_array = explode(':', $raw_xml['index_order']);

		foreach ($index_order_array as $element) {
			$all_index_order_fields_found = $all_index_order_fields_found && (in_array($element, $xml_inputs));
		}
	} else {
		/* the xml file does not contain an index order */
	}

	return $all_index_order_fields_found;
}

/**
 * Perform sql updates for all required tables for new index_sort_order. Used as part of Cacti's
 * lib functionality.
 *
 * @param array $local_data An associative array containing the local data information.
 *
 * @return void No value is returned.
 */
function update_snmp_index_order($local_data) {
	if (cacti_sizeof($local_data)) {
		$data_input_field = array_rekey(db_fetch_assoc_prepared("SELECT
			data_input_fields.id,
			data_input_fields.type_code
			FROM snmp_query
			INNER JOIN data_input
			ON snmp_query.data_input_id = data_input.id
			INNER JOIN data_input_fields
			ON data_input.id = data_input_fields.data_input_id
			WHERE data_input_fields.type_code IN('index_type', 'index_value', 'output_type')
			AND snmp_query.id = ?",
			array($local_data['snmp_query_id'])), 'type_code', 'id');

		$snmp_cache_value = db_fetch_cell_prepared('SELECT field_value
			FROM host_snmp_cache
			WHERE host_id = ?
			AND snmp_query_id = ?
			AND field_name = ?
			AND snmp_index = ?',
			array($local_data['host_id'], $local_data['snmp_query_id'], $local_data['snmp_index_on'], $local_data['snmp_index']));

		/* only update data source index if there actually *is* an index returned from host_snmp_cache */
		if (!empty($snmp_cache_value) && !empty($local_data['data_template_data_id'])) {
			$values = array(
				/* the field to index on (ie. ifindex, ifip, etc) */
				'index_type'  => $local_data['snmp_index_on'],
				/* the actual value (ie. 3, 192.168.1.101, etc) */
				'index_value' => $snmp_cache_value
			);

			/* the expected output type (ie. bytes, errors, packets); a data source without one stays without */
			if (isset($local_data['snmp_query_graph_id'])) {
				$values['output_type'] = $local_data['snmp_query_graph_id'];
			}

			$params = array();

			foreach ($values as $type_code => $value) {
				array_push($params, $data_input_field[$type_code], $local_data['data_template_data_id'], $value);
			}

			db_execute_prepared('REPLACE INTO data_input_data
				(data_input_field_id, data_template_data_id, t_value, value)
				VALUES ' . implode(', ', array_fill(0, count($values), '(?, ?, "", ?)')),
				$params
			);
		}

		/* now that we have put data into the 'data_input_data' table, update the snmp cache for ds's */
		//update_data_source_data_query_cache($local_data['local_data_id']);
	}
}

/**
 * Verify that a Data Query Graph Template is properly mapped. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $snmp_query_graph_id The snmp query graph id.
 * @param array $post The save post data.
 *
 * @return bool Whether the check passed or not.
 */
function api_data_query_errors($snmp_query_graph_id, $post) {
	$graph_template_id = db_fetch_cell_prepared('SELECT gt.id
		FROM graph_templates AS gt
		INNER JOIN snmp_query_graph AS sqg
		ON gt.id = sqg.graph_template_id
		WHERE sqg.id = ?',
		array($snmp_query_graph_id));

	$data_sources = db_fetch_assoc_prepared('SELECT DISTINCT dtr.id, dtr.data_source_name, dtr.data_template_id
		FROM data_template_rrd AS dtr
		INNER JOIN graph_templates_item AS gti
		ON dtr.id = gti.task_item_id
		WHERE dtr.local_data_id = 0
		AND gti.graph_template_id = ?',
		array($graph_template_id));

	$errors = false;

	if (cacti_sizeof($data_sources)) {
		foreach($data_sources as $ds) {
			if (!isset($post['dsdt_' . $ds['data_template_id'] . '_' . $ds['id'] . '_check'])) {
				raise_message('mapping_error', __('You must select an XML output column for Data Source \'%s\' and toggle the checkbox to its right', $ds['data_source_name']), MESSAGE_LEVEL_ERROR);

				$errors = true;
			}
		}
	} else {
		raise_message('assign_error', __('Your Graph Template has not Data Templates in use.  Please correct your Graph Template'), MESSAGE_LEVEL_ERROR);
		$errors = true;
	}

	return $errors;
}

/**
 * Duplicate a Data query. Used as part of Cacti's lib functionality.
 *
 * @param int $_data_query_id Int - The original Data Query id.
 * @param string $data_query_name String - The new name of the Data Query.
 *
 * @return int|false The id of the new data query or false on failure.
 */
function data_query_duplicate($_data_query_id, $data_query_name) {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$data_query = db_fetch_row_prepared('SELECT *
		FROM snmp_query
		WHERE id = ?',
		array($_data_query_id));

	if (!cacti_sizeof($data_query)) {
		return false;
	}

	$data_query_name = str_replace('<dataquery_name>', $data_query['name'], $data_query_name);

	/* SECURITY: Strip HTML tags to prevent Stored XSS while preserving legitimate characters */
	$data_query_name = strip_tags($data_query_name);

	$save         = $data_query;
	$save['id']   = 0;
	$save['hash'] = generate_hash();
	$save['name'] = $data_query_name;

	/* the copy is all or nothing: a failed save must not leave a partial data query. A caller
	 * that has a transaction open keeps it and decides what to do with a false return. */
	$connection = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;
	$own        = !is_object($connection) || !$connection->inTransaction();

	if ($own && !db_begin_transaction()) {
		return false;
	}

	$data_query_id = sql_save($save, 'snmp_query');

	if (!$data_query_id) {
		if ($own) {
			db_rollback_transaction();
		}

		return false;
	}

	$_snmp_query_graph = db_fetch_assoc_prepared('SELECT *
		FROM snmp_query_graph
		WHERE snmp_query_id = ?',
		array($_data_query_id));

	if (cacti_sizeof($_snmp_query_graph)) {
		foreach($_snmp_query_graph as $_sqg) {
			$save                  = $_sqg;
			$save['id']            = 0;
			$save['hash']          = generate_hash();
			$save['snmp_query_id'] = $data_query_id;
			$sqg_id = sql_save($save, 'snmp_query_graph');

			if (!$sqg_id) {
				if ($own) {
					db_rollback_transaction();
				}

				return false;
			}

			$_snmp_query_graph_rrd = db_fetch_assoc_prepared('SELECT *
				FROM snmp_query_graph_rrd
				WHERE snmp_query_graph_id = ?',
				array($_sqg['id']));

			if (cacti_sizeof($_snmp_query_graph_rrd)) {
				foreach($_snmp_query_graph_rrd as $_sqgr) {
					/* the table has a composite key and no auto-increment id, so sql_save()
					 * cannot report whether the row was written */
					$saved = db_execute_prepared('INSERT INTO snmp_query_graph_rrd
						(snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name)
						VALUES (?, ?, ?, ?)',
						array($sqg_id, $_sqgr['data_template_id'], $_sqgr['data_template_rrd_id'], $_sqgr['snmp_field_name']));

					if (!$saved) {
						if ($own) {
							db_rollback_transaction();
						}

						return false;
					}
				}
			}

			$_snmp_query_graph_rrd_sv = db_fetch_assoc_prepared('SELECT *
				FROM snmp_query_graph_rrd_sv
				WHERE snmp_query_graph_id = ?',
				array($_sqg['id']));

			if (cacti_sizeof($_snmp_query_graph_rrd_sv)) {
				foreach($_snmp_query_graph_rrd_sv as $_sqgrs) {
					$save         = $_sqgrs;
					$save['id']   = 0;
					$save['hash'] = generate_hash();

					$save['snmp_query_graph_id'] = $sqg_id;

					if (!sql_save($save, 'snmp_query_graph_rrd_sv')) {
						if ($own) {
							db_rollback_transaction();
						}

						return false;
					}
				}
			}

			$_snmp_query_graph_sv = db_fetch_assoc_prepared('SELECT *
				FROM snmp_query_graph_sv
				WHERE snmp_query_graph_id = ?',
				array($_sqg['id']));

			if (cacti_sizeof($_snmp_query_graph_sv)) {
				foreach($_snmp_query_graph_sv as $_sqgs) {
					$save         = $_sqgs;
					$save['id']   = 0;
					$save['hash'] = generate_hash();

					$save['snmp_query_graph_id'] = $sqg_id;

					if (!sql_save($save, 'snmp_query_graph_sv')) {
						if ($own) {
							db_rollback_transaction();
						}

						return false;
					}
				}
			}
		}
	}

	if ($own && !db_commit_transaction()) {
		db_rollback_transaction();

		return false;
	}

	return $data_query_id;
}

