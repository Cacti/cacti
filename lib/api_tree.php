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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Locks a tree for editing
 *
 * @param int  $tree_id The ID of the tree to lock.
 * @param int  $user_id The ID of the user performing the lock operation. Default is 0.
 * @param bool $web     Indicates if the operation is performed via the web interface. Default is true.
 */
function api_tree_lock(int $tree_id, int $user_id = 0, bool $web = true) : void {
	// ================= input validation =================
	input_validate_input_number($tree_id, 'tree_id');
	input_validate_input_number($user_id, 'user_id');
	// ====================================================

	db_execute_prepared('UPDATE graph_tree
		SET `locked` = 1, locked_date = NOW(), last_modified = NOW(), modified_by = ?
		WHERE id = ?',
		[$user_id, $tree_id]);
}

/**
 * Unlocks a locked tree that has been locked for editing
 *
 * @param int  $tree_id The ID of the tree to unlock.
 * @param int  $user_id The ID of the user performing the unlock action. Default is 0.
 * @param bool $web     Indicates if the action is performed via the web interface. Default is true.
 */
function api_tree_unlock(int $tree_id, int $user_id = 0, bool $web = true) : void {
	// ================= input validation =================
	input_validate_input_number($tree_id, 'tree_id');
	input_validate_input_number($user_id, 'user_id');
	// ====================================================

	db_execute_prepared('UPDATE graph_tree
		SET `locked` = 0, last_modified = NOW(), modified_by = ?
		WHERE id = ?',
		[$user_id, $tree_id]);
}

/** Match the same header or leaf under the intended parent, excluding the item being edited. */
function api_tree_find_sibling(int $tree_id, int $parent_tree_item_id, int $id, string $title, int $local_graph_id = 0, int $host_id = 0, int $site_id = 0) : int {
	if ($local_graph_id > 0) {
		$exists = db_fetch_cell_prepared('SELECT id
			FROM graph_tree_items
			WHERE local_graph_id = ?
			AND parent = ?
			AND graph_tree_id = ?
			AND id != ?',
			[$local_graph_id, $parent_tree_item_id, $tree_id, $id]);
	} elseif ($site_id > 0) {
		$exists = db_fetch_cell_prepared('SELECT id
			FROM graph_tree_items
			WHERE site_id = ?
			AND parent = ?
			AND graph_tree_id = ?
			AND id != ?',
			[$site_id, $parent_tree_item_id, $tree_id, $id]);
	} elseif ($host_id > 0) {
		$exists = db_fetch_cell_prepared('SELECT id
			FROM graph_tree_items
			WHERE host_id = ?
			AND parent = ?
			AND graph_tree_id = ?
			AND id != ?',
			[$host_id, $parent_tree_item_id, $tree_id, $id]);
	} else {
		$exists = db_fetch_cell_prepared('SELECT id
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND parent = ?
			AND title = ?
			AND local_graph_id = 0
			AND host_id = 0
			AND site_id = 0
			AND id != ?',
			[$tree_id, $parent_tree_item_id, $title, $id]);
	}

	return (int) $exists;
}

/** An insert and its sibling positions must commit together under the tree write lock. */
function api_tree_insert_node(array $item) : int|false {
	if (!db_begin_transaction()) {
		return false;
	}

	$committed = false;

	try {
		$id = sql_save($item, 'graph_tree_items');

		if (!$id || !api_tree_renumber_siblings($item['graph_tree_id'], $item['parent'], $id, $item['position'])) {
			return false;
		}

		if (!api_tree_sort_branch($id, $item['graph_tree_id'], true, false)) {
			return false;
		}

		$committed = db_commit_transaction();

		if (!$committed) {
			return false;
		}

		set_config_option('time_last_change_branch', time());
		reset_tree_visible_branches();

		return $id;
	} finally {
		if (!$committed) {
			db_rollback_transaction();
		}
	}
}

/**
 * Copies a node within a tree to a new parent node at a specified position.
 *
 * @param int        $tree_id      The ID of the tree.
 * @param int|string $node_id      The ID of the node to copy.
 * @param int|string $new_parent   The ID of the new parent node.
 * @param int        $new_position The position under the new parent node.
 */
function api_tree_copy_node(int $tree_id, int|string $node_id, int|string $new_parent, int $new_position) : bool {
	input_validate_input_number($tree_id, 'tree_id');
	input_validate_input_number($new_position, 'new_position');

	if ($tree_id <= 0 || $new_position < 0 || !api_tree_acquire_write_lock($tree_id)) {
		return false;
	}

	try {
		$data   = api_tree_parse_node_data($node_id);
		$parent = (int) api_tree_parse_node_data($new_parent)['leaf_id'];
		$host   = (int) $data['host'];
		$graph  = (int) $data['graph'];
		$site   = (int) $data['site'];

		if (($parent <= 0 && !in_array($new_parent, ['#', 'tbranch:0'], true)) || !api_tree_valid_parent($tree_id, $parent)) {
			return false;
		}

		// A drag can outlive its source in the device, graph or site list.
		if (count(array_filter([$host, $graph, $site])) > 1 || min($host, $graph, $site) < 0) {
			return false;
		}

		$source = match (true) {
			$host > 0  => db_fetch_cell_prepared("SELECT id FROM host WHERE id = ? AND deleted = ''", [$host]),
			$graph > 0 => db_fetch_cell_prepared('SELECT id FROM graph_local WHERE id = ?', [$graph]),
			$site > 0  => db_fetch_cell_prepared('SELECT id FROM sites WHERE id = ?', [$site]),
			default    => db_fetch_cell_prepared('SELECT title FROM graph_tree_items
				WHERE graph_tree_id = ? AND id = ?
				AND host_id = 0 AND local_graph_id = 0 AND site_id = 0',
				[$tree_id, $data['leaf_id']]),
		};

		if ($source === false || $source === null || $source === '') {
			return false;
		}

		$title = $host || $graph || $site ? '' : (string) $source;
		$id    = api_tree_find_sibling($tree_id, $parent, 0, $title, $graph, $host, $site);

		if (!$id) {
			$id = api_tree_insert_node([
				'parent'             => $parent,
				'position'           => $new_position + 1,
				'graph_tree_id'      => $tree_id,
				'local_graph_id'     => $graph,
				'host_id'            => $host,
				'site_id'            => $site,
				'host_grouping_type' => 1,
				'sort_children_type' => TREE_ORDERING_INHERIT,
				'title'              => $title,
			]);

			if (!$id) {
				return false;
			}
		}

		header('Content-Type: application/json; charset=utf-8');
		print json_encode(['id' => 'tbranch:' . $id]);

		return true;
	} finally {
		api_tree_release_write_lock($tree_id);
	}
}

/**
 * Given a lock name, placed a timed lock on the database.
 *   This function allows simulating transactions in an MyISAM database.
 *
 * @param string $lockname The name of the lock to acquire.
 * @param int    $timeout  The timeout period in seconds for acquiring the lock. Default is 10 seconds.
 *
 * @return bool Returns true if the lock is acquired, false otherwise.
 */
function api_tree_get_lock(string $lockname, int $timeout = 10) : bool {
	input_validate_input_number($timeout, 'timeout');
	$lockname = sanitize_search_string($lockname);

	$count = 0;

	while ($count < 5) {
		if (register_process_start('tree_lock', $lockname, 0, $timeout)) {
			return true;
		} else {
			$count++;
			sleep(1);
		}
	}

	return false;
}

/**
 * Releases a lock on a tree.
 *   This function allows simulating transactions in an MyISAM database.
 *
 * @param string $lockname The name of the lock to be released.
 */
function api_tree_release_lock(string $lockname) : void {
	unregister_process('tree_lock', $lockname, 0);
}

/**
 * Given a tree, a destination leaf_id, order position, and title, create a branch/leaf
 *   Data is not returned, it is printed to the screen.
 *
 * @param int    $tree_id  The ID of the tree where the node will be created.
 * @param mixed  $node_id  The ID of the node to be created.
 * @param int    $position The position of the node within the tree.
 * @param string $title    The title of the node. Defaults to 'New Branch' if not provided.
 */
function api_tree_create_node(int $tree_id, mixed $node_id, int $position, string $title = '') : bool {
	input_validate_input_number($tree_id, 'tree_id');
	input_validate_input_number($position, 'position');

	// Reject an out-of-range TreeID before the permission check: is_tree_allowed()
	// caches into $_SESSION and hits the database, so a 0/negative id should fail
	// as bad input rather than as an authorization result.
	if ($tree_id <= 0) {
		cacti_log("ERROR: Invalid TreeID: '$tree_id', Function create_node", false);

		return false;
	}

	if (!is_tree_allowed($tree_id)) {
		cacti_log("SECURITY: User is not permitted to modify TreeID:'$tree_id', Function create_node", false, 'AUTH');

		return false;
	}

	if ($title == '') {
		$title = __('New Branch');
	}

	if ($position < 0 || !api_tree_acquire_write_lock($tree_id)) {
		return false;
	}

	try {
		$parent = (int) api_tree_parse_node_data($node_id)['leaf_id'];

		if (($parent <= 0 && !in_array($node_id, ['#', 'tbranch:0'], true)) || !api_tree_valid_parent($tree_id, $parent)) {
			return false;
		}

		$original = $title;

		for ($i = 1; api_tree_find_sibling($tree_id, $parent, 0, $title); $i++) {
			$title = $original . ' (' . $i . ')';
		}

		$id = api_tree_insert_node([
			'parent'             => $parent,
			'position'           => $position + 1,
			'graph_tree_id'      => $tree_id,
			'local_graph_id'     => 0,
			'host_id'            => 0,
			'site_id'            => 0,
			'host_grouping_type' => 1,
			'sort_children_type' => TREE_ORDERING_INHERIT,
			'title'              => $title,
		]);

		if (!$id) {
			return false;
		}

		header('Content-Type: application/json; charset=utf-8');
		print json_encode(['id' => 'tbranch:' . $id, 'text' => $title]);

		return true;
	} finally {
		api_tree_release_write_lock($tree_id);
	}
}

/**
 * Checks if a tree branch exists in the graph_tree_items table.
 *
 * @param int    $tree_id The ID of the tree to check.
 * @param int    $parent  The parent ID of the branch to check.
 * @param string $title   The title of the branch to check.
 *
 * @return mixed - The ID of the branch if it exists, or false if it does not.
 */
function api_tree_branch_exists(int $tree_id, int $parent, string $title) : mixed {
	$id = db_fetch_cell_prepared('SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND title = ?',
		[$tree_id, $parent, $title]);

	return $id > 0 ? $id : false;
}

/**
 * Given a tree, parent branch, and a host_id, will check host on that branch
 *
 * @param int $tree_id The ID of the tree.
 * @param int $parent  The ID of the parent item.
 * @param int $site_id The ID of the site.
 *
 * @return int|false The ID of the site if it exists, or false if it does not exist.
 */
function api_tree_site_exists(int $tree_id, int $parent, int $site_id) : int|false {
	$id = db_fetch_cell_prepared('SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND site_id = ?',
		[$tree_id, $parent, $site_id]);

	return $id > 0 ? $id : false;
}

/**
 * Given a tree, parent branch, and a host_id, will check host on that branch
 *
 * @param int $tree_id The ID of the tree to check.
 * @param int $parent  The ID of the parent under which to check for the host.
 * @param int $host_id The ID of the host to check for.
 *
 * @return int|false The ID of the host if it exists, or false if it does not.
 */
function api_tree_host_exists(int $tree_id, int $parent, int $host_id) : int|false {
	$id = db_fetch_cell_prepared('SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND host_id = ?',
		[$tree_id, $parent, $host_id]);

	return $id > 0 ? $id : false;
}

/**
 * Given a tree, parent branch, and a local_graph_id, will check graph on that branch
 *
 * @param int $tree_id        The ID of the tree to check.
 * @param int $parent         The parent ID within the tree.
 * @param int $local_graph_id The local graph ID to check for.
 *
 * @return int|false The ID of the graph if it exists, or false if it does not.
 */
function api_tree_graph_exists(int $tree_id, int $parent, int $local_graph_id) : int|false {
	$id = db_fetch_cell_prepared('SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND local_graph_id = ?',
		[$tree_id, $parent, $local_graph_id]);

	return $id > 0 ? $id : false;
}

/** Remove a tree selected by the tree owner, including report items targeting its root. */
function api_tree_delete_tree(int $tree_id) : bool {
	if ($tree_id <= 0 || !api_tree_acquire_write_lock($tree_id)) {
		return false;
	}

	$transaction = false;

	try {
		$transaction = db_begin_transaction();

		if (!$transaction ||
			!db_execute_prepared('DELETE FROM reports_items WHERE item_type = ? AND tree_id = ?', [REPORTS_ITEM_TREE, $tree_id]) ||
			!db_execute_prepared('DELETE FROM graph_tree_items WHERE graph_tree_id = ?', [$tree_id]) ||
			!db_execute_prepared('DELETE FROM graph_tree WHERE id = ?', [$tree_id]) ||
			!db_commit_transaction()) {
			return false;
		}

		$transaction = false;

		return true;
	} finally {
		if ($transaction) {
			db_rollback_transaction();
		}

		api_tree_release_write_lock($tree_id);
	}
}

/**
 * Given a tree and a branch/leaf, delete the node and it's content
 *
 * @param int        $tree_id The ID of the tree from which the node will be deleted.
 * @param int|string $node_id The ID of the node to be deleted.
 */
function api_tree_delete_node(int $tree_id, int|string $node_id) : void {
	input_validate_input_number($tree_id, 'tree_id');

	// Basic Error Checking - reject an out-of-range TreeID before is_tree_allowed(),
	// which caches into $_SESSION and hits the database.
	if ($tree_id <= 0) {
		cacti_log("ERROR: Invalid TreeID: '$tree_id', Function delete_node", false);

		return;
	}

	if (!is_tree_allowed($tree_id)) {
		cacti_log("SECURITY: User is not permitted to modify TreeID:'$tree_id', Function delete_node", false, 'AUTH');

		return;
	}

	if (empty($node_id)) {
		cacti_log("ERROR: Invalid NodeID: '$node_id', Function delete_node", false);

		return;
	}

	if (!api_tree_acquire_write_lock($tree_id)) {
		return;
	}

	$transaction = false;

	try {
		$data    = api_tree_parse_node_data($node_id);
		$leaf_id = (int) $data['leaf_id'];

		if ($leaf_id <= 0 || !db_begin_transaction()) {
			return;
		}

		$transaction = true;

		$item = db_fetch_row_prepared('SELECT parent, host_id, local_graph_id, site_id FROM graph_tree_items
			WHERE graph_tree_id = ? AND id = ?', [$tree_id, $leaf_id]);

		if (!is_array($item) || !$item) {
			return;
		}

		if (!$item['host_id'] && !$item['local_graph_id'] && !$item['site_id'] &&
			!api_tree_delete_node_content($tree_id, $leaf_id, false)) {
			return;
		}

		if (!db_execute_prepared('DELETE FROM reports_items
			WHERE item_type = ? AND tree_id = ? AND branch_id = ?',
			[REPORTS_ITEM_TREE, $tree_id, $leaf_id]) ||
			!db_execute_prepared('DELETE FROM graph_tree_items
			WHERE graph_tree_id = ? AND id = ?',
				[$tree_id, $leaf_id]) ||
			!api_tree_renumber_siblings($tree_id, (int) $item['parent'], 0, 0) ||
			!db_commit_transaction()) {
			return;
		}

		$transaction = false;
		set_config_option('time_last_change_branch', time());
		reset_tree_visible_branches();
	} finally {
		if ($transaction) {
			db_rollback_transaction();
		}

		api_tree_release_write_lock($tree_id);
	}
}

/**
 * Given a tree and a branch/leaf, remove all elements below it
 *
 * The tree is read once and the branches below the leaf are found in memory.
 * Their items, and the report items that select them, are then deleted in
 * batches inside one transaction, so a failed batch leaves the branch as it was.
 *
 * @param int  $tree_id      The ID of the tree from which the node content is to be deleted.
 * @param int  $leaf_id      The ID of the node whose content is to be deleted.
 * @param bool $update_cache Whether to record the branch change time for caching.
 *
 * @return bool False when the content could not be removed; it is then left as it was,
 *              unless the caller's own transaction goes on.
 */
function api_tree_delete_node_content(int $tree_id, int $leaf_id, bool $update_cache = true) : bool {
	$items = db_fetch_assoc_prepared('SELECT id, parent, host_id, local_graph_id
		FROM graph_tree_items
		WHERE graph_tree_id = ?',
		[$tree_id]);

	if (!is_array($items)) {
		return false;
	}

	$children = [];

	foreach ($items as $item) {
		$children[(int) $item['parent']][] = $item;
	}

	// Walk the branches below the leaf without recursion. Only branches are
	// walked, as device and graph items hold no content; the visited set keeps
	// a stored parent cycle from being walked forever.
	$pending = [$leaf_id];
	$visited = [$leaf_id => true];
	$parents = [];

	while (cacti_sizeof($pending)) {
		$parent = array_pop($pending);

		if (!isset($children[$parent])) {
			continue;
		}

		$parents[] = $parent;

		foreach ($children[$parent] as $child) {
			$id = (int) $child['id'];

			if ($child['host_id'] == 0 && $child['local_graph_id'] == 0 && !isset($visited[$id])) {
				$visited[$id] = true;
				$pending[]    = $id;
			}
		}
	}

	if (!cacti_sizeof($parents)) {
		return true;
	}

	// a caller that holds a transaction keeps it; otherwise the batches get their own
	$connection  = db_current_connection(false);
	$transaction = $connection instanceof PDO && !$connection->inTransaction() && db_begin_transaction();

	foreach (array_chunk($parents, 1000) as $chunk) {
		$in_sql = implode(',', array_fill(0, cacti_sizeof($chunk), '?'));

		// A report can select any descendant, including a device leaf.
		if (!db_execute_prepared('DELETE FROM reports_items
			WHERE item_type = ? AND tree_id = ?
			AND branch_id IN (SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND parent IN (' . $in_sql . '))',
			array_merge([REPORTS_ITEM_TREE, $tree_id, $tree_id], $chunk)) ||
			!db_execute_prepared('DELETE
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND parent IN (' . $in_sql . ')',
				array_merge([$tree_id], $chunk))) {
			if ($transaction) {
				db_rollback_transaction();
			}

			cacti_log(sprintf('ERROR: Unable to remove the content of Tree Branch %d in Tree %d', $leaf_id, $tree_id), false, 'TREE');

			return false;
		}
	}

	if ($transaction && !db_commit_transaction()) {
		cacti_log(sprintf('ERROR: Unable to remove the content of Tree Branch %d in Tree %d', $leaf_id, $tree_id), false, 'TREE');

		return false;
	}

	if ($update_cache) {
		/**
		 * Save the last time a tree branch was created/updated
		 * for Caching.
		 */
		set_config_option('time_last_change_branch', time());
		reset_tree_visible_branches();
	}

	return true;
}

/**
 * Reserve the requested one-based position after removing the moving node.
 * Position zero closes gaps without reserving a slot.
 */
function api_tree_renumber_siblings(int $tree_id, int $parent, int $leaf_id, int $new_position) : bool {
	$others = db_fetch_assoc_prepared('SELECT id, position
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND id != ?
		ORDER BY position ASC, id ASC',
		[$tree_id, $parent, $leaf_id]);

	if (!is_array($others)) {
		return false;
	}

	// A stale drop index can be past the new end of the list.
	if ($new_position > count($others) + 1 && !db_execute_prepared('UPDATE graph_tree_items
		SET position = ? WHERE graph_tree_id = ? AND id = ?', [count($others) + 1, $tree_id, $leaf_id])) {
		return false;
	}

	$position = 1;

	foreach ($others as $other) {
		if ($position === $new_position) {
			$position++;
		}

		if ((int) $other['position'] !== $position &&
			!db_execute_prepared('UPDATE graph_tree_items
				SET position = ?
				WHERE graph_tree_id = ?
				AND id = ?',
				[$position, $tree_id, $other['id']])) {
			return false;
		}

		$position++;
	}

	return true;
}

/**
 * Re-sort the children of a branch moved under a new parent when the branch
 * inherits its ordering, since the inherited ordering may have changed.
 * Inheriting descendants are re-sorted too, stopping at explicitly ordered
 * branches.
 *
 * @param int $tree_id The tree id
 * @param int $leaf_id The moved branch id
 */
function api_tree_sort_moved_subtree(int $tree_id, int $leaf_id) : bool {
	$sort_type = db_fetch_cell_prepared('SELECT sort_children_type
		FROM graph_tree_items
		WHERE id = ?
		AND graph_tree_id = ?',
		[$leaf_id, $tree_id]);

	if (!is_numeric($sort_type) || (int) $sort_type !== TREE_ORDERING_INHERIT) {
		return is_numeric($sort_type);
	}

	$first_child = db_fetch_cell_prepared('SELECT MIN(id)
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?',
		[$tree_id, $leaf_id]);

	if (is_numeric($first_child) && $first_child > 0) {
		return api_tree_sort_branch((int) $first_child, $tree_id, false, true);
	}

	return $first_child !== false;
}

/**
 * Moves a node to a new parent and position within a tree.
 *
 * @param int        $tree_id      The ID of the tree.
 * @param int|string $node_id      The ID of the node to move.
 * @param int|string $new_parent   The ID of the new parent node or '#' for the root.
 * @param int        $new_position The new position of the node within the new parent.
 */
function api_tree_move_node(int $tree_id, int|string $node_id, int|string $new_parent, int $new_position) : bool {
	input_validate_input_number($tree_id, 'tree_id');
	input_validate_input_number($new_position, 'new_position');

	if ($tree_id <= 0 || empty($node_id) || empty($new_parent) || $new_position < 0 || !api_tree_acquire_write_lock($tree_id)) {
		return false;
	}

	$transaction = false;

	try {
		$data   = api_tree_parse_node_data($node_id);
		$leaf   = (int) $data['leaf_id'];
		$parent = (int) api_tree_parse_node_data($new_parent)['leaf_id'];

		if ($leaf <= 0 || ($parent <= 0 && !in_array($new_parent, ['#', 'tbranch:0'], true)) || !api_tree_valid_parent($tree_id, $parent)) {
			return false;
		}

		$source = db_fetch_row_prepared('SELECT parent, title, local_graph_id, host_id, site_id FROM graph_tree_items
			WHERE graph_tree_id = ? AND id = ?',
			[$tree_id, $leaf]);

		if (!is_array($source) || !$source || api_tree_find_sibling($tree_id, $parent, $leaf,
			(string) $source['title'], $source['local_graph_id'], $source['host_id'], $source['site_id'])) {
			return false;
		}

		// An editor may have loaded the tree before another move. Follow the
		// current path to the root and stop on a missing or repeated ancestor.
		$seen = [$leaf => true];

		for ($ancestor = $parent; $ancestor > 0; $ancestor = (int) $row['parent']) {
			if (isset($seen[$ancestor])) {
				return false;
			}

			$seen[$ancestor] = true;
			$row             = db_fetch_row_prepared('SELECT parent FROM graph_tree_items
				WHERE graph_tree_id = ? AND id = ?',
				[$tree_id, $ancestor]);

			if (!is_array($row) || !$row) {
				return false;
			}
		}

		// jsTree reports the final zero-based index.
		$new_position++;

		$transaction = db_begin_transaction();

		if (!$transaction || !db_execute_prepared('UPDATE graph_tree_items
			SET parent = ?, position = ?
			WHERE graph_tree_id = ? AND id = ?',
			[$parent, $new_position, $tree_id, $leaf]) ||
			!api_tree_renumber_siblings($tree_id, $parent, $leaf, $new_position)) {
			return false;
		}

		if (!api_tree_sort_branch($data['leaf_id'], $tree_id, true, false)) {
			return false;
		}

		if ((int) $source['parent'] !== $parent) {
			if (!api_tree_renumber_siblings($tree_id, (int) $source['parent'], 0, 0) ||
				!api_tree_sort_moved_subtree($tree_id, $leaf)) {
				return false;
			}
		}

		if (!db_commit_transaction()) {
			return false;
		}

		$transaction = false;
		set_config_option('time_last_change_branch', time());
		reset_tree_visible_branches();

		return true;
	} finally {
		if ($transaction) {
			db_rollback_transaction();
		}

		api_tree_release_write_lock($tree_id);
	}
}

/**
 * Checks that a tree item may be placed under a new parent: the item belongs to
 * the tree, and the new parent is the tree root or an item of the same tree
 * whose ancestors are neither the item itself nor part of a parent cycle.
 *
 * @param int $tree_id   The ID of the tree.
 * @param int $leaf_id   The ID of the item being moved.
 * @param int $parent_id The ID of the new parent item, 0 for the tree root.
 *
 * @return bool True if the move keeps the tree a tree, false otherwise.
 */
function api_tree_move_allowed(int $tree_id, int $leaf_id, int $parent_id) : bool {
	if ($tree_id <= 0 || $leaf_id <= 0 || $parent_id < 0) {
		return false;
	}

	$leaf_tree = db_fetch_cell_prepared('SELECT graph_tree_id
		FROM graph_tree_items
		WHERE id = ?',
		[$leaf_id]);

	if ($leaf_tree != $tree_id) {
		return false;
	}

	$visited = [];

	while ($parent_id > 0) {
		if ($parent_id == $leaf_id || isset($visited[$parent_id])) {
			return false;
		}

		$visited[$parent_id] = true;

		$parent = db_fetch_cell_prepared('SELECT parent
			FROM graph_tree_items
			WHERE id = ?
			AND graph_tree_id = ?',
			[$parent_id, $tree_id]);

		if (!is_numeric($parent)) {
			return false;
		}

		$parent_id = (int) $parent;
	}

	return true;
}

/**
 * Given the node information parse into a branch, parent, host, graph array
 *
 * @param string $variable The variable containing the node data to be parsed. If the variable is '#', it is treated as a special case.
 *
 * @return array An associative array containing the parsed node data
 */
function api_tree_parse_node_data(string $variable) : array {
	// Initialize some variables
	$leaf_id   = 0;
	$graph_id  = 0;
	$host_id   = 0;
	$site_id   = 0;

	if ($variable !== '#') {
		// Process the 'id' variable
		$ndata   = explode('_', $variable);

		if (cacti_sizeof($ndata)) {
			foreach ($ndata as $data) {
				[$type, $tid] = explode(':', $data);

				// watch out for monkey business
				input_validate_input_number($tid, 'tid');

				switch ($type) {
					case 'tbranch':
						$leaf_id  = $tid;

						break;
					case 'tgraph':
						$graph_id = $tid;

						break;
					case 'thost':
						$host_id  = $tid;

						break;
					case 'tsite':
						$site_id  = $tid;

						break;
				}
			}
		}
	}

	if ($leaf_id > 0) {
		$parent = db_fetch_cell_prepared('SELECT parent
			FROM graph_tree_items
			WHERE id = ?',
			[$leaf_id]);
	} else {
		$parent = '0';
	}

	return ['leaf_id' => $leaf_id, 'graph' => $graph_id, 'host' => $host_id, 'site' => $site_id, 'parent' => $parent];
}

/**
 * Renames a node in a tree.
 *
 * @param int         $tree_id The ID of the tree.
 * @param string|null $node_id The ID of the node to rename. Defaults to an empty string.
 * @param string      $title   The new title for the node. Defaults to an empty string.
 */
function api_tree_rename_node(int $tree_id, string|null $node_id = '', string $title = '') : void {
	input_validate_input_number($tree_id, 'tree_id');

	// Basic Error Checking - reject an out-of-range TreeID before is_tree_allowed(),
	// which caches into $_SESSION and hits the database.
	if ($tree_id <= 0) {
		cacti_log("ERROR: Invalid TreeID: '" . $tree_id . "', Function rename_node", false);

		header('Content-Type: application/json; charset=utf-8');
		print json_encode(['id' => $node_id, 'result' => false]);

		return;
	}

	if (!is_tree_allowed($tree_id)) {
		cacti_log("SECURITY: User is not permitted to modify TreeID:'$tree_id', Function rename_node", false, 'AUTH');

		return;
	}

	if (empty($node_id)) {
		cacti_log("ERROR: Invalid NodeID: '" . $node_id . "', Function rename_node", false);

		header('Content-Type: application/json; charset=utf-8');
		print json_encode(['id' => $node_id, 'result' => 'false']);

		return;
	}

	header('Content-Type: application/json; charset=utf-8');

	if (!str_contains($node_id, ':') || !api_tree_acquire_write_lock($tree_id)) {
		print json_encode(['id' => $node_id, 'result' => 'false', 'text' => '']);

		return;
	}

	try {
		$leaf = (int) api_tree_parse_node_data($node_id)['leaf_id'];
		$row  = db_fetch_row_prepared('SELECT parent, title FROM graph_tree_items
			WHERE graph_tree_id = ? AND id = ?
			AND host_id = 0 AND local_graph_id = 0 AND site_id = 0',
			[$tree_id, $leaf]);

		if (!is_array($row) || !$row || trim($title) === '' || api_tree_find_sibling($tree_id, $row['parent'], $leaf, $title) ||
			!db_execute_prepared('UPDATE graph_tree_items SET title = ?
				WHERE graph_tree_id = ? AND id = ?', [$title, $tree_id, $leaf])) {
			print json_encode(['id' => $node_id, 'result' => 'false', 'text' => $row['title'] ?? '']);

			return;
		}

		api_tree_sort_branch($leaf, $tree_id, true, false);
		set_config_option('time_last_change_branch', time());
		reset_tree_visible_branches();
		print json_encode(['id' => $node_id, 'result' => 'true']);
	} finally {
		api_tree_release_write_lock($tree_id);
	}
}

/**
 * Given the tree and the parent node information return tree elements
 *
 * @param mixed $tree_id The ID of the tree to retrieve. Can be null.
 * @param int   $parent  The parent node ID. Defaults to 0. If -1, it indicates the root node.
 */
function api_tree_get_main(mixed $tree_id, int $parent = 0) : void {
	if (!is_view_allowed('show_tree')) {
		return;
	}

	if ($tree_id > 0 && !is_tree_allowed((int) $tree_id)) {
		return;
	}

	// branch expansion requests must not reach the content of an unpublished tree either
	$name = '';

	if ($tree_id > 0) {
		$name = db_fetch_cell_prepared("SELECT name
			FROM graph_tree
			WHERE id = ?
			AND enabled = 'on'",
			[$tree_id]);

		if ($name === false || $name === null || $name === '') {
			return;
		}
	}

	$is_root = false;

	if ($parent == -1) {
		$parent  = 0;
		$is_root = true;

		if ($tree_id > 0) {
			print "<ul><li class='jstree-closed' id='tree_anchor-$tree_id' data-jstree='{ \"type\" : \"tree\" }'><a href='" . htmle('graph_view.php?action=tree&node=tree_anchor-' . $tree_id) . "'>" . htmle($name) . "</a>\n";

			$hierarchy = draw_dhtml_tree_level_graphing($tree_id, $parent);

			if (cacti_sizeof($hierarchy)) {
				foreach ($hierarchy as $h) {
					print $h;
				}
			}
		} else {
			$hierarchy = draw_dhtml_tree_level_graphing($tree_id, $parent);

			if (cacti_sizeof($hierarchy)) {
				foreach ($hierarchy as $h) {
					print $h;
				}
			}
		}
	} else {
		$hierarchy = draw_dhtml_tree_level_graphing($tree_id, $parent);

		if (cacti_sizeof($hierarchy)) {
			foreach ($hierarchy as $h) {
				print $h;
			}
		}
	}

	if ($is_root) {
		print "</li></ul>\n";
	}
}

/**
 * Given the tree and the node information return tree elements
 *
 * @param int    $tree_id The ID of the tree.
 * @param string $node_id The ID of the node. If the node ID is '#', the top-level hierarchy is fetched.
 * @param bool   $editing Whether the tree is being edited. Default is false.
 */
function api_tree_get_node(int $tree_id, string $node_id, bool $editing = false) : void {
	if ($node_id == '#') {
		$hierarchy = draw_dhtml_tree_level($tree_id, 0, $editing);
	} else {
		$data  = api_tree_parse_node_data($node_id);
		$id    = $data['leaf_id'];

		input_validate_input_number($id, 'id');
		$hierarchy = draw_dhtml_tree_level($tree_id, $id, $editing);
	}

	if (cacti_sizeof($hierarchy)) {
		foreach ($hierarchy as $h) {
			print $h;
		}
	}
}

/**
 * api_tree_acquire_write_lock - serialize writes to one tree on this database. The
 * lock is owned by the database connection, so it cannot outlive a worker that dies.
 *
 * @param int $tree_id The ID of the tree to lock.
 *
 * @return bool True if the lock was acquired within 10 seconds.
 */
function api_tree_acquire_write_lock(int $tree_id) : bool {
	return db_fetch_cell_prepared("SELECT GET_LOCK(CONCAT('cacti.tree.', SHA1(CONCAT(DATABASE(), ':', ?))), 10)", [$tree_id]) == 1;
}

/**
 * api_tree_release_write_lock - release a lock taken by api_tree_acquire_write_lock().
 *
 * @param int $tree_id The ID of the tree to unlock.
 *
 * @return void
 */
function api_tree_release_write_lock(int $tree_id) : void {
	db_fetch_cell_prepared("SELECT RELEASE_LOCK(CONCAT('cacti.tree.', SHA1(CONCAT(DATABASE(), ':', ?))))", [$tree_id]);
}

/**
 * api_tree_valid_parent - check that a parent can hold new tree items. The root (0)
 * is valid only for an existing tree, and any other parent must be a header in it.
 *
 * @param int $tree_id The ID of the tree.
 * @param int $parent  The ID of the parent tree item, or 0 for the root.
 *
 * @return bool True if items may be added under the parent.
 */
function api_tree_valid_parent(int $tree_id, int $parent) : bool {
	if ($parent == 0) {
		return db_fetch_cell_prepared('SELECT id
			FROM graph_tree
			WHERE id = ?',
			[$tree_id]) > 0;
	}

	return db_fetch_cell_prepared('SELECT gti.id
		FROM graph_tree_items AS gti
		INNER JOIN graph_tree AS gt
		ON gt.id = gti.graph_tree_id
		WHERE gti.id = ?
		AND gti.graph_tree_id = ?
		AND gti.local_graph_id = 0
		AND gti.host_id = 0
		AND gti.site_id = 0',
		[$parent, $tree_id]) > 0;
}

/**
 * Saves the tree object and then resorts the tree
 *
 * @param int    $id                  The ID of the tree item.
 * @param int    $tree_id             The ID of the tree.
 * @param int    $type                The type of the tree item.
 * @param int    $parent_tree_item_id The ID of the parent tree item.
 * @param string $title               The title of the tree item.
 * @param int    $local_graph_id      The ID of the local graph.
 * @param int    $host_id             The ID of the host.
 * @param int    $site_id             The ID of the site.
 * @param int    $host_grouping_type  The type of host grouping.
 * @param int    $sort_children_type  The type of sorting for children.
 * @param bool   $propagate_changes   Whether to propagate changes.
 *
 * @return int|false The ID of the saved tree item, the ID of the matching item when a new item
 *                   already exists under the parent, or false if the save fails or the parent
 *                   is not a header of the tree.
 */
function api_tree_item_save(int $id, int $tree_id, int $type, int $parent_tree_item_id, string $title, int $local_graph_id,
int $host_id, int $site_id, int $host_grouping_type, int $sort_children_type, bool $propagate_changes) : int|false {
	input_validate_input_number($tree_id, 'tree_id');
	input_validate_input_number($parent_tree_item_id, 'parent_tree_item_id');

	if (!api_tree_acquire_write_lock($tree_id)) {
		return false;
	}

	$tree_item_id = 0;

	try {
		if (!api_tree_valid_parent($tree_id, $parent_tree_item_id)) {
			return false;
		}

		/**
		 * A new item that already exists under this parent returns the existing id,
		 * so concurrent or repeated automation passes converge on one tree item.
		 */
		$exists = api_tree_find_sibling($tree_id, $parent_tree_item_id, $id, $title, $local_graph_id, $host_id, $site_id);

		if ($exists) {
			return empty($id) ? (int) $exists : false;
		}

		$save['id']                 = $id;
		$save['graph_tree_id']      = $tree_id;
		$save['title']              = form_input_validate($title, 'title', '', ($type == TREE_ITEM_TYPE_HEADER ? false : true), 3);
		$save['parent']             = $parent_tree_item_id;
		$save['local_graph_id']     = form_input_validate($local_graph_id, 'local_graph_id', '', true, 3);
		$save['host_id']            = form_input_validate($host_id, 'host_id', '', true, 3);
		$save['site_id']            = form_input_validate($site_id, 'site_id', '^[-0-9]+$', true, 3);
		$save['host_grouping_type'] = form_input_validate($host_grouping_type, 'host_grouping_type', '', true, 3);
		$save['sort_children_type'] = form_input_validate($sort_children_type, 'sort_children_type', '', true, 3);

		if (!is_error_message()) {
			$tree_item_id = (int) sql_save($save, 'graph_tree_items');

			if ($tree_item_id) {
				raise_message(1);

				// Sorted under the tree's write lock, so concurrent saves cannot interleave positions.
				api_tree_sort_branch($tree_item_id, $tree_id, true, false);
			} else {
				raise_message(2);
			}

			if (empty($save['id'])) {
				/**
				 * Save the last time a tree branch was created/updated
				 * for Caching.
				 */
				set_config_option('time_last_change_branch', time());
			}

			// an edit can change the parent, device, site or graph of the item
			reset_tree_visible_branches();
		}
	} finally {
		api_tree_release_write_lock($tree_id);
	}

	return $tree_item_id > 0 ? $tree_item_id : false;
}

/**
 * Retrieves the type of a tree item based on its ID.
 *
 * @param int $tree_item_id The ID of the tree item to check.
 *
 * @return string The type of the tree item.
 */
function api_tree_get_item_type(int $tree_item_id) : string {
	$tree_item = db_fetch_row_prepared('SELECT title, local_graph_id, site_id, host_id
		FROM graph_tree_items
		WHERE id = ?',
		[$tree_item_id]);

	if (!cacti_sizeof($tree_item)) {
		return '';
	}

	if ($tree_item['local_graph_id'] > 0) {
		return 'graph';
	}

	if ($tree_item['site_id'] > 0) {
		return 'site';
	}

	if ($tree_item['host_id'] > 0) {
		return 'host';
	}

	if ($tree_item['title'] != '') {
		return 'header';
	}

	return '';
}

/**
 * Callback to naturally sort an array
 * This function is used to sort graphs and trees.
 *
 * @deprecated
 *
 * @param array $a The first graph data array to compare.
 * @param array $b The second graph data array to compare.
 *
 * @return int Returns < 0 if $a is less than $b; > 0 if $a is greater than $b, and 0 if they are equal.
 */
function naturally_sort_graphs(array $a, array $b) : int {
	return strnatcasecmp($a['title_cache'], $b['title_cache']);
}

/**
 * Determine the ordering of any elements owning leaf
 * This function is to assist with ordering tree items
 *
 * @param int $leaf_id The ID of the leaf node for which to retrieve the branch ordering type.
 *
 * @return int The branch ordering type. Returns 1 if the leaf node is not found.
 */
function api_tree_get_branch_ordering(int $leaf_id) : int {
	$visited = [];

	while (true) {
		$leaf = db_fetch_row_prepared('SELECT sort_children_type, parent, graph_tree_id FROM graph_tree_items WHERE id = ?', [$leaf_id]);

		if (!cacti_sizeof($leaf)) {
			return 1;
		}

		if ($leaf['sort_children_type'] != 0) {
			return (int) $leaf['sort_children_type'];
		}

		$visited[$leaf_id] = true;
		$leaf_id           = (int) $leaf['parent'];

		// inherit from the tree at the root, or when the parents loop
		if ($leaf_id <= 0 || isset($visited[$leaf_id])) {
			return (int) db_fetch_cell_prepared('SELECT sort_type FROM graph_tree WHERE id = ?', [$leaf['graph_tree_id']]);
		}
	}
}

/**
 * Determine the name of a branch leaf
 * This function is to assist with editing trees
 *
 * @param int $tree_id The ID of the tree.
 * @param int $leaf_id The ID of the leaf within the tree.
 *
 * @return string The title of the branch.
 */
function api_tree_get_branch_name(int $tree_id, int $leaf_id) : string {
	return db_fetch_cell_prepared('SELECT title FROM graph_tree_items WHERE graph_tree_id = ? AND id = ?', [$tree_id, $leaf_id]);
}

/**
 * Given a tree, parent, and title return the leaf_id
 *
 * @param int    $tree_id The ID of the tree.
 * @param int    $parent  The parent ID within the tree.
 * @param string $title   The title of the branch.
 *
 * @return int|null The ID of the branch if found, or null if not found.
 */
function api_tree_get_branch_id(int $tree_id, int $parent, string $title) : int|null {
	return db_fetch_cell_prepared('SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? AND title = ?', [$tree_id, $parent, $title]);
}

/**
 * Recursively sort child branches that inherit their ordering from the parent
 *
 * @param array $inherit_ids The branch ids whose children inherit the ordering
 * @param int   $tree_id     The tree id
 * @param int   $sort_style  The resolved sort style to apply
 */
function api_tree_sort_inheriting_children(array $inherit_ids, int $tree_id, int $sort_style) : bool {
	if (!cacti_sizeof($inherit_ids)) {
		return true;
	}

	$first_children = db_fetch_assoc_prepared('SELECT parent, MIN(id) AS first_child
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent IN (' . implode(', ', array_map(intval(...), $inherit_ids)) . ')
		GROUP BY parent',
		[$tree_id]);

	if (!is_array($first_children)) {
		return false;
	}

	foreach ($first_children as $fc) {
		if (!empty($fc['first_child']) && !api_tree_sort_branch((int) $fc['first_child'], $tree_id, false, true, $sort_style)) {
			return false;
		}
	}

	return true;
}

/**
 * Sort a fetched category of tree items, optionally recurse into inheriting
 * child branches, and record changed positions for batched updates
 *
 * @param mixed  $rows          The rows fetched for one category of tree items
 * @param string $label_field   The column holding the sort label
 * @param int    $sort_style    The resolved sort style
 * @param int    $tree_id       The tree id
 * @param bool   $recurse       Whether to sort inheriting child branches
 * @param int    $sequence      The running position counter
 * @param array  $updates       The id => position map of changed positions
 * @param bool   $check_inherit Whether rows can have inheriting children
 */
function api_tree_sort_rows(mixed $rows, string $label_field, int $sort_style, int $tree_id, bool $recurse, int &$sequence, array &$updates, bool $check_inherit = false) : bool {
	if (!cacti_sizeof($rows)) {
		return is_array($rows);
	}

	$sort_array        = [];
	$current_positions = [];
	$inherit_ids       = [];

	foreach ($rows as $row) {
		$row_id                     = (int) $row['id'];
		$sort_array[$row_id]        = $row[$label_field];
		$current_positions[$row_id] = (int) $row['position'];

		if ($check_inherit && $recurse && ($row['sort_children_type'] ?? null) == TREE_ORDERING_INHERIT) {
			$inherit_ids[] = $row_id;
		}
	}

	// TREE_ORDERING_ALPHABETIC is already ordered by the SQL ORDER BY clause.
	if ($sort_style === TREE_ORDERING_NUMERIC) {
		asort($sort_array, SORT_NUMERIC);
	} elseif ($sort_style === TREE_ORDERING_NATURAL) {
		asort($sort_array, SORT_NATURAL | SORT_FLAG_CASE);
	}

	if ($check_inherit && $recurse && !api_tree_sort_inheriting_children($inherit_ids, $tree_id, $sort_style)) {
		return false;
	}

	foreach (array_keys($sort_array) as $id) {
		if (($current_positions[$id] ?? null) !== $sequence) {
			$updates[(int) $id] = $sequence;
		}

		$sequence++;
	}

	return true;
}

/**
 * Sorts a branch based upon sorting rules.
 * The sorting order is as follows: Tree Branches, Sites, Devices, Graphs.
 *
 * @param int|string $leaf_id    The ID of the leaf or a string representing the node data.
 * @param int        $tree_id    The ID of the tree. Default is 0.
 * @param bool       $lock       Whether to lock the tree during sorting. Default is true.
 * @param bool       $recurse    Whether to sort child branches that inherit the ordering. Default is true.
 * @param int|null   $sort_style The sort style to apply, or null to resolve it from the branch or tree.
 */
function api_tree_sort_branch(int|string $leaf_id, int $tree_id = 0, bool $lock = true, bool $recurse = true, ?int $sort_style = null) : bool {
	if ($lock) {
		// api_tree_get_lock('tree-lock', 10);
	}

	// Automatic ordering groups branches, sites, devices and graphs.
	$sequence = 1;
	$updates  = [];

	if (!is_numeric($leaf_id)) {
		$data     = api_tree_parse_node_data($leaf_id);
		$leaf_id  = $data['leaf_id'];
	}

	if ($leaf_id > 0) {
		$pdata   = db_fetch_row_prepared('SELECT parent, graph_tree_id
			FROM graph_tree_items
			WHERE id = ?',
			[$leaf_id]);

		if (!is_array($pdata)) {
			cacti_log('Error Sorting Tree');

			return false;
		}

		if (!cacti_sizeof($pdata)) {
			return false;
		}

		$parent  = $pdata['parent'];
		$tree_id = $pdata['graph_tree_id'];
	} elseif ($tree_id > 0) {
		$parent        = 0;
	} else {
		cacti_log('Error Sorting Tree');

		return false;
	}

	if ($sort_style === null) {
		if ($parent > 0) {
			$sort_style = api_tree_get_branch_ordering((int) $parent);
		} else {
			$sort_style = db_fetch_cell_prepared('SELECT sort_type
				FROM graph_tree
				WHERE id = ?',
				[$tree_id]);
		}
	}

	$sort_style = (int) $sort_style;
	$tree_id    = (int) $tree_id;
	$is_alpha   = ($sort_style === TREE_ORDERING_ALPHABETIC);

	/**
	 * Sorting an inheriting branch sorts its children through this function
	 * again. A parent already being sorted further up the same walk means a
	 * stored parent cycle, which would otherwise recurse forever.
	 */
	static $sorting = [];

	$sort_key = $tree_id . ':' . $parent;

	if (isset($sorting[$sort_key])) {
		return true;
	}

	$sorting[$sort_key] = true;

	try {
		// Manual positions span all item types in a single jsTree list.
		if ($sort_style === TREE_ORDERING_NONE) {
			return api_tree_renumber_siblings($tree_id, (int) $parent, 0, 0);
		}

		$rows = db_fetch_assoc_prepared('SELECT id, title, position, sort_children_type
			FROM graph_tree_items AS gti
			WHERE parent = ?
			AND graph_tree_id = ?
			AND local_graph_id = 0
			AND host_id = 0
			AND site_id = 0 ' . ($is_alpha ? 'ORDER BY title' : 'ORDER BY position'),
			[$parent, $tree_id]);

		if (!api_tree_sort_rows($rows, 'title', $sort_style, $tree_id, $recurse, $sequence, $updates, true)) {
			return false;
		}

		$rows = db_fetch_assoc_prepared('SELECT s.name, gti.id, gti.position, gti.sort_children_type
			FROM graph_tree_items AS gti
			INNER JOIN sites AS s
			ON s.id = gti.site_id
			WHERE parent = ?
			AND graph_tree_id = ?
			AND local_graph_id = 0
			AND site_id > 0 ' . ($is_alpha ? 'ORDER BY s.name' : 'ORDER BY position'),
			[$parent, $tree_id]);

		if (!api_tree_sort_rows($rows, 'name', $sort_style, $tree_id, $recurse, $sequence, $updates, true)) {
			return false;
		}

		$rows = db_fetch_assoc_prepared('SELECT h.description, gti.id, gti.position
			FROM graph_tree_items AS gti
			INNER JOIN host AS h
			ON h.id=gti.host_id
			WHERE parent = ?
			AND graph_tree_id = ?
			AND host_id > 0 ' . ($is_alpha ? 'ORDER BY h.description' : 'ORDER BY position'),
			[$parent, $tree_id]);

		if (!api_tree_sort_rows($rows, 'description', $sort_style, $tree_id, $recurse, $sequence, $updates, false)) {
			return false;
		}

		$rows = db_fetch_assoc_prepared('SELECT gtg.title_cache, gti.id, gti.position
			FROM graph_tree_items AS gti
			INNER JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id=gti.local_graph_id
			WHERE parent = ?
			AND graph_tree_id = ?
			AND gti.local_graph_id > 0 ' . ($is_alpha ? 'ORDER BY gtg.title_cache' : 'ORDER BY position'),
			[$parent, $tree_id]);

		if (!api_tree_sort_rows($rows, 'title_cache', $sort_style, $tree_id, $recurse, $sequence, $updates, false)) {
			return false;
		}

		foreach (array_chunk($updates, 500, true) as $chunk) {
			$case_sql = '';
			$params   = [];
			$ids      = [];

			foreach ($chunk as $item_id => $pos) {
				$case_sql .= ' WHEN ? THEN ?';
				$params[]  = (int) $item_id;
				$params[]  = (int) $pos;
				$ids[]     = (int) $item_id;
			}

			$in_sql = implode(', ', array_fill(0, count($ids), '?'));

			if (!db_execute_prepared('UPDATE graph_tree_items
				SET position = CASE id' . $case_sql . ' END
				WHERE id IN (' . $in_sql . ')',
				array_merge($params, $ids))) {
				return false;
			}
		}
	} finally {
		unset($sorting[$sort_key]);
	}

	if ($lock) {
		// api_tree_release_lock('tree-lock');
	}

	return true;
}

/**
 * Retrieves the maximum sequence number from the graph_tree table.
 *
 * @return int The maximum sequence number, or 0 if no sequences are found.
 */
function api_tree_get_max_sequence() : int {
	$max_seq = db_fetch_cell('SELECT MAX(sequence) FROM graph_tree');

	if ($max_seq == null) {
		return 0;
	}

	return $max_seq;
}
