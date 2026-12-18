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
 * Each permission check of the Location filter and of the report item Site
 * choices is removed or inverted in a copy of the code, and the probe that
 * PermissionDisclosureTest.php uses must then see the hidden names. A mutant
 * the probe does not notice means the tests no longer guard that check.
 */

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

/**
 * Copy the files the probe loads into a scratch tree, replace $search with
 * $replace in one of them, and run the probe there.
 */
function graph_filter_mutant_probe(string $file, string $search, string $replace, array $scenario) : array {
	$root = dirname(__DIR__, 2);
	$copy = sys_get_temp_dir() . '/cacti-filter-mutant-' . bin2hex(random_bytes(6));

	foreach (array('lib/auth.php', 'lib/html.php', 'lib/functions.php', 'lib/html_reports.php', 'tests/Helpers/RequestCoverage.php', 'tests/Helpers/SourceSlice.php', 'tests/fixtures/Core/PermissionDisclosureProbe.php') as $path) {
		if (!is_dir(dirname($copy . '/' . $path))) {
			mkdir(dirname($copy . '/' . $path), 0700, true);
		}

		copy($root . '/' . $path, $copy . '/' . $path);
	}

	$source = file_get_contents($copy . '/' . $file);

	expect(substr_count($source, $search))->toBe(1, "the mutation point in $file is gone");

	file_put_contents($copy . '/' . $file, str_replace($search, $replace, $source));

	try {
		return cacti_test_isolated_probe($copy . '/tests/fixtures/Core/PermissionDisclosureProbe.php', array(json_encode($scenario)));
	} finally {
		exec('rm -rf ' . escapeshellarg($copy));
	}
}

test('the Location filter shows hidden locations once its permission check is removed', function (string $search, string $replace) {
	$output = graph_filter_mutant_probe('lib/auth.php', $search, $replace, array('mode' => 'location_filter'))['output'];

	expect($output)->toContain('Secret room');
})->with(array(
	'no device check'       => array("if (\$auth_method != 0 && !get_simple_device_perms(\$user_id)) {\n\t\t\$host_rows = -1;\n\t\t\$hosts     = get_allowed_devices('', '', '', \$host_rows, \$user_id);\n\n\t\tif (!cacti_sizeof(\$hosts)) {\n\t\t\treturn array();", "if (false) {\n\t\t\$host_rows = -1;\n\t\t\$hosts     = get_allowed_devices('', '', '', \$host_rows, \$user_id);\n\n\t\tif (!cacti_sizeof(\$hosts)) {\n\t\t\treturn array();"),
	'inverted simple perms' => array("if (\$auth_method != 0 && !get_simple_device_perms(\$user_id)) {\n\t\t\$host_rows = -1;\n\t\t\$hosts     = get_allowed_devices('', '', '', \$host_rows, \$user_id);\n\n\t\tif (!cacti_sizeof(\$hosts)) {\n\t\t\treturn array();", "if (\$auth_method != 0 && get_simple_device_perms(\$user_id)) {\n\t\t\$host_rows = -1;\n\t\t\$hosts     = get_allowed_devices('', '', '', \$host_rows, \$user_id);\n\n\t\tif (!cacti_sizeof(\$hosts)) {\n\t\t\treturn array();"),
	'device list ignored'   => array("\$sql_where .= (\$sql_where != '' ? ' AND ' : 'WHERE ') . 'id IN (' . implode(', ', \$host_ids) . ')';", "\$host_ids = array();"),
));

test('the Location filter of a hidden site shows its locations once the site condition replaces the device check', function () {
	$output = graph_filter_mutant_probe('lib/auth.php', "\$sql_where .= (\$sql_where != '' ? ' AND ' : 'WHERE ') . 'id IN (' . implode(', ', \$host_ids) . ')';", "\$sql_where = \$sql_where != '' ? \$sql_where : 'WHERE 1';", array('mode' => 'location_filter', 'where' => "WHERE site_id = '2'"))['output'];

	expect($output)->toContain('Secret room');
});

test('the Location filter shows hidden locations once it reads the host table directly again', function () {
	$output = graph_filter_mutant_probe('lib/html.php', "\$locations = get_allowed_locations(preg_replace('/^\\s*WHERE\\s+/i', '', \$sql_where));", "\$locations = array_column(db_fetch_assoc(\"SELECT DISTINCT location FROM host \$sql_where ORDER BY location ASC\"), 'location');", array('mode' => 'location_filter'))['output'];

	expect($output)->toContain('Secret room');
});

test('a report item offers every site once its permission check is removed or inverted', function (string $replace) {
	$search = "if (read_config_option('auth_method') != 0 && !get_simple_device_perms(\$_SESSION['sess_user_id'])) {\n\t\t\$sites += array_column(get_allowed_sites(), 'name', 'id');";
	$output = graph_filter_mutant_probe('lib/html_reports.php', $search, $replace, array('mode' => 'report_sites'))['output'];

	expect($output)->toHaveKey(2);
})->with(array(
	'no check'       => array("if (false) {\n\t\t\$sites += array_column(get_allowed_sites(), 'name', 'id');"),
	'inverted check' => array("if (read_config_option('auth_method') != 0 && get_simple_device_perms(\$_SESSION['sess_user_id'])) {\n\t\t\$sites += array_column(get_allowed_sites(), 'name', 'id');"),
));

test('a report item names a saved hidden site once the Restricted label is dropped', function () {
	$output = graph_filter_mutant_probe('lib/html_reports.php', "? __('Deleted') : __('Restricted');", "? __('Deleted') : \$exists;", array('mode' => 'report_sites', 'site_id' => 2))['output'];

	expect($output[2])->toBe('Other site');
});
