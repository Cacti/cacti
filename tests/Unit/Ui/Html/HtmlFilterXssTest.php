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
 * CactiTableFilter writes its form id and form action into the form tag and
 * into an inline script. FilterActionOutputTest covers the action in the script.
 */

namespace HtmlFilterXssTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function __($text) {
	return $text;
}

function html_start_box(...$arguments) {
}

function html_end_box(...$arguments) {
}

\cacti_fixture_source_block(dirname(__DIR__, 4) . '/lib/html_filter.php', __NAMESPACE__, '/^(class CactiTableFilter \{.*?^\})/ms');

/**
 * Run one of the private output methods of a table filter.
 *
 * @param string $method  The method name
 * @param string $form_id The form id
 * @param string $action  The form action
 *
 * @return string The output
 */
function html_filter_output($method, $form_id, $action) {
	$filter = new CactiTableFilter('Header', $action, $form_id);
	$filter->set_filter_array(array('rows' => array(array('filter' => array('method' => 'timespan')))));

	$level = ob_get_level();
	ob_start();

	try {
		(new \ReflectionMethod($filter, $method))->invoke($filter);
	} finally {
		$output = '';

		while (ob_get_level() > $level) {
			$output = ob_get_clean() . $output;
		}
	}

	return $output;
}

test('form_id and form_action stay inside their attributes', function ($value) {
	$html = html_filter_output('create_filter', $value, $value);

	expect($html)->not->toContain('<b id=injected>')
		->and(preg_match("/<form id='([^']*)' action='([^']*)'>/", $html, $matches))->toBe(1)
		->and(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5))->toBe($value)
		->and(html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5))->toBe($value);
})->with(array(
	'ordinary'      => 'graphs.php',
	'single quote'  => "x' onsubmit='alert(1)",
	'double quote'  => 'x" onsubmit="alert(1)',
	'markup'        => "x'><b id=injected>",
	'not ASCII'     => "r\u{e9}seau",
));

test('form_id stays inside the selector of the script', function () {
	$html = html_filter_output('create_javascript', "x');alert(1);//</script><b id=injected>", 'graphs.php');

	expect($html)->not->toContain("x');alert(1)")
		->and($html)->not->toContain('<b id=injected>')
		->and(substr_count($html, '</script>'))->toBe(1);
});
