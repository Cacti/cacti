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

use PDO;
use PDOStatement;

require_once __DIR__ . '/handoff_request.php';
require_once dirname(__DIR__, 2) . '/lib/headers_secure.php';

// Keep invalid requests observable without the web error page terminating Pest.
cacti_fixture_source_function(dirname(__DIR__, 2) . '/lib/html_utility.php', 'validate_store_request_vars', __NAMESPACE__);

/** @throws \InvalidArgumentException in place of rendering the input error page. */
function die_html_input_error($variable = '', $value = '', $message = '') : never {
	throw new \InvalidArgumentException($variable);
}

/**
 * One in-memory database per case, released when CactiTestCase restores the
 * database sessions. No connection or schema is shared with the application.
 */
function database() : PDO {
	return $GLOBALS['database_sessions']['handoff'] ??= new PDO('sqlite::memory:');
}

/** @param list<mixed> $params Positional values from the controller. */
function query(string $sql, array $params = []) : PDOStatement {
	$statement = database()->prepare($sql);
	$statement->execute($params);

	return $statement;
}

/** Read the first selected column from a controller's prepared query. */
function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false) {
	return query($sql, $params)->fetchColumn();
}

/** The matching list uses a complete tree rule, including on branches that check it before paging. */
function automation_rule_valid($rule_id, $rule_type) : bool {
	return $rule_id === 1 && $rule_type === AUTOMATION_RULE_TYPE_TREE_MATCH;
}

/** Match all active devices so that the query determines their order and page. */
function build_matching_objects_filter($rule_id, $rule_type) : string {
	return 'h.id > 0';
}

/** Seed hosts in a different order from their descriptions. */
function devices() : PDO {
	$db = database();
	$db->exec("CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, host_template_id INTEGER, disabled TEXT, status INTEGER, deleted TEXT)");
	$db->exec("CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)");
	$db->exec("INSERT INTO host_template VALUES (4, 'Linux')");
	$db->exec("INSERT INTO host VALUES (1, 'r1', 'West', 4, '', 3, ''), (2, 'r2', 'East', 4, '', 3, '')");

	return $db;
}

class_alias(\CactiSecureHeaders::class, __NAMESPACE__ . '\\CactiSecureHeaders');

/** Preserve untranslated labels in the query results and page controls. */
function __($text, ...$args) : string {
	return $text;
}

// Skip the page chrome and navigation links. Both controllers render their rows normally.
function html_start_box($title, $width, $div, $cell_padding, $align, $add_text, $add_label = false) : void {
}

function html_end_box($trailing_br = true, $div = false) : void {
}

function html_nav_bar($base_url, $max_pages, $current_page, $rows_per_page, $total_rows, $colspan = 30, $object = '', $page_var = 'page', $return_to = '', $page_count = true) : string {
	return '';
}

/** @return list<array<string, mixed>> */
function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) : array {
	return query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
}
