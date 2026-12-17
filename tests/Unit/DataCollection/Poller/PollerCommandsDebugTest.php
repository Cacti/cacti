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
 * poller_commands.php --debug prints its progress and starts its children with
 * --debug too.
 */

namespace PollerCommandsDebugTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_config_option($name) {
	return '/usr/bin/php';
}

function cacti_escapeshellcmd($command) {
	return $command;
}

function cacti_escapeshellarg($arg) {
	return "'" . $arg . "'";
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
}

function exec_background($command, $args) {
	$GLOBALS['commands_debug_launch'] = $args;
}

if (!function_exists(__NAMESPACE__ . '\\commands_debug')) {
	foreach (array('commands_debug', 'commands_launch_child') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller_commands.php', $function, __NAMESPACE__);
	}
}

beforeEach(function () {
	$this->debug  = $GLOBALS['debug'] ?? null;
	$this->config = $GLOBALS['config'];

	$GLOBALS['config']['base_path'] = '/cacti';
});

afterEach(function () {
	$GLOBALS['debug']  = $this->debug;
	$GLOBALS['config'] = $this->config;

	unset($GLOBALS['commands_debug_launch']);
});

it('prints its progress only with --debug', function ($debug, $output) {
	$GLOBALS['debug'] = $debug;

	ob_start();
	commands_debug('Polling Starting');

	expect(ob_get_clean())->toBe($output);
})->with(array(
	'debug'    => array(true, 'COMMANDS: Polling Starting' . PHP_EOL),
	'no debug' => array(false, ''),
));

it('passes --debug to its children only with --debug', function ($debug, $args) {
	$GLOBALS['debug'] = $debug;

	ob_start();
	commands_launch_child(12);
	ob_end_clean();

	expect($GLOBALS['commands_debug_launch'])->toBe($args);
})->with(array(
	'debug'    => array(true, "'/cacti/poller_commands.php' --child=12 --debug"),
	'no debug' => array(false, "'/cacti/poller_commands.php' --child=12"),
));
