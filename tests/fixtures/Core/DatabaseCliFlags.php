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

array_shift($_SERVER['argv']);

if ($_SERVER['argv'][0] === 'analyze') {
	require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';

	// Supply the imports for the source slice. Run the entry point's flag
	// normalization, then use the same parser as Application::run().
	class_alias(Cacti\Console\Application::class, 'Application');
	class_alias(Cacti\Console\Command\AnalyzeDatabaseCommand::class, 'AnalyzeDatabaseCommand');
	class_alias(Cacti\Console\Text::class, 'Text');
	$file = dirname(__DIR__, 3) . '/cli/analyze_database.php';
	require cacti_fixture_source_region($file, '~^(\$application = new Application.*?)(?=^exit\(\$application->run\(\$args\)\);)~ms', '');
	$input = Cacti\Console\Input\ArgumentParser::parse($spec, array_slice($args, 2));

	if ($input->help || $input->flag('version')) {
		exit($application->run($args));
	}

	print json_encode(['debug' => $input->flag('debug'), 'local' => $input->flag('local')], JSON_THROW_ON_ERROR);
	exit(0);
}

$file = dirname(__DIR__, 3) . '/cli/repair_database.php';
cacti_fixture_source_function(CACTI_PATH_LIBRARY . '/functions.php', 'cacti_sizeof', '');
cacti_fixture_source_function($file, 'display_version', '');
cacti_fixture_source_function($file, 'display_help', '');

// Run the repair script's actual argument handling, stopping before any database work.
require cacti_fixture_source_region($file, '~(// process calling arguments.*?)(?=\$base_tables = get_cacti_base_tables)~s', '');
print json_encode(compact('debug', 'local', 'rtables', 'force', 'dynamic', 'form'), JSON_THROW_ON_ERROR);
