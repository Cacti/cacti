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

declare(strict_types = 1);

/*
 * Runs the unmodified Boost graph-cache functions in their own process. The
 * production code installs an error handler by its global name, so the
 * functions must live in the global namespace. Argument 1 is a JSON scenario:
 * {"call": "state"|"prep"|"handler", "session": {...}, "action": "...",
 *  "graph": {...}, "verbosity": 5, "error": [errno, message]}.
 * Prints {"result": ..., "log": [...], "error_level": int, "handler": string}.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';
require_once $root . '/tests/Helpers/SourceSlice.php';

$scenario = json_decode($argv[1] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
$log      = [];

// The request layer and settings table are outside what these functions decide.
function set_default_action(string $default = '') : void {
}

function grv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['probe_request'][$name] ?? $default;
}

function read_config_option(string $name) : mixed {
	return $GLOBALS['probe_settings'][$name] ?? '';
}

function cacti_log(string $message, bool $output = false, string $environ = '') : void {
	$GLOBALS['probe_log'][] = [$message, $environ];
}

$GLOBALS['probe_request']  = ['action' => $scenario['action'] ?? ''];
$GLOBALS['probe_settings'] = ['log_verbosity' => $scenario['verbosity'] ?? 1];
$GLOBALS['probe_log']      = [];
$_SESSION                  = $scenario['session'] ?? [];

foreach (['boost_determine_caching_state', 'boost_prep_graph_array', 'boost_error_handler'] as $function) {
	cacti_fixture_source_function($root . '/lib/boost.php', $function, '');
}

$before = error_reporting();
$result = match ($scenario['call']) {
	'state'   => boost_determine_caching_state(),
	'prep'    => boost_prep_graph_array($scenario['graph'] ?? []),
	'handler' => boost_error_handler((int) $scenario['error'][0], (string) $scenario['error'][1], 'file.php', 12),
};

// A handler left installed, or a changed error level, would affect every later caller.
$installed = set_error_handler(static fn () : bool => true);
restore_error_handler();

print json_encode([
	'result'        => $result,
	'log'           => $GLOBALS['probe_log'],
	'error_level'   => error_reporting() === $before,
	'handler_left'  => $installed,
], JSON_THROW_ON_ERROR);
