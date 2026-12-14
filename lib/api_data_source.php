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
 * Update hash stored in settings table to inform remote pollers to update their caches. Used as
 * part of Cacti's lib functionality.
 *
 * @param int $poller_id The id of the poller impacted by hash update.
 * @param string $variable The hash variable prefix for the replication setting.
 *
 * @return void No value is returned.
 */
function api_data_source_cache_crc_update($poller_id, $variable = 'poller_replicate_data_source_cache_crc') {
	$hash = hash('ripemd160', date('Y-m-d H:i:s') . rand() . $poller_id);

	db_execute_prepared("REPLACE INTO settings
		SET value = ?, name='$variable" . '_' . "$poller_id'",
		array($hash));
}

/**
 * Tells you if a data source can be removed. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The id of the poller impacted by hash update.
 *
 * @return bool Returns true if the data source can be deleted, false otherwise.
 */
function api_data_source_deletable($local_data_id) {
	$graphs = db_fetch_cell_prepared('SELECT COUNT(DISTINCT gti.local_graph_id)
		FROM data_local AS dl
		INNER JOIN data_template_rrd AS dtr
		ON dl.id=dtr.local_data_id
		LEFT JOIN graph_templates_item AS gti
		ON gti.task_item_id=dtr.id
		WHERE dl.id = ?
		AND gti.id IS NOT NULL',
		array($local_data_id));

	if ($graphs > 0) {
		return false;
	} else {
		return true;
	}
}

/**
 * Removes a data source from the system. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The ID of the local data source to be removed.
 *
 * @return void No value is returned.
 */
function api_data_source_remove($local_data_id) {
	if (empty($local_data_id)) {
		return;
	}

	api_plugin_hook_function('data_source_remove', array($local_data_id));

	$autoclean = read_config_option('rrd_autoclean');
	$acmethod  = read_config_option('rrd_autoclean_method');

	if ($autoclean == 'on') {
		$dsinfo = db_fetch_row_prepared('SELECT local_data_id, data_source_path
			FROM data_template_data
			WHERE local_data_id = ?', array($local_data_id));

		if (cacti_sizeof($dsinfo)) {
			$filename = str_replace('<path_rra>/', '', $dsinfo['data_source_path']);
			db_execute_prepared('INSERT INTO data_source_purge_action
				(local_data_id, name, action) VALUES (?, ?, ?)
				ON DUPLICATE KEY UPDATE action=VALUES(action)',
				array($local_data_id, $filename, $acmethod));
		}
	}

	$data_template_data_id = db_fetch_cell_prepared('SELECT id
		FROM data_template_data
		WHERE local_data_id = ?', array($local_data_id));

	$poller_id = db_fetch_cell_prepared('SELECT poller_id
		FROM host AS h
		INNER JOIN data_local AS dl
		ON h.id=dl.host_id
		WHERE dl.id = ?',
		array($local_data_id));

	if (!empty($data_template_data_id)) {
		db_execute_prepared('DELETE
			FROM data_input_data
			WHERE data_template_data_id = ?',
				array($data_template_data_id));

		if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
			db_execute_prepared('DELETE
				FROM data_input_data
				WHERE data_template_data_id = ?',
				array($data_template_data_id), true, $rcnn_id);
		}
	}

	/* base data */
	db_execute_prepared('DELETE FROM data_template_data
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_template_rrd
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM poller_item
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_local
		WHERE id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_debug
		WHERE datasource = ?', array($local_data_id));

	/* dsstats */
	db_execute_prepared('DELETE FROM data_source_stats_daily
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_source_stats_hourly
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_source_stats_hourly_cache
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_source_stats_hourly_last
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_source_stats_monthly
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_source_stats_weekly
		WHERE local_data_id = ?', array($local_data_id));

	db_execute_prepared('DELETE FROM data_source_stats_yearly
		WHERE local_data_id = ?', array($local_data_id));

	/* boost */
	db_execute_prepared('DELETE FROM poller_output
		WHERE local_data_id = ?', array($local_data_id));

	if (read_config_option('boost_rrd_update_enable') != 'on') {
		db_execute_prepared('DELETE FROM poller_output_boost
			WHERE local_data_id = ?', array($local_data_id));
	}

	if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
		/* base data */
		db_execute_prepared('DELETE FROM data_template_data
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

		db_execute_prepared('DELETE FROM data_template_rrd
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

		db_execute_prepared('DELETE FROM poller_item
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

		db_execute_prepared('DELETE FROM data_local
			WHERE id = ?', array($local_data_id), true, $rcnn_id);

		/* boost */
		db_execute_prepared('DELETE FROM poller_output
			WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);

		if (read_config_option('boost_rrd_update_enable') != 'on') {
			db_execute_prepared('DELETE FROM poller_output_boost
				WHERE local_data_id = ?', array($local_data_id), true, $rcnn_id);
		}
	}

	/* update the database to document the cache change */
	api_data_source_cache_crc_update($poller_id);
}

/**
 * Removes multiple data sources from the system. Used as part of Cacti's lib functionality.
 *
 * @param array $local_data_ids An array of local data IDs to be removed.
 *
 * @return void No value is returned.
 */
function api_data_source_remove_multi($local_data_ids) {
	// Shortcut out if no data
	if (!cacti_sizeof($local_data_ids)) {
		return;
	}

	api_plugin_hook_function('data_source_remove', $local_data_ids);

	$autoclean = read_config_option('rrd_autoclean');
	$acmethod  = read_config_option('rrd_autoclean_method');

	// The tables keyed by a data source, and the column that holds its id.
	$core_tables = array(
		'data_template_data' => 'local_data_id',
		'data_template_rrd'  => 'local_data_id',
		'poller_item'        => 'local_data_id',
		'data_local'         => 'id',
	);

	$local_data_ids_chunks = array_chunk($local_data_ids, 1000);
	foreach ($local_data_ids_chunks as $ids_to_delete) {
		$poller_ids = get_remote_poller_ids_from_data_sources($ids_to_delete);

		if (is_array($ids_to_delete)) {
			cacti_log("Found as an array");
			$ids_to_delete = implode(', ', array_map('intval', $ids_to_delete));
		}

		/* get_remote_poller_ids_from_data_sources() returns the chunk as a comma separated string */
		$ids_to_delete = array_map('trim', explode(',', $ids_to_delete));
		$ids_sql       = implode(', ', array_fill(0, cacti_sizeof($ids_to_delete), '?'));

		$data_template_data_ids = db_fetch_assoc_prepared('SELECT id
			FROM data_template_data
			WHERE local_data_id IN (' . $ids_sql . ')',
			$ids_to_delete);

		if (cacti_sizeof($data_template_data_ids)) {
			$dtd_ids_to_delete = array();

			foreach ($data_template_data_ids as $data_template_data_id) {
				$dtd_ids_to_delete[] = $data_template_data_id['id'];

				if (cacti_sizeof($dtd_ids_to_delete) >= 1000) {
					db_execute_prepared('DELETE FROM data_input_data
						WHERE data_template_data_id IN (' . implode(',', array_fill(0, cacti_sizeof($dtd_ids_to_delete), '?')) . ')',
						$dtd_ids_to_delete);

					if (cacti_sizeof($poller_ids)) {
						foreach ($poller_ids as $poller_id) {
							if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
								db_execute_prepared('DELETE FROM data_input_data
									WHERE data_template_data_id IN (' . implode(',', array_fill(0, cacti_sizeof($dtd_ids_to_delete), '?')) . ')',
									$dtd_ids_to_delete, true, $rcnn_id);
							}
						}
					}

					$dtd_ids_to_delete = array();
				}
			}

			if (cacti_sizeof($dtd_ids_to_delete)) {
				db_execute_prepared('DELETE FROM data_input_data
					WHERE data_template_data_id IN (' . implode(',', array_fill(0, cacti_sizeof($dtd_ids_to_delete), '?')) . ')',
					$dtd_ids_to_delete);

				if (cacti_sizeof($poller_ids)) {
					foreach ($poller_ids as $poller_id) {
						if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
							db_execute_prepared('DELETE FROM data_input_data
								WHERE data_template_data_id IN (' . implode(',', array_fill(0, cacti_sizeof($dtd_ids_to_delete), '?')) . ')',
								$dtd_ids_to_delete, true, $rcnn_id);
						}
					}
				}
			}

		}

		/* prepare auto-clean if enabled */
		if ($autoclean == 'on') {
			db_execute_prepared("INSERT INTO data_source_purge_action (local_data_id, name, action)
				SELECT local_data_id, REPLACE(data_source_path, '<path_rra>/', ''), ?
				FROM data_template_data
				WHERE local_data_id IN (" . $ids_sql . ')
				ON DUPLICATE KEY UPDATE action=VALUES(action)',
				array_merge(array($acmethod), $ids_to_delete));
		}

		/* core data, then the dsstats tables, which only the main poller keeps */
		foreach ($core_tables + array('data_debug' => 'datasource') as $table => $column) {
			db_execute_prepared('DELETE FROM ' . $table . ' WHERE ' . $column . ' IN (' . $ids_sql . ')', $ids_to_delete);
		}

		foreach (array('daily', 'hourly', 'hourly_cache', 'hourly_last', 'monthly', 'weekly', 'yearly') as $interval) {
			db_execute_prepared('DELETE FROM data_source_stats_' . $interval . ' WHERE local_data_id IN(' . $ids_sql . ')', $ids_to_delete);
		}

		/* boost */
		db_execute_prepared('DELETE FROM poller_output
			WHERE local_data_id IN (' . $ids_sql . ')',
			$ids_to_delete);

		if (read_config_option('boost_rrd_update_enable') != 'on') {
			db_execute_prepared('DELETE FROM poller_output_boost
				WHERE local_data_id IN (' . $ids_sql . ')',
				$ids_to_delete);
		}

		if (cacti_sizeof($poller_ids)) {
			foreach ($poller_ids as $poller_id) {
				if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
					/* core data */
					foreach ($core_tables as $table => $column) {
						db_execute_prepared('DELETE FROM ' . $table . ' WHERE ' . $column . ' IN (' . $ids_sql . ')', $ids_to_delete, true, $rcnn_id);
					}

					/* boost */
					db_execute_prepared('DELETE FROM poller_output
						WHERE local_data_id IN (' . $ids_sql . ')',
						$ids_to_delete, true, $rcnn_id);

					if (read_config_option('boost_rrd_update_enable') != 'on') {
						db_execute_prepared('DELETE FROM poller_output_boost
							WHERE local_data_id IN (' . $ids_sql . ')',
							$ids_to_delete, true, $rcnn_id);
					}
				}

				api_data_source_cache_crc_update($poller_id);
			}
		}
	}
}

/**
 * Enables a data source by setting its status to 'on' in the database. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $local_data_id The ID of the local data source to enable.
 *
 * @return void No value is returned.
 */
function api_data_source_enable($local_data_id) {
	db_execute_prepared("UPDATE data_template_data
		SET active = 'on'
		WHERE local_data_id = ?",
		array($local_data_id));

	$device_id = db_fetch_cell_prepared('SELECT host_id
		FROM data_local
		WHERE id = ?',
		array($local_data_id));

	if (($rcnn_id = poller_push_to_remote_db_connect($device_id)) !== false) {
		db_execute_prepared("UPDATE data_template_data
			SET active = 'on'
			WHERE local_data_id = ?",
			array($local_data_id), true, $rcnn_id);
	}

	update_poller_cache($local_data_id, true);
 }

/**
 * Disables a data source by deleting its poller items and updating its status. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $local_data_id The ID of the local data source to be disabled.
 *
 * @return void No value is returned.
 */
function api_data_source_disable($local_data_id) {
	db_execute_prepared('DELETE FROM poller_item
		WHERE local_data_id = ?',
		array($local_data_id));

	db_execute_prepared("UPDATE data_template_data
		SET active=''
		WHERE local_data_id = ?",
		array($local_data_id));

	$device_id = db_fetch_cell_prepared('SELECT host_id
		FROM data_local
		WHERE id = ?',
		array($local_data_id));

	if (($rcnn_id = poller_push_to_remote_db_connect($device_id)) !== false) {
		db_execute_prepared('DELETE FROM poller_item
			WHERE local_data_id = ?',
			array($local_data_id), true, $rcnn_id);

		db_execute_prepared("UPDATE data_template_data
			SET active=''
			WHERE local_data_id = ?",
			array($local_data_id), true, $rcnn_id);
	}
}

/**
 * Disables multiple data sources by their local data IDs. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $local_data_ids An array of local data IDs to be disabled.
 *
 * @return void No value is returned.
 */
function api_data_source_disable_multi($local_data_ids) {
	/* initialize variables */
	$ids_to_disable = array();
	$i = 0;

	/* Accumulate poller_ids across every chunk so the trailing CRC update
	 * below covers every poller this batch ever touched, not only the
	 * pollers seen in the last chunk. The `+` union preserves keys and
	 * dedupes when array_rekey hands back poller_id => poller_id pairs. */
	$all_poller_ids = array();

	/* build the array */
	if (cacti_sizeof($local_data_ids)) {
		foreach ($local_data_ids as $local_data_id) {
			$ids_to_disable[] = $local_data_id;

			$i++;

			if (!($i % 1000)) {
				$ids_sql = implode(', ', array_fill(0, cacti_sizeof($ids_to_disable), '?'));

				$poller_ids = array_rekey(db_fetch_assoc_prepared('SELECT poller_id
					FROM poller_item
					WHERE local_data_id IN(' . $ids_sql . ')',
					$ids_to_disable), 'poller_id', 'poller_id');

				$all_poller_ids = $all_poller_ids + $poller_ids;

				db_execute_prepared("DELETE FROM poller_item WHERE local_data_id IN ($ids_sql)", $ids_to_disable);
				db_execute_prepared("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_sql)", $ids_to_disable);

				if (cacti_sizeof($poller_ids)) {
					foreach ($poller_ids as $poller_id) {
						if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
							db_execute_prepared("DELETE FROM poller_item WHERE local_data_id IN ($ids_sql)", $ids_to_disable, true, $rcnn_id);
							db_execute_prepared("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_sql)", $ids_to_disable, true, $rcnn_id);
						}
					}
				}

				$i = 0;
				$ids_to_disable = array();
			}
		}

		if ($i > 0) {
			$ids_sql = implode(', ', array_fill(0, cacti_sizeof($ids_to_disable), '?'));

			$poller_ids = array_rekey(
				db_fetch_assoc_prepared('SELECT poller_id
					FROM poller_item
					WHERE local_data_id IN(' . $ids_sql . ')',
					$ids_to_disable),
				'poller_id', 'poller_id'
			);

			$all_poller_ids = $all_poller_ids + $poller_ids;

			db_execute_prepared("DELETE FROM poller_item WHERE local_data_id IN ($ids_sql)", $ids_to_disable);
			db_execute_prepared("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_sql)", $ids_to_disable);

			if (cacti_sizeof($poller_ids)) {
				foreach ($poller_ids as $poller_id) {
					if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
						db_execute_prepared("DELETE FROM poller_item WHERE local_data_id IN ($ids_sql)", $ids_to_disable, true, $rcnn_id);
						db_execute_prepared("UPDATE data_template_data SET active='' WHERE local_data_id IN ($ids_sql)", $ids_to_disable, true, $rcnn_id);
					}
				}
			}
		}
	}

	if (cacti_sizeof($all_poller_ids)) {
		foreach ($all_poller_ids as $poller_id) {
			api_data_source_cache_crc_update($poller_id);
		}
	}
}

/**
 * Retrieves the interface speed for a given data source. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $data_local An associative array containing the following keys: - 'host_id': The
 *   ID of the host. - 'snmp_query_id': The ID of the SNMP query. - 'snmp_index': The SNMP index.
 *
 * @return int The interface speed in bits per second.
 */
function api_data_source_get_interface_speed($data_local) {
	$ifHighSpeed = db_fetch_cell_prepared('SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifHighSpeed"',
		array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
	);

	$ifSpeed = db_fetch_cell_prepared('SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name="ifSpeed"',
		array($data_local['host_id'], $data_local['snmp_query_id'], $data_local['snmp_index'])
	);

	if (!empty($ifHighSpeed)) {
		$speed = $ifHighSpeed * 1000000;

		if (read_config_option('data_source_trace') == 'on') {
			cacti_log('Interface Speed Detected by ifHighSpeed: "' . $speed . '"', false, 'DSTRACE');
		}
	} elseif (!empty($ifSpeed)) {
		$speed = $ifSpeed;

		if (read_config_option('data_source_trace') == 'on') {
			cacti_log('Interface Speed Detected by ifSpeed: "' . $speed . '"', false, 'DSTRACE');
		}
	} else {
		$speed = read_config_option('default_interface_speed');

		if (empty($speed)) {
			$speed = '10000000000000';

			if (read_config_option('data_source_trace') == 'on') {
				cacti_log('Interface Speed Detected by Default: "' . $speed . '"', false, 'DSTRACE');
			}
		} else {
			$speed = $speed * 1000000;

			if (read_config_option('data_source_trace') == 'on') {
				cacti_log('Interface Speed Detected by Settings: "' . $speed . '"', false, 'DSTRACE');
			}
		}
	}

	return $speed;
}

/**
 * Change the host for a list of data sources. Used as part of Cacti's lib functionality.
 *
 * @param array $data_sources An array of data source IDs to be updated.
 * @param int $device_id The ID of the new host device.
 *
 * @return void No value is returned.
 */
function api_data_source_change_host($data_sources, $device_id) {
	if (cacti_sizeof($data_sources)) {
		$new_poller_id = db_fetch_cell_prepared('SELECT poller_id FROM host WHERE id = ?', array($device_id));
		$old_poller_ids = array();

		foreach($data_sources as $data_source) {
			/* the collector that polled the data source before the move */
			$old_poller_id = db_fetch_cell_prepared('SELECT h.poller_id
				FROM data_local AS dl
				INNER JOIN host AS h
				ON h.id = dl.host_id
				WHERE dl.id = ?',
				array($data_source));

			db_execute_prepared('UPDATE data_local
				SET host_id = ?
				WHERE id = ?',
				array($device_id, $data_source));

			if (($rcnn_id = poller_push_to_remote_db_connect($device_id)) !== false) {
				db_execute_prepared('UPDATE data_local
					SET host_id = ?
					WHERE id = ?',
					array($device_id, $data_source), true, $rcnn_id);
			}

			if ($old_poller_id > 1 && $old_poller_id != $new_poller_id) {
				api_data_source_purge_from_remote($data_source, $old_poller_id);

				$old_poller_ids[$old_poller_id] = $old_poller_id;
			}

			push_out_host($device_id, $data_source);

			update_data_source_title_cache($data_source);
		}

		foreach($old_poller_ids as $old_poller_id) {
			api_data_source_cache_crc_update($old_poller_id);
		}
	}
}

/**
 * Removes a data source that moved to another Data Collector from its previous remote Data
 * Collector, so that collector stops polling it. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The ID of the data source.
 * @param int $poller_id The ID of the Data Collector that polled it before.
 *
 * @return void No value is returned.
 */
function api_data_source_purge_from_remote($local_data_id, $poller_id) {
	if (remote_poller_up($poller_id) && ($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
		db_execute_prepared('DELETE FROM poller_item
			WHERE local_data_id = ?',
			array($local_data_id), true, $rcnn_id);

		db_execute_prepared('DELETE FROM data_local
			WHERE id = ?',
			array($local_data_id), true, $rcnn_id);
	} else {
		raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
	}
}

/**
 * Reapplies suggested data source data for a given local data ID. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_data_id The local data ID for which to reapply suggested data source data.
 *
 * @return void No value is returned.
 */
function api_reapply_suggested_data_source_data($local_data_id) {
	$data_template_data_id = db_fetch_cell_prepared('SELECT id
		FROM data_template_data
		WHERE local_data_id = ?',
		array($local_data_id));

	if (empty($data_template_data_id)) {
		return;
	}

	/* require query type data sources only (snmp_query_id > 0) */
	$data_local = db_fetch_row_prepared('SELECT id, host_id,
		data_template_id, snmp_query_id, snmp_index
		FROM data_local
		WHERE snmp_query_id > 0
		AND id = ?',
		array($local_data_id));

	/* if this is not a data query graph, simply return */
	if (!isset($data_local['host_id'])) {
		return;
	}

	$snmp_query_graph_id = db_fetch_cell_prepared("SELECT did.value
		FROM data_input_data AS did
		INNER JOIN data_input_fields AS dif
		ON did.data_input_field_id = dif.id
		INNER JOIN data_template_data AS dtd
		ON dtd.id = did.data_template_data_id
		WHERE dif.type_code = 'output_type'
		AND dtd.local_data_id = ?",
		array($data_local['id']));

	/* no snmp query graph id found */
	if ($snmp_query_graph_id == 0) {
		return;
	}

	$svs = db_fetch_assoc_prepared("SELECT
		text, field_name
		FROM snmp_query_graph_rrd_sv
		WHERE snmp_query_graph_id = ?
		AND data_template_id = ?
		ORDER BY sequence",
		array($snmp_query_graph_id, $data_local['data_template_id']));

	$matches = array();

	if (cacti_sizeof($svs)) {
		foreach ($svs as $sv) {
			$sv['text'] = trim($sv['text']);

			if (($sv['text'] == '|query_ifSpeed|' || $sv['text'] == '|query_ifHighSpeed|') && $sv['field_name'] == 'rrd_maximum') {
				$subs_string = api_data_source_get_interface_speed($data_local);
				$sv['text']  = $subs_string;
			} else {
				$subs_string = substitute_snmp_query_data($sv['text'],$data_local['host_id'],
					$data_local['snmp_query_id'], $data_local['snmp_index'],
					read_config_option('max_data_query_field_length'));
			}

			/* if there are no '|query' characters, all of the substitutions were successful */
			if (strpos($subs_string, '|query') === false) {
				if (in_array($sv['field_name'], $matches)) {
					continue;
				}

				$allowed_table = api_data_source_suggested_value_target($sv['field_name'], $sv['text']);

				if ($allowed_table === 'data_template_data') {
					$matches[] = $sv['field_name'];
					db_execute_prepared('UPDATE data_template_data
						SET ' . $sv['field_name'] . ' = ?
						WHERE local_data_id = ?',
						array($sv['text'], $local_data_id));
				} elseif ($allowed_table === 'data_template_rrd') {
					$matches[] = $sv['field_name'];
					db_execute_prepared('UPDATE data_template_rrd
						SET ' . $sv['field_name'] . ' = ?
						WHERE local_data_id = ?',
						array($sv['text'], $local_data_id));
				} else {
					cacti_log('ERROR: Suggested value column error.  Column ' . $sv['field_name'] . ' for Data Template ID ' . $data_local['data_template_id'] . ' is not a permitted field name or value for tables data_template_data and data_template_rrd.  Please correct this suggested value mapping', false);
				}
			}
		}
	}
}

/**
 * Validates that a Data Query suggested value targets an explicitly permitted column
 * on data_template_data or data_template_rrd and conforms to that column's value constraints.
 *
 * @param string $field_name The target column name.
 * @param mixed $value The candidate column value.
 *
 * @return string|false The target table name, or false if rejected.
 */
function api_data_source_suggested_value_target($field_name, $value) {
	if (!is_string($field_name) || !is_scalar($value)) {
		return false;
	}

	$value = (string) $value;

	if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
		return false;
	}

	switch ($field_name) {
		case 'name':
			return strlen($value) <= 250 ? 'data_template_data' : false;
		case 'active':
			return in_array($value, array('', 'on'), true) ? 'data_template_data' : false;
		case 'rrd_step':
			return preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1 ? 'data_template_data' : false;
		case 'rrd_minimum':
		case 'rrd_maximum':
			return ($value === 'U' || is_numeric($value)) ? 'data_template_rrd' : false;
		case 'rrd_heartbeat':
		case 'data_source_type_id':
			return preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1 ? 'data_template_rrd' : false;
		default:
			return false;
	}
}

/**
 * API helper that handles duplicate data source. Used as part of Cacti's lib functionality.
 *
 * @param mixed $_local_data_id The local data ID.
 * @param mixed $_data_template_id The data template ID.
 * @param mixed $data_source_title The data source title.
 *
 * @return bool True on success, false otherwise.
 */
function api_duplicate_data_source($_local_data_id, $_data_template_id, $data_source_title) {
	global $struct_data_source, $struct_data_source_item;

	if (!empty($_local_data_id)) {
		$data_local = db_fetch_row_prepared('SELECT *
			FROM data_local
			WHERE id = ?',
			array($_local_data_id));

		if (!cacti_sizeof($data_local)) {
			return false;
		}

		$data_template_data = db_fetch_row_prepared('SELECT *
			FROM data_template_data
			WHERE local_data_id = ?',
			array($_local_data_id));

		$data_template_rrds = db_fetch_assoc_prepared('SELECT *
			FROM data_template_rrd
			WHERE local_data_id = ?',
			array($_local_data_id));

		$data_input_datas   = db_fetch_assoc_prepared('SELECT *
			FROM data_input_data
			WHERE data_template_data_id = ?',
			array($data_template_data['id']));

		/* create new entry: data_local */
		$save['id']               = 0;
		$save['data_template_id'] = $data_local['data_template_id'];
		$save['host_id']          = $data_local['host_id'];
		$save['snmp_query_id']    = $data_local['snmp_query_id'];
		$save['snmp_index']       = $data_local['snmp_index'];

		$local_data_id = sql_save($save, 'data_local');

		$data_template_data['name'] = str_replace('<ds_title>', $data_template_data['name'], $data_source_title);
	} elseif (!empty($_data_template_id)) {
		$data_template = db_fetch_row_prepared('SELECT *
			FROM data_template
			WHERE id = ?',
			array($_data_template_id));

		if (!cacti_sizeof($data_template)) {
			return false;
		}

		$data_template_data = db_fetch_row_prepared('SELECT *
			FROM data_template_data
			WHERE data_template_id = ?
			AND local_data_id = 0',
			array($_data_template_id));

		$data_template_rrds = db_fetch_assoc_prepared('SELECT *
			FROM data_template_rrd
			WHERE data_template_id = ?
			AND local_data_id = 0',
			array($_data_template_id));

		$data_input_datas = db_fetch_assoc_prepared('SELECT *
			FROM data_input_data
			WHERE data_template_data_id = ?',
			array($data_template_data['id']));

		/* create new entry: data_template */
		$save['id']   = 0;
		$save['hash'] = get_hash_data_template(0);
		$save['name'] = str_replace('<template_title>', $data_template['name'], $data_source_title);

		$data_template_id = sql_save($save, 'data_template');
	}

	unset($save);
	unset($struct_data_source['data_source_path']);

	/* create new entry: data_template_data */
	$save['id']                          = 0;
	$save['local_data_id']               = (isset($local_data_id) ? $local_data_id : 0);
	$save['local_data_template_data_id'] = (isset($data_template_data['local_data_template_data_id']) ? $data_template_data['local_data_template_data_id'] : 0);
	$save['data_template_id']            = (!empty($_local_data_id) ? $data_template_data['data_template_id'] : $data_template_id);
	$save['name_cache']                  = $data_template_data['name_cache'];

	foreach ($struct_data_source as $field => $array) {
		$save[$field] = $data_template_data[$field];

		if ($array['flags'] != 'ALWAYSTEMPLATE') {
			$save['t_' . $field] = $data_template_data['t_' . $field];
		}
	}

	$data_template_data_id = sql_save($save, 'data_template_data');

	/* create new entry(s): data_template_rrd */
	if (cacti_sizeof($data_template_rrds)) {
		foreach ($data_template_rrds as $data_template_rrd) {
			unset($save);

			$save['id']                         = 0;
			$save['local_data_id']              = (isset($local_data_id) ? $local_data_id : 0);
			$save['local_data_template_rrd_id'] = (isset($data_template_rrd['local_data_template_rrd_id']) ? $data_template_rrd['local_data_template_rrd_id'] : 0);
			$save['data_template_id']           = (!empty($_local_data_id) ? $data_template_rrd['data_template_id'] : $data_template_id);

			if ($save['local_data_id'] == 0) {
				$save['hash'] = get_hash_data_template($data_template_rrd['local_data_template_rrd_id'], 'data_template_item');
			} else {
				$save['hash'] = '';
			}

			foreach ($struct_data_source_item as $field => $array) {
				$save[$field] = $data_template_rrd[$field];

				if (isset($data_template_rrd['t_' . $field])) {
					$save['t_' . $field] = $data_template_rrd['t_' . $field];
				}
			}

			$data_template_rrd_id = sql_save($save, 'data_template_rrd');
		}
	}

	/* create new entry(s): data_input_data */
	if (cacti_sizeof($data_input_datas)) {
		foreach ($data_input_datas as $data_input_data) {
			db_execute_prepared('INSERT IGNORE INTO data_input_data
				(data_input_field_id, data_template_data_id, t_value, value)
				VALUES (?, ?, ?, ?)',
				array($data_input_data['data_input_field_id'], $data_template_data_id, $data_input_data['t_value'], $data_input_data['value']));
		}
	}

	if (!empty($_local_data_id)) {
		update_data_source_title_cache($local_data_id);
	}

	if ($_local_data_id > 0) {
		return $local_data_id;
	} elseif ($_data_template_id > 0) {
		return $data_template_id;
	} else {
		return false;
	}
}

/**
 * Duplicates a data input entry and its associated fields. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $_data_input_id The ID of the data input entry to duplicate.
 * @param string $input_title The title for the new duplicated data input entry.
 *
 * @return mixed The ID of the newly created data input entry on success, or false on failure.
 */
function api_data_input_duplicate($_data_input_id, $input_title) {
	$orig_input = db_fetch_row_prepared('SELECT *
		FROM data_input
		WHERE id = ?',
		array($_data_input_id));

	if (cacti_sizeof($orig_input)) {
		unset($save);
		$save['id']           = 0;
		$save['hash']         = get_hash_data_input(0);
		$save['name']         = str_replace('<input_title>', $orig_input['name'], $input_title);
		$save['input_string'] = $orig_input['input_string'];
		$save['type_id']      = $orig_input['type_id'];

		$data_input_id = sql_save($save, 'data_input');

		if (!empty($data_input_id)) {
			$data_input_fields = db_fetch_assoc_prepared('SELECT *
				FROM data_input_fields
				WHERE data_input_id = ?',
				array($_data_input_id));

			if (cacti_sizeof($data_input_fields)) {
				foreach($data_input_fields as $dif) {
					unset($save);
					$save['id']            = 0;
					$save['hash']          = get_hash_data_input(0, 'data_input_field');
					$save['data_input_id'] = $data_input_id;
					$save['name']          = $dif['name'];
					$save['data_name']     = $dif['data_name'];
					$save['input_output']  = $dif['input_output'];
					$save['update_rra']    = $dif['update_rra'];
					$save['sequence']      = $dif['sequence'];
					$save['type_code']     = $dif['type_code'];
					$save['regexp_match']  = $dif['regexp_match'];
					$save['allow_nulls']   = $dif['allow_nulls'];

					$data_input_field_id = sql_save($save, 'data_input_fields');
				}
			}
		}

		return $data_input_id;
	}

	return false;
}

/**
 * Removes a data input and its associated fields and data. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $id The ID of the data input to be removed.
 *
 * @return void No value is returned.
 */
function api_data_input_remove($id) {
	$data_input_fields = db_fetch_assoc_prepared('SELECT id
		FROM data_input_fields
		WHERE data_input_id = ?',
		array($id));

	if (is_array($data_input_fields)) {
		foreach ($data_input_fields as $data_input_field) {
			db_execute_prepared('DELETE FROM data_input_data
				WHERE data_input_field_id = ?',
				array($data_input_field['id']));
		}
	}

	db_execute_prepared('DELETE FROM data_input
		WHERE id = ?',
		array($id));

	db_execute_prepared('DELETE FROM data_input_fields
		WHERE data_input_id = ?',
		array($id));

	update_replication_crc(0, 'poller_replicate_data_input_fields_crc');
	update_replication_crc(0, 'poller_replicate_data_input_crc');
}

/**
 * Checks if the number of input fields in the input string is greater than the existing input
 * fields in the database. Used as part of Cacti's lib functionality.
 *
 * @param int $id The ID of the data input.
 * @param string $input_string The input string containing the input fields.
 *
 * @return bool Returns true if the number of input fields in the input string is greater than the
 *   existing input fields, otherwise false.
 */
function api_data_input_more_inputs($id, $input_string) {
	$input_string = str_replace('<path_cacti>', '', $input_string);
	$inputs = substr_count($input_string, '<');

	$existing = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM data_input_fields
		WHERE data_input_id = ?
		AND input_output = "in"',
		array($id));

	if ($inputs > $existing) {
		return true;
	} else {
		return false;
	}
}

