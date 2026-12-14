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

/*
 * An aggregate graph stores its legend after substitution, so the rules graph
 * and data source titles follow for device credentials apply when it is saved.
 */

test('aggregate legends expand device values but not device credentials', function (string $text, string $expected) {
	$saved = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AggregateLegendProbe.php', array(json_encode(array($text))));

	expect($saved)->toBe(array($expected));
})->with(array(
	'description'     => array('|host_description| in', 'router in'),
	'community'       => array('|host_description| |host_snmp_community|', 'router '),
	'password'        => array('a|host_snmp_password|b', 'ab'),
	'joined variable' => array('|host_snmp_|host_snmp_community|password|', ''),
	'plain text'      => array('Current:', 'Current:'),
));
