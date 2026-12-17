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
 * A field of the change password form can be posted as a list instead of a
 * text value. The page must read it as empty and answer with its usual
 * message.
 */

namespace ChangePasswordFieldTypeTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const CHANGE_PASSWORD_FIELDS = ['password', 'password_confirm', 'current_password', 'ref'];

function gnrv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['change_password_fields'][$name] ?? $default;
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['change_password_fields'][$name] = $value;
}

/**
 * Run the start of auth_changepassword.php, which reads the form fields.
 *
 * @param array<string, mixed> $fields The fields of the request.
 *
 * @return array<string, mixed> The fields the page goes on with.
 */
function change_password_fields_read(array $fields) : array {
	$GLOBALS['change_password_fields'] = $fields;

	\cacti_fixture_source_block(dirname(__DIR__, 4) . '/auth_changepassword.php', __NAMESPACE__, '/^set_default_action\(\);\n(.*?)^\$action = /ms');

	return $GLOBALS['change_password_fields'];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('change_password_fields');
});

test('a field posted as a list is read as empty', function (string $field) : void {
	$text = array_fill_keys(CHANGE_PASSWORD_FIELDS, 'text');

	expect(change_password_fields_read([$field => ['text']] + $text))->toBe([$field => ''] + $text);
})->with(CHANGE_PASSWORD_FIELDS);

test('fields posted as text or left out are unchanged', function () : void {
	$text = ['password' => ' new ', 'password_confirm' => '0', 'current_password' => '', 'ref' => 'index.php'];

	expect(change_password_fields_read($text))->toBe($text)
		->and(change_password_fields_read([]))->toBe([]);
});

test('every field the page reads as text is covered', function () : void {
	preg_match_all("/\\bgnrv\\('(\\w+)'\\)/", (string) file_get_contents(dirname(__DIR__, 4) . '/auth_changepassword.php'), $matches);

	expect(array_diff($matches[1], CHANGE_PASSWORD_FIELDS))->toBe([]);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
