<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace DatabaseMaintenance;

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root     = dirname(__DIR__, 3);
$scenario = $argv[1];
$events   = [];

function cacti_log(mixed $string, bool $output = false, string $environ = 'CMDPHP', mixed $level = '') : bool {
	if (str_starts_with($string, 'WARNING: The upgrade function')) {
		$GLOBALS['events'][] = $string;
	}

	return true;
}

function db_fetch_assoc(string $sql, bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	$GLOBALS['events'][] = preg_match('/FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\)/i', $sql) ? 'metadata' : 'unexpected query';

	if (in_array($GLOBALS['scenario'], ['unavailable', 'no-result'], true)) {
		return $GLOBALS['scenario'] === 'no-result';
	}

	return [
		['TABLE_NAME' => 'host', 'ENGINE' => 'InnoDB', 'ROW_FORMAT' => 'Compact'],
		['TABLE_NAME' => 'graph_local', 'ENGINE' => 'InnoDB', 'ROW_FORMAT' => 'dYnAmIc'],
		['TABLE_NAME' => 'poller_output', 'ENGINE' => 'memory', 'ROW_FORMAT' => 'Fixed'],
		['TABLE_NAME' => 'unrelated', 'ENGINE' => 'InnoDB', 'ROW_FORMAT' => 'Compact'],
	];
}

function db_execute(string $sql, bool $log = true, mixed $db_conn = false, float $timeout = 0) : mixed {
	$GLOBALS['events'][] = $sql;

	return true;
}

function upgrade_standard() : void {
	$GLOBALS['events'][] = 'standard';
}

function upgrade_contract(string $old, string $new) : bool {
	$GLOBALS['events'][] = "contract $old $new";

	return $GLOBALS['scenario'] !== 'upgrade-contract-refused';
}

function upgrade_throws() : void {
	throw new \RuntimeException('broken step');
}

function upgrade_unknown(string $only) : void {
	$GLOBALS['events'][] = 'unexpected';
}

function upgrade_alternate(bool $force) : void {
	$GLOBALS['events'][] = $force ? 'alternate' : 'unexpected';
}

ob_start();

if (str_starts_with($scenario, 'upgrade')) {
	cacti_fixture_source_function($root . '/cli/audit_database.php', 'run_plugin_upgrade_step', __NAMESPACE__);
	cacti_fixture_source_block($root . '/cli/audit_database.php', __NAMESPACE__,
		'~(if \(function_exists\(\$ufunc2\)\).*?\n\t{6}\}\n\n)~s',
		[
			'ufunc1'  => __NAMESPACE__ . '\\' . match ($scenario) {
				'upgrade-contract', 'upgrade-contract-refused' => 'upgrade_contract',
				'upgrade-throws'                               => 'upgrade_throws',
				'upgrade-unknown'                              => 'upgrade_unknown',
				default                                        => 'upgrade_standard',
			},
			'ufunc2'  => $scenario === 'upgrade-both' ? __NAMESPACE__ . '\\upgrade_alternate' : 'absent_callback',
			'pname'   => 'demo',
			'old'     => '1.0',
			'version' => '2.0',
		]);
} else {
	cacti_fixture_source_function($root . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
	cacti_fixture_source_function($root . '/lib/database.php', 'db_is_safe_identifier', __NAMESPACE__);

	foreach (['print_separator', 'table_structural_repair'] as $function) {
		cacti_fixture_source_function($root . '/cli/repair_database.php', $function, __NAMESPACE__);
	}

	$base_tables = ['host', 'graph_local', 'poller_output', 'missing'];
	$local       = true;
	$rtables     = true;
	$form        = '';
	$dynamic     = $scenario !== 'plain';
	table_structural_repair();
}

ob_end_clean();
print json_encode($events, JSON_THROW_ON_ERROR);
