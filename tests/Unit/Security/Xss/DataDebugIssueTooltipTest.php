<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace DataDebugIssueTooltipTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function form_selectable_cell($contents, $id, $width = '', $style = '') {
	$GLOBALS['issue_tooltip_cell'] = $contents;
}

function __esc($text) {
	return $text;
}

// Build the Issues cell of one list row with the page's own lines.
function issues_cell(string $issue): string {
	$page  = dirname(__DIR__, 4) . '/data_debug.php';
	$check = array('issue' => $issue, 'local_data_id' => 1);
	$vars  = \cacti_fixture_source_block($page, __NAMESPACE__,
		'~\n\t+(if \(isset\(\$check\[\'issue\'\]\).*?\$issue_title = [^\n]+\n)~s',
		array('check' => $check)
	);

	\cacti_fixture_source_block($page, __NAMESPACE__,
		'~\n\t+(form_selectable_cell\(\'<span class=\\\\\'linkEditMain cactiTooltipHint[^\n]+\n)~',
		array('check' => $check, 'issue_title' => $vars['issue_title'], 'iline' => $vars['iline'])
	);

	return $GLOBALS['issue_tooltip_cell'];
}

test('each issue line is shown as text in the Issues tooltip', function () {
	$lines = array(
		'Data Source returned Bad Results for <b>in</b>',
		'Owner: a&b "c" \'d\' `e`',
		'Stored as &lt;i&gt; text',
	);

	preg_match('/title="([^"]*)"/', issues_cell(implode("\n", $lines)), $match);

	// The browser decodes the attribute once, and the tooltip then renders that as HTML.
	$markup = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
	$parts  = explode('<br/>', $markup);
	$shown  = array();

	foreach ($parts as $part) {
		expect($part)->not->toContain('<');
		$shown[] = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	expect($shown)->toBe($lines);
});
