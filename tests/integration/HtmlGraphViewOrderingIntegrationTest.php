<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Integration coverage for graph view site, page, and dsstats ordering
 * parameter hardening in lib/html_graph.php.
 *
 * Drives the real html_graph_sql_limit(), html_graph_build_dsstats_order(),
 * html_graph_dsstats_order_from_request(), html_graph_preview_view(), and
 * html_graph_list_view() together with get_allowed_graphs() (lib/auth.php),
 * dsstats_get_best_partition() (lib/dsstats.php), and gfrv() /
 * get_dsstats_order_string() (lib/html_utility.php) against an in-memory
 * SQLite (FakeMySQLPDO) database.
 */

require_once dirname(__DIR__, 2) . '/lib/database.php';
require_once dirname(__DIR__, 2) . '/lib/functions.php';
require_once dirname(__DIR__, 2) . '/lib/html_utility.php';
require_once dirname(__DIR__, 2) . '/lib/auth.php';
require_once dirname(__DIR__, 2) . '/lib/dsstats.php';
require_once dirname(__DIR__, 2) . '/lib/graphs.php';
require_once dirname(__DIR__, 2) . '/lib/html_graph.php';
require_once __DIR__ . '/fixtures/html_graph_view_ordering_db.php';

/**
 * Extracts rendered preview graph IDs in DOM order from html_graph_preview_view() output.
 *
 * @param string $html Rendered HTML fragment.
 *
 * @return array<int, int>
 */
function html_graph_ordering_preview_ids(string $html) : array {
	preg_match_all("/id='wrapper_(\\d+)'/", $html, $matches);

	return array_map('intval', $matches[1]);
}

/**
 * Extracts rendered list row graph IDs in DOM order from html_graph_list_view() output.
 *
 * @param string $html Rendered HTML fragment.
 *
 * @return array<int, int>
 */
function html_graph_ordering_list_ids(string $html) : array {
	preg_match_all("/id='line(\\d+)'/", $html, $matches);

	return array_map('intval', $matches[1]);
}

/**
 * Populates request state and executes a graph view callable, returning its HTML.
 *
 * @param array<string, mixed> $params Request parameters.
 * @param callable             $view   View function to invoke.
 *
 * @return string
 */
function html_graph_ordering_render_view(array $params, callable $view) : string {
	$action                    = isset($params['action']) ? (string) $params['action'] : 'preview';
	$_SERVER['REQUEST_URI']    = '/graph_view.php?action=' . $action;
	$_REQUEST                  = $params;
	$_GET                      = $params;
	$GLOBALS['_CACTI_REQUEST'] = $params;

	ob_start();

	try {
		$view();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

beforeEach(function () {
	$this->saved_globals = [];

	foreach ([
		'database_sessions',
		'database_hostname',
		'database_port',
		'database_default',
		'database_total_queries',
		'config',
		'settings_user',
		'no_session_write',
		'is_request_ajax',
		'item_rows',
		'graphs_per_page',
		'realtime_window',
		'realtime_refresh',
		'graph_timespans',
		'graph_timeshifts',
		'alignment',
		'graph_sources',
		'navigation',
		'_CACTI_REQUEST',
	] as $name) {
		$this->saved_globals[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
	}

	$this->saved_request = $_REQUEST;
	$this->saved_get     = $_GET;
	$this->saved_session = $_SESSION ?? [];
	$this->saved_server  = $_SERVER;

	$this->db = html_graph_ordering_seed_db('on');
	html_graph_ordering_wire_env($this->db);
});

afterEach(function () {
	foreach ($this->saved_globals as $name => [$existed, $value]) {
		if ($existed) {
			$GLOBALS[$name] = $value;
		} else {
			unset($GLOBALS[$name]);
		}
	}

	$_REQUEST = $this->saved_request;
	$_GET     = $this->saved_get;
	$_SESSION = $this->saved_session;
	$_SERVER  = $this->saved_server;
});

test('get_allowed_graphs executes validated site_id and html_graph_sql_limit pagination against SQLite', function () {
	$_REQUEST                  = ['site_id' => '1', 'graphs' => '2', 'page' => '1'];
	$GLOBALS['_CACTI_REQUEST'] = $_REQUEST;

	$where = 'h.site_id=' . gfrv('site_id');
	$limit = html_graph_sql_limit(gfrv('page', FILTER_VALIDATE_INT, ['default' => 1]), (int) gfrv('graphs'));
	$total = 0;

	$page1 = get_allowed_graphs($where, 'gtg.title_cache', $limit, $total);

	expect($total)->toBe(4)
		->and(array_column($page1, 'local_graph_id'))->toBe([101, 102]);

	srv('page', '2');
	$limit2 = html_graph_sql_limit(gfrv('page', FILTER_VALIDATE_INT, ['default' => 1]), (int) gfrv('graphs'));
	$total2 = 0;
	$page2  = get_allowed_graphs($where, 'gtg.title_cache', $limit2, $total2);

	expect($total2)->toBe(4)
		->and(array_column($page2, 'local_graph_id'))->toBe([104, 105]);

	srv('site_id', '2');
	srv('page', '1');
	$site2_total = 0;
	$site2       = get_allowed_graphs('h.site_id=' . gfrv('site_id'), 'gtg.title_cache', html_graph_sql_limit(1, 2), $site2_total);

	expect($site2_total)->toBe(1)
		->and(array_column($site2, 'local_graph_id'))->toBe([103]);
});

test('html_graph_sql_limit clamps zero, negative, and SQLi page inputs before SQLite execution', function () {
	foreach ([0, -5, '', '1 UNION SELECT 1', '1; DROP TABLE host--'] as $bad_page) {
		$limit  = html_graph_sql_limit($bad_page, 2);
		$total  = 0;
		$graphs = get_allowed_graphs('h.site_id=1', 'gtg.title_cache', $limit, $total);

		expect($limit)->toBe('0,2')
			->and($total)->toBe(4)
			->and(array_column($graphs, 'local_graph_id'))->toBe([101, 102]);
	}

	expect((int) db_fetch_cell('SELECT COUNT(*) FROM host'))->toBe(3);
});

test('html_graph_dsstats_order_from_request drives real dsstats sorting across measures and consolidation functions', function () {
	$_REQUEST = [
		'graph_source' => 'traffic_in',
		'graph_order'  => 'desc',
		'cf'           => 'avg',
		'measure'      => 'p95n',
	];
	$GLOBALS['_CACTI_REQUEST'] = $_REQUEST;

	$order_p95n_desc = html_graph_dsstats_order_from_request();
	$total           = 0;
	$graphs_p95n     = get_allowed_graphs('h.site_id=1', $order_p95n_desc, html_graph_sql_limit(1, 4), $total);

	expect($order_p95n_desc)->toBeArray()
		->and($total)->toBe(4)
		->and(array_column($graphs_p95n, 'local_graph_id'))->toBe([104, 102, 105, 101]);

	srv('graph_order', 'asc');
	srv('cf', 'max');
	srv('measure', 'peak');

	$order_peak_asc = html_graph_dsstats_order_from_request();
	$total_max      = 0;
	$graphs_peak    = get_allowed_graphs('h.site_id=1', $order_peak_asc, html_graph_sql_limit(1, 4), $total_max);

	expect($order_peak_asc)->toBeArray()
		->and($total_max)->toBe(4)
		->and(array_column($graphs_peak, 'local_graph_id'))->toBe([102, 105, 101, 104]);
});

test('html_graph_dsstats_order_from_request rejects SQLi data sources and clamps SQLi order, cf, and measure', function () {
	foreach (["traffic_in' OR 1=1-- ", "x'; DROP TABLE host; --", '-1', ''] as $bad_source) {
		$_REQUEST = [
			'graph_source' => $bad_source,
			'graph_order'  => 'desc',
			'cf'           => 'avg',
			'measure'      => 'p95n',
		];
		$GLOBALS['_CACTI_REQUEST'] = $_REQUEST;

		$order  = html_graph_dsstats_order_from_request();
		$total  = 0;
		$graphs = get_allowed_graphs('h.site_id=1', $order, html_graph_sql_limit(1, 4), $total);

		expect($order)->toBe('gtg.title_cache')
			->and($total)->toBe(4)
			->and(array_column($graphs, 'local_graph_id'))->toBe([101, 102, 104, 105]);
	}

	$_REQUEST = [
		'graph_source' => 'traffic_in',
		'graph_order'  => 'desc; DROP TABLE host--',
		'cf'           => 'max OR 1=1',
		'measure'      => 'p95n; DROP TABLE host--',
	];
	$GLOBALS['_CACTI_REQUEST'] = $_REQUEST;

	$clamped_order  = html_graph_dsstats_order_from_request();
	$clamped_total  = 0;
	$clamped_graphs = get_allowed_graphs('h.site_id=1', $clamped_order, html_graph_sql_limit(1, 4), $clamped_total);

	expect($clamped_order)->toBeArray()
		->and($clamped_order['order'])->toBe('asc')
		->and($clamped_order['cf'])->toBe('')
		->and($clamped_order['measure'])->toBe('average')
		->and($clamped_total)->toBe(4)
		->and(array_column($clamped_graphs, 'local_graph_id'))->toBe([101, 105, 104, 102])
		->and((int) db_fetch_cell('SELECT COUNT(*) FROM host'))->toBe(3);
});

test('html_graph_preview_view renders site-filtered, paginated, dsstats-ordered graphs and clamps SQLi ordering', function () {
	$html_page1 = html_graph_ordering_render_view([
		'action'       => 'preview',
		'site_id'      => '1',
		'graphs'       => '2',
		'page'         => '1',
		'graph_source' => 'traffic_in',
		'graph_order'  => 'desc',
		'cf'           => 'avg',
		'measure'      => 'p95n',
	], 'html_graph_preview_view');

	expect(html_graph_ordering_preview_ids($html_page1))->toBe([104, 102]);

	$html_page2 = html_graph_ordering_render_view([
		'action'       => 'preview',
		'site_id'      => '1',
		'graphs'       => '2',
		'page'         => '2',
		'graph_source' => 'traffic_in',
		'graph_order'  => 'desc',
		'cf'           => 'avg',
		'measure'      => 'p95n',
	], 'html_graph_preview_view');

	expect(html_graph_ordering_preview_ids($html_page2))->toBe([105, 101]);

	$html_sqli_source = html_graph_ordering_render_view([
		'action'       => 'preview',
		'site_id'      => '1',
		'graphs'       => '4',
		'page'         => '1',
		'graph_source' => "traffic_in' OR 1=1-- ",
		'graph_order'  => 'desc',
		'cf'           => 'avg',
		'measure'      => 'p95n',
	], 'html_graph_preview_view');

	expect(html_graph_ordering_preview_ids($html_sqli_source))->toBe([101, 102, 104, 105]);

	$html_sqli_clamped = html_graph_ordering_render_view([
		'action'       => 'preview',
		'site_id'      => '1',
		'graphs'       => '4',
		'page'         => '0',
		'graph_source' => 'traffic_in',
		'graph_order'  => 'desc; DROP TABLE host--',
		'cf'           => 'invalid',
		'measure'      => 'p95n; DROP TABLE host--',
	], 'html_graph_preview_view');

	expect(html_graph_ordering_preview_ids($html_sqli_clamped))->toBe([101, 105, 104, 102]);

	// Verify dsstats_enable off path falls back to gtg.title_cache.
	$db_off = html_graph_ordering_seed_db('');
	html_graph_ordering_wire_env($db_off);

	$html_dsstats_off = html_graph_ordering_render_view([
		'action'       => 'preview',
		'site_id'      => '1',
		'graphs'       => '4',
		'page'         => '1',
		'graph_source' => 'traffic_in',
		'graph_order'  => 'desc',
		'cf'           => 'avg',
		'measure'      => 'p95n',
	], 'html_graph_preview_view');

	expect(html_graph_ordering_preview_ids($html_dsstats_off))->toBe([101, 102, 104, 105]);
});

test('html_graph_list_view renders site-filtered and paginated rows and clamps negative pages', function () {
	$html_page1 = html_graph_ordering_render_view([
		'action'  => 'list',
		'site_id' => '1',
		'graphs'  => '2',
		'page'    => '1',
	], 'html_graph_list_view');

	expect(html_graph_ordering_list_ids($html_page1))->toBe([101, 102]);

	// html_graph_list_view() calls bottom_footer() -> db_close(); re-wire handle.
	html_graph_ordering_wire_env($this->db);

	$html_page2 = html_graph_ordering_render_view([
		'action'  => 'list',
		'site_id' => '1',
		'graphs'  => '2',
		'page'    => '2',
	], 'html_graph_list_view');

	expect(html_graph_ordering_list_ids($html_page2))->toBe([104, 105]);

	html_graph_ordering_wire_env($this->db);

	$html_clamped = html_graph_ordering_render_view([
		'action'  => 'list',
		'site_id' => '1',
		'graphs'  => '2',
		'page'    => '-3',
	], 'html_graph_list_view');

	expect(html_graph_ordering_list_ids($html_clamped))->toBe([101, 102]);
});
