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
 * Draws the start of an HTML box with an optional title. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $title The title of this box ("" for no title).
 * @param string $width The width of the box in pixels or percent.
 * @param bool $div End with a starting div.
 * @param int $cell_padding The amount of cell padding to use inside of the box.
 * @param string $align The HTML alignment to use for the box (center, left, or right).
 * @param mixed $add_text The url to use when the user clicks 'Add' in the upper-right corner of
 *   the box ("" for no 'Add' link) This function has two method. This first is for legacy behavior
 *   where you you pass in a href to the function, and an optional label as $add_label The new
 *   format accepts an array of hrefs to add to the start box. The format of the array is as
 *   follows: $add_text = array( array( 'id' => 'uniqueid', 'href' => 'value', 'title' => 'title',
 *   'callback' => true|false, 'class' => 'fa fa-icon' ), ... ); If the callback is true, the Cacti
 *   attribute will be added to the href to present only the contents and not to include both the
 *   headers. If the link must go off page, simply make sure $callback is false. There is a
 *   requirement to use fontawesome icon sets for this class, but it can include other classes. In
 *   addition, the href can be a hash '#' if your page has a ready function that has it's own
 *   javascript.
 * @param mixed $add_label Used with legacy behavior to add specific text to the link. This
 *   parameter is only used in the legacy behavior.
 *
 * @return void No value is returned.
 */
function html_start_box($title, $width, $div, $cell_padding, $align, $add_text, $add_label = false) {
   global $config;

	static $table_suffix = 1;
	static $help_count   = 0;
	static $mode_count   = 0;
	static $beta_count   = 0;

	if ($add_label === false) {
		$add_label = __('Add');
	}

	if (defined('CACTI_VERSION_BETA') && $title != '' && $beta_count == 0) {
		$title .= ' [ ' . get_cacti_version_text(false) . ' ]';
		$beta_count++;
	}

	if ($config['poller_id'] > 1 && $title != '' && $mode_count == 0) {
		$title .= ' [ ' . __('Remote Server') . ': ';

		if ($config['connection'] == 'offline') {
			$title .= '<span class="deviceDown">' . __('Offline') . '</span>';
		} elseif ($config['connection'] == 'recovery') {
			$title .= '<span class="deviceRecovering">' . __('Recovering') . '</span>';
		} else {
			$title .= __('Online');
		}

		$title .= ' ]';

		$mode_count++;
	}

	$table_prefix = basename(get_current_page(), '.php');;
	if (!isempty_request_var('action')) {
		$table_prefix .= '_' . clean_up_name(get_nfilter_request_var('action'));
	} elseif (!isempty_request_var('report')) {
		$table_prefix .= '_' . clean_up_name(get_nfilter_request_var('report'));
	} elseif (!isempty_request_var('tab')) {
		$table_prefix .= '_' . clean_up_name(get_nfilter_request_var('tab'));
	}
	$table_id = $table_prefix . $table_suffix;

	// localStorage key for persisted column widths.  Keep a stable logical
	// discriminator (tab/report, or a non-transient action) so unrelated table
	// schemas never share widths, while normalizing the transient filter-refresh
	// actions so a table keeps its widths across a filter change / refresh.
	$colsizing_view = '';

	if (!isempty_request_var('action')) {
		$colsizing_view = clean_up_name(get_nfilter_request_var('action'));

		if (in_array($colsizing_view, array('go', 'change', 'clear', 'reset'), true)) {
			$colsizing_view = '';
		}
	}

	if ($colsizing_view === '' && !isempty_request_var('report')) {
		$colsizing_view = clean_up_name(get_nfilter_request_var('report'));
	} elseif ($colsizing_view === '' && !isempty_request_var('tab')) {
		$colsizing_view = clean_up_name(get_nfilter_request_var('tab'));
	}

	$colsizing_id = basename(get_current_page(), '.php') . ($colsizing_view != '' ? '_' . $colsizing_view : '') . $table_suffix . '_child';

	if ($title != '') {
		print "<div id='$table_id' class='cactiTable' style='width:$width;text-align:$align;'>";
		print '<div class="cactiTableTitleRow">';
		print "<div class='cactiTableTitle'><span>" . ($title != '' ? $title:'') . '</span></div>';
		print "<div class='cactiTableButton'>";

		$page      = get_current_page();
		$help_file = html_help_page($page);

		if ($help_file === false) {
			if (isset_request_var('tab')) {
				$tpage     = $page . ':' . get_nfilter_request_var('tab');
				$help_file = html_help_page($tpage);
			}
		}

		if ($help_file === false) {
			if (isset_request_var('action')) {
				$tpage     = $page . ':' . get_nfilter_request_var('action');
				$help_file = html_help_page($tpage);
			}
		}

		if ($help_file !== false && $help_count == 0 && is_realm_allowed(28)) {
			print "<span class='cactiHelp' title='" . __esc('Get Page Help') . "'><a class='linkOverDark helpPage' data-page='" . html_escape(basename($help_file)) . "' href='#'><i class='far fa-question-circle'></i></a></span>";
			$help_count++;
		}

		if ($add_text != '' && !is_array($add_text)) {
			print "<span class='cactiFilterAdd' title='" . html_escape($add_label) . "'><a class='linkOverDark' href='" . html_escape($add_text) . "'><i class='fa fa-plus'></i></a></span>";
		} else {
			if (is_array($add_text)) {
				if (cacti_sizeof($add_text)) {
					foreach($add_text as $icon) {
						if (isset($icon['callback']) && $icon['callback'] === true) {
							$classo = 'linkOverDark';
						} else {
							$classo = '';
						}

						if (isset($icon['class']) && $icon['class'] !== '') {
							$classi = $icon['class'];
						} else {
							$classi = 'fa fa-plus';
						}

						$data = '';

						if (isset($icon['post_url'])) {
							/* an action that changes state is sent as a POST, not followed as a link */
							$classo = trim($classo . ' cactiPostAction');
							$data   = " data-url='" . html_escape($icon['post_url']) . "'";
						}

						if (isset($icon['href'])) {
							$href = html_escape($icon['href']);
						} else {
							$href = '#';
						}

						if (isset($icon['title'])) {
							$title = $icon['title'];
						} else {
							$title = $add_label;
						}

						print "<span class='cactiFilterAdd' title='" . html_escape($title) . "'><a" . (isset($icon['id']) ? " id='" . html_escape($icon['id']) . "'":'') . " class='" . html_escape($classo) . "' href='$href'$data><i class='" . html_escape($classi) . "'></i></a></span>"; // NOSONAR each value is passed through html_escape() for its single-quoted attribute, $href and $data included
					}
				}
			} else {
				print '<span> </span>';
			}
		}
		print '</div></div>';

		if ($div === true) {
			print "<div id='$table_id" . "_child' class='cactiTable' data-colsizing='$colsizing_id'>";
		} else {
			print "<table id='$table_id" . "_child' class='cactiTable' data-colsizing='$colsizing_id' style='padding:" . $cell_padding . "px;'>";
		}
	} else {
		print "<div id='$table_id' class='cactiTable' style='width:$width;text-align:$align;'>";

		if ($div === true) {
			print "<div id='$table_id" . "_child' class='cactiTable' data-colsizing='$colsizing_id'>";
		} else {
			print "<table id='$table_id" . "_child' class='cactiTable' data-colsizing='$colsizing_id' style='padding:" . $cell_padding . "px;'>";
		}
	}

	$table_suffix++;
}

/**
 * Draws the end of an HTML box. Used as part of Cacti's lib functionality.
 *
 * @param bool $trailing_br (bool) - whether to draw a trailing <br> tag after ending.
 * @param bool $div (bool) - whether type of box is div or table.
 *
 * @return void No value is returned.
 */
function html_end_box($trailing_br = true, $div = false) {
	if ($div) {
		print '</div></div>';
	} else {
		print '</table></div>';
	}

	if ($trailing_br == true) {
		print "<div class='break'></div>";
	}
}

/**
 * Kept as a no-op for plugin/theme backward compatibility; #graph_template_id is now handled by
 * the select2-multi-count catch-all in layout.js. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function html_graph_template_multiselect() {
}

/**
 * Draws an area the contains full sized graphs. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$graph_array The array to contains graph information. for each graph in the array, the
 *   following two keys must exist $arr[0]["local_graph_id"] // graph id $arr[0]["title_cache"] //
 *   graph title.
 * @param string $no_graphs_message Display this message if no graphs are found in $graph_array.
 * @param string $extra_url_args Extra arguments to append to the url.
 * @param string $header Html to use as a header.
 * @param int $columns The number of columns to present.
 * @param int $tree_id The tree id if this is a tree thumbnail.
 * @param int $branch_id The branch id if this is a tree thumbnail.
 *
 * @return void No value is returned.
 */
function html_graph_area(&$graph_array, $no_graphs_message = '', $extra_url_args = '', $header = '', $columns = 0, $tree_id = 0, $branch_id = 0) {
	global $config;

	$i = 0; $k = 0; $j = 0;

	$num_graphs = cacti_sizeof($graph_array);

	if ($columns == 0) {
		$columns = read_user_setting('num_columns');
	}

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	var refreshMSeconds = <?php print read_user_setting('page_refresh')*1000;?>;
	var graph_start     = <?php print get_current_graph_start();?>;
	var graph_end       = <?php print get_current_graph_end();?>;
	</script>
	<?php

	if ($num_graphs > 0) {
		if ($header != '') {
			print $header;
		}

		foreach ($graph_array as $graph) {
			if (!isset($graph['host_id'])) {
				$graph_data = db_fetch_row_prepared('SELECT host_id, disabled
					FROM graph_local AS gl
					LEFT JOIN host AS h
					ON gl.host_id = h.id
					WHERE gl.id = ?',
					array($graph['local_graph_id']));

				if (cacti_sizeof($graph_data)) {
					$graph['host_id']  = $graph_data['host_id'];
					$graph['disabled'] = $graph_data['disabled'];
				}
			}

			if ($i == 0) {
				print "<tr class='tableRowGraph'>";
			}

			?>
			<td class='graphWrapperOuter' data-disabled='<?php print ($graph['disabled'] == 'on' ? 'true':'false');?>' style='width:<?php print round(100 / $columns, 2);?>%;'>
				<div>
				<table role='presentation' class='graphDrillTable' style='text-align:center;margin:auto;'>
					<tr>
						<td>
							<div class='graphWrapper' style='width:100%;' id='wrapper_<?php print $graph['local_graph_id']?>' graph_width='<?php print $graph['width'];?>' graph_height='<?php print $graph['height'];?>' title_font_size='<?php print html_escape((read_user_setting('custom_fonts') == 'on') ? read_user_setting('title_size') : read_config_option('title_size'));?>'></div>
							<?php print (read_user_setting('show_graph_title') == 'on' ? "<span class='center'>" . html_escape($graph['title_cache']) . '</span>' : '');?>
						</td>
						<?php if (is_realm_allowed(27)) { ?><td id='dd<?php print $graph['local_graph_id'];?>' class='noprint graphDrillDown <?php print graph_drilldown_display_class();?>'>
							<?php graph_drilldown_icons($graph['local_graph_id'], 'graph_buttons', $tree_id, $branch_id);?>
						</td><?php } ?>
					</tr>
				</table>
				</div>
			</td>
			<?php

			$i++;

			if (($i % $columns) == 0) {
				$i = 0;
				print '</tr>';
			}
		}

		while(($i % $columns) != 0) {
			print "<td style='text-align:center;width:" . round(100 / $columns, 2) . "%;'></td>";
			$i++;
		}

		print '</tr>';
	} else {
		if ($no_graphs_message != '') {
			print "<td><em>$no_graphs_message</em></td>";
		}
	}
}

/**
 * Draws an area the contains thumbnail sized graphs. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$graph_array The array to contains graph information. for each graph in the array, the
 *   following two keys must exist $arr[0]["local_graph_id"] // graph id $arr[0]["title_cache"] //
 *   graph title.
 * @param string $no_graphs_message Display this message if no graphs are found in $graph_array.
 * @param string $extra_url_args Extra arguments to append to the url.
 * @param string $header Html to use as a header.
 * @param int $columns The number of columns to present.
 * @param int $tree_id The tree id if this is a tree thumbnail.
 * @param int $branch_id The branch id if this is a tree thumbnail.
 *
 * @return void No value is returned.
 */
function html_graph_thumbnail_area(&$graph_array, $no_graphs_message = '', $extra_url_args = '', $header = '', $columns = 0, $tree_id = 0, $branch_id = 0) {
	global $config;
	$i = 0; $k = 0; $j = 0;

	$num_graphs = cacti_sizeof($graph_array);

	if ($columns == 0) {
		$columns = read_user_setting('num_columns');
	}

	$columns = max(1, (int) $columns);

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	var refreshMSeconds = <?php print read_user_setting('page_refresh')*1000;?>;
	var graph_start     = <?php print get_current_graph_start();?>;
	var graph_end       = <?php print get_current_graph_end();?>;
	</script>
	<?php

	if ($num_graphs > 0) {
		if ($header != '') {
			print $header;
		}

		$start = true;
		foreach ($graph_array as $graph) {
			if (!isset($graph['host_id'])) {
				$gdata = db_fetch_row_prepared('SELECT host_id, disabled
					FROM graph_local AS gl
					LEFT JOIN host AS h
					ON gl.host_id = h.id
					WHERE gl.id = ?',
					array($graph['local_graph_id']));

				if (cacti_sizeof($gdata)) {
					$graph['host_id']  = $gdata['host_id'];
					$graph['disabled'] = $gdata['disabled'];
				} else {
					continue;
				}
			}

			if (isset($graph['graph_template_name'])) {
				if (isset($prev_graph_template_name)) {
					if ($prev_graph_template_name != $graph['graph_template_name']) {
						$prev_graph_template_name = $graph['graph_template_name'];
					}
				} else {
					$prev_graph_template_name = $graph['graph_template_name'];
				}
			} elseif (isset($graph['data_query_name'])) {
				if (isset($prev_data_query_name)) {
					if ($prev_data_query_name != $graph['data_query_name']) {
						$print  = true;
						$prev_data_query_name = $graph['data_query_name'];
					} else {
						$print = false;
					}
				} else {
					$print  = true;
					$prev_data_query_name = $graph['data_query_name'];
				}

				if ($print) {
					if (!$start) {
						while(($i % $columns) != 0) {
							print "<td style='text-align:center;width:" . round(100 / $columns, 3) . "%;'></td>";
							$i++;
						}

						print '</tr>';
					}

					print "<tr class='tableHeader'>
							<td class='graphSubHeaderColumn textHeaderDark' colspan='$columns'>" . __('Data Query:') . ' ' . html_escape($graph['data_query_name']) . '</td>
						</tr>';
					$i = 0;
				}
			}

			if ($i == 0) {
				print "<tr class='tableRowGraph'>";
				$start = false;
			}

			?>
			<td class='graphWrapperOuter' data-disabled='<?php print ($graph['disabled'] == 'on' ? 'true':'false');?>' style='width:<?php print round(100 / $columns, 2);?>%;'>
				<div>
				<table role='presentation' class='graphDrillTable' style='text-align:center;margin:auto;'>
					<tr>
						<td>
							<div class='graphWrapper' id='wrapper_<?php print $graph['local_graph_id']?>' graph_width='<?php print read_user_setting('default_width');?>' graph_height='<?php print read_user_setting('default_height');?>'></div>
							<?php print (read_user_setting('show_graph_title') == 'on' ? "<span class='center'>" . html_escape($graph['title_cache']) . '</span>' : '');?>
						</td>
						<?php if (is_realm_allowed(27)) { ?><td id='dd<?php print $graph['local_graph_id'];?>' class='noprint graphDrillDown <?php print graph_drilldown_display_class();?>'>
							<?php print graph_drilldown_icons($graph['local_graph_id'], 'graph_buttons_thumbnails', $tree_id, $branch_id);?>
						</td><?php } ?>
					</tr>
				</table>
				</div>
			</td>
			<?php

			$i++;
			$k++;

			if (($i % $columns) == 0 && ($k < $num_graphs)) {
				$i=0;
				$j++;
				print '</tr>';
				$start = true;
			}
		}

		if (!$start) {
			while(($i % $columns) != 0) {
				print "<td style='text-align:center;width:" . round(100 / $columns, 2) . "%;'></td>";
				$i++;
			}

			print '</tr>';
		}
	} else {
		if ($no_graphs_message != '') {
			print "<td><em>$no_graphs_message</em></td>";
		}
	}
}

/** Return the graph action layout selected by the current user. */
function graph_drilldown_display_class() {
	return read_user_setting('graph_actions_display') === 'icons' ? 'graphDrillDownAlways' : 'graphDrillDownToggle';
}

/**
 * Generates and prints HTML for graph drilldown icons. This function creates a set of icons for
 * various graph-related actions such as viewing graph details, exporting CSV data, viewing time
 * graphs, editing devices, editing graph templates, viewing graphs in real-time, and killing
 * spikes in graphs. It also allows for plugin hooks to add additional icons. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $local_graph_id The ID of the local graph.
 * @param string $type The type of icons to generate, default is 'graph_buttons'.
 * @param int $tree_id The ID of the tree, default is 0.
 * @param int $branch_id The ID of the branch, default is 0.
 *
 * @return void No value is returned.
 */
function graph_drilldown_icons($local_graph_id, $type = 'graph_buttons', $tree_id = 0, $branch_id = 0) {
	global $config;

	static $rand = 0;

	$aggregate_url = aggregate_build_children_url($local_graph_id);

	$graph_template_id = db_fetch_cell_prepared('SELECT graph_template_id
		FROM graph_local
		WHERE id = ?',
		array($local_graph_id));

	print "<span class='graphDrillDownMenu noprint' role='button' tabindex='0' aria-haspopup='true' aria-expanded='false' aria-label='" . __esc('Graph Actions') . "'><i class='fa fa-bars'></i></span>";
	print "<div class='iconWrapper'>";
	print "<a class='iconLink utils' href='#' role='link' id='graph_" . $local_graph_id . "_util'><i class='drillDown fa fa-cog actionCog' title='" . __esc('Details') . "'></i></a><br>";
	print "<a class='iconLink csvexport' href='#' role='link' id='graph_" . $local_graph_id . "_csv'><i class='drillDown fa fa-file-csv fileCSV' title='" . __esc('CSV Export'). "'></i></a><br>";
	print "<a class='iconLink mrtg' href='#' role='link' id='graph_" . $local_graph_id . "_mrtg'><i class='drillDown fa fa-table threeBars' title='" . __esc('Time View'). "'></i></a><br>";

	if (is_realm_allowed(3)) {
		$host_id = (int) db_fetch_cell_prepared('SELECT host_id
			FROM graph_local
			WHERE id = ?',
			array($local_graph_id));

		if ($host_id > 0) {
			print "<a class='iconLink' href='" . html_escape($config['url_path'] . "host.php?action=edit&id=$host_id") . "' data-graph='" . $local_graph_id . "' id='graph_" . $local_graph_id . "_de'><i id='de" . $host_id . '_' . $rand . "' class='drillDown fa fa-server editDevice' title='" . __esc('Edit Device') . "'></i></a>";
			print '<br/>';
			$rand++;
		}
	}

	if (is_realm_allowed(10) && $graph_template_id > 0) {
		print "<a class='iconLink' role='link' title='" . __esc('Edit Graph Template') . "' href='" . html_escape($config['url_path'] . 'graph_templates.php?action=template_edit&id=' . $graph_template_id) . "'><i class='drillDown fa fa-edit editTemplate' title='" . __esc('Edit Graph Template') . "'></i></a>";
		print '<br/>';
	}

	if (read_config_option('realtime_enabled') == 'on' && is_realm_allowed(25)) {
		if (read_user_setting('realtime_mode') == '' || read_user_setting('realtime_mode') == '1') {
			print "<a class='iconLink realtime' href='#' role='link' id='graph_" . $local_graph_id . "_realtime'><i class='drillDown fa fa-chart-area realTime' title='" . __esc('Realtime'). "'></i></a><br/>";
		} else {
			print "<a class='iconLink' href='#' onclick=\"window.open('" . $config['url_path'] . 'graph_realtime.php?top=0&left=0&local_graph_id=' . $local_graph_id . "', 'popup_" . $local_graph_id . "', 'directories=no,titlebar=no,toolbar=no,location=no,status=no,menubar=no,scrollbars=no,resizable=yes,width=650,height=300');return false\"><i class='drillDown fa fa-chart-area realTime' title='" . __esc('Realtime') . "'></i></a><br/>";
		}
	}

	if (is_realm_allowed(1043)) {
		print "<a href='#' role='button' class='iconLink spikekill' data-graph='" . $local_graph_id . "' id='graph_" . $local_graph_id . "_sk'><i id='sk" . $local_graph_id . "' class='drillDown fa fa-paint-roller spikeKill' title='" . __esc('Kill Spikes') . "'></i></a>";
		print '<br/>';
	}

	if ($aggregate_url != '') {
		print $aggregate_url;
	}

	api_plugin_hook($type, array(
		'hook' => $type,
		'local_graph_id' => $local_graph_id,
		'rra' =>  0,
		'view_type' => $tree_id > 0 ? 'tree':'preview',
		'tree_id' => $tree_id,
		'branch_id' => $branch_id)
	);

	print '</div>';
}

/**
 * Draws a navigation bar which includes previous/next links as well as current page information.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $base_url The base URL will all filter options except page (should include
 *   url_path).
 * @param int $max_pages The maximum number of pages to display.
 * @param int $current_page The current page in the navigation system.
 * @param int $rows_per_page The number of rows that are displayed on a single page.
 * @param int $total_rows The total number of rows in the navigation system.
 * @param int $colspan The number of columns to span for the navigation bar (default is 30).
 * @param string $object The object types that is being displayed.
 * @param string $page_var The object types that is being displayed.
 * @param string $return_to Paint the resulting page into this dom object.
 * @param bool $page_count Provide a page count.
 *
 * @return string The generated HTML for the navigation bar.
 */
function html_nav_bar($base_url, $max_pages, $current_page, $rows_per_page, $total_rows, $colspan=30, $object = '', $page_var = 'page', $return_to = '', $page_count = true) {
	if ($object == '') $object = __('Rows');

	/* a page past the last one, from a stale link or a narrower filter, is drawn as the
	 * last page and the browser is told to load that page's rows */
	$restore = '';

	if ($page_count && $rows_per_page > 0 && $total_rows > 0 && $current_page > ceil($total_rows / $rows_per_page)) {
		$current_page = (int) ceil($total_rows / $rows_per_page);
		$restore      = "<a class='navBarNavigationRestore' hidden data-url='" . html_escape(trim($base_url) . (strpos($base_url, '?') === false ? '?' : '&') . $page_var . '=' . $current_page) . "' data-return='" . html_escape($return_to) . "' href='#'></a>";
	}

	if ($total_rows > $rows_per_page && $page_count) {
		if (substr_count($base_url, '?') == 0) {
			$base_url = trim($base_url) . '?';
		} else {
			$base_url = trim($base_url) . '&';
		}

		$url_page_select = get_page_list($current_page, $max_pages, $rows_per_page, $total_rows, $base_url, $page_var, $return_to);

		$next_page = $current_page + 1;
		$prev_page = $current_page - 1;

		$nav = "<div class='navBarNavigation'>
			<div class='navBarNavigationPrevious'>
				" . (($current_page > 1) ? "<a data-url='" . html_escape($base_url . $page_var . "=" . $prev_page) . "' data-return='" . html_escape($return_to) . "' href='#'><i class='fa fa-angle-double-left previous'></i>" . __('Previous'). '</a>':'') . "
			</div>
			<div class='navBarNavigationCenter'>
				" . __('%d to %d of %s [ %s ]', (($rows_per_page*($current_page-1))+1), (($total_rows < $rows_per_page) || ($total_rows < ($rows_per_page*$current_page)) ? $total_rows : $rows_per_page*$current_page), $total_rows, $url_page_select) . $restore . "
			</div>
			<div class='navBarNavigationNext'>
				" . (($current_page*$rows_per_page) < $total_rows ? "<a data-url='" . html_escape($base_url . $page_var . "=" . $next_page) . "' data-return='" . html_escape($return_to) . "' href='#'>" . __('Next'). "<i class='fa fa-angle-double-right next'></i></a>":'') . "
			</div>
		</div>";
	} elseif ($total_rows > 0) {
		if ($page_count || ($total_rows < $rows_per_page && $current_page == 1)) {
			$nav = "<div class='navBarNavigation'>
				<div class='navBarNavigationNone'>
					" . __('All %d %s', $total_rows, $object) . $restore . "
				</div>
			</div>";
		} else {
			if (substr_count($base_url, '?') == 0) {
				$base_url = trim($base_url) . '?';
			} else {
				$base_url = trim($base_url) . '&';
			}

			$url_page_select = "<ul class='pagination'>"; //for the same height as write in get_page_list()
			$url_page_select .= "<li>$current_page</a></li>";
			$url_page_select .= '</ul>';

			$next_page = $current_page + 1;
			$prev_page = $current_page - 1;

			$nav = "<div class='navBarNavigation'>
				<div class='navBarNavigationPrevious'>
					" . (($current_page > 1) ? "<a data-url='" . html_escape($base_url . $page_var . "=" . $prev_page) . "' data-return='" . html_escape($return_to) . "' href='#'><i class='fa fa-angle-double-left previous'></i>" . __('Previous'). "</a>":"") . "
				</div>
				<div class='navBarNavigationCenter'>
					" . __('Current Page: %s', $url_page_select) . "
				</div>
				<div class='navBarNavigationNext'>
					" . ($total_rows >= $rows_per_page ? "<a data-url='" . html_escape($base_url . $page_var . "=" . $next_page) . "' data-return='" . html_escape($return_to) . "' href='#'>" . __('Next'). "<i class='fa fa-angle-double-right next'></i></a>":"") . "
				</div>
			</div>";
		}
	} else {
		$nav = "<div class='navBarNavigation'>
			<div class='navBarNavigationNone'>
				" . __('No %s Found', $object) . '
			</div>
		</div>';
	}

	return $nav;
}

/**
 * Record the columns this table can be sorted by for validate_sort_column().
 *
 * The list is kept per script and columns are only added to it, so it covers
 * every sortable table the script has drawn in this session whatever action,
 * tab or filter state the request named.
 */
function html_header_sort_register(array $header_items) : void {
	$page    = (string) get_current_page(false);
	$columns = $_SESSION['valid_sort_columns'][$page] ?? [];

	foreach (array_keys($header_items) as $column) {
		$column = (string) $column;

		if ($column !== '' && strpos($column, 'nosort') === false && !in_array($column, $columns, true)) {
			$columns[] = $column;
		}
	}

	$_SESSION['valid_sort_columns'][$page] = $columns;
}

/**
 * Retrieve the sort history for this renderer instance, action and tab.
 */
function html_header_sort_order(int $page_count) : array {
	$page = $page_count . '_' . str_replace('.php', '', basename($_SERVER['SCRIPT_NAME']));

	if (isset_request_var('action')) {
		$page .= '_' . get_request_var('action');
	}

	if (isset_request_var('tab')) {
		$page .= '_' . get_request_var('tab');
	}

	if (isset($_SESSION['sort_data'][$page])) {
		$order_data = $_SESSION['sort_data'][$page];
	} else {
		$order_data = [get_request_var('sort_column') => get_request_var('sort_direction')];
	}

	return $order_data;
}

/**
 * Resolve one sortable header column without changing the public renderer contracts.
 *
 * @return array{mixed, string, mixed, mixed, mixed, string, string}
 */
function html_header_sort_column(array $display_array, string $db_column, string $sort_column,
	string $sort_direction, array $order_data, string $primarySort, string $default_icon) : array {
	$named        = array_key_exists('display', $display_array);
	$display_text = $named ? $display_array['display'] : $display_array[0];
	$align        = $named ? ($display_array['align'] ?? 'left') : 'left';
	$tip          = $named ? ($display_array['tip'] ?? '') : '';
	$nohide       = isset($display_array['nohide']) ? 'nohide' : '';
	$isSort       = '';
	$icon         = '';

	if ($sort_column == $db_column) {
		$icon      = $sort_direction;
		$direction = $sort_direction == 'ASC' ? 'DESC' : 'ASC';
		$isSort    = $db_column == $primarySort ? 'primarySort' : 'secondarySort';
	} elseif (isset($order_data[$db_column])) {
		$icon      = $order_data[$db_column];
		$direction = $order_data[$db_column] == 'DESC' ? 'ASC' : 'DESC';
		$isSort    = $db_column == $primarySort ? 'primarySort' : 'secondarySort';
	} else {
		$direction = $named ? ($display_array['sort'] ?? 'ASC') : $display_array[1];
	}

	if (strtolower($icon) == 'asc') {
		$icon = 'fa fa-sort-up';
	} elseif (strtolower($icon) == 'desc') {
		$icon = 'fa fa-sort-down';
	} else {
		$icon = $default_icon;
	}

	return [$display_text, $icon, $direction, $align, $tip, $nohide, $isSort];
}

/**
 * Draws a header row suitable for display inside of a box element. When a user selects a column
 * header, the callback function "filename" will be called to handle the sort the column and
 * display the altered results. Used as part of Cacti's lib functionality.
 *
 * @param array $header_items An array containing a list of column items to display. The format is
 *   similar to the html_header, with the exception that it has three dimensions associated with
 *   each element (db_column => display_text, default_sort_order) alternatively (db_column =>
 *   array('display' = 'blah', 'align' = 'blah', 'sort' = 'blah')).
 * @param string $sort_column The value of current sort column.
 * @param string $sort_direction The value the current sort direction. The actual sort direction
 *   will be opposite this direction if the user selects the same named column.
 * @param int $last_item_colspan The TD 'colspan' to apply to the last cell in the row.
 * @param string $url A base url to redirect sort actions to.
 * @param string $return_to The id of the object to inject output into as a result of the sort
 *   action.
 *
 * @return void No value is returned.
 */
function html_header_sort($header_items, $sort_column, $sort_direction, $last_item_colspan = 1, $url = '', $return_to = '') {
	static $page_count = 0;

	html_header_sort_register($header_items);

	$order_data = html_header_sort_order($page_count);
	$primarySort = '';

	foreach($order_data as $key => $direction) {
		$primarySort = $key;
		break;
	}

	print "<tr class='tableHeader'>";

	$i = 1;
	foreach ($header_items as $db_column => $display_array) {
		[$display_text, $icon, $direction, $align, $tip, $nohide, $isSort] = html_header_sort_column(
			$display_array, $db_column, $sort_column, $sort_direction, $order_data, $primarySort, 'fa fa-sort');

		if (($db_column == '') || (substr_count($db_column, 'nosort'))) {
			print '<th ' . ($tip != '' ? "title='" . html_escape($tip) . "'":'') . " class='$nohide $align' " . ((($i+1) == cacti_count($header_items)) ? "colspan='$last_item_colspan' " : '') . '>' . $display_text . '</th>';
		} else {
			print '<th ' . ($tip != '' ? "title='" . html_escape($tip) . "'":'') . " class='sortable $align $nohide $isSort'>";
			print "<div class='sortinfo' sort-return='" . ($return_to == '' ? 'main':$return_to) . "' sort-page='" . ($url == '' ? html_escape(get_current_page(false)):$url) . "' sort-column='$db_column' sort-direction='$direction'><div class='textSubHeaderDark'>" . $display_text . "<i class='$icon'></i></div></div></th>";
		}

		$i++;
	}

	print '</tr>';

	$page_count++;
}

/**
 * Draws a header row with a 'select all' checkbox in the last cell suitable for display inside of
 * a box element. When a user selects a column header, the callback function "filename" will be
 * called to handle the sort the column and display the altered results. Used as part of Cacti's
 * lib functionality.
 *
 * @param array $header_items An array containing a list of column items to display. The format is
 *   similar to the html_header, with the exception that it has three dimensions associated with
 *   each element (db_column => display_text, default_sort_order) alternatively (db_column =>
 *   array('display' = 'blah', 'align' = 'blah', 'sort' = 'blah')).
 * @param string $sort_column The value of current sort column.
 * @param string $sort_direction The value the current sort direction. The actual sort direction
 *   will be opposite this direction if the user selects the same named column.
 * @param bool $include_form Whether to include the 'select all' form.
 * @param string $form_action The url to post the 'select all' form to.
 * @param string $return_to The id of the object to inject output into as a result of the sort
 *   action.
 * @param string $prefix The prefix to use for the checkbox names.
 *
 * @return void No value is returned.
 */
function html_header_sort_checkbox($header_items, $sort_column, $sort_direction, $include_form = true, $form_action = '', $return_to = '', $prefix = 'chk') {
	static $page_count = 0;

	html_header_sort_register($header_items);

	$order_data = html_header_sort_order($page_count);
	$primarySort = '';

	foreach($order_data as $key => $direction) {
		$primarySort = $key;
		break;
	}

	/* default to the 'current' file */
	if ($form_action == '') { $form_action = get_current_page(); }

	print "<tr class='tableHeader'>";

	foreach($header_items as $db_column => $display_array) {
		[$display_text, $icon, $direction, $align, $tip, $nohide, $isSort] = html_header_sort_column(
			$display_array, $db_column, $sort_column, $sort_direction, $order_data, $primarySort, 'fa fa-sort');

		if (($db_column == '') || (substr_count($db_column, 'nosort'))) {
			print '<th ' . ($tip != '' ? "title='" . html_escape($tip) . "'":'') . " class='$align $nohide'>" . $display_text . '</th>';
		} else {
			print '<th ' . ($tip != '' ? "title='" . html_escape($tip) . "'":'') . " class='sortable $align $nohide $isSort'>";
			print "<div class='sortinfo' sort-return='" . ($return_to == '' ? 'main':$return_to) . "' sort-page='" . html_escape($form_action) . "' sort-column='$db_column' sort-direction='$direction'><div class='textSubHeaderDark'>" . $display_text . "<i class='$icon'></i></div></div></th>";
		}
	}

	print "<th class='tableSubHeaderCheckbox'><input id='selectall' class='checkbox' type='checkbox' title='" . __esc('Select All Rows'). "' data-prefix='$prefix'><label class='formCheckboxLabel' title='" . __esc('Select All Rows') . "' for='selectall'></label></th>" . ($include_form ? "<th style='display:none;'><form id='$prefix' name='$prefix' method='post' action='$form_action'></th>":'');
	print '</tr>';

	$page_count++;
}

/**
 * Draws a header row suitable for display inside of a box element. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $header_items An array containing a list of items to be included in the header
 *   alternatively and array of header names and alignment array('display' = 'blah', 'align' =
 *   'blah').
 * @param int $last_item_colspan The TD 'colspan' to apply to the last cell in the row.
 *
 * @return void No value is returned.
 */
function html_header($header_items, $last_item_colspan = 1) {
	print "<tr class='tableHeader " . (!$last_item_colspan > 1 ? 'tableFixed':'') . "'>";

	$i = 0;
	foreach($header_items as $item) {
		if (is_array($item)) {
			if (isset($item['nohide'])) {
				$nohide = 'nohide';
			} else {
				$nohide = '';
			}

			if (isset($item['align'])) {
				$align = $item['align'];
			} else {
				$align = 'left';
			}

			if (isset($item['tip'])) {
				$tip = $item['tip'];
			} else {
				$tip = '';
			}

			print '<th ' . ($tip != '' ? "title='" . html_escape($tip) . "' ":'') . "class='$nohide $align' " . ((($i+1) == cacti_count($header_items)) ? "colspan='$last_item_colspan' " : '') . '>' . html_escape($item['display']) . '</th>';
		} else {
			print '<th ' . ((($i+1) == cacti_count($header_items)) ? "colspan='$last_item_colspan' " : '') . '>' . html_escape($item) . '</th>';
		}

		$i++;
	}

	print '</tr>';
}

/**
 * Draws a header row suitable for display inside of a box element but for display as a section
 * title and not as a series of table header columns. Used as part of Cacti's lib functionality.
 *
 * @param mixed $header_item An array of the display name of the header for the section and
 *   optional alignment.
 * @param int $last_item_colspan The TD 'colspan' to apply to the last cell in the row.
 *
 * @return void No value is returned.
 */
function html_section_header($header_item, $last_item_colspan = 1) {
	print "<tr class='tableHeader " . (!$last_item_colspan > 1 ? 'tableFixed':'') . "'>";

	if (is_array($header_item) && isset($header_item['display'])) {
		print "<th " . (isset($header_item['align']) ? "style='text-align:" . $header_item['align'] . ";'":"") . " colspan='$last_item_colspan'>" . $header_item['display'] . '</th>';
	} else {
		print "<th colspan='$last_item_colspan'>" . $header_item . '</th>';
	}

	print '</tr>';
}

/**
 * Draws a header row with a 'select all' checkbox in the last cell suitable for display inside of
 * a box element. Used as part of Cacti's lib functionality.
 *
 * @param array $header_items An array containing a list of items to be included in the header
 *   alternatively and array of header names and alignment array('display' = 'blah', 'align' =
 *   'blah').
 * @param bool $include_form Whether to include the 'select all' form.
 * @param string $form_action The url to post the 'select all' form to.
 * @param bool $resizable Whether the table is resizable.
 * @param string $prefix The prefix to use for the checkbox names.
 *
 * @return void No value is returned.
 */
function html_header_checkbox($header_items, $include_form = true, $form_action = '', $resizable = true, $prefix = 'chk') {
	/* default to the 'current' file */
	if ($form_action == '') { $form_action = get_current_page(); }

	print "<tr class='tableHeader " . (!$resizable ? 'tableFixed':'') . "'>";

	foreach($header_items as $item) {
		if (is_array($item)) {
			if (isset($item['nohide'])) {
				$nohide = 'nohide';
			} else {
				$nohide = '';
			}

			if (isset($item['align'])) {
				$align = $item['align'];
			} else {
				$align = 'left';
			}

			if (isset($item['tip'])) {
				$tip = $item['tip'];
			} else {
				$tip = '';
			}

			print '<th ' . ($tip != '' ? " title='" . html_escape($tip) . "' ":'') . "class='$align $nohide'>" . html_escape($item['display']) . '</th>';
		} else {
			print "<th class='left'>" . html_escape($item) . '</th>';
		}
	}

	print "<th class='tableSubHeaderCheckbox'><input id='selectall' class='checkbox' type='checkbox' title='" . __esc('Select All Rows'). "' data-prefix='$prefix'><label class='formCheckboxLabel' title='" . __esc('Select All') . "' for='selectall'></label></th>" . ($include_form ? "<th style='display:none;'><form id='$prefix' name='$prefix' method='post' action='$form_action'></th>":'');
	print '</tr>';
}

/**
 * Draws the items for an html dropdown given an array of data. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $form_data An array containing data for this dropdown. it can be formatted in one
 *   of two ways: $array["id"] = "value"; -- or -- $array[0]["id"] = 43; $array[0]["name"] = "Red";.
 * @param string $column_display Used to identify the key to be used for display data. this is
 *   only applicable if the array is formatted using the second method above.
 * @param string $column_id Used to identify the key to be used for id data. this is only
 *   applicable if the array is formatted using the second method above.
 * @param mixed $form_previous_value The current value of this form element.
 *
 * @return void No value is returned.
 */
function html_create_list($form_data, $column_display, $column_id, $form_previous_value) {
	if (empty($column_display)) {
		if (cacti_sizeof($form_data)) {
			foreach (array_keys($form_data) as $id) {
				print '<option value="' . html_escape($id) . '"';

				if ($form_previous_value == $id) {
					print ' selected';
				}

				print '>' . html_escape(null_out_substitutions($form_data[$id])) . '</option>';
			}
		}
	} else {
		if (cacti_sizeof($form_data)) {
			foreach ($form_data as $row) {
				print "<option value='" . html_escape($row[$column_id]) . "'";

				if ($form_previous_value == $row[$column_id]) {
					print ' selected';
				}

				if (isset($row['host_id'])) {
					print '>' . html_escape($row[$column_display]) . '</option>';
				} else {
					print '>' . html_escape(null_out_substitutions($row[$column_display])) . '</option>';
				}
			}
		}
	}
}

/**
 * Sanifizes html to remove harmful content. Used as part of Cacti's lib functionality.
 *
 * @param string $string The string to be sanifized.
 *
 * @return string The sanitized string.
 */
function html_purify($string) {
	global $config;

	static $purifier = null;

	if ($purifier === null) {
		$settings = HTMLPurifier_Config::createDefault();

		/* HTMLPurifier defaults its definition cache to a directory inside its
		 * own library tree.  Packaged installs mount the web root read-only, so
		 * that write fails and every purify() call raises an E_USER_WARNING.
		 * Keep the cache with Cacti's other writable caches, and fall back to
		 * no serializer at all when even that is not writable. */
		if (isset($config['purifier_cache_path'])) {
			$cache_path = $config['purifier_cache_path'];
		} else {
			$cache_path = $config['base_path'] . '/cache/purifier';
		}

		if (is_dir($cache_path) && is_resource_writable($cache_path . '/')) {
			$settings->set('Cache.SerializerPath', $cache_path);
		} else {
			$settings->set('Cache.DefinitionImpl', null);
		}

		$purifier = new HTMLPurifier($settings);
	}

	return $purifier->purify($string);
}

/**
 * Sanitizes a request variable for display. Used as part of Cacti's lib functionality.
 *
 * @param string $string String the request variable to escape.
 *
 * @return string $new_string - the escaped request variable to be returned.
 */
function html_escape_request_var($string) {
	return html_escape(get_request_var($string));
}

/**
 * Sanitizes a string for display. Used as part of Cacti's lib functionality.
 *
 * @param mixed $string String the string to escape.
 *
 * @return string $new_string - the escaped string to be returned.
 */
function html_escape(mixed $string = '') : string {
	static $charset;

	if ($charset == '') {
		$charset = ini_get('default_charset');
	}

	if ($charset == '') {
		$charset = 'UTF-8';
	}

	// Grave Accent character can lead to xss
	if ($string !== null && $string !== '') {
		$string = str_replace('`', '&#96;', $string);

		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, $charset, false);
	} else {
		return '';
	}
}

/**
 * html_escape_attr - sanitizes a string for display in an HTML attribute
 *
 * @param mixed $string String the attribute value to escape
 *
 * @return string The escaped attribute value to be returned.
 */
function html_escape_attr(mixed $string = '') : string {
	static $charset;

	if ($string === null || $string === '') {
		return '';
	}

	if ($charset == '') {
		$charset = ini_get('default_charset');
	}

	if ($charset == '') {
		$charset = 'UTF-8';
	}

	// double_encode is enabled here (unlike html_escape) so that an
	// already-encoded entity in the input cannot survive into an attribute
	// value and be decoded back into a quote by the HTML parser.
	$string = htmlspecialchars((string) $string, ENT_QUOTES | ENT_HTML5, $charset, true);

	// Grave accent can lead to xss; htmlspecialchars leaves it untouched, so
	// replace it after escaping to avoid double-encoding the entity itself.
	return str_replace('`', '&#96;', $string);
}

/**
 * Takes a string and breaks it into a number of <br> separated segments. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $string String to be modified and returned.
 * @param int $length The maximal string length to split to.
 * @param int $forgiveness The maximum number of characters to walk back from to determine the
 *   correct break location.
 *
 * @return string $new_string - the modified string to be returned.
 */
function html_split_string($string, $length = 90, $forgiveness = 10) {
	$new_string = '';
	$j    = 0;
	$done = false;

	while (!$done) {
		if (mb_strlen($string, 'UTF-8') > $length) {
			for($i = 0; $i < $forgiveness; $i++) {
				if (substr($string, $length-$i, 1) == ' ') {
					$new_string .= mb_substr($string, 0, $length-$i, 'UTF-8') . '<br>';

					break;
				}
			}

			$string = mb_substr($string, $length-$i, NULL, 'UTF-8');
		} else {
			$new_string .= $string;
			$done        = true;
		}

		$j++;
		if ($j > 4) break;
	}

	return $new_string;
}

/**
 * Draws a nicely formatted list of graph items for display on an edit form. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $item_list An array representing the list of graph items. this array should come
 *   directly from the output of db_fetch_assoc().
 * @param string $filename The filename to use when referencing any external url.
 * @param string $url_data Any extra GET url information to pass on when referencing any external
 *   url.
 * @param bool $disable_controls Whether to hide all edit/delete functionality on this form.
 *
 * @return void No value is returned.
 */
function draw_graph_items_list($item_list, $filename, $url_data, $disable_controls) {
	global $config;

	include($config['include_path'] . '/global_arrays.php');

	$display_text = [
		__('Graph Item'),
		__('#'),
		__('Data Source'),
		__('Graph Item Type'),
		__('CF Type'),
		__('GPrint'),
		__('CDEF'),
		__('VDEF'),
		__('Alpha %'),
		__('Item Color'),
	];

	$group_counter    = 0;
	$_graph_type_name = '';

	$i = 0;

	html_header($display_text, 4);

	if (cacti_sizeof($item_list)) {
		foreach ($item_list as $item) {
			/* graph grouping display logic */
			$bold    = false;
			$class   = false;
			$rclass  = '';
			$hreturn = '';
			$rid     = "row_$i";
			$title   = '';

			if (!preg_match('/(GPRINT|TEXTALIGN|HRULE|VRULE|TICK)/', $graph_item_types[$item['graph_type_id']])) {
				$bold  = true;
				$class = true;
				$item['gprint_name'] = __('N/A');

				if ($group_counter % 2 == 0) {
					$rclass = 'graphItem';
				} else {
					$rclass = 'graphItemAlternate';
				}

				$group_counter++;
			}

			$_graph_type_name = $graph_item_types[$item['graph_type_id']];

			/* alternating row color */
			if ($class == false) {
				$rclass = 'tableRowGraph' . ($bold ? ' bold':'');
			} else {
				$rclass = 'tableRowGraph' . ($bold ? ' bold ':' ') . $rclass;
			}

			form_alternate_row_class($rid, $rclass);

			$url = "$filename?action=item_edit&id=" . $item['id'] . "&$url_data";

			if (!$disable_controls) {
				form_selectable_cell(filter_value(__('Item # %d', ($i+1)), '', $url), $rid);
			} else {
				form_selectable_cell(__('Item # %d', ($i+1)), $rid);
			}

			form_selectable_ecell($item['sequence'], $rid);

			if ($item['data_source_name'] == '') {
				$item['data_source_name'] = __('No Source');
			}

			switch (true) {
				case preg_match('/(TEXTALIGN)/', $_graph_type_name):
					$title = 'TEXTALIGN: ' . ucfirst($item['textalign']);
					break;
				case preg_match('/(TICK)/', $_graph_type_name):
					$title = $item['data_source_name'] . ': ' . $item['text_format'];
					break;
				case preg_match('/(AREA|STACK|GPRINT|LINE[123])/', $_graph_type_name):
					$title = $item['data_source_name'] . ': ' . $item['text_format'];
					break;
				case preg_match('/(HRULE)/', $_graph_type_name):
					$title = 'HRULE: ' . $item['value'];
					break;
				case preg_match('/(VRULE)/', $_graph_type_name):
					$title = 'VRULE: ' . $item['value'];
					break;
				case preg_match('/(COMMENT)/', $_graph_type_name):
					$title = 'COMMENT: ' . $item['text_format'];
					break;
			}

			if (preg_match('/(TEXTALIGN)/', $_graph_type_name)) {
				$hreturn = '';
			} elseif ($item['hard_return'] == 'on') {
				$hreturn = "<span style='font-weight:bold;color:#FF0000;'>&lt;HR&gt;</span>";
			}

			/* data source */
			form_selectable_cell(html_escape($title) . $hreturn, $rid);

			/* graph item type */
			form_selectable_cell($graph_item_types[$item['graph_type_id']], $rid);

			if (!preg_match('/(TICK|TEXTALIGN|HRULE|VRULE)/', $_graph_type_name)) {
				form_selectable_cell($consolidation_functions[$item['consolidation_function_id']], $rid);
			} else {
				form_selectable_cell(__('N/A'), $rid);
			}

			form_selectable_ecell($item['gprint_name'], $rid);
			form_selectable_ecell($item['cdef_name'], $rid);
			form_selectable_ecell($item['vdef_name'], $rid);

			/* alpha type */
			if (preg_match('/(AREA|STACK|TICK|LINE[123])/', $_graph_type_name)) {
				form_selectable_ecell(round((hexdec($item['alpha'])/255)*100) . '%', $rid);
			} else {
				form_selectable_cell('', $rid);
			}

			/* color name */
			if (!preg_match('/(TEXTALIGN)/', $_graph_type_name)) {
				form_selectable_ecell('', $rid, '', !empty($item['hex']) ? 'width:1%;background-color:#' . html_escape($item['hex']) : '');
				form_selectable_ecell($item['hex'], $rid);
			} else {
				form_selectable_ecell('', $rid);
				form_selectable_ecell('', $rid);
			}

			if ($disable_controls == false) {
				$line = '';

				if ($i != cacti_sizeof($item_list)-1) {
					$line .= "<span><a class='moveArrow fa fa-caret-down cactiPostAction' title='" . __esc('Move Down'). "' href='#' data-url='" . html_escape("$filename?action=item_movedown&id=" . $item['id'] . "&$url_data") . "'></a></span>";
				} else {
					$line .= "<span class='moveArrowNone'></span>";
				}

				if ($i > 0) {
					$line .= "<span><a class='moveArrow fa fa-caret-up cactiPostAction' title='" . __esc('Move Up') . "' href='#' data-url='" . html_escape("$filename?action=item_moveup&id=" . $item['id'] . "&$url_data") . "'></a></span>";
				} else {
					$line .= "<span class='moveArrowNone'></span>";
				}

				form_selectable_cell($line, $rid, '', 'right nowrap');

				$line = "<a class='deleteMarker fa fa-times cactiPostAction' title='" . __esc('Delete') . "' href='#' data-url='" . html_escape("$filename?action=item_remove&id=" . $item['id'] . "&nostate=true&$url_data") . "'></a>";

				form_selectable_cell($line, $rid, '1%', 'right');
			}

			form_end_row();

			$i++;
		}
	} else {
		print "<tr class='tableRow'><td colspan='7'><em>" . __('No Items') . '</em></td></tr>';
	}
}

/**
 * Determines if current selection is active. Used as part of Cacti's lib functionality.
 *
 * @param string $menu_url Url of current page.
 *
 * @return true If active, false if not.
 */
function is_menu_pick_active($menu_url) {
	static $url_array, $url_parts;

	$menu_parts = array();

	/* special case for host.php?action=edit&create=true */
	if (strpos($_SERVER['REQUEST_URI'], 'host.php?action=edit&create=true') !== false) {
		if (strpos($menu_url, 'host.php?action=edit&create=true') !== false) {
			return true;
		} else {
			return false;
		}
	} elseif (strpos($_SERVER['REQUEST_URI'], 'graph_templates_items.php') !== false) {
		/* special case for Graph Template items edit */
		if (strpos($menu_url, 'graph_templates.php') !== false) {
			return true;
		} else {
			return false;
		}
	} elseif (strpos($_SERVER['REQUEST_URI'], 'graph_items.php') !== false) {
		/* special case for Graph items edit */
		if (strpos($menu_url, 'graphs.php') !== false) {
			return true;
		} else {
			return false;
		}
	} elseif (strpos($_SERVER['REQUEST_URI'], 'color_templates_items.php') !== false) {
		/* special case for Color Templates items edit */
		if (strpos($menu_url, 'color_templates.php') !== false) {
			return true;
		} else {
			return false;
		}
	} elseif (!is_array($url_array) || (is_array($url_array) && !cacti_sizeof($url_array))) {
		/* break out the URL and variables */
		$url_array = parse_url($_SERVER['REQUEST_URI']);
		if (isset($url_array['query'])) {
			parse_str($url_array['query'], $url_parts);
		} else {
			$url_parts = array();
		}
	}

	// Host requires another check
	if (strpos($menu_url, 'host.php?action=edit&create=true') !== false) {
		return false;
	}

	$menu_array = parse_url($menu_url);
	if ($menu_array === false) {
		return false;
	}

	if (! array_key_exists('path', $menu_array)) {
		return false;
	}

	$base_url_path = isset($url_array['path']) ? basename($url_array['path']) : '';
	if (empty($base_url_path)) {
		cacti_log('INFO: Empty url path detceted - ' . json_encode($url_array), false, 'MENU', POLLER_VERBOSITY_DEBUG);
		return false;
	}

	$base_menu_path = isset($url_array['path']) ? basename($menu_array['path']) : '';
	if (empty($base_menu_path)) {
		cacti_log('INFO: Empty menu path detceted - ' . json_encode($menu_array), false, 'MENU', POLLER_VERBOSITY_DEBUG);
		return false;
	}

	if ($base_url_path == $base_menu_path) {
		if (isset($menu_array['query'])) {
			parse_str($menu_array['query'], $menu_parts);
		} else {
			$menu_parts = array();
		}

		if (isset($menu_parts['id'])) {
			if (isset($url_parts['id'])) {
				if ($menu_parts['id'] == $url_parts['id']) {
					return true;
				}
			}
		} elseif (isset($menu_parts['action'])) {
			if (isset($url_parts['action'])) {
				if ($menu_parts['action'] == $url_parts['action']) {
					return true;
				}
			}
		} else {
			return true;
		}
	}

	return false;
}

/**
 * Draws the cacti menu for display in the console. Used as part of Cacti's lib functionality.
 *
 * @param mixed $user_menu The user menu to display.
 *
 * @return void No value is returned.
 */
function draw_menu($user_menu = '') {
	global $config, $user_auth_realm_filenames, $menu, $menu_glyphs;

	if (!is_array($user_menu)) {
		$user_menu = $menu;
	}

	print "<tr><td><table width='100%'><tr><td><div id='menu'><ul id='nav' role='menu'>";

	/* loop through each header */
	$i = 0;
	$headers = array();
	foreach ($user_menu as $header_name => $header_array) {
		/* pass 1: see if we are allowed to view any children */
		$show_header_items = false;
		foreach ($header_array as $item_url => $item_title) {
			if (preg_match('#link.php\?id=(\d+)#', $item_url, $matches)) {
				if (is_realm_allowed($matches[1]+10000)) {
					$show_header_items = true;
				} else {
					$show_header_items = false;
				}
			} else {
				$current_realm_id = (isset($user_auth_realm_filenames[basename($item_url)]) ? $user_auth_realm_filenames[basename($item_url)] : 0);

				if (is_realm_allowed($current_realm_id)) {
					$show_header_items = true;
				} elseif (api_user_realm_auth(strtok($item_url, '?'))) {
					$show_header_items = true;
				}
			}
		}

		if ($show_header_items == true) {
			// Let's give our menu li's a unique id
			$id = 'menu_' . strtolower(clean_up_name($header_name));
			if (isset($headers[$id])) {
				$id .= '_' . $i++;
			}
			$headers[$id] = true;

			if (isset($menu_glyphs[$header_name])) {
				$glyph = '<i class="menu_glyph ' . $menu_glyphs[$header_name] . '"></i>';
			} else {
				$glyph = '<i class="menu_glyph fa fa-folder"></i>';
			}

			print "<li class='menuitem' role='menuitem' aria-haspopup='true' id='$id'><a class='menu_parent active' href='#'>$glyph<span>$header_name</span></a>";
			print "<ul role='menu' id='{$id}_div' style='display:block;'>";

			/* pass 2: loop through each top level item and render it */
			foreach ($header_array as $item_url => $item_title) {
				$basename = explode('?', basename($item_url));
				$basename = $basename[0];
				$current_realm_id = (isset($user_auth_realm_filenames[$basename]) ? $user_auth_realm_filenames[$basename] : 0);

				/* if this item is an array, then it contains sub-items. if not, is just
				the title string and needs to be displayed */
				if (is_array($item_title)) {
					$i = 0;

					if ($current_realm_id == -1 || is_realm_allowed($current_realm_id) || !isset($user_auth_realm_filenames[$basename])) {
						/* if the current page exists in the sub-items array, draw each sub-item */
						if (array_key_exists(get_current_page(), $item_title) == true) {
							$draw_sub_items = true;
						} else {
							$draw_sub_items = false;
						}

						foreach ($item_title as $item_sub_url => $item_sub_title) {
							if (substr($item_sub_url, 0, 10) == 'EXTERNAL::') {
								$item_sub_external = true;
								$item_sub_url = substr($item_sub_url, 10);
							} else {
								$item_sub_external = false;
								$item_sub_url = $config['url_path'] . $item_sub_url;
							}

							/* always draw the first item (parent), only draw the children if we are viewing a page
							that is contained in the sub-items array */
							if (($i == 0) || ($draw_sub_items)) {
								if (is_menu_pick_active($item_sub_url)) {
									print "<li><a role='menuitem' class='pic selected' href='";
									print html_escape($item_sub_url) . "'";
									if ($item_sub_external) {
										print " target='_blank' rel='noopener'";
									}
									print ">$item_sub_title</a></li>";
								} else {
									print "<li><a role='menuitem' class='pic' href='";
									print html_escape($item_sub_url) . "'";
									if ($item_sub_external) {
										print " target='_blank' rel='noopener'";
									}
									print ">$item_sub_title</a></li>";
								}
							}

							$i++;
						}
					}
				} else {
					if ($current_realm_id == -1 || is_realm_allowed($current_realm_id) || !isset($user_auth_realm_filenames[$basename])) {
						/* draw normal (non sub-item) menu item */
						if (substr($item_url, 0, 10) == 'EXTERNAL::') {
							$item_external = true;
							$item_url = substr($item_url, 10);
						} else {
							$item_external = false;
							$item_url = $config['url_path'] . $item_url;
						}
						if (is_menu_pick_active($item_url)) {
							print "<li><a role='menuitem' class='pic selected' href='";
							print html_escape($item_url) . "'";
							if ($item_external) {
								print " target='_blank' rel='noopener'";
							}
							print ">$item_title</a></li>";
						} else {
							print "<li><a role='menuitem' class='pic' href='";
							print html_escape($item_url) . "'";
							if ($item_external) {
								print " target='_blank' rel='noopener'";
							}
							print ">$item_title</a></li>";
						}
					}
				}
			}

			print '</ul></li>';
		}
	}

	print '</ul></div></td></tr></table></td></tr>';
}

/**
 * Draws a table the allows the user to select an action to perform on one or more data elements.
 * Used as part of Cacti's lib functionality.
 *
 * @param array $actions_array An array that contains a list of possible actions. this array
 *   should be compatible with the form_dropdown() function.
 * @param int $delete_action If there is a delete action that should suppress removal of rows
 *   specify it here. If you don't want any delete actions, set to 0.
 *
 * @return void No value is returned.
 */
function draw_actions_dropdown($actions_array, $delete_action = 1) {
	global $config;

	if ($actions_array === NULL || cacti_sizeof($actions_array) == 0) {
		return;
	}

	if (!isset($actions_array[0])) {
		$my_actions[0]  = __('Choose an action');
		$my_actions    += $actions_array;
		$actions_array  = $my_actions;
	}

	?>
	<div class='actionsDropdown'>
		<div>
			<?php form_dropdown('drp_action', $actions_array, '', '', '0', '', '');?>
			<span class='actionsDropdownButton'><input type='submit' class='ui-button ui-corner-all ui-widget' id='submit' value='<?php print __esc('Go');?>' title='<?php print __esc('Execute Action');?>'></span>
		</div>
	</div>
	<input type='hidden' id='action' name='action' value='actions'>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

	function setDisabled() {
		$('tr[id^="line"]').addClass('selectable').prop('disabled', false).removeClass('disabled_row').off('click').prop('disabled', false);

		if ($('#drp_action').val() == <?php print $delete_action;?>) {
			$(':checkbox.disabled').each(function(data) {
				$(this).closest('tr').addClass('disabled_row');
				if ($(this).is(':checked')) {
					$(this).prop('checked', false).removeAttr('aria-checked').removeAttr('data-prev-check');
					$(this).closest('tr').removeClass('selected');
				}
				$(this).prop('disabled', true).closest('tr').removeClass('selected');
			});

			$('#submit').each(function() {
				if ($(this).button('instance')) {
					$(this).button('enable');
				} else {
					$(this).prop('disabled', false);
				}
			});
		} else if ($('#drp_action').val() == 0) {
			$(':checkbox.disabled').each(function(data) {
				$(this).prop('disabled', false);
			});

			$('#submit').each(function() {
				if ($(this).button('instance')) {
					$(this).button('disable');
				} else {
					$(this).prop('disabled', true);
				}
			});
		} else if (<?php print $delete_action;?> != 0) {
			$('#submit').each(function() {
				if ($(this).button('instance')) {
					$(this).button('enable');
				} else {
					$(this).prop('disabled', false);
				}
			});
		}

		$('tr[id^="line"]').filter(':not(.disabled_row)').on('click', function(event) {
			selectUpdateRow(event, $(this));
		});
	}

	$(function() {
		setDisabled();

		$('#drp_action').on('change', function() {
			setDisabled();
		});
	});
	</script>
	<?php
}

/**
 * Deprecated functions. Used as part of Cacti's lib functionality.
 *
 * @param string $matrix_name The name to be displayed in the matrix header.
 * @param string $matrix_text_color The color of the text in the matrix header.
 * @param int $column_span The number of columns the header item should span. Default is 1.
 *
 * @return void No value is returned.
 *
 * @deprecated This function is deprecated
 */
function DrawMatrixHeaderItem($matrix_name, $matrix_text_color, $column_span = 1) {
	?>
	<th style='height:1px;' colspan='<?php print $column_span;?>'>
		<div class='textSubHeaderDark'><?php print $matrix_name;?></div>
	</th>
	<?php
}

/**
 * Generates an HTML table row with a single cell containing the provided text. This function
 * creates a table row (`<tr>`) with a single table data cell (`<td>`) that contains the provided
 * text. The text is escaped using the `htmle` function to prevent XSS attacks. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $text The text to be displayed inside the table cell.
 *
 * @return void No value is returned.
 */
function form_area($text) {
	?>
	<tr>
		<td class='textArea'>
			<?php print html_escape($text);?>
		</td>
	</tr>
	<?php
}

/**
 * Determines if current passed url is considered to be a console page. Used as part of Cacti's
 * lib functionality.
 *
 * @param string $url Url - url to be checked.
 *
 * @return true If console page, false if not.
 */
function is_console_page($url) {
	global $menu;

	$basename = basename($url);

	if ($basename == 'index.php') {
		return true;
	}

	if ($basename == 'rrdcleaner.php') {
		return true;
	}

	$result = api_plugin_hook_function('is_console_page', $url);

	/* a plugin answers with a changed url, though some answer true or false */
	if ($result === true || (is_string($result) && $result != $url)) {
		return true;
	}

	if (cacti_sizeof($menu)) {
		foreach($menu as $section => $children) {
			if (cacti_sizeof($children)) {
				foreach($children as $page => $name) {
					if (basename($page) == $basename) {
						return true;
					}
				}
			}
		}
	}

	return false;
}

/**
 * Handles the HTML show tabs left. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function html_show_tabs_left() {
	global $config, $tabs_left;

	$realm_allowed     = array();
	$realm_allowed[7]  = is_realm_allowed(7);
	$realm_allowed[8]  = is_realm_allowed(8);
	$realm_allowed[18] = is_realm_allowed(18);
	$realm_allowed[19] = is_realm_allowed(19);
	$realm_allowed[21] = is_realm_allowed(21);
	$realm_allowed[22] = is_realm_allowed(22);

	if ($realm_allowed[8]) {
		$show_console_tab = true;
	} else {
		$show_console_tab = false;
	}

	if (get_selected_theme() == 'classic') {
		if ($show_console_tab == true) {
			?><a id='tab-console' <?php print (is_console_page(get_current_page()) ? " class='selected'":'');?> href='<?php print $config['url_path']; ?>index.php'><img src='<?php echo $config['url_path']; ?>images/tab_console<?php print (is_console_page(get_current_page()) ? '_down':'');?>.gif' alt='<?php print __('Console');?>'></a><?php
		}

		if ($realm_allowed[7]) {
			if ($config['poller_id'] > 1 && $config['connection'] != 'online') {
				// Don't show graphs tab when offline
			} else {
				$file = get_current_page();
				if ($file == 'graph_view.php' || $file == 'graph.php') {
					print "<a id='tab-graphs' class='selected' href='" . html_escape($config['url_path'] . 'graph_view.php') . "'><img src='" . $config['url_path'] . "images/tab_graphs_down.gif' alt='" . __('Graphs') . "'></a>";
				} else {
					print "<a id='tab-graphs' href='" . html_escape($config['url_path'] . 'graph_view.php') . "'><img src='" . $config['url_path'] . "images/tab_graphs.gif' alt='" . __('Graphs') . "'></a>";
				}
			}
		}

		if ($realm_allowed[21] || $realm_allowed[22]) {
			if ($config['poller_id'] > 1) {
				// Don't show reports table if not poller 1
			} else {
				if (substr_count($_SERVER['REQUEST_URI'], 'reports_')) {
					print '<a id="tab-reports" href="' . $config['url_path'] . ($realm_allowed[21] === true ? 'reports_admin.php':'reports_user.php') . '"><img src="' . $config['url_path'] . 'images/tab_nectar_down.gif" alt="' . __('Reporting') . '"></a>';
				} else {
					print '<a id="tab-reports" href="' . $config['url_path'] . ($realm_allowed[21] === true ? 'reports_admin.php':'reports_user.php') . '"><img src="' . $config['url_path'] . 'images/tab_nectar.gif" alt="' . __('Reporting') . '"></a>';
				}
			}
		}

		if ($realm_allowed[18] || $realm_allowed[19]) {
			if (substr_count($_SERVER['REQUEST_URI'], 'clog')) {
				print '<a id="tab-logs" href="' . $config['url_path'] . ($realm_allowed[18] ? 'clog.php':'clog_user.php') . '"><img src="' . $config['url_path'] . 'images/tab_clog_down.png" alt="' . __('Logs'). '"></a>';
			} else {
				print '<a id="tab-logs" href="' . $config['url_path'] . ($realm_allowed[18] ? 'clog.php':'clog_user.php') . '"><img src="' . $config['url_path'] . 'images/tab_clog.png" alt="' . __('Logs') . '"></a>';
			}
		}

		api_plugin_hook('top_graph_header_tabs');

		if ($config['poller_id'] > 1 && $config['connection'] != 'online') {
			// Only show external links when online
		} else {
			$external_links = db_fetch_assoc('SELECT id, title
				FROM external_links
				WHERE style="TAB"
				AND enabled="on"
				ORDER BY sortorder');

			if (cacti_sizeof($external_links)) {
				foreach($external_links as $tab) {
					if (is_realm_allowed($tab['id']+10000)) {
						$parsed_url = parse_url($_SERVER['REQUEST_URI']);
						$down = false;

						if (basename($parsed_url['path']) == 'link.php') {
							if (isset($parsed_url['query'])) {
								$queries = explode('&', $parsed_url['query']);
								foreach($queries as $q) {
									[$var, $value] = explode('=', $q);
									if ($var == 'id') {
										if ($value == $tab['id']) {
											$down = true;
											break;
										}
									}
								}
							}
						}

						print '<a id="tab-link' . $tab['id'] . '" href="' . $config['url_path'] . 'link.php?id=' . $tab['id'] . '"><img src="' . get_classic_tabimage($tab['title'], $down) . '" alt="' . html_escape($tab['title']) . '"></a>';
					}
				}
			}
		}
	} else {
		/* a user may have none of the tabs below, as with only the Update Profile realm */
		if (!is_array($tabs_left)) {
			$tabs_left = array();
		}

		if ($show_console_tab) {
			$tabs_left[] =
			array(
				'title' => __('Console'),
				'id'	=> 'tab-console',
				'url'   => $config['url_path'] . 'index.php',
			);
		}

		if ($realm_allowed[7]) {
			if ($config['poller_id'] > 1 && $config['connection'] != 'online') {
				// Don't show the graphs tab when offline
			} else {
				$tabs_left[] =
					array(
						'title' => __('Graphs'),
						'id'	=> 'tab-graphs',
						'url'   => $config['url_path'] . 'graph_view.php',
					);
			}
		}

		if ($realm_allowed[21] || $realm_allowed[22]) {
			if ($config['poller_id'] > 1) {
				// Don't show the reports tab on other pollers
			} else {
				$tabs_left[] =
					array(
						'title' => __('Reporting'),
						'id'	=> 'tab-reports',
						'url'   => $config['url_path'] . ($realm_allowed[21] ? 'reports_admin.php':'reports_user.php'),
					);
			}
		}

		if ($realm_allowed[18] || $realm_allowed[19]) {
			$tabs_left[] =
				array(
					'title' => __('Logs'),
					'id'	=> 'tab-logs',
					'url'   => $config['url_path'] . ($realm_allowed[18] ? 'clog.php':'clog_user.php'),
				);
		}

		// Get Plugin Text Out of Band
		ob_start();
		api_plugin_hook('top_graph_header_tabs');

		$tab_text = trim(ob_get_clean());
		$tab_text = str_replace('<a', '', $tab_text);
		$tab_text = str_replace('</a>', '|', $tab_text);
		$tab_text = str_replace('<img', '', $tab_text);
		$tab_text = str_replace('<', '', $tab_text);
		$tab_text = str_replace('"', "'", $tab_text);
		$tab_text = str_replace('>', '', $tab_text);
		$elements = explode('|', $tab_text);
		$count    = 0;

		foreach($elements as $p) {
			$p = trim($p);

			if ($p == '') {
				continue;
			}

			$altpos  = strpos($p, 'alt=');
			$hrefpos = strpos($p, 'href=');
			$idpos   = strpos($p, 'id=');

			if ($altpos !== false) {
				$alt = substr($p, $altpos+4);
				$parts = explode("'", $alt);
				if ($parts[0] == '') {
					$alt = $parts[1];
				} else {
					$alt = $parts[0];
				}
			} else {
				$alt = __('Title');
			}

			if ($hrefpos !== false) {
				$href = substr($p, $hrefpos+5);
				$parts = explode("'", $href);
				if ($parts[0] == '') {
					$href = $parts[1];
				} else {
					$href = $parts[0];
				}
			} else {
				$href = 'unknown';
			}

			if ($idpos !== false) {
				$id = substr($p, $idpos+3);
				$parts = explode("'", $id);
				if ($parts[0] == '') {
					$id = $parts[1];
				} else {
					$id = $parts[0];
				}
			} else {
				$id = 'unknown' . $count;
				$count++;
			}

			$tabs_left[] = array('title' => ucwords($alt), 'id' => 'tab-' . $id, 'url' => $href);
		}

		if ($config['poller_id'] > 1 && $config['connection'] != 'online') {
			// Only show external links when online
		} else {
			$external_links = db_fetch_assoc('SELECT id, title
				FROM external_links
				WHERE style="TAB"
				AND enabled="on"
				ORDER BY sortorder');

			if (cacti_sizeof($external_links)) {
				foreach($external_links as $tab) {
					if (is_realm_allowed($tab['id']+10000)) {
						$tabs_left[] =
							array(
								'title' => $tab['title'],
								'id'    => 'tab-link' . $tab['id'],
								'url'   => $config['url_path'] . 'link.php?id=' . $tab['id']
							);
					}
				}
			}
		}

		$i = 0;
		$me_base = get_current_page();
		foreach($tabs_left as $tab) {
			$tab_base = basename($tab['url']);

			if ($tab_base == 'graph_view.php' && ($me_base == 'graph_view.php' || $me_base == 'graph.php')) {
				$tabs_left[$i]['selected'] = true;
			} elseif (isset_request_var('id') && ($tab_base == 'link.php?id=' . get_nfilter_request_var('id')) && $me_base == 'link.php') {
				$tabs_left[$i]['selected'] = true;
			} elseif ($tab_base == 'index.php' && is_console_page($me_base)) {
				$tabs_left[$i]['selected'] = true;
			} elseif ($tab_base == $me_base) {
				$tabs_left[$i]['selected'] = true;
			}

			$i++;
		}

		$i = 0;

		print "<div class='maintabs'><nav><ul role='tablist'>";

		foreach($tabs_left as $tab) {
			if (isset($tab['id'])) {
				$id = $tab['id'];
			} else {
				$id = 'anchor' . $i;
				$i++;
			}

			print "<li><a id='$id' role='tab' class='lefttab" . (isset($tab['selected']) ? " selected' aria-selected='true'":"' aria-selected='false'") . " href='" . html_escape($tab['url']) . "'><span class='fa glyph_$id'></span><span class='text_$id'>" . html_escape($tab['title']) . "</span></a><a id='menu-$id' class='maintabs-submenu' href='#'><i class='fa fa-angle-down'></i></a></li>";
		}

		print "<li class='ellipsis maintabs-submenu-ellipsis'><a id='menu-ellipsis' role='tab' aria-selected='false' class='submenu-ellipsis' href='#'><i class='fa fa-angle-down'></i></a></li>";

		print '</ul></nav></div>';
	}
}

/**
 * Handles the HTML graph tabs right. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function html_graph_tabs_right() {
	global $config, $tabs_right;

	$theme = get_selected_theme();

	if ($theme == 'classic') {
		if (is_view_allowed('show_tree')) {
			?><a class='righttab' id='treeview' href='<?php print html_escape($config['url_path'] . 'graph_view.php?action=tree');?>'><img src='<?php print $config['url_path']; ?>images/tab_mode_tree<?php
			if (isset_request_var('action') && get_nfilter_request_var('action') == 'tree') {
				print '_down';
			}?>.gif' title='<?php print __esc('Tree View');?>' alt=''></a><?php
		}?><?php

		if (is_view_allowed('show_list')) {
			?><a class='righttab' id='listview' href='<?php print html_escape($config['url_path'] . 'graph_view.php?action=list');?>'><img src='<?php print $config['url_path']; ?>images/tab_mode_list<?php
			if (isset_request_var('action') && get_nfilter_request_var('action') == 'list') {
				print '_down';
			}?>.gif' title='<?php print __esc('List View');?>' alt=''></a><?php
		}?><?php

		if (is_view_allowed('show_preview')) {
			?><a class='righttab' id='preview' href='<?php print html_escape($config['url_path'] . 'graph_view.php?action=preview');?>'><img src='<?php print $config['url_path']; ?>images/tab_mode_preview<?php
			if (isset_request_var('action') && get_nfilter_request_var('action') == 'preview') {
				print '_down';
			}?>.gif' title='<?php print __esc('Preview View');?>' alt=''></a><?php
		}?>&nbsp;<br>
		<?php
	} else {
		$tabs_right = array();

		if (is_view_allowed('show_tree')) {
			$tabs_right[] = array(
				'title' => __('Tree View'),
				'image' => 'include/themes/' . $theme . '/images/tab_tree.gif',
				'id'    => 'tree',
				'url'   => 'graph_view.php?action=tree',
			);
		}

		if (is_view_allowed('show_list')) {
			$tabs_right[] = array(
				'title' => __('List View'),
				'image' => 'include/themes/' . $theme . '/images/tab_list.gif',
				'id'    => 'list',
				'url'   => 'graph_view.php?action=list',
			);
		}

		if (is_view_allowed('show_preview')) {
			$tabs_right[] = array(
				'title' => __('Preview'),
				'image' => 'include/themes/' . $theme . '/images/tab_preview.gif',
				'id'    => 'preview',
				'url'   => 'graph_view.php?action=preview',
			);
		}

		$i = 0;
		foreach($tabs_right as $tab) {
			if ($tab['id'] == 'tree') {
				if (isset_request_var('action') && get_nfilter_request_var('action') == 'tree') {
					$tabs_right[$i]['selected'] = true;
				}
			} elseif ($tab['id'] == 'list') {
				if (isset_request_var('action') && get_nfilter_request_var('action') == 'list') {
					$tabs_right[$i]['selected'] = true;
				}
			} elseif ($tab['id'] == 'preview') {
				if (isset_request_var('action') && get_nfilter_request_var('action') == 'preview') {
					$tabs_right[$i]['selected'] = true;
				}
			} elseif (strstr(get_current_page(false), $tab['url'])) {
				$tabs_right[$i]['selected'] = true;
			}

			$i++;
		}

		print "<div class='tabs' style='float:right;'><nav><ul role='tablist'>";
		foreach($tabs_right as $tab) {
			switch($tab['id']) {
			case 'tree':
				if (isset($tab['image']) && $tab['image'] != '') {
					print "<li><a id='treeview' role='tab' title='" . html_escape($tab['title']) . "' class='righttab " . (isset($tab['selected']) ? " selected' aria-selected='true'":"' aria-selected='false'") . " href='" . $tab['url'] . "'><img src='" . $config['url_path'] . $tab['image'] . "' alt='' style='vertical-align:bottom;'></a></li>";
				} else {
					print "<li><a role='tab' title='" . html_escape($tab['title']) . "' class='righttab " . (isset($tab['selected']) ? " selected' aria-selected='true'":"' aria-selected='false'") . " href='" . $tab['url'] . "'>" . html_escape($tab['title']) . '</a></li>';
				}
				break;
			case 'list':
				if (isset($tab['image']) && $tab['image'] != '') {
					print "<li><a id='listview' role='tab' title='" . html_escape($tab['title']) . "' class='righttab " . (isset($tab['selected']) ? " selected' aria-selected='true'":"' aria-selected='false'") . " href='" . $tab['url'] . "'><img src='" . $config['url_path'] . $tab['image'] . "' alt='' style='vertical-align:bottom;'></a></li>";
				} else {
					print "<li><a role='tab' title='" . html_escape($tab['title']) . "' class='righttab " . (isset($tab['selected']) ? " selected' aria-selected='true'":"' aria-selected='false'") . " href='" . $tab['url'] . "'>" . html_escape($tab['title']) . '</a></li>';
				}

				break;
			case 'preview':
				if (isset($tab['image']) && $tab['image'] != '') {
					print "<li><a role='tab' id='preview' title='" . html_escape($tab['title']) . "' class='righttab " . (isset($tab['selected']) ? " selected' aria-selected='true'":"' aria-selected='false'") . " href='" . $tab['url'] . "'><img src='" . $config['url_path'] . $tab['image'] . "' alt='' style='vertical-align:bottom;'></a></li>";
				} else {
					print "<li><a role='tab' title='" . html_escape($tab['title']) . "' class='righttab " . (isset($tab['selected']) ? " selected' aria-selected='true'":"' aria-selected='false'") . " href='" . $tab['url'] . "'>" . html_escape($tab['title']) . '</a></li>';
				}

				break;
			}
		}
		print '</ul></nav></div>';
	}
}

/**
 * Renders the standard search caption and text input table cells.
 *
 * @param bool $with_name Preserve a native form name where the caller uses one.
 * @param bool $rounded Preserve the caller's rounded input styling.
 *
 * @return void No value is returned.
 */
function html_search_filter($with_name = false, $rounded = true) {
	print "<td><label for='filter'>" . __esc('Search') . '</label></td>';
	print "<td><input type='text' class='ui-state-default" . ($rounded ? ' ui-corner-all' : '') . "' id='filter'";
	print ($with_name ? " name='filter'" : '') . " size='25' value='" . html_escape_request_var('filter') . "'></td>";
}

/**
 * Renders the standard row-count caption and dropdown table cells.
 *
 * @param string $caption Visible text used to label the rows control.
 * @param bool $with_name Preserve a native form name where the caller uses one.
 *
 * @return void No value is returned.
 */
function html_rows_filter($caption, $with_name = false) {
	global $item_rows;

	print "<td><label for='rows'>" . html_escape($caption) . '</label></td>';
	print "<td><select id='rows'" . ($with_name ? " name='rows'" : '') . '>';
	print "<option value='-1'" . (get_request_var('rows') == '-1' ? ' selected' : '') . '>' . __esc('Default') . '</option>';
	html_create_list($item_rows, '', '', get_request_var('rows'));
	print '</select></td>';
}

/**
 * Generates an HTML host filter dropdown or input field based on configuration. Used as part of
 * Cacti's lib functionality.
 *
 * @param mixed $host_id The ID of the host to be selected by default. Defaults to '-1'.
 * @param string $call_back The JavaScript function to call when the selection changes. Defaults
 *   to 'applyFilter'.
 * @param string $sql_where Additional SQL WHERE clause to filter the devices. Defaults to an
 *   empty string.
 * @param bool $noany Whether to exclude the 'Any' option from the dropdown. Defaults to false.
 * @param bool $nonone Whether to exclude the 'None' option from the dropdown. Defaults to false.
 * @param string $data_variables Comma separated list of filter element ids whose values are sent
 *   to the ajax_hosts callback (autocomplete theme only). Defaults to 'site_id'.
 *
 * @return void No value is returned.
 */
function html_host_filter($host_id = '-1', $call_back = 'applyFilter', $sql_where = '', $noany = false, $nonone = false, $data_variables = 'site_id') {
	$theme = get_selected_theme();

	if (strpos($call_back, '()') === false) {
		$call_back .= '()';
	}

	if ($host_id == '-1' && isset_request_var('host_id')) {
		$host_id = get_filter_request_var('host_id');
	}

	if ($theme == 'classic' || !read_config_option('autocomplete_enabled')) {
		?>
		<td>
			<label for='host_id'><?php print __('Device');?></label>
		</td>
		<td>
			<select id='host_id' name='host_id'>
				<?php if (!$noany) {?><option value='-1'<?php if ($host_id == '-1') {?> selected<?php }?>><?php print __('Any');?></option><?php }?>
				<?php if (!$nonone) {?><option value='0'<?php if ($host_id == '0') {?> selected<?php }?>><?php print __('None');?></option><?php }?>
				<?php

				$devices = get_allowed_devices($sql_where);

				if (cacti_sizeof($devices)) {
					foreach ($devices as $device) {
						print "<option value='" . $device['id'] . "'"; if ($host_id == $device['id']) { print ' selected'; } print '>' . html_escape(strip_domain($device['description'])) . '</option>';
					}
				}
				?>
			</select>
		</td>
		<?php
	} else {
		/* a device the user may not see is not named, the classic list does not offer it either */
		if ($host_id > 0 && !is_device_allowed($host_id)) {
			$host_id = '-1';
		}

		if ($host_id > 0) {
			$hostname = db_fetch_cell_prepared('SELECT description
				FROM host WHERE id = ?',
				array($host_id));
		} elseif ($host_id == 0) {
			$hostname = __('None');
		} else {
			$hostname = __('Any');
		}

		?>
		<td>
			<label for='host_id'><?php print __('Device');?></label>
		</td>
		<td>
			<select id='host_id' name='host_id' class='select2-callback' data-action='ajax_hosts' data-variables='<?php print html_escape($data_variables);?>' data-callback='<?php print html_escape($call_back);?>'>
				<option value='<?php print html_escape($host_id);?>' selected><?php print html_escape($hostname);?></option>
			</select>
		</td>
	<?php
	}
}

/**
 * Generates an HTML dropdown filter for selecting a site. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed $site_id The ID of the site to be selected by default. Defaults to '-1'.
 * @param string $call_back The JavaScript function to call when the selection changes. Defaults
 *   to 'applyFilter'.
 * @param string $sql_where Additional SQL WHERE clause to filter the sites. Defaults to an empty
 *   string.
 * @param bool $noany Whether to exclude the 'Any' option from the dropdown. Defaults to false.
 * @param bool $nonone Whether to exclude the 'None' option from the dropdown. Defaults to false.
 *
 * @return void No value is returned.
 */
function html_site_filter($site_id = '-1', $call_back = 'applyFilter', $sql_where = '', $noany = false, $nonone = false) {
	$theme = get_selected_theme();

	if (strpos($call_back, '()') === false) {
		$call_back .= '()';
	}

	if ($site_id == '-1' && isset_request_var('site_id')) {
		$site_id = get_filter_request_var('site_id');
	}

	?>
	<td>
		<?php print __('Site');?>
	</td>
	<td>
		<select id='site_id'>
			<?php if (!$noany) {?><option value='-1'<?php if ($site_id == '-1') {?> selected<?php }?>><?php print __('Any');?></option><?php }?>
			<?php if (!$nonone) {?><option value='0'<?php if ($site_id == '0') {?> selected<?php }?>><?php print __('None');?></option><?php }?>
			<?php

			$sites = get_allowed_sites($sql_where);

			if (cacti_sizeof($sites)) {
				foreach ($sites as $site) {
					print "<option value='" . $site['id'] . "'"; if ($site_id == $site['id']) { print ' selected'; } print '>' . html_escape($site['name']) . '</option>';
				}
			}
			?>
		</select>
	</td>
	<?php
}

/**
 * Generates an HTML dropdown filter for selecting a location. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $location The currently selected location value. Default is an empty string.
 * @param string $call_back The JavaScript function to call when the selection changes. Default is
 *   'applyFilter'.
 * @param string $sql_where Additional SQL WHERE clause to filter the locations. Default is an
 *   empty string.
 * @param bool $noany If true, the "Any" option will not be included in the dropdown. Default is
 *   false.
 * @param bool $nonone If true, the "None" option will not be included in the dropdown. Default is
 *   false.
 *
 * @return void No value is returned.
 */
function html_location_filter($location = '', $call_back = 'applyFilter', $sql_where = '', $noany = false, $nonone = false) {
	$theme = get_selected_theme();

	if (strpos($call_back, '()') === false) {
		$call_back .= '()';
	}

	?>
	<td>
		<?php print __('Location');?>
	</td>
	<td>
		<select id='location'>
			<?php if (!$noany) {?><option value='-1'<?php if ($location == '-1') {?> selected<?php }?>><?php print __('Any');?></option><?php }?>
			<?php if (!$nonone) {?><option value='0'<?php if ($location == '0') {?> selected<?php }?>><?php print __('None');?></option><?php }?>
			<?php

			$locations = array_rekey(
				db_fetch_assoc("SELECT DISTINCT location
					FROM host
					$sql_where
					ORDER BY location ASC"),
				'location', 'location'
			);

			if (cacti_sizeof($locations)) {
				foreach ($locations as $l) {
					if ($l == '') {
						continue;
					}

					print "<option value='" . html_escape($l) . "'"; if ($location == $l) { print ' selected'; } print '>' . html_escape($l) . '</option>';
				}
			}
			?>
		</select>
	</td>
	<?php
}

/**
 * Generates the HTML for spike kill actions. This function is responsible for creating the HTML
 * elements necessary for spike kill actions within the application. Used as part of Cacti's lib
 * functionality.
 *
 * @return void No value is returned.
 */
function html_spikekill_actions() {
	switch(get_nfilter_request_var('action')) {
		case 'spikemenu':
			html_spikekill_menu(get_filter_request_var('local_graph_id'));

			break;
		case 'spikesave':
			csrf_require_post();
			switch(get_nfilter_request_var('setting')) {
				case 'ravgnan':
					$id = get_nfilter_request_var('id');
					switch($id) {
						case 'avg':
						case 'last':
						case 'nan':
							set_user_setting('spikekill_avgnan', $id);
							break;
					}

					break;
				case 'rstddev':
					set_user_setting('spikekill_deviations', get_filter_request_var('id'));
					break;
				case 'rvarout':
					set_user_setting('spikekill_outliers', get_filter_request_var('id'));
					break;
				case 'rvarpct':
					set_user_setting('spikekill_percent', get_filter_request_var('id'));
					break;
				case 'rkills':
					set_user_setting('spikekill_number', get_filter_request_var('id'));
					break;
			}

			break;
	}
}

/**
 * Retrieves the spike kill setting for a given name. This function reads a user-specific setting
 * for the provided name. If the user-specific setting is not available, it falls back to the
 * default configuration option. Used as part of Cacti's lib functionality.
 *
 * @param string $name The name of the setting to retrieve.
 *
 * @return mixed The value of the spike kill setting.
 */
function html_spikekill_setting($name) {
	return read_user_setting($name, read_config_option($name), true);
}

/**
 * Generates an HTML list item for a spike kill menu. Used as part of Cacti's lib functionality.
 *
 * @param string $text The text content of the menu item.
 * @param string $icon The icon class for the menu item.
 * @param string $class Additional CSS classes for the menu item.
 * @param string $id The ID attribute for the menu item.
 * @param mixed $data_graph The data-graph attribute for the menu item.
 * @param string $subitem Submenu items in HTML format.
 *
 * @return string The generated HTML for the menu item.
 */
function html_spikekill_menu_item($text, $icon = '', $class = '', $id = '', $data_graph = '', $subitem = '') {
	$output = '<li ';

	if (!empty($id)) {
		$output .= "id='$id' ";
	}

	if (!empty($data_graph)) {
		$output .= "data-graph='$data_graph' ";
	}

	$output .= 'class=\'' . (empty($class)?'': " $class") . '\'>';
	$output .= '<span class=\'spikeKillMenuItem\'>';
	if (!empty($icon)) {
		$output .= "<i class='$icon'></i>";
	}

	$output .= "$text</span>";

	if (!empty($subitem)) {
		$output .= "<ul>$subitem</ul>";
	}

	$output .= '</li>';
	return $output;
}

/**
 * Generates the HTML for the SpikeKill menu. This function creates a menu for configuring the
 * SpikeKill settings in Cacti. It includes options for various replacement methods, standard
 * deviations, variance percentages, variance outliers, kills per RRA, and absolute maximum
 * values. Used as part of Cacti's lib functionality.
 *
 * @param int $local_graph_id The ID of the local graph.
 *
 * @return void No value is returned.
 */
function html_spikekill_menu($local_graph_id) {
	global $settings;
	$ravgnan1 = html_spikekill_menu_item(__('Average'), html_spikekill_setting('spikekill_avgnan') == 'avg' ? 'fa fa-check':'fa', 'skmethod', 'method_avg');
	$ravgnan2 = html_spikekill_menu_item(__('NaN\'s'), html_spikekill_setting('spikekill_avgnan') == 'nan' ? 'fa fa-check':'fa', 'skmethod', 'method_nan');
	$ravgnan3 = html_spikekill_menu_item(__('Last Known Good'), html_spikekill_setting('spikekill_avgnan') == 'last' ? 'fa fa-check':'fa', 'skmethod', 'method_last');

	$ravgnan = html_spikekill_menu_item(__('Replacement Method'), '', '', '', '', $ravgnan1 . $ravgnan2 . $ravgnan3);

	$rstddev = '';
	foreach ($settings['spikes']['spikekill_deviations']['array'] as $key => $value) {
		$rstddev .= html_spikekill_menu_item($value, html_spikekill_setting('spikekill_deviations') == $key ? 'fa fa-check':'fa', 'skstddev', 'stddev_' . $key);
	}
	$rstddev  = html_spikekill_menu_item(__('Standard Deviations'), '', '', '', '', $rstddev);

	$rkills  = '';
	foreach ($settings['spikes']['spikekill_number']['array'] as $key => $value) {
		$rkills .= html_spikekill_menu_item($value,html_spikekill_setting('spikekill_number') == $key ? 'fa fa-check':'fa', 'skills', 'kills_' . $key);
	}
	$rkills  = html_spikekill_menu_item(__('Kills Per RRA'), '', '', '', '', $rkills);

	?>
	<div class='spikekillParent' style='display:none;z-index:20;position:absolute;text-align:left;white-space:nowrap;padding-right:2px;'>
	<ul class='spikekillMenu' style='font-size:1em;'>
	<?php
	print html_spikekill_menu_item(__('Remove StdDev'), 'deviceUp fa fa-life-ring', 'rstddev', '',  $local_graph_id);
	print html_spikekill_menu_item(__('Gap Fill Range'), 'deviceUnknown fa fa-life-ring', 'rfill', '',  $local_graph_id);
	print html_spikekill_menu_item(__('Float Range'), 'deviceDown fa fa-life-ring', 'rfloat', '',  $local_graph_id);

	print html_spikekill_menu_item(__('Dry Run StdDev'), 'deviceUp fa fa-check', 'dstddev', '',  $local_graph_id);
	print html_spikekill_menu_item(__('Dry Run Gap Fill Range'), 'deviceUnknown fa fa-check', 'dfill', '',  $local_graph_id);
	print html_spikekill_menu_item(__('Dry Run Float Range'), 'deviceDown fa fa-check', 'dfloat', '',  $local_graph_id);

	print html_spikekill_menu_item(__('Settings'), 'fa fa-cog', '', '', '', $ravgnan . $rstddev . $rkills);
}

/**
 * Handles the HTML spikekill js. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function html_spikekill_js() {
	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	var spikeKillOpen = false;
	var spikeKillRequest = null;
	var spikeKillAnchor = null;

	$(function() {
		$(document).off('click.spikekill').on('click.spikekill', function(event) {
			if ($(event.target).closest('.spikekillParent, .iconLink.spikekill').length == 0) {
				spikeKillClose();
			}
		});

		$('.iconLink.spikekill').off('.spikekill').on('keydown.spikekill', function(event) {
			if (event.keyCode == 32) {
				event.preventDefault();
				$(this).trigger('click');
			}
		}).on('click.spikekill', function(event) {
			event.preventDefault();
			event.stopPropagation();

			if (spikeKillAnchor === this) {
				spikeKillClose();
				return;
			}

			spikeKillClose();
			var anchor = $(this);
			var local_graph_id = anchor.attr('data-graph');
			spikeKillAnchor = this;
			var request = $.get('?action=spikemenu&local_graph_id=' + local_graph_id);
			spikeKillRequest = request;

			request.done(function(data) {
				if (spikeKillRequest !== request) {
					return;
				}

				spikeKillRequest = null;
				if (!$.contains(document, anchor[0]) || !anchor.closest('.graphDrillDownAlways, .graphDrillDownToggle.open').length) {
					spikeKillAnchor = null;
					return;
				}
				anchor.after(data);
				var parent = anchor.next('.spikekillParent');
				if ($(document).width() - anchor.offset().left < 180) {
					parent.find('.spikekillMenu').css({ position: 'absolute', top: 0, left: -180 });
				}
				parent.find('.spikekillMenu').menu({
					select: function(event, ui) {
						$(this).menu('focus', event, ui.item);
					},
					delay: 1000
				});
				parent.show();
				spikeKillActions();
				spikeKillOpen = true;
			}).fail(function(data, status) {
				if (status !== 'abort' && spikeKillRequest === request) {
					spikeKillRequest = null;
					spikeKillAnchor = null;
					getPresentHTTPError(data);
				}
			});
		});
	});

	function spikeKillClose() {
		var request = spikeKillRequest;
		spikeKillRequest = null;
		spikeKillAnchor = null;
		if (request) {
			request.abort();
		}
		$('.spikekillMenu.ui-menu').menu('destroy');
		$('.spikekillParent').remove();
		spikeKillOpen = false;
	}

	function spikeKillActions() {
		$('.rstddev').off('click.spikekill').on('click.spikekill', function() {
			removeSpikes('stddev', false, $(this).attr('data-graph'));
			spikeKillClose();
		});

		$('.dstddev').off('click.spikekill').on('click.spikekill', function() {
			removeSpikes('stddev', true, $(this).attr('data-graph'));
			spikeKillClose();
		});

		$('.rfill').off('click.spikekill').on('click.spikekill', function() {
			removeSpikes('fill', false, $(this).attr('data-graph'));
			spikeKillClose();
		});

		$('.dfill').off('click.spikekill').on('click.spikekill', function() {
			removeSpikes('fill', true, $(this).attr('data-graph'));
			spikeKillClose();
		});

		$('.rfloat').off('click.spikekill').on('click.spikekill', function() {
			removeSpikes('float', false, $(this).attr('data-graph'));
			spikeKillClose();
		});

		$('.dfloat').off('click.spikekill').on('click.spikekill', function() {
			removeSpikes('float', true, $(this).attr('data-graph'));
			spikeKillClose();
		});

		$('.skmethod').off('click.spikekill').on('click.spikekill', function() {
			$('.skmethod').find('i').removeClass('fa fa-check');
			$(this).find('i:first').addClass('fa fa-check');
			spikeKillClose();

			$.post('?action=spikesave', {setting: 'ravgnan', id: $(this).attr('id').replace('method_', ''), __csrf_magic: csrfMagicToken})
				.fail(function(data) {
					getPresentHTTPError(data);
				});
		});

		$('.skills').off('click.spikekill').on('click.spikekill', function() {
			$('.skills').find('i').removeClass('fa fa-check');
			$(this).find('i:first').addClass('fa fa-check');
			spikeKillClose();

			$.post('?action=spikesave', {setting: 'rkills', id: $(this).attr('id').replace('kills_', ''), __csrf_magic: csrfMagicToken})
				.fail(function(data) {
					getPresentHTTPError(data);
				});
		});

		$('.skstddev').off('click.spikekill').on('click.spikekill', function() {
			$('.skstddev').find('i').removeClass('fa fa-check');
			$(this).find('i:first').addClass('fa fa-check');
			spikeKillClose();

			$.post('?action=spikesave', {setting: 'rstddev', id: $(this).attr('id').replace('stddev_', ''), __csrf_magic: csrfMagicToken})
				.fail(function(data) {
					getPresentHTTPError(data);
				});
		});
	}
	</script>
	<?php
}

/**
 * Prints a common set of header, css and javascript links. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $title Title - the title of the page to place in the browser.
 * @param string $selectedTheme selectedTheme - optionally sets a specific theme over the current
 *   one.
 *
 * @return void No value is returned.
 */
function html_common_header($title, $selectedTheme = '') {
	global $config, $path2calendar, $path2timepicker, $path2colorpicker, $path2ms, $path2msfilter;

	if ($selectedTheme == '') {
		$selectedTheme = get_selected_theme();
	}

	if ($selectedTheme == 'classic') {
		print "<meta content='width=device-width, initial-scale=0.5, minimum-scale=0.2, maximum-scale=5' name='viewport'>" . PHP_EOL;
	} else {
		print "<meta content='width=device-width, initial-scale=1.0, minimum-scale=1.0, maximum-scale=5' name='viewport'>" . PHP_EOL;
	}

	?>
	<meta http-equiv='X-UA-Compatible' content='IE=Edge,chrome=1'>
	<meta name='apple-mobile-web-app-capable' content='yes'>
	<meta name='description' content='Monitoring tool of the Internet'>
	<meta name='mobile-web-app-capable' content='yes'>
	<meta name="theme-color" content="#161616"/>
	<meta name='robots' content='noindex,nofollow'>
	<title><?php print html_escape($title); ?></title>
	<meta http-equiv='Content-Type' content='text/html;charset=utf-8'>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
		var theme='<?php print $selectedTheme;?>';
		var hScroll=<?php print read_user_setting('enable_hscroll', '') == 'on' ? 'true':'false';?>;
		var userSettings=<?php print is_view_allowed('graph_settings') ? 'true':'false';?>;
		var tableConstraints='<?php print __esc('Allow or limit the table columns to extend beyond the current windows limits.');?>';
		var searchFilter='<?php print __esc('Enter a search term');?>';
		var searchRFilter='<?php print __esc('Enter a regular expression');?>';
		var noFileSelected='<?php print __esc('No file selected');?>';
		var timeGraphView='<?php print __esc('Time Graph View');?>';
		var filterSettingsSaved='<?php print __esc('Filter Settings Saved');?>';
		var spikeKillResults='<?php print __esc('SpikeKill Results');?>';
		var utilityView='<?php print __esc('Utility View');?>';
		var realtimeLabel = <?php print cacti_js_encode(__('Realtime')); ?>;
		var realtimeStopLabel = <?php print cacti_js_encode(__('Stop Realtime')); ?>;
		var treeView='<?php print __esc('Tree View');?>';
		var listView='<?php print __esc('List View');?>';
		var previewView='<?php print __esc('Preview View');?>';
		var editProfile='<?php print __esc('Edit Profile');?>';
		var cactiConsoleAllowed=<?php print (is_realm_allowed(8) ? 'true':'false');?>;
		var cactiGraphsAllowed=<?php print (is_realm_allowed(7) ? 'true':'false');?>;
		var changePassword='<?php print __esc('Change Password');?>';
		var logout='<?php print __esc('Logout');?>';
		var standardGraphicalUserInterface='<?php print __esc('Standard Mode');?>';
		var compactGraphicalUserInterface='<?php print __esc('Compact Mode');?>';
		var darkColorMode='<?php print __esc('Dark Color Mode');?>';
		var lightColorMode='<?php print __esc('Light Color Mode');?>';
		var usePreferredColorTheme='<?php print __esc('Use System Color');?>';
		var ignorePreferredColorTheme='<?php print __esc('Ignore System Color');?>';
		var help='<?php print __esc('Help');?>';
		var cactiHome='<?php print __esc('Cacti Home');?>';
		var cactiConsole='<?php print __esc('Console');?>';
		var cactiMisc='<?php print __esc('Miscellaneous');?>';
		var cactiDashboards='<?php print __esc('Dashboards');?>';
		var cactiGeneral='<?php print __esc('General');?>';
		var cactiCharts='<?php print __esc('Charts');?>';
		var cactiProjectPage='<?php print __esc('Cacti Project Page');?>';
		var cactiCommunityForum='<?php print __esc('User Community');?>';
		var cactiUser='<?php print __esc('User');?>';
		var cactiDocumentation='<?php print __esc('Documentation');?>';
		var cactiSpine='<?php print __esc('Spine');?>';
		var cactiRRDProxy='<?php print __esc('RRDProxy');?>';
		var cactiKeyboard='<?php print __esc('Keyboard');?>';
		var cactiShortcuts='<?php print __esc('Shortcuts');?>';
		var cactiContributeTo='<?php print __esc('Contribute to the Cacti Project');?>';
		var cactiDevHelp='<?php print __esc('Help in Developing');?>';
		var cactiDonate='<?php print __esc('Donation & Sponsoring');?>';
		var cactiProfile='<?php print __esc('Profile');?>';
		var cactiTheme='<?php print __esc('Theme');?>';
		var cactiClient='<?php print __esc('Client');?>';
		var cactiTranslate='<?php print __esc('Help in Translating');?>';
		var reportABug='<?php print __esc('Report a bug');?>';
		var aboutCacti='<?php print __esc('About Cacti');?>';
		var justCacti='<?php print __esc('Cacti');?>';
		var spikeKillResults='<?php print __esc('SpikeKill Results');?>';
		var showHideFilter='<?php print __esc('Click to Show/Hide Filter');?>';
		var clearFilterTitle='<?php print __esc('Clear Current Filter');?>';
		var clipboard='<?php print __esc('Clipboard');?>';
		var clipboardID='<?php print __esc('Clipboard ID');?>';
		var clipboardNotAvailable='<?php print __esc('Copy operation is unavailable at this time');?>';
		var clipboardCopyFailed='<?php print __esc('Failed to find data to copy!');?>';
		var clipboardUpdated='<?php print __esc('Clipboard has been updated');?>';
		var clipboardNotUpdated='<?php print __esc('Sorry, your clipboard could not be updated at this time');?>';
		var defaultSNMPSecurityLevel='<?php print read_config_option('snmp_security_level');?>';
		var defaultSNMPAuthProtocol='<?php print read_config_option('snmp_auth_protocol');?>';
		var defaultSNMPPrivProtocol='<?php print read_config_option('snmp_priv_protocol');?>';
		var passwordPass='<?php print __esc('Passphrase length meets 8 character minimum');?>';
		var passwordTooShort='<?php print __esc('Passphrase too short');?>';
		var passwordMatchTooShort='<?php print __esc('Passphrase matches but too short');?>';
		var passwordNotMatchTooShort='<?php print __esc('Passphrase too short and not matching');?>';
		var passwordMatch='<?php print __esc('Passphrases match');?>';
		var passwordNotMatch='<?php print __esc('Passphrases do not match');?>';
		var errorOnPage='<?php print __esc('Sorry, we could not process your last action.');?>';
		var errorNumberPrefix='<?php print __esc('Error:');?>';
		var errorReasonPrefix='<?php print __esc('Reason:');?>';
		var errorReasonTitle='<?php print __esc('Action failed');?>';
		var testSuccessful='<?php print __esc('Connection Successful');?>';
		var testFailed='<?php print __esc('Connection Failed');?>';
		var errorReasonUnexpected='<?php print __esc('The response to the last action was unexpected.');?>';
		var mixedReasonTitle='<?php print __esc('Some Actions failed');?>';
		var mixedOnPage='<?php print __esc('Note, we could not process all your actions.  Details are below.');?>';
		var sessionMessageTitle='<?php print __esc('Operation successful');?>';
		var sessionMessageSave='<?php print __esc('The Operation was successful.  Details are below.');?>';
		var sessionMessageOk='<?php print __esc('Ok');?>';
		var sessionMessagePause='<?php print __esc('Pause');?>';
		var sessionMessageContinue='<?php print __esc('Continue');?>';
		var sessionMessageCancel='<?php print __esc('Cancel');?>';
		var zoom_i18n_zoom_in='<?php print __esc('Zoom In');?>';
		var zoom_i18n_zoom_out='<?php print __esc('Zoom Out');?>';
		var zoom_i18n_zoom_out_factor='<?php print __esc('Zoom Out Factor');?>';
		var zoom_i18n_timestamps='<?php print __esc('Timestamps');?>';
		var zoom_i18n_zoom_2='<?php print __esc('2x');?>';
		var zoom_i18n_zoom_4='<?php print __esc('4x');?>';
		var zoom_i18n_zoom_8='<?php print __esc('8x');?>';
		var zoom_i18n_zoom_16='<?php print __esc('16x');?>';
		var zoom_i18n_zoom_32='<?php print __esc('32x');?>';
		var zoom_i18n_zoom_out_positioning='<?php print __esc('Zoom Out Positioning');?>';
		var zoom_i18n_mode='<?php print __esc('Zoom Mode');?>';
		var zoom_i18n_graph='<?php print __esc('Graph');?>';
		var zoom_i18n_quick='<?php print __esc('Quick');?>';
		var zoom_i18n_advanced='<?php print __esc('Advanced');?>';
		var zoom_i18n_newTab='<?php print __esc('Open in new tab');?>';
		var zoom_i18n_save_graph='<?php print __esc('Save graph');?>';
		var zoom_i18n_copy_graph='<?php print __esc('Copy graph');?>';
		var zoom_i18n_copy_graph_link='<?php print __esc('Copy graph link');?>';
		var zoom_i18n_on='<?php print __esc('Always On');?>';
		var zoom_i18n_auto='<?php print __esc('Auto');?>';
		var zoom_i18n_off='<?php print __esc('Always Off');?>';
		var zoom_i18n_begin='<?php print __esc('Begin with');?>';
		var zoom_i18n_center='<?php print __esc('Center');?>';
		var zoom_i18n_end='<?php print __esc('End with');?>';
		var zoom_i18n_disabled='<?php print __esc('Disabled');?>';
		var zoom_i18n_close='<?php print __esc('Close');?>';
		var zoom_i18n_settings='<?php print __esc('Settings');?>';
		var zoom_i18n_3rd_button='<?php print __esc('3rd Mouse Button');?>';
	</script>
<?php if (file_exists($config['base_path'] . '/include/themes/' . $selectedTheme . '/images/favicon.svg')) { ?>
	<link href='<?php print $config['url_path']; ?>include/themes/<?php print $selectedTheme;?>/images/favicon.svg' rel='icon' type='image/svg+xml'>
<?php } else { ?>
	<link href='<?php print $config['url_path']; ?>include/themes/<?php print $selectedTheme;?>/images/favicon.ico' rel='shortcut icon'>
	<link href='<?php print $config['url_path']; ?>include/themes/<?php print $selectedTheme;?>/images/cacti_logo.gif' rel='icon' sizes='96x96'>
	<?php }
	print get_md5_include_css('include/themes/' . $selectedTheme .'/jquery.zoom.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/jquery-ui.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/default/style.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/jquery.multiselect.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/jquery.multiselect.filter.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/jquery.timepicker.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/jquery.colorpicker.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/select2.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/billboard.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/pace.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/Diff.css');
	print get_md5_include_css('include/fa/css/all.css');
	print get_md5_include_css('include/vendor/flag-icons/css/flag-icons.css');
	print get_md5_include_css('include/themes/' . $selectedTheme .'/main.css');
	print get_md5_include_css('include/themes/print.css');
	print get_md5_include_css('include/css/graph_drilldown.css');
	print get_md5_include_css('include/css/cards.css');
	print get_md5_include_css('include/css/card-widgets.css');
	print get_md5_include_js('include/js/screenfull.js', true);
	print get_md5_include_js('include/js/jquery.js');
	print get_md5_include_js('include/js/jquery-ui.js');
	print get_md5_include_js('include/js/jquery.ui.touch.punch.js', true);
	print get_md5_include_js('include/js/jquery.cookie.js');
	print get_md5_include_js('include/js/js.storage.js');
	print get_md5_include_js('include/js/jstree.js');
	print get_md5_include_js('include/js/jquery.hotkeys.js', true);
	print get_md5_include_js('include/js/jquery.tablednd.js');
	print get_md5_include_js('include/js/jquery.zoom.js');
	print get_md5_include_js('include/js/jquery.multiselect.js');
	print get_md5_include_js('include/js/jquery.multiselect.filter.js');
	print get_md5_include_js('include/js/jquery.timepicker.js');
	print get_md5_include_js('include/js/jquery.colorpicker.js');
	print get_md5_include_js('include/js/select2.js');
	print get_md5_include_js('include/js/jquery.tablesorter.js');
	print get_md5_include_js('include/js/jquery.tablesorter.widgets.js', true);
	print get_md5_include_js('include/js/jquery.tablesorter.pager.js', true);
	print get_md5_include_js('include/js/jquery.sparkline.js', true);
	print get_md5_include_js('include/js/Chart.js', true);
	print get_md5_include_js('include/js/dygraph-combined.js', true);
	print get_md5_include_js('include/js/d3.js');
	print get_md5_include_js('include/js/billboard.js');
	print get_md5_include_js('include/js/cards.js');
	print get_md5_include_js('include/layout.js');
	print get_md5_include_js('include/js/pace.js');
	print get_md5_include_js('include/js/purify.js');
	print get_md5_include_js('include/realtime.js');
	print get_md5_include_js('include/themes/' . $selectedTheme .'/main.js');

	if (isset($path2calendar) && file_exists($path2calendar)) {
		print get_md5_include_js($path2calendar);
	}

	if (isset($path2timepicker) && file_exists($path2timepicker)) {
		print get_md5_include_js($path2timepicker);
	}

	if (isset($path2colorpicker) && file_exists($path2colorpicker)) {
		print get_md5_include_js($path2colorpicker);
	}

	if (isset($path2ms) && file_exists($path2ms)) {
		print get_md5_include_js($path2ms);
	}

	if (isset($path2msfilter) && file_exists($path2msfilter)) {
		print get_md5_include_js($path2msfilter);
	}

	// look in the installation, not in whatever directory the request started from
	if (file_exists($config['base_path'] . '/include/themes/custom.css')) {
		print get_md5_include_css('include/themes/custom.css');
	}

	api_plugin_hook('page_head');
}

/**
 * Normalise a card severity token to a shared .cc* modifier suffix. Accepts
 * up|good, warn|warning|recovering, down|bad|error and none|disabled.
 *
 * @param string $severity The severity token.
 *
 * @return string One of 'up', 'warn', 'down' or 'none'.
 */
function card_severity($severity) {
	switch (strtolower(trim((string) $severity))) {
		case 'up':
		case 'good':
			return 'up';
		case 'warn':
		case 'warning':
		case 'recovering':
			return 'warn';
		case 'down':
		case 'bad':
		case 'error':
			return 'down';
		default:
			return 'none';
	}
}

/**
 * Cast a card widget value to a finite float. RRD fetches and database columns
 * hand plugins 'U', '' or NULL for unknown samples, and arithmetic can produce
 * NAN or INF; none of them may reach the emitted CSS or SVG as 'nan' or 'inf'.
 *
 * @param mixed $value The raw value.
 *
 * @return float|null The value as a float, or null when it is not finite.
 */
function card_finite(mixed $value) : ?float {
	$value = is_numeric($value) ? (float) $value : 0.0;

	return is_finite($value) ? $value : null;
}

/**
 * Place a card widget value on the [$scale_min, $scale_max] scale, as a
 * percentage of the scale clamped to 0-100. Every term is halved before it is
 * subtracted, so finite values and scales never overflow to INF however far
 * apart they are. A zero-width scale is treated as one unit wide.
 *
 * @param mixed $value     The value in data units.
 * @param float $scale_min The scale start.
 * @param float $scale_max The scale end.
 *
 * @return float|null The position, or null when the value is not finite.
 */
function card_position(mixed $value, float $scale_min, float $scale_max) : ?float {
	$value = card_finite($value);

	if ($value === null) {
		return null;
	}

	$half = $scale_max / 2 - $scale_min / 2;

	if ($half == 0) {
		$half = 0.5;
	}

	// only a value past the scale ends can grow out of range here, and that
	// clamps to the end it passed
	return max(0.0, min(100.0, (($value / 2 - $scale_min / 2) / $half) * 100));
}

/**
 * Keep the usable samples of a series, in order. Unknown ('U'), empty, NULL,
 * non-numeric and non-finite samples are dropped rather than drawn as zero.
 *
 * @param mixed $values     The samples.
 * @param bool  $keep_index Whether each sample keeps its position in the series
 *                          as its key, so series sharing a time axis stay aligned
 *                          across unknown samples.
 *
 * @return array The samples as floats.
 */
function card_samples(mixed $values, bool $keep_index = false) : array {
	$samples = [];

	foreach (array_values((array) $values) as $index => $value) {
		if (is_numeric($value) && is_finite((float) $value)) {
			if ($keep_index) {
				$samples[$index] = (float) $value;
			} else {
				$samples[] = (float) $value;
			}
		}
	}

	return $samples;
}

/**
 * Build the SVG points of a trend line across a 100x28 viewBox, oldest sample
 * on the left, scaled to the [$min, $min + $span] range. Each sample is placed
 * by its key, its position in the series, so a gap left by an unknown sample
 * keeps its width.
 *
 * @param array $points The samples as floats keyed by position, in order; at
 *                      least two.
 * @param float $min    The scale start.
 * @param float $span   The scale width; zero draws a flat line.
 * @param int   $slots  The number of positions across the plot, when series
 *                      of different lengths share it; at least the last key + 1.
 *
 * @return string The points attribute value.
 */
function card_polyline(array $points, float $min, float $span, int $slots = 0) : string {
	$last = max((int) array_key_last($points), $slots - 1);
	$line = [];

	foreach ($points as $index => $value) {
		$x = ($index / $last) * 100;
		// a flat series draws through the middle instead of along an edge
		$y = ($span == 0) ? 14 : 26 - (($value - $min) / $span) * 24;

		$line[] = number_format($x, 2, '.', '') . ',' . number_format($y, 2, '.', '');
	}

	return implode(' ', $line);
}

/**
 * Keep the range of a plot within a float. Finite samples can still be so far
 * apart that the distance between them overflows to INF, which would turn
 * every coordinate into NAN. Halving every sample of every series alike keeps
 * the shape of the plot and their shared scale, and brings any finite range
 * back within a float.
 *
 * @param array $sets      The series, each an array of finite floats.
 * @param bool  $with_zero Whether the range runs to zero, as for bars.
 *
 * @return array The series, halved when their range overflows.
 */
function card_fit(array $sets, bool $with_zero = false) : array {
	[$low, $high] = card_bounds($sets, $with_zero);

	if (is_finite($high - $low)) {
		return $sets;
	}

	return array_map(fn (array $set) : array => array_map(fn (float $value) : float => $value / 2, $set), $sets);
}

/**
 * Find the lowest and highest sample across several series.
 *
 * @param array $sets      The series, each an array of finite floats.
 * @param bool  $with_zero Whether zero always lies within the bounds.
 *
 * @return array The lowest and highest sample; INF and -INF when there is none.
 */
function card_bounds(array $sets, bool $with_zero = false) : array {
	$low  = $with_zero ? 0.0 : INF;
	$high = $with_zero ? 0.0 : -INF;

	foreach ($sets as $set) {
		foreach ($set as $value) {
			$low  = min($low, $value);
			$high = max($high, $value);
		}
	}

	return [$low, $high];
}

/**
 * Render a semicircular SVG gauge (0-100%) for a card body. JS-free; styled by
 * the shared include/css/card-widgets.css so it renders in any card host
 * (including third-party panels surfaced inside Intropage).
 *
 * @param float  $percent      The value, 0-100.
 * @param string $center_label The large label drawn inside the arc.
 * @param string $sub_label    Optional smaller label beneath it.
 * @param string $severity     Severity token colouring the value arc.
 * @param array  $ticks        Optional percentages (0-100) to mark across the
 *                             arc, such as the window min and max or the warning
 *                             and alert thresholds.
 *
 * @return string The gauge HTML.
 */
function card_gauge($percent, $center_label, $sub_label = '', $severity = 'none', $ticks = []) {
	$percent = max(0.0, min(100.0, card_finite($percent) ?? 0.0));
	$sev     = card_severity($severity);
	$dash    = number_format($percent, 2, '.', '');

	$html = '<div class="ccGauge">'
		. '<svg class="ccGaugeSvg" viewBox="0 0 120 68" role="img" aria-label="' . html_escape_attr($center_label) . '">'
		. '<path class="ccGaugeTrack" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" />';

	// a zero-length dash still paints the round line cap as a dot, so draw no
	// value arc at all when nothing is filled
	if ($dash !== '0.00') {
		$html .= '<path class="ccGaugeValue ccGaugeValue--' . $sev . '" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" stroke-dasharray="' . $dash . ' 100" />';
	}

	// each tick crosses the arc radially, just past both edges of the track
	foreach (card_samples($ticks) as $tick) {
		$angle = M_PI * (1 - max(0.0, min(100.0, $tick)) / 100);

		$html .= sprintf('<line class="ccGaugeTick" x1="%.2F" y1="%.2F" x2="%.2F" y2="%.2F" />',
			60 + 43 * cos($angle), 60 - 43 * sin($angle), 60 + 57 * cos($angle), 60 - 57 * sin($angle));
	}

	$html = $html . '</svg>'
		. '<div class="ccGaugeText">'
		. '<span class="ccGaugeValueText">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccGaugeSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div></div>';

	return $html;
}

/**
 * Render a horizontal usage bar (0-100%), optionally with a caption below.
 *
 * @param float  $percent  The fill percentage, 0-100.
 * @param string $label    Optional caption rendered beneath the bar.
 * @param string $severity Severity token colouring the fill.
 *
 * @return string The bar HTML.
 */
function card_bar($percent, $label = '', $severity = 'none') {
	$percent = max(0.0, min(100.0, card_finite($percent) ?? 0.0));
	$sev     = card_severity($severity);
	$width   = number_format($percent, 2, '.', '');

	$html = '<div class="ccBar"><span class="ccBarFill ccBarFill--' . $sev . '" style="width:' . $width . '%"></span></div>';

	if ($label !== '') {
		$html .= '<span class="ccBarLabel">' . html_escape($label) . '</span>';
	}

	return $html;
}

/**
 * Render a single large statistic with a caption and, optionally, its change
 * since an earlier period. The arrow follows the direction of the change and
 * the colour whether that direction is good; the verdict is also given as a
 * translated "Better" or "Worse" tooltip and as text for screen readers, so it
 * does not rest on colour alone.
 *
 * @param string     $value            The statistic value.
 * @param string     $label            The caption.
 * @param float|null $delta            Optional change in percent; null or a
 *                                     non-numeric value shows no change.
 * @param bool       $higher_is_better Whether a rise is good (green) or bad (red),
 *                                     e.g. false for latency or error counts.
 *
 * @return string The stat HTML.
 */
function card_stat($value, $label, $delta = null, $higher_is_better = true) {
	$html = '<div class="ccStat">'
		. '<span class="ccStatValue">' . html_escape((string) $value) . '</span>'
		. '<span class="ccStatLabel">' . html_escape((string) $label) . '</span>';

	$delta = is_numeric($delta) ? card_finite($delta) : null;

	if ($delta !== null) {
		$change = number_format(abs($delta), 1, '.', '');

		if ($change === '0.0') {
			$html .= '<span class="ccStatDelta ccStatDelta--none">0.0%</span>';
		} else {
			$sev     = (($delta > 0) === (bool) $higher_is_better) ? 'up' : 'down';
			$verdict = ($sev === 'up') ? __('Better') : __('Worse');

			// colour alone must not tell whether the change is good, so the verdict
			// is also a tooltip and visually hidden text read out by screen readers
			$html .= '<span class="ccStatDelta ccStatDelta--' . $sev . '" title="' . html_escape_attr($verdict) . '">'
				. '<span aria-hidden="true">' . ($delta > 0 ? '&#9650;' : '&#9660;') . '</span> '
				. ($delta > 0 ? '+' : '-') . $change . '%'
				. '<span style="position:absolute;width:1px;height:1px;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap"> ' . html_escape($verdict) . '</span></span>';
		}
	}

	$html .= '</div>';

	return $html;
}

/**
 * Render a stacked proportion bar. Each segment is an array of 'percent'
 * (0-100), 'severity' and optional 'label'. With $legend true a chip legend is
 * rendered beneath the bar for labelled segments.
 *
 * @param array $segments The list of segment arrays.
 * @param bool  $legend   Whether to render a chip legend.
 *
 * @return string The stacked-bar HTML.
 */
function card_stackbar($segments, $legend = false) {
	$bar   = '<div class="ccStack">';
	$chips = '';

	foreach ($segments as $seg) {
		$pct = max(0.0, min(100.0, card_finite(isset($seg['percent']) ? $seg['percent'] : 0) ?? 0.0));
		$sev = card_severity(isset($seg['severity']) ? $seg['severity'] : 'none');
		$lbl = isset($seg['label']) ? (string) $seg['label'] : '';

		$bar .= '<span class="ccStackSeg ccStackSeg--' . $sev . '" style="width:' . number_format($pct, 2, '.', '') . '%"'
			. ($lbl !== '' ? ' title="' . html_escape_attr($lbl) . '"' : '') . '></span>';

		if ($legend && $lbl !== '') {
			$chips .= '<span><span class="ccStackChip ccStackChip--' . $sev . '"></span>' . html_escape($lbl) . '</span>';
		}
	}

	$bar .= '</div>';

	if ($chips !== '') {
		$bar .= '<div class="ccStackLegend">' . $chips . '</div>';
	}

	return $bar;
}

/**
 * Render a min/avg/max bullet across a [$scale_min, $scale_max] range: the
 * coloured range spans min..max and the marker sits at avg.
 *
 * @param float  $min       The range minimum (data units).
 * @param float  $avg       The marker position (data units).
 * @param float  $max       The range maximum (data units).
 * @param string $label     The bullet label.
 * @param string $summary   Optional right-aligned summary text (e.g. min/avg/max).
 * @param string $severity  Severity token colouring the range.
 * @param float  $scale_min The scale start.
 * @param float  $scale_max The scale end.
 *
 * @return string The bullet HTML.
 */
function card_bullet($min, $avg, $max, $label, $summary = '', $severity = 'none', $scale_min = 0.0, $scale_max = 100.0) {
	$sev       = card_severity($severity);
	$scale_min = card_finite($scale_min) ?? 0.0;
	$scale_max = card_finite($scale_max) ?? 0.0;

	// positions are null when the input is not finite (NAN/INF), so the range
	// or marker it would place is omitted instead of emitting 'nan%'
	$left  = card_position($min, $scale_min, $scale_max);
	$right = card_position($max, $scale_min, $scale_max);
	$mark  = card_position($avg, $scale_min, $scale_max);

	$html = '<div class="ccBullet">'
		. '<div class="ccBulletHead">'
		. '<span class="ccBulletLabel">' . html_escape($label) . '</span>'
		. ($summary !== '' ? '<span class="ccBulletAvg">' . html_escape($summary) . '</span>' : '')
		. '</div>'
		. '<div class="ccBulletTrack">';

	if ($left !== null && $right !== null) {
		$width = max(0.0, $right - $left);
		$html .= '<div class="ccBulletRange ccBulletRange--' . $sev . '" style="left:' . number_format($left, 2, '.', '') . '%;width:' . number_format($width, 2, '.', '') . '%"></div>';
	}

	if ($mark !== null) {
		$html .= '<div class="ccBulletMarker" style="left:' . number_format($mark, 2, '.', '') . '%"></div>';
	}

	$html = $html . '</div>'
		. '<div class="ccBulletScale"><span>' . html_escape((string) $scale_min) . '</span><span>' . html_escape((string) $scale_max) . '</span></div>'
		. '</div>';

	return $html;
}

/**
 * Render a small trend line (sparkline) for a card body. The series is scaled
 * to its own min..max, so it shows shape rather than absolute values; pair it
 * with card_stat() or text that carries the number. Non-numeric samples are
 * skipped, and fewer than two usable samples render an empty placeholder of
 * the same size so card layouts do not jump.
 *
 * @param array  $values   The samples, oldest first.
 * @param string $label    Accessible name of the trend (e.g. 'Latency, 24 hours').
 * @param string $severity Severity token colouring the line and its fill.
 *
 * @return string The sparkline HTML.
 */
function card_sparkline($values, $label, $severity = 'none') {
	$sev    = card_severity($severity);
	$points = card_samples($values);

	if (count($points) < 2) {
		return '<div class="ccSpark ccSpark--empty" role="img" aria-label="' . html_escape_attr($label) . '"></div>';
	}

	$points   = card_fit([$points])[0];
	$min      = min($points);
	$polyline = card_polyline($points, $min, max($points) - $min);

	$svg = '<svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape_attr($label) . '">'
		. '<polygon class="ccSparkArea ccSparkArea--' . $sev . '" points="0,28 ' . $polyline . ' 100,28" />'
		. '<polyline class="ccSparkLine ccSparkLine--' . $sev . '" points="' . $polyline . '" fill="none" vector-effect="non-scaling-stroke" />'
		. '</svg>';

	return '<div class="ccSpark">' . $svg . '</div>';
}

/**
 * Render ranked distribution rows, such as a "top N" list: each row is a label,
 * a bar scaled against $scale_max (or the largest value when omitted) and the
 * value text. Each row is an array of 'label', 'value' and optional 'display'
 * (text shown in place of the raw value) and 'severity'.
 *
 * @param array      $rows      The list of row arrays, in display order.
 * @param float|null $scale_max The value of a full bar; null uses the largest value.
 *
 * @return string The distribution HTML, empty when there are no rows.
 */
function card_distribution($rows, $scale_max = null) {
	$max = ($scale_max === null) ? 0.0 : (card_finite($scale_max) ?? 0.0);

	if ($max <= 0) {
		foreach ((array) $rows as $row) {
			$max = max($max, card_finite($row['value'] ?? 0) ?? 0.0);
		}
	}

	if ($max <= 0) {
		$max = 1.0;
	}

	$html = '';

	foreach ((array) $rows as $row) {
		$raw   = $row['value'] ?? '';
		$pct   = max(0.0, min(100.0, ((card_finite($raw) ?? 0.0) / $max) * 100));
		$sev   = card_severity($row['severity'] ?? 'none');
		$label = (string) ($row['label'] ?? '');
		$text  = (string) ($row['display'] ?? $raw);

		$html .= '<div class="ccDistRow"><span class="ccDistLabel" title="' . html_escape_attr($label) . '">' . html_escape($label) . '</span>'
			. '<span class="ccDistTrack"><span class="ccDistFill ccDistFill--' . $sev . '" style="width:' . number_format($pct, 2, '.', '') . '%"></span></span>'
			. '<span class="ccDistValue">' . html_escape($text) . '</span>'
			. '</div>';
	}

	return $html;
}

/**
 * Render a grid of status tiles, such as device or data collector states. Each
 * tile is an array of 'value', 'label' and optional 'severity', which colours
 * the tile border and value.
 *
 * @param array $tiles The list of tile arrays.
 *
 * @return string The tile grid HTML.
 */
function card_tiles($tiles) {
	$html = '<div class="ccTiles">';

	foreach ((array) $tiles as $tile) {
		$html .= '<div class="ccTile ccTile--' . card_severity($tile['severity'] ?? 'none') . '">'
			. '<span class="ccTileValue">' . html_escape((string) ($tile['value'] ?? '')) . '</span>'
			. '<span class="ccTileLabel">' . html_escape((string) ($tile['label'] ?? '')) . '</span>'
			. '</div>';
	}

	$html .= '</div>';

	return $html;
}

/**
 * Render a compact inline usage bar (0-100%) sized for a table cell.
 *
 * @param float  $percent  The fill percentage, 0-100.
 * @param string $label    Optional accessible name and tooltip (e.g. '42% used').
 * @param string $severity Severity token colouring the fill.
 *
 * @return string The mini bar HTML.
 */
function card_minibar($percent, $label = '', $severity = 'none') {
	$percent = max(0.0, min(100.0, card_finite($percent) ?? 0.0));
	$sev     = card_severity($severity);
	$label   = (string) $label;
	$attrs   = ($label !== '') ? ' role="img" aria-label="' . html_escape_attr($label) . '" title="' . html_escape_attr($label) . '"' : '';

	return '<span class="ccMiniBar"' . $attrs . '><span class="ccMiniBarFill ccMiniBarFill--' . $sev . '" style="width:' . number_format($percent, 2, '.', '') . '%"></span></span>';
}

/**
 * Render a small status pill (badge), coloured by severity.
 *
 * @param string $text     The pill text.
 * @param string $severity Severity token colouring the pill.
 *
 * @return string The pill HTML.
 */
function card_pill($text, $severity = 'none') {
	return '<span class="ccPill ccPill--' . card_severity($severity) . '">' . html_escape((string) $text) . '</span>';
}

/**
 * Render a donut chart of proportions. Each segment is an array of 'percent'
 * (0-100) and optional 'label' and 'severity'. A segment with a severity takes
 * its colour; one without takes the next colour of the shared series palette,
 * so status and categorical breakdowns both read well. Segments are drawn
 * clockwise from the top and cut off once they total 100%. With $legend true a
 * chip legend is rendered beneath for labelled segments. The chart's accessible
 * name is the centre label followed by each drawn, labelled segment and its
 * share, so the breakdown is announced with or without centre text or legend.
 *
 * @param array  $segments     The list of segment arrays.
 * @param string $center_label Optional large label inside the ring.
 * @param string $sub_label    Optional smaller label beneath it.
 * @param bool   $legend       Whether to render a chip legend.
 *
 * @return string The donut HTML.
 */
function card_donut($segments, $center_label = '', $sub_label = '', $legend = false) {
	$offset = 0.0;
	$series = 0;
	$arcs   = '';
	$chips  = '';
	$parts  = [];

	foreach ((array) $segments as $seg) {
		$pct  = max(0.0, min(100.0 - $offset, card_finite($seg['percent'] ?? 0) ?? 0.0));
		$lbl  = (string) ($seg['label'] ?? '');
		// the sixteen series colours of include/css/card-widgets.css; later segments start again at s1
		$tone = isset($seg['severity']) ? card_severity($seg['severity']) : 's' . (($series++ % 16) + 1);
		$dash = number_format($pct, 2, '.', '');

		if ($dash !== '0.00') {
			$arcs .= '<circle class="ccDonutSeg ccDonutSeg--' . $tone . '" cx="50" cy="50" r="40" fill="none" pathLength="100"'
				. ' stroke-dasharray="' . $dash . ' ' . number_format(100 - $pct, 2, '.', '') . '"'
				. ($offset > 0 ? ' stroke-dashoffset="-' . number_format($offset, 2, '.', '') . '"' : '')
				. ($lbl !== '' ? '><title>' . html_escape($lbl) . '</title></circle>' : ' />');

			if ($lbl !== '') {
				$parts[] = $lbl . ' ' . rtrim(rtrim($dash, '0'), '.') . '%';
			}

			$offset += $pct;
		}

		if ($legend && $lbl !== '') {
			$chips .= '<span><span class="ccStackChip ccStackChip--' . $tone . '"></span>' . html_escape($lbl) . '</span>';
		}
	}

	$name = implode(', ', $parts);

	if ($center_label !== '') {
		$name = ($name !== '') ? $center_label . ': ' . $name : (string) $center_label;
	}

	$html = '<div class="ccDonut"><div class="ccDonutFigure">'
		. '<svg class="ccDonutSvg" viewBox="0 0 100 100" role="img" aria-label="' . html_escape_attr($name) . '">'
		. '<circle class="ccDonutTrack" cx="50" cy="50" r="40" fill="none" />'
		. '<g transform="rotate(-90 50 50)">' . $arcs . '</g>'
		. '</svg>';

	if ($center_label !== '' || $sub_label !== '') {
		$html .= '<div class="ccDonutText"><span class="ccDonutValue">' . html_escape($center_label) . '</span>'
			. ($sub_label !== '' ? '<span class="ccDonutSub">' . html_escape($sub_label) . '</span>' : '')
			. '</div>';
	}

	$html .= '</div>';

	if ($chips !== '') {
		$html .= '<div class="ccStackLegend">' . $chips . '</div>';
	}

	$html .= '</div>';

	return $html;
}

/**
 * Render a radial progress ring (0-100%) with a label in its centre. The ring
 * is drawn by include/css/card-widgets.css from the --cc-pct custom property,
 * so the same markup can also be written by hand without this helper.
 *
 * @param float  $percent      The value, 0-100.
 * @param string $center_label The large label inside the ring.
 * @param string $sub_label    Optional smaller label beneath it.
 * @param string $severity     Severity token colouring the filled arc.
 *
 * @return string The ring HTML.
 */
function card_ring($percent, $center_label, $sub_label = '', $severity = 'none') {
	$percent = max(0.0, min(100.0, card_finite($percent) ?? 0.0));

	return '<div class="ccRing ccRing--' . card_severity($severity) . '" style="--cc-pct:' . number_format($percent, 2, '.', '') . '">'
		. '<span class="ccRingValue">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccRingSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div>';
}

/**
 * Render a box-and-whisker plot across a [$scale_min, $scale_max] range: the
 * whisker spans min..max, the box q1..q3 and the marker sits at the median.
 * Like card_bullet(), a part whose inputs are not finite is left out.
 *
 * @param float  $min       The lowest value (data units).
 * @param float  $q1        The first quartile (25th percentile).
 * @param float  $median    The median (50th percentile).
 * @param float  $q3        The third quartile (75th percentile).
 * @param float  $max       The highest value.
 * @param string $label     The plot label.
 * @param string $summary   Optional right-aligned summary text.
 * @param string $severity  Severity token colouring the box.
 * @param float  $scale_min The scale start.
 * @param float  $scale_max The scale end.
 *
 * @return string The box plot HTML.
 */
function card_boxplot($min, $q1, $median, $q3, $max, $label, $summary = '', $severity = 'none', $scale_min = 0.0, $scale_max = 100.0) {
	$sev       = card_severity($severity);
	$scale_min = card_finite($scale_min) ?? 0.0;
	$scale_max = card_finite($scale_max) ?? 0.0;

	$low  = card_position($min, $scale_min, $scale_max);
	$box  = card_position($q1, $scale_min, $scale_max);
	$mid  = card_position($median, $scale_min, $scale_max);
	$top  = card_position($q3, $scale_min, $scale_max);
	$high = card_position($max, $scale_min, $scale_max);

	$html = '<div class="ccBox">'
		. '<div class="ccBulletHead">'
		. '<span class="ccBulletLabel">' . html_escape($label) . '</span>'
		. ($summary !== '' ? '<span class="ccBulletAvg">' . html_escape($summary) . '</span>' : '')
		. '</div>'
		. '<div class="ccBoxTrack">';

	if ($low !== null && $high !== null) {
		$html .= '<div class="ccBoxWhisker" style="left:' . number_format($low, 2, '.', '') . '%;width:' . number_format(max(0.0, $high - $low), 2, '.', '') . '%"></div>';
	}

	if ($box !== null && $top !== null) {
		$html .= '<div class="ccBoxBody ccBoxBody--' . $sev . '" style="left:' . number_format($box, 2, '.', '') . '%;width:' . number_format(max(0.0, $top - $box), 2, '.', '') . '%"></div>';
	}

	if ($mid !== null) {
		$html .= '<div class="ccBoxMedian" style="left:' . number_format($mid, 2, '.', '') . '%"></div>';
	}

	$html = $html . '</div>'
		. '<div class="ccBulletScale"><span>' . html_escape((string) $scale_min) . '</span><span>' . html_escape((string) $scale_max) . '</span></div>'
		. '</div>';

	return $html;
}

/**
 * Render a small column chart, one bar per sample. Bars rise from a drawn
 * zero line, so unlike card_sparkline() their heights compare as absolute
 * values; negative samples hang below it. Non-numeric samples are skipped, and
 * an empty series renders a placeholder of the same size.
 *
 * @param array  $values   The samples, oldest first.
 * @param string $label    Accessible name of the chart (e.g. 'Errors per hour').
 * @param string $severity Severity token colouring the bars.
 *
 * @return string The column chart HTML.
 */
function card_columns($values, $label, $severity = 'none') {
	$sev    = card_severity($severity);
	$points = card_samples($values);
	$count  = count($points);

	if ($count === 0) {
		return '<div class="ccCols ccCols--empty" role="img" aria-label="' . html_escape_attr($label) . '"></div>';
	}

	$points = card_fit([$points], true)[0];
	$low    = min(0.0, min($points));
	$span   = max(0.0, max($points)) - $low;

	// an all-zero series sits on the baseline
	if ($span == 0) {
		$span = 1;
	}

	$slot = 100 / $count;
	$zero = 28 - ((0 - $low) / $span) * 27;
	$bars = '';

	foreach ($points as $index => $value) {
		$y = 28 - (($value - $low) / $span) * 27;

		$bars .= '<rect class="ccColsBar ccColsBar--' . $sev . '"'
			. ' x="' . number_format(($index + 0.15) * $slot, 2, '.', '') . '" y="' . number_format(min($y, $zero), 2, '.', '') . '"'
			. ' width="' . number_format($slot * 0.7, 2, '.', '') . '" height="' . number_format(abs($y - $zero), 2, '.', '') . '" />';
	}

	// the zero line tells bars rising from it apart from bars hanging below it
	$base = number_format($zero, 2, '.', '');

	return '<div class="ccCols"><svg class="ccColsSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape_attr($label) . '">'
		. $bars . '<line class="ccColsBase" x1="0" y1="' . $base . '" x2="100" y2="' . $base . '" vector-effect="non-scaling-stroke" />'
		. '</svg></div>';
}

/**
 * Render several trend lines on one shared scale, such as inbound and outbound
 * traffic. Each series is an array of 'values' (oldest first) and an optional
 * 'label'; the lines take the shared series palette in order. Like
 * card_sparkline() the plot shows shape rather than absolute values. The series
 * share one time axis: sample N of every series is drawn at the same x, and an
 * unknown sample is skipped without moving the samples after it. A series
 * with fewer than two usable samples is left out, and when none is left an
 * empty placeholder is rendered. With $legend true a chip legend names the
 * labelled series that were drawn.
 *
 * @param array  $series The list of series arrays.
 * @param string $label  Accessible name of the chart.
 * @param bool   $legend Whether to render a chip legend.
 *
 * @return string The multi-line chart HTML.
 */
function card_multiline($series, $label, $legend = true) {
	$lines = [];
	$chips = '';
	$tone  = 0;
	$slots = 0;

	foreach ((array) $series as $entry) {
		$values = (array) ($entry['values'] ?? []);
		$points = card_samples($values, true);
		$slots  = max($slots, count($values));
		// the sixteen series colours of include/css/card-widgets.css; later series start again at s1
		$class  = 's' . (($tone++ % 16) + 1);
		$name   = (string) ($entry['label'] ?? '');

		if (count($points) < 2) {
			continue;
		}

		$lines[] = [$points, $class];

		if ($legend && $name !== '') {
			$chips .= '<span><span class="ccStackChip ccStackChip--' . $class . '"></span>' . html_escape($name) . '</span>';
		}
	}

	if ($lines === []) {
		return '<div class="ccSpark ccSpark--empty" role="img" aria-label="' . html_escape_attr($label) . '"></div>';
	}

	$sets = card_fit(array_column($lines, 0));

	[$min, $max] = card_bounds($sets);

	$span = $max - $min;
	$svg  = '<svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape_attr($label) . '">';

	foreach ($sets as $index => $points) {
		$svg .= '<polyline class="ccSparkLine ccSparkLine--' . $lines[$index][1] . '" points="' . card_polyline($points, $min, $span, $slots) . '" fill="none" vector-effect="non-scaling-stroke" />';
	}

	$html = '<div class="ccSpark">' . $svg . '</svg></div>';

	if ($chips !== '') {
		$html .= '<div class="ccStackLegend">' . $chips . '</div>';
	}

	return $html;
}

/**
 * Render a waffle chart: a 10x10 grid in which one filled cell is one percent,
 * read left to right from the top. A readable alternative to a pie for a
 * single proportion.
 *
 * @param float  $percent  The value, 0-100; rounded to whole cells.
 * @param string $label    Accessible name of the chart (e.g. '42% of devices up').
 * @param string $severity Severity token colouring the filled cells.
 *
 * @return string The waffle HTML.
 */
function card_waffle($percent, $label, $severity = 'none') {
	$filled = (int) round(max(0.0, min(100.0, card_finite($percent) ?? 0.0)));

	return '<div class="ccWaffle" role="img" aria-label="' . html_escape_attr($label) . '">'
		. str_repeat('<span class="ccWaffleCell ccWaffleCell--' . card_severity($severity) . '"></span>', $filled)
		. str_repeat('<span class="ccWaffleCell"></span>', 100 - $filled)
		. '</div>';
}

/**
 * Generates the URL for the help page corresponding to the given page. This function maps a given
 * page to its corresponding help documentation URL. It uses a predefined array of page-to-help
 * mappings and allows for plugin hooks to modify or extend these mappings. Used as part of
 * Cacti's lib functionality.
 *
 * @param string $page The page for which the help URL is to be generated.
 *
 * @return mixed The URL to the help documentation if the page is found, false otherwise.
 */
function html_help_page($page) {
	global $config, $help;

	$help = array(
		'aggregates.php'              => 'Aggregates.html',
		'aggregate_templates.php'     => 'Aggregate-Templates.html',
		'automation_networks.php'     => 'Automation-Networks.html',
		'cdef.php'                    => 'CDEFs.html',
		'color_templates.php'         => 'Color-Templates.html',
		'color.php'                   => 'Colors.html',
		'pollers.php'                 => 'Data-Collectors.html',
		'data_debug.php'              => 'Data-Debug.html',
		'data_input.php'              => 'Data-Input-Methods.html',
		'data_source_profiles.php'    => 'Data-Profiles.html',
		'data_queries.php'            => 'Data-Queries.html',
		'data_templates.php'          => 'Data-Source-Templates.html',
		'data_sources.php'            => 'Data-Sources.html',
		'host.php'                    => 'Devices.html',
		'automation_templates.php'    => 'Device-Rules.html',
		'host_templates.php'          => 'Device-Templates.html',
		'automation_devices.php'      => 'Discovered-Devices.html',
		'templates_export.php'        => 'Export-Template.html',
		'links.php'                   => 'External-Links.html',
		'gprint_presets.php'          => 'GPRINTs.html',
		'graphs_new.php'              => 'Graph-a-Single-SNMP-OID.html',
		'graph_view.php'              => 'Graph-Overview.html',
		'automation_graph_rules.php'  => 'Graph-Rules.html',
		'graph_templates.php'         => 'Graph-Templates.html',
		'graph_templates_items.php'   => 'Graph-Templates.html',
		'graph_templates_inputs.php'  => 'Graph-Templates.html',
		'graphs.php'                  => 'Graphs.html',
		'templates_import.php'        => 'Import-Template.html',
		'plugins.php'                 => 'Plugins.html',
		'admin_notifications.php'     => 'Admin-Notifications.html',
		'automation_snmp.php'         => 'SNMP-Options.html',
		'settings.php:authentication' => 'Settings-Auth.html',
		'settings.php:data'           => 'Settings-Data.html',
		'settings.php:snmp'           => 'Settings-Device-Defaults.html',
		'settings.php:general'        => 'Settings-General.html',
		'settings.php:mail'           => 'Settings-Mail-Reporting-DNS.html',
		'settings.php:path'           => 'Settings-Paths.html',
		'settings.php:boost'          => 'Settings-Performance.html',
		'settings.php:poller'         => 'Settings-Poller.html',
		'settings.php:spikes'         => 'Settings-Spikes.html',
		'settings.php:visual'         => 'Settings-Visual.html',
		'sites.php'                   => 'Sites.html',
		'automation_tree_rules.php'   => 'Tree-Rules.html',
		'tree.php'                    => 'Trees.html',
		'user_domains.php'            => 'User-Domains.html',
		'user_group_admin.php'        => 'User-Group-Management.html',
		'user_admin.php'              => 'User-Management.html',
		'vdef.php'                    => 'VDEFs.html',
		'reports_admin.php'           => 'Reports-Admin.html',
		'reports_admin.php:details'   => 'Reports-Admin.html',
		'reports_admin.php:items'     => 'Reports-Items.html',
		'reports_admin.php:preview'   => 'Reports-Preview.html',
		'reports_admin.php:events'    => 'Reports-Events.html',
		'reports_user.php'            => 'Reports-User.html',
		'reports_user.php:details'    => 'Reports-User.html',
		'reports_user.php:items'      => 'Reports-Items.html',
		'reports_user.php:preview'    => 'Reports-Preview.html',
		'reports_user.php:events'     => 'Reports-Events.html',
		'clog.php'                    => 'Cacti-Log.html',
		'clog_user.php'               => 'Cacti-Log.html',
	);

	$help = api_plugin_hook_function('help_page', $help);

	if (isset($help[$page])) {
		return $config['url_path'] . 'docs/' . $help[$page];
	}

	return false;
}
