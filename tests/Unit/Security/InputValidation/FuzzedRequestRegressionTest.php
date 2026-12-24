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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/* runs one case of tests/fixtures/Core/FuzzedRequestProbe.php with the request given */
function fuzzed_request(string $case, array $request, array $scenario = array()) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/FuzzedRequestProbe.php', array(json_encode(array('case' => $case, 'request' => $request) + $scenario)));
}

/* the request ended with the Validation Error page for $variable, before anything used the value */
function expect_validation_error(array $result, string $variable) : void {
	expect($result['finished'])->toBeFalse()
		->and($result['output'])->toContain('Validation error for variable ' . $variable . ' with a value of')
		->and($result['log'][0])->toContain('"variable":"' . $variable . '"')
		->and($result['queries'])->toBe(array())
		->and($result['warnings'])->toBe(array());
}

test('graph zoom treats an empty graph_start or graph_end as not given', function () {
	$zoom = fuzzed_request('graph_zoom', array('graph_end' => '', 'graph_start' => ''));

	expect($zoom['result'])->toBe(array('end' => -300, 'start' => -86400))
		->and($zoom['warnings'])->toBe(array());

	expect_validation_error(fuzzed_request('graph_input', array('thumbnails' => array('x'))), 'thumbnails');
});

test('graph zoom without a numeric rra_id shows the first RRA of the graph', function () {
	$row = array('id' => 3, 'step' => 300, 'steps' => 6, 'name' => 'Weekly', 'rows' => 700);

	foreach (array(array('rra_id' => 'all'), array()) as $request) {
		$zoom = fuzzed_request('graph_zoom_rra', $request, array('rras' => array(array('id' => 3, 'steps' => 6, 'rows' => 700, 'rrd_step' => 300)), 'row' => $row));

		expect($zoom['result'])->toBe($row + array('timespan' => 1260000))
			->and(array_column($zoom['queries'], 1))->toBe(array(array(3)))
			->and($zoom['rra_id'] ?? null)->toBe(array(3))
			->and($zoom['warnings'])->toBe(array());
	}
});

test('graph zoom for a removed RRA shows the first remaining RRA of the graph', function () {
	$row  = array('id' => 3, 'step' => 300, 'steps' => 6, 'name' => 'Weekly', 'rows' => 700);
	$zoom = fuzzed_request('graph_zoom_rra', array('rra_id' => '99', 'local_graph_id' => '7'), array('rras' => array(), 'all_rras' => array(array('id' => 3, 'steps' => 6, 'rows' => 700, 'rrd_step' => 300)), 'rows' => array(3 => $row)));

	expect($zoom['result'])->toBe($row + array('timespan' => 1260000))
		->and($zoom['calls'])->toBe(array(array('get_associated_rras', '7', ' AND dspr.id IS NOT NULL')))
		->and($zoom['rra_id'] ?? null)->toBe(array(3))
		->and($zoom['warnings'])->toBe(array());
});

test('graph zoom for a graph without an RRA says so instead of reading an empty row', function () {
	$zoom = fuzzed_request('graph_zoom_rra', array('rra_id' => '99999'), array('rras' => array()));

	expect($zoom['finished'])->toBeFalse()
		->and($zoom['output'])->toContain('GRAPH DOES NOT EXIST')
		->and(array_column($zoom['queries'], 1))->toBe(array(array('99999')))
		->and($zoom['warnings'])->toBe(array());
});

test('a remove confirm dialog for an item that does not exist returns to its list', function ($file, $function, $request, $message) {
	$result = fuzzed_request('remove_confirm', $request, array('file' => $file, 'function' => $function));

	expect($result['messages'])->toBe(array($message))
		->and($result['headers'])->toBe(array('cacti_header: ' . $file))
		->and($result['finished'])->toBeFalse()
		->and($result['warnings'])->toBe(array())
		->and($result['output'])->not->toContain('Click');
})->with(array(
	'data input field'    => array('data_input.php', 'field_remove_confirm', array('id' => '99', 'data_input_id' => '98'), 'data_input_field_not_found'),
	'data query graph'    => array('data_queries.php', 'data_query_item_remove_confirm', array('id' => '99', 'snmp_query_id' => '98'), 'data_query_graph_not_found'),
	'cdef item'           => array('cdef.php', 'cdef_item_remove_confirm', array('id' => '99', 'cdef_id' => '98'), 'cdef_not_found'),
	'source profile rra'  => array('data_source_profiles.php', 'profile_item_remove_confirm', array('id' => '99', 'profile_id' => '98'), 'profile_not_found'),
	'snmp option item'    => array('automation_snmp.php', 'automation_snmp_item_remove_confirm', array('id' => '99', 'item_id' => '98'), 'snmp_option_not_found'),
));

test('graph zoom leaves for the graph list when the graph is removed meanwhile', function () {
	$zoom = fuzzed_request('graph_zoom_graph', array('local_graph_id' => '99'));

	expect($zoom['messages'])->toBe(array('graph_not_found'))
		->and($zoom['headers'])->toBe(array('cacti_header: graph_view.php'))
		->and($zoom['finished'])->toBeFalse()
		->and($zoom['warnings'])->toBe(array());
});

test('a data input field is only removed from the method the request names', function () {
	$other = fuzzed_request('field_remove', array('id' => '99', 'data_input_id' => '98'));

	expect($other['messages'])->toBe(array('item_parent_mismatch'))
		->and(array_column($other['queries'], 1))->toBe(array(array(99, 98)))
		->and($other['warnings'])->toBe(array());

	$own = fuzzed_request('field_remove', array('id' => '99', 'data_input_id' => '98'), array('row' => array('input_output' => 'out', 'data_input_id' => 98)));

	expect($own['messages'])->toBe(array())
		->and(array_column($own['queries'], 0))->toContain('DELETE FROM data_input_fields WHERE id = ?');
});

test('the edit page of a data input method that does not exist returns to its list', function () {
	$result = fuzzed_request('data_edit', array('id' => '99'));

	expect($result['headers'])->toBe(array('Location: data_input.php'))
		->and($result['finished'])->toBeTrue()
		->and($result['warnings'])->toBe(array());
});

test('a value refused by its filter is shown escaped on the Validation Error page', function () {
	$result = fuzzed_request('graph_input', array('view_type' => '<b>'));

	expect_validation_error($result, 'view_type');
	expect($result['output'])->toContain('with a value of &lt;b&gt;.');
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

test('the graph preview validates the external id before it queries with it', function () {
	expect_validation_error(fuzzed_request('graph_preview', array('external_id' => array('x'))), 'external_id');

	$found = fuzzed_request('graph_preview', array('external_id' => 'ext-1'), array('cell' => '12'));

	expect($found['queries'])->toBe(array(array('SELECT id FROM host WHERE external_id = ?', array('ext-1'))))
		->and($found['result'])->toBe('12');
});

test('the utilities log viewer validates the file name before basename()', function () use ($root) {
	$source = file_get_contents($root . '/utilities.php');

	expect($source)->toContain("\tget_filter_request_var('filename', FILTER_DEFAULT);\n\n\t\$logfile = basename(get_nfilter_request_var('filename'));");
});
test('the graph image endpoints validate image_format before strtolower()', function ($case) {
	expect_validation_error(fuzzed_request($case, array('image_format' => array('svg'))), 'image_format');
	expect(fuzzed_request($case, array('image_format' => 'SVG'))['result'])->toBe('svg+xml');
})->with(array('graph_image', 'graph_json'));

test('the realtime graph validates image_format with its other request variables', function () {
	expect_validation_error(fuzzed_request('graph_realtime_input', array('image_format' => array('png'))), 'image_format');
	expect(fuzzed_request('graph_realtime_input', array('image_format' => 'png'))['result'])->toBe('validated');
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

test('the network save validates the id it redirects to', function () {
	expect_validation_error(fuzzed_request('network_save', array('id' => array('1'), 'save_component_network' => '1')), 'id');

	$saved = fuzzed_request('network_save', array('id' => '7', 'save_component_network' => '1'));

	expect($saved['calls'])->toBe(array('api_networks_save'))
		->and($saved['headers'])->toBe(array('Location: automation_networks.php?header=false&action=edit&id=7'));
});

test('a page refuses tab, report, id or node sent as an array before it draws anything', function ($variable) {
	$result = fuzzed_request('global_scalar', array($variable => array('x')));

	expect($result['finished'])->toBeFalse()
		->and($result['output'])->toBe('Validation Error')
		->and($result['log'][0])->toContain('"variable":"' . $variable . '"');
})->with(array('tab', 'report', 'id', 'node'));

test('a page takes tab, report, id and node sent as single values', function () {
	expect(fuzzed_request('global_scalar', array('tab' => 'general', 'id' => '3'))['result'])->toBe('passed');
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
		->and(file_get_contents($root . '/sites.php'))->toContain("cacti_time_zone_matches(get_filter_request_var('term', FILTER_DEFAULT))")
		->and(file_get_contents($root . '/pollers.php'))->toContain("cacti_time_zone_matches(get_filter_request_var('term', FILTER_DEFAULT))")
		->and($groups)->toContain("WHERE name = ? AND id != ?', array(\$save['name'], get_nfilter_request_var('id'))")
		->and(strpos($colors, "get_filter_request_var('color_template_id');"))->not->toBeFalse()
		->and(strpos($colors, "get_filter_request_var('color_template_id');"))->toBeLessThan(strpos($colors, "\$save1['color_template_id'] = get_nfilter_request_var('color_template_id');"));
});
test('the package details refuse a package that is not in the manifest', function () {
	$unknown = fuzzed_request('package_details', array('package_ids' => '1,7'));
	$known   = fuzzed_request('package_details', array('package_ids' => '1'));

	expect($unknown['calls'])->toBe(array())
		->and($unknown['messages'])->toBe(array('The package download or validation failed'))
		->and($unknown['warnings'])->toBe(array())
		->and($known['calls'])->toBe(array('get_repo_file one.xml.gz', 'import_display_package_data'));
});
test('the tree item pickers validate the filter before they build LIKE clauses', function ($function) use ($root) {
	$source = file_get_contents($root . '/tree.php');

	preg_match('/\nfunction ' . $function . '\(\) \{\n(.*?)\n}\n/s', $source, $match);

	$check = strpos($match[1], "get_filter_request_var('filter', FILTER_DEFAULT);");

	expect($check)->not->toBeFalse()
		->and($check)->toBeLessThan(strpos($match[1], "db_qstr('%' . get_nfilter_request_var('filter')"));
})->with(array('display_sites', 'display_hosts', 'display_graphs'));

test('the input field editor returns to the list for an unknown method or field', function ($request, $method) {
	$result = fuzzed_request('field_edit', $request, array('cell' => $method));

	expect($result['messages'])->toBe(array('data_input_field_not_found'))
		->and($result['headers'])->toBe(array('cacti_header: data_input.php'))
		->and($result['finished'])->toBeFalse()
		->and($result['warnings'])->toBe(array());
})->with(array(
	'unknown method'      => array(array('data_input_id' => '3', 'id' => '0', 'type' => 'in'), '0'),
	'unknown field'       => array(array('data_input_id' => '3', 'id' => '99'), '1'),
	'new field, no type'  => array(array('data_input_id' => '3', 'id' => '0'), '1'),
));

test('auth_login.php opened on its own stops before it needs the Cacti runtime', function () use ($root) {
	$command = array(PHP_BINARY, '-d', 'display_errors=stderr');
	$raw     = getenv('CACTI_PR_RAW_COVERAGE');

	if ($raw !== false && $raw !== '') {
		$command[] = '-d';
		$command[] = 'auto_prepend_file=' . $root . '/tests/Helpers/RequestCoverage.php';
	}

	$command[] = $root . '/auth_login.php';

	$pipes   = array();
	$process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = stream_get_contents($pipes[1]);
	$stderr  = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0)
		->and($stdout . $stderr)->toBe('');
});

test('the data source debug view only starts a check for an existing data source', function () {
	$missing  = fuzzed_request('data_debug_view', array('id' => '99'), array('cell' => false));
	$existing = fuzzed_request('data_debug_view', array('id' => '5'), array('cell' => '5'));

	expect($missing['messages'])->toBe(array(11))
		->and($missing['headers'])->toBe(array('Location: data_debug.php?header=false'))
		->and($missing['finished'])->toBeFalse()
		->and($existing['finished'])->toBeTrue()
		->and($existing['headers'])->toBe(array());
});
test('the data source input editor returns to the list for an unknown data source', function () use ($root) {
	$source = file_get_contents($root . '/data_sources.php');

	preg_match('/\nfunction data_edit\(.*?\n}\n/s', $source, $match);

	$guard = strpos($match[0], "if (!cacti_sizeof(\$data)) {");

	expect($guard)->not->toBeFalse()
		->and($guard)->toBeLessThan(strpos($match[0], "array(\$data['data_template_id'])"))
		->and(substr($match[0], $guard, 150))->toContain('raise_message(11);');
});
test('the device filter of the graph views ignores a graph template list sent as an array', function () {
	$array = fuzzed_request('template_where', array('graph_template_id' => array('1')));

	expect($array['result'])->toBe('')
		->and($array['warnings'])->toBe(array())
		->and(fuzzed_request('template_where', array('graph_template_id' => '1,a,3'))['result'])->toBe('gl.graph_template_id IN (1,3)');
});
test('lookups tolerate a missing session device, an array search and a missing file', function () use ($root) {
	$view = file_get_contents($root . '/graph_view.php');

	expect($view)->toContain("\$str = is_string(\$str) ? \$str : '';")
		->and($view)->not->toContain("(string) get_nfilter_request_var('str')");

	$fresh = fuzzed_request('site_locations', array('term' => 'Ra'), array('config' => array('site_location_filter' => 'on')));

	expect($fresh['warnings'])->toBe(array())
		->and($fresh['queries'])->toBe(array(array("SELECT DISTINCT location FROM host WHERE location LIKE ? AND location != '' AND location IS NOT NULL ORDER BY location", array('%Ra%'))))
		->and(json_decode($fresh['output'], true)[0]['value'])->toBe('Ra');

	expect_validation_error(fuzzed_request('site_locations', array('term' => array('Ra'))), 'term');

	$diff = fuzzed_request('package_diff', array(), array('path' => $root . '/install'));

	expect($diff['output'])->toBe('Old file does not exist')
		->and($diff['warnings'])->toBe(array());
});

test('the device location lookup offers a restricted user only the locations of devices they may view', function () {
	$rows       = array(array('location' => 'Rack A'), array('location' => 'Rack B'));
	$restricted = fuzzed_request('site_locations', array('term' => 'Rack'), array('assoc' => $rows, 'session' => array('sess_user_id' => 5), 'config' => array('auth_method' => '1'), 'simple_perms' => false, 'allowed_locations' => array('Rack B')));
	$full       = fuzzed_request('site_locations', array('term' => 'Rack'), array('assoc' => $rows, 'session' => array('sess_user_id' => 1), 'config' => array('auth_method' => '1'), 'simple_perms' => true, 'allowed_locations' => array('Rack B')));
	$hidden     = fuzzed_request('site_locations', array('term' => 'Rack A'), array('assoc' => array($rows[0]), 'session' => array('sess_user_id' => 5), 'config' => array('auth_method' => '1'), 'simple_perms' => false, 'allowed_locations' => array('Rack B')));

	expect(array_column(json_decode($restricted['output'], true), 'value'))->toBe(array('Rack B'))
		->and($restricted['calls'])->toBe(array(array('get_simple_device_perms', 5)))
		->and(array_column(json_decode($full['output'], true), 'value'))->toBe(array('Rack A', 'Rack B'))
		->and(array_column(json_decode($hidden['output'], true), 'value'))->toBe(array('Rack A', ''))
		->and($restricted['warnings'] + $full['warnings'] + $hidden['warnings'])->toBe(array());
});

test('a return URL sent as an array falls back to the default page', function () {
	$result = fuzzed_request('redirect', array('returnto' => array('https://example.com/')));

	expect($result['result'])->toBe('index.php')
		->and($result['warnings'])->toBe(array());
});

test('a device saved with the hostname sent as an array is saved without one', function () {
	$result = fuzzed_request('host_save', array('save_component_host' => '1', 'id' => '0', 'hostname' => array('x')));

	expect($result['calls'])->toBe(array(array('api_device_save', 'hostname' => '')))
		->and($result['warnings'])->toBe(array());
});

test('the time zone autocomplete answers an empty list for a 4-byte character instead of failing in SQL', function (string $file) {
	$config = array('file' => $file, 'config' => array('autocomplete_rows' => '30'));
	$emoji  = fuzzed_request('time_zone_ajax', array('term' => "Eu\u{1D11E}"), $config);

	expect($emoji['output'])->toBe('[]')
		->and($emoji['queries'])->toBe(array())
		->and($emoji['warnings'])->toBe(array());

	$zone = fuzzed_request('time_zone_ajax', array('term' => 'Europe/Zürich'), $config + array('assoc' => array(array('label' => 'Europe/Zurich', 'value' => 'Europe/Zurich'))));

	expect($zone['queries'])->toBe(array(array('SELECT Name AS label, Name AS `value` FROM mysql.time_zone_name WHERE Name LIKE ? ORDER BY Name LIMIT 30', array('%Europe/Zürich%'))))
		->and(json_decode($zone['output'], true))->toBe(array(array('label' => 'Europe/Zurich', 'value' => 'Europe/Zurich')))
		->and($zone['warnings'])->toBe(array());

	$wild = fuzzed_request('time_zone_ajax', array('term' => 'a_b%c\\d'), $config + array('assoc' => array()));

	expect($wild['queries'])->toBe(array(array('SELECT Name AS label, Name AS `value` FROM mysql.time_zone_name WHERE Name LIKE ? ORDER BY Name LIMIT 30', array('%a\\_b\\%c\\\\d%'))));
})->with(array('sites.php', 'pollers.php'));

test('the Data Template editor shows its first item for an item it does not have', function (array|false $rrds, string $view_rrd, string $shown) {
	$rows   = array(11 => array('id' => 11, 'data_source_name' => 'in'), 12 => array('id' => 12, 'data_source_name' => 'out'));
	$result = fuzzed_request('data_template_view_rrd', array('id' => '5', 'view_rrd' => $view_rrd), array('assoc' => $rrds, 'rows' => $rows));

	expect((string) $result['result']['view_rrd'])->toBe($shown)
		->and($result['result']['item'])->toBe($rows[$shown] ?? null)
		->and($result['warnings'])->toBe(array());
})->with(array(
	'requested item'          => array(array(array('id' => 11), array('id' => 12)), '12', '12'),
	'negative item'           => array(array(array('id' => 11), array('id' => 12)), '-1', '11'),
	'item of another template' => array(array(array('id' => 11), array('id' => 12)), '99', '11'),
	'template without items'  => array(array(), '-1', '0'),
	'failed item query'       => array(false, '12', '0'),
));

test('the Graph Template item editor opens an item it does not have as a new item', function () {
	$row      = array('id' => 7, 'graph_template_id' => 2);
	$existing = fuzzed_request('graph_template_item', array('id' => '7', 'graph_template_id' => '2'), array('rows' => array(7 => $row)));
	$missing  = fuzzed_request('graph_template_item', array('id' => '-1', 'graph_template_id' => '2'), array('rows' => array(7 => $row)));

	expect($existing['result'])->toBe($row)
		->and($existing['queries'])->toBe(array(array('SELECT * FROM graph_templates_item WHERE id = ? AND graph_template_id = ? AND local_graph_id = 0', array('7', '2'))))
		->and($missing['result'])->toBeNull()
		->and($missing['warnings'])->toBe(array());
});

test('the CDEF item editor falls back to a known item type', function (array $request, array $cdef, string $type) {
	$result = fuzzed_request('cdef_item_type', $request, array('cdef' => $cdef));

	expect((string) $result['result'])->toBe($type)
		->and($result['warnings'])->toBe(array());
})->with(array(
	'requested type'          => array(array('type_select' => '6'), array(), '6'),
	'unknown type, new item'  => array(array('type_select' => '0'), array(), '1'),
	'unknown type, item type' => array(array('type_select' => '3'), array('type' => '2'), '2'),
	'type of the item'        => array(array(), array('type' => '4'), '4'),
));

test('the realtime graph draws its presets with an empty graph_start kept in the session', function () {
	$presets = fuzzed_request('realtime_presets', array('graph_start' => ''));

	expect($presets['output'])->toContain('<option value="60">1 Minute</option>')
		->and($presets['warnings'])->toBe(array());
});

test('an empty or invalid page refresh falls back to the session lifetime', function ($seconds, $expected) {
	expect(fuzzed_request('session_refresh', array(), array('seconds' => $seconds))['result'])->toBe($expected === null ? ini_get('session.gc_maxlifetime') : $expected);
})->with(array(
	'empty'    => array('', null),
	'zero'     => array('0', null),
	'text'     => array('abc', null),
	'negative' => array(-5, null),
	'valid'    => array('30', '30'),
));