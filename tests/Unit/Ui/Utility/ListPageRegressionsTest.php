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
	$GLOBALS['list_page_regressions'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ListPageRegressionsProbe.php');
});

test('a page past the last one is drawn as the last page and asks for its rows', function () {
	$nav = $GLOBALS['list_page_regressions']['nav'];

	expect($nav['past_last'])->toContain('91 to 92 of 92')
		->and($nav['past_last'])->toContain("class='navBarNavigationRestore' hidden data-url='host.php?filter=ab&amp;page=4' data-return='main'")
		->and($nav['all_on_one'])->toContain('All 3 Trees')
		->and($nav['all_on_one'])->toContain("data-url='tree.php?page=1'")
		->and($nav['in_range'])->toContain('31 to 60 of 92')
		->and($nav['in_range'])->not->toContain('navBarNavigationRestore')
		->and($nav['empty'])->toContain('No Trees Found')
		->and($nav['empty'])->not->toContain('navBarNavigationRestore');
});

test('every list page keeps a search with URL characters in its paging links', function () {
	foreach ($GLOBALS['list_page_regressions']['paging'] as $page => $filter) {
		expect($filter)->toBe('r2L%dev&x#y+z', $page);
	}
});

test('host names that are not addresses are sorted by name in both directions', function () {
	expect($GLOBALS['list_page_regressions']['sort'])->toBe([
		'ASC'    => ['alpha', 'mid', 'vrlchost01', '10.0.0.2', '10.0.0.10'],
		'DESC'   => ['10.0.0.10', '10.0.0.2', 'vrlchost01', 'mid', 'alpha'],
		'column' => '`h`.`description` DESC',
	]);
});

test('an RLIKE search with characters the query would drop is refused with a message, a log search keeps them', function () {
	expect($GLOBALS['list_page_regressions']['regex'])->toBe([
		'rlike' => ['value' => '', 'told' => true],
		'log'   => ['value' => 'Adams NAS - C(PU|ontext)', 'told' => false],
	]);

	foreach ($GLOBALS['list_page_regressions']['rlike_filters'] as $page => $rlike) {
		expect($rlike)->toBeTrue($page);
	}
});

test('a text box turns autocomplete off with a valid attribute', function () {
	expect($GLOBALS['list_page_regressions']['text_box'])->toStartWith("<input type='text' autocomplete=\"off\" class=");
});

test('the empty list row spans every header column', function () {
	foreach ($GLOBALS['list_page_regressions']['colspan'] as $page => $columns) {
		expect($columns['row'])->toBe($columns['header'], $page);
	}
});

test('the Change Graph Template action follows a requested or stored template filter', function () {
	expect($GLOBALS['list_page_regressions']['template_action'])->toBe([
		'requested' => true,
		'stored'    => true,
		'all'       => false,
		'cleared'   => false,
		'none'      => false,
	]);
});

test('an unpublished tree is saved with an empty enabled value', function () {
	expect($GLOBALS['list_page_regressions']['tree'])->toBe([
		'save_true'   => 'on',
		'save_false'  => '',
		'unpublished' => ['', ''],
	]);
});

test('the users Group filter lists the group names', function () {
	expect($GLOBALS['list_page_regressions']['groups'])->toBe([6 => 'New Group 1', 7 => 'Operators', 5 => 'r2L_group1']);
});

test('the Place Device on Report confirmation names the selected Devices', function () {
	expect($GLOBALS['list_page_regressions']['report_confirm'])->toContain("add the selected Devices to the Report below.");
});

test('the SNMP Options list counts and sorts the networks and items of each option once', function () {
	expect($GLOBALS['list_page_regressions']['snmp_groups'])->toBe([
		['id' => 1, 'networks' => 2, 'totals' => 3, 'v1entries' => 0, 'v2entries' => 2, 'v3entries' => 1],
		['id' => 2, 'networks' => 1, 'totals' => 1, 'v1entries' => 1, 'v2entries' => 0, 'v3entries' => 0],
		['id' => 3, 'networks' => 0, 'totals' => 0, 'v1entries' => 0, 'v2entries' => 0, 'v3entries' => 0],
	]);
});