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
 * Prints the hidden fields of the notification receiver action confirmation
 * (managers.php form_actions()) for the selected items given as JSON in
 * argv[1], with the unchanged production block and its original line numbers.
 *
 * Usage: php ManagerSelectedItemsProbe.php '<json list>'
 */

namespace CactiManagerSelectedItemsFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

function get_filter_request_var($name) {
	return '1';
}

$root  = dirname(__DIR__, 3);
$items = json_decode($argv[1] ?? '[]', true, 4, JSON_THROW_ON_ERROR);

\cacti_fixture_source_function($root . '/lib/functions.php', 'sanitize_unserialize_selected_items', __NAMESPACE__);

ob_start();
\cacti_fixture_source_block($root . '/managers.php', __NAMESPACE__, '/(\t\t\tprint "<tr>\n\t\t\t\t<td class=\'saveRow\'>\n\t\t\t\t<input type=\'hidden\' name=\'action\' value=\'actions\'>\n\t\t\t\t<input type=\'hidden\' name=\'action_receivers\' value=\'1\'>.*?<\/tr>";\n)/s', array('selected_items' => $items, 'save_html' => ''));
$html = ob_get_clean();

/* what the browser submits: the attribute value with its entities decoded */
$submitted = null;

if (preg_match("/name='selected_items' value='([^']*)'>/", $html, $match)) {
	$submitted = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

echo json_encode(array(
	'html'      => $html,
	'submitted' => $submitted,
	'received'  => $submitted === null ? null : sanitize_unserialize_selected_items($submitted),
), JSON_THROW_ON_ERROR);
