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

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

test('each archive and row receives an independent entry for each added data source', function () {
	$dom = new DOMDocument;
	$archive = '<rra><cdp_prep><ds><primary_value>4</primary_value><secondary_value>5</secondary_value>
		<value>6</value><unknown_datapoints>1</unknown_datapoints></ds></cdp_prep>
		<database><row><v>7</v></row><row><v>8</v></row></database></rra>';
	$dom->loadXML('<rrd>' . $archive . $archive . '</rrd>');

	foreach (['in', 'out'] as $name) {
		rrd_append_ds($dom, RRD_FILE_VERSION3, $name, 'GAUGE', 120, 0, 100);
		rrd_append_cdp_prep_ds($dom, RRD_FILE_VERSION3);
		rrd_append_value($dom);
	}

	$xpath = new DOMXPath($dom);
	expect($xpath->query('/rrd/rra/cdp_prep[count(ds) = 3]'))->toHaveCount(2)
		->and($xpath->query('//cdp_prep/ds[1][value = 6]'))->toHaveCount(2)
		->and($xpath->query('//cdp_prep/ds[normalize-space(value) = "NaN" and unknown_datapoints = 0]'))->toHaveCount(4)
		->and($xpath->query('//row[count(v) = 3 and normalize-space(v[2]) = "NaN" and normalize-space(v[3]) = "NaN"]'))->toHaveCount(4)
		->and($xpath->query('//row[v[1] = 7 or v[1] = 8]'))->toHaveCount(4);
});
