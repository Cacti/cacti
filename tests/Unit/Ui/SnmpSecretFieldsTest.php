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

namespace CactiSnmpSecretFieldsTest {
	function get_nfilter_request_var($name, $default = '') {
		return $GLOBALS['snmp_secret_request'][$name] ?? $default;
	}

	function isset_request_var($name) {
		return isset($GLOBALS['snmp_secret_request'][$name]);
	}

	function db_fetch_cell_prepared($sql, $params = array()) {
		$GLOBALS['snmp_secret_sql'][] = array(preg_replace('/\s+/', ' ', $sql), $params);

		return $GLOBALS['snmp_secret_stored'][$params[0]] ?? false;
	}

	function read_config_option($name, $force = false) {
		return 'default-' . $name;
	}
}

namespace {
	require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

	$snmp_secret_root = dirname(__DIR__, 3);

	foreach (array('form_secret_value', 'form_snmp_secret_fields', 'form_snmp_secret_value') as $function) {
		if (!function_exists('CactiSnmpSecretFieldsTest\\' . $function)) {
			cacti_fixture_source_function($snmp_secret_root . '/lib/html_form.php', $function, 'CactiSnmpSecretFieldsTest');
		}
	}

	beforeEach(function () {
		$GLOBALS['snmp_secret_request'] = array();
		$GLOBALS['snmp_secret_sql']     = array();
		$GLOBALS['snmp_secret_stored']  = array(7 => 'stored-pass');
	});

	test('the snmpv3 passphrase fields are drawn as secret fields for the edited record', function () {
		$fields = array(
			'snmp_password'        => array('method' => 'textbox_password'),
			'snmp_priv_passphrase' => array('method' => 'textbox_password'),
			'snmp_username'        => array('method' => 'textbox'),
		);

		CactiSnmpSecretFieldsTest\form_snmp_secret_fields($fields, 7);

		expect($fields['snmp_password'])->toMatchArray(array('secret' => true, 'form_id' => 7))
			->and($fields['snmp_priv_passphrase'])->toMatchArray(array('secret' => true, 'form_id' => 7))
			->and($fields['snmp_username'])->not->toHaveKey('secret');

		CactiSnmpSecretFieldsTest\form_snmp_secret_fields($fields, '');

		expect($fields['snmp_password']['form_id'])->toBe('');
	});

	test('a blank passphrase keeps the stored one, a typed one replaces it and the clear box empties it', function () {
		expect(CactiSnmpSecretFieldsTest\form_snmp_secret_value('snmp_password', 'host', 7))->toBe('stored-pass')
			->and($GLOBALS['snmp_secret_sql'][0])->toBe(array('SELECT snmp_password FROM host WHERE id = ?', array(7)));

		$GLOBALS['snmp_secret_request'] = array('snmp_priv_passphrase' => 'typed-pass');
		expect(CactiSnmpSecretFieldsTest\form_snmp_secret_value('snmp_priv_passphrase', 'snmpagent_managers', 7))->toBe('typed-pass');

		$GLOBALS['snmp_secret_request'] = array('snmp_password' => '', 'snmp_password_clear' => 'on');
		expect(CactiSnmpSecretFieldsTest\form_snmp_secret_value('snmp_password', 'automation_snmp_items', 7))->toBe('');
	});

	test('a new record keeps the global default the form offered', function () {
		expect(CactiSnmpSecretFieldsTest\form_snmp_secret_value('snmp_password', 'host', 0))->toBe('default-snmp_password')
			->and($GLOBALS['snmp_secret_sql'])->toBe(array());
	});

	test('only the snmpv3 passphrase columns of the three snmp tables are read', function () {
		$GLOBALS['snmp_secret_request'] = array('password' => 'typed');

		expect(CactiSnmpSecretFieldsTest\form_snmp_secret_value('password', 'user_auth', 7))->toBe('typed')
			->and(CactiSnmpSecretFieldsTest\form_snmp_secret_value('snmp_password', 'user_auth', 7))->toBe('')
			->and($GLOBALS['snmp_secret_sql'])->toBe(array());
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
}
