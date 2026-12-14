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
 * Checks whether a log line may show the name of an object. A Log Viewer administrator sees every
 * name. Any other user sees the name of a device, graph, graph template or data source only if the
 * user may view it, and the id otherwise. Used as part of Cacti's lib functionality.
 *
 * @param string $type One of 'device', 'graph', 'template' or 'datasource'.
 * @param int $id The id of the object.
 *
 * @return bool True if the name may be shown, otherwise false.
 */
function clog_name_allowed($type, $id) {
	static $allowed = array();

	if (clog_admin()) {
		return true;
	}

	if (!isset($allowed[$type][$id])) {
		switch ($type) {
			case 'device':
				$allowed[$type][$id] = is_device_allowed($id);

				break;
			case 'graph':
				$allowed[$type][$id] = is_graph_allowed($id);

				break;
			case 'template':
				$allowed[$type][$id] = is_graph_template_allowed($id);

				break;
			case 'datasource':
				$host_id = db_fetch_cell_prepared('SELECT host_id
					FROM data_local
					WHERE id = ?',
					array($id));

				$allowed[$type][$id] = ($host_id !== false && ($host_id == 0 || clog_name_allowed('device', $host_id)));

				break;
			default:
				$allowed[$type][$id] = false;
		}
	}

	return $allowed[$type][$id];
}

/**
 * Retrieves the titles of data sources based on the provided local data IDs. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $local_data_ids An array of local data IDs for which to retrieve titles.
 *
 * @return array An array of data source titles corresponding to the provided IDs.
 *
 * @deprecated Use get_data_source_titles() directly instead.
 */
function clog_get_datasource_titles($local_data_ids) {
	static $title_cache = null;

	if (!is_array($local_data_ids)) {
		$local_data_ids = array($local_data_ids);
	}

	$titles = array();

	foreach ($local_data_ids as $local_data_id) {
		if (!array_key_exists($local_data_id, $titles)) {
			if (!isset($title_cache[$local_data_id])) {
				$title_cache[$local_data_id] = get_data_source_title($local_data_id);
			}

			$titles[$local_data_id] = $title_cache[$local_data_id];
		}
	}

	return $titles;
}

/**
 * Retrieves a list of graphs associated with a specific data source. This function queries the
 * database to fetch all distinct graphs that are linked to the provided local data ID. The result
 * is returned as an associative array where the keys are the graph IDs and the values are the
 * graph names. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id The ID of the local data source to fetch graphs for.
 *
 * @return array An associative array of graphs, where the keys are graph IDs and the values are
 *   graph names.
 */
function clog_get_graphs_from_datasource($local_data_id) {
	return array_rekey(db_fetch_assoc_prepared('SELECT DISTINCT
		gtg.local_graph_id AS id,
		gtg.title_cache AS name
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_templates_item AS gti
		ON gtg.local_graph_id=gti.local_graph_id
		INNER JOIN data_template_rrd AS dtr
		ON gti.task_item_id=dtr.id
		WHERE gtg.local_graph_id>0
		AND dtr.local_data_id = ?',
		array($local_data_id)), 'id', 'name');
}

/**
 * Validates and processes a given filename, determining its path and base name. This function
 * checks if the provided filename matches specific log file patterns (e.g., standard log, error
 * log, or boost log) and extracts the corresponding file path and base name. Optionally, it can
 * verify if the file exists. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$file The input filename to validate. This will be modified to contain only the base
 *   name of the file.
 * @param mixed &$filepath The output variable that will hold the directory path of the validated file.
 * @param mixed &$filename The output variable that will hold the base name of the validated file.
 * @param bool $filecheck If true, the function will check if the resolved file exists. Defaults
 *   to false.
 *
 * @return bool Returns true if the file is valid (and exists if $filecheck is true), or false
 *   otherwise.
 */
function clog_validate_filename(&$file, &$filepath, &$filename, $filecheck = false) {
	global $config;

	$logfile = read_config_option('path_cactilog');
	if ($logfile == '') {
		$logfile = $config['base_path'] . '/log/cacti.log';
	}

	$errfile  = read_config_option('path_stderrlog');
	$errbase  = basename($errfile);

	$file     = basename($file);
	$logbase  = basename($logfile);

	/* SECURITY: reject Windows-special filename forms so a name that the OS
	 * resolves back to the active log (trailing dot/space, or an alternate
	 * data stream / drive colon) cannot slip past the active-log guard in
	 * clog_purge_logfile(). Legitimate rotated logs are name.<digit>. */
	if (strpos($file, ':') !== false || preg_match('/[\. ]$/', $file)) {
		return false;
	}

	$filepath = '';
	$filename = '';
	$filefull = '';

	if (!empty($errfile) && strpos($file, $errbase) === 0) {
		$filepath = dirname($errfile);
		$filename = $errbase;
		$filefull = $filepath . '/' . $file;
	} elseif (!empty($logfile) && strpos($file, $logbase) === 0) {
		$filepath = dirname($logfile);
		$filename = $logbase;
		$filefull = $filepath . '/' . $file;
	}

	return ($filecheck ? file_exists($filefull) : !empty($filefull));
}

/**
 * Purges or clears a specified log file within the Cacti application. Used as part of Cacti's lib
 * functionality.
 *
 * @return void No value is returned.
 */
function clog_purge_logfile() {
	global $config;

	$filename = get_nfilter_request_var('filename');

	if (!clog_validate_filename($filename, $logpath, $logname)) {
		raise_message('clog_invalid');
		header('Location: ' . get_current_page());
		exit(0);
	}

	$purgefile = $logpath . '/' . $filename;
	$logfile = $logpath . '/'. $logname;

	if (file_exists($purgefile)) {
		if (is_writable($purgefile)) {
			if ($logfile != $purgefile) {
				unlink($purgefile);
				raise_message('clog_remove');
			} else {
				/* fill in the current date for printing in the log */
				if (defined('CACTI_DATE_TIME_FORMAT')) {
					$date = date(CACTI_DATE_TIME_FORMAT);
				} else {
					$date = date('Y-m-d H:i:s');
				}

				$log_fh = fopen($logfile, 'w');
				fwrite($log_fh, __('%s - WEBUI NOTE: Cacti Log Cleared from Web Management Interface.', $date) . PHP_EOL);
				fclose($log_fh);
				raise_message('clog_purged');
			}

			cacti_log('NOTE: Cacti Log file ' . $purgefile . ', Removed by user ' . get_username($_SESSION['sess_user_id']), false, 'WEBUI');
		} else {
			raise_message('clog_permissions');
		}
	} else {
		raise_message('clog_missing');
	}
}

/**
 * Displays the log file viewer for Cacti, allowing users to view, filter, and manage log entries.
 * Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function clog_view_logfile() {
	global $config;

	$clogAdmin = clog_admin();

	/* ================= input validation and session storage ================= */
	$filters = array(
		'page' => array(
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
		),
		'tail_lines' => array(
			'filter'  => FILTER_VALIDATE_INT,
			'default' => read_config_option('num_rows_log'),
			'pageset' => true
		),
		'message_type' => array(
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '-1',
			'pageset' => true
		),
		'filename' => array(
			'filter'  => FILTER_CALLBACK,
			'default' => read_config_option('path_cactilog'),
			'pageset' => true,
			'options' => array('options' => 'sanitize_search_string')
		),
		'refresh' => array(
			'filter'  => FILTER_VALIDATE_INT,
			'default' => read_config_option('log_refresh_interval')
		),
		'reverse' => array(
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
		),
		'matches' => array(
			'filter'  => FILTER_VALIDATE_INT,
			'default' => '1'
		),
		'rfilter' => array(
			'filter'  => FILTER_UNSAFE_RAW,
			'default' => '',
			'pageset' => true
		)
	);

	validate_store_request_vars($filters, 'sess_clog');
	/* ================= input validation ================= */

	/* enable page refreshes */
	kill_session_var('custom');

	set_request_var('page_referrer', 'view_logfile');
	load_current_session_value('page_referrer', 'page_referrer', 'view_logfile');

	$logfile = basename(get_nfilter_request_var('filename'));
	$logname = '';

	if (!clog_validate_filename($logfile, $logpath, $logname, true)) {
		$logfile = read_config_option('path_cactilog');
	} else {
		$logfile = $logpath . '/' . $logfile;
	}

	if ($clogAdmin && isset_request_var('purge_continue')) {
		csrf_require_post();

		clog_purge_logfile();
		$logfile = read_config_option('path_cactilog');
	}

	$page_nr = get_request_var('page');

	$page = $config['url_path'] . 'clog' . (!$clogAdmin ? '_user' : '') . '.php?header=false';
	$page .= '&filename=' . rawurlencode(basename($logfile)) . '&page=' . $page_nr;

	$refresh = array(
		'seconds' => get_request_var('refresh'),
		'page'    => $page,
		'logout'  => 'false'
	);

	set_page_refresh($refresh);

	general_header();

	if ($clogAdmin && isset_request_var('purge')) {
		form_start('clog.php');

		html_start_box(__('Purge'), '50%', '', '3', 'center', '');

		print "<tr>
			<td class='textArea'>
				<p>" . __('Click \'Continue\' to purge the Log File.<br><br><br>Note: If logging is set to both Cacti and Syslog, the log information will remain in Syslog.') . "</p>
			</td>
		</tr>
		<tr class='saveRow'>
			<td colspan='2' class='right'>
				<input type='button' class='ui-button ui-corner-all ui-widget' id='cancel' value='" . __esc('Cancel') . "'>&nbsp
				<input type='button' class='ui-button ui-corner-all ui-widget' id='pc' name='purge_continue' value='" . __esc('Continue') . "' title='" . __esc('Purge Log') . "'>
				<script type='text/javascript' " . CactiSecureHeaders::getNonceAttribute() . ">
				$('#pc').on('click', function() {
					strURL = location.pathname+'?purge_continue=1&header=false&filename=" . rawurlencode(basename($logfile)) . "';
					loadPageUsingPostUrl(strURL, 'main');
				});

				$('#cancel').on('click', function() {
					strURL = location.pathname+'?header=false';
					loadPageNoHeader(strURL);
				});

				$(function() {
					applySkin();
				});
				</script>
			</td>
		</tr>\n";

		html_end_box();

		return;
	}

	html_start_box(__('Log Filters'), '100%', '', '3', 'center', '');
	filter($clogAdmin, basename($logfile));
	html_end_box();

	if (!$clogAdmin) {
		$exclude_regex = read_config_option('clog_exclude', true);
		if ($exclude_regex != '') {
			$ad_filter = __(' - Admin Filter active');
		} else {
			$ad_filter = __(' - Admin Unfiltered');
		}

		if ($exclude_regex != '' && clog_exclude_pattern($exclude_regex) === false) {
			cacti_log('Cacti Log Exclude Regex "' . $exclude_regex . '" is Invalid.  Update your Exclude Regex to be valid!');
		}
	} else {
		$ad_filter = __(' - Admin view');
		$exclude_regex = '';
	}

	/* read logfile into an array and display */
	$total_rows      = 0;
	$number_of_lines = clog_display_lines(get_request_var('tail_lines'));

	$logcontents = tail_file($logfile, $number_of_lines, get_request_var('message_type'), get_request_var('rfilter'), $page_nr, $total_rows, get_request_var('matches'), $exclude_regex);

	if (get_request_var('reverse') == 1) {
		$logcontents = array_reverse($logcontents);
	}

	if (get_request_var('message_type') > 0 || get_request_var('rfilter') != '') {
		$start_string = __('Log [Total Lines: %d %s - Filter active]', $total_rows, $ad_filter);
	} else {
		$start_string = __('Log [Total Lines: %d %s - Unfiltered]', $total_rows, $ad_filter);
	}

	$rfilter      = get_request_var('rfilter');
	$reverse      = get_request_var('reverse');
	$refreshTime  = get_request_var('refresh');
	$message_type = get_request_var('message_type');
	$tail_lines   = get_request_var('tail_lines');
	$base_url     = $config['url_path'] . 'clog' . (!$clogAdmin ? '_user' : '') . '.php';

	$nav = html_nav_bar($base_url, MAX_DISPLAY_PAGES, $page_nr, $number_of_lines, $total_rows, 1, __('Entries'), 'page', 'main');

	print $nav;

	html_start_box($start_string, '100%', '', '3', 'center', '');

	$linecolor = false;

	$hosts = db_fetch_assoc('SELECT id, description
		FROM host
		WHERE disabled = ""
		AND deleted = ""');

	$hostDescriptions = array();
	foreach ($hosts as $host) {
		$hostDescriptions[$host['id']] = html_escape($host['description']);
	}

	$regex_array = clog_get_regex_array();
	foreach ($logcontents as $item) {
		$new_item = html_escape($item);

		$new_item = preg_replace_callback($regex_array['complete'],'clog_regex_parser',$new_item);

		/* get the background color */
		if (strpos($new_item, 'ERROR') !== false || strpos($new_item, 'FATAL') !== false) {
			$class = 'clogError';
		} elseif (strpos($new_item, 'WARN') !== false) {
			$class = 'clogWarning';
		} elseif (strpos($new_item, ' SQL ') !== false) {
			$class = 'clogSQL';
		} elseif (strpos($new_item, 'DEBUG') !== false) {
			$class = 'clogDebug';
		} elseif (strpos($new_item, 'STATS') !== false) {
			$class = 'clogStats';
		} else {
			if ($linecolor) {
				$class = 'odd';
			} else {
				$class = 'even';
			}
			$linecolor = !$linecolor;
		}

		?>
		<tr class='<?php print $class;?>'>
			<td>
				<?php print $new_item;?>
			</td>
		</tr>
		<?php
	}

	html_end_box(false);

	if ($total_rows) {
		print $nav;
	}

	bottom_footer();
}

/**
 * The Log Viewer Type filter choices, keyed by the message type that
 * determine_display_log_entry() filters on. Used as part of Cacti's lib functionality.
 *
 * @return array The message type => label array.
 */
function clog_message_types() {
	$message_types = array(
		'-1' => __('All'),
		'1'  => __('Stats'),
		'2'  => __('Warnings'),
		'3'  => __('Warnings++'),
		'4'  => __('Errors'),
		'5'  => __('Errors++'),
		'6'  => __('Debug'),
		'7'  => __('SQL Calls'),
		'8'  => __('AutoM8'),
		'9'  => __('Non Stats'),
		'10' => __('Boost'),
		'11' => __('Device Up/Down'),
		'12' => __('Recaches'),
	);

	if (api_plugin_is_enabled('thold')) {
		$message_types['99'] = __('Threshold');
	}

	return $message_types;
}

/**
 * The number of log lines a Log Viewer page shows.  All Lines uses the Maximum
 * number of rows per page Setting, and a value that is not a positive number
 * falls back to 1000. Used as part of Cacti's lib functionality.
 *
 * @param mixed $tail_lines The Tail Lines filter, negative for All Lines.
 *
 * @return int The number of lines per page.
 */
function clog_display_lines($tail_lines) {
	if ($tail_lines < 0) {
		$tail_lines = read_config_option('max_display_rows');
	}

	$tail_lines = (int) $tail_lines;

	return $tail_lines > 0 ? $tail_lines : 1000;
}

/**
 * Custom sorting function for log file names. Used as part of Cacti's lib functionality.
 *
 * @param string $a The first file name to compare.
 * @param string $b The second file name to compare.
 *
 * @return int Returns < 0 if $a is less than $b, 0 if they are equal, and > 0 if $a is greater
 *   than $b.
 */
function filter_sort($a, $b) {
	$a_parts = explode('-', $a);
	$b_parts = explode('-', $b);

	$a_date = '99999999';
	if (cacti_count($a_parts) > 1) {
		$a_date = $a_parts[1];
	}

	$b_date = '99999999';
	if (cacti_count($b_parts) > 1) {
		$b_date = $b_parts[1];
	}

	// Invert the order, replace _'s with +'s to make them sort after .'s, prefix the date
	// This makes cacti_stderr.log appear after cacti.log in date descending order with
	// no date files first
	return strcmp($b_date . '-' . str_replace('_','+',$b_parts[0]), $a_date . '-' . str_replace('_','+',$a_parts[0]));
}

/**
 * Retrieves a list of log files from the configured log directories. Used as part of Cacti's lib
 * functionality.
 *
 * @return array An array of log file names, including standard, stderr, and boost logs. Notes: -
 *   If the configured log path is not readable, it defaults to 'cacti.log'. - The function ensures
 *   that archived log files are included in the result.
 */
function clog_get_logfiles() {
	global $config;

	$stdFileArray = $stdLogFileArray = $stdErrFileArray = array();
	$configLogPath = read_config_option('path_cactilog');
	$configLogBase = basename($configLogPath);
	$stderrLogPath = read_config_option('path_stderrlog');
	$stderrLogBase = basename($stderrLogPath);

	if ($configLogPath == '') {
		$logPath = $config['base_path'] . '/log/';
	} else {
		$logPath = dirname($configLogPath);
	}

	if (is_readable($logPath)) {
		$files = @scandir($logPath);
	} else {
		$files = array('cacti.log');
	}

	// Defaults go first and second
	$stdFileArray[] = basename($configLogPath);

	// After Defaults, do Cacti log first (of archived)
	if (cacti_sizeof($files)) {
		$stdLogFileArray = array();
		foreach ($files as $logFile) {
			if (in_array($logFile, array('.', '..', '.htaccess', $configLogBase, $stderrLogBase))) {
				continue;
			}

			$explode = explode('.', $logFile);
			if (substr($explode[max(array_keys($explode))], 0, 3) != 'log') {
				continue;
			}

			if (!clog_validate_filename($logFile, $logPath, $logName)) {
				continue;
			}

			if (!empty($stderrLogBase) && strpos($logFile, $stderrLogBase) === 0){
				$stdErrFileArray[] = $logFile;
			} else {
				$stdLogFileArray[] = $logFile;
			}
		}

		$stdErrFileArray = array_unique($stdErrFileArray);
		$stdLogFileArray = array_unique($stdLogFileArray);
	}

	// Defaults go first and second
	if (!empty($stderrLogPath)) {
		$stdFileArray[] = basename($stderrLogPath);

		// After Defaults, do Cacti StdErr log second (of archived)
		if (dirname($stderrLogPath) != $logPath) {
			$errFiles = @scandir(dirname($stderrLogPath));
			$files = $errFiles;
			if (cacti_sizeof($files)) {
				$stdErrFileArray = array();
				foreach ($files as $logFile) {
					if (in_array($logFile, array('.', '..', '.htaccess', $configLogBase, $stderrLogBase))) {
						continue;
					}

					$explode = explode('.', $logFile);
					if (substr($explode[max(array_keys($explode))], 0, 3) != 'log') {
						continue;
					}

					if (!clog_validate_filename($logFile, $logPath, $logName)) {
						continue;
					}

					$stdErrFileArray[] = $logFile;
				}

				$stdErrFileArray = array_unique($stdErrFileArray);
			}
		}
	}

	arsort($stdLogFileArray, SORT_NATURAL);
	arsort($stdErrFileArray, SORT_NATURAL);

	return array_unique(array_merge($stdFileArray, $stdLogFileArray, $stdErrFileArray));
}

/**
 * Handles the filter. Used as part of Cacti's lib functionality.
 *
 * @param mixed $clogAdmin The clogadmin.
 * @param mixed $selectedFile The selectedfile.
 *
 * @return string The resulting string.
 */
function filter($clogAdmin, $selectedFile) {
	global $page_refresh_interval, $log_tail_lines, $config;
	?>
	<tr class='even'>
		<td>
		<form id='logfile'>
			<table role='presentation' class='filterTable'>
				<tr>
					<td>
						<label for='filename'><?php print __('File');?></label>
					</td>
					<td>
						<select id='filename'>
						<?php
						$logFileArray = clog_get_logfiles();

						if (cacti_sizeof($logFileArray)) {
							foreach ($logFileArray as $logFile) {
								print "<option value='" . html_escape($logFile) . "'";

								if ($selectedFile == $logFile) {
									print ' selected';
								}

								$logParts = explode('-', $logFile);

								$logDate = cacti_count($logParts) < 2 ? '' : $logParts[1] . (isset($logParts[2]) ? '-' . $logParts[2]:'');
								$logName = $logParts[0];

								print '>' . html_escape($logName . ($logDate != '' ? ' [' . substr($logDate,4) . ']':'')) . "</option>\n";
							}
						}
						?>
						</select>
					</td>
					<td>
						<label for='tail_lines'><?php print (get_request_var('reverse') == 1 ? __('Tail Lines'):__('Head Lines'));?></label>
					</td>
					<td>
						<select id='tail_lines'>
							<?php
							foreach($log_tail_lines AS $tail_lines => $display_text) {
								print "<option value='" . $tail_lines . "'";
								if (get_request_var('tail_lines') == $tail_lines) {
									print ' selected';
								}
								print '>' . $display_text . "</option>\n";
							}
							?>
						</select>
					</td>
					<td>
						<span>
							<input type='submit' class='ui-button ui-corner-all ui-widget' id='go' value='<?php print __esc('Go');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>'>
						<?php if ($clogAdmin) {?><input type='button' class='ui-button ui-corner-all ui-widget' id='purge' value='<?php print __esc('Purge');?>'><?php }?>
						</span>
					</td>
				</tr>
			</table>
			<table role='presentation' class='filterTable'>
				<tr>
					<td>
						<label for='message_type'><?php print __('Type');?></label>
					</td>
					<td>
						<select id='message_type'>
							<?php
							$message_types = clog_message_types();

							foreach ($message_types as $index => $type) {
								print "<option value='" . $index . "'";
								if (get_request_var('message_type') == $index) {
									print ' selected';
								}
								print '>' . $type . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<label for='reverse'><?php print __('Display');?></label>
					</td>
					<td>
						<select id='reverse'>
							<option value='1'<?php if (get_request_var('reverse') == '1') {?> selected<?php }?>><?php print __('Newest First');?></option>
							<option value='2'<?php if (get_request_var('reverse') == '2') {?> selected<?php }?>><?php print __('Oldest First');?></option>
						</select>
					</td>
					<td>
						<label for='refresh'><?php print __('Refresh');?></label>
					</td>
					<td>
						<select id='refresh'>
							<?php
							foreach($page_refresh_interval AS $seconds => $display_text) {
								print "<option value='" . $seconds . "'";
								if (get_request_var('refresh') == $seconds) {
									print ' selected';
								}
								print '>' . $display_text . '</option>';
							}
							?>
						</select>
					</td>
				</tr>
			</table>
			<table role='presentation' class='filterTable'>
				<tr>
					<td>
						<label for='matches'><?php print __('Search');?></label>
					</td>
					<td>
						<select id='matches'>
							<option value='1'<?php if (get_request_var('matches') == '1') {?> selected<?php }?>><?php print __('Matches');?></option>
							<option value='0'<?php if (get_request_var('matches') == '0') {?> selected<?php }?>><?php print __('Does Not Match');?></option>
						</select>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='rfilter' aria-label='<?php print __esc('Search');?>' size='75' value='<?php print html_escape_request_var('rfilter');?>'>
					</td>
				</tr>
			</table>
		</form>
		<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

		$(function() {
			$('#rfilter, #reverse, #refresh, #message_type, #filename, #tail_lines, #matches').on('change', function() {
				applyFilter();
			});

			$('#clear').on('click', function() {
				strURL = basename(location.pathname) + '?clear=true&header=false';
				loadPageNoHeader(strURL);
			});

			$('#purge').on('click', function() {
				strURL = basename(location.pathname) + '?purge=true&header=false&filename=' + encodeURIComponent($('#filename').val());
				loadPageNoHeader(strURL);
			});

			$('#logfile').on('submit', function(event) {
				event.preventDefault();
				applyFilter();
			});
		});

		function applyFilter() {
			refreshMSeconds=$('#refresh').val()*1000;

			strURL = basename(location.pathname)+
				'?rfilter=' + encodeURIComponent($('#rfilter').val())+
				'&reverse='+$('#reverse').val()+
				'&refresh='+$('#refresh').val()+
				'&matches='+$('#matches').val()+
				'&message_type='+$('#message_type').val()+
				'&tail_lines='+$('#tail_lines').val()+
				'&filename='+encodeURIComponent($('#filename').val())+
				'&header=false';

			loadPageNoHeader(strURL);
		}
		</script>
		</td>
	</tr>
	<?php
}

/**
 * Retrieves an array of regular expressions. Used as part of Cacti's lib functionality.
 *
 * @return array Returns an array of regular expressions.
 *
 * @deprecated Use text_get_regex_array() directly instead.
 */
function clog_get_regex_array() {
	static $regex_array = array();

	if (!cacti_sizeof($regex_array)) {
		$regex_array = array(
			1  => array('name' => 'DS',     'regex' => '( DS\[)([, \d]+)(\])',       'func' => 'clog_regex_datasource'),
			2  => array('name' => 'DQ',     'regex' => '( DQ\[)([, \d]+)(\])',       'func' => 'clog_regex_dataquery'),
			3  => array('name' => 'Device', 'regex' => '( Device\[)([, \d]+)(\])',   'func' => 'clog_regex_device'),
			4  => array('name' => 'Poller', 'regex' => '( Poller\[)([, \d]+)(\])',   'func' => 'clog_regex_poller'),
			5  => array('name' => 'RRA',    'regex' => "([_\/])(\d+)(\.rrd&#039;)",  'func' => 'clog_regex_rra'),
			6  => array('name' => 'GT',     'regex' => '( GT\[)([, \d]+)(\])',       'func' => 'clog_regex_graphtemplates'),
			7  => array('name' => 'Graph',  'regex' => '( Graph\[)([, \d]+)(\])',    'func' => 'clog_regex_graphs'),
			8  => array('name' => 'Graphs', 'regex' => '( Graphs\[)([, \d]+)(\])',   'func' => 'clog_regex_graphs'),
			9  => array('name' => 'User',   'regex' => '( User\[)([, \d]+)(\])',     'func' => 'clog_regex_users'),
			10 => array('name' => 'User',   'regex' => '( Users\[)([, \d]+)(\])',    'func' => 'clog_regex_users'),
			11 => array('name' => 'Rule',   'regex' => '( Rule\[)([, \d]+)(\])',   	 'func' => 'clog_regex_rule'),
			12 => array('name' => 'DI',     'regex' => '( DI\[)([, \d]+)(\])',       'func' => 'clog_regex_datainput'),
		);

		$regex_array = api_plugin_hook_function('clog_regex_array',$regex_array);
		$regex_complete = '';
		foreach ($regex_array as $regex_key => $regex_setting) {
			$regex_complete .= (strlen($regex_complete)?')|(':'').$regex_setting['regex'];
		}
		$regex_complete = '~('.$regex_complete.')~';
		$regex_array['complete'] = $regex_complete;
	}

	return $regex_array;
}

/**
 * Parses the given matches using a regular expression and optionally generates a link. Used as
 * part of Cacti's lib functionality.
 *
 * @param array $matches The matches to be parsed, typically from a regular expression.
 *
 * @return mixed The result of the `text_regex_parser` function.
 *
 * @deprecated This function is deprecated. Use `text_regex_parser()` directly instead.
 */
function clog_regex_parser($matches) {
	$result = $matches[0];
	$match = $matches[0];

	$key_match = -1;
	for ($index = 1; $index < cacti_sizeof($matches); $index++) {
		if ($match == $matches[$index]) {
			$key_match = $index;
			break;
		}
	}

	if ($key_match != -1) {
		$key_setting = ($key_match - 1) / 4 + 1;
		$regex_array = clog_get_regex_array();

		if (cacti_sizeof($regex_array)) {
			if (array_key_exists($key_setting, $regex_array)) {
				$regex_setting = $regex_array[$key_setting];

				$rekey_array = array();
				for ($j = 0; $j < 4; $j++) {
					$rekey_array[$j] = $matches[$key_match + $j];
				}

				if (function_exists($regex_setting['func'])) {
					$result=call_user_func_array($regex_setting['func'],array($rekey_array));
				} else {
					$result=$match;
				}
			}
		}
	}

	return $result;
}

/**
 * Processes a regex match for a device and optionally generates a link. Used as part of Cacti's
 * lib functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_device` function.
 *
 * @deprecated Use `text_regex_device()` directly instead.
 */
function clog_regex_device($matches) {
	global $config;

	static $host_cache = null;

	if (!cacti_sizeof($host_cache)) {
		$host_cache[0] = __('System Device');
	}

	$result = $matches[0];

	$dev_ids = explode(',', str_replace(' ', '', $matches[2]));
	if (cacti_sizeof($dev_ids)) {
		$result = '';

		foreach($dev_ids as $id) {
			if (!isset($host_cache[$id])) {
				$host_cache[$id] = db_fetch_cell_prepared('SELECT description
        		    FROM host
		            WHERE id = ?',
					array($id));
			}

			if ($id != 0) {
				$result .= $matches[1] . '<a href=\'' . html_escape($config['url_path'] . 'host.php?action=edit&id=' . $id) . '\'>' . (isset($host_cache[$id]) && clog_name_allowed('device', $id) ? html_escape($host_cache[$id]):$id) . '</a>' . $matches[3];
			} else {
				$result .= $matches[1] . (isset($host_cache[$id]) ? html_escape($host_cache[$id]):$id) . $matches[3];
			}
		}
	}

	return $result;
}

/**
 * Processes a regex match for a data source and optionally generates a link. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_datasource()` function.
 *
 * @deprecated Use `text_regex_datasource()` directly instead.
 */
function clog_regex_datasource($matches) {
	global $config;

	static $gr_cache = null;

	$result = $matches[0];

	$ds_ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($ds_ids)) {
		$result     = '';
		$graph_rows = array();
		$ds_ids     = array_unique($ds_ids);

		foreach($ds_ids as $ds) {
			if (!isset($gr_cache[$ds])) {
				$gr_cache[$ds] = array_rekey(
					db_fetch_assoc_prepared('SELECT DISTINCT
						gti.local_graph_id AS id
						FROM graph_templates_item AS gti
						INNER JOIN data_template_rrd AS dtr
						ON gti.task_item_id=dtr.id
						WHERE gti.local_graph_id > 0
						AND dtr.local_data_id = ?',
						array($ds)),
					'id','id'
				);
			}

			$graph_rows = array_merge($graph_rows, $gr_cache[$ds]);
		}

		$graph_results = '';
		if (cacti_sizeof($graph_rows)) {
			$graph_ids = implode(',',$graph_rows);
			$graph_array = array(0 => '', 1 => ' Graphs[', 2 => $graph_ids, 3 => ']');

			$graph_results = clog_regex_graphs($graph_array);
		}

		$result .= $matches[1];
		$i       = 0;

		$ds_titles = clog_get_datasource_titles($ds_ids);
		if (!isset($ds_titles)) {
			$ds_titles = array();
		}

		foreach($ds_ids as $ds_id) {
			$ds_title = $ds_id;
			if (array_key_exists($ds_id, $ds_titles) && clog_name_allowed('datasource', $ds_id)) {
				$ds_title = $ds_titles[$ds_id];
			}
			$result .= ($i == 0 ? '':', ') . "<a href='" . html_escape($config['url_path'] . 'data_sources.php?action=ds_edit&id=' . $ds_id) . "'>" . html_escape($ds_title) . '</a>';

			$i++;
		}

		$result .= $matches[3] . $graph_results;
	}

	return $result;
}

/**
 * Handles the clog REGEX datainput. Used as part of Cacti's lib functionality.
 *
 * @param mixed $matches The matches.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function clog_regex_datainput($matches) {
	global $config;

	$result = $matches[0];

	$data_ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($data_ids)) {
		$result = '';

		foreach ($data_ids as $id) {
			$name = db_fetch_cell_prepared('SELECT name FROM data_input WHERE id = ?', array($id));

			if ($name === false || $name === '') {
				$name = __('Unknown');
			}

			$result .= $matches[1] . '<a href=\'' . html_escape($config['url_path'] . 'data_input.php?action=edit&id=' . $id) . '\'>' . html_escape($name) . '</a>' . $matches[3];
		}
	}

	return $result;
}

/**
 * Logs and processes regex matches for a poller. Used as part of Cacti's lib functionality.
 *
 * @param array $matches An array of regex matches to be processed.
 *
 * @return mixed The result of the `text_regex_poller()` function.
 *
 * @deprecated Use `text_regex_poller()` directly instead.
 */
function clog_regex_poller($matches) {
	global $config;

	static $poller_cache = null;

	if (!cacti_sizeof($poller_cache)) {
		$poller_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM poller'),
			'id', 'name'
		);
	}

	$result = $matches[0];

	$poller_ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($poller_ids)) {
		$result = '';

		foreach ($poller_ids as $poller_id) {
			$result .= $matches[1].'<a href=\'' . html_escape($config['url_path'] . 'pollers.php?action=edit&id=' . $poller_id) . '\'>' . (isset($poller_cache[$poller_id]) ? html_escape($poller_cache[$poller_id]):$poller_id) . '</a>' . $matches[3];
		}
	}

	return $result;
}

/**
 * Processes regex matches for a data query and optionally generates a link. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_dataquery` function.
 *
 * @deprecated Use `text_regex_dataquery` directly instead.
 */
function clog_regex_dataquery($matches) {
	global $config;

	static $query_cache = null;

	if (!cacti_sizeof($query_cache)) {
		$query_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM snmp_query'),
			'id', 'name'
		);
	}

	$result = $matches[0];

	$query_ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($query_ids)) {
		$result = '';

		foreach ($query_ids as $query_id) {
			$result .= $matches[1] . '<a href=\'' . html_escape($config['url_path'] . 'data_queries.php?action=edit&id=' . $query_id) . '\'>' . (isset($query_cache[$query_id]) ? html_escape($query_cache[$query_id]):$query_id) . '</a>' . $matches[3];
		}
	}

	return $result;
}

/**
 * Processes regex matches for a RRA and optionally generates a link. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_rra` function.
 *
 * @deprecated Use `text_regex_rra()` directly instead.
 */
function clog_regex_rra($matches) {
	global $config;

	$result = $matches[0];

	$local_data_ids = $matches[2];
	if (strlen($local_data_ids)) {
		$datasource_array = array( 0 => '', 1 => ' DS[', 2 => $local_data_ids, 3 => ']');
		$datasource_result = clog_regex_datasource($datasource_array);

		if (strlen($datasource_result)) {
			$result .= ' '. $datasource_result;
		}
	}

	return $result;
}

/**
 * Processes regex matches for graphs and optionally generates a link. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_graphs` function.
 *
 * @deprecated Use `text_regex_graphs()` directly instead.
 */
function clog_regex_graphs($matches) {
	global $config;

	static $graph_cache = null;

	$result = $matches[0];

	$graph_ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($graph_ids)) {
		$result = '';
		$graph_add = $config['url_path'] . 'graph_view.php?page=1&style=selective&action=preview&graph_add=';

		$title = '';
		$i     = 0;

		foreach($graph_ids as $id) {
			if (!isset($graph_cache[$id])) {
				$graph_cache[$id] = db_fetch_cell_prepared('SELECT title_cache AS title
					FROM graph_templates_graph AS gtg
					WHERE local_graph_id = ?',
					array($id));
			}
		}

		$result .= $matches[1] . "<a href='";

		$i = 0;
		foreach ($graph_ids as $id) {
			$graph_add .= ($i > 0 ? '%2C' : '') . $id;
			$title     .= ($title != '' ? ', ':'') . html_escape((isset($graph_cache[$id]) && clog_name_allowed('graph', $id) ? html_escape($graph_cache[$id]):$id));
			$i++;
		}

		$result .= html_escape($graph_add) . '\'>' . $title . '</a>' . $matches[3];
	}

	return $result;
}

/**
 * Processes regex matches for graph templates and optionally generates a link. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_graphtemplates` function.
 *
 * @deprecated Use `text_regex_graphtemplates()` directly instead.
 */
function clog_regex_graphtemplates($matches) {
	global $config;

	static $templates_cache = null;

	if (!cacti_sizeof($templates_cache)) {
		$templates_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM graph_templates'),
			'id', 'name'
		);
	}

	$result = $matches[0];

	$ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($ids)) {
		$result = '';

		foreach ($ids as $id) {
			$result .= $matches[1] . '<a href=\'' . html_escape($config['url_path'] . 'graph_templates.php?action=template_edit&id=' . $id) . '\'>' . (isset($templates_cache[$id]) && clog_name_allowed('template', $id) ? html_escape($templates_cache[$id]):$id) . '</a>' . $matches[3];
		}
	}

	return $result;
}

/**
 * Processes regex matches for users and optionally generates a link. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_users` function.
 *
 * @deprecated Use `text_regex_users()` directly instead.
 */
function clog_regex_users($matches) {
	global $config;

	static $users_cache = null;

	$result = $matches[0];

	$user_ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($user_ids)) {
		$result = '';

		foreach($user_ids as $id) {
			if (!isset($users_cache[$id])) {
				$users_cache[$id] = db_fetch_cell_prepared('SELECT username
					FROM user_auth
					WHERE id = ?',
					array($id));
			}
		}

		foreach ($user_ids as $id) {
			$result .= $matches[1];

			if (isset($users_cache[$id])) {
				$result .= '<a href=\'' . html_escape($config['url_path'] . 'user_admin.php?action=user_edit&tab=general&id=' . $id) . '\'>' . html_escape($users_cache[$id]) . '</a>';
			} else {
				$result .= $id;
			}

			$result .= $matches[3];
		}
	}

	return $result;
}

/**
 * Processes regex matches for rules and optionally generates a link. Used as part of Cacti's lib
 * functionality.
 *
 * @param array $matches An array of regex matches to process.
 *
 * @return mixed The result of the `text_regex_rule` function.
 *
 * @deprecated Use `text_regex_rule()` directly instead.
 */
function clog_regex_rule($matches) {
	global $config;

	static $rules_cache = null;

	if (!cacti_sizeof($rules_cache)) {
		$rules_cache = array_rekey(
			db_fetch_assoc('SELECT id, name
				FROM automation_graph_rules'),
			'id', 'name'
		);
	}

	$result = $matches[0];

	$dev_ids = explode(',', str_replace(' ', '', $matches[2]));

	if (cacti_sizeof($dev_ids)) {
		$result = '';

		foreach ($dev_ids as $rule_id) {
			$result .= $matches[1] . '<a href=\'' . html_escape($config['url_path'] . 'automation_graph_rules.php?action=edit&id=' . $rule_id) . '\'>' . (isset($rules_cache[$rule_id]) ? html_escape($rules_cache[$rule_id]):$rule_id) . '</a>' . $matches[3];
		}
	}

	return $result;
}
