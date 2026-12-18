<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/*
 * Create Aggregate Graph keeps a new aggregate only when the graph items the builder saved for
 * it draw something; otherwise it rolls the whole creation back. The probe builds the items
 * with the unchanged builder functions, from a template of a line (1), a TEXTALIGN (2), an
 * HRULE (3) and a 95th percentile COMMENT (4).
 */
function aggregate_create_build(array $skip, array $total, int $mode): array {
	$items = array(
		array(GRAPH_ITEM_TYPE_LINE1, 'Inbound'),
		array(GRAPH_ITEM_TYPE_TEXTALIGN, ''),
		array(GRAPH_ITEM_TYPE_HRULE, '|95:bits:0:max:2|'),
		array(GRAPH_ITEM_TYPE_COMMENT, '95th Percentile |95:bits:0:max:2|'),
	);

	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AggregateCreateSkipAllProbe.php',
		array(json_encode(array('items' => $items, 'skip' => $skip, 'total' => $total, 'mode' => $mode))));
}

test('an aggregate whose saved items draw nothing is rolled back with a message', function (array $skip, array $total, int $mode): void {
	$result = aggregate_create_build($skip, $total, $mode);

	expect($result['calls'])->toBe(array('db_rollback_transaction', 'raise_message:5', 'cacti_redirect:graphs.php'))
		->and($result['items'])->toBe(array());
})->with(array(
	'every item skipped'                  => array(array(1, 2, 3, 4), array(), AGGREGATE_TOTAL_NONE),
	'only an HRULE, which is not copied'  => array(array(1, 2, 4), array(), AGGREGATE_TOTAL_NONE),
	'only a TEXTALIGN'                    => array(array(1, 3, 4), array(), AGGREGATE_TOTAL_NONE),
	'Totals Only without a total'         => array(array(2, 3, 4), array(), AGGREGATE_TOTAL_ONLY),
	'Totals Only, only a skipped total'   => array(array(1, 2, 3, 4), array(1), AGGREGATE_TOTAL_ONLY),
));

test('an aggregate that draws something is kept', function (array $skip, array $total, int $mode, array $types): void {
	$result = aggregate_create_build($skip, $total, $mode);

	expect($result['calls'])->toBe(array('db_commit_transaction'))
		->and(array_column($result['items'], 0))->toBe($types);
})->with(array(
	'a line'                              => array(array(2, 3, 4), array(), AGGREGATE_TOTAL_NONE, array(GRAPH_ITEM_TYPE_LINE1)),
	'Totals Only with a totalled line'    => array(array(2, 3, 4), array(1), AGGREGATE_TOTAL_ONLY, array(GRAPH_ITEM_TYPE_LINE1, GRAPH_ITEM_TYPE_LINE1)),
	/* aggregate_handle_ptile_type() adds the totalled percentile comment after the hidden member line */
	'Totals Only with a percentile comment' => array(array(2, 3), array(4), AGGREGATE_TOTAL_ONLY, array(GRAPH_ITEM_TYPE_LINE1, GRAPH_ITEM_TYPE_COMMENT)),
));