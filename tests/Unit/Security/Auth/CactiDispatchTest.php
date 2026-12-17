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

/* Behaviour tests for lib/cacti_dispatch.php.
 *
 * cacti_dispatch() runs before any controller handler and enforces HTTP
 * method, realm permission, and optional object ACL in that order. The
 * tests here call it with closure tables and lock in each guard so a future
 * refactor cannot quietly drop a check and regress authorisation for every
 * action table that starts using the helper. The denial status is read back
 * through http_response_code(), which header('HTTP/1.1 405 ...') also sets. */

require_once dirname(__DIR__, 4) . '/lib/cacti_dispatch.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->previous_config      = $config;
	$config['cacti_db_version'] = '1.3.0';

	// is_realm_allowed() reads the user's permission key once per process
	$this->conn = new FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, reset_perms TEXT)');
	$this->conn->exec("INSERT INTO user_auth VALUES (5, 'k')");

	$this->previous = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;

	$_SESSION                    = [];
	$_SESSION[SESS_USER_ID]      = 5;
	$_SESSION[SESS_USER_REALMS]  = [7 => true, 8 => false];
	$_SERVER['REQUEST_METHOD']   = 'GET';
	unset($_SERVER['HTTP_X_REQUESTED_WITH']);
	$GLOBALS['_CACTI_REQUEST']   = [];
	$_REQUEST                    = [];

	$this->ran = [];
	$this->tag = function (string $name) {
		return function () use ($name) {
			$this->ran[] = $name;
		};
	};

	http_response_code(200);
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$config = $this->previous_config;

	if ($this->previous === null) {
		unset($database_sessions["$database_hostname:$database_port:$database_default"]);
	} else {
		$database_sessions["$database_hostname:$database_port:$database_default"] = $this->previous;
	}
});

// Run one request through cacti_dispatch() and return the denial status.
function cacti_dispatch_probe(array $table, mixed $action, string $default = '') : int {
	$GLOBALS['_CACTI_REQUEST'] = $action === null ? [] : ['action' => $action];

	http_response_code(200);
	cacti_dispatch($table, $default);

	return (int) http_response_code();
}

test('cacti_dispatch runs the handler for the requested action when every guard passes', function () {
	$table = ['go' => ['callback' => ($this->tag)('go')], 'other' => ['callback' => ($this->tag)('other')]];

	expect(cacti_dispatch_probe($table, 'go'))->toBe(200)
		->and($this->ran)->toBe(['go']);
});

test('cacti_dispatch rejects non-string action inputs before offset access', function () {
	$table = ['go' => ['callback' => ($this->tag)('go')]];

	// ?action[]=go must not raise a TypeError on the table lookup nor reach the handler
	expect(cacti_dispatch_probe($table, ['go']))->toBe(403)
		->and(cacti_dispatch_probe($table, ['go' => 'go']))->toBe(403)
		->and($this->ran)->toBe([]);
});

test('cacti_dispatch falls back to the default action only when the request has none or a hostile one', function () {
	$table = ['go' => ['callback' => ($this->tag)('go')]];

	expect(cacti_dispatch_probe($table, null, 'go'))->toBe(200)
		->and(cacti_dispatch_probe($table, 'bad key!', 'go'))->toBe(200)
		->and(cacti_dispatch_probe($table, ['go'], 'go'))->toBe(200)
		->and($this->ran)->toBe(['go', 'go', 'go']);
});

test('cacti_dispatch denies unknown actions via cacti_dispatch_deny', function () {
	$table = ['go' => ['callback' => ($this->tag)('go')]];

	expect(cacti_dispatch_probe($table, 'missing'))->toBe(403)
		->and(cacti_dispatch_probe($table, null))->toBe(403)
		->and(cacti_dispatch_probe($table, 'go/../go'))->toBe(403)
		->and($this->ran)->toBe([]);
});

test('cacti_dispatch returns 405 when the HTTP method does not match', function () {
	$table = ['save' => ['callback' => ($this->tag)('save'), 'method' => 'POST']];

	expect(cacti_dispatch_probe($table, 'save'))->toBe(405)
		->and($this->ran)->toBe([]);

	$_SERVER['REQUEST_METHOD'] = 'POST';

	expect(cacti_dispatch_probe($table, 'save'))->toBe(200)
		->and($this->ran)->toBe(['save']);
});

test('cacti_dispatch uses cacti_strtoupper and defaults REQUEST_METHOD for CLI', function () {
	$table = ['view' => ['callback' => ($this->tag)('view'), 'method' => 'get']];

	// a lower-case declaration still matches the upper-case request method
	expect(cacti_dispatch_probe($table, 'view'))->toBe(200);

	$_SERVER['REQUEST_METHOD'] = 'post';
	$table['save']             = ['callback' => ($this->tag)('save'), 'method' => 'POST'];

	expect(cacti_dispatch_probe($table, 'save'))->toBe(200);

	// no REQUEST_METHOD behaves as GET
	unset($_SERVER['REQUEST_METHOD']);

	expect(cacti_dispatch_probe($table, 'view'))->toBe(200)
		->and(cacti_dispatch_probe($table, 'save'))->toBe(405)
		->and($this->ran)->toBe(['view', 'save', 'view']);
});

test('cacti_dispatch fails closed on a misdeclared method', function () {
	$table = ['go' => ['callback' => ($this->tag)('go'), 'method' => 'PUT']];

	expect(cacti_dispatch_probe($table, 'go'))->toBe(403)
		->and($this->ran)->toBe([]);
});

test('cacti_dispatch denies the request when the declared realm is not allowed', function () {
	$table = [
		'denied'  => ['callback' => ($this->tag)('denied'), 'realm' => 8],
		'allowed' => ['callback' => ($this->tag)('allowed'), 'realm' => 7],
	];

	expect(cacti_dispatch_probe($table, 'denied'))->toBe(403)
		->and(cacti_dispatch_probe($table, 'allowed'))->toBe(200)
		->and($this->ran)->toBe(['allowed']);

	// no logged-in user holds no realm at all
	unset($_SESSION[SESS_USER_ID]);

	expect(cacti_dispatch_probe($table, 'allowed'))->toBe(403)
		->and($this->ran)->toBe(['allowed']);
});

test('cacti_dispatch fails closed when a declared object_acl is not callable', function () {
	$table = ['go' => ['callback' => ($this->tag)('go'), 'object_acl' => 'no_such_function_anywhere']];

	expect(cacti_dispatch_probe($table, 'go'))->toBe(403)
		->and($this->ran)->toBe([]);

	$table['go']['object_acl'] = true;

	expect(cacti_dispatch_probe($table, 'go'))->toBe(403)
		->and($this->ran)->toBe([]);
});

test('cacti_dispatch denies when the object_acl callback returns false and allows when it returns true', function () {
	$table = ['go' => ['callback' => ($this->tag)('go'), 'object_acl' => fn () => false]];

	expect(cacti_dispatch_probe($table, 'go'))->toBe(403)
		->and($this->ran)->toBe([]);

	$table['go']['object_acl'] = fn () => 0;

	expect(cacti_dispatch_probe($table, 'go'))->toBe(403);

	$table['go']['object_acl'] = fn () => true;

	expect(cacti_dispatch_probe($table, 'go'))->toBe(200)
		->and($this->ran)->toBe(['go']);

	// an explicit null means no ACL was declared
	$table['go']['object_acl'] = null;

	expect(cacti_dispatch_probe($table, 'go'))->toBe(200);
});

test('cacti_dispatch enforces the three guards in method -> realm -> object-ACL order', function () {
	$acl_calls = 0;
	$acl       = function () use (&$acl_calls) {
		$acl_calls++;

		return true;
	};

	// a POST-only action with a denied realm, requested with GET: the method guard answers first
	$table = ['go' => ['callback' => ($this->tag)('go'), 'method' => 'POST', 'realm' => 8, 'object_acl' => $acl]];

	expect(cacti_dispatch_probe($table, 'go'))->toBe(405);

	// right method, denied realm: the realm guard answers and the ACL is never consulted
	$_SERVER['REQUEST_METHOD'] = 'POST';

	expect(cacti_dispatch_probe($table, 'go'))->toBe(403)
		->and($acl_calls)->toBe(0);

	// right method and realm: the ACL is consulted
	$table['go']['realm'] = 7;

	expect(cacti_dispatch_probe($table, 'go'))->toBe(200)
		->and($acl_calls)->toBe(1)
		->and($this->ran)->toBe(['go']);
});

test('cacti_dispatch runs the callback only after every guard passes', function () {
	$order = [];
	$table = ['go' => [
		'callback'   => function () use (&$order) {
			$order[] = 'callback';
		},
		'realm'      => 7,
		'object_acl' => function () use (&$order) {
			$order[] = 'acl';

			return true;
		},
	]];

	expect(cacti_dispatch_probe($table, 'go'))->toBe(200)
		->and($order)->toBe(['acl', 'callback']);
});

test('cacti_dispatch rejects a non-callable callback with 500', function () {
	expect(cacti_dispatch_probe(['go' => ['callback' => 'no_such_function_anywhere']], 'go'))->toBe(500)
		->and(cacti_dispatch_probe(['go' => ['realm' => 7]], 'go'))->toBe(500);
});

test('cacti_dispatch_deny always emits an explicit HTTP status when headers are unsent', function () {
	if (headers_sent()) {
		$this->markTestSkipped('output already sent; the status cannot be set');
	}

	foreach ([401, 403, 404, 500, 503] as $status) {
		http_response_code(200);
		cacti_dispatch_deny($status);

		expect(http_response_code())->toBe($status);
	}

	http_response_code(200);
	cacti_dispatch_deny();

	expect(http_response_code())->toBe(403);
});

test('cacti_dispatch_deny clamps invalid status codes to 403', function () {
	foreach ([0, 200, 302, 399, 600, 999, -5] as $status) {
		http_response_code(200);
		cacti_dispatch_deny($status);

		expect(http_response_code())->toBe(403);
	}
});

/* The Allow header and the log lines cannot be read back in the CLI (header()
 * keeps no list and the unit log level drops WEBUI messages), so these stay
 * as source assertions. */
test('cacti_dispatch advertises the allowed method and logs each denial', function () {
	$source = (string) file_get_contents(dirname(__DIR__, 4) . '/lib/cacti_dispatch.php');

	expect($source)->toContain("header('Allow: ' . \$method)")
		->and($source)->toContain("cacti_log('WARNING: cacti_dispatch: unknown action")
		->and($source)->toContain("cacti_log('WARNING: cacti_dispatch: realm ")
		->and($source)->toContain("cacti_log('ERROR: cacti_dispatch: object_acl for action")
		->and($source)->toContain("cacti_log('WARNING: cacti_dispatch: object ACL denied")
		->and($source)->toContain("cacti_log('ERROR: cacti_dispatch: callback for action ");
});
