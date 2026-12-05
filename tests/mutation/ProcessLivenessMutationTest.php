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

test('cacti_process_extract_php_script must resolve relative paths against /proc/<pid>/cwd (Mutation Protection)', function () {
	$src = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/poller.php');

	expect($src)->toContain("'/cwd'");
	expect($src)->toContain('cacti_process_extract_php_script($other_cmdline, $pid)');
});

test('timeout_kill_registered_processes must pass false for same-script matching and verify Cacti task identity (Mutation Protection)', function () {
	$src = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/poller.php');

	expect($src)->toContain('function cacti_process_is_cacti_task(');
	expect($src)->toContain('cacti_process_still_running($proc_pid, false)');
});
