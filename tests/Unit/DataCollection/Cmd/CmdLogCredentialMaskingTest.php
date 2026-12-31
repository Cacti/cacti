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
 * cmd.php logs the script and Script Server commands it runs, and those
 * commands carry the device SNMP credentials, as do the recache commands it
 * logs while checking a device for reindexing.  A script data input method can
 * also take a secret of its own, such as a password field, which is masked by
 * its position in the command.  collect_device_data(),
 * ping_and_reindex_check() and the masking helper are loaded unchanged into a
 * fixture namespace; only logging, configuration, the database, ping, SNMP and
 * the command execution boundary are replaced.
 */

namespace CactiCmdDeviceFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/Helpers/CmdDeviceStubs.php';
require_once dirname(__DIR__, 4) . '/lib/script_server.php';

$GLOBALS['cmd_mask_log'] = [];

// the script data input methods; the patterns made from them are kept for the process
$GLOBALS['cmd_device_inputs'] = [
	['id' => 1, 'input_string' => '<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', 'data_name' => 'host', 'type_code' => 'hostname'],
	['id' => 1, 'input_string' => '<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', 'data_name' => 'port', 'type_code' => ''],
	['id' => 1, 'input_string' => '<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', 'data_name' => 'password', 'type_code' => ''],
];

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['cmd_mask_log'][] = $string;
}

// counts the pattern matches of the functions below, to show what a line that
// is not written costs
function preg_match(string $pattern, string $subject, &$matches = null, int $flags = 0, int $offset = 0) : int|false {
	$GLOBALS['cmd_mask_matches'] = ($GLOBALS['cmd_mask_matches'] ?? 0) + 1;

	return \preg_match($pattern, $subject, $matches, $flags, $offset);
}

function exec_poll(string $command, int $timeout = 5, array $item = []) : string {
	return $GLOBALS['cmd_device_reply'] . "\n";
}

if (!function_exists(__NAMESPACE__ . '\\collect_device_data')) {
	foreach (['poller_redact_snmp_secrets', 'poller_input_field_is_secret', 'poller_secret_input_pattern', 'poller_secret_input_key', 'poller_secret_input_methods', 'poller_secret_input_patterns', 'poller_redact_input_secrets', 'poller_redact_input_output', 'poller_redact_script_item', 'poller_log_level_enabled', 'script_server_log_level_enabled'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
	}

	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cmd.php', 'collect_device_data', __NAMESPACE__);
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cmd.php', 'ping_and_reindex_check', __NAMESPACE__);
}

beforeEach(function () {
	$GLOBALS['cmd_mask_log']           = [];
	$GLOBALS['cmd_mask_matches']       = 0;
	$GLOBALS['cmd_device_reindex']     = [];
	$GLOBALS['cmd_device_verbosity']   = POLLER_VERBOSITY_DEBUG;
	$GLOBALS['print_data_to_stdout']   = false;
	$GLOBALS['using_proc_function']    = true;
	$GLOBALS['pipes']                  = [];
	$GLOBALS['cactiphp']               = null;
});

foreach ([POLLER_ACTION_SCRIPT => 'script', POLLER_ACTION_SCRIPT_PHP => 'script server'] as $action => $label) {
	foreach (['U', 'not a number', '42'] as $reply) {
		test("cmd.php masks the credentials when it logs a $label reply of '$reply'", function () use ($action, $reply) {
			$GLOBALS['cmd_device_reply'] = $reply;

			$item = [
				'local_data_id'        => 3,
				'host_id'              => 7,
				'action'               => $action,
				'snmp_community'       => 'c0mm',
				'snmp_password'        => "zq'xw",
				'snmp_priv_passphrase' => '',
				'arg1'                 => '/opt/cacti/scripts/ss_x.php ss_x ' . \cacti_escapeshellarg('c0mm') . ' ' . \cacti_escapeshellarg("zq'xw"),
			];
			$error_ds = [];

			collect_device_data($item, $error_ds, 25);

			$log = implode("\n", $GLOBALS['cmd_mask_log']);

			expect($log)->not->toContain('c0mm')
				->and($log)->not->toContain('zq')
				->and($log)->not->toContain('xw')
				->and($log)->toContain('ss_x.php ss_x ')
				->and($log)->toContain($action == POLLER_ACTION_SCRIPT ? '] SCRIPT: /opt' : '] SERVER: /opt');

			if ($reply !== '42') {
				expect($log)->toContain('DS[3] ' . ($action == POLLER_ACTION_SCRIPT ? 'SCRIPT' : 'SERVER') . ': /opt');
			}

			// a bad reply is logged twice, as a warning and with the timing
			expect(substr_count($log, '********'))->toBe($reply === '42' ? 2 : 4);
		});
	}
}

foreach ([POLLER_ACTION_SCRIPT => 'SCRIPT', POLLER_ACTION_SCRIPT_PHP => 'SERVER'] as $action => $type) {
	foreach (['U', 'not a number', '42'] as $reply) {
		test("cmd.php masks a password input field by its position when it logs a $type reply of '$reply'", function () use ($action, $type, $reply) {
			$GLOBALS['cmd_device_reply'] = $reply;

			// the password has the value of the port, and the device has no credentials
			$item = [
				'local_data_id' => 4,
				'host_id'       => 7,
				'action'        => $action,
				'arg1'          => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' '6379' ok",
			];
			$error_ds = [];

			collect_device_data($item, $error_ds, 25);

			$lines = $GLOBALS['cmd_mask_log'];

			// a bad reply is logged twice, as a warning and with the timing
			expect($lines)->toHaveCount($reply === '42' ? 1 : 2);

			foreach ($lines as $line) {
				expect($line)->toContain("] $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: ");
			}
		});
	}
}

foreach ([POLLER_ACTION_SCRIPT => 'SCRIPT', POLLER_ACTION_SCRIPT_PHP => 'SERVER'] as $action => $type) {
	test("cmd.php masks a password input field that a $type repeats in its reply", function (string $secret, string $reply, string $logged) use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = $reply;

		$item = [
			'local_data_id' => 4,
			'host_id'       => 7,
			'action'        => $action,
			'arg1'          => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' " . \cacti_escapeshellarg($secret) . ' ok',
		];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		$lines = $GLOBALS['cmd_mask_log'];

		// the reply is logged with the timing, and as a warning when it is not valid
		expect($lines)->not->toBeEmpty();

		foreach ($lines as $line) {
			expect($line)->toEndWith("] $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: $logged");
		}
	})->with([
		'a value'          => ['hidden-value', 'error: no login for hidden-value', 'error: no login for ********'],
		'a quote'          => ["hid'den", "error: no login for hid'den", 'error: no login for ********'],
		'a short value'    => ['63', 'error: no login on 6379', '********'],
		'a name and value' => ['hidden-value', 'error:hidden-value', 'error:********'],
	]);

	test("cmd.php logs the reply of a $type as it was validated", function (string $reply, array $logged) use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = $reply;

		$item = [
			'local_data_id' => 4,
			'host_id'       => 7,
			'action'        => $action,
			'arg1'          => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok",
		];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		$outputs = array_map(function ($line) {
			return substr($line, strpos($line, ', output: '));
		}, $GLOBALS['cmd_mask_log']);

		expect($outputs)->toBe($logged);
	})->with([
		'text around a number' => ['bad login 42', [', output: 42']],
		'text alone'           => ['no login', [', output: U', ', output: U']],
		'a number'             => ['42', [', output: 42']],
	]);

	test("cmd.php masks the reply of a $type before the validation changes a value in it", function (string $secret, string $reply, array $logged) use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = $reply;

		$item = [
			'local_data_id' => 4,
			'host_id'       => 7,
			'action'        => $action,
			'arg1'          => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' " . \cacti_escapeshellarg($secret) . ' ok',
		];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		$outputs = array_map(function ($line) {
			return substr($line, strpos($line, ', output: '));
		}, $GLOBALS['cmd_mask_log']);

		expect($outputs)->toBe($logged);
	})->with([
		// the validation keeps the digits of a reply of words, and trims a quote at its end
		'digits in the value'         => ['Tok15Zq', 'no login for Tok15Zq', [', output: no login for ********']],
		'a value of digits and words' => ['p4815x', 'bad p4815x', [', output: bad ********']],
		'a quote that ends the value' => ['hidden-value"', 'error:hidden-value"', [', output: error:********']],
		'a reply that is not valid'   => ['hidden-value', 'no login for hidden-value', [', output: no login for ********', ', output: no login for ********']],
	]);
}

foreach ([POLLER_ACTION_SCRIPT => 'SCRIPT', POLLER_ACTION_SCRIPT_PHP => 'SERVER'] as $action => $type) {
	test("cmd.php masks a device credential that a $type repeats in its reply", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = "error: no reply for c0mmunity with auth'pass";

		$item = [
			'local_data_id'        => 4,
			'host_id'              => 7,
			'action'               => $action,
			'arg1'                 => "/usr/bin/php -q /opt/cacti/scripts/q.php 'host1' 'c0mmunity' " . \cacti_escapeshellarg("auth'pass"),
			'snmp_community'       => 'c0mmunity',
			'snmp_password'        => "auth'pass",
			'snmp_priv_passphrase' => '',
			// a Data Query passes the credentials of the device to its script
			'snmp_query_id'        => '2',
		];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		expect($GLOBALS['cmd_mask_log'])->not->toBeEmpty();

		foreach ($GLOBALS['cmd_mask_log'] as $line) {
			expect($line)->toEndWith("] $type: /usr/bin/php -q /opt/cacti/scripts/q.php host1 ******** ********, output: error: no reply for ******** with ********");
		}
	});
}

foreach ([POLLER_ACTION_SCRIPT => 'SCRIPT', POLLER_ACTION_SCRIPT_PHP => 'SERVER'] as $action => $type) {
	test("cmd.php masks a device credential that contains the password input field of a $type whole", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = 'error: no login for xhidden-valuey';

		$item = [
			'local_data_id'        => 4,
			'host_id'              => 7,
			'action'               => $action,
			'arg1'                 => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok",
			'snmp_community'       => 'xhidden-valuey',
			'snmp_password'        => '',
			'snmp_priv_passphrase' => '',
		];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		expect($GLOBALS['cmd_mask_log'])->not->toBeEmpty();

		foreach ($GLOBALS['cmd_mask_log'] as $line) {
			expect($line)->toEndWith("] $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: error: no login for ********");
		}
	});

	test("cmd.php masks the reply of a $type in the recache log lines and keeps it for the assert", function (string $op, string $stored, string $logged) use ($action, $type) {
		// a reply that is not valid, with the password field across its twentieth
		// character and the device community after it
		$reply = 'reply of 1: hidden-value and c0mmunity';

		$GLOBALS['cmd_device_reply']    = $reply;
		$GLOBALS['cmd_device_executed'] = [];
		$GLOBALS['poller_id']           = 1;
		$GLOBALS['set_spike_kill']      = false;
		$GLOBALS['cmd_device_reindex']  = [
			['data_query_id' => 9, 'action' => $action, 'op' => $op, 'assert_value' => $stored, 'arg1' => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok"],
		];

		$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => 'c0mmunity', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];

		expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

		$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
			return str_contains($line, 'DQ[9]');
		}));
		$log = implode("\n", $GLOBALS['cmd_mask_log']);

		expect($lines)->toHaveCount(3)
			->and($log)->not->toContain('hidden')
			->and($log)->not->toContain('c0mm')
			->and($lines[0])->toEndWith('not valid. Partial Result: reply of 1: ********')
			->and($lines[1])->toEndWith("] RECACHE $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: reply of 1: ******** and ********")
			->and($lines[2])->toEndWith("] RECACHE ASSERT FAILED '$logged$op" . 'reply of 1: ******** and ********');

		// the assert failed on the reply as it came, which is also what is stored
		$updates = array_values(array_filter($GLOBALS['cmd_device_executed'], function ($statement) {
			return str_contains($statement[0], 'UPDATE poller_reindex');
		}));

		expect($updates)->toHaveCount(1)
			->and($updates[0][1][0])->toBe($reply);
	})->with([
		'equal'   => ['=', 'was hidden-value', 'was ********'],
		'less'    => ['<', 'was c0mmunity', 'was ********'],
		'greater' => ['>', 'a 42', 'a 42'],
	]);

	test("cmd.php masks the recache reply of a $type before the validation changes a value in it", function (string $secret, string $reply, string $logged, int $count) use ($action, $type) {
		$GLOBALS['cmd_device_reply']    = $reply;
		$GLOBALS['cmd_device_executed'] = [];
		$GLOBALS['poller_id']           = 1;
		$GLOBALS['set_spike_kill']      = false;
		$GLOBALS['cmd_device_reindex']  = [
			['data_query_id' => 9, 'action' => $action, 'op' => '=', 'assert_value' => '42', 'arg1' => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' " . \cacti_escapeshellarg($secret) . ' ok'],
		];

		$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];

		expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

		$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
			return str_contains($line, 'DQ[9]');
		}));

		// the output line and the assert line, after the partial result of a reply that is not valid
		expect($lines)->toHaveCount($count)
			->and(implode("\n", $lines))->not->toContain(trim($secret, '"'))
			->and($lines[$count - 2])->toEndWith(", output: $logged")
			->and($lines[$count - 1])->toEndWith("RECACHE ASSERT FAILED '42=$logged");

		if ($count === 3) {
			expect($lines[0])->toContain('Partial Result: ')
				->and(strlen(substr($lines[0], strpos($lines[0], 'Partial Result: ') + 16)))->toBeLessThanOrEqual(20);
		}
	})->with([
		'digits in the value'         => ['Tok15Zq', 'no login for Tok15Zq', 'no login for ********', 2],
		'a quote that ends the value' => ['hidden-value"', 'error:hidden-value"', 'error:********', 2],
		'a reply that is not valid'   => ['hidden-value', 'no login for hidden-value', 'no login for ********', 3],
	]);

	test("cmd.php logs the recache reply of a $type as it was validated", function () use ($action) {
		$GLOBALS['cmd_device_reply']    = 'bad login 42';
		$GLOBALS['cmd_device_executed'] = [];
		$GLOBALS['poller_id']           = 1;
		$GLOBALS['set_spike_kill']      = false;
		$GLOBALS['cmd_device_reindex']  = [
			['data_query_id' => 9, 'action' => $action, 'op' => '=', 'assert_value' => '41', 'arg1' => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok"],
		];

		$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];

		expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

		$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
			return str_contains($line, 'DQ[9]');
		}));

		expect($lines)->toHaveCount(2)
			->and($lines[0])->toEndWith(', output: 42')
			->and($lines[1])->toEndWith("RECACHE ASSERT FAILED '41=42");
	});
}

foreach ([POLLER_ACTION_SCRIPT => 'SCRIPT', POLLER_ACTION_SCRIPT_PHP => 'SERVER'] as $action => $type) {
	test("cmd.php masks nothing for a $type line that the log level drops", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = '42';

		$item = [
			'local_data_id'        => 4,
			'host_id'              => 7,
			'action'               => $action,
			'arg1'                 => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok",
			'snmp_community'       => 'c0mmunity',
			'snmp_password'        => '',
			'snmp_priv_passphrase' => '',
		];
		$error_ds = [];

		$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_LOW;

		collect_device_data($item, $error_ds, 25);

		expect($GLOBALS['cmd_mask_log'])->toBe([])
			->and($GLOBALS['cmd_mask_matches'])->toBe(0);

		// the same item at the level of the line
		$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_MEDIUM;

		collect_device_data($item, $error_ds, 25);

		expect($GLOBALS['cmd_mask_log'])->toHaveCount(1)
			->and($GLOBALS['cmd_mask_log'][0])->toEndWith("] $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: 42")
			->and($GLOBALS['cmd_mask_matches'])->toBeGreaterThan(0);
	});

	test("cmd.php masks the $type warning that is written at every level", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply']     = 'no login for hidden-value';
		$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_LOW;

		$item = [
			'local_data_id' => 4,
			'host_id'       => 7,
			'action'        => $action,
			'arg1'          => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok",
		];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		// the warning, and not the line with the timing
		expect($GLOBALS['cmd_mask_log'])->toHaveCount(1)
			->and($GLOBALS['cmd_mask_log'][0])->toStartWith('WARNING: Invalid Response')
			->and($GLOBALS['cmd_mask_log'][0])->toEndWith("] $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: no login for ********");
	});

	test("cmd.php masks nothing for a $type recache line that the log level drops", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply']    = '42';
		$GLOBALS['cmd_device_executed'] = [];
		$GLOBALS['poller_id']           = 1;
		$GLOBALS['set_spike_kill']      = false;
		$GLOBALS['cmd_device_reindex']  = [
			['data_query_id' => 9, 'action' => $action, 'op' => '=', 'assert_value' => '42', 'arg1' => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok"],
		];

		$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => 'c0mmunity', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];

		$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_LOW;

		expect(ping_and_reindex_check($item, false, 25))->toBeFalse()
			->and($GLOBALS['cmd_mask_matches'])->toBe(0);

		$GLOBALS['cmd_mask_log']         = [];
		$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_MEDIUM;

		expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

		$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
			return str_contains($line, 'DQ[9]');
		}));

		expect($lines)->toHaveCount(1)
			->and($lines[0])->toEndWith("] RECACHE $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: 42")
			->and($GLOBALS['cmd_mask_matches'])->toBeGreaterThan(0);
	});

	test("cmd.php masks the $type recache warnings that are written at every level", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply']     = 'no login for hidden-value';
		$GLOBALS['cmd_device_executed']  = [];
		$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_LOW;
		$GLOBALS['poller_id']            = 1;
		$GLOBALS['set_spike_kill']       = false;
		$GLOBALS['cmd_device_reindex']   = [
			['data_query_id' => 9, 'action' => $action, 'op' => '=', 'assert_value' => 'was hidden-value', 'arg1' => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok"],
		];

		$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];

		expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

		$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
			return str_contains($line, 'DQ[9]');
		}));

		// the partial result, cut to the length of the reply after its validation,
		// and the assert, and not the line with the command
		expect($lines)->toHaveCount(2)
			->and($lines[0])->toEndWith('Partial Result: n')
			->and($lines[1])->toEndWith("RECACHE ASSERT FAILED 'was ********=no login for ********");
	});
}

foreach ([POLLER_ACTION_SCRIPT => 'SCRIPT', POLLER_ACTION_SCRIPT_PHP => 'SERVER'] as $action => $type) {
	test("cmd.php masks every quoted word of a $type command that no current method produces, unless the item is one of a Data Query", function (string $command, string $logged, array $origin) use ($action, $type) {
		$GLOBALS['cmd_device_reply']        = 'no login for hidden-value';
		$GLOBALS['cmd_device_server_items'] = [];

		$item     = ['local_data_id' => 4, 'host_id' => 7, 'action' => $action, 'arg1' => $command] + $origin;
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		// the warning and the line with the timing
		expect($GLOBALS['cmd_mask_log'])->toHaveCount(2);

		foreach ($GLOBALS['cmd_mask_log'] as $line) {
			expect($line)->toEndWith("] $type: $logged, output: no login for ********");
		}

		// the Script Server call is given the item, for what it logs itself
		expect($GLOBALS['cmd_device_server_items'])->toBe($type === 'SERVER' ? [$item] : []);
	})->with([
		'the script of the method was changed'     => ["/usr/bin/php -q /opt/cacti/scripts/old.php 'host1' '6379' 'hidden-value' ok", '/usr/bin/php -q /opt/cacti/scripts/old.php ******** ******** ******** ok', ['snmp_query_id' => '0']],
		'the interpreter was changed'              => ["/usr/bin/env php /opt/cacti/scripts/moved.php 'host1' 'hidden-value'", '/usr/bin/env php /opt/cacti/scripts/moved.php ******** ********', ['snmp_query_id' => '0']],
		'a row that a remote poller does not have' => ["/usr/bin/env php /opt/cacti/scripts/moved.php 'host1' 'hidden-value'", '/usr/bin/env php /opt/cacti/scripts/moved.php ******** ********', ['snmp_query_id' => null]],
		'an item without the column'               => ["/usr/bin/env php /opt/cacti/scripts/moved.php 'host1' 'hidden-value'", '/usr/bin/env php /opt/cacti/scripts/moved.php ******** ********', []],
	]);

	test("cmd.php leaves the $type command of a Data Query item that no method produces as it is", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = '42';

		$item     = ['local_data_id' => 4, 'host_id' => 7, 'action' => $action, 'arg1' => "/opt/cacti/scripts/query.pl 'host1' 'get' 'in' 'eth0'", 'snmp_query_id' => '3'];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		expect($GLOBALS['cmd_mask_log'])->toHaveCount(1)
			->and($GLOBALS['cmd_mask_log'][0])->toEndWith("] $type: /opt/cacti/scripts/query.pl host1 get in eth0, output: 42");
	});

	test("cmd.php logs a $type command of a current method by position when the item was made from an input string", function () use ($action, $type) {
		$GLOBALS['cmd_device_reply'] = '42';

		$item     = ['local_data_id' => 4, 'host_id' => 7, 'action' => $action, 'arg1' => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok", 'snmp_query_id' => '0'];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		expect($GLOBALS['cmd_mask_log'])->toHaveCount(1)
			->and($GLOBALS['cmd_mask_log'][0])->toEndWith("] $type: /usr/bin/php -q /opt/cacti/scripts/in.php host1 6379 ******** ok, output: 42");
	});
}

foreach ([POLLER_ACTION_SCRIPT => 'SCRIPT', POLLER_ACTION_SCRIPT_PHP => 'SERVER'] as $action => $type) {
	test("cmd.php leaves a $type recache command as it is, whatever the first item of the device is", function (array $origin) use ($action, $type) {
		$GLOBALS['cmd_device_reply']    = '42';
		$GLOBALS['cmd_device_executed'] = [];
		$GLOBALS['poller_id']           = 1;
		$GLOBALS['set_spike_kill']      = false;
		$GLOBALS['cmd_device_reindex']  = [
			['data_query_id' => 9, 'action' => $action, 'op' => '=', 'assert_value' => '42', 'arg1' => PHP_BINARY . ' -r ' . escapeshellarg('print "42\n";') . " /opt/cacti/scripts/query.pl 'host1' index"],
		];

		$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => '', 'arg1' => "/opt/cacti/scripts/item.php 'host1'"] + $origin;

		$GLOBALS['cmd_device_server_items'] = [];

		expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

		$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
			return str_contains($line, 'DQ[9]');
		}));

		expect($lines)->toHaveCount(1)
			->and($lines[0])->toContain("RECACHE $type: ")
			->and($lines[0])->toContain('/opt/cacti/scripts/query.pl host1 index, output: 42');

		// the Script Server call is given the row as an item of its Data Query
		if ($type === 'SERVER') {
			expect($GLOBALS['cmd_device_server_items'])->toHaveCount(1)
				->and($GLOBALS['cmd_device_server_items'][0]['snmp_query_id'])->toBe(9)
				->and($GLOBALS['cmd_device_server_items'][0]['arg1'])->toBe($GLOBALS['cmd_device_reindex'][0]['arg1']);
		}
	})->with([
		'made from an input string' => [['snmp_query_id' => '0']],
		'one of a Data Query'       => [['snmp_query_id' => '3']],
		'not known'                 => [[]],
	]);
}

test('cmd.php withholds the reply of a script when the words of its command cannot be found', function () {
	$item   = ['arg1' => "/usr/bin/php -q /opt/cacti/scripts/in.php 'host1' '6379' 'hidden-value' ok", 'snmp_community' => 'c0mmunity'];
	$before = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];

	ini_set('pcre.jit', '0');
	ini_set('pcre.backtrack_limit', '1');

	try {
		$logged = @poller_redact_script_item($item['arg1'], $item, 'no login for hidden-value', 'U', 'was hidden-value');
		$empty  = @poller_redact_script_item($item['arg1'], $item, '', '', '');
	} finally {
		ini_set('pcre.jit', (string) $before[0]);
		ini_set('pcre.backtrack_limit', (string) $before[1]);
	}

	// the command, the reply and the stored reply, and nothing for an empty reply
	expect($logged)->toBe(['********', '********', '********'])
		->and($empty)->toBe(['********', '', '']);
});

test('cmd.php leaves the reply of an SNMP recache check as it is', function () {
	$GLOBALS['cmd_device_reply']    = '42';
	$GLOBALS['cmd_device_executed'] = [];
	$GLOBALS['poller_id']           = 1;
	$GLOBALS['set_spike_kill']      = false;
	$GLOBALS['cmd_device_reindex']  = [
		['data_query_id' => 9, 'action' => POLLER_ACTION_SNMP_COUNT, 'op' => '=', 'assert_value' => '42', 'arg1' => '.1.3.6.1.2.1.2.2.1.1'],
	];

	$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => '4', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];

	expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

	$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
		return str_contains($line, 'RECACHE ASSERT');
	}));

	expect($lines)->toHaveCount(1)
		->and($lines[0])->toEndWith("RECACHE ASSERT FAILED '42=1");
});

test('cmd.php masks the credentials in every recache log line that names the command', function () {
	$GLOBALS['cmd_device_reply'] = '42';
	$GLOBALS['poller_id']        = 1;
	$GLOBALS['set_spike_kill']   = false;

	$args = ' ' . \cacti_escapeshellarg('c0mm') . ' ' . \cacti_escapeshellarg("zq'xw");

	$GLOBALS['cmd_device_reindex'] = [];

	foreach ([
		POLLER_ACTION_SNMP             => 'RECACHE OID: ',
		POLLER_ACTION_SCRIPT           => 'RECACHE SCRIPT: ',
		POLLER_ACTION_SCRIPT_PHP       => 'RECACHE SERVER: ',
		POLLER_ACTION_SNMP_COUNT       => 'RECACHE OID COUNT: ',
		POLLER_ACTION_SCRIPT_COUNT     => 'RECACHE CMD COUNT: ',
		POLLER_ACTION_SCRIPT_PHP_COUNT => 'RECACHE SERVER COUNT: ',
	] as $action => $label) {
		$GLOBALS['cmd_device_reindex'][] = ['data_query_id' => $action, 'action' => $action, 'op' => '=', 'assert_value' => '42', 'arg1' => '/opt/cacti/scripts/ss_q.php ss_q' . $args];
	}

	$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => 'c0mm', 'snmp_password' => "zq'xw", 'snmp_priv_passphrase' => ''];

	expect(ping_and_reindex_check($item, false, 25))->toBeFalse();

	$lines = array_values(array_filter($GLOBALS['cmd_mask_log'], function ($line) {
		return strpos($line, 'ss_q.php') !== false;
	}));
	$log = implode("\n", $lines);

	expect($lines)->toHaveCount(6)
		->and($log)->not->toContain('c0mm')
		->and($log)->not->toContain('zq')
		->and($log)->not->toContain('xw')
		->and(substr_count($log, '********'))->toBe(12);

	foreach (['RECACHE OID: ', 'RECACHE SCRIPT: ', 'RECACHE SERVER: ', 'RECACHE OID COUNT: ', 'RECACHE CMD COUNT: ', 'RECACHE SERVER COUNT: '] as $label) {
		expect($log)->toContain($label . '/opt/cacti/scripts/ss_q.php ss_q ');
	}
});

test('cmd.php log arguments mask the item credentials', function () {
	$item = ['snmp_community' => 'pub', 'snmp_password' => 'pubpass', 'snmp_priv_passphrase' => ''];

	expect(poller_redact_snmp_secrets("/x/ss.php f 'h' 'pubpass' 'pub'", $item))->toBe("/x/ss.php f 'h' '********' '********'")
		->and(poller_redact_snmp_secrets('no secrets here', []))->toBe('no secrets here');
});

test('cmd.php log arguments mask a credential in its escaped forms', function (string $secret) {
	$item    = ['snmp_community' => '', 'snmp_password' => $secret, 'snmp_priv_passphrase' => ''];
	$command = implode(' ', ['f', \cacti_escapeshellarg('host1'), \cacti_escapeshellarg($secret), \cacti_escapeshellarg_cmd($secret, true, true)]);
	$masked  = poller_redact_snmp_secrets($command, $item);

	expect(substr_count($masked, '********'))->toBe(2)
		->and($masked)->toContain('host1');

	// no word of the credential survives, whatever escaping wrapped it
	foreach (preg_split('/[^A-Za-z]+/', $secret, -1, PREG_SPLIT_NO_EMPTY) as $word) {
		if (strlen($word) >= 4) {
			expect($masked)->not->toContain($word);
		}
	}
})->with([
	'apostrophe'   => ["it's'secret"],
	'double quote' => ['say"secret"'],
	'backslash'    => ['back\\slash\\secret'],
	'space'        => ['secret with spaces'],
	'cmd metachar' => ['a&b|c^d<e>(f)%g'],
]);

test('cmd.php log arguments mask a credential that contains another credential whole', function () {
	$item = ['snmp_community' => 'pub', 'snmp_password' => 'pubpubpass', 'snmp_priv_passphrase' => ''];

	expect(poller_redact_snmp_secrets("f 'pubpubpass' 'pub'", $item))->toBe("f '********' '********'");
});

test('cmd.php log arguments ignore empty credentials', function () {
	$item = ['snmp_community' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => '0'];

	expect(poller_redact_snmp_secrets("f '' 'x0y'", $item))->toBe("f '' 'x********y'")
		->and(poller_redact_snmp_secrets("f '' 'xy'", ['snmp_community' => '']))->toBe("f '' 'xy'");
});

/*
 * CACTI_SERVER_OS is a constant, so the win32 escaping forms are built and
 * masked in a separate process by tests/fixtures/PollerRedactSecretsWin32Probe.php.
 */
test('cmd.php log arguments mask a credential in its win32 escaped forms', function () {
	$secrets = [
		'apostrophe'   => "it's'secret",
		'double quote' => 'say"secret"',
		'backslash'    => 'back\\slash\\secret',
		'space'        => 'secret with spaces',
		'cmd metachar' => 'a&b|c^d<e>(f)%g',
		'percent'      => 'pa%ss%word',
	];

	$root    = dirname(__DIR__, 4);
	$process = proc_open(
		[PHP_BINARY, $root . '/tests/fixtures/PollerRedactSecretsWin32Probe.php'],
		[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes,
		$root
	);

	expect(is_resource($process))->toBeTrue();

	fwrite($pipes[0], json_encode($secrets));
	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, $stderr);

	$masked = json_decode($stdout, true);

	expect($masked)->toBeArray()->toHaveCount(18);

	foreach ($secrets as $label => $secret) {
		foreach (['win32', 'win32 cmd', 'win32 cmd strip'] as $form) {
			$command = $masked["$label/$form"];

			// the credential argument and the colon separated SNMPv3 field
			expect(substr_count($command, '********'))->toBe(2, "$label/$form: $command")
				->and($command)->toContain('"host1"')
				->and($command)->toContain(':SHA');

			// no word of the credential survives, whatever escaping wrapped it
			foreach (preg_split('/[^A-Za-z]+/', $secret, -1, PREG_SPLIT_NO_EMPTY) as $word) {
				if (strlen($word) >= 4) {
					expect($command)->not->toContain($word, "$label/$form: $command");
				}
			}
		}
	}
});
