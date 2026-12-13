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
 * form_continue_confirmation() renders an 'extra' textbox's 'width' as the
 * input's maxlength.  The Duplicate dialogs' name and title format inputs
 * were given 'width' => 25, so a name such as 'udp/net - udp In Datagrams'
 * could not be typed.  1.2.x allowed 255 characters in all of them.
 */

function duplicateFormatTextboxes() : array {
	$root  = dirname(__DIR__, 3);
	$files = array_merge(glob($root . '/*.php'), [$root . '/lib/html_reports.php']);
	$found = [];

	foreach ($files as $file) {
		$source = file_get_contents($file);

		preg_match_all("/'(\w+)'\s*=>\s*\[([^\[\]]*'method'\s*=>\s*'textbox'[^\[\]]*)\]/", $source, $matches, PREG_SET_ORDER);

		foreach ($matches as [, $name, $body]) {
			// format inputs default to a placeholder such as '<template_title> (1)'
			if (preg_match("/'default'\s*=>\s*'<\w+>/", $body)) {
				preg_match("/'width'\s*=>\s*(\d+)/", $body, $width);

				$found[basename($file) . ':' . $name] = isset($width[1]) ? (int) $width[1] : null;
			}
		}
	}

	return $found;
}

test('duplicate dialogs accept names as long as 1.2.x did', function () {
	$fields = duplicateFormatTextboxes();

	expect($fields)->toHaveKeys([
		'data_templates.php:title_format',
		'graph_templates.php:title_format',
		'host_templates.php:title_format',
		'cdef.php:title_format',
		'vdef.php:title_format',
		'automation_graph_rules.php:name_format',
		'automation_tree_rules.php:name_format',
	]);

	foreach ($fields as $field => $width) {
		expect($width)->toBeGreaterThanOrEqual(255, $field . ' must allow at least 255 characters');
	}
});
