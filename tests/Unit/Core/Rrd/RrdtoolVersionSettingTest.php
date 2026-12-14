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
 * Saving Settings > General without a change must keep the RRDtool Version,
 * so the stored value has to be one of the entries of the list it is shown in.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function rrdtool_version_setting_probe(array $scenario) {
	return cacti_test_isolated_probe(dirname(__DIR__, 4) . '/tests/fixtures/Core/RrdtoolVersionSettingProbe.php', array(json_encode($scenario)));
}

test('the installer stores the RRDtool Version as an entry of the list', function () {
	$short    = rrdtool_version_setting_probe(array('mode' => 'installer', 'version' => '1.8'));
	$detected = rrdtool_version_setting_probe(array('mode' => 'installer', 'version' => 'RRDtool 1.7.2'));
	$between  = rrdtool_version_setting_probe(array('mode' => 'installer', 'version' => '1.6.3'));

	expect($short['stored'])->toBe(array('install_rrdtool_version' => '1.8.0', 'rrdtool_version' => '1.8.0'))
		->and($short['shown'])->toBe('1.8.0')
		->and($detected['stored']['rrdtool_version'])->toBe('1.7.2')
		->and($between['stored']['rrdtool_version'])->toBe('1.6.0');
});

test('the installer still refuses a version it can not read', function () {
	expect(rrdtool_version_setting_probe(array('mode' => 'installer', 'version' => 'none'))['stored'])->toBe(array());
});

test('the settings page shows a stored version outside the list as the entry it matches', function () {
	expect(rrdtool_version_setting_probe(array('mode' => 'settings', 'version' => '1.8'))['shown'])->toBe('1.8.0')
		->and(rrdtool_version_setting_probe(array('mode' => 'settings', 'version' => '1.7.2'))['shown'])->toBe('1.7.2')
		->and(rrdtool_version_setting_probe(array('mode' => 'settings', 'version' => '1.2'))['shown'])->toBe('1.2');
});
