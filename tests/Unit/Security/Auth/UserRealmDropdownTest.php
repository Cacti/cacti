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

namespace CactiUserRealmDropdownFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option($name) {
	return $GLOBALS['realm_dropdown']['method'];
}

function db_fetch_assoc($sql) {
	return $GLOBALS['realm_dropdown']['providers'];
}

function db_fetch_cell($sql) {
	return '';
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function htmle($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function null_out_substitutions($value) {
	return $value;
}

function __($text) {
	return $text;
}

beforeAll(function () : void {
	// Start request coverage before the source slices load so their lines are credited to the real files.
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	require_once dirname(__DIR__, 4) . '/include/global_constants.php';
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'get_auth_realms', __NAMESPACE__);
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html.php', 'html_create_list', __NAMESPACE__);
});

/** The options a parser finds, as [value => text], and the selected value. */
function realm_options(int $method, array $providers, string $realm) : array {
	$GLOBALS['realm_dropdown'] = ['method' => $method, 'providers' => $providers];

	ob_start();
	html_create_list(get_auth_realms(), '', '', $realm);
	$html = '<select>' . ob_get_clean() . '</select><p id="after"></p>';

	$document = new \DOMDocument();
	@$document->loadHTML($html);
	$options  = [];
	$selected = null;

	foreach ($document->getElementsByTagName('option') as $option) {
		$options[$option->getAttribute('value')] = $option->textContent;

		if ($option->hasAttribute('selected')) {
			$selected = $option->getAttribute('value');
		}
	}

	return [$options, $selected];
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('realm_dropdown');
});

test('every realm is offered and the realm of the user is selected', function (string $realm) : void {
	expect(realm_options(AUTH_METHOD_CACTI, [], $realm))->toBe([[0 => 'Local', 3 => 'LDAP', 2 => 'Web Basic'], $realm]);
})->with(['0', '2', '3']);

test('login providers are offered next to the local realm', function () : void {
	expect(realm_options(AUTH_METHOD_PROVIDERS, [['id' => 7, 'name' => 'Directory']], '1007'))->toBe([[0 => 'Local', 1007 => 'Directory'], '1007'])
		->and(realm_options(AUTH_METHOD_PROVIDERS, [], '0'))->toBe([[0 => 'Local'], '0']);
});

test('the login page still receives a name for each realm', function () : void {
	foreach ([AUTH_METHOD_CACTI, AUTH_METHOD_PROVIDERS] as $method) {
		$GLOBALS['realm_dropdown'] = ['method' => $method, 'providers' => []];

		foreach (get_auth_realms(true) as $realm) {
			expect($realm)->toBeArray()->toHaveKey('name');
		}
	}
});

afterEach(function () : void {
	$this->restoreGlobals();
});
