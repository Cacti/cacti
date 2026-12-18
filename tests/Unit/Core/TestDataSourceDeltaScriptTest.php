<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * A script reporting the change since its previous run has nothing to report on
 * its first run. tests/fixtures/Core/TestDataSourceDeltaProbe.php runs the unchanged
 * test_data_source() with the script outputs of each run.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function test_data_source_delta(string $type, array ...$runs) : array {
	return test_data_source_delta_probe(array('type' => $type, 'runs' => $runs));
}

function test_data_source_delta_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/TestDataSourceDeltaProbe.php', array(json_encode($scenario)));
}

test('a script without a sample on its first run is run once more', function ($type, $first, $command) {
	[$run] = test_data_source_delta($type, array($first, 'reads:0 writes:12'));

	expect($run['result'])->toBeTrue()
		->and($run['commands'])->toBe(array($command, $command));
})->with(array(
	'script server' => array('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', 'reads:U writes:U', '/usr/bin/php -q /cacti/scripts/ss_delta.php 1'),
	'silent script server' => array('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', '', '/usr/bin/php -q /cacti/scripts/ss_delta.php 1'),
	'script'        => array('DATA_INPUT_TYPE_SCRIPT', 'U', '/cacti/scripts/ss_delta.php ss_delta 1'),
	'script with a newline' => array('DATA_INPUT_TYPE_SCRIPT', "U\n", '/cacti/scripts/ss_delta.php ss_delta 1'),
));

test('a valid first sample is not taken twice, and a second U still fails', function () {
	[$valid, $unknown] = test_data_source_delta('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER',
		array('reads:3 writes:4'),
		array('reads:U writes:U', 'reads:U writes:U', 'reads:1 writes:1'));

	expect($valid['result'])->toBeTrue()
		->and($valid['commands'])->toHaveCount(1)
		->and($unknown['result'])->toBeFalse()
		->and($unknown['commands'])->toHaveCount(2);
});

test('a script server value of zero is a valid sample', function ($output) {
	[$run] = test_data_source_delta('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', array($output, 'U'));

	expect($run['result'])->toBeTrue()
		->and($run['commands'])->toHaveCount(1);
})->with(array('zero' => array('0'), 'zero with a newline' => array("0\n")));

test('a script server script that does not exist is not run again', function () {
	[$run] = test_data_source_delta_probe(array('type' => 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', 'missing' => true, 'runs' => array(array('reads:0 writes:12'))));

	expect($run)->toBe(array('result' => false, 'commands' => array()));
});
