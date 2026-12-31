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

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/html_form.php';

test('the New Graphs form posts the device without shadowing the filter selector', function () {
	srv('host_id', 42);

	ob_start();

	try {
		cacti_fixture_source_block(dirname(__DIR__, 4) . '/graphs_new.php', 'NewGraphsDeviceFilter',
			"/^\\t(if \\(!ierv\\('host_id'\\)\\) \\{.*?^\\t\\})/ms",
			['host' => ['id' => 42, 'host_template_id' => 7]]);
	} finally {
		$html = ob_get_clean();
	}

	$document = new DOMDocument();
	$document->loadHTML($html);
	$xpath = new DOMXPath($document);

	expect($xpath->query('//input[@type="hidden" and @name="host_id" and @value="42"]')->length)->toBe(1)
		->and($xpath->query('//*[@id="host_id"]')->length)->toBe(0);
});
