<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in Create Aggregate Graph step of graphs.php that builds the
 * graph items and decides whether to keep them, against an SQLite copy of the
 * graph item tables. The build runs the unchanged aggregate_graphs_insert_graph_items()
 * and aggregate_handle_ptile_type() in the order aggregate_create_update_graph()
 * runs them. Prints the calls made, and the items left for the new graph after the
 * transaction was committed or rolled back.
 *
 * argv[1] is a JSON scenario: items (a list of [graph_type_id, text_format] for
 * sequences 1..n), skip and total (lists of sequences) and mode (AGGREGATE_TOTAL_*).
 *
 *   php AggregateCreateSkipAllProbe.php '{"items":[[4,"in"]],"skip":[],"total":[],"mode":1}'
 */

namespace AggregateCreateSkipAllProbe {
	/* the item building of aggregate_create_update_graph(), without the graph and member rows */
	function aggregate_create_update(&$local_graph_id, $member_graphs, $attribs, $manage_transaction = true) {
		$skip    = $attribs['skipped_items'];
		$total   = $attribs['total_items'];
		$context = array();

		$next = \aggregate_graphs_insert_graph_items($local_graph_id, $member_graphs[0], 0, $skip, $total, 1, 0, array(), array(),
			array(), 0, '', 'on', $attribs['total'], '', $member_graphs, $context);

		if ($attribs['total'] != AGGREGATE_TOTAL_NONE) {
			if ($attribs['total'] == AGGREGATE_TOTAL_ALL) {
				\db_execute_prepared("INSERT INTO graph_templates_item (local_graph_id, graph_type_id, consolidation_function_id, text_format, value, hard_return, gprint_id, sequence)
					VALUES (?, 1, 1, '', '', 'on', 2, ?)", array($local_graph_id, $next++));
			}

			foreach (array_keys($GLOBALS['scenario']['items']) as $index) {
				if (!isset($total[$index + 1])) {
					$skip[$index + 1] = $index + 1;
				}
			}

			$next = \aggregate_graphs_insert_graph_items($local_graph_id, $member_graphs[0], 0, $skip, $total, $next, 1, array(), array(),
				array(), GRAPH_ITEM_TYPE_LINE1, '', 'on', AGGREGATE_TOTAL_ALL, AGGREGATE_TOTAL_TYPE_SIMILAR, $member_graphs, $context);

			\aggregate_handle_ptile_type($member_graphs, $skip, $local_graph_id, $attribs['total'], AGGREGATE_TOTAL_TYPE_SIMILAR);
		}

		return $next !== false;
	}

	function db_rollback_transaction() {
		$GLOBALS['calls'][] = 'db_rollback_transaction';

		$GLOBALS['pdo']->rollBack();
	}

	function raise_message($id, ...$args) {
		$GLOBALS['calls'][] = 'raise_message:' . $id;
	}

	function cacti_redirect($url = '', ...$args) {
		$GLOBALS['calls'][] = 'cacti_redirect:' . $url;

		exit;
	}

	function header($value) {
		$GLOBALS['calls'][] = $value;
	}
}

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);

		exit;
	}

	require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
	require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

	$root     = dirname(__DIR__, 3);
	$config   = array('base_path' => $root);
	$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
	$calls    = array();

	require $root . '/include/global_constants.php';
	require $root . '/lib/variables.php';
	require $root . '/lib/aggregate.php';
	require $root . '/lib/api_aggregate.php';

	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$pdo->exec("CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '',
		local_graph_template_item_id INTEGER DEFAULT 0, local_graph_id INTEGER DEFAULT 0, graph_template_id INTEGER DEFAULT 0,
		task_item_id INTEGER DEFAULT 0, color_id INTEGER DEFAULT 0, alpha TEXT DEFAULT 'FF', graph_type_id INTEGER DEFAULT 0,
		cdef_id INTEGER DEFAULT 0, consolidation_function_id INTEGER DEFAULT 1, text_format TEXT DEFAULT '', value TEXT DEFAULT '',
		hard_return TEXT DEFAULT '', gprint_id INTEGER DEFAULT 2, sequence INTEGER DEFAULT 0)");
	$pdo->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT)');
	$pdo->exec('CREATE TABLE aggregate_graphs (id INTEGER PRIMARY KEY, local_graph_id INTEGER, graph_template_id INTEGER)');
	$pdo->exec('CREATE TABLE cdef (id INTEGER PRIMARY KEY, name TEXT)');
	$pdo->exec("INSERT INTO cdef VALUES (77, '_MAKE 0')");
	$pdo->exec("INSERT INTO graph_local VALUES (4, 0, 9, 0, '')");
	$pdo->exec('INSERT INTO aggregate_graphs VALUES (1, 5, 9)');

	/* the graph template items, and the same items on the member graph 4 */
	foreach (array(0, 4) as $local_graph_id) {
		foreach ($scenario['items'] as $index => [$type, $text]) {
			$pdo->prepare('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, task_item_id, color_id, graph_type_id, text_format, value, sequence)
				VALUES (?, 9, ?, ?, ?, ?, ?, ?)')
				->execute(array($local_graph_id, $index + 1, $type == GRAPH_ITEM_TYPE_TEXTALIGN ? 0 : 3, $type, $text, $type == GRAPH_ITEM_TYPE_HRULE ? $text : '', $index + 1));
		}
	}

	/* the MySQL dialect of the statements involved, in SQLite */
	function probe_query($sql, $params) {
		$sql = str_replace(array('""', '||', ' FOR UPDATE'), array("''", 'OR', ''), $sql);

		$statement = $GLOBALS['pdo']->prepare($sql);
		$statement->execute(array_values($params));

		return $statement;
	}

	function db_fetch_cell_prepared($sql, $params = array()) {
		return probe_query($sql, $params)->fetchColumn();
	}

	function db_fetch_row_prepared($sql, $params = array()) {
		return probe_query($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: array();
	}

	function db_fetch_assoc_prepared($sql, $params = array()) {
		return probe_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
	}

	function db_execute_prepared($sql, $params = array()) {
		probe_query($sql, $params);

		return true;
	}

	function sql_save($save, $table) {
		unset($save['id']);

		probe_query('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($save)) . ') VALUES (' . implode(', ', array_fill(0, count($save), '?')) . ')', $save);

		return (int) $GLOBALS['pdo']->lastInsertId();
	}

	function cacti_log(...$args) {
	}

	function cacti_sizeof($value) {
		return is_array($value) ? count($value) : 0;
	}

	function cacti_count($value) {
		return cacti_sizeof($value);
	}

	function read_config_option($name) {
		return '';
	}

	$struct_graph_item = array();
	$graph_item_types  = array();

	register_shutdown_function(static function () : void {
		print json_encode(array(
			'calls' => $GLOBALS['calls'],
			'items' => $GLOBALS['pdo']->query('SELECT graph_type_id, text_format FROM graph_templates_item WHERE local_graph_id = 5 ORDER BY sequence')->fetchAll(PDO::FETCH_NUM),
		));
	});

	$pdo->beginTransaction();

	$attribs = array(
		'total'         => $scenario['mode'],
		'skipped_items' => array_combine($scenario['skip'], $scenario['skip']),
		'total_items'   => array_combine($scenario['total'], $scenario['total']),
	);

	cacti_fixture_source_block($root . '/graphs.php', 'AggregateCreateSkipAllProbe',
		"/^(\t\t\t\t\/\* create actual graph items \*\/\n.*?)^\t\t\t\tif \(!db_commit_transaction\(\)\) \{/ms",
		array('local_graph_id' => 5, 'original_local_graph_id' => 0, 'member_graphs' => array(4), 'attribs' => $attribs));

	$pdo->commit();
	$calls[] = 'db_commit_transaction';
}
