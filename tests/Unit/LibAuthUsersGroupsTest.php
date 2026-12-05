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

if (!function_exists('read_config_option')) {
	function read_config_option(string $name, bool $force = false) : mixed {
		return match ($name) {
			'secpass_minlen'     => 8,
			'secpass_reqnum'     => '',
			'secpass_reqmixcase' => 'on',
			'secpass_reqspec'    => '',
			default              => '',
		};
	}
}

if (!function_exists('__')) {
	function __(string $text, ...$args) : string {
		return $args === [] ? $text : vsprintf($text, $args);
	}
}

require_once dirname(__DIR__, 2) . '/lib/auth.php';

test('secpass_check_pass enforces both uppercase and lowercase characters when secpass_reqmixcase is enabled', function (): void {
	Assert::assertNotSame('ok', secpass_check_pass('alllowercase'));
	Assert::assertNotSame('ok', secpass_check_pass('ALLUPPERCASE'));
	Assert::assertSame('ok', secpass_check_pass('MixedCase1'));
});

test('get_policy_join_select returns empty strings for empty policies and lib/auth.php hardens user_remove and is_tree_allowed', function (): void {
	Assert::assertSame(['sql_select' => '', 'sql_join' => ''], get_policy_join_select([]));

	$src = file_get_contents(dirname(__DIR__, 2) . '/lib/auth.php');
	Assert::assertIsString($src);
	Assert::assertStringNotContainsString("if (\$username != get_nfilter_request_var('username'))", $src);
	Assert::assertStringContainsString('AND uagp.type = 2', $src);
	Assert::assertStringContainsString("strtoupper(\$password) == \$password", $src);
});
