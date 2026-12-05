<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regressions #9266, #9268 and #9270 on 1.2.x. #9265 and #9269 have executable tests
 * in LockedUserLoginTest and DeviceDeleteOrphanDataSourcesTest.
 */

$root = dirname(__DIR__, 3 + 1);

function regression_9265_source($root, $file) {
	$source = file_get_contents($root . '/' . $file);
	expect($source)->not->toBeFalse();

	return $source;
}

test('#9268 the selected ranges are collected as a list', function () use ($root) {
	$source = regression_9265_source($root, 'automation_networks.php');

	expect($source)->toContain('$networks_array[] = $matches[1];')
		->not->toContain('$networks_array[$i]');

	// replay the collection loop with a csrf token ahead of the checkboxes
	$post = array('__csrf_magic' => 'x', 'chk_28' => 'on', 'drp_action' => '2', 'chk_30' => 'on');
	$out  = array();

	foreach ($post as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			$out[] = $matches[1];
		}
	}

	expect(array_is_list($out))->toBeTrue()->and($out)->toBe(array('28', '30'));
});

test('#9266 refused report actions go to the reports page of this branch', function () use ($root) {
	$source = regression_9265_source($root, 'lib/html_reports.php');

	expect($source)->not->toContain("header('Location: reports.php');");
	expect(substr_count($source, "header('Location: ' . get_reports_page());"))->toBeGreaterThanOrEqual(2);
	expect(file_exists($root . '/reports.php'))->toBeFalse();
});

test('#9270 the browser export prints the exact XML', function () use ($root) {
	$source = regression_9265_source($root, 'templates_export.php');

	expect($source)->toContain("htmlspecialchars(\$xml_data, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8', true)");

	$xml = '<path>&lt;path_cacti&gt;</path>';
	$out = htmlspecialchars($xml, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8', true);

	expect(html_entity_decode($out, ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($xml);
});
