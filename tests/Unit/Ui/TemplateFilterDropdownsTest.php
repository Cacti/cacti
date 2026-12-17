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
