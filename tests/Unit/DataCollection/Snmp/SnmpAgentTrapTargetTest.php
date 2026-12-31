<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * snmptrap reads its options before the receiver argument. The options end
 * with '--', so a receiver reaches it as a receiver whatever its stored
 * hostname looks like. The command handed to the shell is parsed by a real
 * shell to get the argv snmptrap would receive.
 */

namespace SnmpAgentTrapTargetTest;

const SNMPAGENT_EVENT_SEVERITY_LOW      = 1;
const SNMPAGENT_EVENT_SEVERITY_MEDIUM   = 2;
const SNMPAGENT_EVENT_SEVERITY_HIGH     = 3;
const SNMPAGENT_EVENT_SEVERITY_CRITICAL = 4;
const POLLER_VERBOSITY_NONE             = 1;
const POLLER_VERBOSITY_MEDIUM           = 3;
const CACTI_SERVER_OS                   = 'unix';

/* the notification includes the poller library; an empty one stands in for it */
\define(__NAMESPACE__ . '\CACTI_PATH_LIBRARY', sys_get_temp_dir() . '/cacti-trap-target-' . getmypid());

if (!is_dir(CACTI_PATH_LIBRARY)) {
	mkdir(CACTI_PATH_LIBRARY, 0700, true);
}

file_put_contents(CACTI_PATH_LIBRARY . '/poller.php', "<?php\n");

function read_config_option($name) {
	return $name == 'path_snmptrap' ? '/usr/bin/snmptrap' : '';
}

function db_fetch_cell_prepared($sql, $params) {
	return '.1.3.6.1.4.1.500.1';
}

function db_fetch_assoc_prepared($sql, $params) {
	return str_contains($sql, 'snmpagent_managers') ? $GLOBALS['trap_target_managers'] : [];
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function cacti_strtolower($value) {
	return strtolower($value);
}

function cacti_log($message, $output, $environ, $level) {
	return true;
}

function cacti_escapeshellcmd($command) {
	return escapeshellcmd($command);
}

function cacti_escapeshellarg_cmd($value) {
	return escapeshellarg($value);
}

function exec_background($command, $args) {
	$GLOBALS['trap_target_commands'][] = $args;
}

function sql_save($save, $table) {
	return 1;
}

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/snmpagent.php');

if ($source === false || preg_match('/function snmpagent_notification\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract snmpagent_notification() for the trap target test.');
}

/* the function is read from the tracked source, as SnmpAgentNotificationReceiverTest does */
eval('namespace SnmpAgentTrapTargetTest;' . $matches[0]);

beforeEach(function () {
	$this->trapTargetConfig          = $GLOBALS['config'] ?? null;
	$GLOBALS['config']               = [];
	$GLOBALS['trap_target_commands'] = [];
});

afterEach(function () {
	$GLOBALS['config'] = $this->trapTargetConfig;
});

afterAll(function () {
	@unlink(CACTI_PATH_LIBRARY . '/poller.php');
	@rmdir(CACTI_PATH_LIBRARY);
});

test('every SNMP version ends the snmptrap options before the receiver', function (array $manager) {
	$GLOBALS['trap_target_managers'] = [$manager + [
		'id'                   => 1,
		'hostname'             => '-nms.example',
		'snmp_port'            => 162,
		'snmp_community'       => 'public',
		'snmp_message_type'    => 1,
		'snmp_username'        => 'user',
		'snmp_password'        => '',
		'snmp_priv_passphrase' => '',
		'snmp_auth_protocol'   => '',
		'snmp_priv_protocol'   => '',
		'snmp_engine_id'       => '0x80001f8880',
	]];

	expect(snmpagent_notification('cactiNotifyDeviceDown', 'CACTI-MIB', [], SNMPAGENT_EVENT_SEVERITY_HIGH))->toBeTrue()
		->and($GLOBALS['trap_target_commands'])->toHaveCount(1);

	$args     = explode("\n", rtrim(shell_exec("printf '%s\\n' " . $GLOBALS['trap_target_commands'][0]), "\n"));
	$receiver = array_search('-nms.example:162', $args, true);

	expect($receiver)->not->toBeFalse()
		->and($args[$receiver - 1])->toBe('--');
})->with([
	'version 1'  => [['snmp_version' => 1]],
	'version 2c' => [['snmp_version' => 2]],
	'version 3'  => [['snmp_version' => 3]],
])->skip(PHP_OS_FAMILY === 'Windows', 'the argv check needs a POSIX shell');
