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
 * The graph item lookup combines the caller's filter with the search term.
 * The term matches either of two columns, and that choice must stay inside
 * the caller's filter instead of becoming an alternative to it.
 */

namespace GraphItemSearchFilterTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'get_allowed_ajax_graph_items', __NAMESPACE__);

$GLOBALS['graph_item_search_term']  = '';
$GLOBALS['graph_item_search_where'] = null;

function auth_valid_user(int $user_id) : bool {
	return true;
}

function gfrv(string $name, int $filter = FILTER_VALIDATE_INT, array $options = []) : mixed {
	return $GLOBALS['graph_item_search_term'];
}

function grv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['graph_item_search_term'];
}

function get_allowed_graph_items(string $sql_where, string $sql_order = 'name', int|string $sql_limit = 20, int $user_id = 0, array $sql_params = []) : array {
	$GLOBALS['graph_item_search_where'] = bound_sql($sql_where, $sql_params);

	return [];
}

function read_config_option(string $name) : mixed {
	return 20;
}

/**
 * Put the bound values back into a prepared statement, so an assertion can
 * read the statement the server would run.
 *
 * @param string $sql    The statement with ? placeholders.
 * @param array  $params The values bound to the placeholders, in order.
 *
 * @return string The statement with each placeholder replaced by its value.
 *
 * @throws \LogicException When the placeholders and values differ in number.
 */
function bound_sql(string $sql, array $params) : string {
	if (substr_count($sql, '?') !== count($params)) {
		throw new \LogicException(sprintf('%d placeholders but %d bound values in: %s', substr_count($sql, '?'), count($params), $sql));
	}

	return (string) preg_replace_callback('/\?/', function () use (&$params) : string {
		$value = array_shift($params);

		return is_int($value) || is_float($value) ? (string) $value : "'" . $value . "'";
	}, $sql);
}

function __(string $text) : string {
	return $text;
}

/**
 * Run the lookup with a search term and return the filter it built.
 *
 * @param string $term      The search term from the request.
 * @param string $sql_where The caller's filter.
 *
 * @return string The filter passed on to get_allowed_graph_items().
 */
function graph_item_search_where(string $term, string $sql_where) : string {
	$GLOBALS['graph_item_search_term'] = $term;
	$_SESSION['sess_user_id']          = 5;

	ob_start();
	get_allowed_ajax_graph_items(true, $sql_where);
	ob_end_clean();

	return $GLOBALS['graph_item_search_where'];
}

test('a search term narrows the caller filter on either column', function () : void {
	expect(graph_item_search_where('cpu', 'dl.host_id=5'))
		->toBe("dl.host_id=5 AND (name_cache LIKE '%cpu%' OR data_source_name LIKE '%cpu%')");
});

test('a search term alone still matches either column', function () : void {
	expect(graph_item_search_where('cpu', ''))
		->toBe("(name_cache LIKE '%cpu%' OR data_source_name LIKE '%cpu%')");
});

test('no search term leaves the caller filter unchanged', function () : void {
	expect(graph_item_search_where('', 'dl.host_id=5'))->toBe('dl.host_id=5');
});
