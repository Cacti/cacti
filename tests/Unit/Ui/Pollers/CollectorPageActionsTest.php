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
 * pollers.php: the Test Connection button opens a database connection with the
 * saved password, so it runs on a POST only, which csrf-magic validates.
 */

namespace CollectorPageActionsTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

/* the page stops after a redirect or a refused request, so the doubles throw */
class Stopped extends \Exception {
}

function get_request_var($name) {
	return $GLOBALS['collector_page_request'][$name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['collector_page_request'][$name] ?? $default;
}

function get_filter_request_var($name) {
	return get_request_var($name);
}

function isset_request_var($name) {
	return isset($GLOBALS['collector_page_request'][$name]);
}

/* the real guard answers anything but a POST with a 405 and exits */
function csrf_require_post() {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		throw new Stopped('405');
	}
}

function is_realm_allowed($realm) {
	return true;
}

function test_database_connection() {
	$GLOBALS['collector_page_calls'][] = 'test_database_connection';
}

/* run the page dispatcher with one request */
function collector_page_dispatch(array $request, string $method) {
	$GLOBALS['collector_page_request'] = $request;
	$_SERVER['REQUEST_METHOD']         = $method;

	try {
		\cacti_fixture_source_block(dirname(__DIR__, 4) . '/pollers.php', __NAMESPACE__, "/^(switch \(get_request_var\('action'\)\) \{.*?^\})/ms");
	} catch (Stopped $e) {
	}
}

beforeEach(function () {
	$GLOBALS['collector_page_calls'] = array();
	$this->method                    = $_SERVER['REQUEST_METHOD'] ?? null;
	$this->session                   = $_SESSION ?? null;
});

afterEach(function () {
	if ($this->method === null) {
		unset($_SERVER['REQUEST_METHOD']);
	} else {
		$_SERVER['REQUEST_METHOD'] = $this->method;
	}

	if ($this->session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->session;
	}

	unset($GLOBALS['collector_page_calls'], $GLOBALS['collector_page_request']);
});

describe('the database connection test', function () {
	it('runs on a POST', function () {
		collector_page_dispatch(array('action' => 'ping', 'id' => '2'), 'POST');

		expect($GLOBALS['collector_page_calls'])->toBe(array('test_database_connection'));
	});

	it('does not connect on a GET', function () {
		collector_page_dispatch(array('action' => 'ping', 'id' => '2'), 'GET');

		expect($GLOBALS['collector_page_calls'])->toBe(array());
	});

	it('is sent as a POST with the CSRF token by the edit page', function () {
		/* the button's script is page output, so its request is read from the source */
		$source = file_get_contents(dirname(__DIR__, 4) . '/pollers.php');

		expect($source)->toContain("\$.post('pollers.php', {\n\t\t\t\t\t__csrf_magic: csrfMagicToken,\n\t\t\t\t\taction:       'ping',");
	});
});
