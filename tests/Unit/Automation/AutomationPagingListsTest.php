<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A page number close to PHP_INT_MAX must not make rows * (page - 1) a float:
 * the LIMIT would read 2.767E+20, the query would fail and the list would be
 * empty. The matching Devices, matching Graphs, new Graphs and Tree item lists
 * must build an integer offset for every page the request can hold, and the
 * new Graphs list must put a page beyond its rows back on the first page.
 */

namespace AutomationPagingListsFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

defined('MAX_DISPLAY_PAGES') || define('MAX_DISPLAY_PAGES', 5);
defined('POLLER_VERBOSITY_HIGH') || define('POLLER_VERBOSITY_HIGH', 4);
defined('POLLER_VERBOSITY_DEBUG') || define('POLLER_VERBOSITY_DEBUG', 5);
defined('MESSAGE_LEVEL_ERROR') || define('MESSAGE_LEVEL_ERROR', 3);
defined('AUTOMATION_RULE_TYPE_TREE_MATCH') || define('AUTOMATION_RULE_TYPE_TREE_MATCH', 3);
defined('TREE_ITEM_TYPE_GRAPH') || define('TREE_ITEM_TYPE_GRAPH', 1);
defined('TREE_ITEM_TYPE_HOST') || define('TREE_ITEM_TYPE_HOST', 3);

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function cacti_log(...$args) {
}

function raise_message(...$args) {
}

function read_config_option($name) {
	return 10;
}

function get_request_var($name, $default = '') {
	return $GLOBALS['lists_req'][$name] ?? $default;
}

function set_request_var($name, $value) {
	$GLOBALS['lists_req'][$name] = $value;
}

function unset_request_var($name) {
	unset($GLOBALS['lists_req'][$name]);
}

function isset_request_var($name) {
	return isset($GLOBALS['lists_req'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['lists_req'][$name]);
}

function get_filter_request_var($name) {
	return 1;
}

/* the filters accept every integer, so only the page code can keep the LIMIT usable */
function validate_store_request_vars($filters, $prefix) {
	foreach ($filters as $name => $filter) {
		if (!isset($GLOBALS['lists_req'][$name]) && isset($filter['default'])) {
			$GLOBALS['lists_req'][$name] = $filter['default'];
		}
	}
}

function db_qstr($value) {
	return "'" . addslashes($value) . "'";
}

function db_fetch_cell($sql, $col = '', $log = true) {
	return 5;
}

function db_fetch_cell_prepared($sql, $params = array()) {
	/* the leaf type of the rule: Devices */
	return TREE_ITEM_TYPE_HOST;
}

function db_fetch_row_prepared($sql, $params = array()) {
	return array('id' => 1, 'name' => 'Interfaces', 'xml_path' => 'x.xml');
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array();
}

function db_fetch_assoc($sql, $log = true) {
	$GLOBALS['lists_sql'][] = $sql;

	return array();
}

function array_rekey($array, $key, $value) {
	return array();
}

/* these tests cover paging only; a rule with valid items is assumed */
function automation_rule_valid($rule_id, $rule_type) {
	return true;
}

function build_matching_objects_filter($rule_id, $rule_type) {
	return '1 = 1';
}

function cacti_validate_sort_column($column, $allowed, $default) {
	return in_array($column, $allowed, true) ? $column : $default;
}

function get_order_string() {
	return 'ORDER BY title_cache ASC';
}

function get_allowed_devices() {
	return array();
}

function get_allowed_graph_templates(...$args) {
	return array();
}

function automation_function_with_pid($function) {
	return $function;
}

function api_automation_column_exists($column, $tables) {
	return true;
}

function get_created_graphs($rule) {
	return array();
}

function get_data_query_array($id) {
	return array('fields' => array('ifName' => array('name' => 'Name', 'direction' => 'input')));
}

function get_field_names($id) {
	return array(array('field_name' => 'ifName'));
}

function build_data_query_sql($rule) {
	return 'SELECT 1 AS host_id';
}

function build_rule_item_filter($items, $prefix) {
	return '';
}

function build_graph_object_sql_having($rule, $filter) {
	return '';
}

function display_tooltip($text) {
	return '';
}

function html_nav_bar(...$args) {
	$GLOBALS['lists_nav'] = $args;

	return '';
}

function html_header_sort(...$args) {
}

function html_header(...$args) {
}

function html_start_box(...$args) {
}

function html_end_box(...$args) {
}

function form_hidden_box(...$args) {
}

function form_alternate_row(...$args) {
}

function form_end_row() {
}

function form_selectable_cell(...$args) {
}

function form_end() {
}

beforeAll(function () {
	$root = dirname(__DIR__, 3);

	\cacti_fixture_source_function($root . '/lib/html_utility.php', 'html_limit_offset', __NAMESPACE__);

	/* the plain text helpers are the ones the matching list display probe defines */
	foreach (array('__', '__esc', 'html_escape', 'html_escape_request_var', 'filter_value', 'title_trim', 'cacti_sizeof') as $function) {
		\cacti_fixture_source_function($root . '/tests/fixtures/Core/AutomationMatchingDisplayProbe.php', $function, __NAMESPACE__);
	}

	foreach (array('display_matching_hosts', 'display_matching_graphs', 'display_new_graphs', 'display_matching_trees') as $function) {
		\cacti_fixture_source_function($root . '/lib/api_automation.php', $function, __NAMESPACE__);
	}
});

/** the offset and the row count of the last LIMIT clause, both as written in the SQL */
function lists_last_limit() {
	expect($GLOBALS['lists_sql'])->not->toBeEmpty();

	$sql = end($GLOBALS['lists_sql']);

	expect(preg_match('/LIMIT (\S+),(\S+)\s*$/', $sql, $match))->toBe(1);

	return array($match[1], $match[2]);
}

function lists_run($function) {
	$GLOBALS['lists_sql'] = array();

	ob_start();

	try {
		if ($function == 'hosts') {
			display_matching_hosts(array('id' => 4), 1, 'automation_graph_rules.php?action=edit&id=4');
		} elseif ($function == 'graphs') {
			display_matching_graphs(array('id' => 5), 2, 'automation_graph_rules.php?action=edit&id=5');
		} elseif ($function == 'new') {
			display_new_graphs(array('id' => 5, 'snmp_query_id' => 1), 'automation_graph_rules.php?action=edit&id=5');
		} else {
			display_matching_trees(6, 3, array('field' => 'ht.name', 'search_pattern' => '', 'replace_pattern' => ''), 'automation_tree_rules.php?action=item_edit&id=6');
		}
	} finally {
		ob_end_clean();
	}
}

$pages = array(
	'a page whose offset overflows' => array((string) (intdiv(PHP_INT_MAX, 30) + 2)),
	'PHP_INT_MAX'                   => array((string) PHP_INT_MAX),
);

it('keeps the offset of every page an integer', function (int|string $page, int $rows, int $expected) {
	$offset = html_limit_offset($page, $rows);

	expect($offset)->toBeInt()->toBe($expected);
})->with(array(
	'the first page'                         => array(1, 30, 0),
	'the third page'                         => array('3', 30, 60),
	'zero'                                   => array(0, 30, 0),
	'a negative page'                        => array(-7, 30, 0),
	'text'                                   => array('abc', 30, 0),
	'the last page that fits'                => array(intdiv(PHP_INT_MAX, 30) + 1, 30, 30 * intdiv(PHP_INT_MAX, 30)),
	'one page beyond the last that fits'     => array(intdiv(PHP_INT_MAX, 30) + 2, 30, 0),
	'PHP_INT_MAX'                            => array(PHP_INT_MAX, 30, 0),
	'PHP_INT_MAX with one row per page'      => array(PHP_INT_MAX, 1, PHP_INT_MAX - 1),
	'a page that overflows a row count of 2' => array(PHP_INT_MAX - 1, 2, 0),
));

it('keeps the offset an integer for a row count that is not usable', function (mixed $rows) {
	expect(html_limit_offset(5, $rows))->toBe(0);
})->with(array(0, -1, 'abc', ''));

it('builds an integer LIMIT in the list', function (string $list, string $page) {
	$GLOBALS['lists_req'] = array('page' => $page, 'rows' => '30');
	lists_run($list);

	list($offset, $count) = lists_last_limit();

	expect((string) (int) $offset)->toBe($offset)->and($count)->toBe('30');
})->with(array('matching Graphs' => array('graphs'), 'Tree item matching' => array('trees')))->with($pages);

it('builds an integer LIMIT in the matching devices list for a huge page', function (string $page) {
	$GLOBALS['lists_req'] = array('paged' => $page, 'rowsd' => '30');
	lists_run('hosts');

	list($offset, $count) = lists_last_limit();

	expect($offset)->toMatch('/^\d+$/')->and($count)->toBe('30');
	expect((string) (int) $offset)->toBe($offset);
})->with($pages + array(
	'zero'            => array('0'),
	'a negative page' => array('-5'),
));

it('keeps the offset of an ordinary page in the matching devices list', function () {
	$GLOBALS['lists_req'] = array('paged' => '3', 'rowsd' => '30');
	lists_run('hosts');

	expect(lists_last_limit())->toBe(array('60', '30'));
});

it('builds an integer LIMIT in the new Graphs list and returns to the first page', function (string $page) {
	$GLOBALS['lists_req'] = array('page' => $page, 'rows' => '30');
	lists_run('new');

	list($offset, $count) = lists_last_limit();

	expect($offset)->toBe('0')->and($count)->toBe('30');
	expect((string) get_request_var('page'))->toBe('1');
})->with($pages);

it('puts a page beyond the rows of the new Graphs list back on the first page', function () {
	/* 5 rows and 3 rows per page: page 9 starts at row 24 */
	$GLOBALS['lists_req'] = array('page' => '9', 'rows' => '3');
	lists_run('new');

	expect(lists_last_limit())->toBe(array('0', '3'));
	expect((string) get_request_var('page'))->toBe('1');
});

it('keeps an ordinary page of the new Graphs list', function () {
	$GLOBALS['lists_req'] = array('page' => '2', 'rows' => '3');
	lists_run('new');

	expect(lists_last_limit())->toBe(array('3', '3'));
	expect((string) get_request_var('page'))->toBe('2');
});
