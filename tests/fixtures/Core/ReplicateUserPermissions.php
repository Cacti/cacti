<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\ReplicateUserPermissions;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

// A successful empty read clears collector rows. A failed read must leave them intact.
const CACTI_WEB = false;

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function db_fetch_assoc(string $sql) : array|false {
	if (str_contains($sql, 'FROM settings')) {
		return [];
	}

	check(preg_match('/^SELECT \* FROM `?([a-z_]+)`?$/iD', $sql, $matches) === 1, 'Unexpected full-table query ' . $sql);
	$table                      = $matches[1];
	$GLOBALS['fixture_reads'][] = $table;

	return $GLOBALS['fixture_tables'][$table] ?? [['source' => $table]];
}

function replicate_out_table(mixed $db_conn, array &$data, string $table, int $remote_poller_id, bool $truncate = true, mixed $exclude = false) : bool {
	check($db_conn === $GLOBALS['fixture_connection'] && $remote_poller_id === 2, 'Wrong collector for ' . $table);

	if ($data === [['filtered' => true]]) {
		return true;
	}

	check($truncate && $exclude === false, 'Expected table replacement for ' . $table);
	check(!array_key_exists($table, $GLOBALS['fixture_replicated']), 'Duplicated table ' . $table);
	$GLOBALS['fixture_replicated'][$table] = $data;

	return true;
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
	$GLOBALS['fixture_logs'][] = [$message, $environ];
}

function poller_connect_to_remote(int $remote_poller_id) : mixed {
	return $GLOBALS['fixture_connection'];
}

// The filtered data, settings, plugin hook, and collector stats paths use separate policies.
function db_fetch_assoc_prepared(string $sql, array $params) : array {
	return [['filtered' => true]];
}

function db_fetch_row_prepared(string $sql, array $params) : array {
	return [];
}

function cacti_sizeof(array $data) : int {
	return count($data);
}

function db_fetch_cell(string $sql, string $column, bool $log, mixed $db_conn) : int {
	return 0;
}

function db_execute(string $sql, bool $log, mixed $db_conn) : bool {
	return true;
}

function replicate_table_to_poller(mixed $db_conn, array &$data, string $table) : void {
}

function replicate_out_admin_notifications(mixed $db_conn, int $remote_poller_id) : void {
}

function replicate_out_stale_poller_items(mixed $db_conn, int $remote_poller_id) : bool {
	return true;
}

function api_plugin_hook_function(string $hook, array $args) : void {
}

function replicate_log(string $message) : void {
}

// A collector already at the current version has no Audit tables to upgrade
function replicate_out_audit_schema(mixed $rcnn_id, int $remote_poller_id) : bool {
	return true;
}

$source = dirname(__DIR__, 3) . '/lib/poller.php';
\cacti_fixture_source_function($source, 'replicate_out_full_tables', __NAMESPACE__);
\cacti_fixture_source_function($source, 'replicate_out_filtered_table', __NAMESPACE__);
\cacti_fixture_source_function($source, 'replicate_out_settings', __NAMESPACE__);
\cacti_fixture_source_function($source, 'replicate_out', __NAMESPACE__);

$core = [
	'automation_graph_rule_items', 'automation_graph_rules', 'automation_match_rule_items',
	'automation_snmp', 'automation_snmp_items', 'automation_templates', 'automation_tree_rule_items',
	'automation_tree_rules', 'data_input', 'host_template', 'host_template_graph',
	'host_template_snmp_query', 'snmp_query', 'data_input_fields', 'poller', 'version'
];
$plugins = ['plugin_config', 'plugin_hooks', 'plugin_realms'];
$auth    = [
	'user_auth', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms',
	'user_auth_group_realm', 'user_auth_perms', 'user_auth_realm', 'user_auth_row_cache', 'login_providers'
];

$GLOBALS['fixture_connection'] = new \stdClass();
$groups                        = [
	'all'  => array_merge($core, $plugins, $auth), 'plugins' => $plugins, 'auth' => $auth,
	'data' => [], 'settings' => [], 'unknown' => []
];
$cases = [
	'populated' => [],
	'empty'     => ['host_template' => [], 'plugin_hooks' => [], 'user_auth_perms' => []],
	'failed'    => ['host_template' => false, 'plugin_hooks' => false, 'user_auth_group' => false, 'user_auth_perms' => false]
];

$scenario = $argv[1] ?? null;

if ($scenario !== null && $scenario !== 'offline' && !array_key_exists($scenario, $cases)) {
	throw new \InvalidArgumentException('Unknown replication scenario ' . $scenario);
}

foreach ($groups as $class => $tables) {
	foreach ($cases as $case => $results) {
		if ($scenario !== null && $scenario !== $case) {
			continue;
		}

		$GLOBALS['fixture_tables']     = $results;
		$GLOBALS['fixture_reads']      = [];
		$GLOBALS['fixture_replicated'] = [];
		$GLOBALS['fixture_logs']       = [];

		check(replicate_out(2, $class), 'Expected successful sync for ' . $class);
		check($GLOBALS['fixture_reads'] === $tables, 'Wrong tables or read order for ' . $class);
		$writes = [];
		$failed = [];

		foreach ($tables as $table) {
			$rows = $results[$table] ?? [['source' => $table]];

			if ($rows === false) {
				$failed[] = $table;
			} else {
				$writes[$table] = $rows;
			}
		}

		check($GLOBALS['fixture_replicated'] === $writes, "Wrong collector writes or write order for $class with $case rows");
		check(count($GLOBALS['fixture_logs']) === count($failed), 'Unexpected number of warnings for ' . $class);

		foreach ($failed as $index => $table) {
			[$message, $environ] = $GLOBALS['fixture_logs'][$index];
			check($environ === 'REPLICATE' && str_contains($message, 'WARNING:') && str_contains($message, $table)
				&& str_contains($message, 'Remote Poller 2'), 'Missing table or collector warning for ' . $table);
		}
	}
}

if ($scenario === null || $scenario === 'offline') {
	$GLOBALS['fixture_reads']      = [];
	$GLOBALS['fixture_replicated'] = [];
	$GLOBALS['fixture_connection'] = false;
	check(!replicate_out(2, 'all'), 'Expected failed sync when the collector is offline');
	check($GLOBALS['fixture_reads'] === [] && $GLOBALS['fixture_replicated'] === [], 'Offline collector should perform no table replication');
}

print json_encode(['passed' => $scenario ?? 'replicate-user-permissions'], JSON_THROW_ON_ERROR) . "\n";
