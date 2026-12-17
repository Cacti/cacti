<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('query_host_partitions.php multiplies numeric sizes and prints U on failed gets', function ($field, $sau, $value, $expected) {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/Core/QueryHostPartitions.php', array($field, $sau, $value));
	expect($result['output'])->toBe($expected);
})->with(array(
	'numeric total' => array('total', '4096', '100', '409600'),
	'failed SNMP get returns U' => array('used', '4096', 'U', 'U'),
	'missing allocation unit returns U' => array('total', '', '100', 'U'),
	'non-size field passes through' => array('description', '', '/var', '/var')
));
