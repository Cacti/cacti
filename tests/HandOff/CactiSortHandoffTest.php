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

declare(strict_types = 1);

use function CactiHandOff\request;

require_once dirname(__DIR__) . '/fixtures/handoff_request.php';

it('discards a sort column outside the registered page columns', function () {
	request('user_admin.php', ['sort_column' => 'username extra', 'sort_direction' => 'invalid']);
	register_sort_columns(['username', 'full_name']);
	update_order_string();

	expect(get_order_string())->toBe('');
});
