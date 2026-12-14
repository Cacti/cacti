<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Runs the real host_reindex() and checks the command it would launch.

namespace CactiHostReindexFixture;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', 'unix');
}

if (!defined('CACTI_PATH_CLI')) {
	define('CACTI_PATH_CLI', $root . '/cli');
}

require $root . '/lib/functions.php';

cacti_fixture_source_function($root . '/host.php', 'host_reindex', __NAMESPACE__);

$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'host-reindex-command', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/fixtures/Core/HostReindexCommand.php', 'tests/Helpers/FixtureCoverage.php', 'tests/Helpers/RequestCoverage.php'],
];

function shell_exec(string $command) : ?string {
	$GLOBALS['commands'][] = $command;

	return '';
}

function gfrv(string $name) : mixed {
	return $GLOBALS['host_id'];
}

function read_config_option(string $name) : string {
	return '/usr/bin/php';
}

function db_fetch_cell_prepared(string $query, array $params) : int {
	return 0;
}

function raise_message(mixed ...$arguments) : void {
}

function __(string $format, mixed ...$args) : string {
	return vsprintf($format, $args);
}

foreach ([[42, " --qid=all --id='42'"], ['', " --qid=all --id=''"]] as [$host_id, $suffix]) {
	$GLOBALS['commands'] = [];
	$GLOBALS['host_id']  = $host_id;

	host_reindex();

	if (count($GLOBALS['commands']) !== 1 || !str_ends_with($GLOBALS['commands'][0], $suffix)) {
		throw new RuntimeException('Unexpected reindex command: ' . implode(' | ', $GLOBALS['commands']));
	}

	$GLOBALS['cacti_fixture_contract']['assertions']++;
}

$GLOBALS['cacti_fixture_contract']['complete'] = true;

print "Host reindex command passed\n";
