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
 * The package Differences view read the installed file named by the request.
 * It now compares only a script or resource file of the imported package, by
 * the name the package gives it, and touches no file for any other name.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/* returns what the Differences view shows for the file name, with the paths it used on disk */
function package_diff_file_probe(string $filename) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/PackageDiffFileProbe.php', array($filename));
}

test('a script of the package is compared with the installed one', function () {
	$diff = package_diff_file_probe('scripts/diskfree.sh');

	expect($diff['output'])->toStartWith('diff of ')
		->and($diff['disk'])->toBe(array(array('is_file', 'scripts/diskfree.sh'), array('file_get_contents', 'scripts/diskfree.sh')));
});

test('a new script of the package has no installed file to compare', function () {
	$diff = package_diff_file_probe('scripts/new_script.php');

	expect($diff['output'])->toBe('Old file does not exist')
		->and($diff['disk'])->toBe(array(array('is_file', 'scripts/new_script.php')));
});

test('a file name that leaves the Cacti directory touches no file', function ($filename) {
	$diff = package_diff_file_probe($filename);

	expect($diff['output'])->toBe('<h3>Error: Invalid file path.</h3>')
		->and($diff['disk'])->toBe(array());
})->with(array(
	'listed with ../'          => array('scripts/../include/config.php'),
	'not listed, with ../'     => array('../../etc/passwd'),
	'not listed, inside Cacti' => array('scripts/cacti_user_stats.php'),
	'listed, not installable'  => array('include/config.php'),
));
