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
 * The realm dropdown is parsed as a browser would: an option that is not
 * closed swallows the ones after it, and the form then submits Local.
 */

namespace CactiUserEditRealmFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!function_exists(__NAMESPACE__ . '\__')) {
	function __($text) {
		return $text;
	}
}

if (!function_exists(__NAMESPACE__ . '\db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = []) {
		return $params === [9] ? 'Company sign-in' : '';
	}
}

beforeAll(function () : void {
	// Start request coverage before the source slices load so their lines are credited to the real files.
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	require_once dirname(__DIR__, 4) . '/include/global_constants.php';
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/user_admin.php', 'user_edit_realm_fields', __NAMESPACE__);
});

beforeEach(function () : void {
	$this->saved  = $_SESSION ?? [];
	$_SESSION     = [];
	$this->fields = ['realm' => ['value' => '|arg1:realm|', 'array' => [0 => 'Local', 3 => 'LDAP']]];
});

afterEach(function () : void {
	$_SESSION = $this->saved;
});

test('a realm that is offered, or a new user, leaves the list alone', function () : void {
	expect(user_edit_realm_fields($this->fields, ['realm' => '3']))->toBe($this->fields)
		->and(user_edit_realm_fields($this->fields, []))->toBe($this->fields);
});

test('a realm that is no longer offered stays in the list', function () : void {
	$fields = user_edit_realm_fields($this->fields, ['realm' => '1007']);

	expect($fields['realm']['array'])->toBe([0 => 'Local', 3 => 'LDAP', 1007 => 'Unavailable'])
		->and($fields['realm']['value'])->toBe('|arg1:realm|');
});

test('a provider the list leaves out is shown by its name', function () : void {
	expect(user_edit_realm_fields($this->fields, ['realm' => '1009'])['realm']['array'][1009])->toBe('Company sign-in');
});

test('the realm chosen before a refused save is kept, Local included', function ($realm) : void {
	$_SESSION['sess_field_values']['realm'] = $realm;

	expect(user_edit_realm_fields($this->fields, ['realm' => '3'])['realm']['value'])->toBe((string) $realm);
})->with([0, '0', '3']);
