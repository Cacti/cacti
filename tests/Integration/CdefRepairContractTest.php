<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 */

$root = dirname(__DIR__, 2);

test('database repair clears every direct graph reference to a missing CDEF', function () use ($root) {
	$source = file_get_contents($root . '/cli/repair_database.php');

	expect($source)->not->toBeFalse();

	foreach (['graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $table) {
		expect($source)->toContain("'$table'");
	}

	expect($source)->toContain('LEFT JOIN cdef ON source.cdef_id = cdef.id')
		->and($source)->toContain('cdef_id NOT IN (SELECT id FROM cdef)')
		->and($source)->toContain("cdef_id = 0, t_cdef_id = ''")
		->and($source)->toContain('Found $invalid_references graph item references')
		->and($source)->toContain('Found and repaired $fixed_references of $invalid_references');
});

test('a database check without --force reports invalid CDEF items and data inputs without a repair count', function () use ($root) {
	$source = file_get_contents($root . '/cli/repair_database.php');

	/* $fixes is only set by a repair, so the dry run must not print it */
	expect($source)->toContain('($force ? "and repaired $fixes of " : \'\') . "$rows invalid CDEFs in Graph Templates."')
		->and($source)->toContain('($force ? "and repaired $fixes of " : \'\') . "$rows invalid Data Inputs in Data Templates."')
		->and($source)->not->toContain('"$fixes of $rows invalid');
});
