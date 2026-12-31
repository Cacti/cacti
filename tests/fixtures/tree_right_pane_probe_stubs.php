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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Collaborators of grow_right_pane_tree() for the grow_right_pane_tree and
 * site_graphs scenarios of tree_device_template_aggregate_probe.php. A scenario
 * sets the item type and the request in $GLOBALS['right_pane']. The production function is
 * loaded into this namespace by cacti_fixture_source_function(), so these
 * resolve before any global function of the same name.
 */

namespace TreeRightPaneProbe;

function draw_tree_filter(bool $render = false) : void {
}

function api_tree_get_item_type(mixed $item_id) : string {
	return $GLOBALS['right_pane']['type'] ?? 'branch';
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['title' => 'Edge', 'host_id' => 0, 'site_id' => 0, 'host_grouping_type' => 1, 'parent' => 0];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	if (str_contains($sql, 'FROM sites')) {
		return 'Main Site';
	}

	if (str_contains($sql, 'FROM graph_templates')) {
		return 'Template ' . $params[0];
	}

	if (str_contains($sql, 'FROM snmp_query')) {
		return 'Query ' . $params[0];
	}

	return str_contains($sql, 'FROM graph_tree') ? 'Main Tree' : '';
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return [];
}

function db_in_clause(string $sql_column, mixed $values, bool $numeric = true) : string {
	return '(' . $sql_column . ' IN (' . $values . '))';
}

function db_qstr(mixed $s) : string {
	return "'" . $s . "'";
}

function isrv(string $name) : bool {
	return isset($GLOBALS['right_pane']['request'][$name]);
}

function grv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['right_pane']['request'][$name] ?? match ($name) {
		'graphs'  => '10',
		'columns' => '2',
		'page'    => '1',
		default   => '',
	};
}

function gfrv(string $name, int $filter = FILTER_DEFAULT, array $options = []) : mixed {
	return grv($name);
}

function gnrv(string $name, mixed $default = '') : mixed {
	return grv($name);
}

function input_validate_input_number(mixed $value, string $variable_name = '') : void {
}

function read_user_setting(string $name, mixed $default = false, bool $force = false, int $user = 0) : mixed {
	return $default;
}

function read_config_option(string $name, bool $force = false) : mixed {
	return '';
}

function get_current_graph_start() : int {
	return 1000;
}

function get_current_graph_end() : int {
	return 2000;
}

function cacti_js_encode(mixed $value) : string {
	return json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
}

function draw_navigation_text(string $type = 'url') : string {
	return "<a href='graph_view.php'>Graphs</a>";
}

function api_plugin_hook_function(string $name, mixed $parm = null) : mixed {
	return $parm;
}

function get_formatted_data_query_index(int $host_id, int $data_query_id, string $data_query_index) : string {
	return "Index $data_query_index of query $data_query_id";
}

function html_transform_graph_template_ids(mixed $ids) : string {
	return (string) $ids;
}

function get_host_graph_list(int $host_id, string $graph_template_id, int $data_query_id, string $host_grouping_type = '', string $data_query_index = '') : array {
	return [];
}

function get_allowed_tree_header_graphs(int $tree_id, int $leaf_id, string $sql_where = '', mixed $sql_order = '', string $sql_limit = '', int &$total_rows = 0) : array {
	return [];
}

function get_allowed_graphs(string $sql_where = '', mixed $sql_order = '', string $sql_limit = '', int &$total_rows = 0) : array {
	$GLOBALS['right_pane']['graphs_where'] = $sql_where;

	return [];
}

function get_allowed_aggregate_graphs(string $sql_where = '', mixed $sql_order = '', string $sql_limit = '', int &$total_rows = 0) : array {
	$GLOBALS['right_pane']['aggregates_where'] = $sql_where;

	return [];
}

function naturally_sort_graphs(array $a, array $b) : int {
	return 0;
}

function html_start_box(string $title, string $width, bool $div, int $cell_padding, string $align, mixed $add_text, bool $collapsing = false, string $table_id = '') : void {
}

function html_end_box(bool $trailing_br = true, bool $div = false) : void {
}

function html_nav_bar(string $base_url, int $max_pages, int $current_page, int $rows_per_page, int $total_rows, int $colspan = 30, string $object = '', string $page_var = 'page', string $return_to = '', string $page_count = '') : string {
	$GLOBALS['right_pane']['pager'] = $base_url;

	return '';
}

function html_graph_area(array &$graph_array, string $no_graphs_message = '', string $extra_url_args = '', string $header = '', int $columns = 0, int $tree_id = 0, int $branch_id = 0) : void {
}

function html_graph_thumbnail_area(array &$graph_array, string $no_graphs_message = '', string $extra_url_args = '', string $header = '', int $columns = 0, int $tree_id = 0, int $branch_id = 0) : void {
}

function html_spikekill_js() : void {
}
