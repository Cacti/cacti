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
 * The realtime poller (cmd_realtime.php) and the remote agent
 * (remote_agent.php) run a script item through exec_poll() with the row of
 * poller_item as they read it, which does not say whether the data source
 * has a Data Query.  The origin of the command is then not known, and the
 * log masking takes it as made from an input string: a command that no
 * current data input method produces has every quoted word masked, also
 * when it is one of a Data Query.  The only lines of these two callers that
 * show a command are the warnings of a script that fails.
 *
 * The code of both callers is loaded unchanged: the function of the remote
 * agent, and the item switch of the realtime poller from its own lines.
 * Only logging, the request and the database are replaced.
 */

namespace CactiPollerInputSecretCallersFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', 'unix');
}

$GLOBALS['input_callers_log']   = [];
$GLOBALS['input_callers_items'] = [];

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['input_callers_log'][] = $string;
}

function read_config_option($name, $force = false) {
	return ['log_verbosity' => POLLER_VERBOSITY_MEDIUM, 'script_timeout' => 5][$name] ?? '';
}

function get_selective_log_level() : mixed {
	return -1;
}

function gnrv(string $name, mixed $default = '') : mixed {
	return ['local_data_ids' => array_keys($GLOBALS['input_callers_items']), 'poller_id' => '1'][$name] ?? $default;
}

function gfrv(string $name) : mixed {
	return 7;
}

function input_validate_input_number(mixed $value, string $name = '') : void {
}

// one data input method with a password field; the items are read as the
// callers read them, every column of poller_item and nothing else
function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	if (str_contains($sql, 'FROM data_input AS di')) {
		$rows = [];

		foreach (['host' => 'hostname', 'port' => '', 'password' => ''] as $data_name => $type_code) {
			$rows[] = ['id' => 1, 'input_string' => '<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password>', 'data_name' => $data_name, 'type_code' => $type_code];
		}

		return $rows;
	}

	// the HTTP rows of the request, and then the rows of one data source
	return str_contains($sql, 'action = ?') ? [] : [$GLOBALS['input_callers_items'][$params[1]]];
}

if (!function_exists(__NAMESPACE__ . '\\poll_for_data')) {
	foreach (['poller_redact_snmp_secrets', 'poller_input_field_is_secret', 'poller_secret_input_pattern', 'poller_secret_input_key', 'poller_secret_input_methods', 'poller_secret_input_patterns', 'poller_redact_input_secrets', 'poller_redact_input_output', 'poller_log_level_enabled', 'script_server_log_level_enabled', 'exec_poll', 'exec_with_timeout'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
	}

	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/remote_agent.php', 'poll_for_data', __NAMESPACE__);
}

/**
 * Runs the item switch of cmd_realtime.php, from its own lines, for one item.
 *
 * @param array $item The poller item row.
 *
 * @return mixed The output that the switch leaves for the item.
 */
function input_callers_realtime(array $item) : mixed {
	preg_match('/^\t+switch \(\$item\[\'action\'\]\) \{\n.*?^\t{5}\}\n/ms', (string) file_get_contents(dirname(__DIR__, 4) . '/cmd_realtime.php'), $switch);

	$file = (string) tempnam(sys_get_temp_dir(), 'cacti-realtime-');

	file_put_contents($file, "<?php\nnamespace " . __NAMESPACE__ . ";\n" . $switch[0]);

	$using_proc_function = false;
	$output              = null;

	try {
		require $file;
	} finally {
		unlink($file);
	}

	return $output;
}

beforeEach(function () {
	// three scripts that fail and repeat their last argument
	$this->scripts = sys_get_temp_dir() . '/cacti-callers-' . bin2hex(random_bytes(6)) . '/scripts';

	mkdir($this->scripts, 0700, true);

	foreach (['in.php', 'old.php', 'query.php'] as $script) {
		file_put_contents($this->scripts . '/' . $script, '<?php fwrite(STDERR, "refused " . end($argv)); exit(3);');
	}

	$prefix = PHP_BINARY . ' -q ' . $this->scripts;

	// a row of poller_item, as SELECT * returns it
	$row = ['poller_id' => 1, 'host_id' => 7, 'present' => 1, 'hostname' => 'host1', 'snmp_community' => '', 'snmp_version' => 0, 'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_engine_id' => '', 'snmp_port' => 161, 'snmp_timeout' => 500, 'rrd_name' => 'out', 'rrd_path' => '/rra/out.rrd', 'rrd_num' => 1, 'rrd_step' => 300, 'rrd_next_step' => 0, 'arg2' => '', 'arg3' => '', 'action' => POLLER_ACTION_SCRIPT];

	$GLOBALS['input_callers_log']   = [];
	$GLOBALS['input_callers_items'] = [
		// a command of the current method, one that the method no longer
		// produces, and one of a Data Query
		11 => ['local_data_id' => 11, 'arg1' => "$prefix/in.php 'host1' '6379' 'hidden-value'"] + $row,
		12 => ['local_data_id' => 12, 'arg1' => "$prefix/old.php 'host1' 'hidden-value'"] + $row,
		13 => ['local_data_id' => 13, 'arg1' => "$prefix/query.php 'host1' 'get' 'eth0'"] + $row,
	];

	$this->expected = [
		"WARNING: Command '$prefix/in.php 'host1' '6379' '********'' exited with code 3, stderr: refused ********",
		"WARNING: Script:$prefix/in.php 'host1' '6379' '********', ErrorCode:3, Output:",
		"WARNING: Command '$prefix/old.php '********' '********'' exited with code 3, stderr: refused ********",
		"WARNING: Script:$prefix/old.php '********' '********', ErrorCode:3, Output:",
		// the origin is not known here, so the arguments of the Data Query are masked as well
		"WARNING: Command '$prefix/query.php '********' '********' '********'' exited with code 3, stderr: refused ********",
		"WARNING: Script:$prefix/query.php '********' '********' '********', ErrorCode:3, Output:",
	];
});

afterEach(function () {
	foreach (['in.php', 'old.php', 'query.php'] as $script) {
		unlink($this->scripts . '/' . $script);
	}

	rmdir($this->scripts);
	rmdir(dirname($this->scripts));
});

test('the remote agent logs a failing script with its secret field masked, and every quoted word of a command that no current method produces', function () {
	ob_start();

	$returned = poll_for_data();
	$response = json_decode((string) ob_get_clean(), true);

	expect($returned)->toBeFalse()
		->and(array_column($response, 'value'))->toBe(['U', 'U', 'U'])
		->and(array_column($response, 'local_data_id'))->toBe([11, 12, 13])
		->and($GLOBALS['input_callers_log'])->toBe($this->expected);
});

test('the realtime poller logs a failing script with its secret field masked, and every quoted word of a command that no current method produces', function () {
	foreach ($GLOBALS['input_callers_items'] as $item) {
		expect(input_callers_realtime($item))->toBe('U');
	}

	expect($GLOBALS['input_callers_log'])->toBe($this->expected);
});
