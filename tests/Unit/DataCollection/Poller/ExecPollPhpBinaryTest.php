<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* exec_poll_php() runs a PHP script without the script server when it is called without one.
 * The PHP binary path is a setting, and is escaped for the shell the way every other command
 * line built from path_php_binary escapes it. The unchanged function runs here with popen()
 * recording the command line it receives. */

namespace ExecPollPhpBinaryFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const PHP_PATH = '/opt/php bin/php;x';

function read_config_option($name, $force = false) {
	return PHP_PATH;
}

function cacti_escapeshellcmd($value) {
	return escapeshellcmd($value);
}

function popen($command, $mode) {
	$GLOBALS['exec_poll_php_command'] = $command;

	return \fopen('php://memory', 'r');
}

function pclose($fp) {
	return \fclose($fp);
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', 'exec_poll_php', __NAMESPACE__);

test('exec_poll_php() escapes the PHP binary of a script run without the script server', function () {
	$saved = array_key_exists('config', $GLOBALS) ? array($GLOBALS['config']) : array();

	$GLOBALS['config']['cacti_server_os'] = 'unix';

	try {
		exec_poll_php('/var/www/cacti/scripts/fixture.php 1', false, array(), false);
	} finally {
		if (count($saved)) {
			$GLOBALS['config'] = $saved[0];
		} else {
			unset($GLOBALS['config']);
		}
	}

	expect($GLOBALS['exec_poll_php_command'])->toBe(escapeshellcmd(PHP_PATH) . ' /var/www/cacti/scripts/fixture.php 1');
});
