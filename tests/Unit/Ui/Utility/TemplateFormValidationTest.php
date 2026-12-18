<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function template_form_probe(string $case, array $request, array $db = []): array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 3) . '/fixtures/Core/TemplateFormValidationProbe.php',
		[$case, json_encode($request), json_encode((object) $db)]
	);
}

test('an aggregate graph is not created when its settings fail validation', function () {
	$request = ['selected_items' => 'x', 'drp_action' => '9', 'title_format' => 'probe', 'graph_template_id' => '1',
		'aggregate_total' => '0', 'aggregate_total_type' => '0', 'aggregate_order_type' => '0'];

	$bad  = template_form_probe('aggregate', $request + ['aggregate_graph_type' => 'abc']);
	$good = template_form_probe('aggregate', $request + ['aggregate_graph_type' => '8']);

	expect($bad['calls'])->toContain('cacti_redirect:graphs.php')
		->and($bad['calls'])->not->toContain('db_begin_transaction')
		->and($bad['calls'])->not->toContain('aggregate_graph_save')
		->and($good['calls'])->toContain('aggregate_graph_save');
});

test('an aggregate graph that skips every graph item is refused before anything is saved', function () {
	$request = ['selected_items' => 'x', 'drp_action' => '9', 'title_format' => 'probe', 'graph_template_id' => '1',
		'aggregate_total' => '0', 'aggregate_total_type' => '0', 'aggregate_order_type' => '0', 'aggregate_graph_type' => '8'];

	$skipped = template_form_probe('aggregate', $request + ['agg_skip_1' => 'on']);
	$totaled = template_form_probe('aggregate', $request + ['agg_skip_1' => 'on', 'agg_total_1' => 'on']);
	$drawn   = template_form_probe('aggregate', $request + ['agg_total_1' => 'on']);

	expect($skipped['calls'])->toContain('cacti_redirect:graphs.php')
		->and($skipped['calls'])->not->toContain('db_begin_transaction')
		->and($skipped['calls'])->not->toContain('aggregate_graph_save')
		->and($totaled['calls'])->toContain('cacti_redirect:graphs.php')
		->and($totaled['calls'])->not->toContain('aggregate_graph_save')
		->and($drawn['calls'])->toContain('aggregate_graph_save');
});

test('an aggregate graph type must be one that the aggregate forms offer', function () {
	$request = ['selected_items' => 'x', 'drp_action' => '9', 'title_format' => 'probe', 'graph_template_id' => '1',
		'aggregate_total' => '0', 'aggregate_total_type' => '0', 'aggregate_order_type' => '0'];

	/* 7 (AREA) and 20 (LINE STACK) are graph item types that the list does not offer */
	foreach (['7', '20', '99', '', '1 ', '4|7'] as $type) {
		$graph = template_form_probe('aggregate', $request + ['aggregate_graph_type' => $type]);
		$saves = template_form_probe('aggregate_graph_type', ['graph_type' => $type, 'total' => '1', 'total_type' => '1', 'order_type' => '1']);

		expect($graph['errors'])->toBe(['aggregate_graph_type'])
			->and($graph['calls'])->not->toContain('aggregate_graph_save')
			->and($saves['errors'])->toBe(['graph_type']);
	}

	foreach (['0', '50', '8', '4', '5', '6', '51', '52', '53'] as $type) {
		$graph = template_form_probe('aggregate', $request + ['aggregate_graph_type' => $type]);
		$saves = template_form_probe('aggregate_graph_type', ['graph_type' => $type, 'total' => '1', 'total_type' => '1', 'order_type' => '1']);

		expect($graph['calls'])->toContain('aggregate_graph_save')
			->and($saves['errors'])->toBe([])
			->and($saves['out'])->toBe(['template' => $type, 'graph' => $type]);
	}
});

test('a data input field needs a usable regular expression and a unique, parseable output name', function () {
	$field = ['save_component_field' => '1', 'id' => '0', 'data_input_id' => '3', 'sequence' => '0', 'fname' => 'Probe'];
	$dup   = ['AND data_name = ?' => '12'];

	$cases = [
		'bad_regex'   => template_form_probe('data_input_field', $field + ['input_output' => 'in', 'data_name' => 'arg2', 'regexp_match' => '([']),
		'slash_regex' => template_form_probe('data_input_field', $field + ['input_output' => 'in', 'data_name' => 'arg2', 'regexp_match' => 'a/b']),
		'bad_name'    => template_form_probe('data_input_field', $field + ['input_output' => 'out', 'data_name' => 'bad name!']),
		'duplicate'   => template_form_probe('data_input_field', $field + ['input_output' => 'out', 'data_name' => 'out1'], $dup),
		'good'        => template_form_probe('data_input_field', $field + ['input_output' => 'out', 'data_name' => 'out-1', 'regexp_match' => '^[0-9]+$']),
	];

	expect($cases['bad_regex']['errors'])->toBe(['regexp_match'])
		->and($cases['slash_regex']['errors'])->toBe(['regexp_match'])
		->and($cases['bad_name']['errors'])->toBe(['data_name'])
		->and($cases['duplicate']['errors'])->toBe(['data_name'])
		->and($cases['good']['errors'])->toBe([])
		->and($cases['good']['calls'])->toContain('sql_save:data_input_fields');

	foreach (['bad_regex', 'slash_regex', 'bad_name', 'duplicate'] as $case) {
		expect($cases[$case]['calls'])->not->toContain('sql_save:data_input_fields');
	}
});

test('a graph item line width must be a plain decimal number', function () {
	foreach (['line_width_template', 'line_width_graph'] as $case) {
		foreach (['1,5', '1.2.3', '1.', ',5'] as $width) {
			expect(template_form_probe($case, ['line_width' => $width])['errors'])->toBe(['line_width']);
		}

		foreach (['1', '1.5', '10'] as $width) {
			expect(template_form_probe($case, ['line_width' => $width])['errors'])->toBe([]);
		}
	}
});

test('a graph item takes values that RRDtool accepts', function (string $case) {
	$request = ['graph_type_id' => '4', 'cdef_id' => '0', 'vdef_id' => '0', 'consolidation_function_id' => '1', 'text_format' => '', 'value' => '', 'gprint_id' => '0'];

	$rejected = [
		[['dashes' => '5,x'], 'dashes'],
		[['dashes' => '5,'], 'dashes'],
		[['dashes' => '5 ,2'], 'dashes'],
		[['dashes' => '.,2'], 'dashes'],
		[['dashes' => '5,2 '], 'dashes'],
		[['graph_type_id' => '2', 'dashes' => 'dotted'], 'dashes'],
		[['textalign' => 'middle'], 'textalign'],
		[['graph_type_id' => '30', 'value' => 'half'], 'value'],
		[['graph_type_id' => '30', 'value' => '.'], 'value'],
		[['shift' => 'on', 'value' => '1 day'], 'value'],
		[['shift' => 'on', 'value' => '.5'], 'value'],
		[['hard_return' => '1'], 'hard_return'],
	];

	foreach ($rejected as [$item, $field]) {
		expect(template_form_probe($case, $item + $request)['errors'])->toBe([$field]);
	}

	$accepted = [
		[],
		['dashes' => '5,2.5,1'],
		['dashes' => '.5,2'],
		['dashes' => '5, 2,  .5'],
		['dashes' => ' 5.,2'],
		['dashes' => '2.5'],
		['graph_type_id' => '7', 'dashes' => 'dotted'],
		['textalign' => 'justified'],
		['graph_type_id' => '30', 'value' => '0.1'],
		['graph_type_id' => '30', 'value' => '.1'],
		['graph_type_id' => '30', 'value' => '-.1'],
		['graph_type_id' => '30', 'value' => '1e-1'],
		['graph_type_id' => '30', 'value' => ' 0.1 '],
		['graph_type_id' => '1', 'shift' => 'on', 'value' => 'Legend:'],
		['graph_type_id' => '9', 'shift' => 'on', 'value' => 'Status'],
		['graph_type_id' => '7', 'shift' => 'on', 'value' => ' 3600 '],
		['shift' => 'on', 'value' => ''],
		['graph_type_id' => '2', 'shift' => 'on', 'value' => '|query_ifSpeed|'],
		['shift' => 'on', 'value' => '-86400'],
		['value' => 'text', 'hard_return' => 'on'],
	];

	foreach ($accepted as $item) {
		expect(template_form_probe($case, $item + $request)['errors'])->toBe([]);
	}
})->with(['graph_item_fields', 'graph_template_item_fields']);

test('the value of a shifted graph item is visible, so that its error can be seen', function (string $file) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
	$cases  = array_filter(preg_split("/\n\t+break;/", substr($source, strpos($source, 'function setRowVisibility()'))), function ($case) {
		return strpos($case, "$('#row_shift').show();") !== false;
	});

	expect($cases)->not->toBeEmpty();

	foreach ($cases as $case) {
		expect($case)->toContain("$('#row_value').toggle($('#shift').is(':checked'));")
			->and($case)->not->toContain("$('#row_value').hide();");
	}
})->with(['graphs_items.php', 'graph_templates_items.php']);

function data_template_request(array $item): array {
	return $item + ['save_component_template' => '1', 'data_template_id' => '4', 'data_template_data_id' => '5',
		'data_template_rrd_id' => '0', 'data_input_id' => '1', 'template_name' => 'probe', 'name' => 'probe',
		'data_source_profile_id' => '1', 'data_source_type_id' => '1', 'rrd_maximum' => 'U', 'rrd_minimum' => '0',
		'data_source_name' => 'ds_two'];
}

test('a data template item cannot reuse the data source name of another item', function () {
	$dup  = template_form_probe('data_template', data_template_request([]), ['AND data_source_name = ?' => '9']);
	$good = template_form_probe('data_template', data_template_request([]));

	expect($dup['errors'])->toBe(['data_source_name'])
		->and($dup['calls'])->toContain('raise_message:data_source_name_in_use')
		->and($dup['calls'])->not->toContain('sql_save:data_template_rrd')
		->and($dup['calls'])->not->toContain('raise_message:1')
		->and($good['calls'])->toContain('sql_save:data_template_rrd');
});

function data_source_request(array $item): array {
	return $item + ['save_component_data_source' => '1', 'local_data_id' => '5', 'data_template_id' => '0',
		'_data_template_id' => '0', 'host_id' => '1', '_host_id' => '1', 'data_template_data_id' => '6',
		'local_data_template_data_id' => '0', 'data_input_id' => '1', '_data_input_id' => '1', 'name' => 'probe',
		'data_source_path' => '', 'data_source_profile_id' => '1', 'rrd_step' => '300', 'current_rrd' => '7',
		'rrd_heartbeat' => '600', 'data_source_type_id' => '1', 'rrd_maximum' => 'U', 'rrd_minimum' => '0',
		'data_source_name' => 'traffic_in'];
}

test('data templates and data sources validate minimum, maximum and data source name alike', function () {
	$checks = [
		['rrd_maximum' => '|query_ifHighSpeed|'],
		['rrd_maximum' => '|query_ifSpeed|'],
		['rrd_maximum' => '100', 'rrd_minimum' => 'U'],
	];

	foreach ($checks as $item) {
		expect(template_form_probe('data_template', data_template_request($item))['errors'])->toBe([])
			->and(template_form_probe('data_source', data_source_request($item))['errors'])->toBe([]);
	}

	$rejected = [
		[['rrd_minimum' => '|query_ifSpeed|'], 'rrd_minimum'],
		[['data_source_name' => 'probe-ds'], 'data_source_name'],
		[['rrd_minimum' => 'abc', 'rrd_maximum' => '100'], 'rrd_minimum'],
	];

	foreach ($rejected as [$item, $field]) {
		$template = template_form_probe('data_template', data_template_request($item));
		$source   = template_form_probe('data_source', data_source_request($item));

		expect($template['errors'])->toBe([$field])
			->and($template['calls'])->not->toContain('raise_message:43')
			->and($source['errors'])->toBe([$field])
			->and($source['calls'])->not->toContain('raise_message:43')
			->and($source['calls'])->not->toContain('sql_save:data_template_rrd');
	}

	expect(template_form_probe('data_source', data_source_request(['rrd_minimum' => '10', 'rrd_maximum' => '5']))['calls'])
		->toContain('raise_message:43');
});

test('a data source profile heartbeat may not be below its step and an rra needs a name and rows', function () {
	$profile = ['save_component_profile' => '1', 'id' => '0', 'name' => 'probe', 'step' => '60', 'x_files_factor' => '0.5'];

	$short = template_form_probe('profile', $profile + ['heartbeat' => '30']);
	$equal = template_form_probe('profile', $profile + ['heartbeat' => '60']);

	expect($short['errors'])->toBe(['heartbeat'])
		->and($short['calls'])->not->toContain('sql_save:data_source_profiles')
		->and($equal['calls'])->toContain('sql_save:data_source_profiles');

	$rra = ['save_component_rra' => '1', 'id' => '0', 'profile_id' => '1', 'timespan' => '86400', 'steps' => '1'];

	expect(template_form_probe('profile', $rra + ['name' => 'probe', 'rows' => '0'])['errors'])->toBe(['rows'])
		->and(template_form_probe('profile', $rra + ['name' => '', 'rows' => '600'])['errors'])->toBe(['name'])
		->and(template_form_probe('profile', $rra + ['name' => 'probe', 'rows' => '600'])['calls'])->toContain('sql_save:data_source_profiles_rra');
});

test('a new rra is headed as new and an existing one names itself', function () {
	$db = ['SELECT name' => 'Daily', 'SELECT step' => '300'];

	expect(template_form_probe('profile_rra_header', ['id' => '0', 'profile_id' => '1'], $db)['out']['header'])->toBe('RRA [new]')
		->and(template_form_probe('profile_rra_header', ['id' => '3', 'profile_id' => '1'], $db + ['SELECT *' => ['steps' => '1']])['out']['header'])->toBe('RRA [edit: Daily ]');
});

test('the graph rule name typed while creating a rule is kept as typed', function () {
	$name = 'probe <b>&"it\'s"';

	expect(template_form_probe('graph_rule', ['id' => '0', 'name' => $name])['out']['shown_name'])->toBe($name);
});

function graph_template_request(array $values): array {
	return $values + ['save_component_template' => '1', 'graph_template_id' => '0', 'graph_template_graph_id' => '0',
		'name' => 'probe', 'image_format_id' => '1', 'title' => 'probe', 'height' => '200', 'width' => '700',
		'base_value' => '1000', 'unit_exponent_value' => ''];
}

test('a graph template needs a drawable size and a unit exponent rrdtool accepts', function () {
	foreach ([['height' => '0'], ['width' => '0'], ['width' => '99999999'], ['unit_exponent_value' => '100'], ['unit_exponent_value' => '3.5']] as $values) {
		$field = array_key_first($values);

		expect(template_form_probe('graph_template', graph_template_request($values))['errors'])->toBe([$field]);
	}

	foreach (['-18', '-3', '0', '2', '7', '99'] as $exponent) {
		expect(template_form_probe('graph_template', graph_template_request(['unit_exponent_value' => $exponent]))['calls'])
			->toContain('sql_save:graph_templates_graph');
	}
});

test('a gprint preset needs exactly one rrdtool number format, or a right axis time format', function () {
	$preset = ['save_component_gprint_presets' => '1', 'id' => '0', 'name' => 'probe'];

	foreach (['abc', '%s%s%s%s', '%8.2f', '%8.2lf %s %s', '%8.2lf %8.2lf', '%Y %8.2lf'] as $text) {
		expect(template_form_probe('gprint', $preset + ['gprint_text' => $text])['errors'])->toBe(['gprint_text']);
	}

	foreach (['%8.2lf %s', '%8.0lf', '%-8.2le%S', '100%% %6.2lf', '%Y-%m-%d', '%Y-%m-%d %H:%M:%S', '%d days'] as $text) {
		expect(template_form_probe('gprint', $preset + ['gprint_text' => $text])['calls'])->toContain('sql_save:graph_templates_gprint');
	}
});

test('a data query xml path must name an existing file in the resource directory', function () {
	$query = ['save_component_snmp_query' => '1', 'id' => '0', 'data_input_id' => '2', 'name' => 'probe', 'description' => ''];

	foreach (['/etc/passwd', '<path_cacti>/resource/nonexist.xml', '<path_cacti>/include/global.php', '<path_cacti>/resource/../include/global.php'] as $path) {
		expect(template_form_probe('data_query', $query + ['xml_path' => $path])['errors'])->toBe(['xml_path']);
	}

	expect(template_form_probe('data_query', $query + ['xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml'])['calls'])
		->toContain('sql_save:snmp_query');
});

test('a cdef custom string is a list of rpn tokens', function () {
	$item = ['save_component_item' => '1', 'id' => '0', 'cdef_id' => '3', 'type' => '6'];

	foreach (['a b', '8;id', '`id`', '<x>', '8,', '1,$(id)'] as $value) {
		expect(template_form_probe('cdef', $item + ['value' => $value])['errors'])->toBe(['value']);
	}

	foreach (['8', '-1', '1024,*', 'CURRENT_DATA_SOURCE,8,*', '|query_ifSpeed|,/', 'PREV(a),UN,0,a,IF', '1.5e3'] as $value) {
		expect(template_form_probe('cdef', $item + ['value' => $value])['calls'])->toContain('sql_save:cdef_items');
	}

	expect(template_form_probe('cdef', ['type' => '4', 'value' => 'a b'] + $item)['calls'])->toContain('sql_save:cdef_items');
});

test('a cdef or vdef item that fails validation comes back as the type that was posted', function () {
	$cdef = template_form_probe('cdef_item_redirect', ['save_component_item' => '1', 'id' => '0', 'cdef_id' => '3', 'type' => '6', 'value' => '8;id']);
	$vdef = template_form_probe('vdef_item_redirect', ['save_component_item' => '1', 'id' => '0', 'vdef_id' => '3', 'type' => '6', 'value' => "a\tb"]);
	$bad  = template_form_probe('vdef_item_redirect', ['save_component_item' => '1', 'id' => '0', 'vdef_id' => '3', 'type' => '9', 'value' => 'x']);
	$list = template_form_probe('vdef_item_redirect', ['save_component_item' => '1', 'id' => '0', 'vdef_id' => '3', 'type' => '6', 'value' => ['x']]);

	expect($cdef['errors'])->toBe(['value'])
		->and($cdef['out']['location'])->toEndWith('&type_select=6')
		->and($cdef['out']['value'])->toBe('8;id')
		->and($vdef['errors'])->toBe(['value'])
		->and($vdef['out']['location'])->toEndWith('&type_select=6')
		->and($vdef['out']['value'])->toBe("a\tb")
		->and($bad['out']['location'])->not->toContain('type_select')
		->and($list['errors'])->toBe(['value'])
		->and($list['out']['value'])->toBe('');
});
