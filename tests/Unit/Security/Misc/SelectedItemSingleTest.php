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
 * Issue #9218: the confirmation form of a bulk action posts selected_items as
 * a serialized list, but the Copy branch of user_admin.php validated it as a
 * plain integer, so copying a user always ended in a validation error.
 */

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 4) . '/include/global.php';

test('the id of the single selected item is read from the posted list (#9218)', function () {
	expect(sanitize_unserialize_selected_item(serialize(['1031'])))->toBe(1031)
		->and(sanitize_unserialize_selected_item('a:1:{i:0;s:4:"1031";}'))->toBe(1031)
		->and(sanitize_unserialize_selected_item(serialize([7])))->toBe(7);
});

test('a copy needs exactly one numeric selected item', function () {
	expect(sanitize_unserialize_selected_item(serialize(['1', '2'])))->toBeFalse()
		->and(sanitize_unserialize_selected_item(serialize([])))->toBeFalse()
		->and(sanitize_unserialize_selected_item(serialize([''])))->toBeFalse()
		->and(sanitize_unserialize_selected_item(serialize(['abc'])))->toBeFalse()
		->and(sanitize_unserialize_selected_item('1031'))->toBeFalse()
		->and(sanitize_unserialize_selected_item('a:1:{i:0;O:8:"stdClass":0:{}}'))->toBeFalse()
		->and(sanitize_unserialize_selected_item(null))->toBeFalse();
});
