<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the unchanged script_server_normalize_response() and script_server_log_response()
 * against null, scalar and array script results, with debug logging forced on,
 * and checks the reply line and the logged response.
 *
 * The logged response masks the secret values of its request.  The masking
 * functions are the unchanged ones as well.  The values of a request come from
 * the data input methods in the database, which this fixture does not have, so
 * the function that lists them is replaced: it returns what a case names, in
 * the form of the real one.
 */

namespace CactiScriptServerResultFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';

$messages = [];

function cacti_log($message, $echo = false, $subsystem = 'SYSTEM', $verbosity = 2) {
	$GLOBALS['messages'][] = $message;
}

/**
 * Stands in for script_server_request_secrets() of lib/poller.php.
 *
 * @param string $request The request line.
 * @param array  $item    The poller item of the request, when the caller has one.
 *
 * @return array|null The values of the case, or null when they are not known.
 */
function script_server_request_secrets(string $request, array $item = []) : ?array {
	$GLOBALS['requests'][] = $request;

	return $GLOBALS['values'];
}

\cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/script_server.php', 'script_server_normalize_response', __NAMESPACE__);

foreach (['script_server_log_response', 'poller_redact_input_output', 'poller_redact_snmp_secrets'] as $function) {
	\cacti_fixture_source_function($root . '/lib/poller.php', $function, __NAMESPACE__);
}

$request  = "/c/scripts/ss_case.php ss_case 'host1' 'hid\"den'";
$requests = [];

// the result, the reply line, the logged response, and the values of the request
$cases = [
	[null, 'U', "DEBUG: PID[1] CTR[0] RESPONSE:''", []],
	["a:1\nb:2", 'a:1 b:2', "DEBUG: PID[1] CTR[1] RESPONSE:'a:1\nb:2'", []],
	[['a' => 1], 'U', "DEBUG: PID[1] CTR[2] RESPONSE:'{\"a\":1}'", []],
	// a result that repeats a value of its request, as it is and as JSON writes it
	['a:1 hid"den', 'a:1 hid"den', "DEBUG: PID[1] CTR[3] RESPONSE:'a:1 ********'", ['hid"den']],
	[['a' => 'hid"den'], 'U', "DEBUG: PID[1] CTR[4] RESPONSE:'{\"a\":\"********\"}'", ['hid"den']],
	// a value too short to be found by its text, and values that are not known
	['a:17', 'a:17', "DEBUG: PID[1] CTR[5] RESPONSE:'********'", ['7']],
	['a:1', 'a:1', "DEBUG: PID[1] CTR[6] RESPONSE:'********'", null],
	[null, 'U', "DEBUG: PID[1] CTR[7] RESPONSE:''", null],
];

foreach ($cases as $index => [$result, $reply, $logged, $values]) {
	script_server_log_response(1, $index, $result, true, $request);

	if (script_server_normalize_response($result) !== $reply || end($messages) !== $logged) {
		throw new \RuntimeException('Script Server result case failed: ' . $index);
	}
}

// each response was masked with the values of its own request
if ($requests !== array_fill(0, count($cases), $request)) {
	throw new \RuntimeException('Script Server result cases did not pass their request');
}

// nothing is done when debug logging is off
$logged = count($messages);

script_server_log_response(1, 9, 'a:1', false, $request);

if (count($messages) !== $logged || count($requests) !== count($cases)) {
	throw new \RuntimeException('Script Server result was handled without debug logging');
}

print json_encode(['passed' => count($cases)], JSON_THROW_ON_ERROR) . "\n";
