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

test('auth_profile.php guards string params, separates graph views, validates 2FA referer, and uses postUrl', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/auth_profile.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString('is_string($name)', $src);
	Assert::assertStringContainsString('is_string($value)', $src);
	Assert::assertStringContainsString("\$graph_views[3] = __('Preview View');", $src);
	Assert::assertStringContainsString("validate_redirect_url(\$referer, 'graph_view.php')", $src);
	Assert::assertStringContainsString("postUrl({\n\t\t\t\turl: 'auth_profile.php?action=clear_user_settings'", $src);
	Assert::assertStringContainsString('postUrl(resetOptions, { __csrf_magic: csrfMagicToken });', $src);
});

test('auth_changepassword.php escapes username, guards password_history null, handles IPv6, and fixes prompt order', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/auth_changepassword.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString("explode('|', (string) (\$h['password_history'] ?? ''))", $src);
	Assert::assertStringContainsString("\$_SERVER['SERVER_ADDR'] ?? ''", $src);
	Assert::assertStringContainsString('htmle($user[\'username\'])', $src);
	Assert::assertStringNotContainsString("<?php print \$user['username']; ?>", $src);
	Assert::assertStringContainsString("if (\$skip_current) {\n\t\$title_message = __('Please enter your new Cacti password.');", $src);
});

test('user_admin.php resets user perms, invalidates sessions, uses template_user, and guards missing user', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/user_admin.php');
	Assert::assertIsString($src);

	Assert::assertGreaterThanOrEqual(5, substr_count($src, 'reset_user_perms((int) gnrv(\'id\'));'));
	Assert::assertStringContainsString("DELETE FROM sessions\n\t\t\t\t\tWHERE user_id = ?", $src);
	Assert::assertStringContainsString("'template_user' => [", $src);
	Assert::assertStringContainsString("cacti_sizeof(\$user) ? __('[edit: %s]', \$user['username'])", $src);
	Assert::assertStringContainsString("form_start('user_admin.php?tab=permsgr&id='", $src);
	Assert::assertStringContainsString("form_hidden_box('tab', 'permsd', '');", $src);
});

test('user_group_admin.php resets group perms, cleans settings_user_group, checks group settings table, and guards missing group', function (): void {
	$src = file_get_contents(dirname(__DIR__, 2) . '/user_group_admin.php');
	Assert::assertIsString($src);

	Assert::assertStringContainsString("reset_group_perms(\$id);\n\tdb_execute_prepared('DELETE FROM user_auth_group", $src);
	Assert::assertStringContainsString('DELETE FROM settings_user_group WHERE group_id = ?', $src);
	Assert::assertGreaterThanOrEqual(2, substr_count($src, 'reset_group_perms('));
	Assert::assertStringContainsString("SELECT COUNT(*) FROM settings_user_group WHERE name = ? AND group_id = ?", $src);
	Assert::assertStringContainsString("cacti_sizeof(\$group) ? __esc('User Group Management [edit: %s]', \$group['name'])", $src);
	Assert::assertStringContainsString("form_hidden_box('tab', 'permsd', '');", $src);
});
