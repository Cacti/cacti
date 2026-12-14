<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Requests found by fuzzing the web UI that ended in HTTP 500 or a PHP
 * warning. Each test fails on the code before the fix.
 */

$root = dirname(__DIR__, 4);

test('graph zoom treats an empty graph_start or graph_end as not given', function () use ($root) {
	$source = file_get_contents($root . '/graph.php');

	expect($source)->toContain("if (!isempty_request_var('graph_end') && (get_request_var('graph_end') <= \$now - \$seconds_between_graph_updates)) {")
		->and($source)->toContain("\tif (!isempty_request_var('graph_start')) {\n\t\tif ((\$graph_end - get_request_var('graph_start'))>\$max_timespan) {")
		->and($source)->not->toContain("if (isset_request_var('graph_end') && (get_request_var('graph_end') <=");
});

test('the remove actions without a handler function are gone', function () use ($root) {
	expect(file_get_contents($root . '/data_sources.php'))->not->toContain("case 'ds_remove':")
		->and(file_get_contents($root . '/data_templates.php'))->not->toContain("case 'template_remove':")
		->and(file_get_contents($root . '/color_templates_items.php'))->not->toContain("case 'item':");
});

test('the rule edit pages validate the name they echo back', function ($file, $function) use ($root) {
	$source = file_get_contents($root . '/' . $file);

	preg_match('/\nfunction ' . $function . '\(.*?\n}\n/s', $source, $match);

	$check = strpos($match[0], "get_filter_request_var('name', FILTER_DEFAULT);");
	$use   = strpos($match[0], "\$rule['name'] = get_request_var('name');");

	expect($check)->not->toBeFalse()
		->and($use)->not->toBeFalse()
		->and($check)->toBeLessThan($use);
})->with(array(
	array('automation_graph_rules.php', 'automation_graph_rules_edit'),
	array('automation_tree_rules.php', 'automation_tree_rules_edit'),
));

test('the graph preview validates the external id before it queries with it', function () use ($root) {
	$source = file_get_contents($root . '/graph_view.php');

	$check = strpos($source, "get_filter_request_var('external_id', FILTER_DEFAULT);");
	$use   = strpos($source, "WHERE external_id = ?', array(get_nfilter_request_var('external_id'))");

	expect($check)->not->toBeFalse()
		->and($check)->toBeLessThan($use);
});

test('the utilities log viewer validates the file name before basename()', function () use ($root) {
	$source = file_get_contents($root . '/utilities.php');

	expect($source)->toContain("\tget_filter_request_var('filename', FILTER_DEFAULT);\n\n\t\$logfile = basename(get_nfilter_request_var('filename'));");
});
test('the graph image endpoints validate image_format before strtolower()', function ($file) use ($root) {
	$source = file_get_contents($root . '/' . $file);

	expect($source)->toContain("switch(strtolower(get_filter_request_var('image_format', FILTER_DEFAULT))) {")
		->and($source)->not->toContain("strtolower(get_nfilter_request_var('image_format'))");
})->with(array('graph_image.php', 'graph_json.php', 'graph_realtime.php'));

test('the save forms do not hand an array field to strlen() or isset()', function () use ($root) {
	$templates = file_get_contents($root . '/graph_templates.php');
	$devices   = file_get_contents($root . '/host_templates.php');

	expect($templates)->not->toContain("strlen(get_nfilter_request_var('upper_limit'))")
		->and($templates)->not->toContain("strlen(get_nfilter_request_var('lower_limit'))")
		->and($templates)->toContain("get_nfilter_request_var('upper_limit') === ''")
		->and($templates)->toContain("(empty(\$graph_template_id) ? \$request_template_id : \$graph_template_id)")
		->and($devices)->toContain("is_string(\$class) && isset(\$device_classes[\$class])");
});

test('the network save validates the id it redirects to', function () use ($root) {
	$source = file_get_contents($root . '/automation_networks.php');

	preg_match('/\nfunction form_save\(.*?\n}\n/s', $source, $match);

	expect($match[0])->toContain("get_filter_request_var('id');")
		->and(strpos($match[0], "get_filter_request_var('id');"))->toBeLessThan(strpos($match[0], "header('Location: automation_networks.php"));
});
test('a single value setting posted as an array is refused before the field is processed', function () use ($root) {
	$source = file_get_contents($root . '/settings.php');

	$guard = strpos($source, "in_array(\$field_array['method'], array('textbox', 'textbox_password', 'textarea', 'filepath', 'dirpath', 'drop_array', 'drop_sql', 'drop_language', 'font', 'hidden'), true) &&\n\t\t\tis_array(get_nfilter_request_var(\$field_name))");
	$first = strpos($source, "} elseif (\$field_array['method'] == 'dirpath') {");

	expect($guard)->not->toBeFalse()
		->and($guard)->toBeLessThan($first);
});