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
 * The Device, SNMP Option and SNMP Notification Receiver forms wrote the stored
 * SNMPv3 auth and privacy passphrases into the page source. They are now drawn
 * as secret fields: a blank field keeps the stored value.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

$snmp_secret_root = dirname(__DIR__, 3);

/* runs tests/fixtures/Core/SnmpSecretFieldsProbe.php, where a stored passphrase of record 7 is 'stored-pass' */
function snmp_secret_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/SnmpSecretFieldsProbe.php', array(json_encode($scenario)));
}

test('the snmpv3 passphrase fields are drawn as secret fields for the edited record', function () {
	$fields = array(
		'snmp_password'        => array('method' => 'textbox_password'),
		'snmp_priv_passphrase' => array('method' => 'textbox_password'),
		'snmp_username'        => array('method' => 'textbox'),
	);

	$edited = snmp_secret_probe(array('call' => 'fields', 'fields' => $fields, 'record' => 7))['fields'];

	expect($edited['snmp_password'])->toMatchArray(array('secret' => true, 'form_id' => 7))
		->and($edited['snmp_priv_passphrase'])->toMatchArray(array('secret' => true, 'form_id' => 7))
		->and($edited['snmp_username'])->not->toHaveKey('secret');

	expect(snmp_secret_probe(array('call' => 'fields', 'fields' => $fields, 'record' => ''))['fields']['snmp_password']['form_id'])->toBe('');
});

test('a blank passphrase keeps the stored one, a typed one replaces it and the clear box empties it', function () {
	$kept = snmp_secret_probe(array('call' => 'value', 'args' => array('snmp_password', 'host', 7)));

	expect($kept['result'])->toBe('stored-pass')
		->and($kept['sql'][0])->toBe(array('SELECT snmp_password FROM host WHERE id = ?', array(7)));

	expect(snmp_secret_probe(array('call' => 'value', 'args' => array('snmp_priv_passphrase', 'snmpagent_managers', 7), 'request' => array('snmp_priv_passphrase' => 'typed-pass')))['result'])->toBe('typed-pass')
		->and(snmp_secret_probe(array('call' => 'value', 'args' => array('snmp_password', 'automation_snmp_items', 7), 'request' => array('snmp_password' => '', 'snmp_password_clear' => 'on')))['result'])->toBe('');
});

test('a new record keeps the global default the form offered', function () {
	$new = snmp_secret_probe(array('call' => 'value', 'args' => array('snmp_password', 'host', 0)));

	expect($new['result'])->toBe('default-snmp_password')
		->and($new['sql'])->toBe(array());
});

test('a passphrase sent as a list is refused and the stored one is kept', function () {
	$list = snmp_secret_probe(array('call' => 'value', 'args' => array('snmp_priv_passphrase', 'snmpagent_managers', 7), 'request' => array('snmp_priv_passphrase' => array('x'))));

	expect($list['result'])->toBe('stored-pass')
		->and($list['errors'])->toBe(array('snmp_priv_passphrase'));
});

test('only the snmpv3 passphrase columns of the three snmp tables are read', function () {
	$request = array('password' => 'typed');
	$other   = snmp_secret_probe(array('call' => 'value', 'args' => array('password', 'user_auth', 7), 'request' => $request));
	$table   = snmp_secret_probe(array('call' => 'value', 'args' => array('snmp_password', 'user_auth', 7), 'request' => $request));

	expect($other['result'])->toBe('typed')
		->and($table['result'])->toBe('')
		->and(array_merge($other['sql'], $table['sql']))->toBe(array());
});

test('the device form hides the passphrases of the device it draws', function () {
	$fields = array('snmp_password' => array('method' => 'textbox_password'), 'snmp_priv_passphrase' => array('method' => 'textbox_password'));

	$edited = snmp_secret_probe(array('call' => 'host_edit', 'fields' => $fields, 'host' => array('id' => 7)))['fields'];
	$new    = snmp_secret_probe(array('call' => 'host_edit', 'fields' => $fields, 'host' => array()))['fields'];

	expect($edited['snmp_password'])->toMatchArray(array('secret' => true, 'form_id' => 7))
		->and($edited['snmp_priv_passphrase'])->toMatchArray(array('secret' => true, 'form_id' => 7))
		->and($new['snmp_priv_passphrase'])->toMatchArray(array('secret' => true, 'form_id' => ''));
});

test('the device, snmp option and notification receiver forms hide and keep the passphrases', function () use ($snmp_secret_root) {
	$host = file_get_contents($snmp_secret_root . '/host.php');
	$auto = file_get_contents($snmp_secret_root . '/automation_snmp.php');
	$mgr  = file_get_contents($snmp_secret_root . '/managers.php');

	expect($host)->toContain("form_snmp_secret_fields(\$fields_host_edit, (isset(\$host['id']) ? \$host['id'] : ''));")
		->and($host)->toContain("form_snmp_secret_value('snmp_password', 'host', (int) get_request_var('id'))")
		->and($host)->toContain("form_snmp_secret_value('snmp_priv_passphrase', 'host', (int) get_request_var('id'))")
		->and($auto)->toContain("form_snmp_secret_fields(\$fields_automation_snmp_item_edit, (isset(\$automation_snmp_item['id']) ? \$automation_snmp_item['id'] : ''));")
		->and($auto)->toContain("form_snmp_secret_value('snmp_password', 'automation_snmp_items', (int) get_nfilter_request_var('item_id'))")
		->and($auto)->toContain("if (get_nfilter_request_var('snmp_password') != get_nfilter_request_var('snmp_password_confirm')) {")
		->and($auto)->not->toContain("if (\$save['snmp_password'] != get_nfilter_request_var('snmp_password_confirm')) {")
		->and($mgr)->toContain('form_snmp_secret_fields($fields_manager_edit, $id);')
		->and($mgr)->toContain("form_snmp_secret_value('snmp_priv_passphrase', 'snmpagent_managers', (int) get_request_var('id'))")
		->and($mgr)->not->toContain("(\$save['snmp_password'] != get_nfilter_request_var('snmp_password_confirm'))");
});