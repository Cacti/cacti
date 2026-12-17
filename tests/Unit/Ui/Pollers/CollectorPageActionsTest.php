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
 * saved password, so it runs on a POST only, which csrf-magic validates.  The
 * Delete and Disable actions leave the Main Data Collector alone even when its
 * id is submitted; the list page does not offer its checkbox.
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

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['collector_page_calls'][] = array(preg_replace('/\s+/', ' ', $sql), $params);

	return true;
}

function cacti_log($message, $output = false, $environ = '') {
}

function raise_message($id, $message = '', $level = 0) {
}

function header($value) {
	throw new Stopped($value);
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

/* the ids one statement was run with, as integers */
function collector_page_rows(string $statement) {
	foreach ($GLOBALS['collector_page_calls'] as $call) {
		if (is_array($call) && str_starts_with($call[0], $statement)) {
			return array_map('intval', $call[1]);
		}
	}

	return array();
}

if (!function_exists(__NAMESPACE__ . '\\form_actions')) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/pollers.php', 'form_actions', __NAMESPACE__);
}

beforeEach(function () {
	$GLOBALS['collector_page_calls'] = array();
	$this->method                    = $_SERVER['REQUEST_METHOD'] ?? null;
	$this->session                   = $_SESSION ?? null;
	$_SESSION['sess_user_id']        = 1;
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

describe('the Delete and Disable actions', function () {
	it('skips the Main Data Collector', function ($action, $statement, $selected, $ids) {
		/* the real sanitize_unserialize_selected_items() reads the posted list */
		$GLOBALS['collector_page_request'] = array('drp_action' => $action, 'selected_items' => serialize($selected));
		$_SERVER['REQUEST_METHOD']         = 'POST';

		try {
			form_actions();
		} catch (Stopped $e) {
		}

		/* MySQL compares the bound ids with the integer id column, so '01', ' 1' and '1.0' select row 1 */
		$rows    = collector_page_rows($statement);
		$touched = array();

		foreach ($GLOBALS['collector_page_calls'] as $call) {
			$touched = array_merge($touched, array_map('intval', $call[1]));
		}

		expect($rows)->toBe($ids)
			->and($touched)->not->toContain(1);
	})->with(array(
		'delete with a remote one'  => array('1', 'DELETE FROM poller WHERE', array('1', '2'), array(2)),
		'disable with a remote one' => array('2', 'UPDATE poller SET disabled="on"', array('1', '2'), array(2)),
		'delete the main one only'  => array('1', 'DELETE FROM poller WHERE', array('1'), array()),
		'disable the main one only' => array('2', 'UPDATE poller SET disabled="on"', array('1'), array()),
		/* each spelling passes the input checks and selects the same action or row */
		'delete spelled 01'         => array('01', 'DELETE FROM poller WHERE', array('1', '2'), array(2)),
		'disable spelled 2e0'       => array('2e0', 'UPDATE poller SET disabled="on"', array('1', '2'), array(2)),
		'main id with a zero'       => array('1', 'DELETE FROM poller WHERE', array('01', '2'), array(2)),
		'main id with a space'      => array('1', 'DELETE FROM poller WHERE', array(' 1', '2'), array(2)),
		'main id as a decimal'      => array('2', 'UPDATE poller SET disabled="on"', array('1.0', '2'), array(2)),
	));

	it('still enables any Data Collector', function () {
		$GLOBALS['collector_page_request'] = array('drp_action' => '3', 'selected_items' => serialize(array('1', '2')));
		$_SERVER['REQUEST_METHOD']         = 'POST';

		try {
			form_actions();
		} catch (Stopped $e) {
		}

		expect(collector_page_rows('UPDATE poller SET disabled=""'))->toBe(array(1, 2));
	});
});
