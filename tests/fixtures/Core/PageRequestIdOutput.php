<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Page functions that print request ids into HTML and JavaScript are loaded
 * unchanged into per-function fixture namespaces. Every other function the
 * page calls is replaced by a namespaced stub, so no database or session is
 * needed and no production function is shadowed. The request accessors return
 * the fixture request unvalidated, which shows that each sink casts the id.
 */

final class PageRequestIdFixture {
	public static array $request = [];

	public static array $rows = [];

	public static array $config = [];

	public static function call(string $name, array $args) : mixed {
		switch ($name) {
			case 'grv':
			case 'gnrv':
			case 'get_request_var':
			case 'get_nfilter_request_var':
			case 'gfrv':
			case 'get_filter_request_var':
				return self::$request[$args[0]] ?? ($args[1] ?? '');
			case 'isrv':
			case 'isset_request_var':
				return isset(self::$request[$args[0]]);
			case 'ierv':
			case 'isempty_request_var':
				return empty(self::$request[$args[0]]);
			case 'htmle':
			case 'html_escape':
			case 'html_escape_url':
				return htmlspecialchars((string) $args[0], ENT_QUOTES, 'UTF-8');
			case '__':
			case '__esc':
				return (string) $args[0];
			case 'read_config_option':
			case 'read_user_setting':
				return self::$config[$args[0]] ?? '';
			case 'db_fetch_row_prepared':
			case 'db_fetch_row':
				return self::$rows[$name][self::match($name, (string) $args[0])] ?? [];
			case 'db_fetch_assoc_prepared':
			case 'db_fetch_assoc':
				return self::$rows[$name][self::match($name, (string) $args[0])] ?? [];
			case 'db_fetch_cell_prepared':
			case 'db_fetch_cell':
				return self::$rows[$name][self::match($name, (string) $args[0])] ?? 0;
			case 'cacti_sizeof':
			case 'cacti_count':
				return is_countable($args[0]) ? count($args[0]) : 0;
			case 'is_realm_allowed':
				return true;
			case 'get_policies':
				return [];
		}

		return null;
	}

	private static function match(string $name, string $sql) : string {
		foreach (array_keys(self::$rows[$name] ?? []) as $needle) {
			if ($needle !== '' && stripos($sql, $needle) !== false) {
				return $needle;
			}
		}

		return '';
	}

	/** Load production functions into $namespace; every other function the file calls is stubbed. */
	public static function load(string $file, string $namespace, array $functions) : void {
		$path   = dirname(__DIR__, 3) . '/' . $file;
		$source = file_get_contents($path);

		preg_match_all('/(?<![\w$>:\\\\])(?<!function )(?<!new )([a-zA-Z_]\w*)\s*\(/', $source, $matches);

		$keywords = ['if', 'elseif', 'foreach', 'for', 'while', 'switch', 'array', 'isset', 'empty', 'list', 'print', 'echo', 'return', 'include', 'require', 'include_once', 'require_once', 'exit', 'die', 'unset', 'match', 'fn', 'function', 'and', 'or', 'catch'];

		$stubs = '<?php namespace ' . $namespace . ';';

		foreach (array_unique(array_map('strtolower', $matches[1])) as $called) {
			if (in_array(strtolower($called), $keywords, true) || in_array($called, $functions, true) || function_exists($namespace . '\\' . $called)) {
				continue;
			}

			if (function_exists($called) && (new ReflectionFunction($called))->isInternal() && !in_array($called, ['header', 'setcookie'], true)) {
				continue;
			}

			// $called is an identifier matched in checked-in source, never request data
			$stubs .= ' function ' . $called . '(...$args) { return \PageRequestIdFixture::call(' . var_export($called, true) . ', $args); }';
		}

		$temporary = tempnam(sys_get_temp_dir(), 'cacti-page-stubs-');
		file_put_contents($temporary, $stubs);

		try {
			require $temporary;
		} finally {
			unlink($temporary);
		}

		foreach ($functions as $function) {
			if (!function_exists($namespace . '\\' . $function)) {
				cacti_fixture_source_function($path, $function, $namespace);
			}
		}
	}

	public static function render(callable $function, array $request, array $rows = [], array $config = [], array $args = [], array $globals = []) : string {
		foreach ($globals as $name => $value) {
			$GLOBALS[$name] = $value;
		}

		self::$request = $request;
		self::$rows    = $rows;
		self::$config  = $config;

		ob_start();

		try {
			@$function(...$args);
		} finally {
			$output = ob_get_clean();
		}

		return $output;
	}
}

const PAGE_ID_PROBE = '1<x>';

$removeConfirm = [
	'automation snmp item'      => ['automation_snmp.php', 'automation_snmp_item_remove_confirm', ['id', 'item_id'], ['item_id: 1,', 'id: 1', 'action=edit&id=1']],
	'automation tree template'  => ['automation_templates.php', 'automation_remove_ttr_confirm', ['id', 'template_id', 'rule_id'], ['id: 1,', 'template_id: 1,', 'rule_id: 1']],
	'automation graph template' => ['automation_templates.php', 'automation_remove_agr_confirm', ['template_id', 'rule_id'], ['template_id: 1,', 'rule_id: 1']],
	'automation tree rule'      => ['automation_templates.php', 'automation_remove_atr_confirm', ['template_id', 'rule_id'], ['template_id: 1,', 'rule_id: 1']],
	'cdef item'                 => ['cdef.php', 'cdef_item_remove_confirm', ['id', 'cdef_id'], ['cdef_id: 1,', 'id: 1', 'action=edit&id=1']],
	'data input field'          => ['data_input.php', 'field_remove_confirm', ['id', 'data_input_id'], ['data_input_id: 1,', 'id: 1', 'action=edit&id=1']],
	'data query graph'          => ['data_queries.php', 'data_query_item_remove_confirm', ['id', 'snmp_query_id'], ["value='1'", 'snmp_query_id: 1,', 'id: 1', 'action=edit&id=1']],
	'data source profile item'  => ['data_source_profiles.php', 'profile_item_remove_confirm', ['id', 'profile_id'], ["id='rra_id' value='1'", 'id: 1']],
	'device template graph'     => ['host_templates.php', 'template_item_remove_gt_confirm', ['id', 'host_template_id'], ['host_template_id: 1,', 'id: 1']],
	'device template query'     => ['host_templates.php', 'template_item_remove_dq_confirm', ['id', 'host_template_id'], ['host_template_id: 1,', 'id: 1']],
	'vdef item'                 => ['vdef.php', 'vdef_item_remove_confirm', ['id', 'vdef_id'], ['vdef_id: 1,', 'id: 1', 'action=edit&id=1']],
];

$editPages = [
	'automation snmp'          => ['automation_snmp.php', ['automation_snmp_edit'], [], ['action=ajax_dnd&id=1&']],
	'cdef'                     => ['cdef.php', ['cdef_edit'], [], ['action=ajax_dnd&id=1&']],
	'vdef'                     => ['vdef.php', ['vdef_edit'], [], ['action=ajax_dnd&id=1&']],
	'color template'           => ['color_templates.php', ['color_item', 'draw_color_template_items_list'], [], ['color_template_item_id=1&amp;color_template_id=1', 'action=ajax_dnd&id=1&']],
	'graph template inputs'    => ['graph_templates.php', ['item'], [], ['graph_template_id=1&amp;', 'graph_template_id=1&amp;nostate=true', 'action=ajax_dnd&id=1&']],
	'device template'          => ['host_templates.php', ['template_edit'], [], ["item_remove_gt_confirm&amp;id=5&amp;host_template_id=1'", "item_remove_dq_confirm&amp;id=5&amp;host_template_id=1'"]],
	'data source profile edit' => ['data_source_profiles.php', ['item_edit'], [], ['var profile_id=1;']],
	'data source profile'      => ['data_source_profiles.php', ['profile_edit'], [], ['var profile_id=1;']],
	'data template'            => ['data_templates.php', ['template_edit'], [], ['template_edit&amp;id=1&amp;view_rrd=5', 'data_template_id=1']],
	'snmp notification logs'   => ['managers.php', ['manager_logs'], [1, 'h'], ["name='id' value='1'"]],
	'tree'                     => ['tree.php', ['tree_edit'], [], ["'key': 'tree_1'"]],
	'user graph perms'         => ['user_admin.php', ['graph_perms_edit'], ['permsg', 'h'], ["name='tab' value='permsg'", "name='id' value='1'"]],
	'user device perms'        => ['user_admin.php', ['graph_perms_edit'], ['permsd', 'h'], ["name='tab' value='permsd'", "name='id' value='1'"]],
	'user template perms'      => ['user_admin.php', ['graph_perms_edit'], ['permste', 'h'], ["name='tab' value='permste'", "name='id' value='1'"]],
	'user tree perms'          => ['user_admin.php', ['graph_perms_edit'], ['permstr', 'h'], ["name='tab' value='permstr'", "name='id' value='1'"]],
	'group graph perms'        => ['user_group_admin.php', ['user_group_graph_perms_edit'], ['permsg', 'h'], ["name='tab' value='permsg'", "name='id' value='1'"]],
	'group device perms'       => ['user_group_admin.php', ['user_group_graph_perms_edit'], ['permsd', 'h'], ["name='tab' value='permsd'", "name='id' value='1'"]],
	'group template perms'     => ['user_group_admin.php', ['user_group_graph_perms_edit'], ['permste', 'h'], ["name='tab' value='permste'", "name='id' value='1'"]],
	'group tree perms'         => ['user_group_admin.php', ['user_group_graph_perms_edit'], ['permstr', 'h'], ["name='tab' value='permstr'", "name='id' value='1'"]],
];

$row  = ['id' => 5, 'name' => 'n', 'data_source_name' => 'd', 'data_template_id' => 2, 'local_data_id' => 0, 'data_sources' => 0, 'hash' => 'h', 'sequence' => 1, 'color_template_item_id' => 1, 'hex' => 'FF0000', 'user_id' => 1, 'snmp_version' => 2, 'snmp_community' => 'c', 'snmp_username' => 'u'];
$rows = [
	'db_fetch_row_prepared'   => ['' => $row],
	'db_fetch_row'            => ['' => $row],
	'db_fetch_assoc_prepared' => ['' => [$row]],
	'db_fetch_assoc'          => ['' => [$row]],
	'db_fetch_cell_prepared'  => ['' => 1],
	'db_fetch_cell'           => ['' => 1],
];
$globals = ['cdef_functions' => [], 'vdef_functions' => [], 'fields_profile_edit' => [], 'fields_manager_edit' => []];
$cases   = [];

foreach ($removeConfirm as $label => [$file, $function, $vars, $expected]) {
	$cases[$label] = [$file, [$function], [], array_fill_keys($vars, PAGE_ID_PROBE), $expected];
}

foreach ($editPages as $label => [$file, $functions, $args, $expected]) {
	$cases[$label] = [$file, $functions, $args, ['id' => PAGE_ID_PROBE, 'color_template_id' => PAGE_ID_PROBE, 'profile_id' => PAGE_ID_PROBE, 'view_rrd' => 5, 'rows' => 10, 'page' => 1, 'filter' => ''], $expected];
}

$passed   = 0;
$failures = [];

foreach ($cases as $label => [$file, $functions, $args, $request, $expected]) {
	$namespace = 'PageRequestIdFixture\\' . str_replace(['.php', '_'], '', ucwords($file, '_')) . '\\' . $functions[0];

	PageRequestIdFixture::load($file, $namespace, $functions);

	$output = PageRequestIdFixture::render($namespace . '\\' . $functions[0], $request, $rows, ['drag_and_drop' => 'on', 'graph_auth_method' => 1], $args, $globals);
	$missed = array_values(array_filter($expected, static fn ($needle) => !str_contains($output, $needle)));

	if (str_contains($output, '<x>') || cacti_sizeof($missed)) {
		$failures[$label] = $missed;
	} else {
		$passed++;
	}
}

print json_encode(['passed' => $passed, 'failures' => $failures], JSON_THROW_ON_ERROR) . "\n";
