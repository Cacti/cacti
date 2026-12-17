<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The RRDcheck page installs no error handler of its own, so it must leave
 * the handler and the reporting level of the application as they were.
 */

namespace RrdcheckDisplayFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function __($text) {
	return $text;
}

function validate_store_request_vars($filters, $session) {
}

function get_request_var($name) {
	$values = array('rows' => '10', 'page' => '1', 'filter' => '', 'age' => '0', 'sort_column' => 'test_date', 'sort_direction' => 'ASC');

	return $values[$name] ?? '';
}

function read_config_option($name) {
	return 30;
}

function html_start_box() {
}

function html_end_box() {
}

function filter() {
}

function db_fetch_cell_prepared($sql, $params = array()) {
	return 0;
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array();
}

function get_order_string() {
	return '';
}

function html_nav_bar() {
	return '';
}

function form_start() {
}

function form_end() {
}

function html_header_sort() {
}

beforeAll(function () {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/rrdcheck.php', 'rrdcheck_display_problems', __NAMESPACE__);
});

test('the RRDcheck page leaves the application error handler and reporting level in place', function () {
	$GLOBALS['config']['url_path'] = '/';
	$sentinel                      = function () {
		return true;
	};
	$level                         = error_reporting();

	set_error_handler($sentinel);

	try {
		ob_start();
		rrdcheck_display_problems();
		ob_end_clean();

		$current = set_error_handler(function () {
			return true;
		});
		restore_error_handler();

		expect($current)->toBe($sentinel)
			->and(error_reporting())->toBe($level);
	} finally {
		error_reporting($level);
		restore_error_handler();
	}
});
