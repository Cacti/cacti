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
 * Tests for the CSV/DDE formula-injection and header-injection hardening in
 * graph_xport.php (GHSA-hh7r-464j-rf39).
 *
 * The CSV export writes the graph title, vertical label and every column
 * legend into spreadsheet cells. All three are attacker-influenced (titles
 * and labels are user-entered; legends are frequently SNMP-sourced
 * ifAlias/ifDescr), so a cell beginning with =, +, -, @, tab or carriage
 * return would be evaluated as a formula when the file is opened. Every such
 * cell goes through cacti_csv_write_row(), whose behavior
 * tests/Unit/CsvExportContractTest.php covers. The suggested
 * Content-Disposition filename is also derived from the title and must not
 * carry CR/LF/quote/backslash that could break out of the quoted header.
 */

$xportSource = file_get_contents(__DIR__ . '/../../../graph_xport.php');

if ($xportSource === false) {
	throw new RuntimeException('Unable to read graph_xport.php');
}

test('every attacker-influenced CSV cell is written through the guarded row writer', function () use ($xportSource) {
	expect($xportSource)->toContain("cacti_csv_write_row(\$csv_stream, array(__('Title'), \$xport_array['meta']['title_cache']));");
	expect($xportSource)->toContain("cacti_csv_write_row(\$csv_stream, array(__('Vertical Label'), \$xport_array['meta']['vertical_label']));");
	// the column legends and the data rows
	expect($xportSource)->toContain('cacti_csv_write_row($csv_stream, $header);');
	expect($xportSource)->toContain('cacti_csv_write_row($csv_stream, $data);');
	expect($xportSource)->not->toMatch('/\bfputcsv\s*\(/');
});

test('the raw, unguarded legend concatenation is gone', function () use ($xportSource) {
	expect($xportSource)->not->toContain("str_replace(array(\"\\r\", \"\\n\", '\"'), array(' ', ' ', '\"\"'), \$legend)");
});

test('the Content-Disposition filename strips header-injection characters', function () use ($xportSource) {
	expect($xportSource)->toContain("str_replace(array(\"\\r\", \"\\n\", '\"', '\\\\'), ''");
});
