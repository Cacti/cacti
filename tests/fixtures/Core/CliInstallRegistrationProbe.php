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
 * Runs the unchanged registration block of cli/install_cacti.php or
 * cli/upgrade_database.php against recorded registry calls, and prints what
 * it printed and called as JSON. The script ends with its own exit status.
 *
 *   php CliInstallRegistrationProbe.php '{"script":"install","force":false,"clear":true,"held":false}'
 */

namespace CliInstallRegistrationProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['calls'] = array();

function cacti_process_registry_clear_stale($tasktype, $taskname, $taskid = 0) {
	$GLOBALS['calls'][] = "clear $tasktype $taskname $taskid";

	return true;
}

function register_process_start($tasktype, $taskname, $taskid = 0, $timeout = 300) {
	$GLOBALS['calls'][] = "register $tasktype $taskname $taskid $timeout";

	return empty($GLOBALS['scenario']['held']);
}

function register_shutdown_function($callback, ...$args) {
	if ($callback === 'unregister_process') {
		$GLOBALS['calls'][] = 'unregister at shutdown ' . implode(' ', $args);

		return;
	}

	\register_shutdown_function($callback, ...$args);
}

ob_start();

\register_shutdown_function(static function () : void {
	print json_encode(array('output' => ob_get_clean(), 'calls' => $GLOBALS['calls']));
});

$script = $root . '/cli/' . ($scenario['script'] == 'install' ? 'install_cacti.php' : 'upgrade_database.php');

\cacti_fixture_source_block($script, __NAMESPACE__, '/^(if \(\$clear_registration\) \{\n.*?^register_shutdown_function\(\'unregister_process\'[^\n]*\n)/ms', array(
	'force_install'      => $scenario['force'],
	'clear_registration' => $scenario['clear'],
));
