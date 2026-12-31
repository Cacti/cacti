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
 * The poller reads the data input methods once to mask the secret input
 * fields of a script command.  While that read fails, every quoted word of a
 * command is masked, the log says so once, and the read is tried again after
 * a minute at the earliest, so that a poller that logs many lines does not
 * send a statement for each of them.
 *
 * The production functions are loaded unchanged into a fixture namespace of
 * their own, so that the list starts empty; only logging, the database and
 * the clock are replaced.  The tests run in the order of the states: a read
 * that fails, then one that succeeds.
 */

namespace CactiPollerInputSecretReadFailureFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['input_failure_log']   = [];
$GLOBALS['input_failure_reads'] = 0;
$GLOBALS['input_failure_fail']  = true;
$GLOBALS['input_failure_clock'] = 1000;

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['input_failure_log'][] = $string;
}

function time() : int {
	return $GLOBALS['input_failure_clock'];
}

function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['input_failure_reads']++;

	if ($GLOBALS['input_failure_fail']) {
		return false;
	}

	return [
		['id' => 1, 'input_string' => '<path_cacti>/scripts/in.php <host> <password> ok', 'data_name' => 'host', 'type_code' => ''],
		['id' => 1, 'input_string' => '<path_cacti>/scripts/in.php <host> <password> ok', 'data_name' => 'password', 'type_code' => ''],
	];
}

if (!function_exists(__NAMESPACE__ . '\\poller_redact_input_secrets')) {
	foreach (['poller_input_field_is_secret', 'poller_secret_input_pattern', 'poller_secret_input_key', 'poller_secret_input_methods', 'poller_secret_input_patterns', 'poller_redact_input_secrets'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
	}
}

test('a read of the methods that fails is tried again after a minute and not for every line', function () {
	// 1,001 lines within the same minute
	for ($line = 0; $line <= 1000; $line++) {
		expect(poller_redact_input_secrets("/c/scripts/in.php 'host$line' 'hidden-value' ok")[0])->toBe("/c/scripts/in.php '********' '********' ok");
	}

	expect($GLOBALS['input_failure_reads'])->toBe(1)
		->and($GLOBALS['input_failure_log'])->toBe(['WARNING: Unable to read the Data Input Methods.  Every quoted argument of a script is masked in the log until they can be read.']);

	// the last second of the minute, and the first one after it
	$GLOBALS['input_failure_clock'] = 1059;

	expect(poller_redact_input_secrets("/c/scripts/plain.php 'host1' '6379'")[0])->toBe("/c/scripts/plain.php '********' '********'")
		->and($GLOBALS['input_failure_reads'])->toBe(1);

	$GLOBALS['input_failure_clock'] = 1060;

	expect(poller_secret_input_patterns("/c/scripts/in.php 'host1'"))->toBeNull()
		->and(poller_secret_input_patterns("/c/scripts/in.php 'host1'"))->toBeNull()
		->and($GLOBALS['input_failure_reads'])->toBe(2)
		->and($GLOBALS['input_failure_log'])->toHaveCount(1);
});

test('the methods are used as soon as a later read succeeds', function () {
	$GLOBALS['input_failure_fail'] = false;

	// still within the minute of the last failed read
	expect(poller_redact_input_secrets("/c/scripts/in.php 'host1' 'hidden-value' ok")[0])->toBe("/c/scripts/in.php '********' '********' ok")
		->and($GLOBALS['input_failure_reads'])->toBe(2);

	$GLOBALS['input_failure_clock'] = 1120;

	expect(poller_redact_input_secrets("/c/scripts/in.php 'host1' 'hidden-value' ok"))->toBe(["/c/scripts/in.php 'host1' '********' ok", ['hidden-value']])
		->and(poller_redact_input_secrets("/c/scripts/in.php 'host2' 'hidden-value' ok")[0])->toBe("/c/scripts/in.php 'host2' '********' ok")
		->and($GLOBALS['input_failure_reads'])->toBe(3)
		->and($GLOBALS['input_failure_log'])->toHaveCount(1);
});
