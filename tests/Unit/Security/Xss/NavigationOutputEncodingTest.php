<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('external link titles are escaped by the real navigation renderer', function () {
	global $database_sessions, $database_hostname, $database_port, $database_default, $navigation;

	$session       = "$database_hostname:$database_port:$database_default";
	$priorDatabase = $database_sessions[$session] ?? null;
	$priorNav      = $navigation;
	$priorServer   = $_SERVER;
	$priorRequest  = $_REQUEST;
	$conn          = new FakeMySQLPDO();

	$conn->exec('CREATE TABLE external_links (id INTEGER PRIMARY KEY, title TEXT, style TEXT)');
	$conn->exec("INSERT INTO external_links (id, title, style) VALUES (7, '<img src=x onerror=alert(1)>', 'TAB')");

	$database_sessions[$session] = $conn;
	$navigation                  = [
		'link.php:' => [
			'mapping' => '',
			'title'   => '',
			'level'   => 0,
			'url'     => '',
		],
	];
	$_SERVER['SCRIPT_NAME']  = '/link.php';
	$_SERVER['REQUEST_URI']  = '/link.php?id=7';
	$_REQUEST                = [];

	try {
		$output = draw_navigation_text();

		expect($output)->toContain('&lt;img src=x onerror=alert(1)&gt;')
			->and($output)->not->toContain('<img src=x');
	} finally {
		$navigation = $priorNav;
		$_SERVER    = $priorServer;
		$_REQUEST   = $priorRequest;

		if ($priorDatabase === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $priorDatabase;
		}
	}
});

test('tree data query indexes are escaped at their output boundary', function () {
	$probe            = dirname(__DIR__, 3) . '/fixtures/tree_device_template_aggregate_probe.php';
	$panes            = cacti_test_isolated_probe($probe, ['index_label']);
	[$title, $filter] = $panes['dqi:6:Port <A> &amp; "B"'];

	expect($title)->toContain('Index Port &lt;A&gt; &amp;amp; &quot;B&quot; of query 6')
		->and($filter)->toContain('Port <A> &amp; "B"')
		->and($panes['dqi:6:0'][0])->toContain('Index 0 of query 6');
});
