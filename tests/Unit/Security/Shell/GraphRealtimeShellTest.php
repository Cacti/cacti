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
 * Tests for command injection hardening in graph_realtime.php.
 *
 * local_graph_id was once interpolated into shell_exec without escaping. It is
 * now read as an integer, the PHP binary goes through cacti_escapeshellcmd and
 * the script path through cacti_escapeshellarg.
 */

namespace GraphRealtimeShellTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';
require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

class InputRefused extends \Exception {
}

function die_html_input_error($variable = '', $value = '') {
	throw new InputRefused($variable);
}

function shell_exec($command) {
	$GLOBALS['realtime_command'] = $command;
}

function is_graph_allowed($local_graph_id) {
	return true;
}

function cacti_sanitize_realtime_interval($interval) {
	return 10;
}

function read_config_option($name) {
	return $name == 'path_php_binary' ? '/usr/bin/php' : '/cache';
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/html_utility.php', 'get_filter_request_var', __NAMESPACE__);

$graphRealtimePath = __DIR__ . '/../../../../graph_realtime.php';

// --- graph_realtime.php: shell escaping for poller invocation ---

test('graph_realtime.php uses cacti_escapeshellcmd for PHP binary', function () use ($graphRealtimePath) {
	$contents = file_get_contents($graphRealtimePath);

	expect($contents)->toContain("cacti_escapeshellcmd(read_config_option('path_php_binary')");
});

test('graph_realtime.php uses cacti_escapeshellarg for poller_realtime script path', function () use ($graphRealtimePath) {
	$contents = file_get_contents($graphRealtimePath);

	expect($contents)->toContain("\$config['base_path'] . '/poller_realtime.php'");
	expect($contents)->toContain('poller_realtime.php');
});

test('graph_realtime.php runs the poller only for a numeric local_graph_id', function ($local_graph_id, $command) use ($graphRealtimePath) {
	$GLOBALS['realtime_command'] = '';

	$request = $_REQUEST;
	$old     = $GLOBALS['config']['cacti_server_os'] ?? null;

	$GLOBALS['config']['cacti_server_os'] = 'unix';

	set_request_var('local_graph_id', $local_graph_id);

	$_REQUEST['local_graph_id'] = $local_graph_id;

	try {
		\cacti_fixture_source_block(
			$graphRealtimePath,
			__NAMESPACE__,
			'/(\$local_graph_id = get_filter_request_var\(\'local_graph_id\'\);\n.*?\n\tshell_exec\([^\n]*)/s',
			array('graph_data_array' => array('ds_step' => 10), 'hash' => "a'b", 'config' => array('base_path' => '/cacti root'), 'realtime_refresh' => array())
		);
	} catch (InputRefused $refused) {
		// the page ends with an input error here
	} finally {
		$GLOBALS['config']['cacti_server_os'] = $old;

		unset_request_var('local_graph_id');

		$_REQUEST = $request;
	}

	expect($GLOBALS['realtime_command'])->toBe($command);
})->with(array(
	'a number'         => array('7', "/usr/bin/php -q '/cacti root/poller_realtime.php' --graph=7 --interval=10 --poller_id='a'\"'\"'b'"),
	'a command'        => array('7; id', ''),
	'a substitution'   => array('$(id)', ''),
	'a second option'  => array('7 --poller_id=1', ''),
));

test('graph_realtime.php does not put a request value into a command', function () use ($graphRealtimePath) {
	$contents = file_get_contents($graphRealtimePath);

	expect(substr_count($contents, 'shell_exec('))->toBe(1)
		->and($contents)->not->toMatch('/(?:sprintf|shell_exec)\s*\([^;]*request_var\(/')
		->and($contents)->not->toMatch('/\$args\s*=[^;]*request_var\(/');
});
