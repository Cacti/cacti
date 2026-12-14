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

	expect($source)->toContain("get_filter_request_var('thumbnails', FILTER_DEFAULT);")
		->and($source)->toContain("if (!isempty_request_var('graph_end') && (get_request_var('graph_end') <= \$now - \$seconds_between_graph_updates)) {")
		->and($source)->toContain("\tif (!isempty_request_var('graph_start')) {\n\t\tif ((\$graph_end - get_request_var('graph_start'))>\$max_timespan) {")
		->and($source)->not->toContain("if (isset_request_var('graph_end') && (get_request_var('graph_end') <=");
});

test('the remove actions without a handler function are gone', function () use ($root) {
	expect(file_get_contents($root . '/data_sources.php'))->not->toContain("case 'ds_remove':")
		->and(file_get_contents($root . '/data_templates.php'))->not->toContain("case 'template_remove':")
		->and(file_get_contents($root . '/color_templates_items.php'))->not->toContain("case 'item':")
		->and(file_get_contents($root . '/graph_templates_items.php'))->not->toContain("case 'item':")
		->and(file_get_contents($root . '/graph_templates.php'))->not->toContain("case 'input_edit':")
		->and(file_get_contents($root . '/graph_templates.php'))->not->toContain("case 'input_remove':");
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
})->with(array('graph_image.php', 'graph_json.php'));

test('the realtime graph validates image_format with its other request variables', function () use ($root) {
	$source = file_get_contents($root . '/graph_realtime.php');

	$check = strpos($source, "get_filter_request_var('image_format', FILTER_DEFAULT);");

	expect($check)->not->toBeFalse()
		->and($check)->toBeLessThan(strpos($source, "switch(strtolower(get_nfilter_request_var('image_format'))) {"));
});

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
test('a path with a NUL byte is never inside a base directory', function () use ($root) {
	require_once $root . '/lib/functions.php';

	expect(cacti_path_is_within($root . "/resource\0/x.xml", $root))->toBeFalse()
		->and(cacti_path_is_within(array($root . '/resource'), $root))->toBeFalse()
		->and(cacti_path_is_within($root . '/resource/snmp_queries', $root))->toBeTrue();
});

test('the save and lookup handlers keep array values away from trim(), LIKE and redirects', function () use ($root) {
	$queries = file_get_contents($root . '/data_queries.php');
	$host    = file_get_contents($root . '/host.php');
	$groups  = file_get_contents($root . '/user_group_admin.php');
	$colors  = file_get_contents($root . '/color_templates.php');

	expect($queries)->toContain("form_input_validate(is_string(\$xml_path) ? trim(\$xml_path) : \$xml_path, 'xml_path', '', false, 3);")
		->and($host)->toContain("trim(is_string(get_nfilter_request_var('hostname')) ? get_nfilter_request_var('hostname') : '')")
		->and($host)->toContain("\$term    = get_filter_request_var('term', FILTER_DEFAULT);")
		->and(file_get_contents($root . '/sites.php'))->toContain("array('%' . get_filter_request_var('term', FILTER_DEFAULT) . '%')")
		->and(file_get_contents($root . '/pollers.php'))->toContain("array('%' . get_filter_request_var('term', FILTER_DEFAULT) . '%')")
		->and($groups)->toContain("WHERE name = ? AND id != ?', array(\$save['name'], get_nfilter_request_var('id'))")
		->and(strpos($colors, "get_filter_request_var('color_template_id');"))->not->toBeFalse()
		->and(strpos($colors, "get_filter_request_var('color_template_id');"))->toBeLessThan(strpos($colors, "\$save1['color_template_id'] = get_nfilter_request_var('color_template_id');"));
});
test('the package details refuse a package that is not in the manifest', function () use ($root) {
	$source = file_get_contents($root . '/package_import.php');

	expect($source)->toContain("\$manifest = (is_array(\$repo) && isset(\$repo['manifest']) && is_array(\$repo['manifest'])) ? \$repo['manifest'] : array();")
		->and($source)->toContain("cacti_sizeof(array_diff(explode(',', \$package_ids), array_keys(\$manifest)))")
		->and($source)->not->toContain("\$manifest = \$repo['manifest'];");
});
test('the tree item pickers validate the filter before they build LIKE clauses', function ($function) use ($root) {
	$source = file_get_contents($root . '/tree.php');

	preg_match('/\nfunction ' . $function . '\(\) \{\n(.*?)\n}\n/s', $source, $match);

	$check = strpos($match[1], "get_filter_request_var('filter', FILTER_DEFAULT);");

	expect($check)->not->toBeFalse()
		->and($check)->toBeLessThan(strpos($match[1], "db_qstr('%' . get_nfilter_request_var('filter')"));
})->with(array('display_sites', 'display_hosts', 'display_graphs'));

test('the input field editor returns to the list for an unknown method or field', function () use ($root) {
	$source = file_get_contents($root . '/data_input.php');

	preg_match('/\nfunction field_edit\(\) \{\n(.*?)\n}\n/s', $source, $match);

	$guard = strpos($match[1], "raise_message('data_input_field_not_found'");

	expect($guard)->not->toBeFalse()
		->and($guard)->toBeLessThan(strpos($match[1], "\$current_field_type = \$field['input_output'];"))
		->and($match[1])->toContain("(!isempty_request_var('id') && !cacti_sizeof(\$field))")
		->and($match[1])->toContain("cacti_header('data_input.php');");
});
test('auth_login.php opened on its own stops before it needs the Cacti runtime', function () use ($root) {
	$pipes   = array();
	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', $root . '/auth_login.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = stream_get_contents($pipes[1]);
	$stderr  = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0)
		->and($stdout . $stderr)->not->toContain('Fatal');
});

test('the data source debug view only starts a check for an existing data source', function () use ($root) {
	$source = file_get_contents($root . '/data_debug.php');

	$guard = strpos($source, "if (!db_fetch_cell_prepared('SELECT id FROM data_local WHERE id = ?', array(\$id))) {");

	expect($guard)->not->toBeFalse()
		->and($guard)->toBeLessThan(strpos($source, "\$debug_status = debug_process_status(\$id);"))
		->and(substr($source, $guard, 200))->toContain('raise_message(11);');
});
test('the data source input editor returns to the list for an unknown data source', function () use ($root) {
	$source = file_get_contents($root . '/data_sources.php');

	preg_match('/\nfunction data_edit\(.*?\n}\n/s', $source, $match);

	$guard = strpos($match[0], "if (!cacti_sizeof(\$data)) {");

	expect($guard)->not->toBeFalse()
		->and($guard)->toBeLessThan(strpos($match[0], "array(\$data['data_template_id'])"))
		->and(substr($match[0], $guard, 150))->toContain('raise_message(11);');
});
test('the device filter of the graph views ignores a graph template list sent as an array', function () use ($root) {
	$source = file_get_contents($root . '/graph_view.php');

	expect($source)->toContain("if (isset_request_var('graph_template_id') && is_string(get_nfilter_request_var('graph_template_id'))) {\n\t\t\$ids = array();\n\n\t\tforeach (explode(',', get_nfilter_request_var('graph_template_id')) as \$id) {");
});
test('lookups tolerate a missing session device, an array search and a missing file', function () use ($root) {
	$host    = file_get_contents($root . '/host.php');
	$view    = file_get_contents($root . '/graph_view.php');
	$package = file_get_contents($root . '/package_import.php');

	expect($host)->toContain("\$host_id = \$_SESSION['cur_device_id'] ?? 0;")
		->and($host)->toContain("if (read_config_option('site_location_filter') && \$host_id) {")
		->and($view)->toContain("\$str = is_string(\$str) ? \$str : '';")
		->and($view)->not->toContain("(string) get_nfilter_request_var('str')")
		->and($package)->toContain("\$oldfile = is_file(\$validated_path) ? file_get_contents(\$validated_path) : false;");
});