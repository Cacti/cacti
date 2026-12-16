<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the checked-in tree() and tree_edit() for a tree whose owner and last
 * editor have names that carry markup, and prints what the Owner and Edited By
 * cells and the lock banner contain. The cell and escaping helpers are the
 * checked-in ones; the database, the filter and the page shell are stubs.
 *
 *   php TreeUserNames.php
 */

namespace CactiTreeUserNamesFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';

const TREE = array(
	'id'            => 7,
	'name'          => 'Fixture tree',
	'enabled'       => 'on',
	'locked'        => '1',
	'locked_date'   => '2026-11-25 10:00:00',
	'user_id'       => 11,
	'modified_by'   => 12,
	'sequence'      => 1,
	'last_modified' => '2026-11-25 10:00:00',
	'sites'         => 0,
	'branches'      => 0,
	'hosts'         => 0,
	'graphs'        => 0
);

defined('MAX_DISPLAY_PAGES') || define('MAX_DISPLAY_PAGES', 21);

$request  = array('rows' => 30, 'page' => 1, 'filter' => '', 'sort_column' => 'name', 'sort_direction' => 'ASC', 'id' => 7, 'type' => 0);
$_SESSION = array('sess_user_id' => 1);

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function get_username($user_id) {
	return array(11 => 'owner <i>a</i>', 12 => 'editor <i>b</i>')[$user_id];
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function get_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}

function get_filter_request_var($name) {
	return get_request_var($name);
}

function isempty_request_var($name) {
	return empty($GLOBALS['request'][$name]);
}

function html_escape_request_var($name) {
	return html_escape(get_request_var($name));
}

function get_order_string() {
	return 'ORDER BY name ASC';
}

function db_fetch_assoc($sql) {
	return array(TREE);
}

function db_fetch_row_prepared($sql, $params) {
	return TREE;
}

function get_total_row_data(...$arguments) {
	return 1;
}

function filter_value($value, $filter, $href = '') {
	return html_escape($value);
}

function inject_form_variables($fields, $values) {
	return $fields;
}

/* the page shell prints nothing here */
function validate_store_request_vars(...$arguments) {}
function load_current_session_value(...$arguments) {}
function form_start(...$arguments) {}
function form_end(...$arguments) {}
function html_start_box(...$arguments) {}
function html_end_box(...$arguments) {}
function html_nav_bar(...$arguments) {}
function html_header_sort_checkbox(...$arguments) {}
function form_alternate_row(...$arguments) {}
function form_checkbox_cell(...$arguments) {}
function form_end_row(...$arguments) {}
function draw_actions_dropdown(...$arguments) {}
function draw_edit_form(...$arguments) {}

final class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

$tree_actions     = array();
$item_rows        = array();
$fields_tree_edit = array('sort_type' => array('array' => array('Inherit')));

cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_cell', __NAMESPACE__);
cacti_fixture_source_function($root . '/lib/html_utility.php', 'form_selectable_ecell', __NAMESPACE__);
cacti_fixture_source_function($root . '/tree.php', 'tree', __NAMESPACE__);
cacti_fixture_source_function($root . '/tree.php', 'tree_edit', __NAMESPACE__);

ob_start();
tree();
$list = ob_get_clean();

ob_start();
tree_edit(true);
$banner = ob_get_clean();

print json_encode(array('list' => $list, 'banner' => $banner), JSON_THROW_ON_ERROR);
