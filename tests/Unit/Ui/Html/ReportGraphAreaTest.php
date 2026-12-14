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

namespace CactiReportGraphAreaFixture;

/*
 * A report without a format file aligns each graph cell of a Tree or Device
 * item with an inline style that mail clients can parse.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/reports.php', 'reports_graph_area', __NAMESPACE__);

function reports_graph_image(array $report, array $item, int $timespan, int $output, string $theme) : string {
	return '<img>';
}

test('a graph cell of a report without a format file carries a valid text-align style', function () {
	$GLOBALS['alignment'] = [1 => 'left', 2 => 'center', 3 => 'right'];

	$report = ['graph_columns' => 2];
	$html   = reports_graph_area([['local_graph_id' => 4], ['local_graph_id' => 5]], $report, ['align' => 2], 0, 0, false);

	expect(substr_count($html, "<td style='padding:5px;text-align:center;'>"))->toBe(2)
		->and($html)->not->toContain("text-align='");
});
