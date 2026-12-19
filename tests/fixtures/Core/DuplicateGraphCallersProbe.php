<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace DuplicateGraphCallersFixture;

/*
 * Runs the real api_clone_device_template() with api_duplicate_graph() failing
 * for graph template 5 and succeeding for 6, and reports what was written.
 * argv[1]: gt (clone a graph template) | dq (clone a data query graph template)
 *   | dqdt (clone a data query whose graph templates 6 and 8 share data template 40)
 *   | dqdtfail (as dqdt, but the data template clone fails)
 */

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$mode     = $argv[1] ?? 'gt';
$config   = ['base_path' => dirname(__DIR__, 3)];
$executed = [];
$logged   = [];
$duped    = [];
$dt_duped = [];
$returned = 'exited';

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
	$dqgt = [
		5 => ['snmp_query_id' => 7, 'name' => 'Failing GT', 'sqname' => 'Failing graph'],
		6 => ['snmp_query_id' => 7, 'name' => 'Working GT', 'sqname' => 'Working graph'],
	];

	if (str_starts_with($GLOBALS['mode'], 'dqdt')) {
		$dqgt[8] = ['snmp_query_id' => 7, 'name' => 'Second GT', 'sqname' => 'Second graph'];
	}

	return [
		'graph_templates'            => [5 => ['name' => 'Failing GT'], 6 => ['name' => 'Working GT']],
		'data_queries'               => [7 => ['name' => 'DQ', 'xml_path' => '']],
		'data_query_graph_templates' => $dqgt,
	];
}

function api_duplicate_graph(int $local_graph_id, int $graph_template_id, string $title, bool $map = true): int|false {
	$GLOBALS['duped'][] = $graph_template_id;

	return $graph_template_id === 5 ? false : 600 + $graph_template_id;
}

function api_duplicate_data_source(int $local_data_id, int $data_template_id, string $name): int|false {
	$GLOBALS['dt_duped'][] = $data_template_id;

	return $GLOBALS['mode'] === 'dqdtfail' ? false : 41;
}

function db_fetch_row_prepared(string $sql, array $params = []): array {
	return ['id' => 1, 'name' => 'Template'];
}

function db_fetch_assoc_prepared(string $sql, array $params = []): array {
	if (str_starts_with($GLOBALS['mode'], 'dqdt') && str_contains($sql, 'FROM snmp_query_graph_rrd')) {
		return [['data_template_rrd_id' => 400, 'snmp_field_name' => 'in'], ['data_template_rrd_id' => 401, 'snmp_field_name' => 'out']];
	}

	return [];
}

function db_fetch_cell_prepared(string $sql, array $params = []): mixed {
	if (str_contains($sql, 'FROM snmp_query_graph') && !str_contains($sql, '_rrd')) {
		return 200 + $params[1];
	}

	if (!str_starts_with($GLOBALS['mode'], 'dqdt')) {
		return 0;
	}

	if (str_contains($sql, 'SELECT data_template_id')) {
		// the rows data_query_duplicate() copied still name the original data template
		return 40;
	} elseif (str_contains($sql, 'SELECT data_source_name')) {
		return 'ds' . $params[0];
	} elseif (str_contains($sql, 'FROM data_template_rrd')) {
		return 500 + (int) substr($params[1], 2);
	}

	return 'DT';
}

function db_execute_prepared(string $sql, array $params = []): bool {
	$GLOBALS['executed'][] = [preg_replace('/\s+/', ' ', trim($sql)), $params];

	return true;
}

register_shutdown_function(static function (): void {
	$written = array_values(array_filter(
		$GLOBALS['executed'],
		static fn (array $call): bool => str_starts_with($call[0], 'INSERT INTO host_template_graph (') || str_starts_with($call[0], 'UPDATE snmp_query_graph SET')
	));

	print json_encode([
		'written'  => $written,
		'logged'   => $GLOBALS['logged'],
		'duped'    => $GLOBALS['duped'],
		'executed' => $GLOBALS['executed'],
		'dt_duped' => $GLOBALS['dt_duped'],
		'returned' => $GLOBALS['returned'],
	], JSON_THROW_ON_ERROR) . PHP_EOL;
});

if ($mode === 'gt') {
	$returned = api_clone_device_template(1, 'Copy', '', '5,6,5', '', '', '', '', '', false, false);
} else {
	$returned = api_clone_device_template(1, 'Copy', '', '', '', '7', '', '', '', false, false);
}
