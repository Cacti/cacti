<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Console\Command;

// Loaded only in the child process. Keep the real parser, SQL construction and output.
final class MaintenanceFixture {
	public static array $rows     = [];
	public static array $writes   = [];
	public static array $logs     = [];
	public static array $actions  = [];
	public static bool $success   = true;
	public static bool $flagged = false;
	public static bool $unwritable = false;
	public static bool $binlog    = true;
	public static array $tables   = [];
	public static array $config   = [];
	public static array $commands = [];
	public static array $files    = [];
	public static array $dirs     = [];
	public static array $links    = [];
	public static array $owners   = [];

	public static bool $versionLoaded = true;
	public static array $queries      = [];
	public static array $jobs         = [];
	public static array $categories   = [];
	public static array $polls        = [];
	public static array $requests     = [];
	public static bool $curl          = true;
	public static array $exits        = [];
	public static array $ended        = [];

	public static function read(string $sql, array $params = []): mixed {
		self::$queries[] = $sql;

		foreach (self::$rows as $pattern => $result) {
			if (str_contains($sql, $pattern)) {
				return $result instanceof \Closure ? $result($params) : $result;
			}
		}

		throw new \LogicException("Unexpected query: $sql");
	}
}
function db_fetch_assoc(string $sql): mixed {
	return MaintenanceFixture::read($sql);
}
function db_fetch_assoc_prepared(string $sql, array $params = []): mixed {
	return MaintenanceFixture::read($sql, $params);
}
function db_fetch_row(string $sql): mixed {
	return MaintenanceFixture::read($sql);
}
function db_fetch_row_prepared(string $sql, array $params = []): mixed {
	return MaintenanceFixture::read($sql, $params);
}
function db_fetch_cell_prepared(string $sql, array $params = []): mixed {
	return MaintenanceFixture::read($sql, $params);
}
function db_execute(string $sql): bool {
	return db_execute_prepared($sql);
}
function db_execute_prepared(string $sql, array $params = []): bool {
	MaintenanceFixture::$writes[] = [$sql, $params];

	return MaintenanceFixture::$success;
}
function db_binlog_enabled(): bool {
	return MaintenanceFixture::$binlog;
}
function db_switch_remote_to_main(): void {
	MaintenanceFixture::$actions[] = 'switch';
}
function cacti_log(string $message, bool $output = false, string $type = '', mixed $level = ''): void {
	MaintenanceFixture::$logs[]       = $message;
	MaintenanceFixture::$categories[] = $type;
}
function log_install_and_file(int $level, string $message, string $type, bool $output): void {
	MaintenanceFixture::$logs[] = $message;
}
function get_cacti_base_tables(): array {
	return ['host', 'poller'];
}
function db_table_exists(string $name): bool {
	return in_array($name, MaintenanceFixture::$tables, true) || in_array($name, get_cacti_base_tables(), true);
}

function db_fetch_cell(string $sql): mixed {
	return MaintenanceFixture::read($sql);
}
function register_process_start(string $task, string $id, int $parent, int $timeout): bool {
	return MaintenanceFixture::$success;
}
function unregister_process(string $task, string $id, int $parent): void {
	MaintenanceFixture::$actions[] = [$task, $id];
}
function replicate_out(int $id, string $class): bool {
	MaintenanceFixture::$actions[] = [$id, $class];

	return $id !== 9 || $class !== 'all';
}
function rrd_init(): string {
	return 'pipe';
}
function process_poller_output(string $pipe): int {
	MaintenanceFixture::$actions[] = $pipe;

	return 3;
}
function rrd_close(string $pipe): void {
	MaintenanceFixture::$actions[] = 'closed';
}
function api_reapply_suggested_graph_title(int $id): void {
	MaintenanceFixture::$actions[] = ['graph', $id];
}
function update_graph_title_cache(int $id): void {
	MaintenanceFixture::$actions[] = ['graph-cache', $id];
}
function api_reapply_suggested_data_source_data(int $id): void {
	MaintenanceFixture::$actions[] = ['data', $id];
}
function update_data_source_title_cache(int $id): void {
	MaintenanceFixture::$actions[] = ['data-cache', $id];
}
function get_data_source_title(int $id): string {
	return "source $id";
}
function get_hash_data_template(int $id, string $type): string {
	return 'data-hash';
}
function get_hash_graph_template(int $id, string $type): string {
	return 'graph-hash';
}
function get_graph_title_cache(int $id): string {
	return "graph $id";
}
function api_delete_graphs(array $ids, int $mode): void {
	MaintenanceFixture::$actions[] = [$ids, $mode];
}

function read_poller_interval(): int {
	$interval = (int) read_config_option('poller_interval');

	return $interval > 0 ? $interval : 300;
}
function read_config_option(string $key): string {
	return MaintenanceFixture::$config[$key] ?? '';
}
function set_config_option(string $key, string $value): void {
	MaintenanceFixture::$config[$key] = $value;
}
function db_affected_rows(): int {
	return 5;
}
function exec(string $command, ?array &$output = null, ?int &$code = null): string {
	MaintenanceFixture::$commands[] = $command;
	$code                           = array_shift(MaintenanceFixture::$exits) ?? (MaintenanceFixture::$success ? 0 : 1);
	$output                         = $code ? ['tool failed'] : [];

	return '';
}
function exec_background(string $binary, array $args): void {
	MaintenanceFixture::$jobs[] = $args;
}
function cacti_process_still_running(int $pid): bool {
	return !in_array($pid, MaintenanceFixture::$ended, true);
}
function cacti_process_kill(int $pid, int $signal, string $type): void {
	MaintenanceFixture::$actions[] = ['stop', $pid];
}
function sleep(int $seconds): int {
	static $polls = 0;

	if (++$polls > 5) {
		throw new \LogicException('Batch did not finish');
	}

	if (MaintenanceFixture::$polls !== []) {
		(array_shift(MaintenanceFixture::$polls))();
	}

	return 0;
}
function file_exists(string $path): bool {
	if (in_array($path, MaintenanceFixture::$files, true)) {
		return true;
	}

	if (str_ends_with($path, '/include/config.php.dist') || str_ends_with($path, '/.md5sum')) {
		return \file_exists($path);
	}

	return false;
}

function detect_cpu_cores(): int {
	return 0;
}

function update_data_query_sort_cache(int $host, int $query): void {
	MaintenanceFixture::$actions[] = [$host, $query];
}
function get_best_data_query_index_type(int $host, int $query): string {
	return 'ifIndex';
}
function update_snmp_index_order(array $row): void {
	MaintenanceFixture::$actions[] = $row;
}
function api_device_save(mixed ...$arguments): int {
	MaintenanceFixture::$actions[] = $arguments;

	return MaintenanceFixture::$success ? $arguments[0] : 0;
}
function is_error_message(): bool {
	return MaintenanceFixture::$flagged || !MaintenanceFixture::$success;
}
function file_put_contents(string $path, string $data, int $flags = 0): int|false {
	if (MaintenanceFixture::$unwritable) {
		return false;
	}

	MaintenanceFixture::$files[] = [$path, $data, $flags];

	return strlen($data);
}
function db_qstr(string $value): string {
	return "'" . str_replace("'", "''", $value) . "'";
}
function getHosts(): array {
	return [1 => ['id' => 1, 'description' => 'Edge', 'hostname' => '192.0.2.1'], ['id' => 2, 'description' => 'Core', 'hostname' => '192.0.2.2']];
}
function db_fetch_insert_id(): int {
	return 7;
}
function getSites(): array {
	return [7 => ['id' => 7, 'name' => 'Main']];
}
function displaySites(array $sites, bool $quiet): void {
	MaintenanceFixture::$actions[] = $sites;
}

function cacti_process_registry_retire_expired_foreign(string $task, string $type): void {
}
function cacti_process_registry_local_rows(array $rows): array {
	return $rows;
}
function run_data_query(int $host, int $query, bool $debug = false, bool $force = false): void {
	MaintenanceFixture::$actions[] = [$host, $query, $force];
}
function fileowner(string $path): int {
	return 42;
}
function filegroup(string $path): int {
	return 24;
}
function data_source_path_within_rra(string $path): bool {
	return !str_starts_with($path, '/external/');
}
function clean_up_file_name(string $name): string {
	return $name;
}
function mkdir(string $path, int $mode, bool $recursive): bool {
	if ($path === '/rra/unwritable') {
		return false;
	}

	MaintenanceFixture::$dirs[] = $path;

	return true;
}
function is_dir(string $path): bool {
	return $path === '/rra' || in_array($path, MaintenanceFixture::$dirs, true);
}
function glob(string $pattern): array {
	return match ($pattern) {
		'/rra/nested/*'   => ['/rra/nested/file.rrd'],
		'/rra/no-group/*' => ['/rra/no-group/file.rrd'],
		default           => MaintenanceFixture::$links,
	};
}
function is_link(string $path): bool {
	return in_array($path, MaintenanceFixture::$links, true);
}
function chown(string $file, int $uid): bool {
	MaintenanceFixture::$owners[] = ['user', $file];

	return !str_contains($file, 'no-owner');
}
function chgrp(string $file, int $gid): bool {
	MaintenanceFixture::$owners[] = ['group', $file];

	return $file !== '/rra/no-group/file.rrd';
}
function rename(string $old, string $new): bool {
	MaintenanceFixture::$actions[] = [$old, $new];

	return MaintenanceFixture::$success;
}

function displayHosts(array $hosts, bool $quiet): void {
	MaintenanceFixture::$actions[] = ['hosts', $quiet];
}
function getSNMPQueries(): array {
	return [['name' => 'Interfaces']];
}
function displaySNMPQueries(array $rows, bool $quiet): void {
	MaintenanceFixture::$actions[] = $rows[0]['name'];
}
function getGraphTemplates(): array {
	return [['name' => 'Traffic']];
}
function displayGraphTemplates(array $rows, bool $quiet): void {
	MaintenanceFixture::$actions[] = $rows[0]['name'];
}
function object_cache_get_totals(string $type, int $id, bool $refresh = false): void {
	MaintenanceFixture::$actions[] = [$type, $id, $refresh];
}
function automation_hook_graph_template(int $id, int $template): void {
	MaintenanceFixture::$actions[] = ['template', $id, $template];
}
function object_cache_update_totals(string $action): void {
	MaintenanceFixture::$actions[] = $action;
}
function api_plugin_hook_function(string $name, array $params): void {
	MaintenanceFixture::$actions[] = [$name, $params];
}
function sql_save(array $record, string $table): int|false {
	MaintenanceFixture::$actions[] = [$table, $record];

	return MaintenanceFixture::$success ? 12 : false;
}
function change_data_template(int $id, int $template): void {
	MaintenanceFixture::$actions[] = [$id, $template];
}
function push_out_host(int $host, int $id): void {
	MaintenanceFixture::$actions[] = ['push', $host, $id];
}
function automation_update_device(int $id): void {
	MaintenanceFixture::$actions[] = ['automate', $id];
}
function graph_template_input_column_is_allowed(string $column): bool {
	return $column === 'color_id';
}
function passthru(string $command, ?int &$code = null): void {
	MaintenanceFixture::$commands[] = $command;
	$code                           = 7;
}
function defined(string $key): bool {
	return $key === 'CACTI_VERSION' ? MaintenanceFixture::$versionLoaded : \defined($key);
}
function function_exists(string $name): bool {
	if ($name === 'curl_init') {
		return MaintenanceFixture::$curl;
	}

	return $name === 'get_cacti_cli_version' ? MaintenanceFixture::$versionLoaded : \function_exists($name);
}
function get_cacti_db_version(): string {
	return '1.2.31';
}
function is_install_needed(): bool {
	return false;
}
function db_format_qualified_identifier(string $table): string|false {
	return $table === 'unsupported' ? false : \db_format_qualified_identifier($table);
}

function validate_is_regex(string $pattern): bool {
	return @preg_match('~' . $pattern . '~', '') !== false;
}
function getHostTemplates(): array {
	return [['name' => 'Router']];
}
function displayHostTemplates(array $templates, bool $quiet): void {
	MaintenanceFixture::$actions[] = $templates[0]['name'];
}
function getGraphTemplatesByHostTemplate(array $ids): array {
	return getGraphTemplates();
}
function displayTrees(bool $quiet): void {
	MaintenanceFixture::$actions[] = 'trees';
}
function displayTreeNodes(int $id, string $type, int $parent, bool $quiet): void {
	MaintenanceFixture::$actions[] = ['nodes', $id];
}
function displayHostGraphs(int $id, bool $quiet): void {
	MaintenanceFixture::$actions[] = ['graphs', $id];
}
function api_tree_sort_branch(int $parent, int $tree): void {
	MaintenanceFixture::$actions[] = ['sort', $tree];
}
function api_tree_item_save(mixed ...$values): int {
	MaintenanceFixture::$actions[] = $values;

	return MaintenanceFixture::$success ? 15 : 0;
}
function import_xml_data(string &$xml, bool $info, int $profile, bool $orphans, bool $replace): array|false {
	MaintenanceFixture::$actions[] = [$xml, $profile, $orphans, $replace];

	return MaintenanceFixture::$success ? [] : false;
}
function import_display_results(array $data, array $options, bool $html, bool $preview): void {
	MaintenanceFixture::$actions[] = ['preview', $preview];
}

function file_get_contents(string $file): string|false {
	return str_ends_with($file, '/.md5sum') && !MaintenanceFixture::$success ? false : \file_get_contents($file);
}

function preg_split(string $pattern, string $text, int $limit = -1, int $flags = 0): array|false {
	return MaintenanceFixture::$success ? \preg_split($pattern, $text, $limit, $flags) : false;
}

// No request leaves the test: the handle only records its options.
function curl_init(): \ArrayObject {
	return new \ArrayObject();
}
function curl_setopt(\ArrayObject $handle, int $option, mixed $value): bool {
	$handle[$option] = $value;

	return true;
}
function curl_exec(\ArrayObject $handle): string|bool {
	MaintenanceFixture::$requests[] = $handle->getArrayCopy();

	return MaintenanceFixture::read('geocode');
}
function curl_error(\ArrayObject $handle): string {
	return 'no route';
}
