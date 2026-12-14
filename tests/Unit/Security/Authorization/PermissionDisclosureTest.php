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
 * The graph pages must not name a graph, device, tree or tree item the user
 * may not view: not in the page title, the breadcrumb, the Device filter or
 * the tree search. tests/fixtures/Core/PermissionDisclosureProbe.php runs the
 * unchanged code for a user who may view graph 7, device 2 and tree 4.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function permission_disclosure_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/PermissionDisclosureProbe.php', array(json_encode($scenario)));
}

test('graph_view.php tells a user without any graph view so instead of showing a blank page', function () {
	expect(permission_disclosure_probe(array('mode' => 'no_view')))->toMatchArray(array(
		'output' => "<font class='txtErrorTextBox'>YOU DO NOT HAVE RIGHTS FOR ANY GRAPH VIEW</font>",
		'events' => array('top_graph_header', 'bottom_footer'),
	));
});
