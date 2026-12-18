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
 * Which typed names the password reset page looks up. user_admin.php accepts
 * letters, digits, dot, underscore, hyphen, backslash, @ and space in a user
 * name, so an account with any of them must be able to ask for a reset.
 */

use Cacti\Auth\PasswordResetPolicy;

covers(PasswordResetPolicy::class);
mutates(PasswordResetPolicy::class);

test('every user name that User Management accepts is looked up', function (string $identity) : void {
	expect(PasswordResetPolicy::acceptsIdentity($identity))->toBeTrue();
})->with(['admin', 'john.doe', 'john_doe', 'john-doe', 'DOMAIN\\john', 'john@site', 'John Doe', '0', 'a']);

test('an e-mail address is looked up', function (string $identity) : void {
	expect(PasswordResetPolicy::acceptsIdentity($identity))->toBeTrue();
})->with(['john.doe@example.org', "o'brien@example.org", 'john+cacti@example.org']);

test('anything else is not looked up', function (string $identity) : void {
	expect(PasswordResetPolicy::acceptsIdentity($identity))->toBeFalse();
})->with([
	'empty'               => [''],
	'markup'              => ['<b>john</b>'],
	'quote'               => ["john' OR '1'='1"],
	'trailing line break' => ["john\n"],
	'leading line break'  => ["\njohn"],
	'control character'   => ["jo\x00hn"],
	'invalid UTF-8'       => ["john\xff"],
	'valid start only'    => ['john;'],
	'valid end only'      => [';john'],
]);

test('the rule is the one User Management applies to a user name', function () : void {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/user_admin.php');

	expect(preg_match("/form_input_validate\\(gnrv\\('username'\\), 'username', \"([^\"]+)\"/", $source, $match))->toBe(1);

	// in a double-quoted literal only the doubled backslash of this rule is an escape
	$rule = '/' . strtr($match[1], ['\\\\' => '\\']) . '/';

	for ($code = 1; $code < 128; $code++) {
		$name = 'ab' . chr($code) . 'cd';

		expect(PasswordResetPolicy::acceptsIdentity($name))->toBe(preg_match($rule, $name) === 1, 'character ' . $code);
	}
});
