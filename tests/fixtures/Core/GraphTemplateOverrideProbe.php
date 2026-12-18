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
 * Runs the unchanged graph_template_has_override() against the template rows in the JSON
 * argument and prints the result.
 *
 *   php GraphTemplateOverrideProbe.php '{"graph":{"t_title":""},"dtd":[],"inputs":[],"rrd":[{"t_rrd_maximum":"on"}],"gti":0}'
 */

namespace CactiGraphTemplateOverride;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/template.php', 'graph_template_has_override', __NAMESPACE__);

function db_fetch_row_prepared($sql, $params = array()) {
	return $GLOBALS['gto']['graph'];
}
function db_fetch_assoc_prepared($sql, $params = array()) {
	if (str_contains($sql, 'data_input_data')) {
		return $GLOBALS['gto']['inputs'];
	}

	return str_contains($sql, 'SELECT DISTINCT dtd.*') ? $GLOBALS['gto']['dtd'] : $GLOBALS['gto']['rrd'];
}
function db_fetch_cell_prepared($sql, $params = array()) {
	return $GLOBALS['gto']['gti'];
}
function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

$GLOBALS['gto'] = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

print json_encode(array('result' => graph_template_has_override(354)));
