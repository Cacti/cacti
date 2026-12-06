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
 * The POST action links carry request values back into the page. The ids are
 * validated as integers before these links are drawn, and the whole URL is
 * escaped, but the value reaching the attribute should be visibly an integer
 * (or a fixed tab name) at the point it is printed.
 */

/**
 * Page files whose POST action links or confirmation URLs repeat request ids.
 *
 * @return array<int, string> Paths relative to the Cacti root.
 */
function post_action_link_files() {
	return array(
		'automation_graph_rules.php',
		'automation_tree_rules.php',
		'data_queries.php',
		'data_sources.php',
		'data_templates.php',
		'lib/html_reports.php',
	);
}

test('request ids in POST action links and confirmation URLs are cast to integers', function () {
	$uncast = array();

	foreach (post_action_link_files() as $file) {
		$lines = file(dirname(__DIR__, 4) . '/' . $file);

		expect($lines)->not->toBeFalse();

		foreach ($lines as $number => $line) {
			if (!preg_match('/data-url=|\'post_url\' =>|form_confirm\(/', $line)) {
				continue;
			}

			/* a prepared statement parameter or a comparison operand is not printed */
			$printed = preg_replace('/array\(get_request_var\(\'[a-z_]+\'\)\)|== get_request_var\(\'[a-z_]+\'\)/', '', $line);

			if (preg_match_all('/(\(int\) )?get_request_var\(\'([a-z_]+)\'\)/', $printed, $matches, PREG_SET_ORDER)) {
				foreach ($matches as $match) {
					if ($match[1] === '') {
						$uncast[] = $file . ':' . ($number + 1) . ' ' . $match[2];
					}
				}
			}
		}
	}

	expect($uncast)->toBe(array());
});

test('the Send Report link carries a tab name from the tab list', function () {
	$reports = file_get_contents(dirname(__DIR__, 4) . '/lib/html_reports.php');

	expect($reports)->not->toBeFalse();

	preg_match('/function reports_tabs\(.*?\n}\n/s', $reports, $function);

	expect($function)->not->toBe(array());

	preg_match('/data-url=.*action=send.*$/m', $function[0], $send);

	expect($send)->not->toBe(array())
		->and($send[0])->not->toContain("get_request_var('tab')")
		->and($send[0])->toContain('$send_tab')
		->and($function[0])->toMatch('/foreach \(array_keys\(\$tabs\) as \$tab_short_name\).*?\$send_tab = \$tab_short_name;/s');
});
