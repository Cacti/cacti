<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('a graph list without device columns marks the graphs of disabled devices', function () : void {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/GraphAreaDisabledDevice.php'))->toBe([
		'marks' => [
			'html_graph_area'           => ['true', 'false', 'false'],
			'html_graph_thumbnail_area' => ['true', 'false', 'false'],
		],
		'warnings' => [],
	]);
});
