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
 * The poller masks the secret input fields of a script command by the data
 * input methods.  A remote poller receives its poller items when they are
 * saved and the data input tables with the full sync only, so it reads the
 * methods from the main database.  While there is no list of methods, every
 * quoted word of a command is masked.
 *
 * The production functions are loaded unchanged into a fixture namespace of
 * their own, so that the list starts empty; only logging and the database are
 * replaced.  The list is kept for the process once it is read, so the tests
 * run in the order of the states: no main database, a read that fails, a read
 * that succeeds.
 */

namespace CactiPollerInputSecretListFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$GLOBALS['input_list_log']   = [];
$GLOBALS['input_list_reads'] = [];
$GLOBALS['input_list_fail']  = false;

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['input_list_log'][] = $string;
}

// a script with a secret field, one without, and one that names no script
function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['input_list_reads'][] = $db_conn;

	if ($GLOBALS['input_list_fail']) {
		return false;
	}

	$rows = [];

	foreach ([
		1 => ['<path_cacti>/scripts/in.php <host> <password> ok', ['host', 'password']],
		2 => ['<path_cacti>/scripts/plain.php <host> <port>', ['host', 'port']],
		3 => ['<wrapper> <token>', ['wrapper', 'token']],
	] as $id => [$input_string, $data_names]) {
		foreach ($data_names as $data_name) {
			$rows[] = ['id' => $id, 'input_string' => $input_string, 'data_name' => $data_name, 'type_code' => ''];
		}
	}

	return $rows;
}

if (!function_exists(__NAMESPACE__ . '\\poller_redact_input_secrets')) {
	foreach (['poller_input_field_is_secret', 'poller_secret_input_pattern', 'poller_secret_input_key', 'poller_secret_input_methods', 'poller_secret_input_patterns', 'poller_redact_input_secrets'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
	}
}

beforeEach(function () {
	$this->poller_id  = $GLOBALS['config']['poller_id'] ?? null;
	$this->connection = $GLOBALS['remote_db_cnn_id'] ?? null;
	$this->main       = new \stdClass();

	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['remote_db_cnn_id']    = $this->main;
	$GLOBALS['input_list_log']      = [];
	$GLOBALS['input_list_fail']     = false;
});

afterEach(function () {
	$GLOBALS['remote_db_cnn_id'] = $this->connection;

	if ($this->poller_id === null) {
		unset($GLOBALS['config']['poller_id']);
	} else {
		$GLOBALS['config']['poller_id'] = $this->poller_id;
	}
});

test('a remote poller without its main database masks every quoted word of a command', function () {
	$GLOBALS['remote_db_cnn_id'] = false;

	// its own copy of the methods is not read
	expect(poller_redact_input_secrets("/c/scripts/in.php 'host1' 'hidden-value' ok"))->toBe(["/c/scripts/in.php '********' '********' ok", ['hidden-value', 'host1']])
		->and(poller_redact_input_secrets("/c/scripts/plain.php 'host1' '6379'")[0])->toBe("/c/scripts/plain.php '********' '********'")
		->and(poller_redact_input_secrets('C:/c/scripts/new.php "host1" "hidden value"')[0])->toBe('C:/c/scripts/new.php "********" "********"')
		->and(poller_redact_input_secrets('/c/scripts/query.pl host1 get')[0])->toBe('/c/scripts/query.pl host1 get')
		->and($GLOBALS['input_list_reads'])->toBe([])
		->and($GLOBALS['input_list_log'])->toBe([]);
});

test('a read of the methods that fails is not kept and masks every quoted word of a command', function () {
	$GLOBALS['input_list_fail'] = true;

	expect(poller_redact_input_secrets("/c/scripts/in.php 'host1' 'hidden-value' ok")[0])->toBe("/c/scripts/in.php '********' '********' ok")
		->and(poller_redact_input_secrets("/c/scripts/plain.php 'host1' '6379'")[0])->toBe("/c/scripts/plain.php '********' '********'")
		->and(poller_secret_input_patterns("/c/scripts/in.php 'host1'"))->toBeNull();

	// each call tried the read again, and the log has one notice
	expect($GLOBALS['input_list_reads'])->toHaveCount(3)
		->and($GLOBALS['input_list_log'])->toHaveCount(1)
		->and($GLOBALS['input_list_log'][0])->toStartWith('WARNING: Unable to read the Data Input Methods.');
});

test('a remote poller reads the methods from its main database and keeps them', function () {
	$reads = count($GLOBALS['input_list_reads']);

	// the secret field by its position, and a command of another shape whole
	expect(poller_redact_input_secrets("/c/scripts/in.php 'host1' 'hidden-value' ok"))->toBe(["/c/scripts/in.php 'host1' '********' ok", ['hidden-value']])
		->and(poller_redact_input_secrets("/c/scripts/in.php 'hidden-value' 'host1'")[0])->toBe("/c/scripts/in.php '********' '********'")
		->and($GLOBALS['input_list_reads'])->toHaveCount($reads + 1)
		->and($GLOBALS['input_list_reads'][$reads])->toBe($this->main)
		->and($GLOBALS['input_list_log'])->toBe([]);

	// the list is kept, also when a later read would fail
	$GLOBALS['input_list_fail'] = true;

	expect(poller_redact_input_secrets("/c/scripts/in.php 'host2' 'hidden-value' ok")[0])->toBe("/c/scripts/in.php 'host2' '********' ok")
		->and($GLOBALS['input_list_reads'])->toHaveCount($reads + 1);
});

test('a command that no method with a secret field can have made is not changed', function () {
	// a method without a secret field, and the command of a script Data Query
	expect(poller_redact_input_secrets("/c/scripts/plain.php 'host1' '6379'"))->toBe(["/c/scripts/plain.php 'host1' '6379'", []])
		->and(poller_redact_input_secrets('/c/scripts/query.pl \'host1\' get in "eth0"'))->toBe(['/c/scripts/query.pl \'host1\' get in "eth0"', []])
		->and(poller_secret_input_patterns("/c/scripts/plain.php 'host1' '6379'"))->toHaveCount(1);
});

test('a method that names no script is compared with every command', function () {
	// two quoted words alone are a command of the third method
	expect(poller_redact_input_secrets("'/opt/run.sh' 'hidden-value'"))->toBe(["'/opt/run.sh' '********'", ['hidden-value']])
		->and(poller_secret_input_patterns("/c/scripts/in.php 'host1' 'hidden-value' ok"))->toHaveCount(2);
});
