<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs one save, add, move or remove handler of a template, graph, data source, rule,
 * color template, data query, CDEF, VDEF, profile or SNMP option page against an SQLite copy of the tables it writes,
 * and prints what the handler changed as JSON.
 *
 * argv: page, handler, JSON request variables.
 *
 * In the tables that templates share with live objects, rows 1 and 2 belong to
 * templates 1 and 2, and rows 11 and 12 belong to graph and data source 11 and 12,
 * which use template 1. In the parent tables rows 1 and 2 belong to parents 1 and
 * 2, match rule item 3 is a tree rule item of rule 1, and color template item 3
 * is a second item of color template 1.
 */

namespace Assert {
	class NotBlank {
	}

	class Regex {
		public function __construct(mixed $pattern) {
		}
	}

	class Type extends Regex {
	}

	class Callback extends Regex {
	}

	class Choice extends Regex {
	}

	class GreaterThan extends Regex {
	}

	class GreaterThanOrEqual extends Regex {
	}

	class Range {
		public function __construct(int $min, int $max) {
		}
	}
}

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
		exit;
	}

	require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
	require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

	$root     = dirname(__DIR__, 3);
	$request  = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
	$messages = $saved = $created = $moved = $_SESSION = [];
	$redirect = null;
	$_POST    = $request;

	// Exercise the save handlers as a validated POST. The request guard
	// itself is loaded from Cacti, including on branches that share it.
	$_SERVER['REQUEST_METHOD'] = 'POST';

	function csrf_check(bool $fatal = true) : bool {
		return $_POST === $GLOBALS['request'];
	}

	cacti_fixture_source_function($root . '/include/csrf.php', 'csrf_require_post', '');

	require $root . '/include/global_constants.php';

	$shared  = [
		'graph_templates_graph' => ['local_graph_id', 'graph_template_id'],
		'graph_templates_item'  => ['local_graph_id', 'graph_template_id'],
		'data_template_data'    => ['local_data_id', 'data_template_id'],
		'data_template_rrd'     => ['local_data_id', 'data_template_id']
	];
	$parents = [
		'color_template_items'        => 'color_template_id',
		'snmp_query_graph'            => 'snmp_query_id',
		'automation_graph_rule_items' => 'rule_id',
		'automation_match_rule_items' => 'rule_id',
		'automation_tree_rule_items'  => 'rule_id',
		'graph_template_input'        => 'graph_template_id',
		'cdef_items'                  => 'cdef_id',
		'vdef_items'                  => 'vdef_id',
		'data_source_profiles_rra'    => 'data_source_profile_id',
		'automation_snmp_items'       => 'snmp_id',
		'snmp_query_graph_sv'         => 'snmp_query_graph_id',
		'snmp_query_graph_rrd_sv'     => 'snmp_query_graph_id',
		'data_input_fields'           => 'data_input_id'
	];
	$tables  = implode('|', array_keys($shared + $parents));
	$pdo     = new PDO('sqlite::memory:');

	foreach ($shared as $table => [$live, $template]) {
		$pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, $live INTEGER, $template INTEGER, graph_type_id INTEGER DEFAULT 1, task_item_id INTEGER DEFAULT 0,
			local_graph_template_item_id INTEGER DEFAULT 0, local_data_template_rrd_id INTEGER DEFAULT 0, data_source_name TEXT, title TEXT)");
		$pdo->exec("INSERT INTO $table (id, $live, $template) VALUES (1, 0, 1), (2, 0, 2), (11, 11, 1), (12, 12, 1)");
	}

	// graph and data source 11 use no template, 12 uses template 1
	foreach (['graph_local' => 'graph_template_id', 'data_local' => 'data_template_id'] as $table => $template) {
		$pdo->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, $template INTEGER, snmp_query_id INTEGER DEFAULT 0)");
		$pdo->exec("INSERT INTO $table (id, $template) VALUES (11, 0), (12, 1)");
	}

	$pdo->exec('CREATE TABLE data_template (id INTEGER PRIMARY KEY)');
	$pdo->exec('INSERT INTO data_template VALUES (1), (2)');

	foreach ($parents as $table => $parent) {
		$key = $table === 'color_template_items' ? 'color_template_item_id' : 'id';

		$pdo->exec("CREATE TABLE $table ($key INTEGER PRIMARY KEY, $parent INTEGER, sequence INTEGER, input_output TEXT DEFAULT 'out', data_name TEXT, rule_type INTEGER DEFAULT " . AUTOMATION_RULE_TYPE_GRAPH_MATCH . ')');
		$pdo->exec("INSERT INTO $table ($key, $parent, sequence) VALUES (1, 1, 1), (2, 2, 2)");
	}

	$pdo->exec('INSERT INTO automation_match_rule_items (id, rule_id, rule_type) VALUES (3, 1, ' . AUTOMATION_RULE_TYPE_TREE_MATCH . ')');
	$pdo->exec('INSERT INTO color_template_items (color_template_item_id, color_template_id, sequence) VALUES (3, 1, 3)');

	$rows = probe_rows();

	register_shutdown_function(static function () use ($rows) : void {
		$gone = [];

		foreach (probe_rows() as $table => $left) {
			foreach (array_diff($rows[$table], $left) as $id) {
				$gone[] = $table . ':' . $id;
			}
		}

		print json_encode(['messages' => $GLOBALS['messages'], 'saved' => $GLOBALS['saved'], 'created' => $GLOBALS['created'], 'moved' => $GLOBALS['moved'], 'gone' => $gone, 'redirect' => $GLOBALS['redirect']], JSON_THROW_ON_ERROR);
	});

	class CactiValidator {
		public static function validateInput(mixed $value, string $name, array $constraints, int $message = 3) : mixed {
			return $value;
		}

		// the checks of single fields get the value first and do not decide which row is changed
		public static function __callStatic(string $name, array $args) : mixed {
			return $args[0];
		}
	}

	// ---------- request and messages ----------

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

	function raise_message(int|string $id, string $message = '', int $level = 0) : void {
		$GLOBALS['messages'][] = $id;
	}

	function form_input_validate(mixed $value, string $name, mixed ...$args) : mixed {
		return $value;
	}

	// the request says whether the form has an input error
	function is_error_message() : bool {
		return isrv('probe_input_error');
	}

	function cacti_redirect(string $path, array $params = []) : never {
		$GLOBALS['redirect'] = $path . '?' . http_build_query($params);

		exit;
	}

	function __(string $text, mixed ...$args) : string {
		return $text;
	}

	function cacti_sizeof(mixed $value) : int {
		return is_array($value) ? count($value) : 0;
	}

	// ---------- database ----------

	function probe_query(string $sql, array $params) : PDOStatement {
		$statement = $GLOBALS['pdo']->prepare($sql);
		$statement->execute($params);

		return $statement;
	}

	function probe_rows() : array {
		$rows = [];

		foreach (array_keys($GLOBALS['shared'] + $GLOBALS['parents']) as $table) {
			$key          = $table === 'color_template_items' ? 'color_template_item_id' : 'id';
			$rows[$table] = $GLOBALS['pdo']->query("SELECT $key FROM $table")->fetchAll(PDO::FETCH_COLUMN);
		}

		return $rows;
	}

	function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
		// the lookups of other tables do not decide which row is changed
		return preg_match('/FROM (' . $GLOBALS['tables'] . '|graph_local|data_local)\b/', $sql) ? probe_query($sql, $params)->fetchColumn() : 0;
	}

	function db_fetch_row_prepared(string $sql, array $params = []) : array {
		return probe_query($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: [];
	}

	function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
		return preg_match('/^SELECT id\s+FROM data_template_rrd\b/', $sql) ? probe_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC) : [];
	}

	function db_execute_prepared(string $sql, array $params = []) : bool {
		if (preg_match('/^DELETE\s+FROM (' . $GLOBALS['tables'] . ')\b/', $sql)) {
			probe_query($sql, $params);
		} elseif (preg_match('/^UPDATE (color_template_items|cdef_items|vdef_items|automation_snmp_items)\b/', $sql)) {
			if (probe_query($sql, $params)->rowCount() > 0) {
				$GLOBALS['moved'][] = (int) (preg_match('/AND color_template_item_id = \?$/', $sql) ? $params[2] : $params[1]);
			}
		} elseif (preg_match('/^INSERT INTO data_template_rrd\b/', $sql)) {
			$GLOBALS['created'][] = 'data_template_rrd:' . $params[0] . ':0';
		}

		return true;
	}

	function sql_save(array $save, string $table, string $key = 'id') : int {
		if ($save[$key] > 0 && preg_match('/^(' . $GLOBALS['tables'] . ')$/', $table)) {
			$GLOBALS['saved'][] = $table . ':' . $save[$key];
		} elseif (isset($GLOBALS['shared'][$table])) {
			[$live, $template] = $GLOBALS['shared'][$table];

			$GLOBALS['created'][] = $table . ':' . ($save[$live] ?? 0) . ':' . $save[$template];
		}

		return $save[$key] > 0 ? (int) $save[$key] : 99;
	}

	// ---------- helpers the handlers call ----------

	function array_rekey(array $rows, string ...$args) : array {
		return [];
	}

	function get_graph_group(int|string $id) : array {
		return [$id => true];
	}

	function get_graph_parent(int|string $id, string $direction) : int {
		return 5;
	}

	function move_graph_group(int|string $id, array $group, int $target, string $direction) : void {
		$GLOBALS['moved'][] = $id;
	}

	function move_item_down(string $table, int|string $id, string|array $group) : void {
		$GLOBALS['moved'][] = (int) $id;
	}

	function move_item_up(string $table, int|string $id, string|array $group) : void {
		$GLOBALS['moved'][] = (int) $id;
	}

	// typed like the real function, which refuses an empty id
	function get_hash_graph_template(int $graph_template_id, string $sub_type = 'graph_template') : string {
		return 'hash';
	}

	function data_input_save_message(int $id, string $type) : void {
		raise_message(1);
	}

	foreach (['api_data_query_errors', 'cacti_automation_is_sensitive_host_field'] as $function) {
		eval('function ' . $function . '(...$args) { return false; }');
	}

	foreach (['cacti_automation_graph_rule_field_is_valid', 'cacti_automation_rule_field_is_valid', 'cacti_log', 'change_data_template', 'db_begin_transaction',
		'db_column_exists', 'db_commit_transaction', 'db_fetch_insert_id', 'get_hash_cdef', 'get_hash_vdef', 'db_rollback_transaction', 'generate_data_source_path', 'get_hash_automation', 'get_hash_data_query',
		'get_hash_data_template', 'get_next_sequence', 'get_sequence', 'object_cache_get_totals', 'object_cache_update_totals',
		'parse_validate_graph_template_id', 'push_out_data_source', 'push_out_data_source_custom_data', 'push_out_data_source_item', 'push_out_graph', 'push_out_graph_item', 'push_out_host',
		'resequence_graphs_simple', 'set_config_option', 'update_data_source_data_query_cache', 'update_data_source_title_cache', 'update_graph_title_cache',
		'update_poller_cache', 'data_source_path_is_clean', 'push_out_graph_input', 'change_graph_template', 'get_hash_data_input', 'update_replication_crc', 'input_validate_input_number'] as $function) {
		eval('function ' . $function . '(...$args) { return 1; }');
	}

	$graph_item_types = [1 => 'COMMENT'];

	// the tests also have to run, and fail, on a tree without these helpers
	foreach (['template_row_belongs_to' => 'lib/template.php', 'build_where_from_array' => 'lib/functions.php', 'item_belongs_to_parent' => 'lib/functions.php',
		'_item_order_names_are_safe'       => 'lib/functions.php', 'db_is_safe_identifier' => 'lib/database.php',
		'automation_rule_item_belongs_to'  => 'lib/api_automation.php', 'data_query_suggested_value_belongs_to' => 'data_queries.php'] as $function => $file) {
		if (str_contains((string) file_get_contents($root . '/' . $file), 'function ' . $function . '(')) {
			cacti_fixture_source_function($root . '/' . $file, $function, '');
		}
	}

	cacti_fixture_source_function($root . '/lib/html_form.php', 'form_secret_value', '');
	cacti_fixture_source_function($root . '/lib/html_form.php', 'form_snmp_secret_value', '');
	cacti_fixture_source_function($root . '/lib/html_form.php', 'form_snmp_secret_forget', '');
	cacti_fixture_source_function($root . '/lib/graph_template_input.php', 'graph_template_input_column_is_allowed', '');

	cacti_fixture_source_function($root . '/lib/graph_template_input.php', 'graph_template_input_relationships_are_valid', '');
	cacti_fixture_source_function($root . '/' . $argv[1], $argv[2], '');

	$argv[2]();
}
