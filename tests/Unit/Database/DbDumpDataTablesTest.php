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
 * db_dump_data() documents its tables as a string, and handles an array of
 * them too.  It trimmed the argument before it looked at its type, so an array
 * raised a TypeError on PHP 8.
 *
 * The dump program is run for real; where it is not installed the shell
 * reports that, and the function returns that status.
 */

namespace DbDumpDataTablesTest;

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['db_dump_data_log'][] = $message;
}

function cacti_escapeshellarg($string) {
	return escapeshellarg($string);
}

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/database.php', 'db_dump_data', __NAMESPACE__);

beforeEach(function () {
	$this->output = tempnam(sys_get_temp_dir(), 'cacti-dump-');

	$GLOBALS['db_dump_data_log'] = array();
});

afterEach(function () {
	unlink($this->output);

	unset($GLOBALS['db_dump_data_log']);
});

it('runs the dump for tables given as a string or as an array', function ($tables) {
	$status = db_dump_data('cacti', $tables, array('user' => 'cacti', 'password' => 'unused'), $this->output);

	expect($status)->toBeInt()
		->and($GLOBALS['db_dump_data_log'])->toBe($status === 0 ? array() : array("ERROR: mysqldump failed with exit code $status for database 'cacti'"));
})->with(array(
	'a string'       => array('settings version'),
	'an array'       => array(array('settings', 'version')),
	'an empty array' => array(array()),
));
