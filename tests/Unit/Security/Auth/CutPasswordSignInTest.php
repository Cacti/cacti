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
 * Passwords that a browser cut. The password forms of 1.3 development versions
 * allowed 25 characters and dropped the rest without a message, so the hash of
 * a longer password can cover only its start. The whole password signs in.
 */

require_once dirname(__DIR__, 4) . '/lib/auth.php';

test('a longer password has its first 25 characters as a second form', function (string $typed, array $forms) : void {
	expect(cacti_password_login_forms($typed))->toBe($forms);
})->with([
	'empty'               => ['', ['']],
	'short'               => ['secret', ['secret']],
	'25 characters'       => [str_repeat('a', 25), [str_repeat('a', 25)]],
	'26 characters'       => [str_repeat('a', 26), [str_repeat('a', 26), str_repeat('a', 25)]],
	'25 of two bytes'     => [str_repeat('é', 25), [str_repeat('é', 25)]],
	'26 of two bytes'     => [str_repeat('é', 26), [str_repeat('é', 26), str_repeat('é', 25)]],
	// a browser counts a character outside the basic plane as two
	'13 that count twice' => [str_repeat('😀', 12) . 'ab', [str_repeat('😀', 12) . 'ab', str_repeat('😀', 12) . 'a']],
	// half of such a character is not a character, so the cut leaves it out
	'the 25th counts twice' => [str_repeat('a', 24) . '😀', [str_repeat('a', 24) . '😀', str_repeat('a', 24)]],
]);

test('a password is accepted as typed or as the browser had cut it', function (string $stored, string $typed, bool $accepted) : void {
	expect(cacti_password_verify_login($typed, password_hash($stored, PASSWORD_BCRYPT, ['cost' => 12])))->toBe($accepted);
})->with([
	'cut, typed whole'                     => [str_repeat('a', 25), str_repeat('a', 25) . 'bcd', true],
	'whole, typed whole'                   => [str_repeat('a', 25) . 'bcd', str_repeat('a', 25) . 'bcd', true],
	'whole, another end'                   => [str_repeat('a', 25) . 'bcd', str_repeat('a', 25) . 'xyz', false],
	'whole, typed as the first 25'         => [str_repeat('a', 25) . 'bcd', str_repeat('a', 25), false],
	'shorter than the limit, longer typed' => [str_repeat('a', 24), str_repeat('a', 30), false],
]);

test('the form that a hash covers is the one to store again', function () : void {
	$cut = password_hash(str_repeat('a', 25), PASSWORD_BCRYPT, ['cost' => 12]);

	expect(cacti_password_matching_form(str_repeat('a', 25) . 'typing error', $cut))->toBe(str_repeat('a', 25))
		->and(cacti_password_matching_form(str_repeat('a', 25), $cut))->toBe(str_repeat('a', 25))
		->and(cacti_password_matching_form(str_repeat('b', 30), $cut))->toBeNull();
});
