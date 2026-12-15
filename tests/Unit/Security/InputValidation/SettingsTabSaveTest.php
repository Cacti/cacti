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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['settings_tab_save'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/SettingsTabSaveProbe.php');
});

test('numeric settings refuse text and out of range values and keep valid ones', function () {
	$res = $GLOBALS['settings_tab_save'];

	expect($res['visual_bad']['refused'])->toEqualCanonicalizing(['max_display_rows', 'max_title_length', 'clog_exclude', 'title_size'])
		->and($res['visual_bad']['saved'])->toBe(['min_tree_width' => '170'])
		->and($res['visual_bad']['errors'])->toBe([3])
		->and($res['visual_good']['saved'])->toBe(['max_display_rows' => '500', 'clog_exclude' => 'AUTH', 'title_size' => '8.5'])
		->and($res['snmp']['refused'])->toEqualCanonicalizing(['snmp_port', 'ping_timeout'])
		->and($res['snmp']['saved'])->toBe(['snmp_retries' => '0'])
		->and($res['path']['refused'])->toContain('logrotate_retain')
		->and($res['boost']['refused'])->toBe(['boost_failure_max_age_days'])
		->and($res['boost']['saved'])->toBe(['boost_failure_max_retries' => '5']);
});

test('a setting that is empty by default may be cleared, a numeric one may not', function () {
	$res = $GLOBALS['settings_tab_save'];

	expect($res['visual_empty']['saved'])->toBe(['clog_exclude' => ''])
		->and($res['visual_empty']['refused'])->toBe(['max_display_rows'])
		->and($res['general_empty']['saved'])->toBe(['selective_device_debug' => '', 'automation_email' => ''])
		->and($res['general_empty']['refused'])->toBe([]);
});

test('email, device id list, address and url settings are validated', function () {
	$res = $GLOBALS['settings_tab_save'];

	expect($res['general']['saved'])->toBe([
			'selective_device_debug' => '1, 22',
			'automation_email'       => 'ops@example.com, Admin <admin@example.com>, root',
		])
		->and($res['general']['refused'])->toBe(['automation_fromemail'])
		->and($res['general_bad_debug']['refused'])->toBe(['selective_device_debug'])
		->and($res['mail']['refused'])->toContain('base_url', 'settings_dns_secondary')
		->and($res['mail']['saved'])->toHaveKey('settings_from_email');
});

test('a password mismatch refuses only the password and the rest of the tab is still saved', function () {
	$res = $GLOBALS['settings_tab_save']['mail'];

	expect($res['errors'])->toEqualCanonicalizing([3, 4])
		->and($res['refused'])->toContain('settings_smtp_password')
		->and($res['saved'])->toMatchArray([
			'settings_how'          => '2',
			'settings_smtp_timeout' => '15',
			'settings_dns_primary'  => '',
			'settings_dns_timeout'  => '777',
		])
		->and($res['saved'])->not->toHaveKey('settings_smtp_password');
});

test('a single value setting posted as an array is refused and the rest of the tab is saved', function () {
	$res = $GLOBALS['settings_tab_save']['array'];

	expect($res['refused'])->toContain('path_rrdtool')
		->and($res['errors'])->toContain(3)
		->and($res['saved'])->toBe(['logrotate_retain' => '7']);
});

test('the log exclusion help shows an example that excludes only the words it names', function () {
	expect($GLOBALS['settings_tab_save']['clog_help'])->toContain("'(Admin|Login)'");
});

test('the LDAP search filter help shows well formed entities', function () {
	$help = $GLOBALS['settings_tab_save']['ldap_help'];

	expect($help)->toContain('(&amp;(objectClass=account)(uid=&lt;username&gt;))')
		->and($help)->not->toMatch('/&gt(?!;)/');
});

test('the settings sent to remote Data Collectors name each item of a group with its own value', function () {
	$log   = $GLOBALS['settings_tab_save']['general_log']['inserts'];
	$items = $GLOBALS['settings_tab_save']['items']['inserts'];

	expect($log)->toContain("('log_pstats', \"on\")", "('log_pwarn', \"\")", "('log_perror', \"\")")
		->and($log)->not->toContain("('poller_log', \"on\")")
		->and($items)->toContain("('probe_group_a', 'x')")
		->and($items)->not->toContain("('probe_group', 'x')");
});
