<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the graph item part of the Create Aggregate Graph action in graphs.php,
 * with the posted Skip and Total boxes given as JSON in argv[1], the template
 * item ids in argv[2], the totalling mode in argv[3] and, in argv[4], the type and
 * text of an item that is not a LINE1, and prints the messages it raised and the
 * items it read.
 */

namespace AggregateCreateSkipAllProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

const AGGREGATE_TOTAL_NONE = 1;
const AGGREGATE_TOTAL_ONLY = 3;
const GRAPH_ITEM_TYPE_COMMENT = 1;
const GRAPH_ITEM_TYPE_HRULE   = 2;
const GRAPH_ITEM_TYPE_LINE1   = 4;

$root = dirname(__DIR__, 3);

$GLOBALS['template_items'] = json_decode($argv[2] ?? '[]', true);
$GLOBALS['item_types']     = json_decode($argv[4] ?? '{}', true);
$GLOBALS['messages']       = array();

function db_fetch_assoc_prepared($sql, $params = array()) {
	$rows = array();

	foreach ($GLOBALS['template_items'] as $i => $id) {
		[$type, $text] = $GLOBALS['item_types'][$id] ?? array(GRAPH_ITEM_TYPE_LINE1, '');

		$rows[] = array('id' => $id, 'sequence' => $i + 1, 'graph_type_id' => $type, 'text_format' => $text);
	}

	return $rows;
}

function array_rekey($array, $key, $key_value) {
	$out = array();

	foreach ($array as $row) {
		$out[$row[$key]] = array_intersect_key($row, array_flip($key_value));
	}

	return $out;
}

function raise_message($id, ...$args) {
	$GLOBALS['messages'][] = $id;
}

/* the real one exits; the probe goes on to report what was read */
function cacti_redirect($url = '', ...$args) {
	$GLOBALS['messages'][] = 'redirect:' . $url;
}

function input_validate_input_number($value) {
}

function cacti_log($message, ...$args) {
}

\cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_validate_graph_items', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_graph_item_is_copied', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/api_aggregate.php', 'aggregate_graph_items_draw_any', __NAMESPACE__);

$_POST = json_decode($argv[1] ?? '{}', true);

$vars = \cacti_fixture_source_block($root . '/graphs.php', __NAMESPACE__,
	'/^\t\t\t\t\t(\/\* get existing item ids[^*]* from graph template \*\/.*?cacti_redirect\(\'graphs\.php\'\);\n\t\t\t\t\t\})/ms',
	array('ag_data' => array('graph_template_id' => 7, 'total' => $argv[3] ?? '1')));

print json_encode(array('messages' => $GLOBALS['messages'], 'items' => $vars['graph_templates_items']));
