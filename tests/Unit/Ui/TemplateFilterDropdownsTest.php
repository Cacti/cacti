<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Filter dropdowns of the device template list and the graph template item
 * form. The device template list offers the graph templates of the chosen
 * device class, and the "Any" data template filter of a graph template item
 * offers the data source items of every data template.
 */

$root = dirname(__DIR__, 3);

test('the graph template filter of a device class lists that class\'s graph templates', function () use ($root) {
	$source = file_get_contents($root . '/host_templates.php');
	$start  = strpos($source, "if (get_request_var('class') == -1) {");

	expect($start)->not->toBeFalse();

	$filter = substr($source, $start, strpos($source, '</select>', $start) - $start);
	$class  = substr($filter, strpos($filter, '} else {'));

	expect($class)->toContain("SELECT DISTINCT rs.id, rs.name")
		->and($class)->toContain('WHERE ht.class = ?')
		->and($class)->toContain("array(get_request_var('class'))")
		->and($class)->not->toContain('WHERE ht.id = ?')
		->and($class)->not->toContain('SELECT DISTINCT ht.id, ht.name');
});

test('the Any data template filter does not limit the graph item data sources', function () use ($root) {
	$source = file_get_contents($root . '/graph_templates_items.php');
	$start  = strpos($source, 'function item_edit() {');

	expect($start)->not->toBeFalse();

	$edit = substr($source, $start);

	/* validate_store_request_vars() always sets data_template_id, '0' for Any */
	expect($edit)->toContain("'default' => '0'")
		->and($edit)->toContain("if (get_request_var('data_template_id') > 0) {\n\t\t\$sql_where = ' AND dtr.data_template_id = ' . get_filter_request_var('data_template_id');")
		->and($edit)->not->toContain("if (isset_request_var('data_template_id')) {\n\t\t\$sql_where");
});

test('the data source list refreshed for Any lists the data source items of every data template', function () use ($root) {
	$source = file_get_contents($root . '/graph_templates_items.php');
	$start  = strpos($source, "case 'ajax_data_sources':");
	$ajax   = substr($source, $start, strpos($source, "case 'item_remove':", $start) - $start);

	expect($ajax)->toContain('AND (? = 0 OR dtr.data_template_id = ? OR dtr.id = ?)')
		->and($ajax)->toContain('array($data_template_id, $data_template_id, $task_item_id)');
});
