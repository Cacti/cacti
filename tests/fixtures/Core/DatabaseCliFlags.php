<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
require_once dirname(__DIR__, 3) . '/include/cli_only.php';
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

define('CACTI_PATH_LIBRARY', dirname(__DIR__, 3) . '/lib');
define('COPYRIGHT_YEARS', '2004-2026');

function get_cacti_cli_version() : string {
	return 'test';
}

$repair = $argv[1] === 'repair';
$file   = dirname(__DIR__, 3) . '/cli/' . ($repair ? 'repair' : 'analyze') . '_database.php';

array_shift($_SERVER['argv']);
cacti_fixture_source_function(CACTI_PATH_LIBRARY . '/functions.php', 'cacti_sizeof', '');
cacti_fixture_source_function($file, 'display_version', '');
cacti_fixture_source_function($file, 'display_help', '');

// Run the script's actual argument handling, stopping before any database work.
require cacti_fixture_source_region($file, '~(// process calling arguments.*?)(?=\$base_tables = get_cacti_base_tables|print \'NOTE: Analyzing All)~s', '');
print json_encode(compact(...($repair ? ['debug', 'local', 'rtables', 'force', 'dynamic', 'form'] : ['debug', 'local'])), JSON_THROW_ON_ERROR);
