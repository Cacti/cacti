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
 * Edit Profile saves and resets each setting as it changes. The probe runs
 * the unchanged functions of auth_profile.php and records the statements
 * they send to the database.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function profile_settings_probe(array $scenario) {
	return cacti_test_isolated_probe(dirname(__DIR__, 4) . '/tests/fixtures/Core/ProfileSettingsProbe.php', array(json_encode($scenario)));
}

test('a Thumbnail Sections checkbox is saved from the profile', function () {
	$result = profile_settings_probe(array('mode' => 'update', 'name' => 'thumbnail_section_tree_2', 'value' => 'on'));

	expect($result['code'])->toBe(200)
		->and($result['queries'])->toBe(array(
			array('REPLACE INTO settings_user (name, value, user_id) VALUES (?, ?, ?)', array('thumbnail_section_tree_2', 'on', 7)),
		))
		->and($result['cache'])->toBeFalse();
});

test('a Thumbnail Sections checkbox still refuses a value that is not a checkbox value', function () {
	$result = profile_settings_probe(array('mode' => 'update', 'name' => 'thumbnail_section_preview', 'value' => 'yes'));

	expect($result['code'])->toBe(400)
		->and($result['queries'])->toBe(array());
});

test('an unknown setting is still refused', function () {
	$result = profile_settings_probe(array('mode' => 'update', 'name' => 'thumbnail_sections_x', 'value' => 'on'));

	expect($result['code'])->toBe(403)
		->and($result['queries'])->toBe(array());
});

test('resetting a Thumbnail Sections checkbox restores its declared default', function () {
	$result = profile_settings_probe(array('mode' => 'reset', 'name' => 'thumbnail_section_preview'));

	expect($result['output'])->toBe('on')
		->and($result['queries'])->toBe(array(
			array('DELETE FROM settings_user WHERE user_id = ? AND name = ?', array(7, 'thumbnail_section_preview')),
			array('INSERT INTO settings_user (name, value, user_id) VALUES (?, ?, ?)', array('thumbnail_section_preview', 'on', 7)),
		))
		->and($result['cache'])->toBeFalse();
});

test('resetting a top level setting still restores its default', function () {
	$result = profile_settings_probe(array('mode' => 'reset', 'name' => 'num_columns'));

	expect($result['output'])->toBe('2')
		->and($result['queries'][1])->toBe(array('INSERT INTO settings_user (name, value, user_id) VALUES (?, ?, ?)', array('num_columns', '2', 7)));
});

test('the profile hides the TimeZone and Language choices the administrator turned off', function () {
	$off = profile_settings_probe(array('mode' => 'hide', 'config' => array('client_timezone_support' => '0', 'i18n_language_support' => '0')));
	$on  = profile_settings_probe(array('mode' => 'hide', 'config' => array('client_timezone_support' => '1', 'i18n_language_support' => '1')));

	expect($off['general'])->toBe(array())
		->and($on['general'])->toBe(array('client_timezone_support', 'user_language'));
});

test('resetting the TimeZone choice while it is turned off stores no value for it', function () {
	$result = profile_settings_probe(array('mode' => 'reset', 'name' => 'client_timezone_support', 'config' => array('client_timezone_support' => '0')));

	expect($result['output'])->toBe('')
		->and($result['queries'])->toBe(array(
			array('DELETE FROM settings_user WHERE user_id = ? AND name = ?', array(7, 'client_timezone_support')),
		));
});
