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
	$GLOBALS['utility_list_search'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/LogViewerPagesProbe.php');
});

test('the SNMP Agent notification log search counts and lists matching entries', function () {
	$events = $GLOBALS['utility_list_search']['snmp_events'];

	expect($events['search'])->toBe([
			'error'    => '',
			'total'    => 2,
			'url'      => 'utilities.php?action=view_snmpagent_events&severity=-1&receiver=-1&filter=linkDown',
			'varbinds' => ['linkDown eth2', 'linkDown eth0'],
		])
		->and($events['receiver']['total'])->toBe(1)
		->and($events['receiver']['varbinds'])->toBe(['linkUp eth1'])
		->and($events['percent']['url'])->toEndWith('&filter=50%25%26x');
});

test('the RRDfile Checker search counts the rows it lists and pages with its filter', function () {
	$res = $GLOBALS['utility_list_search']['rrdcheck'];

	expect($res['device'])->toBe(['error' => '', 'total' => 1, 'url' => '/cacti/rrdcheck.php?filter=switch-b', 'rows' => 1])
		->and($res['message'])->toBe(['error' => '', 'total' => 2, 'url' => '/cacti/rrdcheck.php?filter=stale', 'rows' => 2])
		->and($res['age']['total'])->toBe(0);
});

test('the SNMP receiver Logs tab filters in place and pages back to its edit tab', function () {
	expect($GLOBALS['utility_list_search']['manager_logs'])->toBe([
		'error'   => '',
		'url'     => 'managers.php?action=edit&id=1&tab=logs&filter=a%26b',
		'form_id' => true,
	]);
});

test('an unknown Technical Support tab shows the Summary', function () {
	expect($GLOBALS['utility_list_search']['tech_tab'])->toBe([
		'bogus'    => ['summary', 'summary'],
		'database' => ['database', 'database'],
	]);
});
