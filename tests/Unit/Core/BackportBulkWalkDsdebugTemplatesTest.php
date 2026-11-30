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

$repoRoot = dirname(__DIR__, 3);

test('include/global_arrays.php allows mass changes to bulk_walk_size (#9045)', function () use ($repoRoot) : void {
	$src = (string) file_get_contents($repoRoot . '/include/global_arrays.php');

	expect($src)->toContain("'max_oids',\n\t\t'bulk_walk_size'");
});

test('lib/dsdebug.php resolves RRD path via get_data_source_path() and guards missing files (#8866)', function () use ($repoRoot) : void {
	$src = (string) file_get_contents($repoRoot . '/lib/dsdebug.php');

	expect($src)->toContain("\$real_path = get_data_source_path(\$c['datasource'], true);")
		->and($src)->not->toContain("\$real_path = str_replace('<path_rra>', \$config['rra_path'], \$dtd['data_source_path']);")
		->and($src)->toContain("if (!file_exists(\$real_path)) {\n\t\t\t\t\t\$info['owner'] = '';");
});

test('templates_import.php escapes orphan item names before rendering HTML (#8866)', function () use ($repoRoot) : void {
	$src = (string) file_get_contents($repoRoot . '/templates_import.php');

	expect($src)->toContain("implode('<br>', array_map('html_escape', \$orphan_array))")
		->and($src)->not->toContain("implode('<br>', \$orphan_array)");
});

test('SECURITY.md is present on 1.2.31 (#9004)', function () use ($repoRoot) : void {
	$policy = (string) file_get_contents($repoRoot . '/SECURITY.md');

	expect($policy)->toContain('Reporting a Vulnerability');
});
