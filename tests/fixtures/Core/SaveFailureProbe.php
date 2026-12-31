<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real form_save() of graphs.php or data_sources.php against a fake
 * request and prints the saves, messages and redirect it produced as JSON.
 *
 *   php SaveFailureProbe.php <graphs|data_sources> '<json scenario>'
 *
 * Scenario keys: request (the form values), fail (tables whose sql_save()
 * returns false) and ids (table => id that sql_save() returns). The optional
 * function key runs form_actions() instead, with items as the selected IDs
 * and duplicate_fails making api_duplicate_graph() return false.
 */

namespace Assert {
	class NotBlank {
	}

	class Regex {
		public function __construct(mixed $pattern) {
		}
	}

	class Callback extends Regex {
	}
}

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
		exit;
	}

	$root = dirname(__DIR__, 3);

	require $root . '/tests/Helpers/FixtureCoverage.php';
	require $root . '/tests/Helpers/SourceSlice.php';
	require $root . '/include/global_constants.php';

	$scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
	$request  = $scenario['request'];
	$verdict  = ['saves' => [], 'messages' => [], 'config' => [], 'calls' => []];

	register_shutdown_function(static function () : void {
		print json_encode($GLOBALS['verdict'], JSON_THROW_ON_ERROR);
	});

	class CactiValidator {
		public static function validateInput(mixed $value, string $name, array $constraints, int $message = 3) : mixed {
			return $value;
		}

		// the checks of single fields get the value first
		public static function __callStatic(string $name, array $args) : mixed {
			return $args[0];
		}
	}

	function csrf_require_post() : void {
	}

	function isrv(string $name) : bool {
		return isset($GLOBALS['request'][$name]);
	}

	function ierv(string $name) : bool {
		return empty($GLOBALS['request'][$name]);
	}

	function grv(string $name, mixed $default = '') : mixed {
		return $GLOBALS['request'][$name] ?? $default;
	}

	function gnrv(string $name, mixed $default = '') : mixed {
		return grv($name, $default);
	}

	function gfrv(string $name) : mixed {
		return grv($name);
	}

	function srv(string $name, mixed $value) : void {
		$GLOBALS['request'][$name] = $value;
	}

	function template_row_belongs_to(string $table, int $id, int $owner, bool $allow_new = false) : bool {
		return true;
	}

	function form_input_validate(mixed $value, string $name, mixed ...$args) : mixed {
		return $value;
	}

	function is_error_message() : bool {
		return false;
	}

	function raise_message(int|string $id, string $message = '', int $level = 0) : void {
		$GLOBALS['verdict']['messages'][] = $id;
	}

	function sql_save(array $save, string $table) : int|false {
		$GLOBALS['verdict']['saves'][] = $table;

		if (in_array($table, $GLOBALS['scenario']['fail'] ?? [], true)) {
			return false;
		}

		return $GLOBALS['scenario']['ids'][$table] ?? 10;
	}

	function set_config_option(string $name, mixed $value) : void {
		$GLOBALS['verdict']['config'][] = $name;
	}

	function db_fetch_cell_prepared(string $sql, array $params = []) : int {
		return 0;
	}

	function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
		return [];
	}

	function db_execute_prepared(string $sql, array $params = []) : bool {
		return true;
	}

	function db_begin_transaction() : bool {
		return true;
	}

	function db_commit_transaction() : bool {
		return true;
	}

	function db_rollback_transaction() : bool {
		return true;
	}

	function cacti_sizeof(mixed $value) : int {
		return is_array($value) ? count($value) : 0;
	}

	function __(string $text, mixed ...$args) : string {
		return $text;
	}

	function snmpagent_graphs_action_bottom(array $args) : void {
	}

	function api_plugin_hook_function(string $hook, mixed $args = null) : mixed {
		return $args;
	}

	function sanitize_unserialize_selected_items(mixed $items) : array|false {
		return $GLOBALS['scenario']['items'] ?? false;
	}

	function cacti_count(mixed $value) : int {
		return is_array($value) ? count($value) : 0;
	}

	function api_duplicate_graph(int $local_graph_id, int $graph_template_id, string $title, bool $map = true) : int|false {
		$GLOBALS['verdict']['calls'][] = 'api_duplicate_graph ' . $local_graph_id . ' ' . $graph_template_id;

		return empty($GLOBALS['scenario']['duplicate_fails']) ? 99 : false;
	}

	function cacti_redirect(string $path, array $params = []) : never {
		exit;
	}

	function data_source_path_is_clean(string $path) : bool {
		return true;
	}

	foreach (['update_graph_title_cache', 'api_graph_change_device', 'change_graph_template', 'update_graph_data_query_cache',
		'change_data_template', 'update_data_source_title_cache', 'push_out_host', 'update_poller_cache',
		'generate_data_source_path', 'update_data_source_data_query_cache', 'parse_validate_graph_template_id',
		'object_cache_get_totals', 'object_cache_update_totals'] as $name) {
		eval('function ' . $name . '(...$args) { $GLOBALS["verdict"]["calls"][] = "' . $name . '"; return true; }');
	}

	$function = $scenario['function'] ?? 'form_save';

	cacti_fixture_source_function($root . '/' . $argv[1] . '.php', $function, '');

	ob_start();

	$function();
}
