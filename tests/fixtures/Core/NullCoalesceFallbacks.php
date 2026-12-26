<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\NullCoalesceFallbacks;

use ErrorException;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

/*
 * Runs the page and library functions whose `isset() ? :` and `=== null ? :`
 * fallbacks became `??`, against recording stubs. Each case drives both the
 * present-value and the missing-value side of a fallback and checks the value
 * that reaches the form, redirect or save call. Functions are loaded unchanged
 * with their original line numbers. A handler that ends in `exit` runs as its
 * own mode, and its checks run from a shutdown function.
 */

$root = dirname(__DIR__, 3);
require_once $root . '/include/global_constants.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line) : bool {
	if (!(error_reporting() & $severity)) {
		return false;
	}

	throw new ErrorException($message, 0, $severity, $file, $line);
});

$library = sys_get_temp_dir() . '/cacti-null-coalesce-' . getmypid();
mkdir($library);
register_shutdown_function(static function () use ($library) : void {
	array_map('unlink', glob($library . '/*.php'));
	@rmdir($library);
});
define('CACTI_PATH_LIBRARY', $library);
define('CACTI_PATH_INCLUDE', $library);
define('CACTI_PATH_BASE', $library);
define('CACTI_PATH_URL', '/cacti/');

$GLOBALS['passed'] = 0;
date_default_timezone_set('UTC');
$GLOBALS['calls']  = [];
$GLOBALS['stub']   = [];

// Calls that keep their real meaning for every case unless a case overrides them.
const DEFAULTS = [
	'__'                    => 'translate',
	'__esc'                 => 'translate',
	'html_escape'           => 'first',
	'cacti_sizeof'          => 'count',
	'cacti_count'           => 'count',
	'form_input_validate'   => 'first',
	'is_error_message'      => false,
	'grv'                   => 'request',
	'gnrv'                  => 'request',
	'gfrv'                  => 'request',
	'isrv'                  => 'isset',
	'ierv'                  => 'empty',
	'db_fetch_row'          => [],
	'db_fetch_assoc'        => [],
	'db_fetch_cell'         => '',
	'array_rekey'           => [],
	'read_config_option'    => '',
	'read_user_setting'     => '',
	'sql_save'              => 0,
	'srv'                   => 'set',
	'htmle'                 => 'first',
	'inject_form_variables' => 'first',
];

function stub_call(string $name, array $args) : mixed {
	$GLOBALS['calls'][] = [$name, $args];
	$base               = preg_replace('/_prepared$/', '', $name);
	$answer             = array_key_exists($name, $GLOBALS['stub']) ? $GLOBALS['stub'][$name] : (DEFAULTS[$base] ?? null);

	if ($answer instanceof \Closure) {
		return $answer(...$args);
	}

	return match ($answer) {
		'translate' => is_string($args[0] ?? null) && count($args) > 1 ? vsprintf($args[0], array_slice($args, 1)) : ($args[0] ?? ''),
		'first'     => $args[0] ?? null,
		'count'     => is_countable($args[0] ?? null) ? count($args[0]) : 0,
		'request'   => $_REQUEST[$args[0]] ?? ($args[1] ?? null),
		'isset'     => isset($_REQUEST[$args[0]]),
		'empty'     => empty($_REQUEST[$args[0]]),
		'set'       => $_REQUEST[$args[0]] = $args[1],
		default     => $answer,
	};
}

// Answer each statement by the first fragment of its SQL that matches.
function rows(array $answers, mixed $default = []) : \Closure {
	return static function (string $sql) use ($answers, $default) : mixed {
		$sql = preg_replace('/\s+/', ' ', $sql);

		foreach ($answers as $fragment => $answer) {
			if (str_contains($sql, $fragment)) {
				return $answer;
			}
		}

		return $default;
	};
}

// Calls a case made to one stub, as argument lists.
function calls(string $name) : array {
	return array_values(array_map(static fn (array $call) : array => $call[1], array_filter($GLOBALS['calls'], static fn (array $call) : bool => $call[0] === $name)));
}

/** Define a recording stub in a file namespace for each Cacti function a slice calls. */
function stub_functions(string $source, string $namespace) : void {
	$tokens = \PhpToken::tokenize('<?php ' . $source);
	$names  = [];

	foreach ($tokens as $index => $token) {
		if ($token->id !== T_STRING) {
			continue;
		}
		$next = $index + 1;

		while (isset($tokens[$next]) && $tokens[$next]->isIgnorable()) {
			$next++;
		}
		$previous = $index - 1;

		while ($previous >= 0 && $tokens[$previous]->isIgnorable()) {
			$previous--;
		}

		if (($tokens[$next]->text ?? '') !== '(' || ($previous >= 0 && in_array($tokens[$previous]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true))) {
			continue;
		}
		$names[$token->text] = true;
	}
	$code = '';

	foreach (array_keys($names) as $name) {
		if (function_exists($namespace . '\\' . $name) || (function_exists($name) && $name !== 'header')) {
			continue;
		}
		$code .= 'function ' . $name . '(mixed ...$args) : mixed { return \\' . __NAMESPACE__ . '\\stub_call(' . var_export($name, true) . ', $args); }' . "\n";
	}

	if ($code === '') {
		return;
	}
	$temporary = tempnam(sys_get_temp_dir(), 'cacti-null-coalesce-stubs-');
	file_put_contents($temporary, '<?php namespace ' . $namespace . ";\n" . $code);

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

/**
 * Load one production function with stubs for everything it calls. Each file
 * gets its own namespace, since pages reuse names such as form_save().
 */
function load(string $file, string $function) : void {
	$path      = $GLOBALS['root'] . '/' . $file;
	$namespace = __NAMESPACE__ . '\\' . preg_replace('/\W/', '_', $file);
	$source    = \Cacti\Tests\Helpers\PhpSource::functionDefinition(file_get_contents($path), $function)['code'];

	// Library includes resolve to empty files; the stubs stand in for their functions.
	preg_match_all('~CACTI_PATH_LIBRARY\s*\.\s*\'(/[A-Za-z_0-9]+\.php)\'~', $source, $includes);

	foreach ($includes[1] as $include) {
		touch(CACTI_PATH_LIBRARY . $include);
	}

	foreach (['CactiTableFilter' => 'CactiTableFilter', 'CactiValidator' => 'CactiValidator', 'CactiDataQuery' => 'CactiDataQuery', 'Assert\Regex' => 'AssertConstraint', 'Assert\NotBlank' => 'AssertConstraint', 'Assert\Type' => 'AssertConstraint'] as $class => $fake) {
		if (!class_exists($namespace . '\\' . $class)) {
			class_alias(__NAMESPACE__ . '\\' . $fake, $namespace . '\\' . $class);
		}
	}
	stub_functions($source, $namespace);
	\cacti_fixture_source_function($path, $function, $namespace);
	$GLOBALS['loaded'][$function] = $namespace . '\\' . $function;
}

// Run the last loaded function of a name with fresh request variables, stub answers and output capture.
function run(string $function, array $request = [], array $stub = [], mixed ...$args) : mixed {
	$_REQUEST         = $request;
	$_POST            = $request;
	$GLOBALS['stub']  = $stub;
	$GLOBALS['calls'] = [];
	ob_start();

	try {
		return $GLOBALS['loaded'][$function](...$args);
	} finally {
		$GLOBALS['output'] = ob_get_clean();
	}
}

/**
 * Load one top-level region of a production file, group 1 of $pattern, with
 * stubs for the functions it calls. Returns the file to require.
 */
function region(string $file, string $pattern) : string {
	$path = $GLOBALS['root'] . '/' . $file;

	if (preg_match($pattern, file_get_contents($path), $matches) !== 1) {
		throw new RuntimeException('Cannot locate the region in ' . $file);
	}
	$namespace = __NAMESPACE__ . '\\' . preg_replace('/\W/', '_', $file);
	stub_functions($matches[1], $namespace);

	return \cacti_fixture_source_region($path, $pattern, $namespace);
}

// Run a region with its local variables, stub answers and output capture; returns its variables.
function run_region(string $region, array $locals, array $stub = []) : array {
	$GLOBALS['stub']  = $stub;
	$GLOBALS['calls'] = [];
	ob_start();

	try {
		return (static function (string $__region, array $__locals) : array {
			extract($__locals);

			require $__region;

			return get_defined_vars();
		})($region, $locals);
	} finally {
		$GLOBALS['output'] = ob_get_clean();
	}
}

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}
	$GLOBALS['passed']++;
}

// The value passed for one hidden form field.
function hidden(string $field) : mixed {
	foreach (calls('form_hidden_box') as $args) {
		if ($args[0] === $field) {
			return $args[1];
		}
	}

	throw new RuntimeException('No hidden field ' . $field);
}

// The values handed to inject_form_variables() by the last edit form.
function injected() : array {
	$calls = calls('inject_form_variables');

	return array_slice(end($calls), 1);
}

// The value of one field in the last form drawn.
function drawn(string $field) : mixed {
	$calls = calls('draw_edit_form');

	return end($calls)[0]['fields'][$field]['value'];
}

// The table filter on data source and graph edit pages only renders chrome.
class CactiTableFilter {
	public function __construct(mixed ...$args) {
	}

	public function set_filter_array(array $filters) : void {
		$GLOBALS['filters'] = $filters;
	}

	public function render() : void {
	}
}

// Save handlers validate each field; the fake keeps the value it was handed.
class CactiValidator {
	public static function validateInput(mixed $value, string $field, mixed ...$args) : mixed {
		$GLOBALS['validated'][$field] = $value;

		return $value;
	}
}

// Finds one problem in every data query.
class CactiDataQuery {
	public static function validate(array $data_query) : object {
		return (object) ['messages' => ['Field <b>: ' . $data_query['name']]];
	}
}

class AssertConstraint {
	public function __construct(mixed ...$args) {
	}
}

function finish() : void {
	print json_encode(['passed' => $GLOBALS['passed']], JSON_THROW_ON_ERROR) . "\n";
}

// Run a handler that ends in exit; its checks run once it has exited.
function run_until_exit(string $function, array $request, array $stub, \Closure $checks) : void {
	until_exit(static fn () => run($function, $request, $stub), $checks, $function);
}

function until_exit(\Closure $action, \Closure $checks, string $label) : void {
	register_shutdown_function(static function () use ($checks) : void {
		if (!empty($GLOBALS['failed'])) {
			return;
		}
		$GLOBALS['output'] = ob_get_level() > 0 ? ob_get_clean() : '';
		$checks();
		finish();
	});

	try {
		$action();
	} catch (\Throwable $error) {
		$GLOBALS['failed'] = true;

		throw $error;
	}
	$GLOBALS['failed'] = true;

	throw new RuntimeException($label . ' returned instead of exiting');
}

// The Location of the last redirect.
function location() : string {
	$calls = calls('header');

	return end($calls)[0];
}

$_SESSION = [SESS_USER_ID => 1];

// Aggregate saves read the graph template items; item 101 has no color template or sequence yet.
$template_items = static fn (array $rows, string $key, mixed $columns) : array => $columns === ['sequence'] ? [100 => ['sequence' => 1, 'color_template' => 4], 101 => []] : [];

// A typed graph item, and the same request for the legend preset.
$aggregate_item              = ['save_component_item' => '1', 'graph_type_id' => '4', 'local_graph_id' => '12', 'graph_template_item_id' => '70', 'color_id' => '5', 'alpha' => 'AA', 'consolidation_function_id' => '1', 'text_format' => 'Inbound', 'hard_return' => 'on', 'sequence' => '2'];
$aggregate_saved             = static fn (int $index) : array => array_intersect_key(calls('sql_save')[$index][0], array_flip(['color_id', 'alpha', 'graph_type_id', 'consolidation_function_id', 'text_format', 'hard_return']));
$GLOBALS['graph_item_types'] = [4 => 'LINE1', 10 => 'LEGEND'];

$mode = $argv[1] ?? 'pages';

if ($mode === 'pages') {
	// Rule edit forms post back the rule ids, or 0 for a new rule.
	load('automation_graph_rules.php', 'automation_graph_rules_edit');
	$GLOBALS['fields_automation_graph_rules_edit1'] = [];
	$GLOBALS['fields_automation_graph_rules_edit2'] = [];
	$GLOBALS['fields_automation_graph_rules_edit3'] = [];
	run('automation_graph_rules_edit', ['id' => '4', 'tab' => 'rule'], ['db_fetch_row_prepared' => ['id' => 4, 'name' => 'Rule', 'item_id' => 9]]);
	check(hidden('id') === 4 && hidden('item_id') === 9, 'graph rule edit posts the rule ids');
	run('automation_graph_rules_edit', ['tab' => 'rule']);
	check(hidden('id') === '0' && hidden('item_id') === '0', 'new graph rule posts zero ids');

	load('automation_tree_rules.php', 'automation_tree_rules_edit');
	$GLOBALS['fields_automation_tree_rules_edit1'] = [];
	$GLOBALS['fields_automation_tree_rules_edit2'] = [];
	$GLOBALS['fields_automation_tree_rules_edit3'] = [];
	run('automation_tree_rules_edit', ['id' => '4', 'tab' => 'rule'], ['db_fetch_row_prepared' => ['id' => 4, 'name' => 'Rule', 'item_id' => 9, 'leaf_type' => 3]]);
	check(hidden('id') === 4 && hidden('item_id') === 9, 'tree rule edit posts the rule ids');
	run('automation_tree_rules_edit', ['tab' => 'rule']);
	check(hidden('id') === '0' && hidden('item_id') === '0', 'new tree rule posts zero ids');

	// SNMP option items offer the protocols allowed for the stored value.
	load('automation_snmp.php', 'automation_snmp_item_edit');
	$GLOBALS['fields_snmp_item_with_retry'] = [];
	$protocols                              = ['snmp_auth_protocol_options' => static fn (string $current) : array => ['auth' => $current], 'snmp_priv_protocol_options' => static fn (string $current) : array => ['priv' => $current], 'snmp_md5_des_enabled' => true];
	run('automation_snmp_item_edit', ['id' => '2', 'item_id' => '5'], $protocols + ['db_fetch_row_prepared' => ['id' => 5, 'name' => 'Opt', 'snmp_id' => 2, 'snmp_auth_protocol' => 'SHA', 'snmp_priv_protocol' => 'AES']]);
	check(calls('snmp_auth_protocol_options') === [['SHA']] && calls('snmp_priv_protocol_options') === [['AES']] && hidden('id') === 2, 'stored item keeps its protocols and option set');
	run('automation_snmp_item_edit', ['id' => '2', 'item_id' => '5'], $protocols + ['db_fetch_row_prepared' => rows(['FROM automation_snmp_items' => []], ['name' => 'Opt'])]);
	check(calls('snmp_auth_protocol_options') === [['']] && calls('snmp_priv_protocol_options') === [['']] && hidden('id') === '0', 'missing item falls back to no protocol and option set 0');

	// Item editors show the stored item value, or an empty value for a new item.
	$GLOBALS['cdef_functions'] = [];
	$GLOBALS['vdef_functions'] = [];
	load('cdef.php', 'item_edit');
	run('item_edit', ['id' => '3', 'cdef_id' => '1'], ['db_fetch_row_prepared' => ['id' => 3, 'type' => 2, 'value' => 'MAX']]);
	check(drawn('value') === 'MAX', 'CDEF item edit shows the stored value');
	run('item_edit', ['cdef_id' => '1']);
	check(drawn('value') === '', 'new CDEF item has an empty value');

	load('vdef.php', 'vdef_item_edit');
	run('vdef_item_edit', ['id' => '3', 'vdef_id' => '1'], ['db_fetch_row_prepared' => ['id' => 3, 'type' => 2, 'value' => 'MAXIMUM']]);
	check(drawn('value') === 'MAXIMUM', 'VDEF item edit shows the stored value');
	run('vdef_item_edit', ['vdef_id' => '1']);
	check(drawn('value') === '', 'new VDEF item has an empty value');

	// Edit pages fill the form from the stored row, or from nothing for a new row.
	foreach ([['color.php', 'color_edit', ['id' => 1, 'hex' => 'FF0000']], ['gprint_presets.php', 'gprint_presets_edit', ['id' => 1, 'name' => 'Normal']], ['managers.php', 'manager_edit', ['id' => 1, 'description' => 'NMS']], ['user_admin.php', 'user_edit', ['id' => 1, 'username' => 'admin']]] as [$file, $function, $row]) {
		load($file, $function);
		run($function, ['id' => '1', 'tab' => 'general'], ['db_fetch_row_prepared' => $row]);
		check(injected() === [$row], $function . ' fills the form from the stored row');
		run($function, ['tab' => 'general']);
		check(injected() === [[]], $function . ' fills a new form from nothing');
	}

	// External link pages show the stored link, or empty fields for a new link.
	load('links.php', 'edit_page');
	$GLOBALS['poller_intervals'] = [];
	$link                        = ['id' => 2, 'style' => 'CONSOLE', 'extendedstyle' => 'Docs', 'title' => 'Wiki', 'contentfile' => 'https://example.org', 'enabled' => 'on', 'refresh' => 300];
	run('edit_page', ['id' => '2'], ['db_fetch_row_prepared' => $link]);
	check([drawn('style'), drawn('consolesection'), drawn('consolenewsection'), drawn('title'), drawn('filename'), drawn('fileurl'), drawn('refresh')] === ['CONSOLE', 'Docs', 'Docs', 'Wiki', 'https://example.org', 'https://example.org', 300], 'link edit shows the stored link');
	run('edit_page');
	check([drawn('style'), drawn('consolesection'), drawn('consolenewsection'), drawn('title'), drawn('filename'), drawn('fileurl'), drawn('refresh')] === ['', '', '', '', '', '', ''], 'new link has empty fields');

	// Graph template options come from the template graph, or stay empty for a new template.
	load('graph_templates.php', 'template_edit');
	$GLOBALS['struct_graph'] = ['title' => ['method' => 'textbox'], 'spacer0' => ['method' => 'spacer']];
	run('template_edit', ['id' => '6'], ['db_fetch_row_prepared' => rows(['FROM graph_templates_graph' => ['id' => 40, 'title' => '|host_description|'], 'FROM graph_templates' => ['id' => 6, 'name' => 'Traffic', 'version' => '1.2']])]);
	check(injected() === [['id' => 6, 'name' => 'Traffic', 'version' => '1.2'], ['id' => 40, 'title' => '|host_description|']] && drawn('title') === '|host_description|' && calls('draw_edit_form')[1][0]['fields']['spacer0']['form_id'] === 40, 'template edit shows the template graph');
	run('template_edit');
	check(injected() === [[], []] && drawn('title') === '' && calls('draw_edit_form')[1][0]['fields']['title']['form_id'] === '0', 'new template has empty options');

	// Graph item inputs list the editable graph item fields, if there are any.
	load('graph_templates.php', 'input_edit');
	$GLOBALS['struct_graph_item'] = ['data_template_id' => ['method' => 'drop_sql', 'friendly_name' => 'Template'], 'color_id' => ['method' => 'drop_color', 'friendly_name' => 'Color']];
	run('input_edit', ['id' => '8', 'graph_template_id' => '6'], ['db_fetch_row_prepared' => ['id' => 8, 'name' => 'Input']]);
	check(injected() === [['id' => 8, 'name' => 'Input'], ['color_id' => 'Color'], ['id' => '8', 'graph_template_id' => '6']], 'input edit lists the editable item fields');
	$GLOBALS['struct_graph_item'] = ['sequence' => ['method' => 'view', 'friendly_name' => 'Sequence']];
	run('input_edit', ['graph_template_id' => '6']);
	check(injected() === [[], [], ['graph_template_id' => '6']], 'new input without editable fields');

	// Data query pages hand the query and its last graph mapping to the page script.
	load('data_queries.php', 'data_query_edit');
	run('data_query_edit', ['id' => '7'], ['db_fetch_row_prepared' => ['id' => 7, 'name' => 'Interfaces', 'xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml'], 'db_fetch_assoc_prepared' => [['id' => 11, 'name' => 'Traffic', 'graph_template_name' => 'Traffic', 'graphs' => 0]]]);
	check(injected() === [['id' => 7, 'name' => 'Interfaces', 'xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml']] && str_contains($GLOBALS['output'], 'var snmp_query_id = 7;') && str_contains($GLOBALS['output'], 'var snmp_query_graph_id = 11;'), 'data query edit passes its ids to the page');
	touch(CACTI_PATH_BASE . '/query.php');
	run('data_query_edit', ['id' => '7'], ['db_fetch_row_prepared' => ['id' => 7, 'name' => 'Interfaces', 'xml_path' => '<path_cacti>/query.php'], 'cacti_path_is_within' => true, 'get_data_query_array' => ['name' => 'no source'], 'html_escape' => htmlspecialchars(...)]);
	check(str_contains($GLOBALS['output'], "<span class='deviceDown'>Field &lt;b&gt;: no source</span>"), 'data query edit lists the problems in the file');
	run('data_query_edit');
	check(injected() === [[]] && str_contains($GLOBALS['output'], 'var snmp_query_id = 0;') && str_contains($GLOBALS['output'], 'var snmp_query_graph_id = 0;'), 'new data query passes zero ids');

	// Data source edit posts back the stored ids, or zero ids for a new data source.
	load('data_sources.php', 'ds_edit');
	$_SESSION                           = [SESS_USER_ID => 1];
	$GLOBALS['struct_data_source']      = ['name' => ['method' => 'textbox', 'flags' => '']];
	$GLOBALS['struct_data_source_item'] = ['data_source_name' => ['method' => 'textbox']];
	$ids                                = static fn () : array => array_values(array_map(static fn (array $field) : mixed => $field['id'] ?? $field['value'], array_slice(calls('draw_edit_form')[0][0]['fields'], 1)));
	run('ds_edit', ['id' => '5'], [
		'db_fetch_row_prepared' => rows(['FROM data_local' => ['host_id' => 3, 'data_template_id' => 9], 'FROM data_template_data WHERE local_data_id' => ['id' => 20, 'data_input_id' => 4, 'local_data_template_data_id' => 15, 'local_data_id' => 5, 'data_template_id' => 9, 'active' => 'on'], 'FROM data_template WHERE' => ['id' => 9, 'name' => 'Traffic']]),
	]);
	check($ids() === [3, 9, 3, 4, 20, 15, 5], 'templated data source posts its stored ids');
	run('ds_edit', ['new' => '1']);
	check($ids() === [0, '0', '0', '0', '0', '0', '0'] && drawn('data_source_name') === '' && calls('draw_edit_form')[1][0]['fields']['name']['value'] === '' && calls('inject_form_variables')[0][1] === [] && $_REQUEST['view_rrd'] === '0', 'new data source posts zero ids and selects no item');
	run('ds_edit', ['id' => '5'], [
		'db_fetch_row_prepared'   => rows(['FROM data_local' => ['host_id' => 3, 'data_template_id' => 0], 'FROM data_template_data WHERE local_data_id' => ['id' => 20, 'name' => 'Inbound', 'data_input_id' => 0, 'local_data_template_data_id' => 0, 'local_data_id' => 5, 'data_template_id' => 0, 'active' => 'on'], 'FROM data_template_rrd WHERE id' => ['id' => 31, 'data_source_name' => 'traffic_in', 'local_data_template_rrd_id' => 0]]),
		'db_fetch_assoc_prepared' => rows(['FROM data_template_rrd WHERE local_data_id' => [['id' => 31, 'data_source_name' => 'traffic_in']]]),
	]);
	check(calls('draw_edit_form')[1][0]['fields']['name']['value'] === 'Inbound' && calls('inject_form_variables')[0][1]['id'] === 20 && $_REQUEST['view_rrd'] === 31 && drawn('data_source_name') === 'traffic_in', 'stored data source shows its fields and first item');

	// Graph item edit shows the stored item, or empty fields for a new item.
	load('graphs.php', 'item_edit');
	$GLOBALS['struct_graph_item'] = ['color_id' => ['method' => 'drop_color'], 'alpha' => ['method' => 'drop_array']];
	run('item_edit', ['id' => '70', 'local_graph_id' => '12'], ['db_fetch_row_prepared' => rows(['FROM graph_templates_item' => ['id' => 70, 'color_id' => 5, 'alpha' => 'FF', 'task_item_id' => 31, 'local_graph_template_item_id' => 0, 'graph_template_id' => 0, 'graph_type_id' => 4]], ['hostname' => 'router'])]);
	check(drawn('color_id') === 5 && calls('draw_edit_form')[0][0]['fields']['alpha']['form_id'] === 70 && hidden('invisible_alpha') === 'FF', 'graph item edit shows the stored item');
	run('item_edit', ['local_graph_id' => '12']);
	check(drawn('color_id') === '' && calls('draw_edit_form')[0][0]['fields']['alpha']['form_id'] === '0' && hidden('invisible_alpha') === '', 'new graph item has empty fields');

	// Graph edit posts the stored graph ids and links its template, or zeros for a new graph.
	load('graphs.php', 'graph_edit');
	$GLOBALS['struct_graph'] = ['title' => ['method' => 'textbox']];
	$graph_ids               = static fn () : array => [$GLOBALS['filters']['rows'][0]['graph_template_graph_id']['value'], $GLOBALS['filters']['rows'][0]['local_graph_id']['value'], $GLOBALS['filters']['rows'][0]['local_graph_template_graph_id']['value'], $GLOBALS['filters']['rows'][0]['host_id_prev']['value'], $GLOBALS['filters']['links'][1]['url']];
	run('graph_edit', ['id' => '12'], [
		'db_fetch_cell_prepared' => rows(['SELECT host_id' => 3], 0),
		'db_fetch_row_prepared'  => rows(['WHERE local_graph_id' => ['id' => 50, 'local_graph_id' => 12, 'local_graph_template_graph_id' => 0, 'graph_template_id' => 0, 'title' => 'Traffic']]),
	]);
	check($graph_ids() === [50, 12, 0, 3, 'graph_templates.php?action=template_edit&id=0'] && drawn('title') === 'Traffic', 'graph edit posts the stored graph ids');
	run('graph_edit', ['new' => '1']);
	check($graph_ids() === ['0', '0', '0', 0, 'graph_templates.php?action=template_edit&id=0'] && drawn('title') === '', 'new graph posts zero ids');

	// Graph item saves take each field from the request, or from the preset legend items.
	$GLOBALS['graph_item_types'] = [4 => 'LINE1', 10 => 'LEGEND'];
	$fields                      = ['color_id', 'color2_id', 'alpha', 'alpha2', 'graph_type_id', 'consolidation_function_id', 'text_format', 'hard_return'];
	$saved                       = static fn (int $index) : array => array_intersect_key(calls('sql_save')[$index][0], array_flip($fields));
	$item                        = ['save_component_item' => '1', 'graph_type_id' => '4', 'local_graph_id' => '12', 'graph_template_id' => '6', 'graph_template_item_id' => '70', 'color_id' => '5', 'color2_id' => '6', 'alpha' => 'AA', 'alpha2' => 'BB', 'gradheight' => '50', 'consolidation_function_id' => '1', 'text_format' => 'Inbound', 'legend' => 'In', 'hard_return' => 'on', 'sequence' => '2'];
	$typed                       = ['color_id' => '5', 'color2_id' => '6', 'alpha' => 'AA', 'alpha2' => 'BB', 'graph_type_id' => '4', 'consolidation_function_id' => '1', 'text_format' => 'Inbound', 'hard_return' => 'on'];
	$legend                      = ['color_id' => '0', 'color2_id' => '0', 'alpha' => '0', 'alpha2' => '0', 'graph_type_id' => '9', 'consolidation_function_id' => '3', 'text_format' => 'Max:', 'hard_return' => 'on'];

	// the posted item belongs to the graph or template, which is template 6
	$stored = ['template_row_belongs_to' => true, 'db_fetch_row_prepared' => ['graph_template_id' => 6, 'local_graph_template_item_id' => 0]];

	foreach (['graphs.php', 'graph_templates.php'] as $file) {
		load($file, 'form_save');
		run('form_save', $item, $stored);
		check(count(calls('sql_save')) === 1 && $saved(0) === $typed, $file . ' saves a typed item from the request');
		run('form_save', ['graph_type_id' => '10', 'hard_return' => ''] + $item, $stored);
		check(count(calls('sql_save')) === 3 && $saved(2) === $legend, $file . ' saves the legend preset items');
	}
	check(calls('sql_save')[0][0]['gradheight'] === '0' && calls('sql_save')[0][0]['legend'] === '', 'template legend items keep their preset gradient and legend');
	run('form_save', $item, $stored);
	check(calls('sql_save')[0][0]['gradheight'] === '50' && calls('sql_save')[0][0]['legend'] === 'In', 'template items take the gradient and legend from the request');

	// The SNMPv3 credential cache skips rows without a username.
	load('lib/snmp.php', 'snmp_auth_cache_build_map');
	$map = run('snmp_auth_cache_build_map', [], ['snmp_auth_cache_key' => static fn (string ...$parts) : string => implode('|', $parts), 'snmp_build_v3_cred_args' => static fn (string ...$parts) : array => $parts], [['snmp_username' => ''], ['snmp_community' => 'public'], ['snmp_username' => 'monitor', 'snmp_password' => 'secret', 'snmp_auth_protocol' => 'SHA']]);
	check($map === ['|monitor|secret|SHA||' => ['SHA', 'monitor', 'secret', '', '']], 'only SNMPv3 rows with a username are cached');

	// RRDfile comparison checks the data sources each side has, or none.
	load('lib/rrd.php', 'rrdtool_cacti_compare');
	$cacti = ['step' => 300, 'ds' => ['traffic_in' => ['type' => 'COUNTER', 'minimal_heartbeat' => 600, 'min' => 0, 'max' => 'U']]];
	$file  = ['step' => 300, 'filename' => '/rra/1.rrd', 'rra' => [], 'ds' => ['traffic_in' => ['type' => 'COUNTER', 'minimal_heartbeat' => 600, 'min' => 0, 'max' => 'U']]];
	run('rrdtool_cacti_compare', [], ['rrdtool_function_info_from_ds' => $cacti, 'db_fetch_cell_prepared' => 600], 1, $file);
	check(array_slice(calls('rrdtool_cacti_compare_ds')[0], 1) === ['/rra/1.rrd', $cacti['ds'], $file['ds']], 'compare passes both data source lists');
	$file = ['step' => 300, 'filename' => '/rra/1.rrd', 'rra' => []];
	run('rrdtool_cacti_compare', [], ['rrdtool_function_info_from_ds' => ['step' => 300], 'db_fetch_cell_prepared' => 600], 1, $file);
	check(array_slice(calls('rrdtool_cacti_compare_ds')[0], 1) === ['/rra/1.rrd', [], []], 'compare without data sources passes empty lists');

	// Realtime RRDfile creation runs the create command without the RRDtool binary prefix.
	load('poller_realtime.php', 'process_poller_output_rt');
	$realtime = [
		'db_fetch_assoc_prepared' => rows(['poller_output_realtime AS port' => [['output' => '5', 'time' => '2026-01-01 00:00:00', 'local_data_id' => 1, 'rrd_path' => '/rra/1.rrd', 'rrd_name' => 'traffic_in', 'rrd_num' => 1]]]),
		'read_config_option'      => static fn (string $name) : string => ['realtime_cache_path' => CACTI_PATH_LIBRARY . '/missing', 'path_rrdtool' => '/usr/bin/rrdtool'][$name] ?? '',
		'get_data_source_path'    => '/rra/1.rrd',
		'rrdtool_function_update' => 1,
	];
	run('process_poller_output_rt', [], $realtime + ['rrdtool_function_create' => '/usr/bin/rrdtool create /rra/1.rrd --step 300 DS:traffic_in:COUNTER:600:0:U'], null, '1', 1);
	check(calls('rrdtool_execute')[0][0] === 'create ' . CACTI_PATH_LIBRARY . '/missing/user_1_1.rrd --step 1 DS:traffic_in:COUNTER:600:0:U', 'realtime create drops the RRDtool prefix');
	run('process_poller_output_rt', [], $realtime + ['rrdtool_function_create' => 'create /rra/1.rrd --step 300'], null, '1', 1);
	check(calls('rrdtool_execute')[0][0] === 'create ' . CACTI_PATH_LIBRARY . '/missing/user_1_1.rrd --step 1', 'realtime create keeps a command without the prefix');

	// Aggregate graph and template saves store each item's color template and sequence, or 0.
	load('aggregate_graphs.php', 'form_save');
	run('form_save', ['save_component_graph' => '1', 'local_graph_id' => '12', 'graph_template_id' => '6', 'title_format' => 'Totals'], [
		'db_fetch_cell_prepared'          => 9,
		'db_fetch_row_prepared'           => ['aggregate_template_id' => 2, 'template_propogation' => 'on', 'gprint_prefix' => '', 'gprint_format' => '', 'graph_type' => 0, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0],
		'array_rekey'                     => $template_items,
		'aggregate_validate_graph_params' => [],
		'sql_save'                        => 9,
		'push_out_aggregates'             => true,
	]);
	check(calls('aggregate_graph_items_save')[0][0] === [['aggregate_graph_id' => 9, 'graph_templates_item_id' => 100, 'color_template' => 4, 'item_skip' => '', 'item_total' => '', 'sequence' => 1], ['aggregate_graph_id' => 9, 'graph_templates_item_id' => 101, 'color_template' => 0, 'item_skip' => '', 'item_total' => '', 'sequence' => 2]], 'aggregate graph items keep their color template or 0');

	load('aggregate_templates.php', 'aggregate_form_save');
	$automation = ['automation_enabled' => '', 'automation_pattern' => '', 'automation_title' => '|host_description| - |aggregate_template_name|', 'automation_host_template_id' => 0, 'automation_max_members' => 1000];
	run('aggregate_form_save', ['save_component_template' => '1', 'name' => 'Totals', 'graph_template_id_prev' => '6', 'graph_type' => '1'], ['sql_save' => 8, 'array_rekey' => $template_items, 'aggregate_validate_graph_params' => [], 'push_out_aggregates' => true, 'automation_aggregate_settings' => $automation]);
	check(calls('aggregate_graph_items_save')[0][0] === [['aggregate_template_id' => 8, 'graph_templates_item_id' => 100, 'color_template' => 4, 'item_skip' => '', 'item_total' => '', 'sequence' => 1], ['aggregate_template_id' => 8, 'graph_templates_item_id' => 101, 'color_template' => 0, 'item_skip' => '', 'item_total' => '', 'sequence' => 0]] && location() === 'Location: aggregate_templates.php?action=edit&id=8', 'aggregate template items keep their color template and sequence or 0');

	// A color template save returns to the saved template, or to the requested one when the save is refused.
	load('color_templates.php', 'form_save');
	run('form_save', ['save_component_color' => '1', 'color_template_id' => '3', 'name' => 'Blues'], ['sql_save' => 5]);
	check(location() === 'Location: color_templates.php?action=template_edit&color_template_id=5', 'saved color template redirect');
	run('form_save', ['save_component_color' => '1', 'color_template_id' => '3', 'name' => ''], ['is_error_message' => true]);
	check(calls('sql_save') === [] && location() === 'Location: color_templates.php?action=template_edit&color_template_id=3', 'refused color template returns to the request');

	// User and group device permission rows show the effective policy and the device's counts, or 0.
	load('lib/html.php', 'html_device_permission_rows');
	$hosts = [['id' => 1, 'description' => 'core', 'hostname' => 'core.example', 'disabled' => '', 'status' => 3, 'user_id' => 7], ['id' => 2, 'description' => 'edge', 'hostname' => 'edge.example', 'disabled' => 'on', 'status' => 1, 'user_id' => null]];
	$rows  = static function (mixed $policy) use ($hosts) : array {
		run('html_device_permission_rows', [], [], $hosts, [1 => 12], [1 => 30], $policy, 'user_id', 7);

		return array_map(static fn (array $args) : mixed => $args[0], calls('form_selectable_cell'));
	};
	$granted    = '<span class="accessGranted">Access Granted</span>';
	$restricted = '<span class="accessRestricted">Access Restricted</span>';
	check(array_slice($rows('1'), 2, 3) === [$restricted, 12, 30] && array_slice($rows('1'), 9, 3) === [$granted, 0, 0], 'allow policy restricts the explicitly listed device');
	check(array_slice($rows('2'), 2, 1) === [$granted] && array_slice($rows('2'), 9, 1) === [$restricted], 'deny policy grants the explicitly listed device');
	check(count(calls('form_checkbox_cell')) === 2 && $GLOBALS['output'] === '', 'each device row has a checkbox');
	run('html_device_permission_rows', [], [], [], [], [], '1', 'group_id', 7);
	check($GLOBALS['output'] === '<tr class="tableRow odd"><td colspan="8"><em>No Matching Devices Found</em></td></tr>' && calls('form_alternate_row') === [], 'no devices prints an empty row');

	// Graph exports date each row by its timestamp, or by its position from the start.
	$xport_region = region('graph_xport.php', '~^(if \(isset\(\$xport_array\[\x27meta\x27\]\[\x27start\x27\]\)\) \{\n.*?^\})\n\n// log the memory usage~ms');
	$xport        = [
		'meta' => ['title_cache' => 'Traffic', 'vertical_label' => 'bits', 'start' => 1700000000, 'end' => 1700000300, 'step' => 300, 'rows' => 2, 'expected_rows' => 2, 'missing_rows' => 0, 'local_graph_id' => 5, 'host_id' => 1, 'columns' => 1, 'legend' => ['col1' => 'Inbound']],
		'data' => [['timestamp' => 1700000000, 'col1' => '1.5'], ['col1' => '2.5']],
	];
	$export = ['cacti_csv_cell' => static fn (mixed $value) : string => '"' . $value . '"', 'number_format_i18n' => static fn (mixed $value) : string => (string) $value];
	run_region($xport_region, ['xport_array' => $xport, 'xport_meta' => [], 'html' => false, 'graph_info' => ['base_value' => 1000]], $export);
	check(str_contains($GLOBALS['output'], "\"2023-11-14 22:13:20\",\"1.5\"\n\"2023-11-14 22:18:20\",\"2.5\"\n"), 'CSV rows use the row timestamp or the start plus a step per row');
	run_region($xport_region, ['xport_array' => $xport, 'xport_meta' => [], 'html' => true, 'graph_info' => ['base_value' => 1000]], $export);
	check(str_contains($GLOBALS['output'], "<tr><td class='left'>2023-11-14 22:13:20</td><td class='right'>1.5</td>") && str_contains($GLOBALS['output'], "<tr><td class='left'>2023-11-14 22:18:20</td><td class='right'>2.5</td>"), 'table rows use the row timestamp or the start plus a step per row');

	// The graph type picker of a data query updates the dependent columns, if the query has any.
	$picker = region('graphs_new.php', '~^\t{4}(\$data_query_graphs = db_fetch_assoc_prepared\(.*?^\t{4}\})\n\n\t{4}\$script \.= \x27dqUpdateDeps~ms');
	$types  = ['db_fetch_assoc_prepared' => [['id' => 10, 'name' => 'In/Out Bits'], ['id' => 11, 'name' => 'Errors']]];
	run_region($picker, ['snmp_query' => ['id' => 3], 'column_counter' => 5], $types);
	check(str_contains($GLOBALS['output'], "onChange='dqUpdateDeps(3,5);'"), 'picker passes the column count');
	run_region($picker, ['snmp_query' => ['id' => 3]], $types);
	check(str_contains($GLOBALS['output'], "onChange='dqUpdateDeps(3,);'"), 'picker without columns passes none');

	// RRDfile checks compare against the data sources Cacti knows, or none.
	$known = region('lib/rrdcheck.php', '~^\t+(\$cacti_ds = rrdtool_function_info_from_ds\(\$local_data_id\);\n\t+\$cacti_ds = \$cacti_ds\[\x27ds\x27\] \?\? \[\];)~m');
	check(run_region($known, ['local_data_id' => 4], ['rrdtool_function_info_from_ds' => ['ds' => ['traffic_in' => ['type' => 'COUNTER']]]])['cacti_ds'] === ['traffic_in' => ['type' => 'COUNTER']], 'rrdcheck reads the known data sources');
	check(run_region($known, ['local_data_id' => 4], ['rrdtool_function_info_from_ds' => []])['cacti_ds'] === [], 'rrdcheck without data source info compares none');

	// Parsed MIB objects keep their declared access, or are not accessible.
	require_once $root . '/lib/mib_cache.php';
	require_once $root . '/lib/mib_parser.php';
	$parser = new class() extends \MibParser {
		public function generate_from(array $parsed) : array {
			$this->parsed = $parsed;
			$this->generate();

			return $this->oids;
		}
	};
	$oids = $parser->generate_from([
		['NAME' => 'testDescr', 'TYPE' => 'OBJECT-TYPE', 'VALUE' => ['enterprises', '1'], 'SYNTAX' => 'DisplayString', 'MAX-ACCESS' => 'read-only', 'MIB' => 'TEST-MIB', 'DESCRIPTION' => 'Description'],
		['NAME' => 'testEvent', 'TYPE' => 'NOTIFICATION-TYPE', 'VALUE' => ['enterprises', '2'], 'MIB' => 'TEST-MIB', 'DESCRIPTION' => 'Event'],
	]);
	check($oids['testDescr']['max-access'] === 'read-only' && $oids['testDescr']['oid'] === '.1.3.6.1.4.1.1.0', 'MIB object keeps its declared access');
	check($oids['testEvent']['max-access'] === 'not-accessible' && $oids['testEvent']['kind'] === 'Notification', 'MIB notification is not accessible');

	// A hidden disabled device restricts a granted graph and is named first in the reason.
	load('lib/auth.php', 'get_permission_string');
	$graph    = ['disabled' => 'on', 'graph1' => null, 'device1' => null, 'template1' => null];
	$policies = [['id' => 7, 'type' => 'user', 'name' => 'admin', 'policy_graphs' => 1, 'policy_hosts' => 1, 'policy_graph_templates' => 1]];
	$label    = run('get_permission_string', ['user_id' => '7'], ['read_config_option' => '1', 'read_user_setting' => true], $graph, $policies);
	check(str_contains($label, "data-tooltip='Restricted By: Device:(Hide Disabled), Granted By: Graph:(User)") && str_contains($label, "class='accessRestricted'"), 'hidden disabled device restricts the graph');

	finish();
} elseif ($mode === 'aggregate-item' || $mode === 'aggregate-legend') {
	// Aggregate graph item saves take each field from the request, or from the legend preset.
	load('aggregate_graphs.php', 'form_save');
	$legend = $mode === 'aggregate-legend';
	run_until_exit('form_save', ($legend ? ['graph_type_id' => '10'] : []) + $aggregate_item, ['sql_save' => 71], static function () use ($legend, $aggregate_saved) : void {
		if ($legend) {
			check(count(calls('sql_save')) === 3 && $aggregate_saved(2) === ['color_id' => '0', 'alpha' => '0', 'graph_type_id' => '9', 'consolidation_function_id' => '3', 'text_format' => 'Maximum:', 'hard_return' => 'on'], 'aggregate legend saves its preset items');
		} else {
			check(count(calls('sql_save')) === 1 && $aggregate_saved(0) === ['color_id' => '5', 'alpha' => 'AA', 'graph_type_id' => '4', 'consolidation_function_id' => '1', 'text_format' => 'Inbound', 'hard_return' => 'on'], 'aggregate item saves the request fields');
		}
		check(location() === 'Location: /cacti/aggregate_graphs.php?action=edit&id=12', 'aggregate item save returns to the graph');
	});
} elseif ($mode === 'tree-save' || $mode === 'tree-refused') {
	// A tree save opens the saved tree, or a blank edit when the save is refused.
	load('tree.php', 'form_save');
	$refused = $mode === 'tree-refused';
	run_until_exit('form_save', ['save_component_tree' => '1', 'id' => '0', 'name' => 'Sites', 'sort_type' => '1'], $refused ? ['is_error_message' => true] : ['sql_save' => 14], static function () use ($refused) : void {
		check(location() === 'Location: tree.php?action=edit&id=' . ($refused ? '' : '14'), 'tree save redirect');
	});
} elseif ($mode === 'graph-aggregate') {
	// Creating an aggregate from graphs stores each template item's color template and sequence, or 0.
	load('graphs.php', 'form_actions');
	run_until_exit('form_actions', ['selected_items' => 'a:2:{i:0;i:11;i:1;i:12;}', 'drp_action' => '9', 'title_format' => 'Totals', 'item_no' => '2', 'graph_template_id' => '6', 'aggregate_graph_type' => '1'], [
		'sanitize_unserialize_selected_items' => [11, 12],
		'db_begin_transaction'                => true,
		'aggregate_graph_save'                => 900,
		'sql_save'                            => 77,
		'array_rekey'                         => $template_items,
		'aggregate_create_update'             => true,
		'db_commit_transaction'               => true,
	], static function () : void {
		check(calls('aggregate_graph_items_save')[0][0] === [['aggregate_graph_id' => 77, 'graph_templates_item_id' => 100, 'color_template' => 4, 'item_skip' => '', 'item_total' => '', 'sequence' => 1], ['aggregate_graph_id' => 77, 'graph_templates_item_id' => 101, 'color_template' => 0, 'item_skip' => '', 'item_total' => '', 'sequence' => 0]], 'new aggregate items keep their color template and sequence or 0');
		check(location() === 'Location: aggregate_graphs.php?action=edit&tab=details&id=900', 'new aggregate opens its graph');
	});
} elseif ($mode === 'snmpagent') {
	// The SNMP agent answers get and getnext with the cached type, or INTEGER for an unknown type.
	$namespace = __NAMESPACE__ . '\snmpagent_persist_php';
	load('snmpagent_persist.php', 'cache_read');
	load('snmpagent_persist.php', 'cache_get_next');
	$agent = region('snmpagent_persist.php', '~^(while \(true\) \{.*?^\})\n\nfunction cache_read~ms');
	$input = fopen('php://memory', 'w+');
	fwrite($input, "get\n.1.3.6.1.4.1.1\nget\n.1.3.6.1.4.1.2\ngetnext\n.1.3.6.1.4.1.1\ngetnext\n.1.3.6.1.4.1.2\n\n");
	rewind($input);
	$answers = fopen('php://memory', 'w+');
	define($namespace . '\STDIN', $input);
	define($namespace . '\STDOUT', $answers);
	$GLOBALS['cache'] = ['.1.3.6.1.4.1.1' => ['type' => 'counter32', 'value' => 5, 'next' => '.1.3.6.1.4.1.2'], '.1.3.6.1.4.1.2' => ['type' => 'enumeration', 'value' => 'up', 'next' => '.1.3.6.1.4.1.3']];
	until_exit(static fn () => run_region($agent, ['eol' => "\n", 'smi_base_datatypes' => ['counter32' => 'Counter32']]), static function () use ($answers) : void {
		rewind($answers);
		check(stream_get_contents($answers) === ".1.3.6.1.4.1.1\nCounter32\n5\n.1.3.6.1.4.1.2\nINTEGER\nup\n.1.3.6.1.4.1.2\nINTEGER\nup\nNONE\n", 'agent answers with the cached or the INTEGER type');
	}, 'the SNMP agent loop');
} else {
	throw new RuntimeException('Unknown mode ' . $mode);
}
