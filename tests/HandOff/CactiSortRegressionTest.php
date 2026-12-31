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

namespace CactiHandOff;

require_once dirname(__DIR__) . '/fixtures/handoff_request.php';

it('sorts by a column registered when the table header was rendered', function (string $script, string $column, string $direction, string $order) {
	request($script, ['sort_column' => $column, 'sort_direction' => $direction]);

	render(function () use ($script) {
		if ($script === 'user_admin.php') {
			html_header_sort_checkbox(['username' => ['User', 'ASC'], 'full_name' => ['Full name', 'ASC']], 'username', 'ASC', false);
		} else {
			html_header_sort(['h.description' => ['Description', 'ASC'], 'h.hostname' => ['Host', 'ASC']], 'h.description', 'ASC');
		}
	});

	update_order_string();

	expect($_SESSION['valid_sort_columns']['/' . $script])->toContain($column)
		->and(get_order_string())->toBe($order);
})->with([
	'user name'         => ['user_admin.php', 'full_name', 'DESC', 'ORDER BY `full_name` DESC'],
	'qualified host'    => ['host.php', 'h.hostname', 'ASC', 'ORDER BY `h`.`hostname` ASC'],
	'invalid direction' => ['user_admin.php', 'username', 'invalid', 'ORDER BY `username` ASC'],
]);
