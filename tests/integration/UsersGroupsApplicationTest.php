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

test('develop user/group/profile/changepassword files pass PHP lint and preserve tab routing invariants', function (): void {
	$root = dirname(__DIR__, 2);

	foreach (['auth_profile.php', 'auth_changepassword.php', 'user_admin.php', 'user_group_admin.php'] as $file) {
		$out  = [];
		$exit = 0;
		exec('php -l ' . escapeshellarg($root . '/' . $file), $out, $exit);
		Assert::assertSame(0, $exit, "php -l failed for $file");
	}

	$userAdmin = file_get_contents($root . '/user_admin.php');
	Assert::assertIsString($userAdmin);
	Assert::assertStringContainsString("form_start('user_admin.php?tab=permsd&id='", $userAdmin);
	Assert::assertStringContainsString("form_start('user_admin.php?tab=permsgr&id='", $userAdmin);
	Assert::assertStringContainsString("form_hidden_box('tab', 'permste', '')", $userAdmin);

	$groupAdmin = file_get_contents($root . '/user_group_admin.php');
	Assert::assertIsString($groupAdmin);
	Assert::assertStringContainsString("form_hidden_box('tab', 'permste', '')", $groupAdmin);
});
