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

/*
 * Form saves refuse the values their columns or consumers cannot hold, and
 * edit pages show the right header, each run through the production code in
 * fixtures/Core/FormValidationProbe.php.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function form_validation_probe(string $scenario): array {
	static $cache = array();

	if (!isset($cache[$scenario])) {
		$cache[$scenario] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/FormValidationProbe.php', array($scenario));
	}

	return $cache[$scenario];
}

function form_validation_node(): string {
	foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
		if ($directory !== '' && is_executable($directory . '/node')) {
			return $directory . '/node';
		}
	}

	return '';
}

test('a tree that fails validation is shown again instead of a new tree', function () {
	$res = form_validation_probe('tree_save');

	expect($res['headers'])->toBe(array('Location: tree.php?header=false&action=edit&id=3'))
		->and(implode("\n", $res['warnings']))->not->toContain('tree_id')
		->and($res['saves'])->toBe(array());
});

test('deleting a tree disables the tree rules that target it', function () {
	$res = form_validation_probe('tree_delete');

	expect($res['executes'])->toContain(array("UPDATE automation_tree_rules SET enabled = '' WHERE tree_id IN (?,?)", array('5', '6')))
		->and($res['headers'])->toBe(array('Location: tree.php?header=false'));
});

test('a tree rule whose tree was deleted shows no tree instead of the first one', function () {
	$res = form_validation_probe('tree_rule_edit:tree');

	expect($res['out']['deleted'])->toBe('None')
		->and($res['out']['present'])->toBeNull();
});

test('a device template keeps a known class and adds only existing graph templates and data queries', function () {
	$res = form_validation_probe('host_template');
	$out = $res['out'];

	expect($out['class_bogus']['errors'])->toBe(['class'])
		->and($out['class_bogus']['saves'])->toBe([])
		->and($out['class_linux']['saves'][0]['class'])->toBe('linux');

	foreach (['gt_empty' => 'host_template_no_gt', 'gt_missing' => 'host_template_no_gt', 'dq_empty' => 'host_template_no_dq'] as $case => $message) {
		expect($out[$case]['messages'])->toBe([$message], $case)
			->and($out[$case]['executes'])->toBe(0, $case);
	}

	expect($out['gt_valid']['messages'])->toBe([41])
		->and($out['gt_valid']['executes'])->toBe(1)
		->and($out['dq_valid']['messages'])->toBe([41])
		->and($out['dq_valid']['executes'])->toBe(1);
});

test('syncing a device template says how many devices that are not up were skipped', function () {
	$res = form_validation_probe('host_template');

	expect($res['out']['synced'])->toBe(['30'])
		->and($res['messages'])->toBe(['host_template_sync_skipped'])
		->and($res['headers'])->toContain('Location: host_templates.php?header=false');
});

test('the delete data input field dialog posts back to its method and closes on cancel', function () {
	$out = form_validation_probe('field_remove_confirm')['out'];

	expect($out['form_action'])->toBe('data_input.php?action=edit&id=63')
		->and($out['html'])->toMatch("/\\\$\\('#cancel'\\)\\.on\\('click', function\\(\\) \\{\\s*\\\$\\('#cdialog'\\)\\.dialog\\('close'\\);/");
});

test('a graph item that fails validation is edited again, not the item whose id is the graph template id', function () {
	$template = form_validation_probe('gt_item:error');
	$graph    = form_validation_probe('graph_item:error');
	$input    = form_validation_probe('gt_input:error');

	expect($template['headers'])->toBe(['Location: graph_templates_items.php?header=false&action=item_edit&id=11522&graph_template_id=380'])
		->and($template['saves'])->toBe([])
		->and($graph['headers'])->toBe(['Location: graphs_items.php?header=false&action=item_edit&id=5&local_graph_id=9'])
		->and($graph['saves'])->toBe([])
		->and($input['headers'])->toBe(['Location: graph_templates_inputs.php?header=false&action=input_edit&id=1001&graph_template_id=380'])
		->and($input['saves'])->toBe([]);
});

test('a graph template item of another graph template is not overwritten', function () {
	$res = form_validation_probe('gt_item:mismatch');

	expect($res['messages'])->toBe(['graph_item_template_mismatch'])
		->and($res['saves'])->toBe([])
		->and($res['headers'])->toBe(['Location: graph_templates.php?header=false&action=template_edit&id=0']);
});

test('the legend item types only add new graph items', function () {
	foreach (['gt_item:legend' => 'graph_templates_items.php?header=false&action=item_edit&id=11522&graph_template_id=380',
		'graph_item:legend' => 'graphs_items.php?header=false&action=item_edit&id=5&local_graph_id=9'] as $scenario => $location) {
		$res = form_validation_probe($scenario);

		expect($res['messages'])->toBe(['graph_item_legend_existing'], $scenario)
			->and($res['errors'])->toBe(['graph_type_id'], $scenario)
			->and($res['saves'])->toBe([], $scenario)
			->and($res['headers'])->toBe(['Location: ' . $location], $scenario);
	}

	$new = form_validation_probe('gt_item:new_legend');

	expect(array_column(array_column($new['saves'], 'save'), 'text_format'))->toBe(['Cur:', 'Avg:', 'Max:'])
		->and(array_unique(array_column(array_column($new['saves'], 'save'), 'id')))->toBe(['0']);

	$edit = form_validation_probe('gt_item_edit')['out'];

	expect($edit['existing'])->toBe([4])
		->and($edit['new'])->toBe([4, 10, 15]);
});

test('an object that came into use after the list was drawn is not deleted', function (string $page, string $message, string $deleted) {
	$res = form_validation_probe('in_use:' . $page);

	$deletes = array_values(array_filter($res['executes'], fn ($execute) => str_starts_with($execute[0], 'DELETE FROM')));

	expect($res['messages'])->toBe([$message]);

	if ($deleted == 'removed') {
		expect($res['out']['removed'])->toBe(['2'])
			->and($deletes)->toBe([]);
	} else {
		expect($deletes[0])->toBe([$deleted, ['2']]);
	}
})->with([
	'gprint preset'       => ['gprint', 'gprint_in_use', 'DELETE FROM graph_templates_gprint WHERE id IN (?)'],
	'data source profile' => ['profile', 'profile_in_use', 'DELETE FROM data_source_profiles WHERE id IN (?)'],
	'vdef'                => ['vdef', 'vdef_in_use', 'DELETE FROM vdef WHERE id IN (?)'],
	'data input method'   => ['input', 'data_input_in_use', 'removed'],
	'data query'          => ['query', 'data_query_in_use', 'removed'],
]);

test('changing the sort type of a tree sorts the whole tree from its root level', function () {
	$res = form_validation_probe('tree_save:sort');

	expect($res['out']['sorted'])->toBe(array(array(0, 7)))
		->and($res['headers'])->toBe(array('Location: tree.php?header=false&action=edit&id=7'));
});

test('a tree branch cannot be renamed to nothing or to a sibling name', function () {
	$res = form_validation_probe('tree_rename');

	expect($res['out']['blank'])->toBe(array('id' => 'tbranch:11', 'result' => 'false', 'text' => 'Network'))
		->and($res['out']['sibling'])->toBe(array('id' => 'tbranch:11', 'result' => 'false', 'text' => 'Network'))
		->and($res['out']['cousin']['result'])->toBe('false')
		->and($res['out']['self']['result'])->toBe('true')
		->and($res['out']['fresh']['result'])->toBe('true')
		->and(array_column(array_column($res['executes'], 1), 0))->toBe(array('Network', 'Routers'));
});

test('an automation SNMPv3 option checks the passphrase confirmations and lengths', function () {
	$out = form_validation_probe('snmp_item')['out'];

	foreach (array('auth_mismatch' => array(14, 'snmp_password'), 'auth_short' => array(32, 'snmp_password'),
		'priv_mismatch' => array(13, 'snmp_priv_passphrase'), 'priv_short' => array('snmp_priv_length', 'snmp_priv_passphrase')) as $case => $expected) {
		expect($out[$case]['saved'])->toBe(0, $case)
			->and($out[$case]['messages'])->toBe(array($expected[0]), $case)
			->and($out[$case]['errors'])->toBe(array($expected[1]), $case)
			->and($out[$case]['header'])->toBe('Location: automation_snmp.php?header=false&action=item_edit&id=2&item_id=4', $case);
	}

	foreach (array('no_auth', 'v2', 'valid') as $case) {
		expect($out[$case]['saved'])->toBe(1, $case);
	}
});

test('color and color template names are stored as typed', function () {
	expect(form_validation_probe('color:raw')['saves'][0]['save']['name'])->toBe('Gold <b>&"')
		->and(form_validation_probe('color:template')['saves'][0]['save']['name'])->toBe('Warm <b>&"')
		->and(form_validation_probe('color:blank')['saves'][0]['save']['name'])->toBe('');
});

test('the data collector and color template item pages carry their own headers', function () {
	expect(form_validation_probe('headers')['out'])->toBe(array(
		'poller_edit'     => 'Data Collector [edit: Main Poller]',
		'poller_new'      => 'Data Collector [new]',
		'color_item_edit' => 'Color Template Items [edit: Warm]',
		'color_item_new'  => 'Color Template Items [new: Warm]',
	));
});

test('the report item device template list offers None once', function () {
	expect(form_validation_probe('report_dropdown')['out']['options'])->toBe(array('Any', 'None', 'Linux'));
});

test('a report with an unusable address, time or count is refused', function (string $case, string $field) {
	$res = form_validation_probe('report_save:' . $case);

	expect($res['saves'])->toBe(array())
		->and($res['errors'])->toBe(array($field));
})->with(array(
	array('bad_to', 'email'),
	array('bad_name_to', 'email'),
	array('spaced_to', 'email'),
	array('bad_from', 'from_email'),
	array('two_from', 'from_email'),
	array('bad_bcc', 'bcc'),
	array('garbage_time', 'mailtime'),
	array('blank_time', 'mailtime'),
	array('count_zero', 'count'),
	array('intrvl_zero', 'intrvl'),
	array('intrvl_other', 'intrvl'),
));

test('a report with mailable addresses saves', function () {
	$res = form_validation_probe('report_save:valid');

	expect($res['errors'])->toBe(array())
		->and($res['saves'][0]['save']['email'])->toBe('ops@example.com, Bob <bob@example.com>, root');
});

test('a report item needs the graph, device or text its type shows', function (string $case, string $field) {
	$res = form_validation_probe('report_item:' . $case);

	expect($res['saves'])->toBe(array())
		->and($res['errors'])->toBe(array($field));
})->with(array(
	array('graph_none', 'local_graph_id'),
	array('host_none', 'host_id'),
	array('host_any', 'host_id'),
	array('text_blank', 'item_text'),
));

test('complete report items save', function (string $case) {
	expect(form_validation_probe('report_item:' . $case)['saves'][0]['table'])->toBe('reports_items');
})->with(array('graph_ok', 'host_ok', 'text_ok', 'tree_ok'));

test('a tree rule needs a name', function () {
	expect(form_validation_probe('tree_rule')['out'])->toBe(array('blank' => 0, 'named' => 1));
});

test('a new tree rule keeps its name as typed on the second step', function () {
	expect(form_validation_probe('tree_rule_edit')['out']['name'])->toBe('Linux <b>&"Hosts"');
});

test('a discovery network needs a readable start time and real DNS servers', function () {
	$out = form_validation_probe('network')['out'];

	expect($out['garbage_start'])->toBe(array('saved' => 0, 'errors' => array('start_at')))
		->and($out['bad_dns'])->toBe(array('saved' => 0, 'errors' => array('dns_servers')))
		->and($out['bad_dns_list'])->toBe(array('saved' => 0, 'errors' => array('dns_servers')))
		->and($out['no_dns']['saved'])->toBe(1)
		->and($out['valid']['saved'])->toBe(1);
});

test('a site keeps its coordinates on the globe and its zoom within 0 to 23', function () {
	$out = form_validation_probe('sites')['out'];

	expect($out['latitude'])->toBe(array('saved' => 0, 'errors' => array('latitude')))
		->and($out['longitude'])->toBe(array('saved' => 0, 'errors' => array('longitude')))
		->and($out['zoom'])->toBe(array('saved' => 0, 'errors' => array('zoom')))
		->and($out['edge']['saved'])->toBe(1)
		->and($out['blank']['saved'])->toBe(1)
		->and($out['valid']['saved'])->toBe(1);
});

test('an aggregate template that fails validation reports it once', function () {
	$res = form_validation_probe('aggregate');

	expect($res['messages'])->toBe(array(3))
		->and($res['errors'])->toBe(array('name'));
});

test('device numbers outside their range are refused instead of clamped', function () {
	$out = form_validation_probe('device')['out'];

	foreach (array('snmp_port_high' => 'snmp_port', 'snmp_port_zero' => 'snmp_port', 'snmp_timeout_high' => 'snmp_timeout',
		'snmp_timeout_zero' => 'snmp_timeout', 'ping_port_high' => 'ping_port', 'ping_retries_high' => 'ping_retries',
		'ping_timeout_high' => 'ping_timeout') as $case => $field) {
		expect($out[$case])->toBe(array('saved' => 0, 'errors' => array($field)), $case);
	}

	foreach (array('no_snmp_zero', 'ping_blank', 'edges', 'valid') as $case) {
		expect($out[$case]['saved'])->toBe(1, $case);
	}
});

test('an SNMPv3 device with a pass phrase net-snmp cannot use is refused', function () {
	$out = form_validation_probe('device')['out'];

	expect($out['v3_priv_short'])->toBe(array('saved' => 0, 'errors' => array('snmp_priv_passphrase'), 'messages' => array('snmp_priv_length')))
		->and($out['v3_auth_short'])->toBe(array('saved' => 0, 'errors' => array('snmp_password'), 'messages' => array(32)));

	/* 8 characters is enough, and an empty privacy pass phrase or the [None] protocol means no privacy */
	foreach (array('v3_valid', 'v3_priv_eight', 'v3_priv_empty', 'v3_priv_none') as $case) {
		expect($out[$case])->toBe(array('saved' => 1, 'errors' => array(), 'messages' => array()), $case);
	}
});

test('the notification receiver form offers only what it saves', function () {
	$fields = form_validation_probe('global_form')['out']['manager_fields'];

	expect($fields)->toContain('snmp_port')
		->and($fields)->not->toContain('snmp_context')
		->and($fields)->not->toContain('snmp_timeout');
});

test('form fields allow no more characters than their columns hold', function () {
	$lengths = form_validation_probe('global_form')['out']['lengths'];
	$schema  = file_get_contents(dirname(__DIR__, 4) . '/cacti.sql');
	$tables  = array(
		'fields_data_input_edit'    => 'data_input',
		'struct_data_source_item'   => 'data_template_rrd',
		'struct_graph'              => 'graph_templates_graph',
		'struct_graph_item'         => 'graph_templates_item',
		'fields_host_template_edit' => 'host_template',
		'fields_manager_edit'       => 'snmpagent_managers',
		'struct_aggregate'          => 'aggregate_graphs',
		'struct_aggregate_graph'    => 'aggregate_graphs',
		'struct_aggregate_template' => 'aggregate_graph_templates',
	);
	$compared = 0;

	foreach ($tables as $variable => $table) {
		expect(preg_match('/CREATE TABLE `?' . $table . '`? \((.*?)\n\)/s', $schema, $match))->toBe(1, $table);
		preg_match_all('/^\s*`?(\w+)`?\s+(?:var)?char\((\d+)\)/m', $match[1], $columns, PREG_SET_ORDER);
		$sizes = array_column($columns, 2, 1);

		foreach ($lengths[$variable] as $field => $max_length) {
			$column = preg_replace('/^aggregate_/', '', $field);

			if (isset($sizes[$column])) {
				expect($max_length)->toBeLessThanOrEqual((int) $sizes[$column], "$variable.$field");
				$compared++;
			}
		}
	}

	expect($compared)->toBeGreaterThan(25);
});

test('the TCP Ping Closed method shows the ping port on the device and network forms', function (string $file) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);

	expect(preg_match('/\tfunction setPing\(\) \{.*?\n\t\}\n/s', $source, $match))->toBe(1);

	$script = 'var state = {"#availability_method": "3", "#ping_method": "5"}, shown = {};'
		. 'function $(s) { return { hasClass: function () { return false; }, val: function () { return state[s]; },'
		. ' show: function () { shown[s] = true; return this; }, hide: function () { shown[s] = false; return this; } }; }'
		. $match[0] . 'setPing(); process.stdout.write(JSON.stringify(shown["#row_ping_port"]));';

	$pipes   = array();
	$process = proc_open(array(form_validation_node(), '-e', $script), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$output  = stream_get_contents($pipes[1]);

	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($process);

	expect($output)->toBe('true');
})->with(array('host.php', 'automation_networks.php'))->skip(form_validation_node() === '', 'node is not installed');

test('the graph item editor draws an item id that does not exist or belongs to another graph as a new item without a warning', function () {
	$res = form_validation_probe('graph_item_edit');

	expect($res['warnings'])->toBe([])
		->and($res['out']['existing'])->toContain('WHERE (h.id=3) OR (dtr.id=21)')
		->and($res['out']['missing'])->toContain('WHERE h.id=3 ORDER BY name')
		->and($res['out']['other_graph'])->toContain('WHERE h.id=3 ORDER BY name');
});

test('New Graphs draws no fields for a posted graph template or data query graph that does not exist', function () {
	$out = form_validation_probe('new_graphs_custom')['out'];

	expect($out['template'])->toBe(['drawn' => ['graph 40', 'items 40'], 'warnings' => 0])
		->and($out['query_graph'])->toBe(['drawn' => ['graph 40', 'items 40'], 'warnings' => 0])
		->and($out['missing_template'])->toBe(['drawn' => [], 'warnings' => 0])
		->and($out['missing_graph'])->toBe(['drawn' => [], 'warnings' => 0]);
});
