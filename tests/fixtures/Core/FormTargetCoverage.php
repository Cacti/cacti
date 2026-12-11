<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Form fields must reach the form the page submits. The real form helpers and
 * filter class run from include/global.php (#9215, #9234, #9238); the changed
 * graphs.php and links.php regions run unchanged with their request and
 * database boundaries replaced (#9219, #9234, #9237, #9239).
 */

namespace CactiFormTargetFixture;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$GLOBALS['cacti_fixture_contract'] = [
	'name'      => 'form-target', 'complete' => false, 'assertions' => 0,
	'producers' => ['tests/fixtures/Core/FormTargetCoverage.php', 'tests/Helpers/FixtureCoverage.php', 'tests/Helpers/RequestCoverage.php'],
];

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/tests/Helpers/CactiStubs.php';
require_once $root . '/include/global.php';

$GLOBALS['fixture'] = ['request' => [], 'headers' => []];

function grv($name, $default = '') {
	return $GLOBALS['fixture']['request'][$name] ?? $default;
}
function ierv($name) {
	return array_key_exists($name, $GLOBALS['fixture']['request']) && empty($GLOBALS['fixture']['request'][$name]);
}
function db_fetch_assoc($sql) {
	return [['id' => 1, 'name' => 'Default Tree'], ['id' => 4, 'name' => 'Core']];
}
function is_multi_device_graph($local_graph_id) {
	return false;
}
function html_header_sort_checkbox(...$arguments): void {
	$GLOBALS['fixture']['headers'][] = $arguments;
}

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}

	$GLOBALS['cacti_fixture_contract']['assertions']++;
}

function output(callable $draw) : string {
	ob_start();
	$draw();

	return (string) ob_get_clean();
}

function filter(string $format) : \CactiTableFilter {
	$filter                 = (new \ReflectionClass(\CactiTableFilter::class))->newInstanceWithoutConstructor();
	$filter->form_action    = 'graphs.php?action=graph_edit&id=1';
	$filter->form_id        = 'graphs';
	$filter->session_var    = 'sess_form_target';
	$filter->filter_format  = $format;
	$filter->render_layouts = $format === 'modern';
	$filter->set_filter_array([
		'rows' => [[
			'host_id'        => ['method' => 'drop_array', 'friendly_name' => 'Device', 'filter' => FILTER_VALIDATE_INT, 'array' => [0 => 'None', 3 => 'Router'], 'value' => '3'],
			'local_graph_id' => ['method' => 'hidden', 'filter' => FILTER_VALIDATE_INT, 'value' => '1'],
		]],
	]);

	return $filter;
}

$_SESSION = [];

// 1. A dropdown drawn before form_start() names no form; inside one it names it (#9215, #9238).
$GLOBALS['form_id']   = null;
$GLOBALS['form_open'] = false;

$html = output(fn () => \form_dropdown('site_id', [], '', '', '2', '', '0'));
check(!str_contains($html, 'form='), 'A dropdown before form_start() named a form: ' . $html);

$html = output(function () {
	\form_start('host.php', 'action_confirm');
	\form_dropdown('site_id', [], '', '', '2', '', '0');
	\form_end(false);
});
check(str_contains($html, ' form="action_confirm">'), 'A dropdown in a form did not name it: ' . $html);
check($GLOBALS['form_open'] === false, 'form_end() left the form open');

// form_end() leaves $form_id set; a dropdown drawn after it names no form.
$html = output(fn () => \form_dropdown('site_id', [], '', '', '2', '', '0'));
check(!str_contains($html, 'form='), 'A dropdown after form_end() named a form: ' . $html);

// The class and change handler are attribute values too.
$html = output(fn () => \form_dropdown('site_id', [], '', '', '2', '', '0', "x'><b>", "setSite('a')"));
check(str_contains($html, "class='x&apos;&gt;&lt;b&gt;'") && str_contains($html, "onChange='setSite(&apos;a&apos;)'") && !str_contains($html, '<b>'), 'A dropdown wrote its class or change handler as markup: ' . $html);

// 2. A filter inside an editor form adds no form of its own, and does not take its submit (#9234).
foreach (['legacy', 'modern'] as $format) {
	$filter = filter($format);
	$html   = output(function () use ($filter) {
		\form_start('graphs.php', 'graph_edit');
		$filter->render();
		print "<input type='text' name='title'>";
		\form_end(false);
	});

	check(substr_count($html, '<form') === 1 && substr_count($html, '</form>') === 1, "$format: the editor form is not the only form");
	check(strpos($html, "name='local_graph_id'") > strpos($html, '<form') && strpos($html, "name='title'") < strpos($html, '</form>'), "$format: a field is outside the editor form");
	check(!str_contains($html, "$('#graphs').submit(") && !str_contains($html, 'layout_name'), "$format: the filter took the editor's submit or drew layouts");
}

// A filter drawn after the page form is closed keeps its own form and submit.
$filter = filter('legacy');
$html   = output(function () use ($filter) {
	\form_start('graphs.php', 'chk');
	\form_end(false);
	$filter->render();
});
check(str_contains($html, "<form id='graphs'") && str_contains($html, "$('#graphs').submit("), 'A filter outside a form lost its own form');

// 3. A plain number in the graph list template filter is a graph template id, with no warning (#9239).
set_error_handler(static function (int $severity, string $message, string $file, int $line) : bool {
	throw new RuntimeException("$message in $file:$line");
});

$template = "/^(\\tif \\(grv\\('template_id'\\) == '0'\\) \\{\\n.*?\\n\\t\\}\\n)/ms";

foreach ([['5', 'gl.graph_template_id = ?', ['5']], ['cg_5', 'gl.graph_template_id = ?', ['5']], ['dq_7', 'gl.snmp_query_graph_id = ?', ['7']]] as [$value, $column, $params]) {
	$GLOBALS['fixture']['request'] = ['template_id' => $value];
	$vars                          = \cacti_fixture_source_block($root . '/graphs.php', __NAMESPACE__, $template, ['sql_where' => '', 'sql_where2' => '', 'sql_params' => [], 'sql_params2' => []]);

	check(str_contains($vars['sql_where'], $column) && $vars['sql_params'] === $params && $vars['sql_params2'] === $params, "template_id=$value filtered " . json_encode([$vars['sql_where'], $vars['sql_params']]));
}

restore_error_handler();

// 4. The graph action confirmation knows the Place on a Tree actions (#9237).
\cacti_fixture_source_function($root . '/graphs.php', 'add_tree_names_to_actions_array', __NAMESPACE__);

$GLOBALS['actions'] = [1 => 'Delete'];
\cacti_fixture_source_block($root . '/graphs.php', __NAMESPACE__, "/\\} else \\{\\n(\\t\\t\\\$ilist  = '';\\n.*?\\t\\tadd_tree_names_to_actions_array\\(\\);\\n)/s");
check(($GLOBALS['actions']['tr_1'] ?? '') === 'Place on a Tree (Default Tree)' && isset($GLOBALS['actions']['tr_4']), 'The tree actions are missing: ' . json_encode($GLOBALS['actions']));

// 5. The graph editor posts a fixed template id, so saving keeps the template (#9234).
$editor = "/^(\\tif \\(cacti_sizeof\\(\\\$graph\\)\\) \\{\\n\\t\\tif \\(\\\$graph\\['graph_template_id'\\] == 0\\) \\{\\n.*?\\n\\t\\}\\n)/ms";

foreach ([[0, 0, '0'], [8, 9, 8]] as [$template_id, $host_id, $value]) {
	$filters = ['rows' => [['graph_template_id' => ['method' => 'drop_sql', 'value' => $template_id], 'host_id' => ['method' => 'drop_callback']]]];
	$vars    = \cacti_fixture_source_block($root . '/graphs.php', __NAMESPACE__, $editor, ['graph' => ['graph_template_id' => $template_id, 'local_graph_id' => 2], 'host_id' => $host_id, 'filters' => $filters]);
	$field   = $vars['filters']['rows'][0]['graph_template_id'];

	check($field['method'] === 'hidden' && $field['value'] === $value, "Template $template_id is not posted: " . json_encode($field));
}

// 6. External Links draws one form for its bulk actions, so the token posts once (#9219).
$GLOBALS['fixture']['request'] = ['sort_column' => 'title', 'sort_direction' => 'ASC'];
\cacti_fixture_source_block($root . '/links.php', __NAMESPACE__, '/^(\\thtml_header_sort_checkbox\\(\\$display_text, [^\\n]*\\n)/m', ['display_text' => ['title' => []]]);
check($GLOBALS['fixture']['headers'] === [[['title' => []], 'title', 'ASC', false]], 'External Links drew a second form: ' . json_encode($GLOBALS['fixture']['headers']));

$GLOBALS['cacti_fixture_contract']['complete'] = true;

print json_encode(['passed' => $GLOBALS['cacti_fixture_contract']['assertions']], JSON_THROW_ON_ERROR) . "\n";
