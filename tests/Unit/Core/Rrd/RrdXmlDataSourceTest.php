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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__, 4) . '/lib/rrd.php';

function rrd_xml_document() {
	$dom = new DOMDocument();

	$dom->loadXML('<rrd><version> 0003 </version><ds><name> old </name></ds><rra><cf> AVERAGE </cf></rra></rrd>');

	return $dom;
}

test('a Data Source is added in the order RRDtool restores', function () {
	$dom = rrd_xml_document();

	rrd_append_ds($dom, RRD_FILE_VERSION3, 'new', 'GAUGE', 600, 'U', 'U');

	expect($dom->saveXML())->toContain('</ds><ds><name> new </name><type> GAUGE </type><minimal_heartbeat> 600 </minimal_heartbeat>'
		. '<min> NaN </min><max> NaN </max><last_ds> UNKN </last_ds><value> 0.0000000000e+00 </value><unknown_sec> 0 </unknown_sec></ds><rra>');
});

test('Data Source values are stored as text', function () {
	$dom = rrd_xml_document();

	rrd_append_compute_ds($dom, RRD_FILE_VERSION3, 'a&b', 'COMPUTE', 'old,1,<');

	expect($dom->getElementsByTagName('name')->item(1)->nodeValue)->toBe(' a&b ')
		->and($dom->getElementsByTagName('cdef')->item(0)->nodeValue)->toBe(' old,1,< ');
});

test('an empty dump is reported when archives are deleted or cloned', function () {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/EmptyDump.php');

	expect($result)->toBe(array('rrd_rra_delete' => array('err_msg'), 'rrd_rra_clone' => array('err_msg')));
});
