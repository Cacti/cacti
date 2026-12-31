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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Row level permissions. Each function returns a SQL subquery that selects
 * the ids a user may see, built with the same policy helpers Cacti uses for
 * its own pages (get_policies(), get_policy_where(), get_allowed_trees()).
 * Subqueries keep large installs fast: no id lists are built in PHP.
 */

/**
 * Whether row permissions honour the user's "hide disabled devices"
 * preference. A change made through the API must still find the device it
 * just disabled, so writes turn the preference off for the request.
 *
 * @param bool|null $honour New value, or null to read.
 *
 * @return bool
 */
function rest_api_acl_hide_disabled(?bool $honour = null) : bool {
	static $value = true;

	if ($honour !== null) {
		$value = $honour;
	}

	return $value;
}

/**
 * Base WHERE shared by the device and graph subqueries: skip deleted
 * devices and honour the user's "hide disabled devices" preference.
 *
 * @param int $user_id User id.
 *
 * @return string
 */
function rest_api_acl_base_where(int $user_id) : string {
	$where = "WHERE ((h.id > 0 AND h.deleted = '') OR h.id IS NULL)";

	if (rest_api_acl_hide_disabled() && read_user_setting('hide_disabled', false, false, $user_id) == 'on') {
		$where .= " AND (h.disabled = '' OR h.disabled IS NULL)";
	}

	return $where;
}

/**
 * Subquery returning the device ids the user may see.
 *
 * @param int $user_id User id.
 *
 * @return string
 */
function rest_api_acl_device_sql(int $user_id) : string {
	static $cache = [];

	if (isset($cache[$user_id . (rest_api_acl_hide_disabled() ? ':h' : ':a')])) {
		return $cache[$user_id . (rest_api_acl_hide_disabled() ? ':h' : ':a')];
	}

	$where = rest_api_acl_base_where($user_id);

	if (!get_simple_device_perms($user_id)) {
		$where = get_policy_where(rest_api_int(read_config_option('graph_auth_method')), get_policies($user_id), $where);
	}

	return $cache[$user_id . (rest_api_acl_hide_disabled() ? ':h' : ':a')] = "SELECT DISTINCT h.id
		FROM host AS h
		LEFT JOIN graph_local AS gl
		ON h.id = gl.host_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host_template AS ht
		ON h.host_template_id = ht.id
		$where";
}

/**
 * Subquery returning the graph ids the user may see.
 *
 * @param int $user_id User id.
 *
 * @return string
 */
function rest_api_acl_graph_sql(int $user_id) : string {
	static $cache = [];

	if (isset($cache[$user_id . (rest_api_acl_hide_disabled() ? ':h' : ':a')])) {
		return $cache[$user_id . (rest_api_acl_hide_disabled() ? ':h' : ':a')];
	}

	$where = rest_api_acl_base_where($user_id);

	if (isset($_SESSION['sess_simple_perms']) && (!isset($_SESSION['sess_user_id']) || $_SESSION['sess_user_id'] != $user_id)) {
		unset($_SESSION['sess_simple_perms']);
	}

	if (!get_simple_graph_perms($user_id)) {
		$where = get_policy_where(rest_api_int(read_config_option('graph_auth_method')), get_policies($user_id), $where);
	}

	return $cache[$user_id . (rest_api_acl_hide_disabled() ? ':h' : ':a')] = "SELECT gl.id
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		$where";
}

/**
 * Subquery returning the tree ids the user may see. A change made through
 * the API must also find a tree that is not published, as Cacti's tree
 * editor does, so while writing (rest_api_acl_hide_disabled() off) the
 * published-only condition Cacti always adds is taken out again; the
 * tree policies still apply.
 *
 * @param int $user_id User id.
 *
 * @return string
 */
function rest_api_acl_tree_sql(int $user_id) : string {
	static $cache = [];

	$writing = !rest_api_acl_hide_disabled();
	$slot    = $user_id . ($writing ? ':a' : ':h');

	if (isset($cache[$slot])) {
		return $cache[$slot];
	}

	$total = 0;
	// Cacti's PHPDoc types $sql_order as int; it is an ORDER BY fragment and '' means none. -1 means no LIMIT.
	$sql   = get_allowed_trees($writing, true, '', '', -1, $total, $user_id); // @phpstan-ignore argument.type

	if (!is_string($sql) || $sql === '') {
		return $cache[$slot] = 'SELECT 0';
	}

	if ($writing) {
		$sql = rest_api_acl_tree_unpublished($sql);
	}

	return $cache[$slot] = "SELECT rest_api_trees.id
		FROM ($sql) AS rest_api_trees";
}

/**
 * Take the published-only condition out of the tree query Cacti's
 * get_allowed_trees() builds (lib/auth.php), keeping the tree policies.
 * The fragments are the ones Cacti 1.2.x writes; a unit test reads that
 * function and fails when they change. Should they change unnoticed, the
 * condition stays and unpublished trees stay hidden, which is safe.
 *
 * @param string $sql Query from get_allowed_trees().
 *
 * @return string
 */
function rest_api_acl_tree_unpublished(string $sql) : string {
	return str_replace(['(gt.enabled="on") AND ', "WHERE enabled='on' AND ", "WHERE enabled='on'"], ['', 'WHERE ', ''], $sql);
}

/**
 * Subquery returning the site ids the user may see. Users with full device
 * access see every site; others see sites holding a permitted device.
 *
 * @param int $user_id User id.
 *
 * @return string
 */
function rest_api_acl_site_sql(int $user_id) : string {
	if (get_simple_device_perms($user_id)) {
		return 'SELECT s.id
			FROM sites AS s';
	}

	return 'SELECT DISTINCT hs.site_id
		FROM host AS hs
		WHERE hs.id IN (' . rest_api_acl_device_sql($user_id) . ')';
}

/**
 * Build the WHERE fragments for a resource's acl declaration.
 *
 * Supported keys: device, graph, tree, site. Each maps to the SQL column
 * holding that id. Add '<type>_allow_zero' => true when 0 means "not tied
 * to an object" and should remain visible (e.g. a tree branch).
 *
 * @param array<string,mixed> $acl     The resource acl declaration.
 * @param int                 $user_id User id.
 *
 * @return array<string> SQL fragments to AND together.
 */
function rest_api_acl_where(array $acl, int $user_id) : array {
	$clauses = [];

	$map = [
		'device' => 'rest_api_acl_device_sql',
		'graph'  => 'rest_api_acl_graph_sql',
		'tree'   => 'rest_api_acl_tree_sql',
		'site'   => 'rest_api_acl_site_sql',
	];

	foreach ($map as $type => $builder) {
		if (empty($acl[$type])) {
			continue;
		}

		$column = rest_api_str($acl[$type]);

		if (!rest_api_is_safe_sql_ref($column)) {
			$clauses[] = '1 = 0';

			continue;
		}

		$clause = $column . ' IN (' . $builder($user_id) . ')';

		if (!empty($acl[$type . '_allow_zero'])) {
			$clause = '(' . $column . ' = 0 OR ' . $clause . ')';
		}

		$clauses[] = $clause;
	}

	return $clauses;
}

/**
 * True for a plain column reference such as h.id or `u`.`host_id`.
 *
 * @param string $ref Column reference.
 *
 * @return bool
 */
function rest_api_is_safe_sql_ref(string $ref) : bool {
	return (bool) preg_match('/^`?[a-z_][a-z0-9_]*`?(\.`?[a-z_][a-z0-9_]*`?)?$/i', $ref);
}
