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
 * empty. The offset has to stay an integer for every page the request can hold.
 */

namespace AutomationPagingFixture;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

defined('MAX_DISPLAY_PAGES') || define('MAX_DISPLAY_PAGES', 5);

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}

function __($text, ...$args) {
	return $text;
}

function __esc($text, ...$args) {
	return htmlspecialchars($text, ENT_QUOTES);
}

function html_escape_request_var($name) {
	return htmlspecialchars((string) get_request_var($name), ENT_QUOTES);
}

function filter_value($value, $filter, $href = '') {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function read_config_option($name) {
	return 10;
}

function get_request_var($name, $default = '') {
	return $GLOBALS['paging_req'][$name] ?? $default;
}

function set_request_var($name, $value) {
	$GLOBALS['paging_req'][$name] = $value;
}

function unset_request_var($name) {
	unset($GLOBALS['paging_req'][$name]);
}

function isset_request_var($name) {
	return isset($GLOBALS['paging_req'][$name]);
}

function isempty_request_var($name) {
	return empty($GLOBALS['paging_req'][$name]);
}

/* the filters accept every integer, so only the page code can keep the LIMIT usable */
function validate_store_request_vars($filters, $prefix) {
}

function db_qstr($value) {
	return "'" . addslashes($value) . "'";
}

function db_fetch_cell($sql, $col = '', $log = true) {
	return 5;
}

function db_fetch_assoc($sql, $log = true) {
	$GLOBALS['paging_sql'][] = $sql;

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

function html_nav_bar(...$args) {
	return '';
}

function html_header_sort(...$args) {
}

function html_start_box(...$args) {
}

function html_end_box(...$args) {
}

beforeAll(function () {
	$root = dirname(__DIR__, 3);

	foreach (array('html_limit_offset') as $function) {
		\cacti_fixture_source_function($root . '/lib/html_utility.php', $function, __NAMESPACE__);
	}

	\cacti_fixture_source_function($root . '/lib/api_automation.php', 'display_matching_hosts', __NAMESPACE__);
});

/** the offset and the row count of the last LIMIT clause */
function paging_last_limit() {
	expect($GLOBALS['paging_sql'])->not->toBeEmpty();

	$sql = end($GLOBALS['paging_sql']);

	expect(preg_match('/LIMIT (\S+),(\S+)\s*$/', $sql, $match))->toBe(1);

	return array($match[1], $match[2]);
}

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

it('builds an integer LIMIT in the matching devices list for a huge page', function (string $page) {
	$GLOBALS['paging_req'] = array('paged' => $page, 'rowsd' => '30');
	$GLOBALS['paging_sql'] = array();

	ob_start();
	display_matching_hosts(array('id' => 4), 1, 'automation_graph_rules.php?action=edit&id=4');
	ob_end_clean();

	list($offset, $count) = paging_last_limit();

	expect($offset)->toMatch('/^\d+$/')->and($count)->toBe('30');
	expect((string) (int) $offset)->toBe($offset);
})->with(array(
	'a page whose offset overflows' => array((string) (intdiv(PHP_INT_MAX, 30) + 2)),
	'PHP_INT_MAX'                   => array((string) PHP_INT_MAX),
	'zero'                          => array('0'),
	'a negative page'               => array('-5'),
));

it('keeps the offset of an ordinary page in the matching devices list', function () {
	$GLOBALS['paging_req'] = array('paged' => '3', 'rowsd' => '30');
	$GLOBALS['paging_sql'] = array();

	ob_start();
	display_matching_hosts(array('id' => 4), 1, 'automation_graph_rules.php?action=edit&id=4');
	ob_end_clean();

	expect(paging_last_limit())->toBe(array('60', '30'));
});
