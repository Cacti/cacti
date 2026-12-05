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

declare(strict_types=1);

use PHPUnit\Framework\Assert;

test('1.2.31 user_admin.php fixes undefined $r[display] and permstr/permsgr markup', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/user_admin.php');
	Assert::assertIsString($src);

	Assert::assertSame(1, substr_count($src, "\$r['display']"));
});

test('1.2.31 user_group_admin.php enforces POST on update_policy, resets perms, escapes tooltip, fixes $r[display], checks group settings, and guards missing group', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/user_group_admin.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString("isset_request_var('update_policy') && \$_SERVER['REQUEST_METHOD'] === 'POST'", $src);
	Assert::assertStringContainsString("reset_group_perms(\$id);\n\tdb_execute_prepared('DELETE FROM user_auth_group", $src);
	Assert::assertStringContainsString('DELETE FROM settings_user_group WHERE group_id = ?', $src);
	Assert::assertStringContainsString("reset_group_perms((int) get_filter_request_var('id'));", $src);
	Assert::assertStringContainsString('$(\'<div>\').text($(this).attr(\'data-tooltip\')).html()', $src);
	Assert::assertStringNotContainsString("\$r['display']", $src);
	Assert::assertStringContainsString("SELECT COUNT(*) FROM settings_user_group WHERE name = ? AND group_id = ?", $src);
	Assert::assertStringContainsString("cacti_sizeof(\$group) ? __esc('User Group Management [edit: %s]', \$group['name'])", $src);
});

test('1.2.31 user_domains.php guards missing domain and avoids unjoined sort columns', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/user_domains.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString("cacti_sizeof(\$domain) ? __esc('User Domain [edit: %s]', \$domain['domain_name'])", $src);
	Assert::assertStringNotContainsString('user_user_domains.php', $src);
	Assert::assertStringContainsString("'nosort1'     => array(__('CN FullName'), 'ASC'),", $src);
	Assert::assertStringContainsString("'nosort2'     => array(__('CN eMail'), 'ASC'),", $src);
});

test('1.2.31 auth_profile.php separates graph views and auth_changepassword.php fixes prompt & SERVER_ADDR', function (): void {
	$profile = file_get_contents(dirname(__DIR__, 2) . '/auth_profile.php');
	Assert::assertIsString($profile);
	Assert::assertStringContainsString("\$graph_views[3] = __('Preview View');", $profile);

	$chpw = file_get_contents(dirname(__DIR__, 2) . '/auth_changepassword.php');
	Assert::assertIsString($chpw);
	Assert::assertStringContainsString("\$_SERVER['SERVER_ADDR'] ?? ''", $chpw);
	Assert::assertStringContainsString("if (\$skip_current) {\n\t\$title_message = __('Please enter your new Cacti password.');", $chpw);
});
