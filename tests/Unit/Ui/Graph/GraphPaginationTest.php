<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The page, the number of graphs and the number of columns of the graph views
 * come from the request and from saved settings. A value that can not be used
 * must not reach the SQL LIMIT or the table layout.
 */

namespace GraphPaginationFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function read_user_setting($name, $default = '') {
	return $default;
}

function html_graph_validate_page_size($value) {
	return filter_var($value, FILTER_VALIDATE_INT);
}

function html_graph_validate_columns($value) {
	return filter_var($value, FILTER_VALIDATE_INT);
}

/* the filters accept every integer */
function validate_store_request_vars($filters, $prefix = '') {
	foreach (array('page', 'graphs', 'columns') as $name) {
		$_SESSION[$prefix . '_' . $name] = $GLOBALS['graph_pagination_request'][$name];
	}
}

function get_request_var($name) {
	return $GLOBALS['graph_pagination_request'][$name];
}

function set_request_var($name, $value) {
	$GLOBALS['graph_pagination_request'][$name] = $value;
}

beforeAll(function () {
	$root = dirname(__DIR__, 4);

	foreach (array('html_graph_pagination', 'html_graph_normalize_filters') as $function) {
		if (strpos(file_get_contents($root . '/lib/html_utility.php'), "\nfunction $function(") !== false) {
			\cacti_fixture_source_function($root . '/lib/html_utility.php', $function, __NAMESPACE__);
		}
	}

	\cacti_fixture_source_function($root . '/lib/html_graph.php', 'html_graph_validate_preview_request_vars', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/html_tree.php', 'html_validate_tree_vars', __NAMESPACE__);
});

beforeEach(function () {
	$this->session = $GLOBALS['_SESSION'] ?? null;
	$_SESSION      = array();
});

afterEach(function () {
	if ($this->session === null) {
		unset($GLOBALS['_SESSION']);
	} else {
		$_SESSION = $this->session;
	}
});

test('the preview uses valid values', function ($request, $expected) {
	$GLOBALS['graph_pagination_request'] = $request;

	html_graph_validate_preview_request_vars();

	expect($GLOBALS['graph_pagination_request'])->toBe($expected)
		->and($_SESSION)->toBe(array('sess_grview_page' => $expected['page'], 'sess_grview_graphs' => $expected['graphs'], 'sess_grview_columns' => $expected['columns']));
})->with(array(
	'valid'          => array(array('page' => '3', 'graphs' => '50', 'columns' => '4'), array('page' => 3, 'graphs' => 50, 'columns' => 4)),
	'page zero'      => array(array('page' => '0', 'graphs' => '50', 'columns' => '4'), array('page' => 1, 'graphs' => 50, 'columns' => 4)),
	'negative'       => array(array('page' => '-2', 'graphs' => '-1', 'columns' => '-1'), array('page' => 1, 'graphs' => 20, 'columns' => 2)),
	'too large'      => array(array('page' => (string) PHP_INT_MAX, 'graphs' => '50', 'columns' => '100000'), array('page' => 1, 'graphs' => 50, 'columns' => 2)),
));

/* html_validate_tree_vars() runs once per request, so this is one test */
test('the tree view uses valid values', function () {
	$GLOBALS['graph_pagination_request'] = array('page' => '0', 'graphs' => '0', 'columns' => '0');

	html_validate_tree_vars();

	expect($GLOBALS['graph_pagination_request'])->toBe(array('page' => 1, 'graphs' => 10, 'columns' => 2));
});

test('the list view checks the page before it builds the LIMIT', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/graph_view.php');
	$check  = strpos($source, "html_graph_pagination(get_request_var('page'), \$rows, 30)");
	$limit  = strpos($source, "(\$rows*(get_request_var('page')-1))");

	expect($check)->not->toBeFalse()->and($check)->toBeLessThan($limit);
});
