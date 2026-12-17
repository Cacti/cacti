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
 * Builds a URL for the children graphs of an aggregate graph. This function constructs a URL that
 * links to the children graphs of a specified aggregate graph. It first prunes the graphs
 * associated with the given local graph ID, then fetches the aggregate graph data and its
 * associated child graph IDs. If child graph IDs are found, it constructs a URL with the
 * appropriate query parameters and returns it as a hyperlink. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $local_graph_id The ID of the local graph.
 * @param int $graph_start Optional. The start time for the graph. Default is -1.
 * @param int $graph_end Optional. The end time for the graph. Default is -1.
 * @param int $rra_id Optional. The RRA ID for the graph. Default is -1.
 *
 * @return string The constructed URL as a hyperlink.
 */
function aggregate_build_children_url($local_graph_id, $graph_start = -1, $graph_end = -1, $rra_id = -1) {
	global $config;

	aggregate_prune_graphs($local_graph_id);

	$aggregate_data = db_fetch_row_prepared('SELECT *
		FROM aggregate_graphs
		WHERE local_graph_id = ?',
		array($local_graph_id));

	if (cacti_sizeof($aggregate_data)) {
		$local_graph_ids = array_rekey(
			db_fetch_assoc_prepared('SELECT local_graph_id
				FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
				array($aggregate_data['id'])
			), 'local_graph_id', 'local_graph_id'
		);

		if (cacti_sizeof($local_graph_ids)) {
			$graph_select = 'graph_add=';

			foreach($local_graph_ids as $graph) {
				$graph_select .= $graph . '%2C';
			}

			return "<a class='hyperLink aggregates' href='" . html_escape($config['url_path'] . 'graph_view.php?reset=1&page=1&graph_template_id=-1&host_id=-1&filter=&style=selective&action=preview' . ($graph_start >= 0 ? '&graph_start=' . $graph_start:'') . ($graph_end >= 0 ? '&graph_end=' . $graph_end:'') . ($rra_id >= 0 ? '&rra_id=' . $rra_id:'') . '&' . $graph_select) . "'><img src='" . $config['url_path'] . "images/view_aggregate_children.png' alt='' title='" . __esc('Display Graphs from this Aggregate') . "'></a><br/>" . PHP_EOL;
		}
	}
}

/**
 * Converts a list of graphs to use an aggregate template. This function takes an array of graph
 * IDs and applies an aggregate template to each graph. It saves the new aggregate graph
 * configuration to the database and updates the aggregate graph items. Used as part of Cacti's
 * lib functionality.
 *
 * @param array $graphs An array of graph IDs to be converted. If any id is not a positive
 *   integer, no graph is converted and false is returned. An empty array converts nothing and
 *   returns true.
 *
 * @return bool True on success, false on failure.
 */
function api_aggregate_convert_template($graphs) {
	/* the conversion is all or nothing, so an id that is not a positive integer fails it */
	$graph_ids = array();

	foreach ((array) $graphs as $graph) {
		$graph_id = filter_var($graph, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));

		if ($graph_id === false) {
			raise_message(2);

			return false;
		}

		$graph_ids[] = $graph_id;
	}

	$graphs = $graph_ids;

	$success = aggregate_transaction(function () use ($graphs) {
		$aggregate_template_id = get_nfilter_request_var('aggregate_template_id');
		$aggregate_template    = db_fetch_row_prepared('SELECT *
			FROM aggregate_graph_templates
			WHERE id = ?',
			array($aggregate_template_id));

		if (!cacti_sizeof($aggregate_template)) {
			return false;
		}
		sort($graphs, SORT_NUMERIC);
		foreach($graphs as $graph) {
			if (!db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ? FOR UPDATE', array($graph))) {
				return false;
			}
			$save                          = array();
			$save['id'] = db_fetch_cell_prepared('SELECT id FROM aggregate_graphs WHERE local_graph_id = ?', array($graph)) ?: 0;
			$save['local_graph_id']        = $graph;
			$save['aggregate_template_id'] = $aggregate_template_id;
			$save['template_propogation']  = 'on';
			$save['title_format']          = db_fetch_cell_prepared('SELECT title_cache FROM graph_templates_graph WHERE local_graph_id = ?', array($graph));
			$save['graph_template_id']     = $aggregate_template['graph_template_id'];
			$save['gprint_prefix']         = $aggregate_template['gprint_prefix'];
			$save['gprint_format']         = $aggregate_template['gprint_format'];
			$save['graph_type']            = $aggregate_template['graph_type'];
			$save['total']                 = $aggregate_template['total'];
			$save['total_type']            = $aggregate_template['total_type'];
			$save['total_prefix']          = $aggregate_template['total_prefix'];
			$save['order_type']            = $aggregate_template['order_type'];
			$save['user_id']               = $_SESSION['sess_user_id'];

			$id = aggregate_sql_save($save, 'aggregate_graphs');
			if (!$id) {
				return false;
			}

			$task_items = array_rekey(
				db_fetch_assoc_prepared('SELECT DISTINCT task_item_id
					FROM graph_templates_item
					WHERE local_graph_id = ?
					ORDER BY sequence',
					array($graph)
				), 'task_item_id', 'task_item_id'
			);

			if (!cacti_sizeof($task_items)) {
				return false;
			}
			$task_items = implode(',', $task_items);
			$member_graphs = array_rekey(db_fetch_assoc_prepared("SELECT DISTINCT local_graph_id
				FROM graph_templates_item
				WHERE task_item_id IN ($task_items)
				AND graph_template_id>0 AND local_graph_id>0 AND local_graph_id != ?",
				array($graph)), 'local_graph_id', 'local_graph_id');

			$sequence = 1;

			foreach($member_graphs as $mg) {
				if (!db_execute_prepared('REPLACE INTO aggregate_graphs_items
					(aggregate_graph_id, local_graph_id, sequence)
					VALUES (?, ?, ?)',
					array($id, $mg, $sequence))) {
					return false;
				}
				$sequence++;
			}

			if (!push_out_aggregates($aggregate_template_id, $graph, false)) {
				return false;
			}

		}
		return true;
	});
	if ($success) {
		set_config_option('time_last_change_aggregate_graph', time());
	} else {
		raise_message(2);
	}

	return $success;
}

/**
 * Associates a list of graphs with a local graph in the aggregate graphs. This function retrieves
 * the aggregate template and aggregate ID for the given local graph ID. If an aggregate ID is
 * found, it determines the maximum sequence number for the aggregate graph items. It then
 * iterates over the provided graphs and inserts or replaces each graph into the aggregate graph
 * items with the appropriate sequence number. Finally, it pushes out the aggregates using the
 * aggregate template and local graph ID. Used as part of Cacti's lib functionality.
 *
 * @param int $local_graph_id The ID of the local graph to associate with.
 * @param array $graphs An array of graph IDs to associate with the local graph.
 *
 * @return bool True on success, false on failure.
 */
function api_aggregate_associate($local_graph_id, $graphs) {
	$success = aggregate_transaction(function () use ($local_graph_id, $graphs) {
		if (!db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ? FOR UPDATE', array($local_graph_id))) {
			return false;
		}

		$aggregate_template = db_fetch_cell_prepared('SELECT aggregate_template_id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
			array($local_graph_id));

		$aggregate_id = db_fetch_cell_prepared('SELECT id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
			array($local_graph_id));

		if (!empty($aggregate_id)) {
			$max_sequence = db_fetch_cell_prepared('SELECT MAX(sequence)
				FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
				array($aggregate_id));

			$max_sequence = (int) $max_sequence + 1;

			foreach($graphs as $graph) {
				if (!db_execute_prepared('INSERT INTO aggregate_graphs_items
					(aggregate_graph_id, local_graph_id, sequence)
					VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE local_graph_id = VALUES(local_graph_id)',
					array($aggregate_id, $graph, $max_sequence))) {
					return false;
				}

				$max_sequence++;
			}

			if (!push_out_aggregates($aggregate_template, $local_graph_id, false)) {
				return false;
			}

			return true;
		}

		return false;
	});
	if ($success) {
		set_config_option('time_last_change_aggregate_graph', time());
	} else {
		raise_message(2);
	}

	return $success;
}

/**
 * Disassociates a list of graphs from an aggregate graph. This function removes the association
 * between a specified local graph and a list of graphs from the aggregate graph. It first
 * retrieves the aggregate template ID and aggregate ID for the given local graph ID. If an
 * aggregate ID is found, it iterates through the list of graphs and deletes each association from
 * the `aggregate_graphs_items` table. Finally, it calls the `push_out_aggregates` function to
 * update the aggregate template. Used as part of Cacti's lib functionality.
 *
 * @param int $local_graph_id The ID of the local graph to disassociate.
 * @param array $graphs An array of graph IDs to be disassociated from the aggregate graph.
 *
 * @return bool True on success, false on failure.
 */
function api_aggregate_disassociate($local_graph_id, $graphs) {
	global $config;

	/* scripts and most pages that remove graphs load only this file */
	include_once($config['library_path'] . '/api_aggregate.php');

	$success = aggregate_transaction(function () use ($local_graph_id, $graphs) {
		if (!db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ? FOR UPDATE', array($local_graph_id))) {
			return false;
		}

		$aggregate_template = db_fetch_cell_prepared('SELECT aggregate_template_id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
			array($local_graph_id));

		$aggregate_id = db_fetch_cell_prepared('SELECT id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
			array($local_graph_id));

		if (!empty($aggregate_id)) {
			foreach($graphs as $graph) {
				if (!db_execute_prepared('DELETE FROM aggregate_graphs_items
					WHERE aggregate_graph_id = ?
					AND local_graph_id = ?',
					array($aggregate_id, $graph))) {
					return false;
				}
			}

			if (!push_out_aggregates($aggregate_template, $local_graph_id, false)) {
				return false;
			}

			return true;
		}

		return false;
	});
	if ($success) {
		set_config_option('time_last_change_aggregate_graph', time());
	} else {
		raise_message(2);
	}

	return $success;
}

/**
 * Creates an aggregate graph from a list of graphs. Used as part of Cacti's lib functionality.
 *
 * @param string $aggregate_name The name of the aggregate graph to be created.
 * @param array $graphs An array of graph IDs to be included in the aggregate graph.
 * @param int $agg_template_id Optional. The ID of the aggregate template to use. Default is 0.
 *
 * @return bool True on success, false on failure.
 */
function api_aggregate_create($aggregate_name, $graphs, $agg_template_id = 0) {
	if (!cacti_sizeof($graphs)) {
		return false;
	}

	$success = aggregate_transaction(function () use ($aggregate_name, $graphs, $agg_template_id) {
		/* get the first aggregate graph */
		if ($agg_template_id == 0) {
			$agg_template = db_fetch_row_prepared('SELECT *
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
				array($graphs[0]));

			/* get graph items */
			$graph_items = db_fetch_assoc('SELECT DISTINCT local_graph_id
				FROM aggregate_graphs_items
				WHERE aggregate_graph_id IN(
					SELECT id
					FROM aggregate_graphs
					WHERE ' . array_to_sql_or($graphs, 'local_graph_id') . ')');
		} else {
			$agg_template = db_fetch_row_prepared('SELECT *
				FROM aggregate_graph_templates
				WHERE id = ?',
				array($agg_template_id));

			if (!cacti_sizeof($agg_template)) {
				return false;
			}

			/* unset when dealing with a template */
			unset($agg_template['name']);

			$agg_template['aggregate_template_id'] = $agg_template_id;
			$agg_template['template_propogation']  = 'on';

			/* get graph items */
			foreach($graphs as $graph) {
				$graph_items[]['local_graph_id'] = $graph;
			}
		}

		if (cacti_sizeof($agg_template)) {
			/* create new graph in cacti tables */
			$graph_template_id = $agg_template['graph_template_id'];

			$local_graph_id = aggregate_graph_save(0, $graph_template_id, $aggregate_name, $agg_template_id);
			if (!$local_graph_id) {
				return false;
			}

			/* create new graph in aggregate table */
			$save = array();
			$save = $agg_template;
			$save['id'] = 0;
			$save['local_graph_id'] = $local_graph_id;
			$save['title_format']   = $aggregate_name;

			$agg_id = aggregate_sql_save($save, 'aggregate_graphs');
			if (!$agg_id) {
				return false;
			}

			if (cacti_sizeof($graph_items)) {
				$aggs = 1;
				$sql  = '';
				foreach($graph_items as $i) {
					$sql .= ($aggs > 1 ? ',':'') . "($agg_id, " . $i['local_graph_id'] . ", $aggs)";
					$aggs++;
				}

				if (!db_execute("INSERT INTO aggregate_graphs_items
					(aggregate_graph_id, local_graph_id, sequence) VALUES $sql")) {
					return false;
				}
			}

			return push_out_aggregates($agg_template['aggregate_template_id'], $local_graph_id, false);
		}
		return false;
	});
	if (!$success) {
		raise_message(2);
	}

	return $success;
}

/**
 * PHP error handler. Used as part of Cacti's lib functionality.
 *
 * @param int $errno Error id.
 * @param string $errmsg Error message.
 * @param string $filename File name.
 * @param int $linenum Line of error.
 * @param array $vars Additional variables.
 *
 * @return bool Bool.
 */
function aggregate_error_handler($errno, $errmsg, $filename, $linenum, $vars = []) {
	$errno = $errno & error_reporting();

	# return if error handling disabled by @
	if($errno == 0) return;

	# define constants not available with PHP 4
	if(!defined('E_STRICT'))            define('E_STRICT', 2048);
	if(!defined('E_RECOVERABLE_ERROR')) define('E_RECOVERABLE_ERROR', 4096);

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
			E_USER_NOTICE       => 'User Notice',
			E_RECOVERABLE_ERROR => 'Catchable Fatal Error'
		);

		/* E_STRICT was deprecated in PHP 8.4 and is never emitted on 8.4+ */
		if (version_compare(PHP_VERSION, '8.4', '<')) {
			$errortype[E_STRICT] = 'Runtime Notice';
		}

		/* create an error string for the log */
		$err = "ERRNO:'"  . $errno   . "' TYPE:'"    . $errortype[$errno] .
			"' MESSAGE:'" . $errmsg  . "' IN FILE:'" . $filename .
			"' LINE NO:'" . $linenum . "'";

		/* let's ignore some lesser issues */
		if (substr_count($errmsg, 'date_default_timezone')) return;
		if (substr_count($errmsg, 'Only variables')) return;

		/* log the error to the Cacti log */
		cacti_log('PROGERR: ' . $err, false, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);
		print('PROGERR: ' . $err . '<br><pre>');

		# backtrace, if available
		cacti_debug_backtrace('AGGREGATE', true);

		if (isset($GLOBALS['error_fatal'])) {
			if($GLOBALS['error_fatal'] & $errno) die("Fatal error $errno" . PHP_EOL);
		}
	}

	return;
}

/**
 * Returns the sequence of an existing row, or the next free sequence within a group of rows.
 * Used as part of Cacti's lib functionality.
 *
 * $field, $table_name and $key_field are written into the statement as names, because a
 * name cannot be bound. Each must be a plain identifier (letters, digits and underscores);
 * otherwise the call is logged and 1 is returned without a query.
 *
 * @param int $id The id of an existing row in $key_field, or 0 to compute the next free
 *   sequence in the group.
 * @param string $field The column that holds the sequence.
 * @param string $table_name The table that holds the rows.
 * @param string $group_query The WHERE condition that selects the group, such as
 *   'color_template_id = ?'. Pass values as ? placeholders in $group_params, never in the
 *   string itself.
 * @param string $key_field The column that $id is matched against.
 * @param array $group_params The values bound to the placeholders of $group_query, in order.
 *
 * @return int The sequence of row $id (1 when that row does not exist), or one more than the
 *   largest sequence in the group (1 for an empty group).
 */
function get_next_sequence($id, $field, $table_name, $group_query, $key_field='id', $group_params = array()) {
	cacti_log(__FUNCTION__ . '  called. Id: ' . $id . ' field: ' . $field . ' table: ' . $table_name, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	/* names cannot be bound, so only plain identifiers are used */
	foreach (array($field, $table_name, $key_field) as $identifier) {
		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', (string) $identifier)) {
			/* only printable characters of the refused name reach the log */
			cacti_log(__FUNCTION__ . ' refused a name that is not a plain identifier: ' . substr(preg_replace('/[^\x20-\x7e]/', '?', (string) $identifier), 0, 64), false, 'AGGREGATE');

			return 1;
		}
	}

	if (empty($id)) {
		$data = db_fetch_row_prepared("SELECT max($field)+1 AS seq FROM $table_name WHERE $group_query", $group_params);

		if ($data['seq'] == '') {
			return 1;
		} else {
			return $data['seq'];
		}
	} else {
		$data = db_fetch_row_prepared("SELECT $field FROM $table_name WHERE $key_field = ?", [$id]);
		return $data[$field] ?? 1;
	}
}

/**
 * Find out, if this is a pure STACKed graph. Used as part of Cacti's lib functionality.
 *
 * @param int $_local_graph_id Graph to be examined.
 *
 * @return bool True, if pure STACKed graph.
 */
function aggregate_is_pure_stacked_graph($_local_graph_id) {
	cacti_log(__FUNCTION__ . ' local_graph: ' . $_local_graph_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	$_pure_stacked_graph = false;

	if (!empty($_local_graph_id)) {
		# fetch all AREA graph items
		$_count = db_fetch_cell_prepared('SELECT COUNT(id)
			FROM graph_templates_item
			WHERE graph_templates_item.local_graph_id = ?
			AND graph_templates_item.graph_type_id IN (?, ?, ?, ?)',
			array($_local_graph_id, GRAPH_ITEM_TYPE_AREA, GRAPH_ITEM_TYPE_LINE1, GRAPH_ITEM_TYPE_LINE2, GRAPH_ITEM_TYPE_LINE3));

		cacti_log(__FUNCTION__ . ' #AREA/LINEx items: ' . $_count, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

		/* if there's at least one AREA item, this is NOT a pure LINEx graph
		 * if there's NO AREA item, this IS a pure LINEx graph
		 * in case we find STACKs, there must be at least one AREA as well, or the graph itself is malformed
		 * this would fail on a PURE GPRINT/HRULE/VRULE graph as well, but that is malformed, too
		 */
		$_pure_stacked_graph = ($_count == 0);
	}

	return $_pure_stacked_graph;
}

/**
 * Find out, if graph has a STACK. Used as part of Cacti's lib functionality.
 *
 * @param int $_local_graph_id Graph to be examined.
 *
 * @return bool True, if pure STACKed graph.
 */
function aggregate_is_stacked_graph($_local_graph_id) {
	cacti_log(__FUNCTION__ . ' local_graph: ' . $_local_graph_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	$_stacked_graph = false;

	if (!empty($_local_graph_id)) {
		# fetch all AREA graph items
		$_count = db_fetch_cell_prepared('SELECT COUNT(id)
			FROM graph_templates_item
			WHERE graph_templates_item.local_graph_id = ?
			AND graph_templates_item.graph_type_id = ?',
			array($_local_graph_id, GRAPH_ITEM_TYPE_STACK));

		cacti_log(__FUNCTION__ . ' #AREA/LINEx items: ' . $_count, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

		/* if there's at least one AREA item, this is NOT a pure LINEx graph
		 * if there's NO AREA item, this IS a pure LINEx graph
		 * in case we find STACKs, there must be at least one AREA as well, or the graph itself is malformed
		 * this would fail on a PURE GPRINT/HRULE/VRULE graph as well, but that is malformed, too
		 */
		$_stacked_graph = ($_count > 0);
	}

	return $_stacked_graph;
}

/**
 * Converts the graph type of a specific graph item from an old type to a new type. Used as part
 * of Cacti's lib functionality.
 *
 * @param int $_graph_id The ID of the graph whose item type is to be converted.
 * @param int $_old_type The current type of the graph item.
 * @param int $_new_type The new type to which the graph item should be converted.
 *
 * @return bool True on success, false on failure.
 */
function aggregate_conditional_convert_graph_type($_graph_id, $_old_type, $_new_type) {
	cacti_log(__FUNCTION__ . '  called: graph: ' . $_graph_id . ' old item type: ' . $_old_type . ' new item type: ' . $_new_type, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	if (!empty($_graph_id) && !empty($_old_type)) {
		/* fetch the first item of requested graph_type */
		$_graph_item_id = db_fetch_cell_prepared('SELECT id
			FROM graph_templates_item AS gti
			WHERE gti.local_graph_id = ?
			AND gti.graph_type_id = ?
			ORDER BY sequence
			LIMIT 1',
			array($_graph_id, $_old_type));

		/* and update it to the new graph_type */
		if (!db_execute_prepared('UPDATE graph_templates_item
			SET graph_templates_item.graph_type_id = ?
			WHERE graph_templates_item.id = ?',
			array($_new_type, $_graph_item_id))) {
			return false;
		}
	}
	return true;
}

/**
 * Changes the graph type of an aggregate graph item based on the provided old and new graph
 * types. Used as part of Cacti's lib functionality.
 *
 * @param int $graph_index The index of the graph item within the aggregate.
 * @param int $old_graph_type The current graph type of the item.
 * @param int $new_graph_type The desired new graph type for the item.
 *
 * @return int The resulting graph type after applying the change.
 */
function aggregate_change_graph_type($graph_index, $old_graph_type, $new_graph_type) {
	cacti_log(__FUNCTION__ . ' called. Index ' . $graph_index . ' old type ' . $old_graph_type . ' Graph Type: ' . $new_graph_type, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	/* LEGEND entries and xRULEs stay unchanged
	 * xRULEs honestly do not make much sense on an aggregated graph, though */
	switch ($old_graph_type) {
		case GRAPH_ITEM_TYPE_GPRINT:
		case GRAPH_ITEM_TYPE_GPRINT_LAST:
		case GRAPH_ITEM_TYPE_GPRINT_MIN:
		case GRAPH_ITEM_TYPE_GPRINT_MAX:
		case GRAPH_ITEM_TYPE_GPRINT_AVERAGE:
		case GRAPH_ITEM_TYPE_TEXTALIGN:
		case GRAPH_ITEM_TYPE_TIC:
		case GRAPH_ITEM_TYPE_COMMENT:
		case GRAPH_ITEM_TYPE_HRULE:
		case GRAPH_ITEM_TYPE_VRULE:
			return $old_graph_type;
			break;
	}

	/* this item is eligible to a type change */
	switch ($new_graph_type) {
		case AGGREGATE_GRAPH_TYPE_KEEP:
			/* keep entry as defined by the Graph */
			return $old_graph_type;
			break;
		case GRAPH_ITEM_TYPE_STACK:
			/* create an AREA/STACK graph
			 * pay attention to AREA handling!
			 * any AREA/STACKed graph needs a base AREA entry
			 * but e.g. a graph that prints on both negative and positive y-axis may hold two AREAs
			 * so it's a good idea to keep all AREA entries of the first aggregated elementary graph (index 0)*/
			if ($graph_index == 0 &&
				($old_graph_type == GRAPH_ITEM_TYPE_STACK ||
				$old_graph_type == GRAPH_ITEM_TYPE_LINESTACK ||
				$old_graph_type == GRAPH_ITEM_TYPE_LINE1 ||
				$old_graph_type == GRAPH_ITEM_TYPE_LINE2 ||
				$old_graph_type == GRAPH_ITEM_TYPE_LINE3)) {
				/* if the graph type is a stack and the item is 1, it must be converted to area */
				return GRAPH_ITEM_TYPE_AREA;
			} elseif ($graph_index > 0 && $old_graph_type == GRAPH_ITEM_TYPE_AREA) {
				/* if the graph type is a stack and the item is 1, it must be converted to area */
				return GRAPH_ITEM_TYPE_STACK;
			} elseif ($graph_index == 0 && $old_graph_type == GRAPH_ITEM_TYPE_AREA) {
				/* don't change (multi-)AREAs on the first graph */
				return $old_graph_type;
			} else {
				/* this is either
				 * - not the first graph, any item type:	convert to STACK
				 * - the first graph and a LINEx item: 		convert to STACK
				 */
				return GRAPH_ITEM_TYPE_STACK;
			}

			/* for a pure LINEx graph,
			 * this will result in a pure STACKed graph, without any AREA
			 * we will take care of this at the very end, after adding the last graph to the aggregate, during post-processing
			 */
			break;
		case AGGREGATE_GRAPH_TYPE_KEEP_STACKED:
			/* Like GRAPH_ITEM_TYPE_STACK but don't convert first item to AREA */
			if ($graph_index == 0) {
				if ($old_graph_type == GRAPH_ITEM_TYPE_STACK) {
					return GRAPH_ITEM_TYPE_AREA;
				}
				return $old_graph_type;
			} else {
				return GRAPH_ITEM_TYPE_STACK;
			}
			break;
		case AGGREGATE_GRAPH_TYPE_LINE1_STACK:
			if ($graph_index == 0) {
				return GRAPH_ITEM_TYPE_LINE1;
			} else {
				return GRAPH_ITEM_TYPE_LINESTACK;
			}
			break;
		case AGGREGATE_GRAPH_TYPE_LINE2_STACK:
			if ($graph_index == 0) {
				return GRAPH_ITEM_TYPE_LINE2;
			} else {
				return GRAPH_ITEM_TYPE_LINESTACK;
			}
			break;
		case AGGREGATE_GRAPH_TYPE_LINE3_STACK:
			if ($graph_index == 0) {
				return GRAPH_ITEM_TYPE_LINE3;
			} else {
				return GRAPH_ITEM_TYPE_LINESTACK;
			}
			break;
		case GRAPH_ITEM_TYPE_LINE1:
		case GRAPH_ITEM_TYPE_LINE2:
		case GRAPH_ITEM_TYPE_LINE3:
		case GRAPH_ITEM_TYPE_LINESTACK:
			return $new_graph_type;
			break;
	}
}

/**
 * Duplicate color template. Used as part of Cacti's lib functionality.
 *
 * @param int $_color_template_id Id of the base color template.
 * @param string $color_template_title Title of the duplicated color template.
 *
 * @return void No value is returned.
 */
function duplicate_color_template($_color_template_id, $color_template_title) {
	cacti_log(__FUNCTION__ . ' called. Color Template Id: ' . $_color_template_id . ' Title: ' . $color_template_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	/* fetch data from table color_templates */
	$color_template = db_fetch_row_prepared('SELECT *
		FROM color_templates
		WHERE color_template_id = ?',
		array($_color_template_id));

	/* deleted since the list was shown */
	if (!cacti_sizeof($color_template)) {
		return;
	}

	/* fetch data from table color_template_items */
	$color_template_items = db_fetch_assoc_prepared('SELECT *
		FROM color_template_items
		WHERE color_template_id = ?',
		array($_color_template_id));

	$save = array();

	/* create new entry: color_templates */
	$save['color_template_id'] = 0;

	/* substitute the title variable */
	$save['name'] = str_replace('<template_title>', $color_template['name'], $color_template_title);

	cacti_log(__FUNCTION__ . ' called. Id:' . $_color_template_id . ' Title: ' . $color_template_title . ' Replaced: ' . $save['name'], true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	$new_color_template_id = sql_save($save, 'color_templates', 'color_template_id');

	/* create new entry(s): color_template_items */
	if (cacti_sizeof($color_template_items)) {
		foreach ($color_template_items as $color_template_item) {
			$save = array();
			$save['color_template_item_id'] = 0;
			$save['color_template_id'] = $new_color_template_id;
			$save['color_id'] = $color_template_item['color_id'];
			$save['sequence'] = $color_template_item['sequence'];

			cacti_log(__FUNCTION__ . ' called. Id:' . $new_color_template_id . ' Color: ' . $save['color_id'] . ' sequence: ' . $save['sequence'], true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

			$new_color_template_item_id = sql_save($save, 'color_template_items', 'color_template_item_id');
		}
	}
}

/**
 * Return the id of a 'Make 0' cdef, create that cdef if necessary. Used as part of Cacti's lib
 * functionality.
 *
 * @return int Id of the 'Make 0' cdef.
 */
function aggregate_cdef_make0() {
	global $config;

	include_once($config['base_path'] . '/lib/cdef.php');

	cacti_log(__FUNCTION__ . ' called', true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	# magic name of new cdef
	$magic   = '_MAKE 0';

	# search the 'magic' cdef
	$cdef_id = db_fetch_cell_prepared('SELECT id
		FROM cdef
		WHERE name = ?',
		array($magic));

	if (isset($cdef_id) && $cdef_id > 0) {
		return $cdef_id;	# hoping, that nobody changed the cdef_items!
	}

	# create a new cdef entry
	$save           = array();
	$save['id']     = 0;
	$save['hash']   = get_hash_cdef(0);
	$save['system'] = 1;
	$save['name']   = $magic;

	# save the cdef itself
	$new_cdef_id = aggregate_sql_save($save, 'cdef');
	if (!$new_cdef_id) {
		return false;
	}

	cacti_log(__FUNCTION__ . ' created new cdef: ' . $new_cdef_id . ' name: ' . $magic, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

	# create a new cdef item entry
	$save             = array();
	$save['id']       = 0;
	$save['hash']     = get_hash_cdef(0, 'cdef_item');
	$save['cdef_id']  = $new_cdef_id;
	$save['sequence'] = 1;
	$save['type']     = 6; # this will be replaced by a define as soon as it exists for a pure text field
	$save['value']    = 'CURRENT_DATA_SOURCE,0,*';

	# save the cdef item, there's only one!
	$cdef_item_id = aggregate_sql_save($save, 'cdef_items');

	cacti_log(__FUNCTION__ . ' created new cdef item: ' . $cdef_item_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

	return $cdef_item_id ? $new_cdef_id : false;
}

/**
 * aggregate_cdef_totalling			- create a totalling CDEF, if need be
 * @param int $_new_graph_id		- id of new graph
 * @param int $_graph_item_sequence	- current graph item sequence
 * @param int $_total_type			- what type of totalling is required?
 */
/**
 * Return a usable aggregate CDEF expression, or null when the item must be skipped. Used as part
 * of Cacti's lib functionality.
 *
 * @param mixed $cdefs The cdefs.
 * @param mixed $cdef_id The CDEF ID.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function aggregate_cdef_for_totalling($cdefs, $cdef_id) {
	if (!isset($cdefs[$cdef_id]) || $cdefs[$cdef_id]['cdef_text'] === null || $cdefs[$cdef_id]['cdef_text'] === '') {
		return null;
	}

	return $cdefs[$cdef_id]['cdef_text'];
}

/**
 * Validate every target before aggregate_cdef_totalling() performs any writes. Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed $graph_template_items The graph template items.
 * @param mixed $cdefs The cdefs.
 *
 * @return array An array of results.
 */
function aggregate_prepare_cdef_totalling($graph_template_items, $cdefs) {
	$items = array();

	foreach ($graph_template_items as $graph_template_item) {
		$cdef_id   = (int) $graph_template_item['cdef_id'];
		$cdef_text = aggregate_cdef_for_totalling($cdefs, $cdef_id);

		if ($cdef_text === null) {
			return array('items' => array(), 'invalid_cdef_id' => $cdef_id);
		}

		$items[] = array(
			'graph_item' => $graph_template_item,
			'cdef_id'    => $cdef_id,
			'cdef_name'  => $cdefs[$cdef_id]['name'],
			'cdef_text'  => $cdef_text,
		);
	}

	return array('items' => $items, 'invalid_cdef_id' => null);
}

/** Resolve the catalogue once per aggregate propagation operation. */
function aggregate_cdef_context() {
	$cdefs = db_fetch_assoc('SELECT id, name FROM cdef ORDER BY id');
	$items = db_fetch_assoc('SELECT id, cdef_id, type, value FROM cdef_items ORDER BY cdef_id, sequence, id');
	if ($cdefs === false || $items === false) {
		return false;
	}

	$definitions = array();
	foreach ($cdefs as $cdef) {
		$definitions[$cdef['id']] = array();
	}
	foreach ($items as $item) {
		if (isset($definitions[$item['cdef_id']])) {
			$definitions[$item['cdef_id']][] = $item;
		}
	}

	$context = array('definitions' => array(), 'expressions' => array());
	foreach ($cdefs as $cdef) {
		$text = get_cdef($cdef['id'], $definitions);
		$context['definitions'][$cdef['id']] = array('id' => $cdef['id'], 'name' => $cdef['name'], 'cdef_text' => $text);
		if ($text !== null && $text !== '' && !isset($context['expressions'][$text])) {
			$context['expressions'][$text] = $cdef['id'];
		}
	}
	$context['definitions'][0] = array('id' => 0, 'name' => 'Items', 'cdef_text' => 'CURRENT_DATA_SOURCE');

	return $context;
}

/**
 * Create a totalling CDEF, if need be. Used as part of Cacti's lib functionality.
 *
 * @param int $_new_graph_id Id of new graph.
 * @param int $_graph_item_sequence Current graph item sequence.
 * @param int $_total_type What type of totalling is required?
 * @param array|null &$context CDEF definitions and expression index shared within this operation.
 *
 * @return bool True on success, false on failure.
 */
function aggregate_cdef_totalling($_new_graph_id, $_graph_item_sequence, $_total_type, &$context = null) {
	global $config;

	include_once($config['base_path'] . '/lib/cdef.php');

	cacti_log(__FUNCTION__ . ' called. Working on Graph: ' . $_new_graph_id . ' sequence: ' .  $_graph_item_sequence  . ' totalling: ' . $_total_type, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	if (!in_array($_total_type, array(AGGREGATE_TOTAL_TYPE_SIMILAR, AGGREGATE_TOTAL_TYPE_ALL))) {
		return false;
	}

	# take graph item data for the totalling items
	if (!empty($_new_graph_id)) {
		/* the totalling cdef must be applied to every item from this sequence on,
		   including the GPRINT legend items, or the legend prints untotalled
		   single data source values (see #7216) */
		$graph_template_items = db_fetch_assoc_prepared('SELECT id, cdef_id
			FROM graph_templates_item
			WHERE local_graph_id = ?
			AND sequence >= ?
			ORDER BY sequence',
			array($_new_graph_id, $_graph_item_sequence));

		if ($graph_template_items === false) {
			cacti_log(__FUNCTION__ . ' could not load graph items.', true, 'AGGREGATE');

			return false;
		}

		cacti_log(__FUNCTION__ . " totalling query: graph=$_new_graph_id seq=$_graph_item_sequence", true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);
	}

	if ($context === null) {
		$context = aggregate_cdef_context();
		if ($context === false) {
			$context = null;
			return false;
		}
	}
	$cdefs = &$context['definitions'];

	/* new CDEF(s) are required! */
	$prepared = aggregate_prepare_cdef_totalling($graph_template_items, $cdefs);

	if ($prepared['invalid_cdef_id'] !== null) {
		cacti_log(__FUNCTION__ . ' could not apply totals due to invalid or empty CDEF id ' . $prepared['invalid_cdef_id'], true, 'AGGREGATE');

		return false;
	}

	$totalling_items = $prepared['items'];
	$num_items       = cacti_sizeof($totalling_items);
	if ($num_items > 0) {
		$i = 0;
		foreach ($totalling_items as $totalling_item) {
			# current cdef
			$graph_template_item = $totalling_item['graph_item'];
			$cdef_id            = $totalling_item['cdef_id'];
			$cdef_name          = $totalling_item['cdef_name'];
			$cdef_text          = $totalling_item['cdef_text'];

			cacti_log(__FUNCTION__ . ' cdef id: ' . $cdef_id . ' name: ' . $cdef_name . ' value: ' . $cdef_text, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

			# new cdef
			$new_cdef_text = 'INVALID';	# in case sth goes wrong
			switch ($_total_type) {
				case AGGREGATE_TOTAL_TYPE_SIMILAR:
					$new_cdef_text = str_replace('CURRENT_DATA_SOURCE', 'SIMILAR_DATA_SOURCES_NODUPS', $cdef_text);
					break;
				case AGGREGATE_TOTAL_TYPE_ALL:
					$new_cdef_text = str_replace('CURRENT_DATA_SOURCE', 'ALL_DATA_SOURCES_NODUPS', $cdef_text);
					break;
			}

			$new_cdef_id = $context['expressions'][$new_cdef_text] ?? 0;

			# in case, we have NO match
			if (empty($new_cdef_id)) {
				# create a new cdef entry
				$save           = array();
				$save['id']     = 0;
				$save['hash']   = get_hash_cdef(0);
				$save['system'] = 1;
				$new_cdef_name  = 'INVALID ' . $cdef_name; # in case anything goes wrong

				switch ($_total_type) {
					case AGGREGATE_TOTAL_TYPE_SIMILAR:
						$new_cdef_name = '_AGGREGATE SIMILAR ' . $cdef_name;
						break;
					case AGGREGATE_TOTAL_TYPE_ALL:
						$new_cdef_name = '_AGGREGATE ALL ' . $cdef_name;
						break;
				}

				$save['name']   = $new_cdef_name;

				# save the cdef itself
				$new_cdef_id = aggregate_sql_save($save, 'cdef');
				if (!$new_cdef_id) {
					return false;
				}

				cacti_log(__FUNCTION__ . ' created new cdef: ' . $new_cdef_id . ' name: ' . $new_cdef_name . ' value: ' . $new_cdef_text, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

				# create a new cdef item entry
				$save             = array();
				$save['id']       = 0;
				$save['hash']     = get_hash_cdef(0, 'cdef_item');
				$save['cdef_id']  = $new_cdef_id;
				$save['sequence'] = 1;
				$save['type']     = 6; # this will be replaced by a define as soon as it exists for a pure text field
				$save['value']    = $new_cdef_text;

				# save the cdef item, there's only one!
				$cdef_item_id = aggregate_sql_save($save, 'cdef_items');
				if (!$cdef_item_id) {
					return false;
				}

				cacti_log(__FUNCTION__ . ' created new cdef item: ' . $cdef_item_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

				# now extend the cdef array to learn the newly entered cdef for the next loop
				$cdefs[$new_cdef_id]['id']        = $new_cdef_id;
				$cdefs[$new_cdef_id]['name']      = $new_cdef_name;
				$cdefs[$new_cdef_id]['cdef_text'] = $new_cdef_text;
				$context['expressions'][$new_cdef_text] = $new_cdef_id;
			}

			# now that we have a new cdef id, update record accordingly
			if (!db_execute_prepared('UPDATE graph_templates_item
				SET cdef_id = ?
				WHERE id = ?',
				array($new_cdef_id, $graph_template_item['id']))) {
				return false;
			}

			cacti_log(__FUNCTION__ . ' updated new cdef id: ' . $new_cdef_id . ' for item: ' . $graph_template_item['id'], true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);
		}
	}

	return true;
}

/**
 * Set a new hr when items are skipped. Used as part of Cacti's lib functionality.
 *
 * @param array $s Array of skipped items.
 * @param array $h Array of items with HR returns array - array with new HR markers.
 *
 * @return array With new HR markers.
 */
function auto_hr($s, $h) {
	cacti_log(__FUNCTION__ . ' called', true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	# start at end of array, both arrays are from 1 .. cacti_count(array)
	$i = cacti_count($h);

	# make sure, that last item always has a HR, even if template does not have any
	$h[$i] = true;

	do {
		# if skipped item has a HR
		if (isset($s[$i]) && ($s[$i] > 0) && $h[$i]) {
			# set previous item (if any) to HR
			if (isset($h[$i-1])) $h[$i-1] = $h[$i];
		}
	} while($i-- > 0);

	return $h;
}

/**
 * Generate a title suggested to the user. Used as part of Cacti's lib functionality.
 *
 * @param int $_local_graph_id The id of the graph stanza returns string - the title.
 *
 * @return string The title.
 */
function auto_title($_local_graph_id) {
	cacti_log(__FUNCTION__ . ' called. Local Graph Id: ' . $_local_graph_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

	# apply given graph title, but drop host and query variables
	$graph_title = 'Aggregate ';
	$graph_title .= db_fetch_cell_prepared('SELECT title
		FROM graph_templates_graph
		WHERE local_graph_id = ?',
		array($_local_graph_id));

	cacti_log('title:' . $graph_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

	# remove all '- |query_*|' occurrences
	$pattern = '/-?\s+\|query_\w+\|/';
	$graph_title = preg_replace($pattern, '', $graph_title);

	cacti_log('title:' . $graph_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

	# remove all '- |host_*|' occurrences
	$pattern = '/-?\s+\|host_\w+\|/';
	$graph_title = preg_replace($pattern, '', $graph_title);

	cacti_log('title:' . $graph_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

	return $graph_title;
}

/**
 * Removes multiple aggregate graphs and their associated items from the database. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $graphs An array of graph IDs to be removed.
 *
 * @return void No value is returned.
 */
function api_aggregate_remove_multi($graphs) {
	global $config;

	include_once($config['base_path'] . '/lib/api_graph.php');

	if (cacti_sizeof($graphs)) {
		foreach($graphs as $graph) {
			$ag = db_fetch_cell_prepared('SELECT id
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
				array($graph));

			db_execute_prepared('DELETE FROM aggregate_graphs
				WHERE local_graph_id = ?',
				array($graph));

			db_execute_prepared('DELETE FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
				array($ag));

			db_execute_prepared('DELETE FROM aggregate_graphs_graph_item
				WHERE aggregate_graph_id = ?',
				array($ag));
		}

		api_graph_remove_multi($graphs);
	}
}

/**
 * Do remove orphaned elements. Used as part of Cacti's lib functionality.
 *
 * @param int $local_graph_id Optional. The ID of a specific local graph to prune. If greater than
 *   0, only the specified local graph and its associated items will be pruned. Defaults to 0, which
 *   means all orphaned graphs will be pruned.
 *
 * @return void No value is returned.
 */
function aggregate_prune_graphs($local_graph_id = 0) {
	$aggregate_graphs = array();
	$local_graph_ids  = array();

	$sql_params       = [];
	$sql_where        = '';
	if ($local_graph_id > 0) {
		$sql_where    = 'AND ag.local_graph_id = ?';
		$sql_params[] = $local_graph_id;
	}

	// Phase 1 Aggregate Graphs
	$pruneme = db_fetch_assoc_prepared("SELECT
		pagi.aggregate_graph_id,
		pagi.local_graph_id
		FROM aggregate_graphs_items AS pagi
		INNER JOIN aggregate_graphs AS ag
		ON pagi.aggregate_graph_id = ag.id
		LEFT JOIN graph_local AS gl
		ON pagi.local_graph_id = gl.id
		WHERE gl.id IS NULL
		$sql_where",
		$sql_params);

	if (cacti_sizeof($pruneme)) {
		foreach ($pruneme as $p) {
			$local_graph_ids[$p['local_graph_id']]      = (int) $p['local_graph_id'];
			$aggregate_graphs[$p['aggregate_graph_id']] = (int) $p['aggregate_graph_id'];
		}
	}

	if (cacti_sizeof($local_graph_ids)) {
		$scope = ($local_graph_id > 0 && cacti_sizeof($aggregate_graphs))
			? 'aggregate_graph_id IN (' . implode(',', $aggregate_graphs) . ') AND '
			: '';

		db_execute('DELETE FROM aggregate_graphs_items
			WHERE ' . $scope . 'local_graph_id IN (' . implode(',', $local_graph_ids) . ')');
	}

	if (cacti_sizeof($aggregate_graphs) || $local_graph_id > 0) {
		if ($local_graph_id > 0) {
			$agg_graph = db_fetch_cell_prepared('SELECT id
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
				array($local_graph_id));

			if (!empty($agg_graph)) {
				$aggregate_graphs[$agg_graph] = $agg_graph;
			}
		}

		// Phase 2 - Graphs based upon aggregates
		foreach($aggregate_graphs as $a) {
			$graph_id = db_fetch_cell_prepared('SELECT local_graph_id
				FROM aggregate_graphs
				WHERE id = ?',
				array($a));

			$bad_graph_items = array_rekey(db_fetch_assoc_prepared('SELECT gti.id
				FROM graph_templates_item AS gti
				LEFT JOIN data_template_rrd AS dtr
				ON gti.task_item_id=dtr.id
				WHERE gti.local_graph_id = ?
				AND dtr.id IS NULL
				AND gti.graph_type_id IN (4,5,6,7,8,9)', array($graph_id)), 'id', 'id');

			if (cacti_sizeof($bad_graph_items)) {
				db_execute('DELETE FROM graph_templates_item
					WHERE id IN (' . implode(',', $bad_graph_items) . ')');
			}
		}
	}
}

/**
 * Converts a list of graphs to a specific graph template. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $graphs An array of graph IDs to be converted.
 *
 * @return void No value is returned.
 */
function api_aggregate_convert_to_graph($graphs) {
	if (cacti_sizeof($graphs)) {
		foreach($graphs as $graph) {
			$ag = db_fetch_cell_prepared('SELECT id
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
				array($graph));

			db_execute_prepared('DELETE FROM aggregate_graphs
				WHERE local_graph_id = ?',
				array($graph));

			db_execute_prepared('DELETE FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
				array($ag));

			db_execute_prepared('DELETE FROM aggregate_graphs_graph_item
				WHERE aggregate_graph_id = ?',
				array($ag));

			$graph_template = db_fetch_cell_prepared('SELECT MAX(gl.graph_template_id)
				FROM graph_local AS gl
				INNER JOIN graph_templates_item AS gti
				ON gl.id = gti.local_graph_id
				INNER JOIN data_template_rrd AS dtr
				ON dtr.id = gti.task_item_id
				WHERE dtr.id IN (
					SELECT DISTINCT dtr.id FROM graph_local AS gl
					INNER JOIN graph_templates_item AS gti
					ON gti.local_graph_id = gl.id
					INNER JOIN data_template_rrd AS dtr
					ON dtr.id = gti.task_item_id
					WHERE gl.id = ?
				)',
				array($graph));

			if ($graph_template > 0) {
				db_execute_prepared('UPDATE graph_local
					SET graph_template_id = ?
					WHERE id = ?',
					array($graph_template, $graph));
			}
		}
	}
}
