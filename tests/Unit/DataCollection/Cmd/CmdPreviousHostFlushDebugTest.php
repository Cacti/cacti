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
 * When cmd.php reaches the next device it writes the previous device's
 * values and logs that write for the previous device. The log level must
 * follow the device debug setting of that previous device, not of the device
 * that is about to be polled. The unchanged log statement of cmd.php runs
 * here with a recording debug_level().
 */

namespace CmdPreviousHostFlushDebugFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function debug_level($host_id, $level) {
	$GLOBALS['cmd_flush_debug_hosts'][] = $host_id;

	return $level;
}

function cacti_log($message, $output = false, $environ = '', $level = 0) {
	$GLOBALS['cmd_flush_debug_log'][] = $message;
}

test('the write of the previous device is logged at that device\'s debug level', function () {
	$GLOBALS['cmd_flush_debug_hosts'] = array();
	$GLOBALS['cmd_flush_debug_log']   = array();

	\cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/cmd.php',
		__NAMESPACE__,
		'/if \(\$last_host != \'\'\) \{.*?if \(\$output_count > 0\) \{\s*(cacti_log\("Device\[\$last_host\] Writing [^\n]*)/s',
		array('last_host' => 7, 'host_id' => 8, 'output_count' => 3, 'print_data_to_stdout' => false)
	);

	expect($GLOBALS['cmd_flush_debug_log'])->toBe(array('Device[7] Writing 3 items to Poller Output Table'))
		->and($GLOBALS['cmd_flush_debug_hosts'])->toBe(array(7));
});
