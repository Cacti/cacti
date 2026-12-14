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

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

function rrd_xml_document() : DOMDocument {
	$ds  = '<ds><primary_value> 1 </primary_value><secondary_value> 1 </secondary_value><value> 1 </value><unknown_datapoints> 2 </unknown_datapoints></ds>';
	$rra = '<rra><cf> AVERAGE </cf><cdp_prep>' . $ds . '</cdp_prep><database><row><v> 1 </v></row></database></rra>';
	$dom = new DOMDocument();

	$dom->loadXML('<rrd><version> 0003 </version><ds><name> old </name></ds>' . $rra . $rra . '</rrd>');

	return $dom;
}

test('a Data Source is added in the order RRDtool restores', function (): void {
	$dom = rrd_append_ds(rrd_xml_document(), RRD_FILE_VERSION3, 'new', 'GAUGE', 600, 'U', 'U');

	expect($dom->saveXML())->toContain('</ds><ds><name> new </name><type> GAUGE </type><minimal_heartbeat> 600 </minimal_heartbeat>'
		. '<min> NaN </min><max> NaN </max><last_ds> UNKN </last_ds><value> 0.0000000000e+00 </value><unknown_sec> 0 </unknown_sec></ds><rra>');
});

test('a COMPUTE Data Source takes an RPN expression', function (): void {
	$dom = rrd_append_compute_ds(rrd_xml_document(), RRD_FILE_VERSION3, 'calc', 'COMPUTE', 'old,8,*');

	expect($dom->saveXML())->toContain('<ds><name> calc </name><type> COMPUTE </type><cdef> old,8,* </cdef><last_ds>');
});

test('Data Source values are stored as text', function (): void {
	$dom = rrd_append_compute_ds(rrd_xml_document(), RRD_FILE_VERSION3, 'a&b', 'COMPUTE', 'old,1,<');

	expect($dom->getElementsByTagName('name')->item(1)->nodeValue)->toBe(' a&b ')
		->and($dom->getElementsByTagName('cdef')->item(0)->nodeValue)->toBe(' old,1,< ');
});

test('every archive gets a preparation area for the new Data Source', function (): void {
	$dom = rrd_append_cdp_prep_ds(rrd_xml_document(), RRD_FILE_VERSION3);

	foreach ($dom->getElementsByTagName('cdp_prep') as $cdp_prep) {
		expect($cdp_prep->getElementsByTagName('ds')->length)->toBe(2);
	}
});

test('a Data Source is not inserted into an object that is not an RRD document', function (): void {
	$other = new stdClass();

	expect(rrd_insert_ds($other, ['name' => 'new']))->toBe($other);
});

test('a Data Source is not inserted into a document without an archive', function (): void {
	$dom = new DOMDocument();

	$dom->loadXML('<rrd><version> 0003 </version><ds><name> old </name></ds></rrd>');
	$before = $dom->saveXML();

	expect(rrd_insert_ds($dom, ['name' => 'new'])->saveXML())->toBe($before);
});
