<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace CactiHandOff;

require_once dirname(__DIR__) . '/fixtures/handoff_database.php';

cacti_fixture_source_function(dirname(__DIR__, 2) . '/aggregate_graphs.php', 'aggregate_items', __NAMESPACE__);

/** Count matches directly without the web session's pagination cache. */
function get_total_row_data($user_id, $sql, $sql_params = [], $class = '', $timeout = 86400) : int {
	return (int) query($sql, $sql_params)->fetchColumn();
}

// Omit the outer form and tree actions. The list and checkboxes use the real renderers.
function form_start($action, $id = '', $multipart = false) : void {
}

function form_end($ajax = true) : void {
}

function add_tree_names_to_actions_array() : void {
}

function form_hidden_box($form_name, $form_previous_value, $form_default_value, $in_form = false) : void {
}

function draw_actions_dropdown($actions_array, $delete_action = 1) : void {
}

it('renders only the requested members of the aggregate', function () {
	request('aggregate_graphs.php', ['id' => '10', 'rows' => '10', 'local_graph_ids' => '1,3,4']);
	$_SESSION['sess_user_id'] = 1;

	$db = database();
	$db->exec('CREATE TABLE aggregate_graphs (id INTEGER, local_graph_id INTEGER, graph_template_id INTEGER)');
	$db->exec('CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER)');
	$db->exec('CREATE TABLE graph_local (id INTEGER)');
	$db->exec('CREATE TABLE graph_templates_graph (id INTEGER, local_graph_id INTEGER, height INTEGER, width INTEGER, title_cache TEXT)');
	$db->exec('INSERT INTO aggregate_graphs VALUES (7, 10, 0)');
	$db->exec('INSERT INTO aggregate_graphs_items VALUES (7, 1), (7, 2), (7, 3), (8, 4)');
	$db->exec('INSERT INTO graph_local VALUES (1), (2), (3), (4)');
	$db->exec("INSERT INTO graph_templates_graph SELECT id, id, 100, 200, 'Traffic' FROM graph_local");

	$html = render(fn () => aggregate_items());

	expect($html)->toContain("id='chk_1'", "id='chk_3'")
		->not->toContain("id='chk_2'")
		->not->toContain("id='chk_4'");
});

it('rejects the entire aggregate list when a member is not numeric', function () {
	request('aggregate_graphs.php', ['local_graph_ids' => '1,2,invalid']);

	expect(fn () => aggregate_items())->toThrow(\InvalidArgumentException::class, 'local_graph_ids');
});
