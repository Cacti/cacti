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
 * Processes the tree settings for the current user.
 */
function process_tree_settings() : void {
	global $current_user;

	if (isrv('hide')) {
		if ((grv('hide') == '0') || (grv('hide') == '1')) {
			// only update expand/contract info is this user has rights to keep their own settings
			if ((isset($current_user)) && ($current_user['graph_settings'] == 'on')) {
				db_execute_prepared('DELETE FROM settings_tree
					WHERE graph_tree_item_id = ?
					AND user_id = ?',
					[grv('branch_id'), $_SESSION[SESS_USER_ID]]);

				db_execute_prepared('INSERT INTO settings_tree
					(graph_tree_item_id, user_id,status)
					VALUES (?, ?, ?)',
					[grv('branch_id'), $_SESSION[SESS_USER_ID], grv('hide')]);
			}
		}
	}
}

/**
 * Generates a dropdown tree structure for a given tree ID.
 *
 * @param int    $tree_id               The ID of the tree to generate the dropdown for.
 * @param mixed  $parent                The parent ID to start building the tree from. Default is 0 (root).
 * @param string $form_name             The name attribute for the <select> element.
 * @param string $selected_tree_item_id The ID of the tree item to be selected by default.
 * @param int    $tier                  The current tier level in the tree. Default is 0.
 * @param array  $visited               Branches already printed by this walk.
 */
function grow_dropdown_tree(int $tree_id, mixed $parent = 0, string $form_name = '', string $selected_tree_item_id = '', int $tier = 0, array &$visited = []) : void {
	// a stored parent cycle would otherwise recurse forever
	if (isset($visited[$parent])) {
		return;
	}

	$visited[$parent] = true;

	$tier++;

	$branches = db_fetch_assoc_prepared('SELECT gti.id, gti.title, parent
		FROM graph_tree_items AS gti
		WHERE gti.graph_tree_id = ?
		AND gti.host_id = 0
		AND gti.local_graph_id = 0
		AND parent = ?
		ORDER BY parent, position',
		[$tree_id, $parent]);

	if ($parent == 0) {
		print "<select name='$form_name' id='$form_name'>";
		print "<option value='0'>[root]</option>";
	}

	if (cacti_sizeof($branches)) {
		foreach ($branches as $leaf) {
			if ($leaf['parent'] == 0) {
				$tier = 1;
			}

			$indent = str_repeat('-', $tier);

			if ($selected_tree_item_id == $leaf['id']) {
				$html_selected = ' selected';
			} else {
				$html_selected = '';
			}

			print "<option value='" . $leaf['id'] . "'$html_selected>$indent " . htmle($leaf['title']) . '</option>';

			grow_dropdown_tree($tree_id, $leaf['id'], $form_name, $selected_tree_item_id, $tier, $visited);
		}
	}

	if ($parent == 0) {
		print '</select>';
	}
}

/**
 * Generates and displays the DHTML trees
 */
function grow_dhtml_trees() : void {
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');

	draw_tree_filter();

	$default_tree_id = read_user_setting('default_tree_id');

	if (empty($default_tree_id)) {
		$user = db_fetch_row_prepared('SELECT policy_trees
			FROM user_auth
			WHERE id = ?',
			[$_SESSION[SESS_USER_ID]]);

		if ($user['policy_trees'] == 1) {
			$default_tree_id = db_fetch_cell_prepared('SELECT graph_tree.id
				FROM graph_tree
				LEFT JOIN user_auth_perms
				ON user_auth_perms.item_id = graph_tree.id
				AND user_auth_perms.type = 2
				AND user_auth_perms.user_id = ?
				WHERE user_auth_perms.item_id IS NULL
				AND graph_tree.enabled = "on"
				ORDER BY graph_tree.id
				LIMIT 1',
				[$_SESSION[SESS_USER_ID]]);
		} else {
			$default_tree_id = db_fetch_cell_prepared('SELECT graph_tree.id
				FROM graph_tree
				INNER JOIN user_auth_perms
				ON user_auth_perms.item_id = graph_tree.id
				AND user_auth_perms.type = 2
				AND user_auth_perms.user_id = ?
				WHERE graph_tree.enabled = "on"
				ORDER BY graph_tree.id
				LIMIT 1',
				[$_SESSION[SESS_USER_ID]]);
		}
	} else {
		$default_tree_id = db_fetch_cell('SELECT id
			FROM graph_tree
			ORDER BY sequence
			LIMIT 1');
	}

	print "<div class='cactiTreeSearch' style='white-space:nowrap'><span style='padding-right:4px;'>" . __('Search') . "</span><input type='text' class='ui-state-default ui-corner-all' id='searcher' style='padding:2px;font-size:12px;max-width:200px;' size='35'><hr></div>\n";

	$dhtml_tree = create_dhtml_tree();

	if (cacti_sizeof($dhtml_tree)) {
		print "<div id='jstree'></div>\n";
	}

	?>
	<script type='text/javascript'>
	<?php
	if (isrv('hyper')) {
		$path = json_encode(get_tree_path());
		?>var nodes = <?php print $path; ?>;<?php
	} else {
		?>var nodes = [];<?php
	}
	?>

	var search_to = false;

	<?php
	if (read_user_setting('tree_history') != 'on') {
		print 'window.onunload = function() { localStorage.removeItem(\'graph_tree_history\'); }';
	}
	?>

	function resizeTreePanel() {
		var docHeight      = $(window).outerHeight();
		var navWidth       = $('.cactiTreeNavigationArea').width();
		var searchHeight   = $('.cactiTreeSearch').outerHeight();
		var pageHeadHeight = $('.cactiPageHead').outerHeight();
		var breadCrHeight  = $('.breadCrumbBar').outerHeight();
		var pageBottomHeight = $('.cactiPageBottom').outerHeight();
		//console.log('----------------------');

		var jsTreeHeight  = Math.max.apply(Math, $('#jstree').children(':visible').map(function() {
			return $(this).outerHeight();
		}).get());

		var treeAreaHeight = docHeight - pageHeadHeight - breadCrHeight - searchHeight - pageBottomHeight;
		//console.log('docHeight:' + docHeight);
		//console.log('searchHeight:' + searchHeight);
		//console.log('pageHeadHeight:' + pageHeadHeight);
		//console.log('pageBottomHeight:' + pageBottomHeight);
		//console.log('breadCrHeight:' + breadCrHeight);
		//console.log('jsTreeHeight:' + jsTreeHeight);
		//console.log('treeAreaHeight:' + treeAreaHeight);

		$('#jstree').height(jsTreeHeight + 30);
		$('.cactiTreeNavigationArea').height(treeAreaHeight+searchHeight);

		var visWidth = Math.max.apply(Math, $('#jstree').children(':visible').map(function() {
			return $(this).width();
		}).get());

		var minWidth = <?php print max(0, (int) read_user_setting('min_tree_width', 100)); ?>;
		var maxWidth = <?php print max(0, (int) read_user_setting('max_tree_width', 300)); ?>;

		if (visWidth < minWidth) {
			$('.cactiTreeNavigationArea').width(minWidth);
			$('.cactiGraphContentArea').css('margin-left', minWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', '');
		} else if (visWidth > maxWidth) {
			$('.cactiTreeNavigationArea').width(maxWidth);
			$('.cactiGraphContentArea').css('margin-left', maxWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', 'auto');
		} else if (visWidth > navWidth) {
			$('.cactiTreeNavigationArea').width(visWidth);
			$('.cactiGraphContentArea').css('margin-left', visWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', 'auto');
		} else {
			$('.cactiTreeNavigationArea').width(navWidth);
			$('.cactiGraphContentArea').css('margin-left', navWidth+5);
			$('.cactiTreeNavigationArea').css('overflow-x', '');
		}
	}

	function checkTreeForLogout() {
		html = $('#jstree').html();
		found = html.indexOf(<?php print json_encode(__('Login to Cacti')); ?>);
		if (found >= 0) {
			document.location = 'logout.php';
		}
	}

	function openNodes() {
		if (nodes.length > 0) {
			var deffereds = $.Deferred(function (def) { def.resolve(); });
			var lastNode  = nodes[nodes.length-1];

			for (var j = 0; j <= nodes.length-1; j++) {
				deffereds = (function(name, deferreds) {
					return deferreds.pipe(function () {
						return $.Deferred(function(def) {
							id = $('a[id^="'+$.escapeSelector(name)+'"]').first().attr('id');

							if (lastNode == name) {
								$('#jstree').jstree('select_node', id, function() {
									def.resolve();
								});
							} else {
								$('#jstree').jstree('open_node', id, function() {
									$('.cactiConsoleNavigationArea').css('overflow-y', 'auto');
									def.resolve();
								});
							}
						});
					});
				})(nodes[j], deffereds);
			}
		}
	}

	$(function () {
		$('#jstree').each(function(data) {
			var id=$(this).attr('id');
			var pageGraphFirstLoad = true;

			$(this)
			.on('init.jstree', function() {
				if (nodes.length > 0) {
					$('#jstree').jstree().clear_state();
				}
				resizeTreePanel();
			})
			.on('loaded.jstree', function() {
				openNodes();
				resizeTreePanel();
			})
			.on('ready.jstree', function() {
				resizeTreePanel();
				pageGraphFirstLoad = false;
			})
			.on('changed.jstree', function() {
				resizeTreePanel();
			})
			.on('before_open.jstree', function() {
				checkTreeForLogout();
			})
			.on('after_open.jstree', function() {
				resizeTreePanel();
				responsiveResizeGraphs();
			})
			.on('after_close.jstree', function() {
				resizeTreePanel();
				responsiveResizeGraphs();
			})
			.on('select_node.jstree', function(e, data) {
				if (data.node.id) {
					if (data.node.id.search('tree_anchor') >= 0) {
						href=$('#'+data.node.id).find('a:first').attr('href');
					} else {
						href=$('#'+$.escapeSelector(data.node.id)).find('a:first').attr('href');
					}

					origHref = href;

					if (typeof href !== 'undefined') {
						href = href.replace('action=tree', 'action=tree_content');
						href = href + '&hyper=true';
						$('.cactiGraphContentArea').hide();

						// reveal the content area once the new branch content has loaded (hidden above to avoid flashing the previous branch)
						$.when(loadUrl({url:href,noState:pageGraphFirstLoad})).always(function(data, textStatus) {
							// a superseding branch click aborts this request; its hide() must win, so don't re-show stale graphs
							if (textStatus !== 'abort') {
								$('.cactiGraphContentArea').show();
							}
						});
					}

					node = data.node.id;
				}
				resizeTreePanel();
			})
			.jstree({
				'types' : {
					'tree' : {
						icon : 'ti ti-sitemap',
						max_children : 0
					},
					'device' : {
						icon : 'ti ti-server',
						max_children : 0
					},
					'graph' : {
						icon : 'ti ti-chart-line',
						max_children : 0
					},
					'graph_template' : {
						icon : 'ti ti-chart-histogram',
						max_children : 0
					},
					'data_query' : {
						icon : 'ti ti-list-search',
						max_children : 0
					},
					'site' : {
						icon : 'ti ti-building',
						max_children : 0
					},
					'location' : {
						icon : 'ti ti-map-pin',
						max_children : 0
					},
					'host_template' : {
						icon : 'ti ti-server-cog',
						max_children : 0
					},
					'graph_templates' : {
						icon : 'ti ti-chart-infographic',
						max_children : 0
					},
					'default' : {
						icon : 'ti ti-folder'
					}
				},
				'core' : {
					'data' : {
						'url' : urlPath+'graph_view.php?action=get_node&tree_id=0',
						'data' : function(node) {
							if (node.id != '#') {
								return { 'id' : node.id }
							}
						}
					},
					'animation' : 0,
					'check_callback' : false
				},
				'themes' : {
					'name' : 'default',
					'responsive' : true,
					'url' : true,
					'dots' : false
				},
				'state' : { 'key' : 'graph_tree_history' },
				'search' : { 'case_sensitive' : false, 'show_only_matches' : true, 'ajax' : { 'url' : urlPath+'graph_view.php?action=ajax_search'} },
				'plugins' : [ 'types', 'state', 'wholerow', 'search' ]
			});
		});

		$('#searcher').delayKeyup(function() {
			var v = $('#searcher').val();
			if (v.length >= 3) {
				$('#jstree').jstree('search', v, false);
			}else {
				$('#jstree').jstree('search', '', false);
			}
		});

		<?php print api_plugin_hook_function('top_graph_jquery_function'); ?>
	});

	</script>
	<?php
}

/**
 * Retrieves the tree path based on the request variables.
 *
 * This function constructs an array of node identifiers representing the path
 * in a tree structure. It processes the request variables to determine the
 * specific nodes and their hierarchy.
 *
 * @return array An array of node identifiers representing the tree path.
 */
function get_tree_path() : array {
	if (isrv('node')) {
		$nodes  = [];
		$nnodes = [];
		$rnodes = [];
		$ids    = parse_tree_node(grv('node'));

		if ($ids['leaf_id'] > 0) {
			$node = $ids['leaf_id'];

			$linknode = db_fetch_row_prepared('SELECT *
				FROM graph_tree_items
				WHERE id = ?',
				[$node]);

			if (cacti_sizeof($linknode)) {
				$nodes[] = 'tree_anchor-' . $linknode['graph_tree_id'] . '_anchor';

				$nstack = 'tbranch-' . $linknode['id'];

				if (grv('site_id') > 0) {
					$nstack .= '-site-' . grv('site_id');
					$nnodes[] = $nstack;

					if (isrv('gti')) {
						$nstack .= '-gts';
						$nnodes[] = $nstack;
					} else {
						if (grv('host_template_id') > 0) {
							$nstack .= '-ht-' . grv('host_template_id');
							$nnodes[] = $nstack;
						}

						if (grv('host_id') > 0) {
							$nstack .= '-host-' . grv('host_id');
							$nnodes[] = $nstack;
						}
					}
				} else {
					$nnodes[] = $nstack;
				}

				if (isrv('hgd')) {
					$host_group = html_tree_parse_host_group_data(grv('hgd'));

					switch($host_group['type']) {
						case 'gt':
							$nnodes[] = $nstack . '-gt-' . $host_group['id'];

							break;
						case 'dq':
							$nnodes[] = $nstack . '-dq-' . $host_group['id'];

							break;
						case 'dqi':
							$nnodes[] = $nstack . '-dq-' . $host_group['id'];

							// the id that the tree gives the node of this index, up to its unique number
							if ($host_group['index'] !== '') {
								$nnodes[] = $nstack . '-dq-' . $host_group['id'] . '-' . urlencode($host_group['index']) . '-uid-';
							}

							break;
						default:
							break;
					}
				}

				$visited = [$node => true];

				// stop at the root, a missing parent, or a stored parent cycle
				while ($linknode['parent'] > 0 && !isset($visited[$linknode['parent']])) {
					$visited[$linknode['parent']] = true;

					$rnodes[] = 'tbranch-' . $linknode['parent'];

					$linknode = db_fetch_row_prepared('SELECT *
						FROM graph_tree_items
						WHERE id = ?',
						[$linknode['parent']]);

					if (!cacti_sizeof($linknode)) {
						break;
					}
				}
			}

			if (cacti_sizeof($rnodes)) {
				$rnodes = array_reverse($rnodes);
				$nodes  = array_merge($nodes, $rnodes);
			}

			if (cacti_sizeof($nnodes)) {
				$nodes = array_merge($nodes, $nnodes);
			}
		} elseif ($ids['tree_id'] > 0) {
			$nodes[] = 'tree_anchor-' . $ids['tree_id'] . '_anchor';
		}

		return $nodes;
	} else {
		return [];
	}
}

/**
 * Get the CSS class for a device based on its status.
 *
 * @param int   $host_id The ID of the host device.
 * @param mixed $status  The pre-fetched host status, or null to look it up.
 *
 * @return string The CSS class name corresponding to the device's status.
 */
function get_device_leaf_class(int $host_id, mixed $status = null) : string {
	$status ??= db_fetch_cell_prepared('SELECT status FROM host WHERE id = ?', [$host_id]);

	if (!is_numeric($status)) {
		return '';
	}

	return match ((int) $status) {
		HOST_DOWN       => 'deviceDown',
		HOST_RECOVERING => 'deviceRecovering',
		HOST_UP         => 'deviceUp',
		HOST_UNKNOWN    => 'deviceUnknown',
		HOST_ERROR      => 'deviceError',
		default         => '',
	};
}

/**
 * Draws a DHTML tree level for a given tree ID and parent node.
 *
 * @param int  $tree_id The ID of the tree to draw.
 * @param int  $parent  The ID of the parent node (default is 0).
 * @param bool $editing Whether the tree is in editing mode (default is false).
 *
 * @return array An array of HTML strings representing the DHTML tree level.
 */
function draw_dhtml_tree_level(int $tree_id, int $parent = 0, bool $editing = false) : array {
	$dhtml_tree = [];

	$hierarchy = get_allowed_tree_level($tree_id, $parent, $editing);

	if (cacti_sizeof($hierarchy)) {
		$dhtml_tree[] = "\t\t\t<ul>\n";

		foreach ($hierarchy as $leaf) {
			if ($leaf['host_id'] > 0) {
				$dhtml_tree[] = "\t\t\t\t<li id='tbranch:" . $leaf['id'] . '_thost:' . $leaf['host_id'] . "' data-jstree='{ \"type\" : \"device\" }'>" . htmle(strip_domain($leaf['hostname'])) . "</li>\n";
			} elseif ($leaf['site_id'] > 0) {
				$dhtml_tree[] = "\t\t\t\t<li id='tbranch:" . $leaf['id'] . '_tsite:' . $leaf['site_id'] . "' data-jstree='{ \"type\" : \"site\" }'>" . htmle($leaf['sitename']) . "</a></li>\n";
			} elseif ($leaf['local_graph_id'] > 0) {
				$dhtml_tree[] = "\t\t\t\t<li id='tbranch:" . $leaf['id'] . '_tgraph:' . $leaf['local_graph_id'] . "' data-jstree='{ \"type\" : \"graph\" }'>" . htmle(get_graph_title_cache($leaf['local_graph_id'])) . "</a></li>\n";
			} else {
				$dhtml_tree[] = "\t\t\t\t<li class='jstree-closed' id='tbranch:" . $leaf['id'] . "'>" . htmle($leaf['title']) . "</li>\n";
			}
		}

		$dhtml_tree[] = "\t\t\t</ul>\n";
	}

	return $dhtml_tree;
}

/**
 * Draws a DHTML tree level for graphing.
 *
 * This function generates the HTML structure for a DHTML tree based on the given tree ID and parent node.
 * It includes branches for sites, hosts, and other elements, and returns the generated HTML as an array of strings.
 *
 * @param int $tree_id The ID of the tree to draw.
 * @param int $parent  The ID of the parent node. Defaults to 0.
 *
 * @return array The generated HTML structure as an array of strings.
 */
function draw_dhtml_tree_level_graphing(int $tree_id, int $parent = 0) : array {
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');

	$hierarchy = get_allowed_tree_content($tree_id, $parent);

	$dhtml_tree = [];

	if (cacti_sizeof($hierarchy)) {
		if ($tree_id > 0) {
			$branch_ids = [];
			$host_ids   = [];

			foreach ($hierarchy as $leaf) {
				if ($leaf['site_id'] > 0) {
					continue;
				}

				if ($leaf['host_id'] > 0) {
					$host_ids[] = (int) $leaf['host_id'];
				} else {
					$branch_ids[] = (int) $leaf['id'];
				}
			}

			$branch_children = [];

			if (cacti_sizeof($branch_ids)) {
				$branch_ids = array_values(array_unique($branch_ids));
				$in_sql     = implode(', ', array_fill(0, count($branch_ids), '?'));

				$branch_children = array_rekey(
					db_fetch_assoc_prepared('SELECT parent, COUNT(*) AS totals
						FROM graph_tree_items
						WHERE parent IN (' . $in_sql . ')
						AND local_graph_id = 0
						GROUP BY parent',
						$branch_ids),
					'parent', 'totals'
				);
			}

			$host_statuses = [];

			if (cacti_sizeof($host_ids)) {
				$host_ids = array_values(array_unique($host_ids));
				$in_sql   = implode(', ', array_fill(0, count($host_ids), '?'));

				$host_statuses = array_rekey(
					db_fetch_assoc_prepared('SELECT id, status
						FROM host
						WHERE id IN (' . $in_sql . ')',
						$host_ids),
					'id', 'status'
				);
			}

			$dhtml_tree[] = "\t\t\t<ul>\n";

			foreach ($hierarchy as $leaf) {
				if ($leaf['site_id'] > 0) {  // It's a site
					$sub_items = create_site_branch($leaf);
				} elseif ($leaf['host_id'] > 0) {  // It's a host
					$status    = $host_statuses[$leaf['host_id']] ?? null;
					$sub_items = create_host_branch($leaf, -1, -1, $status);
				} else { // It's not a host
					$children  = (int) ($branch_children[$leaf['id']] ?? 0);
					$sub_items = create_branch($leaf, $children);
				}

				foreach ($sub_items as $item) {
					$dhtml_tree[] = $item;
				}
			}

			$dhtml_tree[] = "\t\t\t</ul>\n";
		} else {
			$dhtml_tree[] = "<ul>\n";

			foreach ($hierarchy as $h) {
				$dhtml_tree[] = "<li id='tree_anchor-" . $h['tree_id'] . "' data-jstree='{ \"type\" : \"tree\" }' class='jstree-closed'><a href='" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tree_anchor-' . $h['tree_id'] . '&site_id=-1&host_id=-1&host_template_id=-1&hgd=') . "'>" . htmle($h['title']) . "</a></li>\n";
			}

			$dhtml_tree[] = "</ul>\n";
		}
	}

	return $dhtml_tree;
}

/**
 * Creates a site branch in the DHTML tree structure.
 *
 * This function generates a hierarchical tree structure for a given site,
 * including its devices and graph templates.
 *
 * @param array $leaf An associative array containing site information.
 *
 * @return array An array of strings representing the DHTML tree structure.
 */
function create_site_branch(array $leaf) : array {
	global $unique_id;

	$unique_id++;

	$dhtml_tree   = [];

	$dhtml_tree[] = "\t\t\t\t<li id='tbranch-" . $leaf['id'] . '-site-' . $leaf['site_id'] . "' data-jstree='{ \"type\" : \"site\" }'><a href=\"" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&site_id=' . $leaf['site_id'] . '&host_id=-1&host_template_id=-1&hgd=') . '">' . htmle($leaf['sitename']) . "</a>\n";

	$devices = get_allowed_site_devices($leaf['site_id'], '', 'ht.name ASC, h1.description ASC');
	$ht_name = '';

	if (cacti_sizeof($devices)) {
		$dhtml_tree[] = "\t\t\t\t\t<ul>\n";

		foreach ($devices as $d) {
			if ($ht_name != $d['host_template_name']) {
				if ($ht_name != '') {
					$dhtml_tree[] = "</ul></li>\n";
				}

				$dhtml_tree[] = "\t\t\t\t\t\t<li id='tbranch-" . $leaf['id'] . '-site-' . $leaf['site_id'] . '-ht-' . $d['host_template_id'] . "' data-jstree='{ \"type\" : \"host_template\" }'><a href='" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&site_id=' . $leaf['site_id'] . '&host_template_id=' . $d['host_template_id'] . '&host_id=-1&hgd=') . "'>" . htmle($d['host_template_name']) . "</a><ul>\n";
			}

			$hleaf             = $leaf;
			$hleaf['hostname'] = strip_domain($d['description']);
			$hleaf['host_id']  = $d['id'];

			$host_status = $d['status'] ?? null;

			foreach (create_host_branch($hleaf, $leaf['site_id'], $d['host_template_id'], $host_status) as $item) {
				$dhtml_tree[] = $item;
			}

			$ht_name = $d['host_template_name'];
		}
		$dhtml_tree[] = "</ul></li>\n";

		$dhtml_tree[] = "\t\t\t\t\t</ul>\n";
	}

	// suppress total rows collection
	$total_rows = -1;

	$graph_templates = get_allowed_graph_templates('h.site_id=' . $leaf['site_id'], 'name', '', $total_rows);

	if (cacti_sizeof($graph_templates)) {
		$dhtml_tree[] = "\t\t\t\t\t\t<ul>\n";
		$dhtml_tree[] = "\t\t\t\t\t\t\t<li id='tbranch-" . $leaf['id'] . '-site-' . $leaf['site_id'] . '-gts' . "' data-jstree='{ \"type\" : \"graph_templates\" }'><a href='" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&site_id=' . $leaf['site_id'] . '&gti=-1&host_id=-1&host_template_id=-1&hgd=') . "'>" . __('Graph Templates') . "</a>\n";
		$dhtml_tree[] = "\t\t\t\t\t\t\t<ul>\n";

		foreach ($graph_templates as $graph_template) {
			$dhtml_tree[] = "\t\t\t\t\t\t\t\t<li id='tbranch-" . $leaf['id'] . '-site-' . $leaf['site_id'] . '-gts-gt-' . $graph_template['id'] . "' data-jstree='{ \"type\" : \"graph_template\" }'><a href='" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&site_id=' . $leaf['site_id'] . '&gti=' . $graph_template['id'] . '&host_id=' . $leaf['host_id'] . '&host_template_id=-1&hgd=gt:' . $graph_template['id']) . "'>" . htmle($graph_template['name']) . "</a></li>\n";
		}

		$dhtml_tree[] = "\t\t\t\t\t\t\t</ul>\n";
		$dhtml_tree[] = "\t\t\t\t\t\t</li>\n";
		$dhtml_tree[] = "\t\t\t\t\t</ul>\n";
	}

	$dhtml_tree[] = "\t\t\t\t</li>\n";

	return $dhtml_tree;
}

/**
 * Creates a branch in the DHTML tree structure.
 *
 * This function generates a list item (`<li>`) element for a given leaf node
 * in the tree. It checks if the leaf node has children and assigns the appropriate
 * CSS class to indicate whether the node is closed or not. The function also
 * constructs a URL for the leaf node and escapes it for HTML output.
 *
 * @param array    $leaf     An associative array representing the leaf node.
 * @param int|null $children The pre-fetched child count, or null to look it up.
 *
 * @return array An array containing the generated HTML for the leaf node.
 */
function create_branch(array $leaf, ?int $children = null) : array {
	$dhtml_tree = [];

	$children ??= (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM graph_tree_items
		WHERE parent = ?
		AND local_graph_id=0',
		[$leaf['id']]);

	$dhtml_tree[] = "\t\t\t\t<li id='tbranch-" . $leaf['id'] . "' " . ($children > 0 ? "class='jstree-closed'" : '') . '><a href="' . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&site_id=-1&host_id=-1&host_template_id=-1&hgd=') . '">' . htmle($leaf['title']) . "</a></li>\n";

	return $dhtml_tree;
}

/**
 * Creates a host branch in the DHTML tree structure.
 *
 * @param array $leaf        The leaf node containing host information.
 * @param int   $site_id     The site ID associated with the host (default is -1).
 * @param int   $ht          The host template ID (default is -1).
 * @param mixed $host_status The pre-fetched host status, or null to look it up.
 *
 * @return array The DHTML tree structure with the host branch added.
 */
function create_host_branch(array $leaf, int $site_id = -1, int $ht = -1, mixed $host_status = null) : array {
	global $unique_id;

	$unique_id++;

	if (isset($leaf['host_id']) && $leaf['host_id'] > 0) {
		$class = get_device_leaf_class($leaf['host_id'], $host_status);
	} else {
		$class = '';
	}

	$dhtml_tree   = [];
	$dhtml_tree[] = "\t\t\t\t<li id='tbranch-" . $leaf['id'] . ($site_id > 0 ? '-site-' . $site_id : '') . ($ht > 0 ? '-ht-' . $ht : '') . '-host-' . $leaf['host_id'] . '-uid-' . $unique_id . "' data-jstree='{ \"type\" : \"device\" }'><a class='$class' href=\"" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&host_id=' . $leaf['host_id'] . '&site_id=' . $site_id . '&host_template_id=' . $ht . '&hgd=') . '">' . htmle(strip_domain($leaf['hostname'])) . "</a>\n";

	if (read_user_setting('expand_hosts') == 'on') {
		if ($leaf['host_grouping_type'] == HOST_GROUPING_DATA_QUERY_INDEX) {
			$dhtml_tree[] = "\t\t\t\t\t<ul>\n";

			foreach (create_data_query_branch($leaf, $site_id, $ht) as $item) {
				$dhtml_tree[] = $item;
			}

			$dhtml_tree[] = "\t\t\t\t\t</ul>\n";
		} elseif ($leaf['host_grouping_type'] == HOST_GROUPING_GRAPH_TEMPLATE) {
			$dhtml_tree[] = "\t\t\t\t\t<ul>\n";

			foreach (create_graph_template_branch($leaf, $site_id, $ht) as $item) {
				$dhtml_tree[] = $item;
			}

			$dhtml_tree[] = "\t\t\t\t\t</ul>\n";
		} else {
			$dhtml_tree[] = "\t\t\t\t\t<ul>\n";

			foreach (create_graph_template_branch($leaf, $site_id, $ht) as $item) {
				$dhtml_tree[] = $item;
			}

			$dhtml_tree[] = "\t\t\t\t\t</ul>\n";
			$dhtml_tree[] = "\t\t\t\t\t<ul>\n";

			foreach (create_data_query_branch($leaf, $site_id, $ht) as $item) {
				$dhtml_tree[] = $item;
			}

			$dhtml_tree[] = "\t\t\t\t\t</ul>\n";
		}
	}

	$dhtml_tree[] = "\t\t\t\t</li>\n";

	return $dhtml_tree;
}

/**
 * Creates a branch of graph templates for a given host in a DHTML tree structure.
 *
 * @param array $leaf    An associative array containing information about the host.
 * @param int   $site_id Optional. The ID of the site. Default is -1.
 * @param int   $ht      Optional. The ID of the host template. Default is -1.
 *
 * @return array An array of HTML list items representing the graph templates.
 */
function create_graph_template_branch(array $leaf, int $site_id = -1, int $ht = -1) : array {
	global $unique_id;

	$dhtml_tree = [];

	// suppress total rows collection
	$total_rows = -1;

	$graph_templates = get_allowed_graph_templates('gl.host_id=' . $leaf['host_id'], 'name', '', $total_rows);

	if (cacti_sizeof($graph_templates)) {
		foreach ($graph_templates as $graph_template) {
			$unique_id++;

			$dhtml_tree[] = "\t\t\t\t\t\t<li id='tbranch-" . $leaf['id'] . ($site_id > 0 ? '-site-' . $site_id . ($ht > 0 ? '-ht-' . $ht : '') . '-host-' . $leaf['host_id'] : '') . '-gt-' . $graph_template['id'] . "-uid-$unique_id' data-jstree='{ \"type\" : \"graph_template\" }'><a href='" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&host_id=' . $leaf['host_id'] . '&site_id=' . $site_id . '&host_template_id=' . $ht . '&hgd=gt:' . $graph_template['id']) . "'>" . htmle($graph_template['name']) . "</a></li>\n";
		}
	}

	return $dhtml_tree;
}

/**
 * Creates a data query branch for a given leaf and site.
 *
 * This function generates a hierarchical tree structure for data queries
 * associated with a specific host. It supports both query-based and non-query-based
 * data sources and includes options for sorting and filtering based on user settings.
 *
 * @param array $leaf    The leaf node containing host information.
 * @param int   $site_id The site ID (default is -1).
 * @param int   $ht      The host template ID (default is -1).
 *
 * @return array The generated DHTML tree structure.
 */
function create_data_query_branch(array $leaf, int $site_id = -1, int $ht = -1) : array {
	global $unique_id;

	$dhtml_tree = [];

	$data_queries = db_fetch_assoc_prepared('SELECT sq.id, sq.name
		FROM graph_local AS gl
		INNER JOIN snmp_query AS sq
		ON gl.snmp_query_id=sq.id
		AND gl.host_id = ?
		GROUP BY sq.id
		ORDER BY sq.name',
		[$leaf['host_id']]);

	array_push($data_queries, [
		'id'   => '0',
		'name' => __('Non Query Based')
	]);

	if (cacti_sizeof($data_queries)) {
		if ($leaf['host_id'] > 0) {
			$ntg_where = 'gl.host_id=' . (int) $leaf['host_id'] . ' AND gl.snmp_query_id=0';
		} else {
			$ntg_where = 'gl.snmp_query_id=0';
		}

		// the non query based branch is drawn when any such graph or aggregate
		// exists, so one row of either answers it, in any order
		$total_rows = 0;
		$ntg        = get_allowed_graphs($ntg_where, '', '1', $total_rows);

		if (!cacti_sizeof($ntg) && read_user_setting('show_aggregates', 'on') == 'on') {
			$ntg = get_allowed_aggregate_graphs($ntg_where, '', '1', $total_rows);
		}

		foreach ($data_queries as $data_query) {
			if ($data_query['id'] == 0) {
				$non_tg = $ntg;
				$sfd    = [];
			} else {
				$non_tg = [];

				// fetch a list of field names that are sorted by the preferred sort field
				$sfd = get_formatted_data_query_indexes($leaf['host_id'], $data_query['id']);
			}

			if (($data_query['id'] == 0 && cacti_sizeof($non_tg)) || ($data_query['id'] > 0 && cacti_sizeof($sfd))) {
				$unique_id++;

				$dhtml_tree[] = "\t\t\t\t\t\t<li id='tbranch-" . $leaf['id'] . ($site_id > 0 ? '-site-' . $site_id . ($ht > 0 ? '-ht-' . $ht : '') . '-host-' . $leaf['host_id'] : '') . '-dq-' . $data_query['id'] . "-uid-$unique_id' data-jstree='{ \"type\" : \"data_query\" }'><a class='treepick' href=\"" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&host_id=' . $leaf['host_id'] . '&site_id=' . $site_id . '&host_template_id=' . $ht . '&hgd=dq:' . $data_query['id']) . '">' . htmle($data_query['name']) . "</a>\n";

				if ($data_query['id'] > 0) {
					$dhtml_tree[] = "\t\t\t\t\t\t\t<ul>\n";

					foreach ($sfd as $snmp_index => $sort_field_value) {
						$unique_id++;

						$dhtml_tree[] = "\t\t\t\t\t\t\t\t<li id='tbranch-" . $leaf['id'] . ($site_id > 0 ? '-site-' . $site_id . ($ht > 0 ? '-ht-' . $ht : '') . '-host-' . $leaf['host_id'] : '') . '-dq-' . $data_query['id'] . '-' . urlencode($snmp_index) . "-uid-$unique_id' data-jstree='{ \"type\" : \"graph\" }'><a class='treepick' href='" . htmle(CACTI_PATH_URL . 'graph_view.php?action=tree&node=tbranch-' . $leaf['id'] . '&host_id=' . $leaf['host_id'] . '&site_id=' . $site_id . '&host_template_id=' . $ht . '&hgd=dqi:' . $data_query['id'] . ':' . rawurlencode((string) $snmp_index)) . "'>" . htmle($sort_field_value) . "</a></li>\n";
					}

					$dhtml_tree[] = "\t\t\t\t\t\t\t</ul>\n";
					$dhtml_tree[] = "\t\t\t\t\t\t</li>\n";
				}
			}
		}
	}

	$dhtml_tree[] = "\t\t\t\t\t\t</li>\n";

	return $dhtml_tree;
}

/**
 * Creates a DHTML tree structure.
 *
 * This function generates a DHTML tree structure by retrieving a list of allowed trees
 * and marking each tree as true in the resulting array.
 *
 * @return array An associative array where the keys are tree identifiers prefixed with 'tree:'
 *               and the values are set to true.
 */
function create_dhtml_tree() : array {
	$dhtml_tree = [];

	$tree_list = get_allowed_trees();

	if (cacti_sizeof($tree_list)) {
		foreach ($tree_list as $tree) {
			$dhtml_tree['tree:' . $tree['id']] = true;
		}
	}

	return $dhtml_tree;
}

function create_tree_filter() : array {
	global $item_rows;

	$all     = ['-1' => __('All')];
	$any     = ['-1' => __('Any')];
	$none    = ['0'  => __('None')];

	// unset the ordering if we have a setup that does not support ordering
	if (isrv('graph_template_id')) {
		if (str_contains(gnrv('graph_template_id'), ',') || gnrv('graph_template_id') <= 0) {
			srv('graph_order', '');
			srv('graph_source', '');
		}
	}

	if (gfrv('host_id') == 0) {
		$templates = get_allowed_graph_templates_normalized('gl.host_id=0', 'name', '', $total_rows);
	} elseif (gfrv('host_id') > 0) {
		$templates = get_allowed_graph_templates_normalized('gl.host_id=' . gfrv('host_id'), 'name', '', $total_rows);
	} elseif (gfrv('host_template_id') > 0) {
		// Site Branch drilled into by Device Template: limit the Graph Templates to
		// those present on that Device Template's devices (within the Site when set)
		$device_where = 'host_template_id=' . gfrv('host_template_id');

		if (gfrv('site_id') > 0) {
			$device_where .= ' AND site_id=' . gfrv('site_id');
		}

		$templates = get_allowed_graph_templates_normalized('gl.host_id IN (SELECT id FROM host WHERE ' . $device_where . ')', 'name', '', $total_rows);
	} else {
		$templates = get_allowed_graph_templates_normalized('', 'name', '', $total_rows);
	}

	$normalized_templates = [];

	if (cacti_sizeof($templates)) {
		foreach ($templates as $t) {
			$normalized_templates[$t['id']] = $t['name'];
		}
	}

	$columns = [
		'1' => __('%d Column', 1),
		'2' => __('%d Columns', 2),
		'3' => __('%d Columns', 3),
		'4' => __('%d Columns', 4),
		'5' => __('%d Columns', 5),
		'6' => __('%d Columns', 6)
	];

	$normalized_templates = $all + $none + $normalized_templates;

	$metrics_array = html_graph_order_filter_array();

	if (isrv('business_hours')) {
		$business_hours = gnrv('business_hours');
	} else {
		$business_hours = read_user_setting('show_business_hours') == 'on' ? 'true' : 'false';
	}

	if (isrv('thumbnails')) {
		$thumbnails = gnrv('thumbnails');
	} else {
		$thumbnails = read_user_setting('thumbnail_section_tree') == 'on' ? 'true' : 'false';
	}

	$filters = [
		'rows' => [
			[
				'rfilter' => [
					'method'         => 'textbox',
					'friendly_name'  => __('Search'),
					'filter'         => FILTER_VALIDATE_IS_REGEX,
					'placeholder'    => __('Enter a search term'),
					'size'           => '55',
					'default'        => '',
					'pageset'        => true,
					'max_length'     => '120',
					'value'          => ''
				]
			],
			[
				'graph_template_id' => [
					'method'            => 'drop_multi',
					'bar'               => true,
					'friendly_name'     => __('Template'),
					'filter'            => FILTER_VALIDATE_REGEXP,
					'filter_options'    => ['options' => ['regexp' => '/^(cg_[0-9]+|dq_[0-9]+|-?[0-9]+)(,(cg_[0-9]+|dq_[0-9]+|-?[0-9]+))*$/']],
					'default'           => '-1',
					'dynamic'           => false,
					'class'             => 'select2-multi-count',
					'select_all_text'   => __('All Graph Templates'),
					'select_count_text' => __('Templates Selected'),
					'select_all_value'  => '-1',
					'pageset'           => true,
					'array'             => $normalized_templates,
					'value'             => gnrv('graph_template_id')
				],
			],
			[
				'graphs' => [
					'method'        => 'drop_array',
					'friendly_name' => __('Graphs'),
					'filter'        => FILTER_VALIDATE_INT,
					'default'       => '-1',
					'pageset'       => true,
					'array'         => $item_rows,
					'value'         => ''
				],
				'columns' => [
					'method'        => 'drop_array',
					'friendly_name' => __('Columns'),
					'filter'        => FILTER_VALIDATE_INT,
					'default'       => read_user_setting('num_columns_tree', '2'),
					'pageset'       => true,
					'array'         => $columns,
					'value'         => read_user_setting('num_columns_tree', '2')
				],
				'thumbnails' => [
					'method'         => 'filter_checkbox',
					'friendly_name'  => __('Thumbnails'),
					'filter'         => FILTER_VALIDATE_REGEXP,
					'filter_options' => ['options' => ['regexp' => '/^(true|false)$/']],
					'default'        => read_user_setting('thumbnail_section_tree') == 'on' ? 'true' : 'false',
					'value'          => $thumbnails
				],
				'business_hours' => [
					'method'         => 'filter_checkbox',
					'friendly_name'  => __('Business Hours'),
					'filter'         => FILTER_VALIDATE_REGEXP,
					'filter_options' => ['options' => ['regexp' => '/^(true|false)$/']],
					'default'        => read_user_setting('show_business_hours') == 'on' ? 'true' : 'false',
					'value'          => $business_hours
				]
			],
			[
				'timespan' => [
					'method'         => 'timespan',
					'refresh'        => true,
					'clear'          => true,
					'shifter'        => true,
				],
				'node' => [
					'method'         => 'validate',
					'filter'         => FILTER_CALLBACK,
					'filter_options' => ['options' => 'validate_tree_node', 'flags' => FILTER_REQUIRE_SCALAR],
					'pageset'        => true,
					'default'        => ''
				],
				'site_id' => [
					'method'         => 'validate',
					'filter'         => FILTER_VALIDATE_INT,
					'default'        => '-1'
				],
				'host_id' => [
					'method'         => 'validate',
					'filter'         => FILTER_VALIDATE_INT,
					'default'        => '-1'
				],
				'host_template_id'   => [
					'method'         => 'validate',
					'filter'         => FILTER_VALIDATE_INT,
					'default'        => '-1'
				],
				'hgd' => [
					'method'         => 'validate',
					'filter'         => FILTER_CALLBACK,
					'filter_options' => ['options' => 'sanitize_search_string', 'flags' => FILTER_REQUIRE_SCALAR],
					'pageset'        => true,
					'default'        => '',
				],
			]
		],
		'buttons' => [
			'go' => [
				'method'   => 'submit',
				'display'  => __('Go'),
				'title'    => __('Apply filter to table'),
				'callback' => 'applyGraphFilter()'
			],
			'clear' => [
				'method'   => 'button',
				'display'  => __('Clear'),
				'title'    => __('Reset filter to default values'),
				'callback' => 'clearGraphFilter()'
			]
		]
	];

	if (cacti_sizeof($metrics_array)) {
		$filters['rows'][1] += $metrics_array;
	}

	if (is_view_allowed('graph_settings')) {
		$filters['buttons']['save'] = [
			'method'   => 'button',
			'display'  => __('Save'),
			'title'    => __('Save filter to the database'),
			'callback' => 'saveGraphFilter("treeview")'
		];
	}

	return $filters;
}

function draw_tree_filter(bool $render = false) : void {
	$header = __('Graph Tree Filters') . (gnrv('rfilter') != '' ? ' [ ' . __('Filter') . " '" . htmlerv('rfilter') . "' " . __('Applied') . ' ]' : '');

	// create the page filter
	$filters                = create_tree_filter();
	$pageFilter             = new CactiTableFilter($header, 'graph_view.php', 'form_graph_view', 'sess_tview', '', false, false);
	$pageFilter->rows_label = __('Graphs');
	$pageFilter->set_filter_array($filters);
	$pageFilter->inject_content = inject_realtime_form();

	if ($render) {
		$pageFilter->render();
	} else {
		$pageFilter->sanitize();
	}
}

/**
 * Parses the tree host grouping selector ('hgd') into its parts.
 *
 * Accepts 'gt:<id>', 'dq:<id>' and 'dqi:<id>[:<index>]'. Anything else, including
 * a missing or non-numeric id, returns an empty type so callers fall back to the
 * ungrouped view rather than passing a null or non-numeric value to typed functions.
 *
 * @param mixed $host_group_data The raw 'hgd' value.
 *
 * @return array{type: string, id: int, index: string}
 */
function html_tree_parse_host_group_data(mixed $host_group_data) : array {
	$result = ['type' => '', 'id' => 0, 'index' => ''];

	if (!is_string($host_group_data) || $host_group_data === '') {
		return $result;
	}

	// an index such as an IPv6 or MAC address has colons of its own
	$parts = explode(':', $host_group_data, 3);

	if (!in_array($parts[0], ['gt', 'dq', 'dqi'], true) || !isset($parts[1]) || !ctype_digit($parts[1])) {
		return $result;
	}

	$result['type'] = $parts[0];
	$result['id']   = (int) $parts[1];

	if ($parts[0] == 'dqi') {
		$result['index'] = $parts[2] ?? '';
	}

	return $result;
}

/**
 * Generates the right pane tree structure for the given tree and leaf IDs.
 *
 * This function constructs the right pane tree structure for a given tree and leaf ID,
 * including various filters and options for graph templates, host templates, sites, and more.
 * It also handles the display of graph filters, timespan selectors, and other UI elements.
 *
 * @param int    $tree_id         The ID of the tree to generate the right pane for.
 * @param int    $leaf_id         The ID of the leaf to generate the right pane for.
 * @param string $host_group_data The host group data string, which can include graph template IDs, data query IDs, and data query indexes.
 */
function grow_right_pane_tree(int $tree_id, int $leaf_id, string $host_group_data) : void {
	global $current_user, $graphs_per_page, $graph_timeshifts;

	include(CACTI_PATH_INCLUDE . '/global_arrays.php');
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');
	include_once(CACTI_PATH_LIBRARY . '/html_utility.php');

	if (empty($tree_id)) {
		return;
	}

	draw_tree_filter(true);

	if (empty($leaf_id)) {
		$leaf_id = 0;
	}

	$sql_where            = '';
	$sql_join             = '';
	$title                = '';
	$host_name            = '';
	$site_name            = '';
	$host_template_name   = '';
	$title_delimiter      = '';
	$host_group_data_name = '';
	$graph_template_id    = '-1';
	$data_query_id        = '-1';
	$data_query_index     = '';
	$leaf_names           = [];

	$leaf = db_fetch_row_prepared('SELECT
		title, host_id, site_id, host_grouping_type, parent
		FROM graph_tree_items
		WHERE id = ?',
		[$leaf_id]);

	$leaf_type = api_tree_get_item_type($leaf_id);

	// get information for the headers
	$tree_name = db_fetch_cell_prepared('SELECT name
		FROM graph_tree
		WHERE id = ?',
		[$tree_id]);

	if (isset($leaf['title']) && $leaf['title'] != '') {
		$leaf_names[] = $leaf['title'];
	}

	if (($leaf_type == 'site' || $leaf_type == 'host') && $leaf['parent'] != 0) {
		$parent     = $leaf['parent'];
		$leaf_names = [];
		$visited    = [];

		// stop at the root, a missing parent, or a stored parent cycle
		while ($parent != 0 && !isset($visited[$parent])) {
			$visited[$parent] = true;

			$pleaf = db_fetch_row_prepared('SELECT * FROM graph_tree_items
				WHERE id = ?',
				[$parent]);

			if (cacti_sizeof($pleaf)) {
				$leaf_names[] = $pleaf['title'];
				$parent       = $pleaf['parent'];
			} else {
				break;
			}
		}
	}

	if (!empty($leaf_id)) {
		$host_name = db_fetch_cell_prepared('SELECT description
			FROM host
			WHERE id = ?',
			[$leaf['host_id']]);

		$site_name = db_fetch_cell_prepared('SELECT name
			FROM sites
			WHERE id = ?',
			[$leaf['site_id']]);
	}

	if (isrv('host_id') && gfrv('host_id') > 0 && $host_name == '' && is_device_allowed((int) grv('host_id'))) {
		$host_name = db_fetch_cell_prepared('SELECT description
			FROM host
			WHERE id = ?',
			[grv('host_id')]);
	}

	$total_rows = 0;

	if (isrv('site_id') && gfrv('site_id') > 0 && $site_name == '' && cacti_sizeof(get_allowed_sites('', 'name', '', $total_rows, 0, (int) grv('site_id')))) {
		$site_name = db_fetch_cell_prepared('SELECT name
			FROM sites
			WHERE id = ?',
			[grv('site_id')]);
	}

	if (isrv('host_template_id') && gfrv('host_template_id') > 0) {
		$host_template_name = db_fetch_cell_prepared('SELECT name
			FROM host_template
			WHERE id = ?',
			[grv('host_template_id')]);
	}

	$host_group = html_tree_parse_host_group_data($host_group_data);

	if ($host_group['type'] == 'gt') {
		$name = db_fetch_cell_prepared('SELECT name
			FROM graph_templates
			WHERE id = ?',
			[$host_group['id']]);

		$host_group_data_name = '<i class="bold">' . __('Graph Template:') . '</i> ' . htmle($name);
		$graph_template_id    = (string) $host_group['id'];
	} elseif ($host_group['type'] == 'dq') {
		$name = db_fetch_cell_prepared('SELECT name
			FROM snmp_query
			WHERE id = ?',
			[$host_group['id']]);

		$host_group_data_name = '<i class="bold">' . __('Graph Template:') . '</i> ' . (empty($host_group['id']) ? __('Non Query Based') : htmle($name));
		$data_query_id        = $host_group['id'];
	} elseif ($host_group['type'] == 'dqi') {
		$name = db_fetch_cell_prepared('SELECT name
			FROM snmp_query
			WHERE id = ?',
			[$host_group['id']]);

		$data_query_id        = $host_group['id'];
		$data_query_index     = $host_group['index'];
		$index_label          = $data_query_index === '' ? __('Template Based') : get_formatted_data_query_index($leaf['host_id'], $data_query_id, $data_query_index);

		// An index is plain text, even when it contains a literal HTML entity.
		$host_group_data_name = '<i class="bold">' . __('Graph Template:') . '</i> ' . (empty($data_query_id) ? __('Non Query Based') : htmle($name)) . '-> ' . htmlspecialchars($index_label, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
	}

	if ($tree_name != '') {
		$title .= $title_delimiter . '<i class="bold">' . __('Tree:') . '</i> ' . htmle($tree_name);
		$title_delimiter = ' > ';
	}

	if ($site_name != '') {
		$title .= $title_delimiter . '<i class="bold">' . __('Site:') . '</i>&nbsp;' . htmle($site_name);
		$title_delimiter = ' > ';
	}

	if (cacti_sizeof($leaf_names)) {
		foreach ($leaf_names as $leaf_name) {
			$title .= $title_delimiter . '<i class="bold">' . __('Leaf:') . '</i> ' . htmle($leaf_name);
			$title_delimiter = ' > ';
		}
	}

	if ($host_template_name != '') {
		$title .= $title_delimiter . '<i class="bold">' . __('Device Template:') . '</i> ' . htmle($host_template_name);
		$title_delimiter = ' > ';
	}

	if ($host_name != '') {
		$title .= $title_delimiter . '<i class="bold">' . __('Device:') . '</i> ' . htmle($host_name);
		$title_delimiter = ' > ';
	}

	if ($host_group_data_name != '') {
		$title .= $title_delimiter . ' ' . $host_group_data_name;
		$title_delimiter = ' > ';
	}

	if (grv('graphs') == '-1') {
		$raw_graph_rows = read_user_setting('treeview_graphs_per_page', read_config_option('treeview_graphs_per_page') ?? 10);
	} else {
		$raw_graph_rows = grv('graphs');
	}

	$graph_rows = filter_var($raw_graph_rows, FILTER_VALIDATE_INT);

	if ($graph_rows === false || $graph_rows < 1 || $graph_rows > 1000) {
		$graph_rows = 10;
	}

	?>
	<script type='text/javascript'>

	var graph_start = <?php print get_current_graph_start(); ?>;
	var graph_end   = <?php print get_current_graph_end(); ?>;
	var timeOffset  = <?php print date('Z'); ?>;
	var pageAction  = 'tree';
	var graphPage   = '<?php print CACTI_PATH_URL; ?>graph_view.php';
	var hgd         = <?php print cacti_js_encode($host_group_data); ?>;
	var date1Open   = false;
	var date2Open   = false;

	function initPage() {
		$('#startDate').click(function() {
			if (date1Open) {
				date1Open = false;
				$('#date1').datetimepicker('hide');
			} else {
				date1Open = true;
				$('#date1').datetimepicker('show');
			}
		});

		$('#endDate').click(function() {
			if (date2Open) {
				date2Open = false;
				$('#date2').datetimepicker('hide');
			} else {
				date2Open = true;
				$('#date2').datetimepicker('show');
			}
		});

		$('#date1').datetimepicker({
			minuteGrid: 10,
			stepMinute: 1,
			showAnim: 'slideDown',
			numberOfMonths: 1,
			timeFormat: 'HH:mm',
			dateFormat: 'yy-mm-dd',
			showButtonPanel: false
		});

		$('#date2').datetimepicker({
			minuteGrid: 10,
			stepMinute: 1,
			showAnim: 'slideDown',
			numberOfMonths: 1,
			timeFormat: 'HH:mm',
			dateFormat: 'yy-mm-dd',
			showButtonPanel: false
		});

		var navBar = <?php print cacti_js_encode("<div id='navBar' class='navBar'>" . draw_navigation_text() . '</div>'); ?>;
		if (navBar != '') {
			$('#navBar').replaceWith(DOMPurify.sanitize(navBar));
		}

		setupBreadcrumbs();
	}

	$(function() {
		$('#go').rebind('click', function(event) {
			event.preventDefault();
			applyGraphFilter();
		});

		$('#clear').rebind('click', function() {
			clearGraphFilter();
		});

		$('#save').rebind('click', function() {
			 saveGraphFilter('tree');
		});

		$.when(initPage()).done(function() {
			initializeGraphs();
		});
	});

	</script>
	<?php
	html_spikekill_js();

	api_plugin_hook_function('graph_tree_page_buttons',
		[
			'treeid'    => $tree_id,
			'leafid'    => $leaf_id,
			'mode'      => 'tree',
			'timespan'  => $_SESSION['sess_current_timespan'],
			'starttime' => get_current_graph_start(),
			'endtime'   => get_current_graph_end()
		]
	);

	$graph_list = [];

	if (($leaf_type == 'header') || (empty($leaf_id))) {
		$sql_where = '';

		if (grv('rfilter') != '') {
			$sql_where .= ' (gtg.title_cache RLIKE ' . db_qstr(grv('rfilter')) . ' OR gtg.title RLIKE ' . db_qstr(grv('rfilter')) . ')';
		}

		if (isrv('graph_template_id') && grv('graph_template_id') != '' && grv('graph_template_id') != -1) {
			$graph_templates = html_transform_graph_template_ids(grv('graph_template_id'));

			$sql_where .= ($sql_where != '' ? ' AND ' : '') . ' ' . db_in_clause('gl.graph_template_id', $graph_templates);
		}

		$graph_list = get_allowed_tree_header_graphs($tree_id, $leaf_id, $sql_where);
	} elseif ($leaf_type == 'host') {
		if ($graph_template_id == '-1') {
			$graph_template_id = grv('graph_template_id');
		}

		$graph_list = get_host_graph_list($leaf['host_id'], $graph_template_id, $data_query_id, $leaf['host_grouping_type'], $data_query_index);
	} elseif ($leaf_type == 'site') {
		$sql_where = '';

		if (isrv('site_id') && gfrv('site_id') > 0) {
			$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'h.site_id = ' . grv('site_id');
		}

		if (isrv('host_template_id') && gfrv('host_template_id') > 0) {
			$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'h.host_template_id = ' . grv('host_template_id');
		}

		if (isrv('host_id') && gfrv('host_id') > 0) {
			$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'gl.host_id = ' . grv('host_id');
		}

		$host_group = html_tree_parse_host_group_data(grv('hgd'));

		switch($host_group['type']) {
			case 'gt':
				$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'gl.graph_template_id = ' . $host_group['id'];

				break;
			case 'dq':
				$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'gl.snmp_query_id = ' . $host_group['id'];

				break;
			case 'dqi':
				$dqi = db_qstr($host_group['index']);
				$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'gl.snmp_query_id = ' . $host_group['id'] . ' AND snmp_index = ' . $dqi;

				break;
			default:
				break;
		}

		if (grv('rfilter') != '') {
			$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(gtg.title_cache RLIKE ' . db_qstr(grv('rfilter')) . ')';
		}

		if (isrv('graph_template_id') && grv('graph_template_id') != '' && grv('graph_template_id') != -1) {
			$graph_templates = html_transform_graph_template_ids(grv('graph_template_id'));

			$sql_where .= ($sql_where != '' ? ' AND ' : '') . db_in_clause('gl.graph_template_id', $graph_templates);
		}

		if (read_config_option('dsstats_enable') == 'on' && grv('graph_source') != '' && grv('graph_order') != '') {
			$sql_order = [
				'data_source' => grv('graph_source'),
				'order'       => grv('graph_order'),
				'start_time'  => get_current_graph_start(),
				'end_time'    => get_current_graph_end(),
				'cf'          => grv('cf'),
				'measure'     => grv('measure')
			];
		} else {
			$sql_order = 'gtg.title_cache';
		}

		$graphs = get_allowed_graphs($sql_where, $sql_order);

		if (read_user_setting('show_aggregates', 'on') == 'on') {
			$agg = get_allowed_aggregate_graphs($sql_where);
		} else {
			$agg = [];
		}

		$graphs = array_merge($graphs, $agg);

		// let's sort the graphs naturally
		usort($graphs, naturally_sort_graphs(...));

		if (cacti_sizeof($graphs)) {
			foreach ($graphs as $graph) {
				array_push($graph_list, $graph);
			}
		}
	}

	$total_rows = cacti_sizeof($graph_list);

	// generate page list
	$nav = html_nav_bar(CACTI_PATH_URL . 'graph_view.php?action=tree_content&tree_id=' . $tree_id . '&leaf_id=' . $leaf_id . '&node=' . grv('node') . '&hgd=' . rawurlencode($host_group_data), MAX_DISPLAY_PAGES, grv('page'), $graph_rows, $total_rows, grv('columns'), __('Graphs'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	// start graph display
	print "<div class='tableHeaderGraph left'><span>$title</span></div>";

	$i = $graph_rows * (grv('page') - 1);

	$last_graph = $i + $graph_rows;

	$new_graph_list = [];

	while ($i < $total_rows && $i < $last_graph) {
		$new_graph_list[] = $graph_list[$i];
		$i++;
	}

	if (grv('thumbnails') == 'true' || grv('thumbnails') == 'on') {
		html_graph_thumbnail_area($new_graph_list, '', 'view_type=tree&graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', grv('columns'), $tree_id, $leaf_id);
	} else {
		html_graph_area($new_graph_list, '', 'view_type=tree&graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', grv('columns'), $tree_id, $leaf_id);
	}

	if (!empty($leaf_id)) {
		api_plugin_hook_function('tree_after', $host_name . ',' . gnrv('leaf_id'));
	}

	api_plugin_hook_function('tree_view_page_end');

	html_end_box(false, true);

	if ($total_rows) {
		print $nav;
	}
}

/**
 * Retrieves a list of graphs for a given host, graph template, and data query.
 *
 * @param int    $host_id            The ID of the host.
 * @param string $graph_template_id  The ID(s) of the graph template(s).
 * @param int    $data_query_id      The ID of the data query.
 * @param string $host_grouping_type The type of host grouping (optional).
 * @param string $data_query_index   The index of the data query (optional).
 *
 * @return array An array of graphs for the specified host, graph template, and data query.
 */
function get_host_graph_list(int $host_id, string $graph_template_id, int $data_query_id, string $host_grouping_type = '', string $data_query_index = '') : array {
	$graph_list = [];
	$sql_where  = '';

	// graph template grouping
	if ($host_grouping_type == HOST_GROUPING_GRAPH_TEMPLATE) {
		if ($host_id > 0) {
			$sql_where = 'gl.host_id=' . $host_id;
		}

		$graph_template_id = html_transform_graph_template_ids($graph_template_id);

		if ($graph_template_id != '' && $graph_template_id != '-1' && $graph_template_id != '0') {
			$sql_where .= ($sql_where != '' ? ' AND ' : '') . ' (gl.graph_template_id IN (' . $graph_template_id . '))';
		} elseif ($graph_template_id == 0) {
			$sql_where .= ($sql_where != '' ? ' AND ' : '') . ' (gl.graph_template_id IN (' . $graph_template_id . '))';
		}

		// suppress total rows collection
		$total_rows = -1;

		$graph_templates = get_allowed_graph_templates($sql_where, 'name', '', $total_rows);

		$final_templates      = [];
		$include_non_template = false;

		if ($graph_template_id != '' && $graph_template_id != '-1' && $graph_template_id != '0') {
			$templates  = explode(',', $graph_template_id);
			$ptemplates = [];

			foreach ($templates as $id) {
				$id                    = trim($id);
				$ptemplates[$id]['id'] = $id;

				if ($id === '0') {
					$include_non_template = true;
				}
			}

			foreach ($graph_templates as $template) {
				if (isset($ptemplates[$template['id']])) {
					$final_templates[$template['id']]['id']   = $template['id'];
					$final_templates[$template['id']]['name'] = $template['name'];
				}
			}
		} elseif ($graph_template_id == '0') {
			$final_templates      = [];
			$include_non_template = true;
		} else {
			$final_templates      = $graph_templates;
			$include_non_template = true;
		}

		// for graphs without a template
		if ($include_non_template) {
			$final_templates[] = [
				'id'   => '0',
				'name' => __('(Non Graph Template)'),
			];
		}

		if (cacti_sizeof($final_templates)) {
			$sql_where = '';

			if (grv('rfilter') != '') {
				$sql_where .= ' (gtg.title_cache RLIKE ' . db_qstr(grv('rfilter')) . ')';
			}

			if ($host_id > 0) {
				$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'gl.host_id = ' . $host_id;
			}

			$graph_template_ids = [];
			$template_names     = [];

			foreach ($final_templates as $graph_template) {
				$graph_template_ids[]                  = (int) $graph_template['id'];
				$template_names[$graph_template['id']] = $graph_template['name'];
			}

			$sql_where .= ($sql_where != '' ? ' AND ' : '') . 'gl.graph_template_id IN (' . implode(', ', $graph_template_ids) . ')';

			if (grv('graph_source') != '-1' && read_config_option('dsstats_enable') == 'on' && grv('graph_source') != '' && grv('graph_order') != '') {
				$sql_order = [
					'data_source' => grv('graph_source'),
					'order'       => grv('graph_order'),
					'start_time'  => get_current_graph_start(),
					'end_time'    => get_current_graph_end(),
					'cf'          => grv('cf'),
					'measure'     => grv('measure')
				];
			} else {
				$sql_order = 'gtg.title_cache';
			}

			$graphs = get_allowed_graphs($sql_where, $sql_order);

			if (read_user_setting('show_aggregates', 'on') == 'on') {
				$agg = get_allowed_aggregate_graphs($sql_where);
			} else {
				$agg = [];
			}

			$graphs = array_merge($graphs, $agg);

			// let's sort the graphs naturally
			usort($graphs, naturally_sort_graphs(...));

			if (cacti_sizeof($graphs)) {
				foreach ($graphs as $graph) {
					if (($graph['template_name'] ?? '') !== '') {
						$graph['graph_template_name'] = $graph['template_name'];
					} else {
						$graph['graph_template_name'] = $template_names[$graph['graph_template_id'] ?? ''] ?? __('(Non Graph Template)');
					}

					$graph_list[] = $graph;
				}
			}
		}
	} elseif ($host_grouping_type == HOST_GROUPING_DATA_QUERY_INDEX) {
		$sql_params = [];

		// data query index grouping
		if ($host_id > 0) {
			$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'gl.host_id = ?';
			$sql_params[] = $host_id;
		}

		if ($data_query_id >= 0) {
			$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'sq.id = ?';
			$sql_params[] = $data_query_id;
		}

		$data_queries = db_fetch_assoc_prepared("SELECT sq.id, sq.name
			FROM graph_local AS gl
			INNER JOIN snmp_query AS sq
			ON gl.snmp_query_id = sq.id
			$sql_where
			GROUP BY sq.id
			ORDER BY sq.name",
			$sql_params);

		// for graphs without a data query
		if ($data_query_id <= 0) {
			array_push($data_queries,
				[
					'id'   => '0',
					'name' => __('Non Query Based')
				]
			);
		}

		if (cacti_sizeof($data_queries)) {
			foreach ($data_queries as $data_query) {
				$sql_where = '';

				// fetch a list of field names that are sorted by the preferred sort field
				$sfd = get_formatted_data_query_indexes($host_id, $data_query['id']);

				if (grv('rfilter') != '') {
					$sql_where = ' (gtg.title_cache RLIKE ' . db_qstr(grv('rfilter')) . ')';
				}

				// grab a list of all graphs for this host/data query combination
				$sql_where .= ($sql_where != '' ? ' AND ' : '') .
					'gl.snmp_query_id=' . $data_query['id'] . ($host_id > 0 ? ' AND gl.host_id=' . $host_id : '') .
					' ' . ($data_query_index != '' ? ' AND gl.snmp_index = ' . db_qstr($data_query_index) : '');

				if (read_config_option('dsstats_enable') == 'on' && grv('graph_source') != '' && grv('graph_order') != '') {
					$sql_order = [
						'data_source' => grv('graph_source'),
						'order'       => grv('graph_order'),
						'start_time'  => get_current_graph_start(),
						'end_time'    => get_current_graph_end(),
						'cf'          => grv('cf'),
						'measure'     => grv('measure')
					];
				} else {
					$sql_order = 'gtg.title_cache';
				}

				$graphs = get_allowed_graphs($sql_where, $sql_order);

				if (read_user_setting('show_aggregates', 'on') == 'on') {
					$agg = get_allowed_aggregate_graphs($sql_where);
				} else {
					$agg = [];
				}

				$graphs = array_merge($graphs, $agg);

				// re-key the results on data query index
				$snmp_index_to_graph = [];

				if (cacti_sizeof($graphs)) {
					// let's sort the graphs naturally
					usort($graphs, naturally_sort_graphs(...));

					foreach ($graphs as $graph) {
						$snmp_index_to_graph[$graph['snmp_index']][$graph['local_graph_id']] = $graph['title_cache'];

						$graphs_height[$graph['local_graph_id']] = $graph['height'];
						$graphs_width[$graph['local_graph_id']]  = $graph['width'];
					}
				}

				// using the sorted data as they key; grab each snmp index from the master list
				foreach ($sfd as $snmp_index => $sort_field_value) {
					// render each graph for the current data query index
					if (isset($snmp_index_to_graph[$snmp_index])) {
						foreach ($snmp_index_to_graph[$snmp_index] as $local_graph_id => $graph_title) {
							// reformat the array so it's compatible with the html_graph* area functions
							array_push($graph_list, [
								'data_query_name'  => $data_query['name'],
								'sort_field_value' => $sort_field_value,
								'local_graph_id'   => $local_graph_id,
								'title_cache'      => $graph_title,
								'height'           => $graphs_height[$local_graph_id] ?? intval(read_config_option('default_graph_height')),
								'width'            => $graphs_width[$local_graph_id] ?? intval(read_config_option('default_graph_width'))
							]);
						}
					}
				}
			}
		}
	}

	return $graph_list;
}

/**
 * Retrieves a list of tree branches that match a search string and returns
 * them as a JSON object to the page for filtering the tree list by matching
 * branch object.
 */
function get_matching_nodes() : void {
	$str = (string) gnrv('str');

	header('Content-Type: application/json; charset=utf-8');

	// the tree filter only searches from three characters on
	if (strlen($str) < 3) {
		print json_encode([]);

		return;
	}

	$filter = '%' . $str . '%';

	$matching = db_fetch_assoc_prepared('SELECT gti.parent, gti.graph_tree_id, gti.local_graph_id, gti.host_id, gti.site_id
		FROM graph_tree_items AS gti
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
		OR (site.id > 0)',
		[$filter, $filter, $filter, $filter, $filter, $filter, $filter]);

	$allowed = [];

	foreach ($matching as $row) {
		$tree_id = (int) $row['graph_tree_id'];

		if (!isset($allowed[$tree_id])) {
			$allowed[$tree_id] = is_tree_allowed($tree_id);
		}
	}

	$allowed = array_keys(array_filter($allowed));

	if (cacti_sizeof($matching) && cacti_sizeof($allowed)) {
		// one read of the allowed trees' parent links replaces a query per ancestor
		$items = db_fetch_assoc_prepared('SELECT id, parent, graph_tree_id
			FROM graph_tree_items
			WHERE graph_tree_id IN (' . implode(',', array_fill(0, cacti_sizeof($allowed), '?')) . ')',
			$allowed);

		$parents = [];

		foreach ($items as $item) {
			$parents[(int) $item['graph_tree_id']][(int) $item['id']] = (int) $item['parent'];
		}

		// A matched graph only opens its branch when the user may view the graph.
		// This is the check is_graph_allowed() makes, run once for all matched
		// graphs of the allowed trees instead of once per graph, and skipped for
		// simple graph permissions as get_tree_visible_branches() does.
		$graphs = [];

		foreach ($matching as $row) {
			if ($row['local_graph_id'] > 0 && isset($parents[(int) $row['graph_tree_id']])) {
				$graphs[(int) $row['local_graph_id']] = false;
			}
		}

		if (cacti_sizeof($graphs)) {
			if (get_simple_graph_perms((int) ($_SESSION[SESS_USER_ID] ?? 0))) {
				$graphs = array_fill_keys(array_keys($graphs), true);
			} else {
				foreach (array_chunk(array_keys($graphs), 1000) as $chunk) {
					$total_rows = -1;

					foreach (get_allowed_graphs('gl.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows) as $graph) {
						$graphs[(int) $graph['local_graph_id']] = true;
					}
				}
			}
		}

		// A matched device or site opens its branch only when the user may view
		// the device or one of the site's devices, as get_tree_visible_branches()
		// decides; all of them are checked in batches.
		$hosts = [];
		$sites = [];

		foreach ($matching as $row) {
			if (isset($parents[(int) $row['graph_tree_id']])) {
				if ($row['host_id'] > 0) {
					$hosts[(int) $row['host_id']] = (int) $row['host_id'];
				} elseif ($row['site_id'] > 0) {
					$sites[(int) $row['site_id']] = (int) $row['site_id'];
				}
			}
		}

		$site_hosts = [];

		foreach (array_chunk($sites, 1000) as $chunk) {
			$rows = db_fetch_assoc_prepared('SELECT id, site_id
				FROM host
				WHERE site_id IN (' . implode(',', array_fill(0, cacti_sizeof($chunk), '?')) . ')',
				$chunk);

			foreach (is_array($rows) ? $rows : [] as $host) {
				$site_hosts[(int) $host['id']] = (int) $host['site_id'];
				$hosts[(int) $host['id']]      = (int) $host['id'];
			}
		}

		$allowed_hosts = [];
		$allowed_sites = [];

		foreach (array_chunk($hosts, 1000) as $chunk) {
			$total_rows = -1;

			foreach (get_allowed_devices('h.id IN(' . implode(',', $chunk) . ')', '', '', $total_rows) as $host) {
				$allowed_hosts[(int) $host['id']] = true;

				if (isset($site_hosts[(int) $host['id']])) {
					$allowed_sites[$site_hosts[(int) $host['id']]] = true;
				}
			}
		}

		// Cache validity, not complete ancestor prefixes. Every parent link is
		// checked once and every result node is emitted once, even for deep trees.
		$valid       = [];
		$seen        = [];
		$final_array = [];

		foreach ($matching as $row) {
			$tree_id = (int) $row['graph_tree_id'];
			$branch  = (int) $row['parent'];

			if (!isset($parents[$tree_id]) || isset($seen[$tree_id][$branch])) {
				continue;
			}

			if ($row['local_graph_id'] > 0 && !$graphs[(int) $row['local_graph_id']]) {
				continue;
			}

			if (($row['host_id'] > 0 && !isset($allowed_hosts[(int) $row['host_id']])) || ($row['host_id'] == 0 && $row['site_id'] > 0 && !isset($allowed_sites[(int) $row['site_id']]))) {
				continue;
			}

			$seen[$tree_id][$branch] = true;
			$chain                   = [];
			$visited                 = [];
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

			// Valid cached ancestors are already in the result. Append only the
			// new suffix, keeping every parent before the children it opens.
			for ($i = cacti_sizeof($chain) - 1; $i >= 0; $i--) {
				$valid[$tree_id][$chain[$i]] = $connected;

				if ($connected) {
					$final_array[$anchor]['tbranch-' . $chain[$i]] = 1;
				}
			}
		}

		$fa = [];

		if (cacti_sizeof($final_array)) {
			foreach ($final_array as $matches) {
				foreach ($matches as $branch => $dnc) {
					$fa[] = $branch;
				}
			}
		}

		print json_encode($fa);
	} else {
		print json_encode([]);
	}
}

function html_tree_init() : void {
	draw_tree_filter();

	if (isrv('tree_id')) {
		$_SESSION['sess_tree_id'] = gfrv('tree_id');
	}

	top_graph_header();

	?>
	<script type='text/javascript'>
	minTreeWidth = <?php print max(0, (int) read_user_setting('min_tree_width', 100)); ?>;
	maxTreeWidth = <?php print max(0, (int) read_user_setting('max_tree_width', 300)); ?>;
	</script>
	<?php

	bottom_footer();
}

function html_tree_get_node() : void {
	if (!is_view_allowed('show_tree')) {
		http_response_code(403);

		exit;
	}

	$parent  = -1;
	$tree_id = 0;

	if (isrv('tree_id')) {
		if (gnrv('tree_id') == 0 && str_contains(gnrv('id'), 'tbranch-')) {
			$tree_id = db_fetch_cell_prepared('SELECT graph_tree_id
			FROM graph_tree_items
			WHERE id = ?',
				[str_replace('tbranch-', '', gnrv('id'))]);
		} elseif (gnrv('tree_id') == 'default' ||
			gnrv('tree_id') == 'undefined' ||
			gnrv('tree_id') == '') {
			$tree_id = read_user_setting('default_tree_id');
		} elseif (gnrv('tree_id') == 0 &&
			substr_count(gnrv('id'), 'tree_anchor') > 0) {
			$ndata   = explode('-', gnrv('id'));
			$tree_id = $ndata[1];
			input_validate_input_number($tree_id, 'tree_id');
		}
	} else {
		$tree_id = read_user_setting('default_tree_id');
	}

	if (isrv('id') && gnrv('id') != '#') {
		if (substr_count(gnrv('id'), 'tree_anchor')) {
			$parent = -1;
		} else {
			$ndata = explode('_', gnrv('id'));

			foreach ($ndata as $node) {
				$pnode = explode('-', $node);

				if ($pnode[0] == 'tbranch') {
					$parent = $pnode[1];
					input_validate_input_number($parent, 'parent');

					$tree_id = db_fetch_cell_prepared('SELECT graph_tree_id
					FROM graph_tree_items
					WHERE id = ?',
						[$parent]);

					break;
				}
			}
		}
	}

	// api_tree_get_main() prints the tree name for the root node before any
	// per-user filter, and its item filter is skipped for a user with no
	// allowed trees, so check the resolved tree here
	if ($tree_id > 0 && !is_tree_allowed($tree_id)) {
		header('Location: permission_denied.php');

		exit;
	}

	api_tree_get_main($tree_id, $parent);
}

function html_tree_get_content() : void {
	draw_tree_filter();

	top_graph_header();

	if (!is_view_allowed('show_tree')) {
		header('Location: permission_denied.php');

		exit;
	}

	if (!ierv('node')) {
		$_SESSION['sess_graph_node'] = sanitize_search_string(gnrv('node'));

		if (!ierv('hgd') && is_string(gnrv('hgd'))) {
			$_SESSION['sess_graph_hgd'] = sanitize_search_string(gnrv('hgd'));
		} else {
			$_SESSION['sess_graph_hgd'] = '';
		}
	} elseif (isset($_SESSION['sess_graph_node'])) {
		srv('node', $_SESSION['sess_graph_node']);
		srv('hgd', $_SESSION['sess_graph_hgd']);
	}

	?>
	<script type='text/javascript'>
	refreshIsLogout = false;
	refreshPage     = '<?php print str_replace('tree_content', 'tree', sanitize_uri($_SERVER['REQUEST_URI'])); ?>';
	refreshMSeconds = <?php print max(15, (int) read_user_setting('page_refresh', 300)) * 1000; ?>;
	refreshFunction = 'refreshGraphs()';
	var graph_start     = <?php print get_current_graph_start(); ?>;
	var graph_end       = <?php print get_current_graph_end(); ?>;
	var timeOffset      = <?php print date('Z'); ?>

	// Adjust the height of the tree
	$(function() {
		pageAction   = 'tree';
		navHeight    = $('.cactiTreeNavigationArea').height();
		windowHeight = $(window).height();
		navOffset    = $('.cactiTreeNavigationArea').offset();

        if (navOffset !== undefined) {
            if (navOffset.top == undefined) {
                navOffset.top = 0;
            }

            if (navHeight + navOffset.top < windowHeight) {
                $('.cactiTreeNavigationArea').height(windowHeight - navOffset.top);
            }
        }
		handleUserMenu();
	});
	</script>
	<?php

	$access_denied   = false;
	$tree_parameters = [];
	$tree_id         = 0;
	$node_id         = 0;
	$hgdata          = '';

	if (isrv('node')) {
		$ids     = parse_tree_node(grv('node'));
		$tree_id = $ids['tree_id'];
		$node_id = $ids['leaf_id'];

		// a branch belongs to the tree that holds it
		if ($node_id > 0) {
			$tree_id = (int) db_fetch_cell_prepared('SELECT graph_tree_id
				FROM graph_tree_items
				WHERE id = ?',
				[$node_id]);
		}
	}

	if (isrv('hgd') && is_string(gnrv('hgd'))) {
		$hgdata = gnrv('hgd');
	}

	if ($tree_id > 0) {
		// an unpublished tree is hidden from the content pane as it is from the navigation, as is a node the navigation hides
		$published = db_fetch_cell_prepared("SELECT COUNT(*) FROM graph_tree WHERE id = ? AND enabled = 'on'", [$tree_id]);

		if (!is_tree_allowed($tree_id) || !$published || ($node_id > 0 && !is_tree_item_allowed($node_id))) {
			// do not open the refused node again when a later request names none
			foreach (['sess_graph', 'sess_tview'] as $prefix) {
				kill_session_var($prefix . '_node');
				kill_session_var($prefix . '_hgd');
			}

			header('Location: permission_denied.php');

			exit;
		}

		grow_right_pane_tree($tree_id, $node_id, $hgdata);
	}

	bottom_footer();
}

/**
 * Only the full editor renders the item browser. Partial refreshes replace the form.
 */
function tree_edit_items() : void {
	print "<table class='treeTable' style='width:100%;'>\n";

	print "<tr class='even' id='tree_filter'>\n";
	print "<td colspan='4'>";
	print '<table><tr><td>' . __('Display') . '</td>';
	print "<td>\n";
	print "<select id='element'>\n";
	print "<option id='0'>" . __('All') . '</option>';
	print "<option id='1'>" . __('Sites') . '</option>';
	print "<option id='2'>" . __('Devices') . '</option>';
	print "<option id='3'>" . __('Graphs') . '</option>';
	print '</select></td></tr></table></td></tr>';

	print "<tr class='tableRow'><td class='treeArea'>\n";

	html_start_box(__('Tree Items'), '100%', false, 3, 'center', '');

	print "<tr class='tableRow'><td style='padding:7px;'><div id='ctree'></div></td></tr>\n";

	html_end_box();

	tree_edit_item_column('Site', 'sites', 'sfilter', __('Available Sites'), __('Site Name'), 'display_sites');
	tree_edit_item_column('Device', 'hosts', 'hfilter', __('Available Devices'), __('Device Description'), 'display_hosts');
	tree_edit_item_column('Graph', 'graphs', 'gfilter', __('Available Graphs'), __('Graph Name'), 'display_graphs');

	print "</td></tr></table>\n";
}

/**
 * Render a searchable column with the IDs used by the drag and drop handlers.
 */
function tree_edit_item_column(string $type, string $id, string $filter, string $title, string $heading, callable $render) : void {
	$form = $id === 'hosts' ? 'devices' : $id;
	print "</td><td class='treeItemsArea treeItemsArea" . html_escape_attr($type) . "'>\n";

	html_start_box($title, '100%', false, 3, 'center', '');

	?>
	<tr class='even noprint'>
		<td>
		<form id='form_tree_<?php print html_escape_attr($form); ?>' action='tree.php'>
			<table role='presentation' class='filterTable'>
				<tr>
					<td>
						<label for='<?php print html_escape_attr($filter); ?>'><?php print __('Search'); ?></label>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='<?php print html_escape_attr($filter); ?>' name='<?php print html_escape_attr($filter); ?>' size='25' value='<?php print html_escape_attr(gnrv($filter)); ?>'>
					</td>
				</tr>
			</table>
		</form>
		</td>
	</tr>
	<?php

	html_end_box(false);
	html_start_box('', '100%', false, 3, 'center', '');
	html_header([$heading]);

	print "<tr class='tableRow'><td style='padding:7px;'><div id='" . html_escape_attr($id) . "' style='display:none;'>\n";
	$render();
	print "</div></td></tr>\n";

	html_end_box();
}
