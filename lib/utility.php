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
 * Update hash stored in settings table to inform remote pollers to replicate tables. Used as part
 * of Cacti's lib functionality.
 *
 * @param int $poller_id The id of the poller impacted by hash update.
 * @param string $variable The variable name to store in the settings table.
 *
 * @return void No value is returned.
 */
function update_replication_crc($poller_id, $variable) {
	try {
		$entropy = bin2hex(random_bytes(16));
	} catch (Exception $e) {
		$entropy = md5(uniqid('', true) . mt_rand());
	}

	$hash         = hash('ripemd160', date('Y-m-d H:i:s') . $entropy . $poller_id);
	$setting_name = $variable . ($poller_id > 0 ? '_' . $poller_id : '');

	db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)',
		array($setting_name, $hash));
}

/**
 * Handles the repopulate poller cache. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function repopulate_poller_cache() {
	global $config;

	include_once($config['library_path'] . '/api_data_source.php');

	$poller_data = db_fetch_assoc('SELECT ' . SQL_NO_CACHE . ' dl.*, COALESCE(h.poller_id, 1) AS poller_id
		FROM data_local AS dl
		LEFT JOIN host AS h
		ON dl.host_id=h.id
		WHERE dl.snmp_query_id = 0 OR (dl.snmp_query_id > 0 AND dl.snmp_index != "")
		ORDER BY COALESCE(h.poller_id, 1) ASC, h.id ASC');

	$poller_items   = array();
	$local_data_ids = array();
	$poller_prev    = 1;

	$i = 0;
	$j = 0;

	if (cacti_sizeof($poller_data)) {
		foreach ($poller_data as $data) {
			if ($j == 0) {
				$poller_prev = $data['poller_id'];
			}

			$poller_id = $data['poller_id'];

			if ($i > 500 || $poller_prev != $poller_id) {
				poller_update_poller_cache_from_buffer($local_data_ids, $poller_items, $poller_prev);

				$i = 0;

				$local_data_ids = array();
				$poller_items   = array();
			}

			$poller_prev      = $poller_id;
			$poller_items     = array_merge($poller_items, update_poller_cache($data));
			$local_data_ids[] = $data['id'];

			$i++;
			$j++;
		}

		if ($i > 0) {
			poller_update_poller_cache_from_buffer($local_data_ids, $poller_items, $poller_id);
		}
	}

	$poller_ids = array_rekey(
		db_fetch_assoc('SELECT DISTINCT poller_id
			FROM poller_item'),
		'poller_id', 'poller_id'
	);

	if (cacti_sizeof($poller_ids)) {
		foreach ($poller_ids as $poller_id) {
			api_data_source_cache_crc_update($poller_id);
		}
	}

	/* update the field mappings for the poller */
	db_execute('TRUNCATE TABLE poller_data_template_field_mappings');
	db_execute('INSERT IGNORE INTO poller_data_template_field_mappings
		SELECT dtr.data_template_id, dif.data_name,
		GROUP_CONCAT(DISTINCT dtr.data_source_name ORDER BY dtr.data_source_name) AS data_source_names, NOW()
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON gti.task_item_id = dtr.id
		INNER JOIN data_input_fields AS dif
		ON dtr.data_input_field_id = dif.id
		WHERE dtr.local_data_id = 0
		AND gti.local_graph_id = 0
		GROUP BY dtr.data_template_id, dif.data_name');

	if (isset($_SESSION['sess_user_id'])) {
		cacti_log('NOTE: Poller Cache repopulated by user ' . get_username($_SESSION['sess_user_id']), false, 'PCACHE');
	} else {
		cacti_log('NOTE: Poller Cache repopulated by cli script', false, 'PCACHE');
	}
}

/**
 * Updates the poller cache from query. Used as part of Cacti's lib functionality.
 *
 * @param int $host_id The host ID.
 * @param int $data_query_id The data query ID.
 * @param array $local_data_ids The local data IDS.
 *
 * @return void No value is returned.
 */
function update_poller_cache_from_query($host_id, $data_query_id, $local_data_ids) {
	global $config;

	include_once($config['library_path'] . '/api_data_source.php');

	/* SECURITY: Cast all elements to integers to prevent SQL Injection */
	$safe_ids = array_map('intval', $local_data_ids);

	$poller_data = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' *
		FROM data_local
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND id IN(' . implode(', ', $safe_ids) . ')
		AND snmp_index != ""',
		array($host_id, $data_query_id));

	$poller_id = db_fetch_cell_prepared('SELECT poller_id
		FROM host
		WHERE id = ?',
		array($host_id));

	$i = 0;
	$poller_items = $local_data_ids = array();

	if (cacti_sizeof($poller_data)) {
		foreach ($poller_data as $data) {
			$poller_items     = array_merge($poller_items, update_poller_cache($data));
			$local_data_ids[] = $data['id'];
			$i++;

			if ($i > 500) {
				$i = 0;
				poller_update_poller_cache_from_buffer($local_data_ids, $poller_items, $poller_id);
				$local_data_ids = array();
				$poller_items   = array();
			}
		}

		if ($i > 0) {
			poller_update_poller_cache_from_buffer($local_data_ids, $poller_items, $poller_id);
		}
	}

	if ($poller_id > 1) {
		api_data_source_cache_crc_update($poller_id);
	}
}

/**
 * Returns the data source item that receives the value of a single output data input. The item
 * the poller already writes to keeps the mapping, as it is the one in the RRDfile; otherwise a
 * graphed item wins, then the oldest item.
 * Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The id of the data source.
 *
 * @return int|false The data_template_rrd id, or false when the data source has no items.
 */
function get_single_output_data_source_item_id($local_data_id) {
	return db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' dtr.id
		FROM data_template_rrd AS dtr
		WHERE dtr.local_data_id = ?
		ORDER BY EXISTS (
			SELECT 1
			FROM poller_item AS pi
			WHERE pi.local_data_id = dtr.local_data_id
			AND pi.rrd_name = dtr.data_source_name
		) DESC, EXISTS (
			SELECT 1
			FROM graph_templates_item AS gti
			WHERE gti.task_item_id = dtr.id
		) DESC, dtr.id
		LIMIT 1',
		array($local_data_id));
}

/**
 * Rebuilds the poller cache entries for a single data source. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $data_source A data_local row, or the local_data_id to read one with.
 * @param bool $commit Whether to write the rebuilt entries straight to poller_item.
 *
 * @return array The rebuilt poller items, or an empty array when they were committed.
 */
function update_poller_cache($data_source, $commit = false) {
	global $config;

	static $template_data_id_data    = array();
	static $host_field_data          = array();
	static $data_template_field_data = array();
	static $num_outfields_data       = array();

	include_once($config['library_path'] . '/data_query.php');
	include_once($config['library_path'] . '/api_poller.php');

	if (!is_array($data_source)) {
		$data_source = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
			FROM data_local AS dl
			WHERE id = ?
			AND (dl.snmp_query_id = 0 OR (dl.snmp_query_id > 0 AND dl.snmp_index != ""))',
			array($data_source));
	}

	$poller_items = array();

	if (!cacti_sizeof($data_source)) {
		return $poller_items;
	}

	$poller_id = db_fetch_cell_prepared('SELECT COALESCE(h.poller_id, 1) AS poller_id
		FROM data_local AS dl
		LEFT JOIN host AS h
		ON h.id = dl.host_id
		WHERE dl.id = ?',
		array($data_source['id']));

	$data_input = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . '
		di.id, di.type_id, dtd.id AS data_template_data_id,
		dtd.data_template_id, dtd.active, dtd.rrd_step
		FROM data_template_data AS dtd
		INNER JOIN data_input AS di
		ON dtd.data_input_id = di.id
		WHERE dtd.local_data_id = ?',
		array($data_source['id']));

	if (cacti_sizeof($data_input) && data_input_whitelist_check($data_input['id'])) {
		/* Whitelist failure must NOT generate poller_items for this
		 * data source, but on $commit=true we still fall through to
		 * the buffer flush so the present=0 / DELETE pass cleans up
		 * rows that used to pass the whitelist. The pre-fix early
		 * `return $poller_items;` skipped that pass and stranded stale
		 * rows whenever an existing data input started failing
		 * validation. The outer if-else still owns the "Data Input
		 * Missing" warning so that diagnostic stays specific. */

		/* we have to perform some additional sql queries if this is a 'query' */
		if (($data_input['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT_QUERY) ||
			($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER)){
			$field = data_query_field_list($data_input['data_template_data_id']);

			$params = array();
			if (cacti_sizeof($field) && $field['output_type'] != '') {
				/* GHSA-xhpr-w454-cc9w: output_type is a stored snmp_query_graph_id
				 * interpolated into the query below; cast it so a tampered
				 * data-query field cannot inject SQL second-hand. */
				$output_type_sql = ' AND sqgr.snmp_query_graph_id = ' . (int) $field['output_type'];
			} else {
				$output_type_sql = '';
			}

			$params[] = $data_input['data_template_id'];
			$params[] = $data_source['id'];

			$outputs = db_fetch_assoc_prepared('SELECT DISTINCT ' . SQL_NO_CACHE . "
				sqgr.snmp_field_name, dtr.id AS data_template_rrd_id
				FROM snmp_query_graph_rrd AS sqgr
				INNER JOIN data_template_rrd AS dtr
				ON sqgr.data_template_rrd_id = dtr.local_data_template_rrd_id
				WHERE sqgr.data_template_id = ?
				AND dtr.local_data_id = ?
				$output_type_sql
				ORDER BY dtr.id", $params);
		}

		if ($data_input['active'] == 'on') {
			if (($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT) ||
				($data_input['type_id'] == DATA_INPUT_TYPE_PHP_SCRIPT_SERVER)) {
				if ($data_input['type_id'] == DATA_INPUT_TYPE_PHP_SCRIPT_SERVER) {
					$action = POLLER_ACTION_SCRIPT_PHP;
					$script_path = get_full_script_path($data_source['id']);
				} else {
					$action = POLLER_ACTION_SCRIPT;
					$script_path = get_full_script_path($data_source['id']);
				}

				if (!isset($num_outfields_data[$data_input['id']])) {
					$num_output_fields = cacti_sizeof(db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' id
						FROM data_input_fields
						WHERE data_input_id = ?
						AND input_output = "out"
						AND update_rra = "on"',
						array($data_input['id'])));

					$num_outfields_data[$data_input['id']] = $num_output_fields;
				} else {
					$num_output_fields = $num_outfields_data[$data_input['id']];
				}

				if ($num_output_fields == 1) {
					$data_template_rrd_id = get_single_output_data_source_item_id($data_source['id']);

					$data_source_item_name = get_data_source_item_name($data_template_rrd_id);
				} else {
					$data_source_item_name = '';
				}

				// get_full_script_path() has already logged why no command could be built
				if ($script_path !== false) {
					$poller_items[] = api_poller_cache_item_add($data_source['host_id'], array(), $data_source['id'], $data_input['rrd_step'], $action, $data_source_item_name, 1, $script_path);
				}
			} elseif ($data_input['type_id'] == DATA_INPUT_TYPE_SNMP) {
				/* get the host override fields */
				if (!isset($data_source['data_template_id'])) {
					$data_template_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' data_template_id
						FROM data_template_data
						WHERE local_data_id = ?',
						array($data_source['id']));
				} else {
					$data_template_id = $data_source['data_template_id'];
				}

				if (!isset($template_data_id_data[$data_template_id])) {
					$template_data_template_data_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' id
						FROM data_template_data
						WHERE data_template_id = ?
						AND local_data_id = 0',
						array($data_template_id));

					$template_data_id_data[$data_template_id] = $template_data_template_data_id;
				} else {
					$template_data_template_data_id = $template_data_id_data[$data_template_id];
				}

				/* get host fields first */
				if (!isset($host_field_data[$data_input['data_template_data_id']])) {
					$host_fields = array_rekey(
						db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.type_code, did.value
							FROM data_input_fields AS dif
							LEFT JOIN data_input_data AS did
							ON dif.id = did.data_input_field_id
							WHERE (type_code LIKE "snmp_%" OR type_code IN("hostname", "host_id"))
							AND did.data_template_data_id = ?
							AND did.value != ""', array($data_input['data_template_data_id'])),
						'type_code', 'value'
					);

					$host_field_data[$data_input['data_template_data_id']] = $host_fields;
				} else {
					$host_fields = $host_field_data[$data_input['data_template_data_id']];
				}

				if (!isset($data_template_field_data[$template_data_template_data_id])) {
					$data_template_fields = array_rekey(
						db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.type_code, did.value
							FROM data_input_fields AS dif
							LEFT JOIN data_input_data AS did
							ON dif.id = did.data_input_field_id
							WHERE (type_code LIKE "snmp_%" OR type_code = "hostname")
							AND did.data_template_data_id = ?
							AND did.value != ""', array($template_data_template_data_id)),
						'type_code', 'value'
					);

					$data_template_field_data[$template_data_template_data_id] = $data_template_fields;
				} else {
					$data_template_fields = $data_template_field_data[$template_data_template_data_id];
				}

				if (cacti_sizeof($host_fields)) {
					if (cacti_sizeof($data_template_fields)) {
						foreach($data_template_fields as $key => $value) {
							if (!isset($host_fields[$key])) {
								$host_fields[$key] = $value;
							}
						}
					}
				} elseif (cacti_sizeof($data_template_fields)) {
					$host_fields = $data_template_fields;
				}

				$data_template_rrd_id = get_single_output_data_source_item_id($data_source['id']);

				$poller_items[] = api_poller_cache_item_add($data_source['host_id'], $host_fields, $data_source['id'], $data_input['rrd_step'], 0, get_data_source_item_name($data_template_rrd_id), 1, (isset($host_fields['snmp_oid']) ? $host_fields['snmp_oid'] : ''));
			} elseif ($data_input['type_id'] == DATA_INPUT_TYPE_SNMP_QUERY) {
				$snmp_queries = get_data_query_array($data_source['snmp_query_id']);

				/* get the host override fields */
				if (!isset($data_source['data_template_id'])) {
					$data_template_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' data_template_id
						FROM data_template_data
						WHERE local_data_id = ?',
						array($data_source['id']));
				} else {
					$data_template_id = $data_source['data_template_id'];
				}

				if (!isset($template_data_id_data[$data_template_id])) {
					$template_data_template_data_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' id
						FROM data_template_data
						WHERE data_template_id = ?
						AND local_data_id = 0',
						array($data_template_id));

					$template_data_id_data[$data_template_id] = $template_data_template_data_id;
				} else {
					$template_data_template_data_id = $template_data_id_data[$data_template_id];
				}

				/* get host fields first */
				if (!isset($host_field_data[$data_input['data_template_data_id']])) {
					$host_fields = array_rekey(
						db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.type_code, did.value
							FROM data_input_fields AS dif
							LEFT JOIN data_input_data AS did
							ON dif.id = did.data_input_field_id
							WHERE (type_code LIKE "snmp_%" OR type_code IN("hostname", "host_id"))
							AND did.data_template_data_id = ?
							AND did.value != ""', array($data_input['data_template_data_id'])),
						'type_code', 'value'
					);

					$host_field_data[$data_input['data_template_data_id']] = $host_fields;
				} else {
					$host_fields = $host_field_data[$data_input['data_template_data_id']];
				}

				if (!isset($data_template_field_data[$template_data_template_data_id])) {
					$data_template_fields = array_rekey(
						db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.type_code, did.value
							FROM data_input_fields AS dif
							LEFT JOIN data_input_data AS did
							ON dif.id = did.data_input_field_id
							WHERE (type_code LIKE "snmp_%" OR type_code = "hostname")
							AND did.data_template_data_id = ?
							AND did.value != ""', array($template_data_template_data_id)),
						'type_code', 'value'
					);

					$data_template_field_data[$template_data_template_data_id] = $data_template_fields;
				} else {
					$data_template_fields = $data_template_field_data[$template_data_template_data_id];
				}

				if (cacti_sizeof($host_fields)) {
					if (cacti_sizeof($data_template_fields)) {
						foreach ($data_template_fields as $key => $value) {
							if (!isset($host_fields[$key])) {
								$host_fields[$key] = $value;
							}
						}
					}
				} elseif (cacti_sizeof($data_template_fields)) {
					$host_fields = $data_template_fields;
				}

				if (cacti_sizeof($outputs) && cacti_sizeof($snmp_queries)) {
					foreach ($outputs as $output) {
						/* Reset between iterations: an output without an
						 * 'oid' mapping must not inherit the previous
						 * iteration's value and emit a poller_item with
						 * the wrong OID. */
						unset($oid);

						if (isset($snmp_queries['fields'][$output['snmp_field_name']]['oid'])) {
							$oid = $snmp_queries['fields'][$output['snmp_field_name']]['oid'] . '.' . $data_source['snmp_index'];

							if (isset($snmp_queries['fields'][$output['snmp_field_name']]['oid_suffix'])) {
								$oid .= '.' . $snmp_queries['fields'][$output['snmp_field_name']]['oid_suffix'];
							}
						}

						if (!empty($oid)) {
							$poller_items[] = api_poller_cache_item_add($data_source['host_id'], $host_fields, $data_source['id'], $data_input['rrd_step'], 0, get_data_source_item_name($output['data_template_rrd_id']), cacti_sizeof($outputs), $oid);
						}
					}
				}
			} elseif (($data_input['type_id'] == DATA_INPUT_TYPE_SCRIPT_QUERY) ||
				($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER)) {
				$script_queries = get_data_query_array($data_source['snmp_query_id']);

				/* get the host override fields */
				if (!isset($data_source['data_template_id'])) {
					$data_template_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' data_template_id
						FROM data_template_data
						WHERE local_data_id = ?',
						array($data_source['id']));
				} else {
					$data_template_id = $data_source['data_template_id'];
				}

				$template_data_template_data_id = db_fetch_cell_prepared('SELECT ' . SQL_NO_CACHE . ' id
					FROM data_template_data
					WHERE data_template_id = ?
					AND local_data_id = 0',
					array($data_template_id));

				/* get host fields first */
				if (!isset($host_field_data[$data_input['data_template_data_id']])) {
					$host_fields = array_rekey(
						db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.type_code, did.value
							FROM data_input_fields AS dif
							LEFT JOIN data_input_data AS did
							ON dif.id = did.data_input_field_id
							WHERE (type_code LIKE "snmp_%" OR type_code IN("hostname", "host_id"))
							AND did.data_template_data_id = ?
							AND did.value != ""', array($data_input['data_template_data_id'])),
						'type_code', 'value'
					);

					$host_field_data[$data_input['data_template_data_id']] = $host_fields;
				} else {
					$host_fields = $host_field_data[$data_input['data_template_data_id']];
				}

				if (!isset($data_template_field_data[$template_data_template_data_id])) {
					$data_template_fields = array_rekey(
						db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dif.type_code, did.value
							FROM data_input_fields AS dif
							LEFT JOIN data_input_data AS did
							ON dif.id = did.data_input_field_id
							WHERE (type_code LIKE "snmp_%" OR type_code = "hostname")
							AND did.data_template_data_id = ?
							AND did.value != ""', array($template_data_template_data_id)),
						'type_code', 'value'
					);

					$data_template_field_data[$template_data_template_data_id] = $data_template_fields;
				} else {
					$data_template_fields = $data_template_field_data[$template_data_template_data_id];
				}

				if (cacti_sizeof($host_fields)) {
					if (cacti_sizeof($data_template_fields)) {
						foreach ($data_template_fields as $key => $value) {
							if (!isset($host_fields[$key])) {
								$host_fields[$key] = $value;
							}
						}
					}
				} elseif (cacti_sizeof($data_template_fields)) {
					$host_fields = $data_template_fields;
				}

				if (cacti_sizeof($outputs) && cacti_sizeof($script_queries)) {
					foreach ($outputs as $output) {
						/* Reset between iterations: an output without a
						 * 'query_name' mapping must not inherit the
						 * previous iteration's $script_path / $action
						 * and emit a poller_item built for a different
						 * output. */
						unset($script_path);
						unset($action);

						if (isset($script_queries['fields'][$output['snmp_field_name']]['query_name'])) {
							$identifier = $script_queries['fields'][$output['snmp_field_name']]['query_name'];

							if ($data_input['type_id'] == DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER) {
								$action = POLLER_ACTION_SCRIPT_PHP;

								$prepend = '';
								if (isset($script_queries['arg_prepend']) && $script_queries['arg_prepend'] != '') {
									$prepend = $script_queries['arg_prepend'];
								}

								$script_path = get_script_query_path(trim($prepend . ' ' . $script_queries['arg_get'] . ' ' . $identifier . ' "' . $data_source['snmp_index'] . '"'), $script_queries['script_path'] . ' ' . $script_queries['script_function'], $data_source['host_id']);
							} else {
								$action = POLLER_ACTION_SCRIPT;
								$script_path = get_script_query_path(trim((isset($script_queries['arg_prepend']) ? $script_queries['arg_prepend'] : '') . ' ' . $script_queries['arg_get'] . ' ' . $identifier . ' "' . $data_source['snmp_index'] . '"'), $script_queries['script_path'], $data_source['host_id']);
							}
						}

						if (isset($script_path) && $script_path !== false) {
							$poller_items[] = api_poller_cache_item_add($data_source['host_id'], $host_fields, $data_source['id'], $data_input['rrd_step'], $action, get_data_source_item_name($output['data_template_rrd_id']), cacti_sizeof($outputs), $script_path);
						}
					}
				}
			} else {
				$arguments = array(
					'poller_items' => $poller_items,
					'data_source'  => $data_source,
					'data_input'   => $data_input
				);

				$arguments = api_plugin_hook_function('data_source_to_poller_items', $arguments);

				// Process the returned poller items
				if ((isset($arguments['poller_items'])) &&
					(is_array($arguments['poller_items'])) &&
					(cacti_sizeof($poller_items) < cacti_sizeof($arguments['poller_items']))) {
					$poller_items = $arguments['poller_items'];
				}
			}
		}
	} elseif (cacti_sizeof($data_input) && !data_input_whitelist_check($data_input['id'])) {
		cacti_log('WARNING: Repopulate Poller Cache found DI[' . $data_input['id'] . '] not Passing Input Whitelist Validation for DS[' . $data_source['id'] . '].  Database may be corrupted', false, 'PCACHE');
	} else {
		$data_template_data = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' *
			FROM data_template_data
			WHERE local_data_id = ?',
			array($data_source['id']));

		if (cacti_sizeof($data_template_data) && $data_template_data['data_input_id'] > 0) {
			cacti_log('WARNING: Repopulate Poller Cache found Data Input Missing for Data Source ' . $data_source['id'] . '.  Database may be corrupted', false, 'PCACHE');
		}
	}

	if ($commit) {
		/* Always flush on commit, even when $poller_items is empty. The
		 * buffer pass marks existing rows present=0 then DELETEs whatever
		 * is still present=0 at the end, which is how a data source that
		 * just lost its data input / went inactive / failed the
		 * whitelist gets its stale poller_item rows cleaned out. The
		 * earlier `cacti_sizeof($poller_items)` guard skipped the flush
		 * for that case, so callers like data_sources.php form_save
		 * silently left stale rows behind. */
		poller_update_poller_cache_from_buffer((array)$data_source['id'], $poller_items, $poller_id);
	} else {
		return $poller_items;
	}
}

/**
 * Handles the push out data input method. Used as part of Cacti's lib functionality.
 *
 * @param int $data_input_id The data input ID.
 *
 * @return void No value is returned.
 */
function push_out_data_input_method($data_input_id) {
	$data_sources = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . ' dl.*, COALESCE(h.poller_id, 1) AS poller_id
		FROM data_local AS dl
		INNER JOIN (
			SELECT DISTINCT local_data_id
			FROM data_template_data
			WHERE data_input_id = ?
			AND local_data_id > 0
		) AS dtd
		ON dtd.local_data_id = dl.id
		LEFT JOIN host AS h
		ON h.id = dl.host_id
		WHERE dl.snmp_query_id = 0 OR (dl.snmp_query_id > 0 AND dl.snmp_index != "")
		ORDER BY COALESCE(h.poller_id, 1) ASC',
		array($data_input_id));

	$poller_items = array();
	$_my_local_data_ids = array();

	if (cacti_sizeof($data_sources)) {
		$prev_poller = -1;
		foreach ($data_sources as $data_source) {
			/* Flush the previous poller's buffer when crossing a poller
			 * boundary, then ALWAYS append the current data source. The
			 * previous shape put the append in an `else` branch, so the
			 * first data source for every non-first poller was dropped:
			 * it never made it into the new buffer and never got
			 * rebuilt. */
			if ($prev_poller > 0 && $data_source['poller_id'] != $prev_poller) {
				poller_update_poller_cache_from_buffer($_my_local_data_ids, $poller_items, $prev_poller);
				$_my_local_data_ids = array();
				$poller_items = array();
			}

			$_my_local_data_ids[] = $data_source['id'];
			$poller_items = array_merge($poller_items, update_poller_cache($data_source));

			$prev_poller = $data_source['poller_id'];
		}

		if (cacti_sizeof($_my_local_data_ids)) {
			poller_update_poller_cache_from_buffer($_my_local_data_ids, $poller_items, $prev_poller);
		}
	}
}

/**
 * Mass update of poller cache - can run in parallel to poller. Used as part of Cacti's lib
 * functionality.
 *
 * @param array/int $local_data_ids Either a scalar (all ids) or an array of data source to act on.
 * @param mixed &$poller_items The new items for poller cache.
 * @param int $poller_id The poller_id of the buffer.
 *
 * @return void No value is returned.
 */
function poller_update_poller_cache_from_buffer($local_data_ids, &$poller_items, $poller_id = 1) {
	global $config;

	$ids    = '';
	$raised = false;

	/* set all fields present value to 0, to mark the outliers when we are all done */
	if (cacti_sizeof($local_data_ids)) {
		/* SECURITY: Cast all elements to integers to prevent SQL Injection */
		$safe_ids = array_map('intval', $local_data_ids);
		$ids      = implode(', ', $safe_ids);

		if ($ids != '') {
			db_execute_prepared("UPDATE poller_item
				SET present = 0
				WHERE poller_id = ?
				AND local_data_id IN ($ids)",
				array($poller_id));

			if ($poller_id > 1) {
				if (remote_poller_up($poller_id)) {
					if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
						db_execute_prepared("UPDATE poller_item
							SET present = 0
							WHERE poller_id = ?
							AND local_data_id IN ($ids)",
							array($poller_id), true, $rcnn_id);
					} else {
						raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
						$raised = true;
					}
				} else {
					raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
					$raised = true;
				}
			}
		}
	} else {
		/* don't mark anything in case we have no $local_data_ids =>
		 *this would flush the whole table at bottom of this function */
	}

	/* setup the database call */
	$sql_prefix = 'INSERT INTO poller_item (local_data_id, poller_id, host_id, action, hostname, ' .
		'snmp_community, snmp_version, snmp_timeout, snmp_username, snmp_password, ' .
		'snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, snmp_context, snmp_engine_id, ' .
		'snmp_port, rrd_name, rrd_path, rrd_num, rrd_step, rrd_next_step, arg1, arg2, arg3, present) ' .
		'VALUES';

	$sql_suffix = ' ON DUPLICATE KEY UPDATE
		poller_id = VALUES(poller_id),
		host_id = VALUES(host_id),
		action = VALUES(action),
		hostname = VALUES(hostname),
		snmp_community = VALUES(snmp_community),
		snmp_version = VALUES(snmp_version),
		snmp_timeout = VALUES(snmp_timeout),
		snmp_username = VALUES(snmp_username),
		snmp_password = VALUES(snmp_password),
		snmp_auth_protocol = VALUES(snmp_auth_protocol),
		snmp_priv_passphrase = VALUES(snmp_priv_passphrase),
		snmp_priv_protocol = VALUES(snmp_priv_protocol),
		snmp_context = VALUES(snmp_context),
		snmp_engine_id = VALUES(snmp_engine_id),
		snmp_port = VALUES(snmp_port),
		rrd_path = VALUES(rrd_path),
		rrd_num = VALUES(rrd_num),
		rrd_step = VALUES(rrd_step),
		rrd_next_step = VALUES(rrd_next_step),
		arg1 = VALUES(arg1),
		arg2 = VALUES(arg2),
		arg3 = VALUES(arg3),
		present = 1';

	/* use a reasonable insert buffer, the default is 1MByte */
	$max_packet   = 256000;

	/* setup some defaults */
	$overhead     = strlen($sql_prefix) + strlen($sql_suffix);
	$buf_len      = 0;
	$buf_count    = 0;
	$buffer       = '';

	if (cacti_sizeof($poller_items)) {
		foreach ($poller_items as $record) {
			/* take care of invalid entries */
			if ($record == '') {
				continue;
			}

			if ($buf_count == 0) {
				$delim = ' ';
			} else {
				$delim = ', ';
			}

			$buffer .= $delim . $record;

			$buf_len += strlen($record);

			if ($overhead + $buf_len > $max_packet - 1024) {
				db_execute($sql_prefix . $buffer . $sql_suffix);

				if ($poller_id > 1) {
					if (remote_poller_up($poller_id)) {
						if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
							db_execute($sql_prefix . $buffer . $sql_suffix, true, $rcnn_id);
						} elseif (!$raised) {
							raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
							$raised = true;
						}
					} elseif (!$raised) {
						raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
						$raised = true;
					}
				}

				$buffer    = '';
				$buf_len   = 0;
				$buf_count = 0;
			} else {
				$buf_count++;
			}
		}
	}

	if ($buf_count > 0) {
		db_execute($sql_prefix . $buffer . $sql_suffix);

		if ($poller_id > 1) {
			if (remote_poller_up($poller_id)) {
				if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
					db_execute($sql_prefix . $buffer . $sql_suffix, true, $rcnn_id);
				} else {
					raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
					$raised = true;
				}
			} elseif (!$raised) {
				raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
				$raised = true;
			}
		}
	}

	/* remove stale records FROM the poller cache */
	if ($ids != '') {
		db_execute_prepared("DELETE FROM poller_item
			WHERE present = 0
			AND poller_id = ?
			AND local_data_id IN ($ids)",
			array($poller_id));

		if ($poller_id > 1) {
			if (remote_poller_up($poller_id)) {
				if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
					db_execute_prepared("DELETE FROM poller_item
						WHERE present = 0
						AND poller_id = ?
						AND local_data_id IN ($ids)",
						array($poller_id), true, $rcnn_id);
				} elseif (!$raised) {
					raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
				}
			} elseif (!$raised) {
				raise_message('poller_down_' . $poller_id, __('Remote Poller %s is Down, you will need to perform a FullSync once it is up again', $poller_id), MESSAGE_LEVEL_WARN);
			}
		}
	}

	/**
	 * Save the last time a device/site was created/updated
	 * for Caching.
	 */
	set_config_option('time_last_change_poller_item', time());

	/* Only SNMPv3 credentials live in the shared credential cache. Bump the version
	 * only when this flush touched v3 poller items, so a non-v3 (or non-SNMP) data
	 * source change does not force a needless credential cache rebuild. */
	if ($ids != '') {
		$v3_items = db_fetch_cell_prepared("SELECT COUNT(*) FROM poller_item
			WHERE poller_id = ?
			AND local_data_id IN ($ids)
			AND snmp_version = 3",
			array($poller_id));
	} else {
		$v3_items = db_fetch_cell('SELECT COUNT(*) FROM poller_item WHERE snmp_version = 3');
	}

	if ($v3_items > 0) {
		$cred_version = uniqid('', true);
		set_config_option('snmp_cred_version', $cred_version);

		/* A remote collector builds its host-local credential cache from its own
		 * database copy and reads this token from its own settings, so the main
		 * database bump alone never invalidates it. Push the same token to the
		 * affected remote poller so its next poll rebuilds the cache instead of
		 * serving stale/rotated credentials until the daily out-of-band rebuild. */
		if ($poller_id > 1 && remote_poller_up($poller_id)) {
			if (($rcnn_id = poller_push_to_remote_db_connect($poller_id, true)) !== false) {
				db_execute_prepared('REPLACE INTO settings (name, value) VALUES (\'snmp_cred_version\', ?)',
					array($cred_version), true, $rcnn_id);
			}
		}
	}
}

/**
 * Returns the host table column that push_out_host() copies into a data source
 * input field. A host field follows the device unless the data template enables
 * 'Use Per-Data Source Value' and also supplies a value. A per-data source field
 * that the template leaves empty, such as <ip> in the packaged 'Unix - Ping Host'
 * template, still follows the device.
 *
 * @param array $template_field The data template input field, with its type_code,
 *   t_value and value.
 *
 * @return string The host column to copy, or an empty string to leave the field alone.
 */
function push_out_host_field_column($template_field) {
	$type_code = strtolower((string) (isset($template_field['type_code']) ? $template_field['type_code'] : ''));

	if (!preg_match('/^' . VALID_HOST_FIELDS . '$/i', $type_code)) {
		return '';
	}

	if ($type_code == 'host_id') {
		return 'id';
	}

	if ((isset($template_field['t_value']) ? $template_field['t_value'] : '') == 'on' && (string) (isset($template_field['value']) ? $template_field['value'] : '') !== '') {
		return '';
	}

	return $type_code;
}

/**
 * For a given data template, update all input data and the poller cache. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $host_id Id of host, if any.
 * @param int $local_data_id Id of a single data source, if any.
 * @param int $data_template_id Id of data template works on table data_input_data and poller cache.
 *
 * @return void No value is returned.
 */
function push_out_host($host_id, $local_data_id = 0, $data_template_id = 0) {
	global $config;

	include_once($config['library_path'] . '/api_data_source.php');

	/* ok here's the deal: first we need to find every data source that uses this host.
	then we go through each of those data sources, finding each one using a data input method
	with "special fields". if we find one, fill it will the data here FROM this host */
	/* setup the poller items array */
	$poller_items    = array();
	$local_data_ids  = array();
	$hosts           = array();
	$template_fields = array();
	$sql_where       = '';
	$sql_where_p     = '';

	/* setup the sql where, and if using a host, get it's host information */
	if ($host_id > 0) {
		/* get all information about this host so we can write it to the data source */
		$hosts[$host_id] = db_fetch_row_prepared('SELECT ' . SQL_NO_CACHE . ' id AS host_id, host.*
			FROM host WHERE id = ?',
			array($host_id));

		$sql_where   .= ' AND dl.host_id=' . $host_id;
		$sql_where_p .= ' dl.host_id=' . $host_id;
	}

	/* sql WHERE for local_data_id */
	if ($local_data_id > 0) {
		$sql_where   .= ' AND dl.id = ' . $local_data_id;
		$sql_where_p .= ($sql_where_p != '' ? ' AND':'') . ' dl.id = ' . $local_data_id;
	}

	/* sql WHERE for data_template_id */
	if ($data_template_id > 0) {
		$sql_where   .= ' AND dtd.data_template_id = ' . $data_template_id;
		$sql_where_p .= ($sql_where_p != '' ? ' AND':'') . ' dtd.data_template_id = ' . $data_template_id;
	}

	$data_sources = db_fetch_assoc('SELECT ' . SQL_NO_CACHE . " dtd.id,
		dtd.data_input_id, dtd.local_data_id,
		dtd.local_data_template_data_id, dl.host_id,
		dl.data_template_id,
		dl.snmp_query_id, dl.snmp_index
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dl.id = dtd.local_data_id
		WHERE dtd.data_input_id > 0
		AND (dl.snmp_query_id = 0 OR (dl.snmp_query_id > 0 AND dl.snmp_index != ''))
		$sql_where");

	/**
	 * Mark poller_item as not present to remove stray entries in the end
	 */
	db_execute_prepared("UPDATE poller_item AS pi
		INNER JOIN data_local AS dl
		ON pi.local_data_id = dl.id
		INNER JOIN data_template_data AS dtd
		ON dl.id = dtd.local_data_id
		SET pi.present = 0
		WHERE $sql_where_p");

	/* loop through each matching data source */
	if (cacti_sizeof($data_sources)) {
		foreach ($data_sources as $data_source) {
			/* set the host information */
			if (!isset($hosts[$data_source['host_id']])) {
				$hosts[$data_source['host_id']] = db_fetch_row_prepared('SELECT *
					FROM host
					WHERE id = ?',
					array($data_source['host_id']));
			}
			$host = $hosts[$data_source['host_id']];

			/**
			 * get field information FROM the data template
			 */
			$template_key = $data_source['local_data_template_data_id'] . ':' . $data_source['data_input_id'];

			if ($data_source['local_data_template_data_id'] > 0 && !isset($template_fields[$template_key])) {
				$template_fields[$template_key] = db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . "
					did.value, did.t_value, dif.id, dif.type_code
					FROM data_input_fields AS dif
					LEFT JOIN data_input_data AS did
					ON dif.id = did.data_input_field_id
					AND did.data_template_data_id = ?
					WHERE dif.data_input_id = ?
					AND (did.t_value = '' OR did.t_value IS NULL OR (did.t_value = 'on' AND did.value = '') OR LOWER(dif.type_code) = 'host_id')
					AND dif.input_output = 'in'",
					array($data_source['local_data_template_data_id'], $data_source['data_input_id']));
			}

			/**
			 * loop through each field contained in the data template and push out a host value if:
			 * - the field is a valid "host field" and the data template does not supply
			 *   its own per-data source value for it
			 */
			if (!empty($template_fields[$template_key])) {
				foreach ($template_fields[$template_key] as $template_field) {
					$field  = push_out_host_field_column($template_field);
					$update = ($field !== '');

					if ($update) {
						// Don't mess with a field that does not exist
						// In the host table
						if (isset($host[$field])) {
							$old_data = db_fetch_row_prepared('SELECT *
								FROM data_input_data
								WHERE data_input_field_id = ?
								AND data_template_data_id = ?',
								array($template_field['id'], $data_source['id']));

							/* a value filled in for the first time is not a change worth a warning */
							if (isset($old_data['value']) && $old_data['value'] !== '' && $old_data['value'] != $host[$field]) {
								$old_log = cacti_redact_value($field, $old_data['value']);
								$new_log = cacti_redact_value($field, $host[$field]);
								cacti_log("WARNING: Poller Cache updated Device[{$host['id']}], DS[{$data_source['local_data_id']}], Field[$field], Old[$old_log], New[$new_log]", false, 'PCACHE', POLLER_VERBOSITY_MEDIUM);
							}

							db_execute_prepared('REPLACE INTO data_input_data
								(data_input_field_id, data_template_data_id, value)
								VALUES (?, ?, ?)',
								array($template_field['id'], $data_source['id'], $host[$field]));
						}
					}
				}
			}

			/**
			 * flag an update to the poller cache as well
			 */
			$local_data_ids[] = $data_source['local_data_id'];

			/* create a new compatible structure */
			$data = $data_source;
			$data['id'] = $data['local_data_id'];

			$poller_items = array_merge($poller_items, update_poller_cache($data));
		}
	}

	if (cacti_sizeof($hosts)) {
		$poller_ids = array();

		foreach($hosts as $host) {
			if (isset($host['poller_id'])) {
				$poller_ids[$host['poller_id']] = $host['poller_id'];
			}
		}

		if (cacti_sizeof($poller_ids) > 1) {
			cacti_log('WARNING: function push_out_host() discovered more than a single host', false, 'PCACHE');
		}
	}

	/* Flush the buffer. push_out_host() is documented as single-host
	 * scoped, but accepts $host_id = 0 with either a non-zero
	 * $local_data_id (data_sources.php save_component_data_source path)
	 * or a $data_template_id (template-wide push). The host-scoped
	 * branch knows its poller from $host_id; the host_id=0 branch may
	 * collect data sources spanning multiple pollers, so group by
	 * poller_id and flush each group separately. The pre-fix code did
	 * a single SELECT poller_id WHERE id=$host_id which returned NULL
	 * for $host_id=0 and silently flushed every collected row to
	 * poller 0. */
	if ($host_id > 0) {
		$poller_id = db_fetch_cell_prepared('SELECT poller_id
			FROM host
			WHERE id = ?',
			array($host_id));

		if (cacti_sizeof($local_data_ids)) {
			poller_update_poller_cache_from_buffer($local_data_ids, $poller_items, $poller_id);
		}
	} elseif (cacti_sizeof($local_data_ids)) {
		/* Map each local_data_id to its host's poller. Data sources
		 * without a device have host_id=0 and belong to the main poller. */
		$safe_ids = array_map('intval', $local_data_ids);
		$rows     = db_fetch_assoc('SELECT dl.id AS local_data_id, COALESCE(h.poller_id, 1) AS poller_id
			FROM data_local AS dl
			LEFT JOIN host AS h
			ON h.id = dl.host_id
			WHERE dl.id IN (' . implode(',', $safe_ids) . ')');

		$ids_by_poller = array();
		foreach ($rows as $row) {
			$ids_by_poller[$row['poller_id']][(int) $row['local_data_id']] = true;
		}

		/* Group $poller_items by their leading local_data_id column.
		 * api_poller_cache_item_add() emits each entry as a SQL VALUES
		 * tuple starting with `($local_data_id, ...)`. */
		$items_by_poller = array();
		foreach ($poller_items as $item) {
			if (!preg_match('/^\((\d+),/', $item, $m)) {
				continue;
			}
			$ldid = (int) $m[1];
			foreach ($ids_by_poller as $pid => $ldid_set) {
				if (isset($ldid_set[$ldid])) {
					$items_by_poller[$pid][] = $item;
					break;
				}
			}
		}

		foreach ($ids_by_poller as $pid => $ldid_set) {
			$pid_local_data_ids = array_keys($ldid_set);
			$pid_items          = isset($items_by_poller[$pid]) ? $items_by_poller[$pid] : array();
			poller_update_poller_cache_from_buffer($pid_local_data_ids, $pid_items, $pid);
		}

		$poller_id = cacti_sizeof($ids_by_poller) === 1 ? array_key_first($ids_by_poller) : 1;
	} else {
		$poller_id = 1;
	}

	/**
	 * Remove orphaned entries now
	 */
	$sql_where_p .= ($sql_where_p != '' ? ' AND ':'') . ' present = 0';

	db_execute_prepared("DELETE pi
		FROM poller_item AS pi
		INNER JOIN data_local AS dl
		ON pi.local_data_id = dl.id
		INNER JOIN data_template_data AS dtd
		ON dl.id = dtd.local_data_id
		WHERE $sql_where_p");

	api_data_source_cache_crc_update($poller_id);
}

/**
 * Handles the data input whitelist check. Used as part of Cacti's lib functionality.
 *
 * @param int $data_input_id The data input ID.
 *
 * @return bool True on success, false otherwise.
 */
function data_input_whitelist_check($data_input_id) {
	global $config;

	static $data_input_whitelist = null;
	static $validated_input_ids  = null;
	static $notified = array();

	// no whitelist file defined, everything whitelisted
	if (!isset($config['input_whitelist'])) {
		return true;
	}

	// whitelist is configured but does not exist, means nothing whitelisted
	if (!file_exists($config['input_whitelist'])) {
		return false;
	}

	// load whitelist, but only once within process execution
	if ($data_input_whitelist == null) {
		$data_input_ids = array_rekey(
			db_fetch_assoc('SELECT * FROM data_input'),
			'hash', array('id', 'name', 'input_string')
		);

		$data_input_whitelist = json_decode(file_get_contents($config['input_whitelist']), true);
		if ($data_input_whitelist === null) {
			cacti_log('ERROR: Failed to parse input whitelist file: ' . $config['input_whitelist']);
			return true;
		}

		if (cacti_sizeof($data_input_ids)) {
			foreach ($data_input_ids as $hash => $id) {
				if ($id['input_string'] != '') {
					if (isset($data_input_whitelist[$hash])) {
						if ($data_input_whitelist[$hash] == $id['input_string']) {
							$validated_input_ids[$id['id']] = true;
						} else {
							cacti_log('ERROR: Whitelist entry failed validation for Data Input: ' . $id['name'] . ' DI[' . $id['id'] . '].  Data Collection will not run.  Run CLI command input_whitelist.php --audit and --update to remediate.');
							$validated_input_ids[$id['id']] = false;
						}
					} else {
						cacti_log('WARNING: Whitelist entry missing for Data Input: ' . $id['name'] . ' DI[' . $id['id'] . '].  Run CLI command input_whitelist.php --update to remediate.');
						$validated_input_ids[$id['id']] = true;
					}
				} else {
					$validated_input_ids[$id['id']] = true;
				}
			}
		}
	}

	if (isset($validated_input_ids[$data_input_id])) {
		if ($validated_input_ids[$data_input_id] == true) {
			return true;
		} elseif (!isset($notified[$data_input_id])) {
			cacti_log('WARNING: Data Input ' . $data_input_id . ' failing validation check.');
			$notified[$data_input_id] = true;
			return false;
		} else {
			return false;
		}
	} else {
		return true;
	}
}

/**
 * Legacy wrapper function for Cacti plugins that may still be using the function under it's old
 * name. Used as part of Cacti's lib functionality.
 *
 * @param int $poller_id The poller to get server info from.
 *
 * @return array Information about the database server.
 */
function utilities_get_mysql_info($poller_id = 1) {
	global $local_db_cnn_id;

	if ($poller_id == 1) {
		$variables = array_rekey(db_fetch_assoc('SHOW GLOBAL VARIABLES'), 'Variable_name', 'Value');
	} else {
		$variables = array_rekey(db_fetch_assoc('SHOW GLOBAL VARIABLES', false, $local_db_cnn_id), 'Variable_name', 'Value');
	}

	if (stripos($variables['version'], 'MariaDB') !== false) {
		$database = 'MariaDB';
		$version  = str_ireplace('-MariaDB', '', $variables['version']);

		if (isset($variables['innodb_version'])) {
			$link_ver = substr($variables['innodb_version'], 0, 3);
		} else {
			$link_ver = $version;
		}
	} else {
		$database = 'MySQL';
		$version  = $variables['version'];
		$link_ver = substr($variables['version'], 0, 3);
	}

	return array(
		'database'  => $database,
		'version'   => $version,
		'link_ver'  => $link_ver,
		'variables' => $variables
	);
}

/**
 * utilities_mysql_variable_capabilities - return the support matrix for every
 * MySQL/MariaDB system variable that Cacti recommends tuning.  Each entry
 * carries a human readable description and its available settings (used for the
 * hover hint), plus the per-engine version boundaries at which the variable was
 * introduced, deprecated or removed.  A missing engine key means the variable
 * does not exist for that engine (rendered as N/A); an empty engine array means
 * the variable is supported for every version of that engine.
 *
 * @return array The capability matrix keyed by variable name.
 */
function utilities_mysql_variable_capabilities() {
	static $matrix = null;

	if ($matrix !== null) {
		return $matrix;
	}

	$matrix = array(
		'collation_server' => array(
			'description' => __('Default collation used by the server when creating databases and tables.'),
			'settings'    => __('e.g. utf8mb4_unicode_ci, utf8mb4_general_ci.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'character_set_server' => array(
			'description' => __('Default character set used by the server.'),
			'settings'    => __('e.g. utf8mb4, utf8, latin1.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'character_set_client' => array(
			'description' => __('Character set the client uses when sending statements to the server.'),
			'settings'    => __('e.g. utf8mb4, utf8, latin1.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'max_connections' => array(
			'description' => __('Maximum number of simultaneous client connections permitted.'),
			'settings'    => __('Integer; default 151. Allow enough for the pollers plus user logins.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'table_cache' => array(
			'description' => __('Legacy name for the open-table cache; renamed to table_open_cache.'),
			'settings'    => __('Integer. Use table_open_cache on modern servers.'),
			'MariaDB'     => array('removed' => '10.0.0'),
			'MySQL'       => array('removed' => '5.1.3'),
		),
		'max_allowed_packet' => array(
			'description' => __('Maximum size of one packet or any generated/intermediate string.'),
			'settings'    => __('Bytes; keep at or above 16M for remote pollers.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'max_heap_table_size' => array(
			'description' => __('Maximum size to which user-created MEMORY tables may grow.'),
			'settings'    => __('Bytes; sized relative to total system memory.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'tmp_table_size' => array(
			'description' => __('Maximum size of internal in-memory temporary tables before they spill to disk.'),
			'settings'    => __('Bytes; a larger value keeps temporary tables in memory.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'join_buffer_size' => array(
			'description' => __('Minimum per-join buffer size for joins that do not use indexes.'),
			'settings'    => __('Bytes; per-connection allocation, default 262144.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'sort_buffer_size' => array(
			'description' => __('Per-session buffer allocated for sorts (ORDER BY / GROUP BY).'),
			'settings'    => __('Bytes; per-connection allocation, default 2097152.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_file_per_table' => array(
			'description' => __('Store each InnoDB table and its indexes in its own .ibd tablespace file.'),
			'settings'    => __('ON or OFF; ON is recommended.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_file_format' => array(
			'description' => __('InnoDB on-disk file format (Antelope or Barracuda); Barracuda is now the only format.'),
			'settings'    => __('Antelope, Barracuda.'),
			'MariaDB'     => array('deprecated' => '10.2.2', 'removed' => '10.3.1'),
			'MySQL'       => array('deprecated' => '5.7.7', 'removed' => '8.0.0'),
		),
		'innodb_large_prefix' => array(
			'description' => __('Allow index key prefixes longer than 767 bytes (requires the Barracuda format).'),
			'settings'    => __('ON/1 or OFF/0; this behaviour is now always enabled.'),
			'MariaDB'     => array('deprecated' => '10.2.2', 'removed' => '10.3.1'),
			'MySQL'       => array('deprecated' => '5.7.7', 'removed' => '8.0.0'),
		),
		'innodb_buffer_pool_size' => array(
			'description' => __('Total memory InnoDB uses to cache table and index data.'),
			/* xgettext:no-php-format */
			'settings'    => __('Bytes; commonly 25%-80% of total system memory.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_doublewrite' => array(
			'description' => __('Write pages twice (the doublewrite buffer) to protect against partial page writes.'),
			'settings'    => __('ON or OFF.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_additional_mem_pool_size' => array(
			'description' => __('Legacy pool for the InnoDB internal data dictionary and structures.'),
			'settings'    => __('Bytes; obsolete on modern servers.'),
			'MariaDB'     => array('removed' => '10.0.0'),
			'MySQL'       => array('removed' => '5.7.4'),
		),
		'innodb_lock_wait_timeout' => array(
			'description' => __('Seconds an InnoDB transaction waits for a row lock before giving up.'),
			'settings'    => __('Seconds; default 50.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_flush_method' => array(
			'description' => __('Method used to flush data and log files to disk.'),
			'settings'    => __('O_DIRECT, fsync, O_DSYNC, and similar.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_flush_log_at_trx_commit' => array(
			'description' => __('Controls how the redo log is written and flushed at transaction commit.'),
			'settings'    => __('0, 1, or 2.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_file_io_threads' => array(
			'description' => __('Legacy single setting for InnoDB file I/O threads, replaced by the read/write I/O thread settings.'),
			'settings'    => __('Integer; superseded by innodb_read_io_threads and innodb_write_io_threads.'),
			'MariaDB'     => array('removed' => '5.5.0'),
			'MySQL'       => array('removed' => '5.5.0'),
		),
		'innodb_flush_log_at_timeout' => array(
			'description' => __('Write and flush the InnoDB redo log every N seconds.'),
			'settings'    => __('Seconds (1-2700); default 1.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_read_io_threads' => array(
			'description' => __('Number of I/O threads used for read operations in InnoDB.'),
			'settings'    => __('1-64; default 4.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_write_io_threads' => array(
			'description' => __('Number of I/O threads used for write operations in InnoDB.'),
			'settings'    => __('1-64; default 4.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_buffer_pool_instances' => array(
			'description' => __('Number of regions the InnoDB buffer pool is divided into.'),
			'settings'    => __('1-64; MariaDB removed this in 10.6.'),
			'MariaDB'     => array('deprecated' => '10.5.0', 'removed' => '10.6.0'),
			'MySQL'       => array(),
		),
		'innodb_io_capacity' => array(
			'description' => __('Estimated I/O operations per second available to InnoDB background tasks.'),
			'settings'    => __('Integer; use higher values for SSD/NVMe storage.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_io_capacity_max' => array(
			'description' => __('Maximum IOPS InnoDB may use when flushing falls behind.'),
			'settings'    => __('Integer; use higher values for SSD/NVMe storage.'),
			'MariaDB'     => array(),
			'MySQL'       => array(),
		),
		'innodb_flush_neighbors' => array(
			'description' => __('Flush neighbouring dirty pages in the same extent when flushing a page.'),
			'settings'    => __('0, 1, or 2; use 0 on SSD storage.'),
			'MariaDB'     => array(),
			'MySQL'       => array('deprecated' => '8.0.20', 'removed' => '8.4.0'),
		),
		'innodb_use_atomic_writes' => array(
			'description' => __('Use hardware atomic writes (MariaDB) so the doublewrite buffer can be safely disabled.'),
			'settings'    => __('ON or OFF; MariaDB only.'),
			'MariaDB'     => array(),
		),
		'innodb_snapshot_isolation' => array(
			'description' => __('Enforce strict snapshot isolation for InnoDB transactions.'),
			'settings'    => __('ON or OFF; back-ported to MariaDB 10.6.18+, 10.11.8+ and 11.4.2+. Set OFF for the Cacti poller.'),
			'MariaDB'     => array('introduced' => array('10.6.18', '10.11.8', '11.4.2')),
		),
	);

	return $matrix;
}

/**
 * utilities_mysql_normalize_version - reduce a server version string to its
 * leading numeric dotted component so version_compare() behaves predictably.
 * Server version() output often carries suffixes such as '-1:10.11.2+maria...'
 * or '-0ubuntu0.22.04.1' that version_compare() treats as pre-release markers.
 *
 * @param string $version The raw version string.
 *
 * @return string The numeric major.minor.patch prefix, or the input unchanged.
 */
function utilities_mysql_normalize_version($version) {
	if (preg_match('/^[0-9]+(\.[0-9]+)*/', $version, $matches)) {
		return $matches[0];
	}

	return $version;
}

/**
 * utilities_mysql_branch - return the major.minor branch of a version string.
 *
 * @param string $version The version string, e.g. '10.6.18'.
 *
 * @return string The branch, e.g. '10.6'.
 */
function utilities_mysql_branch($version) {
	$parts = explode('.', $version);

	return $parts[0] . '.' . (isset($parts[1]) ? $parts[1] : '0');
}

/**
 * utilities_mysql_version_introduced - decide whether a variable that was
 * introduced (and often back-ported to several stable branches) exists in the
 * given version.  The variable is present when the version is at or after the
 * introduction point for its own major.minor branch, or when the version lives
 * on a branch newer than every branch that received a back-port.
 *
 * @param string       $version The detected engine version string.
 * @param array|string $intro   One version, or a list of per-branch versions.
 *
 * @return bool True when the variable exists in the version.
 */
function utilities_mysql_version_introduced($version, $intro) {
	if (!is_array($intro)) {
		$intro = array($intro);
	}

	$vbranch = utilities_mysql_branch($version);
	$newest  = '0';

	foreach ($intro as $floor) {
		$fbranch = utilities_mysql_branch($floor);

		if (version_compare($fbranch, $newest, '>')) {
			$newest = $fbranch;
		}

		if ($vbranch === $fbranch) {
			return version_compare($version, $floor, '>=');
		}
	}

	return version_compare($vbranch, $newest, '>');
}

/**
 * utilities_mysql_variable_status - determine the support status of a single
 * capability-matrix variable for a specific database engine and version.
 *
 * @param array  $cap      A single entry from utilities_mysql_variable_capabilities().
 * @param string $database The detected engine, either 'MariaDB' or 'MySQL'.
 * @param string $version  The detected engine version string.
 *
 * @return string One of 'ok', 'deprecated', 'removed' or 'na'.
 */
function utilities_mysql_variable_status($cap, $database, $version) {
	if (!isset($cap[$database]) || !is_array($cap[$database])) {
		return 'na';
	}

	if ($version === null || $version === '') {
		return 'ok';
	}

	$version = utilities_mysql_normalize_version($version);
	$bounds  = $cap[$database];

	if (isset($bounds['introduced']) && !utilities_mysql_version_introduced($version, $bounds['introduced'])) {
		return 'na';
	}

	if (isset($bounds['removed']) && version_compare($version, $bounds['removed'], '>=')) {
		return 'removed';
	}

	if (isset($bounds['deprecated']) && version_compare($version, $bounds['deprecated'], '>=')) {
		return 'deprecated';
	}

	return 'ok';
}

/**
 * utilities_mysql_capability_cell - render the glyph for a capability-matrix
 * cell based on the variable support status.
 *
 * @param string $status One of 'ok', 'deprecated', 'removed' or 'na'.
 *
 * @return string The HTML glyph for the status.
 */
function utilities_mysql_capability_cell($status) {
	switch ($status) {
		case 'removed':
			return "<span class='deviceDown' title='" . __esc('Removed') . "'>R</span>";
		case 'deprecated':
			return "<span class='deviceRecovering' title='" . __esc('Deprecated') . "'>D</span>";
		case 'na':
			return "<span title='" . __esc('Not applicable to this engine') . "'>" . __('N/A') . '</span>';
		default:
			return "<i class='fa fa-check deviceUp' title='" . __esc('Supported') . "'></i>";
	}
}

/**
 * utilities_get_mysql_capabilities - render the MySQL/MariaDB capability matrix
 * as a separate table in the Database section.  Each recommended variable is
 * listed with its support status (supported, deprecated, removed or N/A) across
 * the common MariaDB and MySQL releases.  Hovering a variable name shows a hint
 * describing the feature and its available settings.
 *
 * @return void
 */
function utilities_get_mysql_capabilities() {
	global $config;

	$mysql_info = utilities_get_mysql_info($config['poller_id']);
	$database   = $mysql_info['database'];

	$capabilities = utilities_mysql_variable_capabilities();

	// Each column maps a short release label to a representative patch release of
	// that series so version_compare reflects a current, fully patched server
	// (including back-ported features).
	$columns = array(
		'MariaDB' => array(
			'10.5' => '10.5.27',
			'10.6' => '10.6.21',
			'11.4' => '11.4.5',
			'11.8' => '11.8.2',
		),
		'MySQL' => array(
			'8.0' => '8.0.40',
			'8.4' => '8.4.4',
			'9.x' => '9.1.0',
		),
	);

	$total_columns = 1;

	foreach ($columns as $versions) {
		$total_columns += cacti_sizeof($versions);
	}

	print '<tr class="tableHeader tableFixed">';
	print '<th colspan="2">' . __('%s Variable Capability Matrix', $database) . ' - ' . __('Support by engine and version for each Cacti-recommended variable') . '</th>';
	print '</tr>';

	form_alternate_row();
	print "<td colspan='2' style='text-align:left;padding:0px'>";
	print "<table id='mysql_capabilities' class='cactiTable' style='width:100%'>";
	print '<thead>';
	print "<tr class='tableHeader'>";
	print "  <th class='tableSubHeaderColumn' rowspan='2'>" . __('Variable') . '</th>';

	foreach ($columns as $engine => $versions) {
		print "  <th class='tableSubHeaderColumn center' colspan='" . cacti_sizeof($versions) . "'>" . html_escape($engine) . '</th>';
	}

	print '</tr>';
	print "<tr class='tableHeader'>";

	foreach ($columns as $engine => $versions) {
		foreach ($versions as $label => $v) {
			print "  <th class='tableSubHeaderColumn center'>" . html_escape($label) . '</th>';
		}
	}

	print '</tr>';
	print '</thead>';

	foreach ($capabilities as $name => $cap) {
		form_alternate_row();

		$title = html_escape($cap['description']) . '<br><br><strong>' . __esc('Available settings:') . '</strong> ' . html_escape($cap['settings']);

		print "<td><span class='cactiTooltipHint' tabindex='0' title='" . $title . "'>" . html_escape($name) . '</span></td>';

		foreach ($columns as $engine => $versions) {
			foreach ($versions as $v) {
				$status = utilities_mysql_variable_status($cap, $engine, $v);
				print "<td class='center'>" . utilities_mysql_capability_cell($status) . '</td>';
			}
		}

		form_end_row();
	}

	form_alternate_row();
	$legend  = "<i class='fa fa-check deviceUp'></i> " . __('Supported') . ' &nbsp; ';
	$legend .= "<span class='deviceRecovering'>D</span> " . __('Deprecated') . ' &nbsp; ';
	$legend .= "<span class='deviceDown'>R</span> " . __('Removed') . ' &nbsp; ';
	$legend .= __('N/A - Not applicable to this engine');
	print "<td colspan='" . $total_columns . "' class='left'>" . $legend . '</td>';
	form_end_row();

	print '</table>';
	print '</td>';
	form_end_row();
}

/**
 * Handles the utilities get mysql recommendations. Used as part of Cacti's lib functionality.
 *
 * @return int The resulting integer value.
 */
function utilities_get_mysql_recommendations() {
	global $config, $local_db_cnn_id;

	// MySQL/MariaDB Important Variables
	// Assume we are successfully, until we aren't!
	$result = DB_STATUS_SUCCESS;

	$memInfo = utilities_get_system_memory();

	$mysql_info = utilities_get_mysql_info($config['poller_id']);

	$database  = $mysql_info['database'];
	$version   = $mysql_info['version'];
	$link_ver  = $mysql_info['link_ver'];
	$variables = $mysql_info['variables'];

	$recommendations = array(
		'version' => array(
			'value' => ($database == 'MariaDB' ? '10.5' : '8.0'),
			'class' => 'warning',
			'measure' => 'ge',
			'comment' => __('MariaDB 10.5+ and MySQL 8.0+ are the recommended, supported releases (for example, the default database streams on Rocky Linux 9). Make sure you run the very latest release though which fixes a long standing low level networking issue that was causing spine many issues with reliability.')
		)
	);

	if (isset($variables['innodb_version']) && version_compare($variables['innodb_version'], '5.6', '<')) {
		if (version_compare($link_ver, '5.5', '>=')) {
			if (!isset($variables['innodb_version'])) {
				$recommendations += array(
					'innodb' => array(
						'value' => 'ON',
						'class' => 'warning',
						'measure' => 'equalint',
						'comment' => __('It is STRONGLY recommended that you enable InnoDB in any %s version greater than 5.5.3.', $database)
					)
				);

				$variables['innodb'] = 'UNSET';
			}
		}

		$recommendations += array(
			'collation_server' => array(
				'value' => 'utf8mb4_unicode_ci',
				'class' => 'warning',
				'measure' => 'equal',
				'comment' => __('When using Cacti with languages other than English, it is important to use the utf8mb4_unicode_ci collation type as some characters take more than a single byte.')
				),
			'character_set_server' => array(
				'value' => 'utf8mb4',
				'class' => 'warning',
				'measure' => 'equal',
				'comment' => __('When using Cacti with languages other than English, it is important to use the utf8mb4 character set as some characters take more than a single byte.')
				),
			'character_set_client' => array(
				'value' => 'utf8mb4',
				'class' => 'warning',
				'measure' => 'equal',
				'comment' => __('When using Cacti with languages other than English, it is important to use the utf8mb4 character set as some characters take more than a single byte.')
				)
		);
	} else {
		if (version_compare($link_ver, '5.2', '>=')) {
			if (!isset($variables['innodb_version']) &&
				($database == 'MySQL' || ($database == 'MariaDB' && version_compare($link_ver, '10.7', '<')))) {

				$recommendations += array(
					'innodb' => array(
						'value' => 'ON',
						'class' => 'warning',
						'measure' => 'equalint',
						'comment' => __('It is recommended that you enable InnoDB in any %s version greater than 5.1.', $database)
					)
				);

				$variables['innodb'] = 'UNSET';
			}
		}

		$recommendations += array(
			'collation_server' => array(
				'value' => 'utf8mb4_unicode_ci',
				'measure' => 'equal',
				'comment' => __('When using Cacti with languages other than English, it is important to use the utf8mb4_unicode_ci collation type as some characters take more than a single byte.')
				),
			'character_set_server' => array(
				'value' => 'utf8mb4',
				'class' => 'warning',
				'measure' => 'equal',
				'comment' => __('When using Cacti with languages other than English, it is important to use the utf8mb4 character set as some characters take more than a single byte.')
				),
			'character_set_client' => array(
				'value' => 'utf8mb4',
				'class' => 'warning',
				'measure' => 'equal',
				'comment' => __('When using Cacti with languages other than English, it is important to use the utf8mb4 character set as some characters take more than a single byte.')
				)
		);
	}

	$recommendations += array(
		'max_connections' => array(
			'value'   => '100',
			'measure' => 'ge',
			'comment' => __('Depending on the number of logins and use of spine data collector, %s will need many connections.  The calculation for spine is: total_connections = total_processes * (total_threads + script_servers + 1), then you must leave headroom for user connections, which will change depending on the number of concurrent login accounts.', $database)
			),
		'table_cache' => array(
			'value'   => '200',
			'measure' => 'ge',
			'comment' => __('Keeping the table cache larger means less file open/close operations when using innodb_file_per_table.')
			),
		'max_allowed_packet' => array(
			'value'   => 16777216,
			'measure' => 'ge',
			'comment' => __('With Remote polling capabilities, large amounts of data will be synced from the main server to the remote pollers.  Therefore, keep this value at or above 16M.')
			),
		'max_heap_table_size' => array(
			'value'   => '1.6',
			'measure' => 'pmem',
			'class'   => 'warning',
			'comment' => __('If using the Cacti Performance Booster and choosing a memory storage engine, you have to be careful to flush your Performance Booster buffer before the system runs out of memory table space.  This is done two ways, first reducing the size of your output column to just the right size.  This column is in the tables poller_output, and poller_output_boost.  The second thing you can do is allocate more memory to memory tables.  We have arbitrarily chosen a recommended value of 10%% of system memory, but if you are using SSD disk drives, or have a smaller system, you may ignore this recommendation or choose a different storage engine.  You may see the expected consumption of the Performance Booster tables under Console -> System Utilities -> View Boost Status.')
			),
		'tmp_table_size' => array(
			'value'   => '1.6',
			'measure' => 'pmem',
			'class'   => 'warning',
			'comment' => __('When executing subqueries, having a larger temporary table size, keep those temporary tables in memory.')
			),
		'join_buffer_size' => array(
			'value'   => '80',
			'measure' => 'cmem',
			'class'   => 'warning',
			'comment' => __('When performing joins, if they are below this size, they will be kept in memory and never written to a temporary file.  As this is a per connection memory allocation, care must be taken not to increase it too high.  The sum of the join_buffer_size + sort_buffer_size + read_buffer_size + read_rnd_buffer_size + thread_stack + binlog_cache_size + Core MySQL/MariaDB memory should be below 80%.  If the recommendation is negative, you must decrease this and or the sort_buffer_size until the recommendation fits within the allowable memory.')
			),
		'sort_buffer_size' => array(
			'value'   => '80',
			'measure' => 'cmem',
			'class'   => 'warning',
			'comment' => __('When performing joins, if they are below this size, they will be kept in memory and never written to a temporary file.  As this is a per connection memory allocation, care must be taken not to increase it too high.  The sum of the join_buffer_size + sort_buffer_size + read_buffer_size + read_rnd_buffer_size + thread_stack + binlog_cache_size + Core MySQL/MariaDB memory should be below 80%.  If the recommendation is negative, you must decrease this and or the sort_buffer_size until the recommendation fits within the allowable memory.')
			),
		'innodb_file_per_table' => array(
			'value'   => 'ON',
			'measure' => 'equalint',
			'class'   => 'error',
			'comment' => __('When using InnoDB storage it is important to keep your table spaces separate.  This makes managing the tables simpler for long time users of %s.  If you are running with this currently off, you can migrate to the per file storage by enabling the feature, and then running an alter statement on all InnoDB tables.', $database)
			),
		'innodb_file_format' => array(
			'value'   => 'Barracuda',
			'measure' => 'equal',
			'class'   => 'error',
			'comment' => __('When using innodb_file_per_table, it is important to set the innodb_file_format to Barracuda.  This setting will allow longer indexes important for certain Cacti tables.')
			),
		'innodb_large_prefix' => array(
			'value'   => '1',
			'measure' => 'equalint',
			'class'   => 'error',
			'comment' => __('If your tables have very large indexes, you must operate with the Barracuda innodb_file_format and the innodb_large_prefix equal to 1.  Failure to do this may result in plugins that can not properly create tables.')
			),
		'innodb_buffer_pool_size' => array(
			'value'   => '25',
			'measure' => 'pmem',
			'class' => 'warning',
			'comment' => __('InnoDB will hold as much tables and indexes in system memory as is possible.  Therefore, you should make the innodb_buffer_pool large enough to hold as much of the tables and index in memory.  Checking the size of the /var/lib/mysql/cacti directory will help in determining this value.  We are recommending 25%% of your systems total memory, but your requirements will vary depending on your systems size.')
			),
		'innodb_doublewrite' => array(
			'value'   => 'ON',
			'measure' => 'equalint',
			'class' => 'error',
			'comment' => __('This settings should remain ON unless your Cacti instances is running on either ZFS or FusionI/O which both have internal journaling to accommodate abrupt system crashes.  However, if you have very good power, and your systems rarely go down and you have backups, turning this setting to OFF can net you almost a 50% increase in database performance.')
			),
		'innodb_additional_mem_pool_size' => array(
			'value'   => '80M',
			'measure' => 'gem',
			'comment' => __('This is where metadata is stored. If you had a lot of tables, it would be useful to increase this.')
			),
		'innodb_lock_wait_timeout' => array(
			'value'   => '50',
			'measure' => 'ge',
			'comment' => __('Rogue queries should not for the database to go offline to others.  Kill these queries before they kill your system.')
			),
		'innodb_flush_method' => array(
			'value'   => 'O_DIRECT',
			'measure' => 'eq',
			'comment' => __('Maximum I/O performance happens when you use the O_DIRECT method to flush pages.')
			)
	);

	if (isset($variables['innodb_version'])) {
		if (version_compare($variables['innodb_version'], '5.6', '<')) {
			$recommendations += array(
				'innodb_flush_log_at_trx_commit' => array(
					'value'   => '2',
					'measure' => 'equal',
					'comment' => __('Setting this value to 2 means that you will flush all transactions every second rather than at commit.  This allows %s to perform writing less often.', $database)
				),
				'innodb_file_io_threads' => array(
					'value'   => '16',
					'measure' => 'ge',
					'comment' => __('With modern SSD type storage, having multiple io threads is advantageous for applications with high io characteristics.')
					)
			);
		} elseif ($database == 'MariaDB' && version_compare($variables['innodb_version'], '10.5', '<') || $database == 'MySQL') {
			$recommendations += array(
				'innodb_flush_log_at_timeout' => array(
					'value'   => '3',
					'measure'  => 'ge',
					'comment'  => __('As of %s %s, the you can control how often %s flushes transactions to disk.  The default is 1 second, but in high I/O systems setting to a value greater than 1 can allow disk I/O to be more sequential', $database, $version, $database),
					),
				'innodb_read_io_threads' => array(
					'value'   => '32',
					'measure' => 'ge',
					'comment' => __('With modern SSD type storage, having multiple read io threads is advantageous for applications with high io characteristics.  Depending on your MariaDB/MySQL versions, this value can go as high as 64.  But try to keep the number less than your total SMT threads on the database server.')
					),
				'innodb_write_io_threads' => array(
					'value'   => '16',
					'measure' => 'ge',
					'comment' => __('With modern SSD type storage, having multiple write io threads is advantageous for applications with high io characteristics.  Depending on your MariaDB/MySQL versions, this value can go as high as 64.  But try to keep the number less than your total SMT threads on the database server.')
					),
				'innodb_buffer_pool_instances' => array(
					'value' => '16',
					'measure' => 'pinst',
					'class' => 'warning',
					'comment' => ($database == 'MySQL' ? __('%s will divide the innodb_buffer_pool into memory regions to improve performance for versions of MySQL upto and including MySQL 8.0.  The max value is 64, but should not exceed more than the number of CPU cores/threads.  When your innodb_buffer_pool is less than 1GB, you should use the pool size divided by 128MB.  Continue to use this equation up to the max of the number of CPU cores or 64.', $database): __('%s will divide the innodb_buffer_pool into memory regions to improve performance for versions of MariaDB less than 10.5.  The max value is 64, but should not exceed more than the number of CPU cores/threads.  When your innodb_buffer_pool is less than 1GB, you should use the pool size divided by 128MB.  Continue to use this equation up to the max the number of CPU cores or 64.', $database))
					),
				'innodb_io_capacity' => array(
					'value' => '5000',
					'measure' => 'ge',
					'class' => 'warning',
					'comment' => __('If you have SSD disks, use this suggestion.  If you have physical hard drives, use 200 * the number of active drives in the array.  If using NVMe or PCIe Flash, much larger numbers as high as 100000 can be used.')
					),
				'innodb_io_capacity_max' => array(
					'value' => '10000',
					'measure' => 'ge',
					'class' => 'warning',
					'comment' => __('If you have SSD disks, use this suggestion.  If you have physical hard drives, use 2000 * the number of active drives in the array.  If using NVMe or PCIe Flash, much larger numbers as high as 200000 can be used.')
					),
				'innodb_flush_neighbors' => array(
					'value' => '0',
					'measure' => 'equalint',
					'class' => 'warning',
					'comment' => __('If you have SSD disks, set this to 0. Otherwise, do not set this setting.')
					)
			);
		} else {
			$recommendations += array(
				'innodb_flush_log_at_timeout' => array(
					'value'   => '3',
					'measure'  => 'ge',
					'comment'  => __('As of %s %s, the you can control how often %s flushes transactions to disk.  The default is 1 second, but in high I/O systems setting to a value greater than 1 can allow disk I/O to be more sequential', $database, $version, $database),
					),
				'innodb_read_io_threads' => array(
					'value'   => '32',
					'measure' => 'ge',
					'comment' => __('With modern SSD type storage, having multiple read io threads is advantageous for applications with high io characteristics.')
					),
				'innodb_write_io_threads' => array(
					'value'   => '16',
					'measure' => 'ge',
					'comment' => __('With modern SSD type storage, having multiple write io threads is advantageous for applications with high io characteristics.')
					),
				'innodb_io_capacity' => array(
					'value' => '5000',
					'measure' => 'ge',
					'class' => 'warning',
					'comment' => __('If you have SSD disks, use this suggestion.  If you have physical hard drives, use 200 * the number of active drives in the array.  If using NVMe or PCIe Flash, much larger numbers as high as 100000 can be used.')
					),
				'innodb_io_capacity_max' => array(
					'value' => '10000',
					'measure' => 'ge',
					'class' => 'warning',
					'comment' => __('If you have SSD disks, use this suggestion.  If you have physical hard drives, use 2000 * the number of active drives in the array.  If using NVMe or PCIe Flash, much larger numbers as high as 200000 can be used.')
					),
				'innodb_flush_neighbors' => array(
					'value' => '0',
					'measure' => 'equalint',
					'class' => 'warning',
					'comment' => __('If you have SSD disks, set this to 0. Otherwise, do not set this setting.')
					)
			);

			unset($recommendations['innodb_additional_mem_pool_size']);
		}
	}

	if ($database == 'MariaDB' && version_compare($version, '10.2.4', '>')) {
		$recommendations['innodb_doublewrite'] = array(
			'value'   => 'OFF',
			'measure' => 'equalint',
			'class' => 'error',
			'comment' => __('When using MariaDB 10.2.4 and above, this setting should be off if atomic writes are enabled.  Therefore, please enable atomic writes instead of the double write buffer as it will increase performance.')
		);

		$recommendations['innodb_use_atomic_writes'] = array(
			'value'   => 'ON',
			'measure' => 'equalint',
			'class' => 'error',
			'comment' => __('When using MariaDB 10.2.4 and above, you can use atomic writes over the doublewrite buffer to increase performance.')
		);
	}

	// Drop any recommendation for a variable that is deprecated, removed or does
	// not exist in the detected engine and version so we only suggest tunables
	// that are actually present on this server.
	$capabilities = utilities_mysql_variable_capabilities();

	foreach (array_keys($recommendations) as $rec_name) {
		if (!isset($capabilities[$rec_name])) {
			continue;
		}

		$status = utilities_mysql_variable_status($capabilities[$rec_name], $database, $version);

		if ($status == 'deprecated' || $status == 'removed' || $status == 'na') {
			unset($recommendations[$rec_name]);
		}
	}

	if (file_exists('/etc/my.cnf.d/server.cnf')) {
		$location = '/etc/my.cnf.d/server.cnf';
	} else {
		$location = '/etc/my.cnf';
	}

	if ($database == 'MariaDB') {
		$variables_url = 'https://mariadb.com/kb/en/server-system-variables/';
	} else {
		$variables_url = html_escape('https://dev.mysql.com/doc/refman/' . $link_ver . '/en/server-system-variables.html');
	}

	print '<tr class="tableHeader tableFixed">';
	print '<th colspan="2">' . __('%s Tuning', $database) . ' (' . $location . ') - [ <a class="linkOverDark" target="_blank" href="' . $variables_url . '">' .  __('Documentation') . '</a> ] ' . __('Note: Many changes below require a database restart') . '</th>';
	print '</tr>';

	form_alternate_row();
	print "<td colspan='2' style='text-align:left;padding:0px'>";
	print "<table id='mysql' class='cactiTable' style='width:100%'>";
	print "<thead>";
	print "<tr class='tableHeader'>";
	print "  <th class='tableSubHeaderColumn'>" . __('Variable')          . "</th>";
	print "  <th class='tableSubHeaderColumn right'>" . __('Current Value'). "</th>";
	print "  <th class='tableSubHeaderColumn center'>&nbsp;</th>";
	print "  <th class='tableSubHeaderColumn'>" . __('Recommended Value') . "</th>";
	print "  <th class='tableSubHeaderColumn'>" . __('Comments')          . "</th>";
	print "</tr>";
	print "</thead>";

	$innodb_pool_size = 0;
	foreach ($recommendations as $name => $r) {
		if (isset($variables[$name])) {
			$class = '';

			// Unset $passed so that we only display fields that we checked
			unset($passed);

			$compare = '';
			$value_recommend = isset($r['value']) ? $r['value'] : '<unset>';
			$value_current   = isset($variables[$name]) ? $variables[$name] : '<unset>';
			$value_display   = $value_current;

			switch($r['measure']) {
			case 'gem':
				$compare = '>=';
				$value_display = ($variables[$name]/1024/1024) . ' M';
				$value = trim($r['value'], 'M') * 1024 * 1024;
				if ($variables[$name] < $value) {
					$passed = false;
				}
				break;
			case 'ge':
				$compare = '>=';
				$passed = (version_compare($value_current, $value_recommend, '>='));
				break;
			case 'eq':
			case 'equalint':
			case 'equal':
				$compare = '=';
				if (!isset($variables[$name])) {
					$passed = false;
				} else {
					$e_var = $variables[$name];
					$e_rec = $value_recommend;
					if ($r['measure'] == 'equalint') {
						$e_var = (!strcasecmp('on', $e_var) ? 1 : (!strcasecmp('off', $e_var) ? 0 : $e_var));
						$e_rec = (!strcasecmp('on', $e_rec) ? 1 : (!strcasecmp('off', $e_rec) ? 0 : $e_rec));
					}
					$passed = $e_var == $e_rec;
				}
				break;
			case 'pmem':
				if (isset($memInfo['MemTotal'])) {
					$totalMem = $memInfo['MemTotal'];
				} elseif (isset($memInfo['TotalVisibleMemorySize'])) {
					$totalMem = $memInfo['TotalVisibleMemorySize'];
				} else {
					break;
				}

				if ($name == 'innodb_buffer_pool_size') {
					$innodb_pool_size = $variables[$name];
				}

				$compare = '>=';
				$passed = ($variables[$name] >= ($r['value']*$totalMem/100));
				$value_display = round($variables[$name]/1024/1024, 2) . ' M';
				$value_recommend = round($r['value']*$totalMem/100/1024/1024, 2) . ' M';
				break;
			case 'cmem':
				if (isset($memInfo['MemTotal'])) {
					$totalMem = $memInfo['MemTotal'];
				} elseif (isset($memInfo['TotalVisibleMemorySize'])) {
					$totalMem = $memInfo['TotalVisibleMemorySize'];
				} else {
					break;
				}

				if ($config['poller_id'] == 1) {
					$maxConnections = db_fetch_cell('SELECT @@GLOBAL.max_connections');
				} else {
					$maxConnections = db_fetch_cell('SELECT @@GLOBAL.max_connections', '', false, $local_db_cnn_id);
				}

				if ($name == 'sort_buffer_size') {
					if ($config['poller_id'] == 1) {
						if ($database == 'MariaDB') {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.query_cache_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.join_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)');
						} else {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.join_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)');
						}
					} else {
						if ($database == 'MariaDB') {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.query_cache_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.join_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)', '', false, $local_db_cnn_id);
						} else {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.join_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)', '', false, $local_db_cnn_id);
						}
					}
				} else {
					if ($config['poller_id'] == 1) {
						if ($database == 'MariaDB') {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.query_cache_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.sort_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)');
						} else {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.sort_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)');
						}
					} else {
						if ($database == 'MariaDB') {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.query_cache_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.sort_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)', '', false, $local_db_cnn_id);
						} else {
							$totalMemorySans = db_fetch_cell('SELECT @@GLOBAL.key_buffer_size +
								@@GLOBAL.tmp_table_size +
								@@GLOBAL.innodb_buffer_pool_size +
								@@GLOBAL.innodb_log_buffer_size
								+ @@GLOBAL.max_connections * (
									@@GLOBAL.sort_buffer_size +
									@@GLOBAL.read_buffer_size +
									@@GLOBAL.read_rnd_buffer_size +
									@@GLOBAL.thread_stack +
									@@GLOBAL.binlog_cache_size)', '', false, $local_db_cnn_id);
						}
					}
				}

				$remainingMem = ($totalMem * 0.8) - $totalMemorySans;

				/* max_connections is read from the server, and a user without
				   rights to the global variable gets nothing back. Dividing by
				   that is fatal on PHP 8 rather than the warning it once was. */
				$recommendation = $maxConnections > 0 ? $remainingMem / $maxConnections : 0;

				$compare = '<=';
				$passed = ($variables[$name] >= ($recommendation/1024/1024)) && $recommendation > 0;
				$value_display = round($variables[$name]/1024/1024, 2) . ' M';
				$value_recommend = round($recommendation/1024/1024, 2) . ' M';

				break;
			case 'pinst':
				$compare = '>=';

				// Divide the buffer pool size by 128MB, and ensure 1 or more
				$pool_instances = round(($innodb_pool_size / 1024 / 1024 / 128) + 0.5);

				if ($config['cacti_server_os'] == 'win32') {
					$nproc = getenv('NUMBER_OF_PROCESSORS');
				} else {
					$nproc = system('nproc');
				}

				if ($pool_instances > $nproc) {
					$pool_instances = $nproc;
				}

				if ($pool_instances < 1) {
					$pool_instances = 1;
				} elseif ($pool_instances > 64) {
					$pool_instances = 64;
				}

				$passed = ($variables[$name] >= $pool_instances);
				$value_recommend = $pool_instances;
				break;
			default:
				$compare = $r['measure'];
				$passed = true;
			}

			if (isset($passed)) {
				if (!$passed) {
					if (isset($r['class']) && $r['class'] == 'warning') {
						$class = 'textWarning';
						if ($result == DB_STATUS_SUCCESS) {
							$result = DB_STATUS_WARNING;
						}
					} else {
						$class = 'textError';
						if ($result != DB_STATUS_ERROR) {
							$result = DB_STATUS_ERROR;
						}
					}
				}

				form_alternate_row();

				print '<td>' . html_escape($name) . '</td>';
				print "<td class='right $class'>" . html_escape($value_display) . '</td>';
				print "<td class='center'>" . html_escape($compare) . '</td>';
				print '<td>' . html_escape($value_recommend) . '</td>';
				print "<td class='$class'>" . html_escape($r['comment']) . '</td>';

				form_end_row();
			}

		}
	}
	print "</table>";
	print "</td>";
	form_end_row();
	return $result;
}

/**
 * Handles the utilities PHP modules. Used as part of Cacti's lib functionality.
 *
 * @return string The resulting string.
 */
function utilities_php_modules() {
	/*
	   Gather phpinfo into a string variable - This has to be done before
	   any headers are sent to the browser, as we are going to do some
	   output buffering fun
	*/

	ob_start();
	phpinfo(INFO_MODULES);
	$php_info = ob_get_contents();
	ob_end_clean();

	/* Remove nasty style sheets, links and other junk */
	$php_info = str_replace("\n", '', $php_info);
	$php_info = preg_replace('/^.*\<body\>/', '', $php_info);
	$php_info = preg_replace('/\<\/body\>.*$/', '', $php_info);
	$php_info = preg_replace('/(\<a name.*\>)([^<>]*)(\<\/a\>)/U', '$2', $php_info);
	$php_info = preg_replace('/\<img.*\>/U', '', $php_info);
	$php_info = preg_replace('/\<div[^<>]*\>\<\/div\>/U', '', $php_info);
	$php_info = preg_replace('/\<\/?address\>/', '', $php_info);

	return $php_info;
}

/**
 * Handles the memory bytes. Used as part of Cacti's lib functionality.
 *
 * @param mixed $val The val.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function memory_bytes($val) {
	$val  = trim($val);
	$last = strtolower($val[strlen($val)-1]);
	$val  = trim($val, 'GMKgmk');
	switch($last) {
		case 'g':
			$val *= 1024;
		case 'm':
			$val *= 1024;
		case 'k':
			$val *= 1024;
	}

	return $val;
}

/**
 * Handles the memory readable. Used as part of Cacti's lib functionality.
 *
 * @param mixed $val The val.
 *
 * @return string The resulting string.
 */
function memory_readable($val) {
	if ($val < 1024) {
		$val_label = 'bytes';
	} elseif ($val < 1048576) {
		$val_label = 'K';
		$val /= 1024;
	} elseif ($val < 1073741824) {
		$val_label = 'M';
		$val /= 1048576;
	} else {
		$val_label = 'G';
		$val /= 1073741824;
	}

	return $val . $val_label;
}

/**
 * Handles the utilities get system memory. Used as part of Cacti's lib functionality.
 *
 * @return array An array of results.
 */
function utilities_get_system_memory() {
	global $config;

	$memInfo = array();

	if ($config['cacti_server_os'] == 'win32') {
		exec('wmic os get FreePhysicalMemory', $memInfo['FreePhysicalMemory']);
		exec('wmic os get FreeSpaceInPagingFiles', $memInfo['FreeSpaceInPagingFiles']);
		exec('wmic os get FreeVirtualMemory', $memInfo['FreeVirtualMemory']);
		exec('wmic os get SizeStoredInPagingFiles', $memInfo['SizeStoredInPagingFiles']);
		exec('wmic os get TotalVirtualMemorySize', $memInfo['TotalVirtualMemorySize']);
		exec('wmic os get TotalVisibleMemorySize', $memInfo['TotalVisibleMemorySize']);
		if (cacti_sizeof($memInfo)) {
			foreach ($memInfo as $key => $values) {
				$memInfo[$key] = $values[1] * 1000;
			}
		}
	} else {
		$file = '';
		if (file_exists('/proc/meminfo')) {
			$file = '/proc/meminfo';
		} elseif(file_exists('/linux/proc/meminfo')) {
			$file = '/linux/proc/meminfo';
		} elseif(file_exists('/compat/linux/proc/meminfo')) {
			$file = '/compat/linux/proc/meminfo';
		} elseif(file_exists('/usr/compat/linux/proc/meminfo')) {
			$file = '/usr/compat/linux/proc/meminfo';
		}

		if ($file != '') {
			$data = explode("\n", file_get_contents($file));
			foreach ($data as $l) {
				if (trim($l) != '') {
					[$key, $val] = explode(':', $l);
					$val = trim($val, " kBb\r\n");
					$memInfo[$key] = round($val * 1000,0);
				}
			}
		} elseif (file_exists('/usr/bin/free')) {
			$menInfo   = array();
			$output    = array();
			$exit_code = 0;

			exec('/usr/bin/free', $output, $exit_code);
			if ($exit_code == 0) {
				foreach ($output as $line) {
					$parts = preg_split('/\s+/', $line);
					switch ($parts[0]) {
					case 'Mem:':
						$memInfo['MemTotal']  = (isset($parts[1]) ? $parts[1]*1000:0);
						$memInfo['MemUsed']   = (isset($parts[2]) ? $parts[2]*1000:0);
						$memInfo['MemFree']   = (isset($parts[3]) ? $parts[3]*1000:0);
						$memInfo['MemShared'] = (isset($parts[4]) ? $parts[4]*1000:0);
						$memInfo['Buffers']   = (isset($parts[5]) ? $parts[5]*1000:0);
						$memInfo['Cached']    = (isset($parts[6]) ? $parts[6]*1000:0);
						break;
					case '-/+':
						$memInfo['Active']    = (isset($parts[2]) ? $parts[3]*1000:0);
						$memInfo['Inactive']  = (isset($parts[3]) ? $parts[3]*1000:0);
						break;
					case 'Swap:':
						$memInfo['SwapTotal'] = (isset($parts[1]) ? $parts[1]*1000:0);
						$memInfo['SwapUsed']  = (isset($parts[2]) ? $parts[2]*1000:0);
						break;
					}
				}
			}
		}
	}

	return $memInfo;
}

/**
 * Handles the utility PHP sort extensions. Used as part of Cacti's lib functionality.
 *
 * @param mixed $a The a.
 * @param mixed $b The b.
 *
 * @return int The resulting integer value.
 */
function utility_php_sort_extensions($a, $b) {
	$name_a = isset($a['name']) ? $a['name'] : '';
	$name_b = isset($b['name']) ? $b['name'] : '';
	return strcasecmp($name_a, $name_b);
}


/**
 * Handles the utility PHP extensions. Used as part of Cacti's lib functionality.
 *
 * @return array An array of results.
 */
function utility_php_extensions() {
	global $config;

	$php_binary = read_config_option('path_php_binary', true);

	/* SECURITY: Validate the binary path prevents RCE if the database is compromised */
	if (empty($php_binary) || !is_executable($php_binary) || !preg_match('/^php[0-9.]*(?:-cgi|-fpm)?(?:\.exe)?$/i', basename($php_binary))) {
		cacti_log('ERROR: Invalid or non-executable PHP binary path configured: ' . $php_binary, false, 'SYSTEM');

		return array();
	}

	$php      = cacti_escapeshellcmd($php_binary);
	$php_file = cacti_escapeshellarg($config['base_path'] . '/install/cli_check.php') . ' extensions';
	$json     = shell_exec($php . ' -q ' . $php_file);
	$ext = @json_decode($json, true);

	utility_php_verify_extensions($ext, 'web');
	utility_php_set_installed($ext);

	return $ext;
}

/**
 * Handles the utility PHP verify extensions. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$extensions The extensions.
 * @param string $source The source.
 *
 * @return void No value is returned.
 */
function utility_php_verify_extensions(&$extensions, $source) {
	global $config;

	if (empty($extensions)) {
		$extensions = array(
			'ctype'     => array('cli' => false, 'web' => false),
			'date'      => array('cli' => false, 'web' => false),
			'filter'    => array('cli' => false, 'web' => false),
			'gd'        => array('cli' => false, 'web' => false),
			'gmp'       => array('cli' => false, 'web' => false),
			'hash'      => array('cli' => false, 'web' => false),
			'intl'      => array('cli' => false, 'web' => false),
			'json'      => array('cli' => false, 'web' => false),
			'ldap'      => array('cli' => false, 'web' => false),
			'mbstring'  => array('cli' => false, 'web' => false),
			'openssl'   => array('cli' => false, 'web' => false),
			'pcre'      => array('cli' => false, 'web' => false),
			'PDO'       => array('cli' => false, 'web' => false),
			'pdo_mysql' => array('cli' => false, 'web' => false),
			'session'   => array('cli' => false, 'web' => false),
			'simplexml' => array('cli' => false, 'web' => false),
			'sockets'   => array('cli' => false, 'web' => false),
			'spl'       => array('cli' => false, 'web' => false),
			'standard'  => array('cli' => false, 'web' => false),
			'xml'       => array('cli' => false, 'web' => false),
			'zlib'      => array('cli' => false, 'web' => false)
		);

		if ($config['cacti_server_os'] == 'unix') {
			$extensions['posix'] = array('cli' => false, 'web' => false);
			$extensions['pcntl'] = array('cli' => false, 'web' => true);
		} else {
			$extensions['com_dotnet'] = array('cli' => false, 'web' => false);
		}
	}

	uksort($extensions, 'utility_php_sort_extensions');

	foreach ($extensions as $name=>$extension) {
		if (extension_loaded($name)){
			$extensions[$name][$source] = true;
		}
	}
}

/**
 * Handles the utility PHP recommends. Used as part of Cacti's lib functionality.
 *
 * @return array An array of results.
 */
function utility_php_recommends() {
	global $config;

	$php_binary = read_config_option('path_php_binary', true);

	/* SECURITY: Validate the binary path prevents RCE if the database is compromised */
	if (empty($php_binary) || !is_executable($php_binary) || !preg_match('/^php[0-9.]*(?:-cgi|-fpm)?(?:\.exe)?$/i', basename($php_binary))) {
		cacti_log('ERROR: Invalid or non-executable PHP binary path configured: ' . $php_binary, false, 'SYSTEM');

		return array();
	}

	$php      = cacti_escapeshellcmd($php_binary);
	$php_file = cacti_escapeshellarg($config['base_path'] . '/install/cli_check.php') . ' recommends';
	$json     = shell_exec($php . ' -q ' . $php_file);
	$ext = array('web' => '', 'cli' => '');
	$ext['cli'] = @json_decode($json, true);

	utility_php_verify_recommends($ext['web'], 'web');
	utility_php_set_recommends_text($ext);

	return $ext;
}

/**
 * Handles the utility get formatted bytes. Used as part of Cacti's lib functionality.
 *
 * @param mixed $input_value The input value.
 * @param string $wanted_type The wanted type.
 * @param mixed &$output_value The output value.
 * @param string $default_type The default type.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function utility_get_formatted_bytes($input_value, $wanted_type, &$output_value, $default_type = 'B') {

	$default_type = strtoupper($default_type);
	$multiplier = array(
		'B' => 1,
		'K' => 1024,
		'M' => 1024*1024,
		'G' => 1024*1024*1024,
	);

	if ($input_value > 0 && preg_match('/([0-9.]+)([BKMG]){0,1}/i',$input_value,$matches)) {
		$input_value = $matches[1];
		if (isset($matches[2])) {
			$default_type = $matches[2];
		}

		if (isset($multiplier[$default_type])) {
			$input_value = $input_value * $multiplier[$default_type];
		}
	}

	if (intval($input_value) < 0) {
		$output_value = $input_value . $wanted_type;
	} elseif (isset($multiplier[$wanted_type])) {
		$output_value = ($input_value / $multiplier[$wanted_type]) . $wanted_type;
	} elseif (isset($multiplier[$default_type])) {
		$output_value = ($input_value * $multiplier[$default_type]) . $default_type;
	} else {
		$output_value = $input_value . 'B';
	}
	return $input_value;
}

/**
 * Handles the utility PHP verify recommends. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$recommends The recommends.
 * @param string $source The source.
 *
 * @return void No value is returned.
 */
function utility_php_verify_recommends(&$recommends, $source) {
	global $original_memory_limit;

	$rec_version    = '5.4.0';
	$rec_memory_mb  = (version_compare(PHP_VERSION, '7.0.0', '<') ? 800 : 400);
	$rec_execute_m  = 1;
	$memory_ini     = (isset($original_memory_limit) ? $original_memory_limit : ini_get('memory_limit'));

	// adjust above appropriately (used in configs)
	$rec_execute    = $rec_execute_m * 60;
	$rec_memory     = utility_get_formatted_bytes($rec_memory_mb, 'M', $rec_memory_mb, 'M');
	$memory_limit   = utility_get_formatted_bytes($memory_ini, 'M', $memory_ini, 'B');

	$execute_time   = ini_get('max_execution_time');
	$timezone       = ini_get('date.timezone');

	$config_file    = get_cfg_var('cfg_file_path');
	$cfg_values     = (is_string($config_file) && $config_file !== '' && is_file($config_file) && is_readable($config_file))
		? parse_ini_file($config_file)
		: array();
	$cfg_values     = is_array($cfg_values) ? $cfg_values : array();
	$cfg_mem_limit  = empty($cfg_values['memory_limit']) ? '' : $cfg_values['memory_limit'];
	$cfg_timezone   = empty($cfg_values['date.timezone']) ? '' : $cfg_values['date.timezone'];
	$cfg_max_exec   = empty($cfg_values['max_execution_time']) ? '' : $cfg_values['max_execution_time'];

	$recommends = array(
		array(
			'name'        => 'location',
			'value'       => get_cfg_var('cfg_file_path'),
			'current'     => get_cfg_var('cfg_file_path'),
			'status'      => 2,
		),
		array(
			'name'        => 'version',
			'value'       => $rec_version,
			'current'     => PHP_VERSION,
			'status'      => version_compare(PHP_VERSION, $rec_version, '>=') ? DB_STATUS_SUCCESS : DB_STATUS_ERROR,
		),
		array(
			'name'        => 'memory_limit',
			'value'       => $rec_memory_mb,
			'current'     => $memory_ini,
			'status'      => (($memory_limit <= 0 || $memory_limit >= $rec_memory) ? DB_STATUS_SUCCESS :($memory_limit != $cfg_mem_limit ? DB_STATUS_RESTART :  DB_STATUS_WARNING)),
		),
		array(
			'name'        => 'max_execution_time',
			'value'       => $rec_execute,
			'current'     => $execute_time,
			'status'      => (($execute_time <= 0 || $execute_time >= $rec_execute) ? DB_STATUS_SUCCESS : ($execute_time != $cfg_max_exec ? DB_STATUS_RESTART : DB_STATUS_WARNING)),
		),
		array(
			'name'        => 'date.timezone',
			'value'       => '<timezone>',
			'current'     => $timezone,
			'status'      => ($timezone ? DB_STATUS_SUCCESS : ($timezone != $cfg_timezone ? DB_STATUS_RESTART : DB_STATUS_ERROR)),
		),
	);
}

/**
 * Handles the utility PHP set recommends text. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$recs The recs.
 *
 * @return void No value is returned.
 */
function utility_php_set_recommends_text(&$recs) {
	if (is_array($recs) && cacti_sizeof($recs)) {
		foreach ($recs as $name => $recommends) {
			if (cacti_sizeof($recommends)) {
				foreach ($recommends as $index => $recommend) {
					if ($recommend['name'] == 'version') {
						$recs[$name][$index]['description'] = __('PHP %s is the minimum version', $recommend['value']);
					} elseif ($recommend['name'] == 'memory_limit') {
						$recs[$name][$index]['description'] = __('A minimum of %s memory limit', $recommend['value']);
					} elseif ($recommend['name'] == 'max_execution_time') {
						$recs[$name][$index]['description'] = __('A minimum of %s m execution time', $recommend['value']);
					} elseif ($recommend['name'] == 'date.timezone') {
						$recs[$name][$index]['description'] = __('A valid timezone that matches MySQL and the system');
					}
				}
			}
		}
	}
}

/**
 * Handles the utility PHP optionals. Used as part of Cacti's lib functionality.
 *
 * @return array An array of results.
 */
function utility_php_optionals() {
	global $config;

	$php_binary = read_config_option('path_php_binary', true);

	/* SECURITY: Validate the binary path prevents RCE if the database is compromised */
	if (empty($php_binary) || !is_executable($php_binary) || !preg_match('/^php[0-9.]*(?:-cgi|-fpm)?(?:\.exe)?$/i', basename($php_binary))) {
		cacti_log('ERROR: Invalid or non-executable PHP binary path configured: ' . $php_binary, false, 'SYSTEM');

		return array();
	}

	$php      = cacti_escapeshellcmd($php_binary);
	$php_file = cacti_escapeshellarg($config['base_path'] . '/install/cli_check.php') . ' optionals';
	$json     = shell_exec($php . ' -q ' . $php_file);
	$opt = @json_decode($json, true);

	utility_php_verify_optionals($opt, 'web');
	utility_php_set_installed($opt);

	return $opt;
}

/**
 * Handles the utility PHP verify optionals. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$optionals The optionals.
 * @param string $source The source.
 *
 * @return void No value is returned.
 */
function utility_php_verify_optionals(&$optionals, $source) {
	if (empty($optionals)) {
		$optionals = array(
			'snmp'          => array('web' => false, 'cli' => false),
			'gettext'       => array('web' => false, 'cli' => false),
			'TrueType Box'  => array('web' => false, 'cli' => false),
			'TrueType Text' => array('web' => false, 'cli' => false),
		);
	}

	foreach ($optionals as $name => $optional) {
		if (extension_loaded($name)){
			$optionals[$name][$source] = true;
		}
	}

	$optionals['TrueType Box'][$source] = function_exists('imagettfbbox');
	$optionals['TrueType Text'][$source] = function_exists('imagettftext');
}

/**
 * Handles the utility PHP set installed. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$extensions The extensions.
 *
 * @return void No value is returned.
 */
function utility_php_set_installed(&$extensions) {
	foreach ($extensions as $name=>$extension) {
		$extensions[$name]['installed'] = $extension['web'] && $extension['cli'];
	}
}
