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

namespace CactiUserEditRealmFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!function_exists(__NAMESPACE__ . '\__')) {
	function __($text) {
		return $text;
	}
}

if (!function_exists(__NAMESPACE__ . '\db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array()) {
		return $params === array(9) ? 'Company domain' : '';
	}
}

beforeAll(function () {
	// Start request coverage before the source slices load so their lines are credited to the real files.
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	require_once dirname(__DIR__, 4) . '/include/global_constants.php';
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/user_admin.php', 'user_edit_realm_fields', __NAMESPACE__);
});

beforeEach(function () {
	$this->saved  = $_SESSION ?? array();
	$_SESSION     = array();
	$this->fields = array('realm' => array('value' => '|arg1:realm|', 'array' => array(0 => 'Local', 3 => 'LDAP')));
});

afterEach(function () {
	$_SESSION = $this->saved;
});

test('a realm that is offered, or a new user, leaves the list alone', function () {
	expect(user_edit_realm_fields($this->fields, array('realm' => '3')))->toBe($this->fields)
		->and(user_edit_realm_fields($this->fields, array()))->toBe($this->fields);
});

test('a realm that is no longer offered stays in the list', function () {
	$fields = user_edit_realm_fields($this->fields, array('realm' => '1007'));

	expect($fields['realm']['array'])->toBe(array(0 => 'Local', 3 => 'LDAP', 1007 => 'Unavailable'))
		->and($fields['realm']['value'])->toBe('|arg1:realm|');
});

test('a disabled domain is shown by its name, and Local is offered without any domain', function () {
	$this->fields['realm']['array'] = null;

	expect(user_edit_realm_fields($this->fields, array('realm' => '1009'))['realm']['array'])->toBe(array(0 => 'Local', 1009 => 'Company domain'))
		->and(user_edit_realm_fields($this->fields, array('realm' => '0'))['realm']['array'])->toBe(array(0 => 'Local'));
});

test('the realm chosen before a refused save is kept, Local included', function ($realm) {
	$_SESSION['sess_field_values']['realm'] = $realm;

	expect(user_edit_realm_fields($this->fields, array('realm' => '3'))['realm']['value'])->toBe((string) $realm);
})->with(array(0, '0', '3'));
