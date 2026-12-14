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

/*
 * Runs the unchanged External Link save block of links.php for each submitted
 * form and prints the row it would save and the errors it raised as JSON.
 */

namespace CactiExternalLinkSaveProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MESSAGE_LEVEL_ERROR', 3);
define('MAX_DISPLAY_PAGES', 5);

$GLOBALS['probe_req']      = array();
$GLOBALS['probe_messages'] = array();

function isset_request_var($name) {
	return isset($GLOBALS['probe_req'][$name]);
}

function get_filter_request_var($name) {
	return $GLOBALS['probe_req'][$name] ?? '';
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function form_input_validate($value, $name, $regex, $allow_nulls, $message) {
	return $value;
}

function raise_message($id, $text = '', $level = 0) {
	$GLOBALS['probe_messages'][] = $id;
}

function __($text) {
	return $text;
}

function db_fetch_cell($sql) {
	// the highest sortorder of the existing links
	return '4';
}

$block = '/^(\t\$save\[\'id\'\] .*?\n\t\$save\[\'extendedstyle\'\] = \$extendedstyle;\n)/ms';

$result = array();

foreach (array(
	'new_url'      => array('filename' => '0', 'fileurl' => 'https://example.com/r2a?a=1&b=2'),
	'edit_url'     => array('id' => '3', 'filename' => '0', 'fileurl' => 'https://example.com/'),
	'edit_file'    => array('id' => '3', 'filename' => 'my page.php'),
	'empty_url'    => array('id' => '3', 'filename' => '0', 'fileurl' => ''),
	'not_a_url'    => array('id' => '3', 'filename' => '0', 'fileurl' => 'not a url'),
	'javascript'   => array('id' => '3', 'filename' => '0', 'fileurl' => 'javascript:alert(1)//http://x'),
) as $case => $request) {
	$GLOBALS['probe_req']      = $request + array('title' => 'Link', 'style' => 'TAB', 'refresh' => '0');
	$GLOBALS['probe_messages'] = array();
	$_SESSION                  = array();

	$vars = \cacti_fixture_source_block($root . '/links.php', __NAMESPACE__, $block);

	$result[$case] = array(
		'contentfile' => $vars['save']['contentfile'] ?? null,
		'sortorder'   => $vars['save']['sortorder'] ?? null,
		'messages'    => $GLOBALS['probe_messages'],
		'error_field' => array_keys($_SESSION['sess_error_fields'] ?? array()),
	);
}

print json_encode($result + array('list' => probe_link_list($root), 'order' => probe_link_order($root)), JSON_THROW_ON_ERROR) . "\n";

/**
 * Deletes a link with the bulk Delete action, then moves the remaining links
 * up and down, against a SQLite copy of external_links.
 */
function probe_link_order(string $root) : array {
	$GLOBALS['probe_pdo'] = new \PDO('sqlite::memory:');
	$GLOBALS['probe_pdo']->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$GLOBALS['probe_pdo']->exec('CREATE TABLE external_links (id INTEGER, sortorder INTEGER)');
	$GLOBALS['probe_pdo']->exec('CREATE TABLE user_auth_realm (realm_id INTEGER)');
	$GLOBALS['probe_pdo']->exec('CREATE TABLE user_auth_group_realm (realm_id INTEGER)');
	$GLOBALS['probe_pdo']->exec('INSERT INTO external_links VALUES (1, 1), (2, 2), (3, 3), (4, 5)');

	foreach (array('form_actions', 'page_resort', 'page_move') as $function) {
		\cacti_fixture_source_function($root . '/links.php', $function, __NAMESPACE__);
	}

	$order = static function () : array {
		return array_map('intval', $GLOBALS['probe_pdo']->query('SELECT id FROM external_links ORDER BY sortorder')->fetchAll(\PDO::FETCH_COLUMN));
	};

	$result = array();

	/* a gap left by an older bulk delete: 4 sits at 5, so 3 and 4 still swap */
	page_move(3, '', '1');
	$result['gap_down'] = $order();
	page_move(3, '', '-1');
	$result['gap_up'] = $order();

	$GLOBALS['probe_req'] = array('selected_items' => 'x', 'drp_action' => '1');

	try {
		form_actions();
	} catch (ProbeRedirect $e) {
	}

	$result['deleted'] = array_map('intval', $GLOBALS['probe_pdo']->query('SELECT sortorder FROM external_links ORDER BY sortorder')->fetchAll(\PDO::FETCH_COLUMN));

	return $result;
}

class ProbeRedirect extends \Exception {
}

function header($location) {
	throw new ProbeRedirect($location);
}

function csrf_require_post() {
}

function sanitize_unserialize_selected_items($items) {
	return array(2);
}

function cacti_count($value) {
	return cacti_sizeof($value);
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe_pdo']->prepare($sql)->execute($params);

	return true;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$statement = $GLOBALS['probe_pdo']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchColumn();
}

function db_fetch_row_prepared($sql, $params = array()) {
	$statement = $GLOBALS['probe_pdo']->prepare($sql);
	$statement->execute($params);

	return $statement->fetch(\PDO::FETCH_ASSOC) ?: array();
}

/**
 * Runs the unchanged External Links list against a SQLite copy of its table,
 * sorted by Enabled and with a search that matches nothing.
 */
function probe_link_list(string $root) : array {
	$GLOBALS['probe_pdo'] = new \PDO('sqlite::memory:');
	$GLOBALS['probe_pdo']->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$GLOBALS['probe_pdo']->exec("CREATE TABLE external_links (id INTEGER, sortorder INTEGER, enabled TEXT, contentfile TEXT, title TEXT, style TEXT, extendedstyle TEXT, refresh INTEGER)");
	$GLOBALS['probe_pdo']->exec("INSERT INTO external_links VALUES (1, 1, 'on', 'a.php', 'Alpha', 'TAB', '', 0), (2, 2, '', 'b.php', 'Beta', 'TAB', '', 0)");

	\cacti_fixture_source_function($root . '/links.php', 'pages', __NAMESPACE__);

	$list = array();

	foreach (array('enabled' => array('sort_column' => 'enabled'), 'empty' => array('filter' => 'zzqq')) as $case => $request) {
		$GLOBALS['probe_req']    = $request + array('sort_column' => 'sortorder', 'sort_direction' => 'ASC', 'rows' => 10, 'page' => 1, 'filter' => '');
		$GLOBALS['probe_header'] = array();
		$GLOBALS['probe_titles'] = array();

		ob_start();

		try {
			pages();
			$error = '';
		} catch (\Throwable $e) {
			$error = $e->getMessage();
		}

		$output = ob_get_clean();

		preg_match_all("/<td colspan='(\d+)'><em>([^<]*)</", $output, $empty);

		$list[$case] = array(
			'error'        => $error,
			'titles'       => $GLOBALS['probe_titles'],
			'columns'      => count($GLOBALS['probe_header'][0] ?? array()) + 1,
			'include_form' => $GLOBALS['probe_header'][1] ?? null,
			'empty'        => isset($empty[1][0]) ? array((int) $empty[1][0], $empty[2][0]) : null,
			'sort_errors'  => array(),
		);

		/* every column the header offers to sort on must be a column of the table */
		foreach (array_keys($GLOBALS['probe_header'][0] ?? array()) as $column) {
			if (strpos($column, 'nosort') === false) {
				try {
					$GLOBALS['probe_pdo']->query('SELECT * FROM external_links ORDER BY `' . $column . '`');
				} catch (\Throwable $e) {
					$list[$case]['sort_errors'][] = $column;
				}
			}
		}
	}

	return $list;
}

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function get_request_var($name) {
	return $GLOBALS['probe_req'][$name] ?? '';
}

function validate_store_request_vars($filters, $prefix) {
}

function read_config_option($name) {
	return '10';
}

function db_qstr($value) {
	return $GLOBALS['probe_pdo']->quote((string) $value);
}

function get_order_string() {
	return 'ORDER BY `' . str_replace('`', '', $GLOBALS['probe_req']['sort_column']) . '` ' . $GLOBALS['probe_req']['sort_direction'];
}

function db_fetch_assoc($sql) {
	return $GLOBALS['probe_pdo']->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function html_header_sort_checkbox($display_text, $sort_column, $sort_direction, $include_form = true) {
	$GLOBALS['probe_header'] = array($display_text, $include_form);
}

function form_selectable_ecell($value, $id) {
	if (in_array($value, array('Alpha', 'Beta'), true)) {
		$GLOBALS['probe_titles'][] = $value;
	}
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __esc($text) {
	return html_escape($text);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function html_nav_bar(...$args) {
	return '<nav></nav>';
}

function html_start_box(...$args) {}
function html_end_box(...$args) {}
function html_search_filter(...$args) {}
function html_rows_filter(...$args) {}
function form_start(...$args) {}
function form_end(...$args) {}
function form_alternate_row(...$args) {}
function form_selectable_cell(...$args) {}
function form_checkbox_cell(...$args) {}
function form_end_row() {}
function draw_actions_dropdown(...$args) {}
