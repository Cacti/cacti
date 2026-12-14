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

beforeAll(function () {
	$GLOBALS['ui_regression_guards'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/UiRegressionGuardsProbe.php');
	$GLOBALS['ui_automation_lists']  = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AutomationMatchingDisplayProbe.php');
});

test('automation matching lists sort to their own page once and escape the graph template name once', function () {
	$res = $GLOBALS['ui_automation_lists'];

	expect($res['hosts']['sort_urls'])->toBe(['automation_graph_rules.php?action=edit&id=4&paged=2'])
		->and($res['hosts']['form_end'])->toBe(0)
		->and($res['graphs']['sort_urls'])->toBe(['automation_graph_rules.php?action=edit&id=5&page=3'])
		->and($res['graphs']['form_end'])->toBe(0)
		->and($res['graphs']['cells'][6])->toBe('In &amp; Out')
		->and($res['graphs']['cells'][13])->toBe('<em>None</em>')
		->and($res['trees']['sort_urls'])->toBe(['automation_tree_rules.php?action=item_edit&id=6&page=1']);
});

test('graph templates are compatible only when they graph the same data templates by resolvable names', function () {
	$res = $GLOBALS['ui_regression_guards'];

	// 1 matches, 2 graphs a subset, 5 differs only in case; 3 graphs another
	// data template, 4 mixes both and 6 has a blank data source name; 106 has
	// value under two data templates so neither 7 nor 8 can bind it by name,
	// and 108 has two value data sources of data template 30
	expect($res['compatible']['100'])->toBe([1, 2, 5])
		->and($res['compatible']['101'])->toBe([3])
		->and($res['compatible']['102'])->toBe([])
		->and($res['compatible']['103'])->toBeFalse()
		->and($res['compatible']['106'])->toBe([])
		->and($res['compatible']['107'])->toBe([7])
		->and($res['compatible']['108'])->toBe([]);
});

test('the change graph template list is the intersection over the selection and keeps the editor current template', function () {
	$offers = $GLOBALS['ui_regression_guards']['offers'];

	expect($offers['editor'])->toBe([1, 2, 5])
		->and($offers['bulk_same'])->toBe([1, 2, 5])
		->and($offers['bulk_mixed'])->toBe([])
		->and($offers['manual_editor'])->toBe([1])
		->and($offers['manual_bulk'])->toBe([])
		->and($offers['empty_editor'])->toBe([1, 2, 3, 4, 5, 6, 7, 8])
		// output type 90 uses Graph Template 1 but belongs to another Data Query
		->and($offers['data_query_editor'])->toBe(['1_70'])
		->and($offers['queries_a_b'])->toBe([])
		->and($offers['queries_b_a'])->toBe([]);
});

test('a graph template change that does not fit every selected graph is refused before any graph changes', function () {
	$refused = $GLOBALS['ui_regression_guards']['refused'];

	// 104 belongs to Data Query 7 and graphs in/out, 105 to Data Query 8 and graphs proc
	expect($refused['query_a_output_a_b'])->toBe([105])
		->and($refused['query_a_output_b_a'])->toBe([105])
		->and($refused['query_b_output_a_b'])->toBe([104])
		->and($refused['query_b_output_b_a'])->toBe([104])
		->and($refused['query_a_alone'])->toBe([])
		->and($refused['plain_mixed'])->toBe([101])
		->and($refused['plain_same'])->toBe([]);
});

test('spike kill statistics print an archive holding only NaN samples instead of failing', function () {
	foreach ($GLOBALS['ui_regression_guards']['spike'] as $output) {
		expect($output)->not->toStartWith('EXCEPTION')
			->and($output)->toContain('N/A')
			->and($output)->toContain('2.50e+6');
	}
});

test('paging links add one separator to a url that already ends with one', function () {
	$paging = $GLOBALS['ui_regression_guards']['paging'];

	expect($paging['query'])->toContain("data-url='automation_graph_rules.php?action=edit&amp;id=1&amp;paged=1'")
		->and($paging['query'])->not->toContain('&amp;&amp;')
		->and($paging['bare'])->toContain("data-url='host.php?page=1'");
});

test('a rejected data source profile keeps the current default and any x files factor from 0 to 1 saves', function () {
	$profiles = $GLOBALS['ui_regression_guards']['profiles'];

	foreach (['rejected', 'text'] as $case) {
		expect(implode("\n", $profiles[$case]))->not->toContain('UPDATE data_source_profiles')
			->and($profiles[$case])->not->toContain('sql_save:data_source_profiles');
	}

	expect($profiles['scientific'])->toContain('sql_save:data_source_profiles')
		->and(array_search('sql_save:data_source_profiles', $profiles['scientific'], true))
		->toBeGreaterThan(array_search('db_execute:UPDATE data_source_profiles SET `default` = ""', $profiles['scientific'], true));
});

test('an ldap domain is validated before anything is saved', function () {
	$domains = $GLOBALS['ui_regression_guards']['domains'];

	expect(end($domains['bad_port']))->toBe('raise_message:3')
		->and($domains['bad_port'])->not->toContain('sql_save:user_domains')
		->and($domains['good_port'])->toContain('sql_save:user_domains')
		->and($domains['good_port'])->toContain('sql_save:user_domains_ldap');
});

test('a realm listed under several roles is drawn once on the permissions tab', function () {
	$checkboxes = array_values(array_filter($GLOBALS['ui_regression_guards']['realms'], fn($call) => str_starts_with($call, 'checkbox:')));

	expect($checkboxes)->toBe(['checkbox:section7', 'checkbox:section8', 'checkbox:section10']);
});

test('the color template color removal confirmation names the template and closes its markup', function () {
	$html = $GLOBALS['ui_regression_guards']['color'];

	expect($html)->toContain("Color Template Name: 'Probe Template'")
		->and($html)->toContain('<strong>FF0000</strong></p>');
});

test('user group settings validate the group id before saving each setting', function () {
	$calls = $GLOBALS['ui_regression_guards']['groups'];
	$save  = 'db_execute_prepared:REPLACE INTO settings_user_group (group_id, name, value) VALUES (?, ?, ?)';

	expect($calls[0])->toBe('validate:id')
		->and(array_count_values($calls)[$save])->toBe(2)
		->and($calls)->toContain('reset_group_perms:5');
});

test('duplicate forms prefill the placeholder token the duplicate code replaces, never a translated one', function (string $file, string $field, string $token) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);

	expect($source)->toContain("form_text_box('" . $field . "', '" . $token)
		->and($source)->not->toMatch("/form_text_box\\('" . $field . "', '?<'? ?\\.? ?__\\(/");
})->with([
	'data templates'   => ['data_templates.php', 'title_format', '<template_title> (1)'],
	'graph rules'      => ['automation_graph_rules.php', 'name_format', '<rule_name> (1)'],
	'tree rules'       => ['automation_tree_rules.php', 'name_format', '<rule_name> (1)'],
	'snmp options'     => ['automation_snmp.php', 'name_format', '<name> (1)'],
	'graph duplicate'  => ['graphs.php', 'title_format', '<graph_title> (1)'],
	'graph to template' => ['graphs.php', 'title_format', "<graph_title> ' . __('Template')"],
]);
