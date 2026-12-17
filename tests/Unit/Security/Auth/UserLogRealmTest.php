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

namespace CactiUserLogRealmFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function __($text) {
	return $text;
}

function grv($name) {
	return '';
}

function filter_value($value, $filter) {
	return $value;
}

function form_selectable_cell($value, $id) : void {
	$GLOBALS['user_log_realm'] = $value;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('user_log_realm');
});

test('the User Log names the realm of each login', function (mixed $realm, string $expected) : void {
	// Start request coverage before the source block loads so its lines are credited to user_log.php.
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';

	$notices = [];
	set_error_handler(function (int $level, string $message) use (&$notices) : bool {
		$notices[] = $message;

		return true;
	});

	try {
		\cacti_fixture_source_block(dirname(__DIR__, 4) . '/user_log.php', __NAMESPACE__, '/\n(\t+if \(isset\(\$auth_realms\[.*?\n\t+\} else \{.*?\n\t+\}\n)/s',
			['auth_realms' => [0 => 'Local', 3 => 'LDAP'], 'item' => ['realm' => $realm], 'i' => 0]);
	} finally {
		restore_error_handler();
	}

	// PHP 8.5 reports a null array key, which a removed user has here.
	expect($GLOBALS['user_log_realm'])->toBe($expected)
		->and($notices)->toBe([]);

	unset($GLOBALS['user_log_realm']);
})->with([['0', 'Local'], ['3', 'LDAP'], ['9', 'N/A'], [null, 'N/A']]);

afterEach(function () : void {
	$this->restoreGlobals();
});
