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

$guest_account = true;

include('./include/auth.php');
include_once('./lib/html_tree.php');
include_once('./lib/html_graph.php');
include_once('./lib/api_tree.php');
include_once('./lib/graphs.php');
include_once('./lib/reports.php');
include_once('./lib/timespan_settings.php');

/* set the default graph action */
set_default_graph_action();

/* perform spikekill action */
html_spikekill_actions();

/* process tree settings */
process_tree_settings();

/* setup realtime defaults if they are not set */
initialize_realtime_step_and_window();

/**
 * Retrieves a list of tree branches that match a search string and returns them as a JSON object
 * to the page for filtering the tree list by matching branch object. Used as part of Cacti's
 * graph view functionality.
 *
 * @return void No value is returned.
 */
function get_matching_nodes() {
	$str = get_nfilter_request_var('str');
	$str = is_string($str) ? $str : '';

	header('Content-Type: application/json; charset=utf-8');

	// the tree filter only searches from three characters on, and only for a user who may use the tree
	if (strlen($str) < 3 || !is_view_allowed('show_tree')) {
		print json_encode(array());

		return;
	}

	$filter = '%' . $str . '%';

	// the tree navigation lists no tree that is not published, for any user, so nothing in one matches
	$matching = db_fetch_assoc_prepared("SELECT gti.id, gti.parent, gti.graph_tree_id, gti.local_graph_id, gti.host_id, gti.site_id,
		(gti.title LIKE ?) AS title_match, (site.id > 0) AS site_match
		FROM graph_tree_items AS gti
		INNER JOIN graph_tree AS gt
		ON gt.id = gti.graph_tree_id
		AND gt.enabled = 'on'
		LEFT JOIN host AS h
		ON h.id = gti.host_id
		LEFT JOIN (
			SELECT DISTINCT site_id
			FROM host
			WHERE description LIKE ?
			OR hostname LIKE ?
		) AS h2
		ON h2.site_id = gti.site_id
		LEFT JOIN (
			SELECT local_graph_id
			FROM graph_templates_graph
			WHERE local_graph_id > 0
			AND title_cache LIKE ?
		) AS gtg
		ON gtg.local_graph_id = gti.local_graph_id
		LEFT JOIN (
			SELECT id
			FROM sites
			WHERE name LIKE ?
		) AS site
		ON site.id = gti.site_id
		WHERE (gti.title LIKE ?)
		OR (h.description LIKE ? AND (gti.host_id > 0 OR gti.site_id > 0))
		OR (h.hostname LIKE ? AND (gti.host_id > 0 OR gti.site_id > 0))
		OR (h2.site_id > 0)
		OR (gtg.local_graph_id > 0)
		OR (site.id > 0)",
		array($filter, $filter, $filter, $filter, $filter, $filter, $filter, $filter));

	$allowed = array();

	foreach ($matching as $row) {
		$tree_id = (int) $row['graph_tree_id'];

		if (!isset($allowed[$tree_id])) {
			$allowed[$tree_id] = is_tree_allowed($tree_id);
		}
	}

	// a match in a tree the user may not view does not count
	foreach ($matching as $index => $row) {
		if (!$allowed[(int) $row['graph_tree_id']]) {
			unset($matching[$index]);
		}
	}

	$allowed = array_keys(array_filter($allowed));

	if (!cacti_sizeof($matching) || !cacti_sizeof($allowed)) {
		print json_encode(array());

		return;
	}

	// one read of the allowed trees' parent links replaces a query per ancestor
	$items = db_fetch_assoc_prepared('SELECT id, parent, graph_tree_id, local_graph_id, host_id, site_id
		FROM graph_tree_items
		WHERE graph_tree_id IN (' . implode(',', array_fill(0, cacti_sizeof($allowed), '?')) . ')',
		$allowed);

	// a device, site or branch the tree hides from the user does not match either
	$matching = get_matching_nodes_visible($matching, $items, $filter);

	$parents = array();

	foreach ($items as $item) {
		$parents[(int) $item['graph_tree_id']][(int) $item['id']] = (int) $item['parent'];
	}

	/**
	 * A matched graph only opens its branch when the user may view the graph.
	 * This is the check is_graph_allowed() makes, run once for all matched
	 * graphs of the allowed trees instead of once per graph, and skipped for
	 * simple graph permissions as is_tree_branch_empty() does.
	 */
	$graphs = array();

	foreach ($matching as $row) {
		if ($row['local_graph_id'] > 0 && isset($parents[(int) $row['graph_tree_id']])) {
			$graphs[(int) $row['local_graph_id']] = false;
		}
	}

	if (cacti_sizeof($graphs)) {
		if (get_simple_graph_perms($_SESSION['sess_user_id'] ?? 0)) {
			$graphs = array_fill_keys(array_keys($graphs), true);
		} else {
			foreach (array_chunk(array_keys($graphs), 1000) as $chunk) {
				foreach (get_allowed_graphs('gl.id IN(' . implode(',', $chunk) . ')', '') as $graph) {
					$graphs[(int) $graph['local_graph_id']] = true;
				}
			}
		}
	}

	/**
	 * Cache whether a branch connects to its tree root, so every parent link is
	 * followed once and every node is emitted once. A path that loops, leaves
	 * the tree, or ends at a missing item is dropped.
	 */
	$valid       = array();
	$seen        = array();
	$final_array = array();

	foreach ($matching as $row) {
		$tree_id = (int) $row['graph_tree_id'];
		$branch  = (int) $row['parent'];

		if (!isset($parents[$tree_id]) || isset($seen[$tree_id][$branch])) {
			continue;
		}

		if ($row['local_graph_id'] > 0 && !$graphs[(int) $row['local_graph_id']]) {
			continue;
		}

		$seen[$tree_id][$branch] = true;
		$chain                   = array();
		$visited                 = array();
		$current                 = $branch;

		while ($current != 0 && !isset($valid[$tree_id][$current])) {
			if (isset($visited[$current]) || !isset($parents[$tree_id][$current])) {
				$current = -1;

				break;
			}

			$visited[$current] = true;
			$chain[]           = $current;
			$current           = $parents[$tree_id][$current];
		}

		$connected = $current == 0 || ($current != -1 && $valid[$tree_id][$current]);
		$anchor    = 'tree_anchor-' . $tree_id;

		if ($connected) {
			$final_array[$anchor][$anchor] = 1;
		}

		// cached ancestors are already in the result; add the new suffix with
		// every parent ahead of the children it opens
		for ($i = cacti_sizeof($chain) - 1; $i >= 0; $i--) {
			$valid[$tree_id][$chain[$i]] = $connected;

			if ($connected) {
				$final_array[$anchor]['tbranch-' . $chain[$i]] = 1;
			}
		}
	}

	$fa = array();

	foreach ($final_array as $matches) {
		foreach ($matches as $branch => $dnc) {
			$fa[] = $branch;
		}
	}

	print json_encode($fa);
}

/**
 * Drops the tree search matches the tree navigation hides from the user: Devices the user may
 * not view, branches that hold nothing the user may view, Sites below such branches and Sites
 * matched only through Devices the user may not view. get_matching_nodes() checks the matched
 * Graphs. The permissions are read once per search, and the content of nested branches is
 * looked at once however many of them match. Used as part of Cacti's graph view functionality.
 *
 * @param array  $matching The matched items of the trees the user may view.
 * @param array  $items    Every item of those trees.
 * @param string $filter   The LIKE pattern searched for.
 *
 * @return array The matches the user may see.
 */
function get_matching_nodes_visible($matching, $items, $filter) {
	$user_id = $_SESSION['sess_user_id'] ?? 0;

	// without authentication, or for a user who may view every Graph and Device, the tree hides nothing
	if (read_config_option('auth_method') == 0 || (get_simple_graph_perms($user_id) && get_simple_device_perms($user_id))) {
		return $matching;
	}

	$parents  = array();
	$children = array();

	foreach ($items as $item) {
		$parents[(int) $item['id']]        = (int) $item['parent'];
		$children[(int) $item['parent']][] = $item;
	}

	// matched branches, and the branches holding matched Sites, are shown only when they hold something
	$needed = array();
	$hosts  = array();
	$sites  = array();

	foreach ($matching as $row) {
		if ($row['local_graph_id'] > 0) {
			continue;
		} elseif ($row['host_id'] > 0) {
			$hosts[(int) $row['host_id']] = false;
		} elseif ($row['site_id'] > 0) {
			$needed[(int) $row['parent']] = true;

			if (!$row['title_match'] && !$row['site_match']) {
				$sites[(int) $row['site_id']] = false;
			}
		} else {
			$needed[(int) $row['id']] = true;
		}
	}

	unset($needed[0]);

	// every item below those branches, collected once however the branches nest
	$below = array();
	$stack = array_keys($needed);

	while (cacti_sizeof($stack)) {
		foreach ($children[array_pop($stack)] ?? array() as $child) {
			if (!isset($below[(int) $child['id']])) {
				$below[(int) $child['id']] = $child;
				$stack[]                   = (int) $child['id'];
			}
		}
	}

	$graphs       = array();
	$filled_sites = array();

	foreach ($below as $item) {
		if ($item['local_graph_id'] > 0) {
			$graphs[(int) $item['local_graph_id']] = false;
		} elseif ($item['host_id'] > 0) {
			$hosts[(int) $item['host_id']] = false;
		}

		if ($item['site_id'] > 0) {
			$filled_sites[(int) $item['site_id']] = false;
		}
	}

	// one permission query per thousand Graphs, Devices or Sites, as for the matched Graphs
	if (get_simple_graph_perms($user_id)) {
		$graphs = array_fill_keys(array_keys($graphs), true);
	} else {
		foreach (array_chunk(array_keys($graphs), 1000) as $chunk) {
			foreach (get_allowed_graphs('gl.id IN(' . implode(',', $chunk) . ')', '') as $graph) {
				$graphs[(int) $graph['local_graph_id']] = true;
			}
		}
	}

	foreach (array_chunk(array_keys($hosts), 1000) as $chunk) {
		foreach (get_allowed_devices('h.id IN(' . implode(',', $chunk) . ')', '') as $host) {
			$hosts[(int) $host['id']] = true;
		}
	}

	foreach (array_chunk(array_keys($filled_sites), 1000) as $chunk) {
		foreach (get_allowed_devices('h.site_id IN(' . implode(',', $chunk) . ')', '') as $host) {
			$filled_sites[(int) $host['site_id']] = true;
		}
	}

	// a Site matched only through its Devices needs a matching Device the user may view
	foreach (array_chunk(array_keys($sites), 1000) as $chunk) {
		$sql_where = 'h.site_id IN(' . implode(',', $chunk) . ') AND (h.description LIKE ' . db_qstr($filter) . ' OR h.hostname LIKE ' . db_qstr($filter) . ')';

		foreach (get_allowed_devices($sql_where, '') as $host) {
			$sites[(int) $host['site_id']] = true;
		}
	}

	/**
	 * Mark every branch above something the user may view. A branch is marked
	 * once, so each walk up ends at the first marked branch, also in a parent
	 * cycle. As in is_tree_branch_empty(), the Devices of a Site in a branch
	 * count as well as the Device items of the branch.
	 */
	$filled = array();

	foreach ($below as $item) {
		$branch  = (int) $item['parent'];
		$content = ($item['local_graph_id'] > 0 && $graphs[(int) $item['local_graph_id']]) ||
			($item['host_id'] > 0 && $hosts[(int) $item['host_id']]) ||
			($item['site_id'] > 0 && $filled_sites[(int) $item['site_id']]);

		while ($content && $branch != 0 && !isset($filled[$branch])) {
			$filled[$branch] = true;
			$branch          = $parents[$branch] ?? 0;
		}
	}

	foreach ($matching as $index => $row) {
		if ($row['local_graph_id'] > 0) {
			continue;
		} elseif ($row['host_id'] > 0) {
			$visible = $hosts[(int) $row['host_id']];
		} elseif ($row['site_id'] > 0) {
			$visible = ($row['parent'] == 0 || isset($filled[(int) $row['parent']])) && ($row['title_match'] || $row['site_match'] || $sites[(int) $row['site_id']]);
		} else {
			$visible = isset($filled[(int) $row['id']]);
		}

		if (!$visible) {
			unset($matching[$index]);
		}
	}

	return $matching;
}
/**
 * Build a SQL WHERE fragment that restricts the Device (host) list to only those devices that
 * have at least one graph of the currently selected Graph Template(s). Used to cross-filter the
 * Device dropdown from the Graph Template selection on the Preview and List views.
 *
 * @return string A SQL WHERE fragment (without the WHERE keyword), or '' for no restriction.
 */
function graph_view_device_template_where() {
	$sql_where = '';

	if (isset_request_var('graph_template_id') && is_string(get_nfilter_request_var('graph_template_id'))) {
		$ids = array();

		foreach (explode(',', get_nfilter_request_var('graph_template_id')) as $id) {
			if (is_numeric($id)) {
				$ids[] = (int) $id;
			}
		}

		/* -1 == 'All Graphs & Templates', so no restriction is applied */
		if (cacti_sizeof($ids) && !in_array(-1, $ids, true)) {
			$sql_where = 'gl.graph_template_id IN (' . implode(',', $ids) . ')';
		}
	}

	return $sql_where;
}

/**
 * Build a SQL WHERE fragment that restricts the Graph Template list to only those templates that
 * have at least one graph on the currently selected Device. Used to cross-filter the Graph
 * Template dropdown from the Device selection on the Preview and List views.
 *
 * @return string A SQL WHERE fragment (without the WHERE keyword), or '' for no restriction.
 */
function graph_view_template_host_where() {
	$sql_where = '';

	if (isset_request_var('host_id')) {
		$host_id = get_nfilter_request_var('host_id');

		/* -1 == 'Any', so no restriction is applied */
		if (is_numeric($host_id) && $host_id >= 0) {
			$sql_where = 'gl.host_id=' . (int) $host_id;
		}
	}

	/* Site Branch drilled into by Device Template (host_id == -1): limit the Graph
	   Templates to those present on that Device Template's devices, within the Site
	   when one is set, matching the graphs the branch actually shows */
	if ($sql_where == '' && isset_request_var('host_template_id')) {
		$host_template_id = get_nfilter_request_var('host_template_id');

		if (is_numeric($host_template_id) && $host_template_id > 0) {
			$device_where = 'host_template_id=' . (int) $host_template_id;

			if (isset_request_var('site_id')) {
				$site_id = get_nfilter_request_var('site_id');

				if (is_numeric($site_id) && $site_id > 0) {
					$device_where .= ' AND site_id=' . (int) $site_id;
				}
			}

			$sql_where = 'gl.host_id IN (SELECT id FROM host WHERE ' . $device_where . ')';
		}
	}

	return $sql_where;
}

/**
 * Determine whether the 'Not Templated' sentinel should be offered in the Graph Template filter.
 * It is only shown when the current Device filter has at least one allowed graph with no Graph
 * Template, so the Device/Template combination never resolves to an empty result. Used by the
 * Preview and List views.
 *
 * @param string $templates_where The device restriction from graph_view_template_host_where().
 *
 * @return bool True when an allowed untemplated graph exists for the current filter.
 */
function graph_view_has_untemplated_graphs($templates_where = '') {
	$sql_where  = '(gl.graph_template_id = 0)' . ($templates_where != '' ? ' AND ' . $templates_where : '');
	$total_rows = 0;

	get_allowed_graphs($sql_where, '', '1', $total_rows);

	return ($total_rows > 0);
}

/**
 * Reads the tree and branch ids of a tree content node such as tree_anchor-5 or tbranch-12.
 * Each id is read with FILTER_VALIDATE_INT and must be at least 1, and that integer is used
 * from then on: a value such as '5x' compares with 0 differently in PHP than the database
 * reads it, so the permission check and the content pane could otherwise look at different
 * items. Used as part of Cacti's graph view functionality.
 *
 * @param string $node The node request value.
 *
 * @return array|false The tree id and the branch id, 0 for a tree root or a node naming
 *   neither, or false when the node names a tree or branch without a valid id.
 */
function graph_view_tree_content_node($node) {
	$parts     = explode('-', sanitize_search_string($node));
	$is_anchor = strpos($node, 'tree_anchor') !== false;
	$is_branch = !$is_anchor && strpos($node, 'tbranch') !== false;

	if (!$is_anchor && !$is_branch) {
		return array(0, 0);
	}

	$id = filter_var($parts[1] ?? '', FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));

	if ($id === false) {
		return false;
	}

	if ($is_anchor) {
		return array($id, 0);
	}

	$tree_id = (int) db_fetch_cell_prepared('SELECT graph_tree_id
		FROM graph_tree_items
		WHERE id = ?',
		array($id));

	return array($tree_id, $id);
}

switch (get_nfilter_request_var('action')) {
case 'ajax_hosts':
	get_allowed_ajax_hosts(true, true, graph_view_device_template_where());

	break;
case 'ajax_search':
	get_matching_nodes();
	exit;

	break;
case 'ajax_reports':
	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
		header('Allow: POST');
		http_response_code(405);
		exit;
	}

	if (function_exists('csrf_check') && !csrf_check(false)) {
		http_response_code(403);
		exit;
	}

	if (!is_realm_allowed(21) && !is_realm_allowed(22)) {
		http_response_code(403);
		exit;
	}

	// Add to a report
	get_filter_request_var('report_id');
	get_filter_request_var('timespan');
	get_filter_request_var('align');

	if (isset_request_var('graph_list')) {
		$items = explode(',', get_request_var('graph_list'));

		if (cacti_sizeof($items)) {
			$good = true;

			foreach($items as $item) {
				$local_graph_id = (int) trim($item);

				if ($local_graph_id <= 0 || !is_graph_allowed($local_graph_id) || !reports_add_graphs(get_filter_request_var('report_id'), $local_graph_id, get_request_var('timespan'), get_request_var('align'))) {
					raise_message('reports_add_error');
					$good = false;
					break;
				}
			}

			if ($good) {
				raise_message('reports_graphs_added');
			}
		}
	} else {
		raise_message('reports_no_graph');
	}

	header('Location: graph_view.php?action=list&header=false');

	break;
case 'update_timespan':
	$_SESSION['sess_current_date1'] = get_request_var('date1');
	$_SESSION['sess_current_date2'] = get_request_var('date2');

	break;
case 'save':
	if (is_view_allowed('graph_settings')) {
		get_filter_request_var('columns');
		get_filter_request_var('predefined_timespan');
		get_filter_request_var('predefined_timeshift');
		get_filter_request_var('graphs');
		get_filter_request_var('thumbnails', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^(true|false)$/')));

		if (isset_request_var('predefined_timespan')) {
			set_graph_config_option('default_timespan', get_request_var('predefined_timespan'));
		}

		if (isset_request_var('predefined_timeshift')) {
			set_graph_config_option('default_timeshift', get_request_var('predefined_timeshift'));
		}

		if (isset_request_var('section') && get_nfilter_request_var('section') == 'preview') {
			if (isset_request_var('columns')) {
				set_graph_config_option('num_columns', get_request_var('columns'));
			}
			if (isset_request_var('graphs')) {
				set_graph_config_option('preview_graphs_per_page', get_request_var('graphs'));
			}
			if (isset_request_var('thumbnails')) {
				set_graph_config_option('thumbnail_section_preview', get_nfilter_request_var('thumbnails') == 'true' ? 'on':'');
			}
		} else {
			if (isset_request_var('columns')) {
				set_graph_config_option('num_columns_tree', get_request_var('columns'));
			}
			if (isset_request_var('graphs')) {
				set_graph_config_option('treeview_graphs_per_page', get_request_var('graphs'));
			}
			if (isset_request_var('thumbnails')) {
				set_graph_config_option('thumbnail_section_tree_2', get_request_var('thumbnails') == 'true' ? 'on':'');
			}
		}
	}

	break;
case 'tree':
	if (!is_view_allowed('show_tree')) {
		print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR TREE VIEW') . '</font>';
		bottom_footer();
		exit;
	}

	html_validate_tree_vars();

	if (isset_request_var('tree_id')) {
		$_SESSION['sess_tree_id'] = get_filter_request_var('tree_id');
	}

	top_graph_header();

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	minTreeWidth = <?php print max(0, (int) read_user_setting('min_tree_width'));?>;
	maxTreeWidth = <?php print max(0, (int) read_user_setting('max_tree_width'));?>;
	</script>
	<?php

	bottom_footer();

	break;
case 'get_node':
	if (!is_view_allowed('show_tree')) {
		http_response_code(403);
		exit;
	}

	$parent  = -1;
	$tree_id = 0;

	if (isset_request_var('tree_id')) {
		if (get_nfilter_request_var('tree_id') == 0 && strstr(get_nfilter_request_var('id'), 'tbranch-') !== false) {
			$tree_id = db_fetch_cell_prepared('SELECT graph_tree_id
				FROM graph_tree_items
				WHERE id = ?',
				array(str_replace('tbranch-', '', get_nfilter_request_var('id'))));
		}else if (get_nfilter_request_var('tree_id') == 'default' ||
			get_nfilter_request_var('tree_id') == 'undefined' ||
			get_nfilter_request_var('tree_id') == '') {

			$tree_id = read_user_setting('default_tree_id');
		} elseif (get_nfilter_request_var('tree_id') == 0 &&
			substr_count(get_nfilter_request_var('id'), 'tree_anchor') > 0) {

			$ndata = explode('-', get_nfilter_request_var('id'));
			$tree_id = $ndata[1];
			input_validate_input_number($tree_id);
		}
	} else {
		$tree_id = read_user_setting('default_tree_id');
	}

	if (isset_request_var('id') && get_nfilter_request_var('id') != '#') {
		if (substr_count(get_nfilter_request_var('id'), 'tree_anchor')) {
			$parent = -1;
		} else {
			$ndata = explode('_', get_nfilter_request_var('id'));

			foreach($ndata as $node) {
				$pnode = explode('-', $node);

				if ($pnode[0] == 'tbranch') {
					$parent = $pnode[1];
					input_validate_input_number($parent);

					$tree_id = db_fetch_cell_prepared('SELECT graph_tree_id
						FROM graph_tree_items
						WHERE id = ?',
						array($parent));

					break;
				}
			}
		}
	}

	if ($tree_id > 0 && !is_tree_allowed($tree_id)) {
		header('Location: permission_denied.php');

		exit;
	}

	api_tree_get_main($tree_id, $parent);

	break;
case 'tree_content':
	html_validate_tree_vars();

	top_graph_header();

	if (!is_view_allowed('show_tree')) {
		print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR TREE VIEW') . '</font>';
		exit;
	}

	if (!isempty_request_var('node')) {
		$_SESSION['sess_graph_node'] = sanitize_search_string(get_nfilter_request_var('node'));

		if (!isempty_request_var('hgd')) {
			$_SESSION['sess_graph_hgd'] = sanitize_search_string(get_nfilter_request_var('hgd'));
		} else {
			$_SESSION['sess_graph_hgd'] = '';
		}
	} elseif (isset($_SESSION['sess_graph_node'])) {
		set_request_var('node', $_SESSION['sess_graph_node']);
		set_request_var('hgd', $_SESSION['sess_graph_hgd']);
	}

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

	var graph_start     = <?php print get_current_graph_start();?>;
	var graph_end       = <?php print get_current_graph_end();?>;
	var timeOffset      = <?php print date('Z');?>

	/**
	 * Adjust the height of the tree and set the page refresh
	 */
	$(function() {
		/* these are all global variables */
		refreshIsLogout = false;
		refreshPage     = <?php print cacti_js_encode(str_replace('tree_content', 'tree', validate_redirect_url($_SERVER['REQUEST_URI'] ?? '')));?>;
		refreshMSeconds = <?php print max(15, (int) read_user_setting('page_refresh', 300)) * 1000;?>;
		pageAction      = 'tree';
		navHeight       = $('.cactiTreeNavigationArea').height();
		windowHeight    = $(window).height();
		navOffset       = $('.cactiTreeNavigationArea').offset();

		setupPageTimeout();

		if (navHeight + navOffset.top < windowHeight) {
			$('.cactiTreeNavigationArea').height(windowHeight - navOffset.top);
		}
	});
	</script>
	<?php

	$access_denied = false;
	$tree_parameters = array();
	$tree_id = 0;
	$node_id = 0;
	$hgdata  = 0;

	if (isset_request_var('node')) {
		$node = graph_view_tree_content_node(get_nfilter_request_var('node'));

		if ($node === false) {
			header('Location: permission_denied.php');
			exit;
		}

		list($tree_id, $node_id) = $node;
	}

	if (isset_request_var('hgd')) {
		$hgdata = get_request_var('hgd');
	}

	if ($tree_id > 0) {
		// an unpublished tree is hidden from the content pane as it is from the navigation, as is a node the navigation hides
		$published = db_fetch_cell_prepared("SELECT COUNT(*) FROM graph_tree WHERE id = ? AND enabled = 'on'", array($tree_id));

		if (!is_tree_allowed($tree_id) || !$published || ($node_id > 0 && !is_tree_item_allowed($node_id))) {
			header('Location: permission_denied.php');
			exit;
		}

		grow_right_pane_tree($tree_id, $node_id, $hgdata);
	}

	bottom_footer();

	break;
case 'preview':
	if (!is_view_allowed('show_preview')) {
		print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR PREVIEW VIEW') . "</font>";
		bottom_footer();
		exit;
	}

	if (isset_request_var('external_id')) {
		get_filter_request_var('external_id', FILTER_DEFAULT);

		$host_id = db_fetch_cell_prepared('SELECT id FROM host WHERE external_id = ?', array(get_nfilter_request_var('external_id')));
		if (!empty($host_id)) {
			set_request_var('host_id', $host_id);
			set_request_var('reset',true);
		}
	}

	html_graph_validate_preview_request_vars();

	top_graph_header();

	/* include graph view filter selector */
	html_start_box(__('Graph Preview Filters') . (isset_request_var('style') && get_request_var('style') != '' ? ' ' . __('[ Custom Graph List Applied - Filtering from List ]'):''), '100%', '', '3', 'center', '');

	html_graph_preview_filter('graph_view.php', 'preview', graph_view_device_template_where(), graph_view_template_host_where());

	html_end_box();

	/* the user select a bunch of graphs of the 'list' view and wants them displayed here */
	$sql_or = '';
	if (isset_request_var('style')) {
		if (get_request_var('style') == 'selective') {
			$graph_list = array();

			/* process selected graphs */
			if (!isempty_request_var('graph_list')) {
				foreach (explode(',', get_request_var('graph_list')) as $item) {
					if (is_numeric($item)) {
						$graph_list[$item] = 1;
					}
				}
			}
			if (!isempty_request_var('graph_add')) {
				foreach (explode(',', get_request_var('graph_add')) as $item) {
					if (is_numeric($item)) {
						$graph_list[$item] = 1;
					}
				}
			}
			/* remove items */
			if (!isempty_request_var('graph_remove')) {
				foreach (explode(',', get_request_var('graph_remove')) as $item) {
					unset($graph_list[$item]);
				}
			}

			$i = 0;
			foreach ($graph_list as $item => $value) {
				$graph_array[$i] = $item;
				$i++;
			}

			if ((isset($graph_array)) && (cacti_sizeof($graph_array) > 0)) {
				/* build sql string including each graph the user checked */
				$sql_or = array_to_sql_or($graph_array, 'gtg.local_graph_id');
			}
		}
	}

	$total_graphs = 0;

	/* create filter for sql */
	$sql_where  = '';
	if (!isempty_request_var('rfilter')) {
		$sql_where .= ' (gtg.title_cache ' . db_qstr_rlike(get_request_var('rfilter'));

		if (ctype_digit(get_request_var('rfilter'))) {
			$sql_where .= ' OR gl.id = ' . (int) get_request_var('rfilter');
		}

		$sql_where .= ')';
	}

	$sql_where .= ($sql_or != '' && $sql_where != '' ? ' AND ':'') . $sql_or;

	if (!isempty_request_var('host_id') && get_request_var('host_id') > 0) {
		$sql_where .= (empty($sql_where) ? '' : ' AND') . ' gl.host_id=' . get_request_var('host_id');
	} elseif (isempty_request_var('host_id')) {
		$sql_where .= (empty($sql_where) ? '' : ' AND') . ' gl.host_id=0';
	}

	if (!isempty_request_var('graph_template_id') && get_request_var('graph_template_id') != '-1' && get_request_var('graph_template_id') != '0') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . ' (gl.graph_template_id IN (' . get_request_var('graph_template_id') . '))';
	} elseif (get_request_var('graph_template_id') == '0') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . ' (gl.graph_template_id IN (' . get_request_var('graph_template_id') . '))';
	}

	$graphs_per_page_limit = filter_var(get_request_var('graphs'), FILTER_VALIDATE_INT);
	if ($graphs_per_page_limit === false || $graphs_per_page_limit < 1 || $graphs_per_page_limit > 1000) {
		$graphs_per_page_limit = 20;
	}

	$current_page = filter_var(get_request_var('page'), FILTER_VALIDATE_INT);
	if ($current_page === false || $current_page < 1) {
		$current_page = 1;
	}

	$limit      = ($graphs_per_page_limit * ($current_page - 1)) . ',' . $graphs_per_page_limit;
	$order      = 'gtg.title_cache';

	$graphs     = get_allowed_graphs($sql_where, $order, $limit, $total_graphs);

	$nav = html_nav_bar('graph_view.php', MAX_DISPLAY_PAGES, $current_page, $graphs_per_page_limit, $total_graphs, get_request_var('columns'), __('Graphs'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	if (get_request_var('thumbnails') == 'true') {
		html_graph_thumbnail_area($graphs, '', 'graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', get_request_var('columns'));
	} else {
		html_graph_area($graphs, '', 'graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', get_request_var('columns'));
	}

	html_end_box();

	if ($total_graphs) {
		print $nav;
	}

	if (!isset_request_var('header') || get_nfilter_request_var('header') == 'false') {
		bottom_footer();
	}

	break;
case 'list':
	global $graph_timespans, $alignment, $graph_sources;

	if (!is_view_allowed('show_list')) {
		print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR LIST VIEW') . '</font>';
		bottom_footer();
		exit;
	}

	/* reset the graph list on a new viewing */
	if (!isset_request_var('page')) {
		set_request_var('graph_list', '');
	}

	/* ================= input validation and session storage ================= */
	$filters = array(
		'rows' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'page' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '1'
		),
		'rfilter' => array(
			'filter' => FILTER_VALIDATE_IS_REGEX,
			'rlike' => true,
			'pageset' => true,
			'default' => '',
		),
		'graph_template_id' => array(
			'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
			'pageset' => true,
			'default' => '-1'
		),
		'site_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'host_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'location' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => '-1'
		),
		'graph_add' => array(
			'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
			'default' => ''
		),
		'graph_list' => array(
			'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
			'default' => ''
		),
		'graph_remove' => array(
			'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
			'default' => ''
		)
	);

	validate_store_request_vars($filters, 'sess_gl');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	list($page, $rows) = html_graph_pagination(get_request_var('page'), $rows, 30);
	set_request_var('page', $page);

	/* check to see if site_id and location are mismatched */
	if (get_request_var('site_id') >= 0) {
		if (get_request_var('location') != '0' && get_request_var('location') != '-1') {
			$exists = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM host
				WHERE site_id = ?
				AND location = ?',
				array(get_request_var('site_id'), get_request_var('location')));

			if (!$exists) {
				set_request_var('location', '-1');
			}
		}
	}

	$graph_list = array();

	/* save selected graphs into url */
	if (!isempty_request_var('graph_list')) {
		foreach (explode(',', get_request_var('graph_list')) as $item) {
			if (is_numeric($item)) {
				$graph_list[$item] = 1;
			}
		}
	}

	if (!isempty_request_var('graph_add')) {
		foreach (explode(',', get_request_var('graph_add')) as $item) {
			if (is_numeric($item)) {
				$graph_list[$item] = 1;
			}
		}
	}

	/* remove items */
	if (!isempty_request_var('graph_remove')) {
		foreach (explode(',', get_request_var('graph_remove')) as $item) {
			unset($graph_list[$item]);
		}
	}

	/* update the revised graph list session variable */
	if (cacti_sizeof($graph_list)) {
		set_request_var('graph_list', implode(',', array_keys($graph_list)));
	}
	load_current_session_value('graph_list', 'sess_gl_graph_list', '');

	$reports = db_fetch_assoc_prepared('SELECT *
		FROM reports
		WHERE user_id = ?',
		array($_SESSION['sess_user_id']));

	top_graph_header();

	form_start('graph_view.php', 'chk');

	/* display graph view filter selector */
	html_start_box(__('Graph List View Filters') . (isset_request_var('style') && get_request_var('style') != '' ? ' ' . __('[ Custom Graph List Applied - Filter FROM List ]'):''), '100%', '', '3', 'center', '');

	?>
	<tr class='even noprint'>
		<td class='noprint'>
			<table role='presentation' class='filterTable'>
				<tr class='noprint'>
					<td>
						<label for='rfilter'><?php print __('Search');?></label>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='rfilter' size='55' value='<?php print html_escape_request_var('rfilter');?>'>
					</td>
					<?php html_host_filter(get_request_var('host_id'), 'applyFilter', graph_view_device_template_where(), false, false, 'site_id,graph_template_id');?>
					<td>
						<span>
							<input type='submit' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go');?>' title='<?php print __esc('Set/Refresh Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>' title='<?php print __esc('Clear Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='viewgr' value='<?php print __esc('View');?>' title='<?php print __esc('View Graphs');?>'>
							<?php if (cacti_sizeof($reports)) {?>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='addreport' value='<?php print __esc('Report');?>' title='<?php print __esc('Add to a Report');?>'>
							<?php } ?>
						</span>
					</td>
				</tr>
			</table>
			<table role='presentation' class='filterTable'>
				<tr>
					<?php html_site_filter(get_request_var('site_id'));?>
					<?php

					if (get_request_var('site_id') >= 0) {
						$loc_where = 'WHERE site_id = ' . db_qstr(get_request_var('site_id'));
					} else {
						$loc_where = '';
					}

					html_location_filter(get_request_var('location'), '', $loc_where);
					?>
					<td>
						<label for='graph_template_id'><?php print __('Template');?></label>
					</td>
					<td>
						<select id='graph_template_id' multiple class='select2-multi-count'
							data-select-all-text='<?php print html_escape(__('All Graphs & Templates'));?>'
							data-select-count-text='<?php print html_escape(__('Templates Selected'));?>'
							data-select-all-value='-1'
							data-select-zero-value='0'
							data-select-zero-text='<?php print html_escape(__('Not Templated'));?>'>
							<option value='-1'<?php if (get_request_var('graph_template_id') == '-1') {?> selected<?php }?>><?php print __('All Graphs & Templates');?></option>
							<?php if (graph_view_has_untemplated_graphs(graph_view_template_host_where()) || get_request_var('graph_template_id') == '0') {?>
							<option value='0'<?php if (get_request_var('graph_template_id') == '0') {?> selected<?php }?>><?php print __('Not Templated');?></option>
							<?php }?>
							<?php

							// suppress total rows collection
							$total_rows = -1;

							$graph_templates = get_allowed_graph_templates(graph_view_template_host_where(), 'name', '', $total_rows);
							if (cacti_sizeof($graph_templates)) {
								$selected    = explode(',', get_request_var('graph_template_id'));
								foreach ($graph_templates as $gt) {
									if ($gt['id'] != 0) {
										$found = db_fetch_cell_prepared('SELECT id
											FROM graph_local
											WHERE graph_template_id = ? LIMIT 1',
											array($gt['id']));

										if ($found) {
											print "<option value='" . $gt['id'] . "'";
											if (cacti_sizeof($selected)) {
												if (in_array($gt['id'], $selected)) {
													print ' selected';
												}
											}
											print '>';
											print html_escape($gt['name']) . "</option>\n";
										}
									}
								}
							}
							?>
						</select>
					</td>
					<td>
						<label for='rows'><?php print __('Rows');?></label>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>':'>') . __('Default');?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'"; if (get_request_var('rows') == $key) { print ' selected'; } print '>' . $value . "</option>\n";
								}
							}
							?>
						</select>
					</td>
				</tr>
			</table>
			<input type='hidden' id='style' value='selective'>
			<input type='hidden' id='action' value='list'>
			<input type='hidden' id='graph_add' value=''>
			<input type='hidden' id='graph_remove' value=''>
			<input type='hidden' id='graph_list' value='<?php print get_request_var('graph_list');?>'>
		</td>
	</tr>
	<?php
	html_end_box();

	/* create filter for sql */
	$sql_where  = '';
	if (!isempty_request_var('rfilter')) {
		$sql_where .= ' (gtg.title_cache ' . db_qstr_rlike(get_request_var('rfilter'));

		if (ctype_digit(get_request_var('rfilter'))) {
			$sql_where .= ' OR gl.id = ' . (int) get_request_var('rfilter');
		}

		$sql_where .= ')';
	}

	if (!isempty_request_var('site_id') && get_request_var('site_id') > 0) {
		$sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.site_id=' . get_request_var('site_id');
	} elseif (isempty_request_var('site_id')) {
		$sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.site_id=0';
	}

	if (!isempty_request_var('host_id') && get_request_var('host_id') > 0) {
		$sql_where .= ($sql_where == '' ? '' : ' AND') . ' gl.host_id=' . get_request_var('host_id');
	} elseif (isempty_request_var('host_id')) {
		$sql_where .= ($sql_where == '' ? '' : ' AND') . ' gl.host_id=0';
	}

	if (get_request_var('location') != '' && get_request_var('location') != '-1' && get_request_var('location') != '0') {
		$sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.location = ' . db_qstr(get_request_var('location'));
	} elseif (get_request_var('location') == '0') {
		$sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.location = ""';
	}

	if (!isempty_request_var('graph_template_id') && get_request_var('graph_template_id') != '-1' && get_request_var('graph_template_id') != '0') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . ' (gl.graph_template_id IN (' . get_request_var('graph_template_id') . '))';
	} elseif (get_request_var('graph_template_id') == '0') {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . ' (gl.graph_template_id IN (' . get_request_var('graph_template_id') . '))';
	}

	$total_rows = 0;
	$limit      = ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$graphs = get_allowed_graphs($sql_where, 'gtg.title_cache', $limit, $total_rows);

	$nav = html_nav_bar('graph_view.php?action=list', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 5, __('Graphs'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	if (is_realm_allowed(10)) {
		$display_text = array(
			'title_cache' => array(
				'display' => __('Graph Name'),
				'align'   => 'left',
				'tip'     => __('The Title of this Graph.  Generally programmatically generated from the Graph Template definition or Suggested Naming rules.  The max length of the Title is controlled under Settings->Visual.')
			),
			'local_graph_id' => array(
				'display' => __('Device'),
				'align'   => 'left',
				'tip'     => __('The device for this Graph.')
			),
			'source' => array(
				'display' => __('Source Type'),
				'align'   => 'right',
				'tip'     => __('The underlying source that this Graph was based upon.')
			),
			'name' => array(
				'display' => __('Source Name'),
				'align'   => 'left',
				'tip'     => __('The Graph Template or Data Query that this Graph was based upon.')
			),
			'height' => array(
				'display' => __('Size'),
				'align'   => 'left',
				'tip'     => __('The size of this Graph when not in Preview mode.')
			)
		);
	} else {
		$display_text = array(
			'title_cache' => array(
				'display' => __('Graph Name'),
				'align'   => 'left',
				'tip'     => __('The Title of this Graph.  Generally programmatically generated from the Graph Template definition or Suggested Naming rules.  The max length of the Title is controlled under Settings->Visual.')
			),
			'height' => array(
				'display' => __('Size'),
				'align'   => 'left',
				'tip'     => __('The size of this Graph when not in Preview mode.')
			)
		);
	}

	html_header_checkbox($display_text, false);

	$i = 0;
	if (cacti_sizeof($graphs)) {
		foreach ($graphs as $graph) {
			/* we're escaping strings here, so no need to escape them on form_selectable_cell */
			$template_details = get_graph_template_details($graph['local_graph_id']);

			if($graph['graph_source'] == '0') { //Not Templated, customize graph source and template details.
				$template_details = api_plugin_hook_function('customize_template_details', $template_details);
				$graph = api_plugin_hook_function('customize_graph', $graph);
			}

			if (isset($template_details['graph_name'])) {
				$graph['name'] = $template_details['graph_name'];
			}

			if (isset($template_details['graph_description'])) {
				$graph['description'] = $template_details['graph_description'];
			}

			form_alternate_row('line' . $graph['local_graph_id'], true);
			form_selectable_cell(filter_value($graph['title_cache'], get_request_var('rfilter'), 'graph.php?local_graph_id=' . $graph['local_graph_id'] . '&rra_id=0'), $graph['local_graph_id']);
			if (is_realm_allowed(10)) {
				form_selectable_ecell($graph['description'], $graph['local_graph_id']);
				form_selectable_cell(filter_value($graph_sources[$template_details['source']], get_request_var('rfilter')), $graph['local_graph_id'], '', 'right');
				form_selectable_cell(filter_value($template_details['name'], get_request_var('rfilter'), $template_details['url']), $graph['local_graph_id'], '', 'left');
			}
			form_selectable_ecell($graph['height'] . 'x' . $graph['width'], $graph['local_graph_id']);
			form_checkbox_cell($graph['title_cache'], $graph['local_graph_id']);
			form_end_row();
		}
	}

	html_end_box(false);

	if (cacti_sizeof($graphs)) {
		print $nav;
	}

	form_end();

	$report_text = '';

	if (cacti_sizeof($reports)) {
		$report_text = '<div id="addGraphs" style="display:none;">
			<p>' . __('Select the Report to add the selected Graphs to.') . '</p>
			<table class="cactiTable">';

		$report_text .= '<tr><td>' . __('Report Name') . '</td>';
		$report_text .= '<td><select id="report_id">';
		foreach($reports as $report) {
			$report_text .= '<option value="' . $report['id'] . '">' . html_escape($report['name']) . '</option>';
		}
		$report_text .= '</select></td></tr>';

		$report_text .= '<tr><td>' . __('Timespan') . '</td>';
		$report_text .= '<td><select id="timespan">';
		foreach($graph_timespans as $key => $value) {
			$report_text .= '<option value="' . $key . '"' . ($key == read_user_setting('default_timespan') ? ' selected':'') . '>' . $value . '</option>';
		}
		$report_text .= '</select></td></tr>';

		$report_text .= '<tr><td>' . __('Align') . '</td>';
		$report_text .= '<td><select id="align">';
		foreach($alignment as $key => $value) {
			$report_text .= '<option value="' . $key . '"' . ($key == REPORTS_ALIGN_CENTER ? ' selected':'') . '>' . $value . '</option>';
		}
		$report_text .= '</select></td></tr>';

		$report_text .= '</table></div>';
	}

	?>
	<div class='break'></div>
	<div class='cactiTable'>
		<div style='float:left'><img src='images/arrow.gif' alt=''>&nbsp;</div>
		<div style='float:right'><input type='button' class='ui-button ui-corner-all ui-widget' id='view' value='<?php print __esc('View');?>' title='<?php print __esc('View Graphs');?>'></div>
	</div>
	<?php print $report_text;?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	var refreshMSeconds=999999999;
	var graph_list_array = <?php print json_encode(array_values(array_filter(array_map('intval', explode(',', get_request_var('graph_list'))))));?>;

	function clearFilter() {
		strURL = 'graph_view.php?action=list&header=false&clear=1';
		loadPageNoHeader(strURL);
	}

	function applyFilter() {
		strURL = 'graph_view.php?action=list&header=false&page=1';
		strURL += '&site_id=' + $('#site_id').val();
		strURL += '&host_id=' + $('#host_id').val();
		strURL += '&location=' + encodeURIComponent($('#location').val());
		strURL += '&rows=' + $('#rows').val();
		strURL += '&graph_template_id=' + $('#graph_template_id').val();
		strURL += '&rfilter=' + encodeURIComponent(base64_encode($('#rfilter').val()));
		strURL += url_graph('');
		loadPageNoHeader(strURL);
	}

	function initializeChecks() {
		for (var i = 0; i < graph_list_array.length; i++) {
			$('#line'+graph_list_array[i]).addClass('selected');
			$('#chk_'+graph_list_array[i]).prop('checked', true);
			$('#chk_'+graph_list_array[i]).parent().addClass('selected');
		}
	}

	function viewGraphs() {
		graphList = $('#graph_list').val();
		$('input[id^=chk_]').each(function(data) {
			graphID = $(this).attr('id').replace('chk_','');
			if ($(this).is(':checked')) {
				graphList += (graphList.length > 0 ? ',':'') + graphID;
			}
		});
		$('#graph_list').val(graphList);

		strURL = urlPath+'graph_view.php?action=preview';
		$('#chk').find('select, input').each(function() {
			switch($(this).attr('id')) {
				case 'rfilter':
					strURL += '&' + $(this).attr('id') + '=' + encodeURIComponent(base64_encode($(this).val()));
					break;
				case 'graph_template_id':
				case 'host_id':
				case 'graph_add':
				case 'graph_remove':
				case 'graph_list':
				case 'style':
				case 'csrf_magic':
					strURL += '&' + $(this).attr('id') + '=' + $(this).val();
					break;
				default:
					break;
			}
		});

		strURL += '&reset=true&header=false';

		loadPageNoHeader(strURL);

		$('#breadcrumbs').empty().html('<li><a href="graph_view.php?action=preview"><?php print __esc('Preview Mode');?></a></li>');
		$('#listview').removeClass('selected');
		$('#preview').addClass('selected');
	}

	function url_graph(strNavURL) {
		if ($('#action').val() == 'list') {
			var strURL = '';
			var strAdd = '';
			var strDel = '';
			$('input[id^=chk_]').each(function(data) {
				graphID = $(this).attr('id').replace('chk_','');
				if ($(this).is(':checked')) {
					strAdd += (strAdd.length > 0 ? ',':'') + graphID;
				} else if (graphChecked(graphID)) {
					strDel += (strDel.length > 0 ? ',':'') + graphID;
				}
			});

			strURL = '&demon=1&graph_list=<?php print get_request_var('graph_list');?>&graph_add=' + strAdd + '&graph_remove=' + strDel;

			return strNavURL + strURL;
		} else {
			return strNavURL;
		}
	}

	function graphChecked(graph_id) {
		for(var i = 0; i < graph_list_array.length; i++) {
			if (graph_list_array[i] == graph_id) {
				return true;
			}
		}

		return false;
	}

	function addReport() {
		$('#addGraphs').dialog({
			title: <?php print json_encode(__('Add Selected Graphs to Report'));?>,
			minHeight: 80,
			minWidth: 400,
			modal: true,
			resizable: false,
			draggable: false,
			buttons: [
				{
					text: <?php print json_encode(__('Cancel'));?>,
					click: function() {
						$(this).dialog('close');
					}
				},
				{
					text: <?php print json_encode(__('Ok'));?>,
					click: function() {
						graphList = $('#graph_list').val();
						$('input[id^=chk_]').each(function(data) {
							graphID = $(this).attr('id').replace('chk_','');
							if ($(this).is(':checked')) {
								graphList += (graphList.length > 0 ? ',':'') + graphID;
							}
						});
						$('#graph_list').val(graphList);

						$(this).dialog('close');

						strURL = 'graph_view.php?action=ajax_reports' +
							'&header=false' +
							'&report_id='   + $('#report_id').val()   +
							'&timespan='    + $('#timespan').val()    +
							'&align='       + $('#align').val()       +
							'&graph_list='  + $('#graph_list').val();

						loadPageUsingPost(strURL, { __csrf_magic: csrfMagicToken });
					}
				}
			],
			open: function() {
				$('.ui-dialog').css('z-index', 99);
				$('.ui-widget-overlay').css('z-index', 98);
			},
			close: function() {
				$('[title]').each(function() {
					if ($(this).tooltip('instance')) {
						$(this).tooltip('close');
					}
				});
			}
		});
	}

	$(function() {
		pageAction = 'list';

		initializeChecks();

		// host_id already reloads via its own select2-callback data-callback wiring;
		// select2 also fires a native change event, so including it here would
		// apply the filter twice per selection
		$('#site_id, #rows, #location').on('change', function() {
			applyFilter();
		});

		$('#addreport').on('click', function() {
			addReport();
		});

		$('#clear').on('click', function() {
			clearFilter();
		});

		$('#view, #viewgr').on('click', function() {
			viewGraphs();
		});

		$('#chk').rebind('submit', function(event) {
			event.preventDefault();
			applyFilter();
		});

		<?php html_graph_template_multiselect('list');?>
	});
	</script>
	<?php

	bottom_footer();

	break;
case '':
	/* set_default_graph_action() found no graph view the user may use */
	top_graph_header();

	print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR ANY GRAPH VIEW') . '</font>';

	bottom_footer();

	break;
}

