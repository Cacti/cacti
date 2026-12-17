<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The automation rule editors print the matching SQL into a hidden preview.
 * The SQL embeds the page's search filter, so the preview must be escaped as
 * text while keeping its line breaks.
 */

namespace CactiAutomationSqlPreview {
	function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
		return [];
	}

	function db_fetch_assoc(string $sql) : array {
		return [];
	}

	function db_error() : string {
		return $GLOBALS['automation_preview_error'];
	}

	function html_start_box(string $title, string $width, bool $div, int $cell_padding, string $align, string $add_text) : void {
	}

	function html_header(array $header_items, int $last_item_colspan = 1) : void {
	}

	function html_end_box(bool $trailing_br = true) : void {
	}

	function draw_tree_devices_filter() : void {
	}

	function automation_get_matching_device_sql(array $rule, int $rule_type) : array {
		return ['rows_query' => $GLOBALS['automation_preview_sql']];
	}

	function automation_get_new_graphs_sql(array $rule) : array {
		return ['indexes_query' => $GLOBALS['automation_preview_sql']];
	}
}

namespace {
	require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
	require_once dirname(__DIR__, 4) . '/lib/data_query.php';

	$apiAutomation = dirname(__DIR__, 4) . '/lib/api_automation.php';

	cacti_fixture_source_function($apiAutomation, 'display_match_rule_items', 'CactiAutomationSqlPreview');
	cacti_fixture_source_function($apiAutomation, 'display_graph_rule_items', 'CactiAutomationSqlPreview');

	function automation_sql_preview_output(callable $render) : string {
		$GLOBALS['automation_preview_sql']   = "SELECT h.id\nFROM host AS h\nWHERE h.hostname LIKE '%<img src=x>%'";
		$GLOBALS['automation_preview_error'] = '<b>error</b>';

		ob_start();
		$render();

		return (string) ob_get_clean();
	}

	// Globals these tests write that CactiTestCase does not restore by itself.
	beforeEach(function () : void {
		$this->saveGlobals('automation_preview_error', 'automation_preview_sql');
	});

	test('the device selection SQL preview escapes the query and the database error', function () {
		$rule   = ['id' => 7];
		$output = automation_sql_preview_output(fn () => CactiAutomationSqlPreview\display_match_rule_items('Devices', $rule, AUTOMATION_RULE_TYPE_GRAPH_MATCH, 'automation_graph_rules.php'));

		expect($output)->toContain('SELECT h.id<br>FROM host AS h<br>WHERE h.hostname LIKE &apos;%&lt;img src=x&gt;%&apos;')
			->and($output)->toContain('&lt;b&gt;error&lt;/b&gt;')
			->and($output)->not->toContain('<img')
			->and($output)->not->toContain('<b>error');
	});

	test('the graph creation SQL preview escapes the query and the database error', function () {
		$rule   = ['id' => 7];
		$output = automation_sql_preview_output(fn () => CactiAutomationSqlPreview\display_graph_rule_items('Graphs', $rule, AUTOMATION_RULE_TYPE_GRAPH_ACTION, 'automation_graph_rules.php'));

		expect($output)->toContain('SELECT h.id<br>FROM host AS h<br>')
			->and($output)->toContain('&lt;img src=x&gt;')
			->and($output)->toContain('&lt;b&gt;error&lt;/b&gt;')
			->and($output)->not->toContain('<img')
			->and($output)->not->toContain('<b>error');
	});

	test('the graph creation preview escapes the database error when nothing matches', function () {
		$rule   = ['id' => 7];
		$output = automation_sql_preview_output(function () use (&$rule) {
			$GLOBALS['automation_preview_sql'] = '';
			CactiAutomationSqlPreview\display_graph_rule_items('Graphs', $rule, AUTOMATION_RULE_TYPE_GRAPH_ACTION, 'automation_graph_rules.php');
		});

		expect($output)->toContain('&lt;b&gt;error&lt;/b&gt;')
			->and($output)->not->toContain('<b>error');
	});

	test('the rule editors escape the search filter in their live SQL previews', function () {
		global $item_rows, $graph_timespans, $graph_timeshifts;

		$saved              = [$_REQUEST, $_GET, $item_rows ?? null, $graph_timespans ?? null, $graph_timeshifts ?? null];
		$item_rows          = $item_rows ?? [10 => 10];
		$graph_timespans    = $graph_timespans ?? [];
		$graph_timeshifts   = $graph_timeshifts ?? [];
		$_REQUEST['filter'] = $_GET['filter'] = '<img src=x>';

		try {
			$rule = ['id' => 7, 'snmp_query_id' => 1, 'graph_type_id' => 1];

			ob_start();
			display_match_rule_items('Devices', $rule, AUTOMATION_RULE_TYPE_GRAPH_MATCH, 'automation_graph_rules.php');
			display_graph_rule_items('Graphs', $rule, AUTOMATION_RULE_TYPE_GRAPH_ACTION, 'automation_graph_rules.php');
			$output = (string) ob_get_clean();
		} finally {
			[$_REQUEST, $_GET, $item_rows, $graph_timespans, $graph_timeshifts] = $saved;
		}

		expect($output)->toContain('LIKE &apos;%&lt;img src=x&gt;%&apos;')
			->and($output)->toContain('Warning matching Graph Rule returned no matches')
			->and($output)->not->toContain('<img');
	});

	afterEach(function () : void {
		$this->restoreGlobals();
	});
}
