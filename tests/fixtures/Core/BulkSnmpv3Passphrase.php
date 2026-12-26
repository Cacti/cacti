<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace CactiBulkSnmpv3PassphraseFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';

/*
 * Change Device Settings applies the SNMPv3 pass phrase length checks of the
 * Device form: a 1 to 7 character authentication or privacy pass phrase
 * refuses the whole action, and so does an empty one that a Device would use.
 * Valid and [None] values are written.
 * The checked-in functions run against recorded database writes.
 */

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function __(string $text, mixed ...$args) : string {
	return $args ? sprintf($text, ...$args) : $text;
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function gnrv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['request'][$name] ?? '';
}

function raise_message(mixed $id, string $text = '', int $level = 0) : void {
	$GLOBALS['messages'][] = $id;
}

function api_device_is_stream(mixed $device_id) : bool {
	return false;
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true) : bool {
	$GLOBALS['writes'][] = $params;

	return true;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['stored'][$params[0]] ?? [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return 1;
}

function push_out_host(mixed $device_id) : void {
	$GLOBALS['pushed'][] = $device_id;
}

foreach (['api_device_snmpv3_short_passphrases', 'api_device_change_snmpv3_valid', 'api_device_change_options'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_device.php', $function, __NAMESPACE__);
}

$fields_host_edit = [
	'snmp_version'         => [],
	'snmp_password'        => [],
	'snmp_auth_protocol'   => [],
	'snmp_priv_passphrase' => [],
	'snmp_priv_protocol'   => [],
	'description'          => [],
];

// stored values of the two selected devices: SNMP version 3 with SHA and AES
$default = ['snmp_version' => 3, 'snmp_password' => 'storedpass', 'snmp_auth_protocol' => 'SHA', 'snmp_priv_passphrase' => 'storedpass', 'snmp_priv_protocol' => 'AES'];
$GLOBALS['stored'] = [7 => $default, 8 => $default];

/**
 * Submits a Change Device Settings form for two devices and tells what happened.
 *
 * @param array $request The submitted field values; each one is also ticked.
 * @param array $confirm The confirmations that differ from the pass phrase.
 *
 * @return array The message ids raised and the database writes made.
 */
function submit(array $request, array $confirm = []) : array {
	$GLOBALS['request'] = $request + $confirm;

	foreach (array_intersect_key($request, ['snmp_password' => 1, 'snmp_priv_passphrase' => 1]) as $field => $value) {
		$GLOBALS['request'] += [$field . '_confirm' => $value];
	}

	$GLOBALS['messages'] = $GLOBALS['writes'] = $GLOBALS['pushed'] = [];
	$post = [];

	foreach ($request as $field => $value) {
		$post['t_' . $field] = 'on';
	}

	api_device_change_options([7, 8], $post);

	return [$GLOBALS['messages'], $GLOBALS['writes'], $GLOBALS['pushed']];
}

$priv = 'snmp_priv_length';

foreach (['a', 'abcdefg'] as $short) {
	[$messages, $writes, $pushed] = submit(['snmp_password' => $short]);
	check($messages === [32], "a $short auth pass phrase raises the auth message");
	check($writes === [] && $pushed === [], "a $short auth pass phrase writes nothing");

	[$messages, $writes] = submit(['snmp_priv_passphrase' => $short]);
	check($messages === [$priv], "a $short privacy pass phrase raises the privacy message");
	check($writes === [], "a $short privacy pass phrase writes nothing");
}

// one short pass phrase refuses the other, valid changes in the same submission
[$messages, $writes] = submit(['description' => 'core', 'snmp_password' => 'validpass1', 'snmp_priv_passphrase' => 'short']);
check($messages === [$priv] && $writes === [], 'a short privacy pass phrase refuses the whole action');

[$messages, $writes] = submit(['snmp_password' => 'short', 'snmp_priv_passphrase' => 'short']);
check($messages === [32, $priv] && $writes === [], 'both short pass phrases raise both messages');

// accepted: 8 characters, empty, and the [None] protocol
[$messages, $writes, $pushed] = submit(['snmp_password' => 'abcdefgh', 'snmp_priv_passphrase' => '12345678']);
check($messages === [] && count($writes) === 4 && $pushed === [7, 8], 'eight character pass phrases are written for both devices');

// an empty pass phrase is refused while a device would use it, so the stored ones are not overwritten
[$messages, $writes, $pushed] = submit(['description' => 'core', 'snmp_priv_passphrase' => '', 'snmp_password' => '']);
check($messages === [32, $priv] && $writes === [] && $pushed === [], 'empty pass phrases in use refuse the whole action');

foreach (['snmp_password' => 32, 'snmp_priv_passphrase' => $priv] as $field => $message) {
	[$messages, $writes] = submit([$field => '']);
	check($messages === [$message] && $writes === [], "an empty $field in use is refused");

	[$messages, $writes] = submit([$field => "\n"]);
	check($messages === [$message] && $writes === [], "a $field of control characters is refused");
}

[$messages, $writes] = submit(['snmp_auth_protocol' => '[None]', 'snmp_password' => '', 'snmp_priv_protocol' => '[None]', 'snmp_priv_passphrase' => '']);
check($messages === [] && count($writes) === 8, 'empty pass phrases are written with their protocols set to [None]');

[$messages, $writes] = submit(['snmp_auth_protocol' => '[None]', 'snmp_password' => '', 'snmp_priv_passphrase' => '']);
check($messages === [$priv] && $writes === [], 'an empty privacy pass phrase is refused while only authentication is [None]');

// one device that uses privacy decides for all, whatever the others do
$GLOBALS['stored'][7] = ['snmp_priv_protocol' => '[None]'] + $default;
[$messages, $writes] = submit(['snmp_priv_passphrase' => '']);
check($messages === [$priv] && $writes === [], 'one device that uses privacy refuses an empty privacy pass phrase for all');
$GLOBALS['stored'][8] = ['snmp_version' => 2] + $default;
[$messages, $writes] = submit(['snmp_priv_passphrase' => '']);
check($messages === [] && count($writes) === 2, 'devices that do not use privacy take an empty privacy pass phrase');
[$messages, $writes] = submit(['snmp_version' => '3', 'snmp_priv_passphrase' => '']);
check($messages === [$priv] && $writes === [], 'a device that becomes version 3 refuses an empty privacy pass phrase');
$GLOBALS['stored'] = [7 => $default, 8 => $default];

[$messages, $writes] = submit(['snmp_priv_protocol' => '[None]', 'snmp_priv_passphrase' => 'short']);
check($messages === [] && count($writes) === 4, 'a [None] privacy protocol allows the short pass phrase');

[$messages, $writes] = submit(['snmp_auth_protocol' => '[None]', 'snmp_password' => 'short']);
check($messages === [] && count($writes) === 4, 'a [None] authentication protocol allows the short pass phrase');

// a confirmation that differs refuses the whole action
foreach (['snmp_password' => 14, 'snmp_priv_passphrase' => 13] as $field => $message) {
	foreach (['', 'validpass2'] as $confirm) {
		[$messages, $writes, $pushed] = submit(['description' => 'core', $field => 'validpass1'], [$field . '_confirm' => $confirm]);
		check($messages === [$message] && $writes === [] && $pushed === [], "a $field that is not confirmed refuses the whole action");
	}
}

// a submission without a pass phrase is written
[$messages, $writes] = submit(['description' => 'core']);
check($messages === [] && count($writes) === 2, 'a submission without pass phrases is written');

$GLOBALS['request'] = ['snmp_priv_passphrase' => 'short', 'snmp_priv_passphrase_confirm' => 'short', 'snmp_version' => '2'];
$GLOBALS['messages'] = $GLOBALS['writes'] = [];
api_device_change_options([7], ['t_snmp_version' => 'on', 't_snmp_priv_passphrase' => 'on']);
check($GLOBALS['messages'] === [] && count($GLOBALS['writes']) === 2, 'a version other than 3 skips the pass phrase checks');

// the version may go back to 3 later, so a pass phrase must be confirmed and must not empty one in use
foreach (['snmp_password' => [14, 32], 'snmp_priv_passphrase' => [13, $priv]] as $field => [$unconfirmed, $empty]) {
	[$messages, $writes] = submit(['snmp_version' => '2', $field => 'validpass1'], [$field . '_confirm' => 'validpass2']);
	check($messages === [$unconfirmed] && $writes === [], "a $field that is not confirmed is refused with a version other than 3");

	[$messages, $writes] = submit(['snmp_version' => '2', $field => '']);
	check($messages === [$empty] && $writes === [], "an empty $field in use is refused with a version other than 3");

	[$messages, $writes] = submit(['snmp_version' => '2', $field => 'short']);
	check($messages === [] && count($writes) === 4, "a short $field is written with a version other than 3");
}

[$messages, $writes] = submit(['snmp_version' => '2', 'snmp_priv_protocol' => '[None]', 'snmp_priv_passphrase' => '']);
check($messages === [] && count($writes) === 6, 'an empty pass phrase is written with a version other than 3 and its protocol set to [None]');

// a device whose stored privacy protocol is [None] takes a short privacy pass phrase when only the pass phrase changes
$GLOBALS['stored'] = [7 => ['snmp_priv_protocol' => '[None]'] + $default, 8 => ['snmp_priv_protocol' => '[None]'] + $default];
[$messages, $writes] = submit(['snmp_priv_passphrase' => 'short']);
check($messages === [] && count($writes) === 2, 'devices on a [None] privacy protocol take a short privacy pass phrase');

[$messages, $writes] = submit(['snmp_password' => 'short']);
check($messages === [32] && $writes === [], 'a short authentication pass phrase is refused while only privacy is [None]');

// a mix where one device uses privacy refuses the whole action
$GLOBALS['stored'][8] = $default;
[$messages, $writes] = submit(['snmp_priv_passphrase' => 'short']);
check($messages === [$priv] && $writes === [], 'one device that uses privacy refuses a short privacy pass phrase for all');

// devices on [None] authentication take a short authentication pass phrase when only the pass phrase changes
$GLOBALS['stored'] = [7 => ['snmp_auth_protocol' => '[None]'] + $default, 8 => ['snmp_auth_protocol' => '[None]'] + $default];
[$messages, $writes] = submit(['snmp_password' => 'short']);
check($messages === [] && count($writes) === 2, 'devices on a [None] authentication protocol take a short authentication pass phrase');

// moving a device off [None] privacy brings its stored pass phrase into use
$GLOBALS['stored'] = [7 => ['snmp_priv_protocol' => '[None]', 'snmp_priv_passphrase' => 'short'] + $default, 8 => $default];
[$messages, $writes] = submit(['snmp_priv_protocol' => 'AES']);
check($messages === [$priv] && $writes === [], 'a stored short privacy pass phrase is refused when the protocol starts using it');

// devices that are not SNMP version 3 are skipped, unless the submission makes them version 3
$GLOBALS['stored'] = [7 => ['snmp_version' => 2] + $default, 8 => ['snmp_version' => 2] + $default];
[$messages, $writes] = submit(['snmp_priv_passphrase' => 'short', 'snmp_password' => 'short']);
check($messages === [] && count($writes) === 4, 'devices that are not SNMP version 3 are not checked');
[$messages, $writes] = submit(['snmp_version' => '3', 'snmp_priv_passphrase' => 'short']);
check($messages === [$priv] && $writes === [], 'a submission that sets version 3 checks the pass phrases');

// a device that is gone is skipped
$GLOBALS['stored'] = [];
[$messages, $writes] = submit(['snmp_priv_passphrase' => 'short']);
check($messages === [] && count($writes) === 2, 'a device that cannot be read is not checked');
$GLOBALS['stored'] = [7 => $default, 8 => $default];

// a stored short pass phrase does not block a submission that changes another field
$GLOBALS['stored'] = [7 => ['snmp_priv_passphrase' => 'short'] + $default, 8 => $default];
[$messages, $writes] = submit(['snmp_password' => 'validpass1']);
check($messages === [] && count($writes) === 2, 'a stored short privacy pass phrase does not block an authentication pass phrase change');
$GLOBALS['stored'] = [7 => $default, 8 => $default];

// a pass phrase that is not ticked is not read, whatever the request holds
$GLOBALS['request'] = ['snmp_priv_passphrase' => 'short'];
$GLOBALS['messages'] = $GLOBALS['writes'] = [];
api_device_change_options([7], ['t_description' => 'on']);
check($GLOBALS['messages'] === [] && count($GLOBALS['writes']) === 1, 'an unticked pass phrase is not checked');

print json_encode(['passed' => 'bulk-snmpv3-passphrase'], JSON_THROW_ON_ERROR) . "\n";
