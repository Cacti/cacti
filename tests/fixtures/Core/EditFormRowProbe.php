<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Opens one edit form and prints the ids that it opens and the hidden fields
 * that it drew as JSON.
 *
 * argv: page, function that draws the form, name of its filter function or '',
 * JSON request variables, JSON session variables.
 *
 * The page filter restores every stored variable that the request does not name,
 * as the real one does.
 */

namespace {
	if (PHP_SAPI !== 'cli') {
		http_response_code(404);
		exit;
	}

	require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
	require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

	$root     = dirname(__DIR__, 3);
	$request  = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);
	$_SESSION = json_decode($argv[5], true, 512, JSON_THROW_ON_ERROR);
	$hidden   = [];
	$filtered = null;

	require $root . '/include/global_constants.php';

	class FormOpened extends RuntimeException {
	}

	class CactiTableFilter {
		private array $filters = [];

		public function __construct(string $label, string $url, string $form, private string $session, mixed ...$args) {
		}

		public function set_filter_array(array $filters) : void {
			$this->filters = $filters;
		}

		// what the form opens is decided as soon as the filter has set the request
		public function render() : void {
			foreach (array_merge(...$this->filters['rows']) as $name => $field) {
				if (isset($field['filter']) && !isrv($name)) {
					srv($name, $_SESSION[$this->session . '_' . $name] ?? $field['default'] ?? '');
				}
			}

			$GLOBALS['filtered'] = ['id' => (int) grv('id'), 'host_template_id' => (int) grv('host_template_id')];

			throw new FormOpened();
		}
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

	function __(string $text, mixed ...$args) : string {
		return $text;
	}

	function __esc(string $text, mixed ...$args) : string {
		return $text;
	}

	function cacti_sizeof(mixed $value) : int {
		return is_array($value) ? count($value) : 0;
	}

	// row 1 exists, nothing else does
	function db_fetch_row_prepared(string $sql, array $params = []) : array {
		$row = [
			'id'                => 1,
			'host_id'           => 1,
			'description'       => 'probe',
			'local_graph_id'    => 1,
			'graph_template_id' => 0,
			'graph_type_id'     => 1,
			'task_item_id'      => 0,
			'legend'            => '',
			'title_cache'       => 'probe',
		];

		return str_contains($sql, 'SELECT *') && (int) $params[0] === 1 ? $row : [];
	}

	function form_hidden_box(string $name, mixed $value, mixed $default) : void {
		$GLOBALS['hidden'][$name] = $value;
	}

	foreach (['db_fetch_assoc', 'db_fetch_assoc_prepared', 'array_rekey'] as $function) {
		eval('function ' . $function . '(...$args) { return []; }');
	}

	foreach (['api_plugin_hook', 'db_fetch_cell', 'db_fetch_cell_prepared', 'draw_edit_form', 'form_save_button', 'form_start', 'get_common_graph_templates', 'get_current_graph_template', 'get_graph_title', 'get_rrdtool_version', 'html_end_box', 'html_start_box',
		'is_device_debug_enabled', 'is_multi_device_graph', 'is_realm_allowed', 'kill_session_var', 'load_current_session_value', 'raise_message', 'read_config_option', 'validate_store_request_vars'] as $function) {
		eval('function ' . $function . '(...$args) { return \'\'; }');
	}

	$struct_graph_item = [];

	foreach (array_filter([$argv[3], $argv[3] === 'create_item_filter' ? 'draw_item_filter' : '', $argv[2]]) as $function) {
		cacti_fixture_source_function($root . '/' . $argv[1], $function, '');
	}

	ob_start();

	try {
		$argv[2]();
	} catch (FormOpened) {
		// the rest of the form is drawn from the request
	}

	ob_end_clean();

	print json_encode(['filtered' => $filtered, 'hidden' => $hidden], JSON_THROW_ON_ERROR);
}
