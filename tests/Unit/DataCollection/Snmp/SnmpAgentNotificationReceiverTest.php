<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace SnmpAgentNotificationReceiverTest;

const SNMPAGENT_EVENT_SEVERITY_LOW      = 1;
const SNMPAGENT_EVENT_SEVERITY_MEDIUM   = 2;
const SNMPAGENT_EVENT_SEVERITY_HIGH     = 3;
const SNMPAGENT_EVENT_SEVERITY_CRITICAL = 4;
const POLLER_VERBOSITY_NONE             = 1;
const POLLER_VERBOSITY_MEDIUM           = 3;

$GLOBALS['snmpagent_notification_logs'] = array();
$GLOBALS['snmpagent_event_severity']    = array(
	SNMPAGENT_EVENT_SEVERITY_LOW      => 'low',
	SNMPAGENT_EVENT_SEVERITY_MEDIUM   => 'medium',
	SNMPAGENT_EVENT_SEVERITY_HIGH     => 'high',
	SNMPAGENT_EVENT_SEVERITY_CRITICAL => 'critical'
);

function read_config_option($name) {
	return $name == 'path_snmptrap' ? '/usr/bin/snmptrap' : '';
}

function db_fetch_cell_prepared($sql, $params) {
	return '.1.3.6.1.4.1.500.1';
}

function db_fetch_assoc_prepared($sql, $params) {
	return str_contains($sql, 'snmpagent_managers') ? ($GLOBALS['snmpagent_notification_receivers'] ?? []) : [];
}

function cacti_strtolower($value) {
	return strtolower($value);
}

function cacti_escapeshellarg_cmd($argument) {
	return $argument;
}

function cacti_escapeshellcmd($command) {
	return $command;
}

function exec_background($filename, $args) {
	$GLOBALS['snmpagent_notification_command'] = $args;
}

function sql_save($save, $table) {
	return 1;
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function cacti_log($message, $output, $environ, $level) {
	$GLOBALS['snmpagent_notification_logs'][] = array($message, $output, $environ, $level);

	return true;
}

$source = file_get_contents(dirname(__DIR__, 4) . '/lib/snmpagent.php');

if ($source === false) {
	throw new \RuntimeException('Unable to read lib/snmpagent.php for the notification receiver test.');
}

if (preg_match('/function snmpagent_notification\(.*?^}\R/ms', $source, $matches) !== 1) {
	throw new \RuntimeException('Unable to extract snmpagent_notification() for the notification receiver test.');
}

eval('namespace SnmpAgentNotificationReceiverTest;' . $matches[0]);

beforeEach(function () {
	$GLOBALS['snmpagent_notification_receiver_test_prior_config'] = $GLOBALS['config'] ?? null;
	$GLOBALS['config']                                            = array();
	$GLOBALS['snmpagent_notification_logs']                       = array();
});

afterEach(function () {
	$GLOBALS['config'] = $GLOBALS['snmpagent_notification_receiver_test_prior_config'];
	unset($GLOBALS['snmpagent_notification_receiver_test_prior_config'], $GLOBALS['snmpagent_notification_receivers'], $GLOBALS['snmpagent_notification_command']);
});

test('missing receivers produce an actionable notice', function () {
	$result = snmpagent_notification(
		'cactiNotifyDeviceFailedPoll',
		'CACTI-MIB',
		array(),
		SNMPAGENT_EVENT_SEVERITY_MEDIUM
	);

	expect($result)->toBeFalse()
		->and($GLOBALS['snmpagent_notification_logs'])->toHaveCount(1)
		->and($GLOBALS['snmpagent_notification_logs'][0][0])->toStartWith('NOTICE:')
		->and($GLOBALS['snmpagent_notification_logs'][0][0])->toContain('No enabled SNMP notification receivers')
		->and($GLOBALS['snmpagent_notification_logs'][0][0])->toContain('Console > Utilities > SNMP Managers')
		->and($GLOBALS['snmpagent_notification_logs'][0][0])->toContain('ignore this notice when SNMP traps are intentionally disabled')
		->and($GLOBALS['snmpagent_notification_logs'][0][2])->toBe('SNMPAGENT')
		->and($GLOBALS['snmpagent_notification_logs'][0][3])->toBe(POLLER_VERBOSITY_NONE);
});

test('medium-severity missing receiver notices remain suppressed after the first event', function () {
	snmpagent_notification('cactiNotifyDeviceFailedPoll', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_MEDIUM);
	snmpagent_notification('cactiNotifyDeviceFailedPoll', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_MEDIUM);

	expect($GLOBALS['snmpagent_notification_logs'])->toHaveCount(1)
		->and($GLOBALS['config']['snmpagent']['notifications']['ignore']['cactiNotifyDeviceFailedPoll'])->toBe(1);
});

test('high-severity missing receiver notices are not suppressed', function () {
	snmpagent_notification('cactiNotifyDeviceDown', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_HIGH);
	snmpagent_notification('cactiNotifyDeviceDown', 'CACTI-MIB', array(), SNMPAGENT_EVENT_SEVERITY_HIGH);

	expect($GLOBALS['snmpagent_notification_logs'])->toHaveCount(2)
		->and($GLOBALS['config']['snmpagent']['notifications']['ignore']['cactiNotifyDeviceDown'] ?? null)->toBeNull();
});

test('the security level of a notification follows the protocols of its receiver', function (array $receiver, string $expected) {
	$GLOBALS['snmpagent_notification_receivers'] = [$receiver + [
		'id'                   => 1,
		'hostname'             => 'receiver.example',
		'snmp_version'         => 3,
		'snmp_port'            => 162,
		'snmp_message_type'    => 1,
		'snmp_engine_id'       => '80001f8880',
		'snmp_username'        => 'monitor',
		'snmp_password'        => 'auth-value',
		'snmp_auth_protocol'   => 'SHA',
		'snmp_priv_passphrase' => 'priv-value',
		'snmp_priv_protocol'   => 'AES'
	]];

	expect(snmpagent_notification('cactiNotifyDeviceDown', 'CACTI-MIB', [], SNMPAGENT_EVENT_SEVERITY_HIGH))->toBeTrue()
		->and($GLOBALS['snmpagent_notification_command'])->toMatch('/^-v 3 -e 80001f8880 -u monitor ' . preg_quote($expected, '/') . ' (-- )?receiver\.example:162 /');
})->with([
	'authentication and privacy'         => [[], '-l authPriv -a SHA -A auth-value -x AES -X priv-value'],
	'no privacy protocol'                => [['snmp_priv_protocol' => '[None]'], '-l authNoPriv -a SHA -A auth-value'],
	'an empty privacy protocol'          => [['snmp_priv_protocol' => ''], '-l authNoPriv -a SHA -A auth-value'],
	'no privacy passphrase'              => [['snmp_priv_passphrase' => ''], '-l authNoPriv -a SHA -A auth-value'],
	'neither protocol'                   => [['snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]'], '-l noAuthNoPriv'],
	'privacy without authentication'     => [['snmp_auth_protocol' => '[None]'], '-l noAuthNoPriv'],
	'no passphrases'                     => [['snmp_password' => '', 'snmp_priv_passphrase' => ''], '-l noAuthNoPriv']
]);
