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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/lib/html_tree.php';

test('the tree editor keeps the literal filter text and its form target', function (string $type, string $id, string $field, string $form) : void {
	$original = $_REQUEST;
	$value    = "West &amp; 'South' <North>";
	$_REQUEST[$field] = $value;

	ob_start();
	try {
		tree_edit_item_column($type, $id, $field, 'Available', 'Name', static fn () => print 'sample item');
		$html = ob_get_contents();
	} finally {
		ob_end_clean();
		$_REQUEST = $original;
	}

	$doc = new DOMDocument();
	$doc->loadHTML('<table><tr><td>' . $html . '</td></tr></table>');
	$input = $doc->getElementById($field);

	expect($input)->toBeInstanceOf(DOMElement::class)
		->and($input->getAttribute('name'))->toBe($field)
		->and($input->getAttribute('value'))->toBe($value)
		->and($doc->getElementById('form_tree_' . $form)->getAttribute('action'))->toBe('tree.php')
		->and(trim($doc->getElementById($id)->textContent))->toBe('sample item');
})->with([
	'sites'   => ['Site', 'sites', 'sfilter', 'sites'],
	'devices' => ['Device', 'hosts', 'hfilter', 'devices'],
	'graphs'  => ['Graph', 'graphs', 'gfilter', 'graphs'],
]);
