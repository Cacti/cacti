<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace DuplicateGraphCallersFixture;

/*
 * Runs the real api_clone_device_template() with api_duplicate_graph() failing
 * for graph template 5 and succeeding for 6, and reports what was written.
 * argv[1]: gt (clone a graph template) | dq (clone a data query graph template)
 */

require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$mode     = $argv[1] ?? 'gt';
$config   = ['base_path' => dirname(__DIR__, 3)];
$executed = [];
$logged   = [];
$duped    = [];

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/api_device.php', 'api_clone_device_template', __NAMESPACE__);

function cacti_sizeof(mixed $value): int {
	return is_array($value) ? count($value) : 0;
}

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP'): void {
	$GLOBALS['logged'][] = $message;
}

function api_clone_message(string $message, bool $force = false): void {
}

function generate_hash(): string {
	return 'hash';
}

function api_clone_get_unique_name(string $name, string $table, string $column): string {
	return $name . ' (1)';
}

function sql_save(array $save, string $table): int {
	return 99;
}

function data_query_duplicate(int|string $id, string $name): int {
	return 70;
}

function api_clone_device_template_get_objects(int $template_id): array {
	return [
		'graph_templates'            => [5 => ['name' => 'Failing GT'], 6 => ['name' => 'Working GT']],
		'data_queries'               => [7 => ['name' => 'DQ', 'xml_path' => '']],
		'data_query_graph_templates' => [
			5 => ['snmp_query_id' => 7, 'name' => 'Failing GT', 'sqname' => 'Failing graph'],
			6 => ['snmp_query_id' => 7, 'name' => 'Working GT', 'sqname' => 'Working graph'],
		],
	];
}

function api_duplicate_graph(int $local_graph_id, int $graph_template_id, string $title, bool $map = true): int|false {
	$GLOBALS['duped'][] = $graph_template_id;

	return $graph_template_id === 5 ? false : 600 + $graph_template_id;
}

function db_fetch_row_prepared(string $sql, array $params = []): array {
	return ['id' => 1, 'name' => 'Template'];
}

function db_fetch_assoc_prepared(string $sql, array $params = []): array {
	return [];
}

function db_fetch_cell_prepared(string $sql, array $params = []): int {
	return str_contains($sql, 'FROM snmp_query_graph') && !str_contains($sql, '_rrd') ? 200 + $params[1] : 0;
}

function db_execute_prepared(string $sql, array $params = []): bool {
	$GLOBALS['executed'][] = [preg_replace('/\s+/', ' ', trim($sql)), $params];

	return true;
}

register_shutdown_function(static function (): void {
	// the function ends with exit, so the verdict is printed from here
	$written = array_values(array_filter(
		$GLOBALS['executed'],
		static fn (array $call): bool => str_starts_with($call[0], 'INSERT INTO host_template_graph (') || str_starts_with($call[0], 'UPDATE snmp_query_graph SET')
	));

	print json_encode(['written' => $written, 'logged' => $GLOBALS['logged'], 'duped' => $GLOBALS['duped']], JSON_THROW_ON_ERROR) . PHP_EOL;
});

if ($mode === 'gt') {
	api_clone_device_template(1, 'Copy', '', '5,6,5', '', '', '', '', '', false, false);
} else {
	api_clone_device_template(1, 'Copy', '', '', '', '7', '', '', '', false, false);
}
