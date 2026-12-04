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
 * Safely deserialize the bulk-action selected_items payload.
 *
 * Bulk report items carry a 'type_id' shape (e.g. 'reports_3'), so the
 * numeric-only sanitize_unserialize_selected_items() cannot be used here:
 * it rejects every non-numeric element and discards the whole batch. Object
 * deserialization is blocked the same way the numeric variant blocks it;
 * each element's type and id are validated by the caller.
 *
 * @param mixed $items A serialized array of items from a post
 *
 * @return array|false The deserialized items array, or false when input is absent/invalid
 */
function reports_unserialize_selected_items(mixed $items) : array|false {
	if (empty($items) || !is_string($items)) {
		return false;
	}

	$unstripped = stripslashes($items);

	if (!preg_match('/^a:[0-9]+:{/', $unstripped) || preg_match('/(^|;|{|})O:\+?[0-9]+:"/', $unstripped)) {
		return false;
	}

	$items = unserialize($unstripped, ['allowed_classes' => false]);

	return is_array($items) ? $items : false;
}

/**
 * reports_owner_authorized - whether the current session may act on a report
 *
 * The owner of a report and report administrators (realm 21) are authorized.
 * An owner id that is not a whole number, such as the null returned when the
 * report row does not exist, is never authorized; reports.user_id is NOT NULL,
 * so that only happens for a missing report.
 *
 * @param mixed $owner_id The reports.user_id of the existing report
 *
 * @return bool True if the current session may access the report
 */
function reports_owner_authorized(mixed $owner_id) : bool {
	if (!is_int($owner_id) && !(is_string($owner_id) && ctype_digit($owner_id))) {
		return false;
	}

	$user_id = (int) ($_SESSION[SESS_USER_ID] ?? 0);

	return $user_id > 0 && (int) $owner_id >= 0 && ((int) $owner_id === $user_id || is_realm_allowed(21));
}

/**
 * Resolves the requested Reports list sort column against the sortable list
 * columns.
 *
 * The list query joins user_auth, so only the sortable header keys of
 * reports() are accepted. Every key is an unqualified alias from the select
 * list, which MySQL also requires for ORDER BY in the combined reports/reportit
 * UNION. The query runs before reports() builds its header, so the keys are
 * listed here; the reports list fixture checks them against the header.
 *
 * @param mixed $column The requested sort column.
 *
 * @return string A sortable header key, or 'name' when the request is not one.
 */
function reports_sort_column(mixed $column) : string {
	$allowed = ['name', 'type', 'full_name', 'sched_type', 'enabled', 'next_start', 'last_started', 'run_limit', 'last_runtime'];

	return cacti_validate_sort_column(is_string($column) ? $column : '', $allowed, 'name');
}

/**
 * duplicate_reports - duplicates a report and all items
 *
 * @param int    $_id    Id of the report
 * @param string $_title Title of the new report
 *
 * @return void
 */
function duplicate_reports(int $_id, string $_title) : void {
	global $fields_reports_edit;
	reports_log(__FUNCTION__ . ', id: ' . $_id, false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

	$report = db_fetch_row_prepared('SELECT *
		FROM reports
		WHERE id = ?',
		[$_id]);

	if (!reports_owner_authorized($report['user_id'] ?? null)) {
		return;
	}

	$reports_items = db_fetch_assoc_prepared('SELECT *
		FROM reports_items
		WHERE report_id = ?',
		[$_id]);

	$save = [];

	foreach ($fields_reports_edit as $field => $array) {
		if (!preg_match('/^hidden/', $array['method']) &&
			!preg_match('/^spacer/', $array['method'])) {
			$save[$field] = $report[$field];
		}
	}

	// duplicate to your id
	$save['user_id'] = $_SESSION[SESS_USER_ID];

	// substitute the title variable
	$save['name'] = str_replace('<name>', $report['name'], $_title);
	// create new rule
	$save['enabled'] = '';
	$save['id']      = 0;
	$reports_id      = sql_save($save, 'reports');

	// create new rule items
	if (cacti_sizeof($reports_items) > 0) {
		foreach ($reports_items as $reports_item) {
			$save              = $reports_item;
			$save['id']        = 0;
			$save['report_id'] = $reports_id;
			$reports_item_id   = sql_save($save, 'reports_items');
		}
	}
}

function reports_add_devices(int $report_id, array $device_ids, array $timespan, string $align) : bool {
	$report_user = db_fetch_cell_prepared('SELECT user_id
		FROM reports
		WHERE id = ?',
		[$report_id]);

	if (!reports_owner_authorized($report_user)) {
		raise_message('reports_not_owner');

		return false;
	} else {
		$errors = 0;

		foreach ($device_ids as $device_id) {
			$sequence = db_fetch_cell_prepared('SELECT MAX(sequence)
				FROM reports_items
				WHERE report_id = ?',
				[$report_id]) + 1;

			$exists = db_fetch_cell_prepared('SELECT id
				FROM reports_items
				WHERE host_id = ?
				AND item_type = 5
				AND report_id = ?
				AND timespan = ?',
				[$device_id, $report_id, $timespan]);

			$device_exists = db_fetch_cell_prepared('SELECT id
				FROM host
				WHERE id = ?',
				[$device_id]);

			$description = db_fetch_cell_prepared('SELECT description
				FROM host
				WHERE id = ?',
				[$device_id]);

			if (!$exists) {
				if ($device_exists > 0) {
					$host_template_id = db_fetch_cell_prepared('SELECT host_template_id
						FROM host
						WHERE id = ?',
						[$device_id]);

					$site_id = db_fetch_cell_prepared('SELECT site_id
						FROM host
						WHERE id = ?',
						[$device_id]);

					// Setup defaults
					$graph_template_id = -1;
					$local_graph_id    = 0;

					db_execute_prepared('INSERT INTO reports_items
						(report_id, item_type, host_template_id, site_id, host_id, graph_template_id, local_graph_id, timespan, align, sequence)
						VALUES (?, 5, ?, ?, ?, ?, ?, ?, ?, ?)',
						[
							$report_id,
							$host_template_id,
							$site_id,
							$device_id,
							$graph_template_id,
							$local_graph_id,
							$timespan,
							$align,
							$sequence
						]
					);

					raise_message('reports_add_device_' . $device_id, __('Device \'%s\' successfully added to Report.', $description), MESSAGE_LEVEL_INFO);
				} else {
					$errors++;
					raise_message('reports_device_not_found', __('Device not found! Unable to add to Report'), MESSAGE_LEVEL_ERROR);
				}
			} else {
				$errors++;
				raise_message('reports_no_add_device_' . $device_id, __('Device \'%s\' not added to Report as it already exists on report.', $description), MESSAGE_LEVEL_WARN);
			}
		}

		if ($errors) {
			return false;
		} else {
			return true;
		}
	}
}

function reports_add_graphs(int $report_id, int $local_graph_id, array $timespan, string $align) : bool {
	$report_user = db_fetch_cell_prepared('SELECT user_id
		FROM reports
		WHERE id = ?',
		[$report_id]);

	if (!reports_owner_authorized($report_user)) {
		raise_message('reports_not_owner');

		return false;
	}

	if (!is_graph_allowed($local_graph_id, (int) $_SESSION[SESS_USER_ID])) {
		raise_message('reports_graph_not_found');

		return false;
	} else {
		$sequence = db_fetch_cell_prepared('SELECT MAX(sequence)
			FROM reports_items
			WHERE report_id = ?',
			[$report_id]) + 1;

		$exists = db_fetch_cell_prepared('SELECT id
			FROM reports_items
			WHERE local_graph_id = ?
			AND report_id = ?
			AND timespan = ?',
			[$local_graph_id, $report_id, $timespan]);

		if (!$exists) {
			$gd = db_fetch_row_prepared('SELECT *
				FROM graph_local
				WHERE id = ?',
				[$local_graph_id]);

			if (cacti_sizeof($gd)) {
				$host_template_id = db_fetch_cell_prepared('SELECT host_template_id
					FROM host
					WHERE id = ?',
					[$gd['host_id']]);

				db_execute_prepared('INSERT INTO reports_items
					(report_id, item_type, host_template_id, host_id, graph_template_id, local_graph_id, timespan, align, sequence)
					VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?)',
					[
						$report_id,
						$host_template_id,
						$gd['host_id'],
						$gd['graph_template_id'],
						$local_graph_id,
						$timespan,
						$align,
						$sequence
					]
				);

				return true;
			} else {
				raise_message('reports_graph_not_found');

				return false;
			}
		} else {
			return true;
		}
	}
}

/**
 * reports_date_time_format - fetches the date/time formatting information for current user
 *
 * @return string String defining the datetime format specific to this user
 */
function reports_date_time_format() : string {
	$datechar = [
		GDC_HYPHEN => '-',
		GDC_SLASH  => '/',
		GDC_DOT    => '.'
	];

	$graph_date = '';

	// setup date format
	$date_fmt        = read_config_option('default_date_format');
	$dateCharSetting = read_config_option('default_datechar');

	if ($dateCharSetting == '') {
		$dateCharSetting = GDC_SLASH;
	}

	$datecharacter = $datechar[$dateCharSetting];

	switch ($date_fmt) {
		case GD_MO_D_Y:
			$graph_date = 'm' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s';

			break;
		case GD_MN_D_Y:
			$graph_date = 'M' . $datecharacter . 'd' . $datecharacter . 'Y H:i:s';

			break;
		case GD_D_MO_Y:
			$graph_date = 'd' . $datecharacter . 'm' . $datecharacter . 'Y H:i:s';

			break;
		case GD_D_MN_Y:
			$graph_date = 'd' . $datecharacter . 'M' . $datecharacter . 'Y H:i:s';

			break;
		case GD_Y_MO_D:
			$graph_date = 'Y' . $datecharacter . 'm' . $datecharacter . 'd H:i:s';

			break;
		case GD_Y_MN_D:
			$graph_date = 'Y' . $datecharacter . 'M' . $datecharacter . 'd H:i:s';

			break;
	}

	reports_log(__FUNCTION__ . ', datefmt: ' . $graph_date, false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

	return $graph_date;
}

/**
 * reports_interval_month_weekday - moves a timestamp forward by whole months while
 * keeping the same nth weekday, e.g. the 3rd Monday stays the 3rd Monday. When the
 * target month has no such weekday the last one of the month is used.
 *
 * @param int $timestamp  The base timestamp
 * @param int $step_count The number of months to move forward
 * @param int $offset     Offset in seconds to be added to the new start time
 *
 * @return int New timestamp
 */
function reports_interval_month_weekday(int $timestamp, int $step_count, int $offset) : int {
	// anchor to the 1st of the target month so Jan 29-31 never overflows into March
	$weekday      = (int) date('w', $timestamp);
	$nth_weekday  = (int) ceil((int) date('j', $timestamp) / 7);
	$hour         = (int) date('H', $timestamp);
	$minute       = (int) date('i', $timestamp);
	$second       = (int) date('s', $timestamp);
	$first_of_new = (int) mktime($hour, $minute, $second, (int) date('n', $timestamp) + $step_count, 1, (int) date('Y', $timestamp));
	$target_month = (int) date('n', $first_of_new);
	$target_year  = (int) date('Y', $first_of_new);
	$days_in_mon  = (int) date('t', $first_of_new);
	$first_wday   = (int) date('w', $first_of_new);
	$target_day   = 1 + (($weekday - $first_wday + 7) % 7) + ($nth_weekday - 1) * 7;

	while ($target_day > $days_in_mon) {
		$target_day -= 7;
	}

	return (int) mktime($hour, $minute, $second + $offset, $target_month, $target_day, $target_year);
}

/**
 * reports_interval_step - computes the start time a number of intervals after a timestamp
 *
 * @param int $interval   Given interval
 * @param int $count      Given repeat count
 * @param int $offset     Offset in seconds to be added to the new start time
 * @param int $timestamp  The base timestamp
 * @param int $multiplier The number of whole intervals to move forward
 *
 * @return int New timestamp, or 0 for an unknown interval
 */
function reports_interval_step(int $interval, int $count, int $offset, int $timestamp, int $multiplier = 1) : int {
	$step_count = $count * $multiplier;

	return match ($interval) {
		REPORTS_SCHED_INTVL_MINUTE        => utime_add($timestamp, 0, 0, 0, 0, $step_count, $offset),
		REPORTS_SCHED_INTVL_HOUR          => utime_add($timestamp, 0, 0, 0, $step_count, 0, $offset),
		REPORTS_SCHED_INTVL_DAY           => utime_add($timestamp, 0, 0, $step_count, 0, 0, $offset),
		REPORTS_SCHED_INTVL_WEEK          => utime_add($timestamp, 0, 0, 7 * $step_count, 0, 0, $offset),
		REPORTS_SCHED_INTVL_MONTH_DAY     => utime_add($timestamp, 0, $step_count, 0, 0, 0, $offset),
		REPORTS_SCHED_INTVL_MONTH_WEEKDAY => reports_interval_month_weekday($timestamp, $step_count, $offset),
		REPORTS_SCHED_INTVL_YEAR          => utime_add($timestamp, $step_count, 0, 0, 0, 0, $offset),
		default                           => 0,
	};
}

/**
 * reports_interval_start - computes the next start time for the given set of parameters
 *
 * The result is always later than $now. A start time that is already in the
 * past advances in whole intervals so the report keeps its original cadence.
 *
 * @param int      $interval  Given interval
 * @param int      $count     Given repeat count
 * @param int      $offset    Offset in seconds to be added to the new start time
 * @param int      $timestamp Current start time for report
 * @param int|null $now       Optional reference timestamp, defaults to the current time
 *
 * @return int New timestamp, or 0 for an unknown interval
 */
function reports_interval_start(int $interval, int $count, int $offset, int $timestamp, ?int $now = null) : int {
	global $reports_interval;
	reports_log(__FUNCTION__ . ', interval: ' . ($reports_interval[$interval] ?? $interval) . ' count: ' . $count . ' offset: ' . $offset . ' timestamp: ' . date('Y/m/d H:i:s', $timestamp), false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

	$count = max(1, $count);
	$now ??= time();

	$unit_seconds = match ($interval) {
		REPORTS_SCHED_INTVL_MINUTE        => 60,
		REPORTS_SCHED_INTVL_HOUR          => 3600,
		REPORTS_SCHED_INTVL_DAY           => 86400,
		REPORTS_SCHED_INTVL_WEEK          => 604800,
		REPORTS_SCHED_INTVL_MONTH_DAY,
		REPORTS_SCHED_INTVL_MONTH_WEEKDAY => 28 * 86400,
		REPORTS_SCHED_INTVL_YEAR          => 365 * 86400,
		default                           => null,
	};

	if ($unit_seconds === null) {
		return 0;
	}

	$multiplier = 1;
	$ts         = reports_interval_step($interval, $count, $offset, $timestamp, $multiplier);

	if ($ts > $now) {
		return $ts;
	}

	$est_steps = (int) floor(($now - $timestamp - $offset) / ($unit_seconds * $count));

	if ($est_steps > 1) {
		$multiplier = $est_steps;
		$ts         = reports_interval_step($interval, $count, $offset, $timestamp, $multiplier);
	}

	// step back if the conservative estimate overshot slightly on shorter months
	while ($multiplier > 1) {
		$prev_ts = reports_interval_step($interval, $count, $offset, $timestamp, $multiplier - 1);

		if ($prev_ts <= $now) {
			break;
		}

		$multiplier--;
		$ts = $prev_ts;
	}

	// advance whole intervals until strictly past $now
	for ($guard = 0; $ts <= $now && $guard < 1000; $guard++) {
		$multiplier++;
		$ts = reports_interval_step($interval, $count, $offset, $timestamp, $multiplier);
	}

	return $ts;
}

/**
 * reports_parse_graph_tags - collects the unique <GRAPH:local_graph_id:timespan>
 * placeholders from a generated report body
 *
 * @param mixed $body The report body
 *
 * @return array The local graph ids keyed by 'local_graph_id:timespan'
 */
function reports_parse_graph_tags(mixed $body) : array {
	if (!is_string($body) || !preg_match_all('/<GRAPH:(\d+):(-?\d+)>/', $body, $matches, PREG_SET_ORDER)) {
		return [];
	}

	$graphs = [];

	foreach ($matches as $match) {
		$graphs[$match[1] . ':' . $match[2]] = $match[1];
	}

	return $graphs;
}

/**
 * utime_add - add offsets to given timestamp
 *
 * @param int $timestamp The base timestamp
 * @param int $yr        The offset in years
 * @param int $mon       The offset in months
 * @param int $day       The offset in days
 * @param int $hr        The offset in hours
 * @param int $min       The offset in minutes
 * @param int $sec       The offset in seconds
 *
 * @return int unix timestamp
 */
function utime_add(int $timestamp, int $yr = 0, int $mon = 0,
	int $day = 0, int $hr = 0, int $min = 0, int $sec = 0) : int {
	$dt = localtime($timestamp, true);

	$unixnewtime = mktime(
		$dt['tm_hour'] + $hr,
		$dt['tm_min'] + $min,
		$dt['tm_sec'] + $sec,
		$dt['tm_mon'] + 1 + $mon,
		$dt['tm_mday'] + $day,
		$dt['tm_year'] + 1900 + $yr
	);

	return $unixnewtime;
}

/**
 * reports_log - logs a string to Cacti's log file or optionally to the browser
 *
 * @param string $string  The string to append to the log file
 * @param bool   $output  Whether to output the log line to the browser using pring() or not
 * @param string $environ Tell's from where the script was called from
 * @param int    $level   The logging verbosity to use
 *
 * @return void
 */
function reports_log(string $string, bool $output = false, string $environ = 'REPORTS', int $level = POLLER_VERBOSITY_NONE) : void {
	// Define REPORTS_DEBUG if not already set
	if (!defined('REPORTS_DEBUG')) {
		if (function_exists('read_config_option')) {
			define('REPORTS_DEBUG', read_config_option('reports_log_verbosity'));
		} else {
			define('REPORTS_DEBUG', 1);
		}
	}

	// if current verbosity >= level of current message, print it
	if (str_contains($string, 'STATS')) {
		cacti_log($string, $output, 'SYSTEM');
	} elseif (REPORTS_DEBUG >= $level) {
		cacti_log($string, $output, $environ);
	}
}

/**
 * generate_report - create the complete mail for a single report and send it
 *
 * @param int   $schedule_id The id of the queued up report that is being processed
 * @param array $report      Complete row of reports table for the report to work upon
 * @param bool  $force       When forced, lastsent time will not be entered (e.g. Send Now)
 *
 * @return bool The success of the report
 */
function generate_report(int $schedule_id, array $report, bool $force = false) : bool {
	global $alignment, $reports_interval, $attach_types;

	include_once(CACTI_PATH_LIBRARY . '/time.php');
	include_once(CACTI_PATH_LIBRARY . '/rrd.php');
	include_once(CACTI_PATH_LIBRARY . '/html_reports.php');

	reports_log(__FUNCTION__ . ', report_id: ' . $report['id'], false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

	if (!reports_html_account_exists($report['user_id'])) {
		reports_html_report_disable($report['id']);

		return false;
	}

	if (!isrv('style') || grv('style') == 'true') {
		$theme = 'modern';
	} else {
		$theme = get_selected_theme();
	}

	$body  = reports_generate_html($report['id'], REPORTS_OUTPUT_EMAIL, $theme);

	$start_time  = time();
	$start       = microtime(true);

	// get config option for first-day-of-the-week
	$first_weekdayid = read_user_setting('first_weekdayid', false, false, $report['user_id']);

	$graphs      = reports_parse_graph_tags($body);
	$attachments = [];

	$user = $report['user_id'];

	$xport_meta = [];

	if (cacti_sizeof($graphs)) {
		foreach ($graphs as $key => $local_graph_id) {
			$arr            = explode(':', $key);
			$timesp         = intval($arr[1]);
			$local_graph_id = intval($local_graph_id);

			$timespan = [];

			// get start/end time-since-epoch for actual time (now()) and given current-session-timespan
			get_timespan($timespan, $start_time, $timesp, $first_weekdayid);

			// provide parameters for rrdtool graph
			$graph_data_array = [
				'graph_start'    => $timespan['begin_now'],
				'graph_end'      => $timespan['end_now'],
				'graph_width'    => $report['graph_width'],
				'graph_height'   => $report['graph_height'],
				'image_format'   => 'png',
				'graph_theme'    => $theme,
				'output_flag'    => RRDTOOL_OUTPUT_STDOUT,
				'disable_cache'  => true
			];

			if ($report['thumbnails'] == 'on') {
				$graph_data_array['graph_nolegend'] = true;
			}

			switch($report['attachment_type']) {
				case REPORTS_TYPE_INLINE_PNG:
					$attachments[] = [
						'attachment'     => base64_encode(rrdtool_function_graph($local_graph_id, '', $graph_data_array, null, $xport_meta, $user)),
						'filename'       => 'graph_' . $local_graph_id . '.png',
						'mime_type'      => 'image/png',
						'local_graph_id' => $local_graph_id,
						'timespan'       => $timesp,
						'inline'         => 'inline'
					];

					break;
				case REPORTS_TYPE_INLINE_JPG:
					$attachments[] = [
						'attachment'     => base64_encode(png2jpeg(rrdtool_function_graph($local_graph_id, '', $graph_data_array, null, $xport_meta, $user))),
						'filename'       => 'graph_' . $local_graph_id . '.jpg',
						'mime_type'      => 'image/jpg',
						'local_graph_id' => $local_graph_id,
						'timespan'       => $timesp,
						'inline'         => 'inline'
					];

					break;
				case REPORTS_TYPE_INLINE_GIF:
					$attachments[] = [
						'attachment'     => base64_encode(png2gif(rrdtool_function_graph($local_graph_id, '', $graph_data_array, null, $xport_meta, $user))),
						'filename'       => 'graph_' . $local_graph_id . '.gif',
						'mime_type'      => 'image/gif',
						'local_graph_id' => $local_graph_id,
						'timespan'       => $timesp,
						'inline'         => 'inline'
					];

					break;
				case REPORTS_TYPE_ATTACH_PNG:
					$attachments[] = [
						'attachment'     => base64_encode(rrdtool_function_graph($local_graph_id, '', $graph_data_array, null, $xport_meta, $user)),
						'filename'       => 'graph_' . $local_graph_id . '.png',
						'mime_type'      => 'image/png',
						'local_graph_id' => $local_graph_id,
						'timespan'       => $timesp,
						'inline'         => 'attachment'
					];

					break;
				case REPORTS_TYPE_ATTACH_JPG:
					$attachments[] = [
						'attachment'     => base64_encode(png2jpeg(rrdtool_function_graph($local_graph_id, '', $graph_data_array, null, $xport_meta, $user))),
						'filename'       => 'graph_' . $local_graph_id . '.jpg',
						'mime_type'      => 'image/jpg',
						'local_graph_id' => $local_graph_id,
						'timespan'       => $timesp,
						'inline'         => 'attachment'
					];

					break;
				case REPORTS_TYPE_ATTACH_GIF:
					$attachments[] = [
						'attachment'     => base64_encode(png2gif(rrdtool_function_graph($local_graph_id, '', $graph_data_array, null, $xport_meta, $user))),
						'filename'       => 'graph_' . $local_graph_id . '.gif',
						'mime_type'      => 'image/gif',
						'local_graph_id' => $local_graph_id,
						'timespan'       => $timesp,
						'inline'         => 'attachment'
					];

					break;
			}
		}
	}

	if ($report['subject'] != '') {
		$subject = $report['subject'];
	} else {
		$subject = $report['name'];
	}

	if (!isset($report['bcc'])) {
		$report['bcc'] = '';
	}

	if (api_plugin_installed('thold') && $report['notify_list'] > 0) {
		$nl_to_emails  = get_notification_emails($report['notify_list'], 'to');
		$nl_bcc_emails = get_notification_emails($report['notify_list'], 'bcc');

		if ($nl_to_emails != '') {
			$report['email'] .= ($report['email'] != '' ? ', ' : '') . $nl_to_emails;
		}

		if ($nl_bcc_emails != '') {
			$report['bcc'] .= ($report['bcc'] != '' ? ', ' : '') . $nl_bcc_emails;
		}
	}

	$v = CACTI_VERSION;

	$headers['User-Agent'] = 'Cacti-Reports-v' . $v;

	if ($schedule_id > 0) {
		$raw_data = $output_raw = $output_text = '';

		reports_log_and_notify($schedule_id, $start_time, 'html', 'reports', $report['id'], $subject, $raw_data, $output_raw, $body, $output_text, $attachments, $headers);

		$error = '';
	} else {
		$error = mailer(
			[$report['from_email'], $report['from_name']],
			$report['email'],
			'',
			$report['bcc'],
			'',
			$subject,
			$body,
			'Cacti Reporting Requires and HTML Email Client',
			$attachments,
			$headers
		);
	}

	$end = microtime(true);

	db_execute_prepared('UPDATE reports
		SET last_started = ?, last_runtime = ?
		WHERE id = ?',
		[date('Y-m-d H:i:s', $start_time), $end - $start, $report['id']]);

	if ($error != '') {
		if (isrv('id')) {
			raise_message('report_message', __('Problems sending Report \'%s\' Problem with e-mail Subsystem Error is \'%s\'', $report['name'], $error), MESSAGE_LEVEL_ERROR);
		} else {
			reports_log(__FUNCTION__ . ", Problems sending Report '" . $report['name'] . "'.  Problem with e-mail Subsystem Error is '$error'", false, 'REPORTS', POLLER_VERBOSITY_LOW);
		}

		return false;
	}

	if (cacti_sizeof($_REQUEST)) {
		raise_message('report_message', __('Report \'%s\' Sent Successfully', $report['name']), MESSAGE_LEVEL_INFO);
	}

	return true;
}

/**
 * reports_load_format_file  read the format file from disk and determines its formatting
 *
 * @param string $format_file The file to read from the formats directory
 * @param string $output      The html and css output from that file
 * @param bool   $report_tag  A boolean that informs the caller if the report tag is present
 * @param mixed  $theme       The theme to use for display
 *
 * @return bool Whether or not the format file was processed correctly
 */
function reports_load_format_file(string $format_file, mixed &$output, bool &$report_tag = false, mixed &$theme = false) : bool {
	$contents = [];

	if ($format_file == '') {
		$format_file = 'cacti_group.format';
	}

	// format files are always flat files directly under CACTI_PATH_FORMATS;
	// basename() strips any directory traversal or absolute-path component a
	// stored report's format_file value might carry.
	$format_file = basename($format_file);

	if ($format_file === '' || $format_file === '.' || $format_file === '..') {
		return false;
	}

	$format_file = CACTI_PATH_FORMATS . '/' . $format_file;

	if (file_exists($format_file) && is_readable($format_file)) {
		$contents = file($format_file);
	}

	$output = '';

	if (cacti_sizeof($contents)) {
		foreach (($contents ?: []) as $line) {
			$line = trim($line);

			if (substr_count($line, '<REPORT>')) {
				$report_tag = true;
			}

			if (!str_starts_with($line, '#')) {
				$output .= $line . PHP_EOL;
			} elseif (str_contains($line, 'Theme:')) {
				$tparts = explode(':', $line);
				$theme  = trim($tparts[1]);
			}
		}
	} else {
		return false;
	}

	return true;
}

/**
 * determine, if the given tree has graphs; taking permissions into account
 *
 * @param int    $tree_id        The tree id
 * @param int    $branch_id      The branch id
 * @param int    $effective_user The user id
 * @param string $search_key     The search key
 *
 * @return int
 */
function reports_tree_has_graphs(int $tree_id,int  $branch_id,int  $effective_user,string $search_key) : int {
	include_once(CACTI_PATH_LIBRARY . '/html_tree.php');

	$sql_where  = '';
	$sql_swhere = '';
	$graphs     = [];

	if ($search_key != '') {
		$sql_swhere = ' AND gtg.title_cache REGEXP ' . db_qstr($search_key);
	}

	$device_id = db_fetch_cell_prepared('SELECT host_id
		FROM graph_tree_items
		WHERE id = ?
		AND graph_tree_id = ?',
		[$branch_id, $tree_id]);

	if ($device_id > 0) {
		$graphs = array_rekey(db_fetch_assoc_prepared("SELECT gl.id
			FROM graph_local AS gl
			INNER JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id=gl.id
			WHERE gl.host_id = ?
			$sql_swhere", [$device_id]), 'id', 'id');
	} else {
		if ($branch_id > 0) {
			$sql_where .= ' AND gti.parent=' . $branch_id;
		} else {
			$sql_where .= ' AND gti.parent=0';
		}

		$graphs = array_rekey(db_fetch_assoc_prepared("SELECT gl.id
			FROM graph_local AS gl
			INNER JOIN graph_tree_items AS gti
			ON gti.local_graph_id=gl.id
			INNER JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id=gti.local_graph_id
			WHERE gti.local_graph_id>0
			AND graph_tree_id = ?
			$sql_where
			$sql_swhere", [$tree_id]), 'id', 'id');

		// get host graphs first
		$graphs = array_merge($graphs, array_rekey(db_fetch_assoc_prepared("SELECT gl.id
			FROM graph_local AS gl
			INNER JOIN graph_tree_items AS gti
			ON gl.host_id=gti.host_id
			INNER JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id=gl.id
			WHERE gti.graph_tree_id = ?
			AND gti.host_id>0
			$sql_where
			$sql_swhere", [$tree_id]), 'id', 'id'));
	}

	// verify permissions
	$graphs = array_filter($graphs, fn ($id) => is_graph_allowed($id, $effective_user));

	return cacti_sizeof($graphs);
}

function reports_generate_history_html(int $history_id, int $output = REPORTS_OUTPUT_STDOUT, ?int $report_id = null) : string {
	$data = db_fetch_row_prepared('SELECT rl.*, r.user_id
		FROM reports_log AS rl
		INNER JOIN reports AS r ON r.id = rl.source_id
		WHERE rl.id = ? AND rl.source = ?', [$history_id, 'reports']);

	if (is_array($data) && cacti_sizeof($data) && reports_owner_authorized($data['user_id']) &&
		($report_id === null || (int) $data['source_id'] === $report_id)) {
		// here is the report html as sent to the user
		$report = $data['report_html_output'];

		// strip out the css/format if selected
		if (grv('style') == 'false') {
			$instyle  = false;
			$pinstyle = null;
			$nreport  = '';
			$lines    = explode("\n", $report);

			foreach ($lines as $l) {
				if (str_contains($l, '<style')) {
					$instyle = true;
				} elseif (str_contains($l, '</style>')) {
					$instyle = false;
				}

				if (($pinstyle === null && !$instyle) || $pinstyle === false) {
					$nreport .= $l . PHP_EOL;
				}

				$pinstyle = $instyle;
			}

			$report = $nreport;
		}

		// make generic style changes to match Cacti when not showing with style
		if (grv('style') == 'false') {
			$report = str_replace('report_table', 'cactiTable', $report);
			$report = str_replace('title_row', 'cactiTableTitleRow', $report);
			$report = str_replace('text_row', 'cactiTableTitleRow', $report);
			$report = str_replace('text', 'center', $report);
			$report = str_replace('title', 'center', $report);
			$report = str_replace('image_table', 'cactiTable', $report);
			$report = str_replace('image_row', 'tableRow', $report);
			$report = str_replace('image_column\'', 'image_column\' style=\'text-align:center;\'', $report);
			$report = str_replace('image_column"', 'image_column" style="text-align:center;"', $report);
			$report = str_replace('<table>', '<table class="cactiTable">', $report);
		}

		$graph_data = json_decode((string) base64_decode($data['report_attachments'], true), true);

		foreach ($graph_data as $graph) {
			$report = str_replace('<GRAPH:' . $graph['local_graph_id'] . ':' . $graph['timespan'] . '>',
				'<img class="graph" src="data:image/png;base64,' . $graph['attachment'] . '">', $report);
		}

		return $report;
	}

	return '';
}

/**
 * reports_remove_history - remove one stored report history row
 *
 * The owner check is made against the report the history row itself belongs
 * to, never against a caller supplied report id, so the history of one report
 * cannot be removed by quoting the id of a report the caller owns.
 *
 * @param int $history_id The id of the reports_log row to remove
 * @param int $report_id  When not 0, the report the history row must belong to.
 *                        The report is always resolved from the history row.
 *
 * @return void
 */
function reports_remove_history(int $history_id, int $report_id = 0) : void {
	$history = db_fetch_row_prepared('SELECT source, source_id
		FROM reports_log
		WHERE id = ?',
		[$history_id]);

	$report = false;

	if (is_array($history) && cacti_sizeof($history) && $history['source'] === 'reports') {
		$report = db_fetch_row_prepared('SELECT *
			FROM reports
			WHERE id = ?',
			[$history['source_id']]);
	}

	// A report id from the caller must name the report this history row belongs to.
	if (!is_array($report) || !cacti_sizeof($report) || ($report_id !== 0 && (int) $history['source_id'] !== $report_id)) {
		raise_message('remove_error', __('The report history entry could not be found.'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if ((int) $_SESSION[SESS_USER_ID] > 0 && (is_reports_admin() || (int) $report['user_id'] === (int) $_SESSION[SESS_USER_ID])) {
		db_execute_prepared("DELETE FROM reports_log WHERE id = ? AND source = 'reports'", [$history_id]);

		raise_message('remove_message', __('Report \'%s\' History Removed by user \'%s\' or a Report Administrator can remove the report.', $report['name'], get_username($_SESSION[SESS_USER_ID])), MESSAGE_LEVEL_INFO);
	} else {
		raise_message('remove_error', __('Only the owning user \'%s\' or a Report Administrator can remove the report.', get_username($_SESSION[SESS_USER_ID])), MESSAGE_LEVEL_ERROR);
	}
}

/**
 * reports_generate_html  print report to html for online verification
 *
 * @param int    $reports_id Id of report report
 * @param int    $output     Type of output
 * @param string $theme      The format of the output
 *
 * @return string generated html output
 */
function reports_generate_html(int $reports_id, int $output = REPORTS_OUTPUT_STDOUT, string &$theme = '') : string {
	global $alignment;

	include_once(CACTI_PATH_LIBRARY . '/time.php');

	$outstr = '';
	$report = db_fetch_row_prepared('SELECT *
		FROM reports
		WHERE id = ?',
		[$reports_id]);

	$reports_items = db_fetch_assoc_prepared('SELECT *
		FROM reports_items
		WHERE report_id = ?
		ORDER BY sequence',
		[$report['id']]);

	$format_data = '';
	$report_tag  = false;
	$format_ok   = false;

	if ($theme == '') {
		$theme = 'modern';
	}

	$time = time();
	// get config option for first-day-of-the-week
	$first_weekdayid = read_user_setting('first_weekdayid');

	// process the format file as applicable
	if (!isrv('style') || grv('style') == 'true') {
		if ($report['cformat'] == 'on') {
			$format_ok = reports_load_format_file($report['format_file'], $format_data, $report_tag, $theme);
		}

		if ($output == REPORTS_OUTPUT_STDOUT) {
			$format_data = str_replace('<html>', '', $format_data);
			$format_data = str_replace('</html>', '', $format_data);
			$format_data = str_replace('<body>', '', $format_data);
			$format_data = str_replace('</body>', '', $format_data);
			$format_data = preg_replace('#(<head>).*?(</head>)#si', '', $format_data);
			$format_data = str_replace('<head>', '', $format_data);
			$format_data = str_replace('</head>', '', $format_data);
		}
	}

	if (grv('style') == 'false') {
		$format_ok = true;
	}

	if ($format_ok && $report_tag) {
		$include_body = false;
	} else {
		$include_body = true;
	}

	reports_log(__FUNCTION__ . ', items found: ' . cacti_sizeof($reports_items), false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

	if (cacti_sizeof($reports_items)) {
		if ($output == REPORTS_OUTPUT_EMAIL && $include_body) {
			$outstr .= '<body>' . PHP_EOL;
		}

		if ($format_ok) {
			$outstr .= "\t<table class='report_table'>" . PHP_EOL;
		} else {
			$outstr .= "\t<table class='report_table' " . ($output == REPORTS_OUTPUT_STDOUT ? "style='background-color:#F9F9F9;'" : '') . '>' . PHP_EOL;
		}

		$outstr .= "\t\t<tr class='title_row'>" . PHP_EOL;

		if ($format_ok) {
			$outstr .= "\t\t\t<td class='title'>" . PHP_EOL;
		} else {
			$outstr .= "\t\t\t<td class='title' style='text-align:" . $alignment[$report['alignment']] . ';font-size:' . $report['font_size'] . "pt;'>" . PHP_EOL;
		}

		$outstr .= "\t\t\t\t<h3>" . htmle($report['name']) . '</h3>' . PHP_EOL;
		$outstr .= "\t\t\t</td>" . PHP_EOL;
		$outstr .= "\t\t</tr>" . PHP_EOL;
		// this function should be called only at the appropriate targeted time when in batch mode
		// but for preview mode we can't use the targeted time
		// so let's use time()
		$time = time();
		// get config option for first-day-of-the-week
		$first_weekdayid = read_user_setting('first_weekdayid');

		// don't cache previews
		$_SESSION['custom'] = 'true';

		$column = 0;

		foreach ($reports_items as $item) {
			reports_log(__FUNCTION__ . ', item_id: ' . $item['id'] . ' local_graph_id: ' . $item['local_graph_id'], false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

			if ($item['item_type'] == REPORTS_ITEM_GRAPH) {
				if (is_graph_allowed($item['local_graph_id'], $report['user_id'])) {
					$timespan = [];
					// get start/end time-since-epoch for actual time (now()) and given current-session-timespan
					get_timespan($timespan, $time, $item['timespan'], $first_weekdayid);

					if ($column == 0) {
						$outstr .= "\t\t<tr class='image_row'>" . PHP_EOL;

						if ($format_ok) {
							$outstr .= "\t\t\t<td>" . PHP_EOL;
						} else {
							$outstr .= "\t\t\t<td style='text-align:" . $alignment[$item['align']] . ";'>" . PHP_EOL;
						}

						if ($format_ok) {
							$outstr .= "\t\t\t\t<table class='image_table'>" . PHP_EOL;
						} else {
							$outstr .= "\t\t\t\t<table>" . PHP_EOL;
						}

						$outstr .= "\t\t\t\t\t<tr>" . PHP_EOL;
					}

					if ($format_ok) {
						$outstr .= "\t\t\t\t\t\t<td class='image_column'>" . PHP_EOL;
					} else {
						$outstr .= "\t\t\t\t\t\t<td style='padding:5px;text-align:" . $alignment[$item['align']] . ";'>" . PHP_EOL;
					}

					$outstr .= "\t\t\t\t\t\t\t" . reports_graph_image($report, $item, $timespan, $output, $theme) . PHP_EOL;
					$outstr .= "\t\t\t\t\t\t</td>" . PHP_EOL;

					if ($report['graph_columns'] > 1) {
						$column = ($column + 1) % ($report['graph_columns']);
					}

					if ($column == 0) {
						$outstr .= "\t\t\t\t\t</tr>" . PHP_EOL;
						$outstr .= "\t\t\t\t</table>" . PHP_EOL;
						$outstr .= "\t\t\t</td>" . PHP_EOL;
						$outstr .= "\t\t</tr>" . PHP_EOL;
					}
				}
			} elseif ($item['item_type'] == REPORTS_ITEM_TEXT) {
				$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

				if ($format_ok) {
					$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
				} else {
					$outstr .= "\t\t\t<td style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;' class='text'>" . PHP_EOL;
				}

				$outstr .= "\t\t\t\t" . htmle($item['item_text']) . PHP_EOL;
				$outstr .= "\t\t\t</td>" . PHP_EOL;
				$outstr .= "\t\t</tr>" . PHP_EOL;

				// start a new section
				$column = 0;
			} elseif ($item['item_type'] == REPORTS_ITEM_HOST) {
				if (is_device_allowed($item['host_id'], $report['user_id'])) {
					$outstr .= reports_expand_device($report, $item, $item['host_id'], $output, $format_ok, $theme);
				}
			} elseif ($item['item_type'] == REPORTS_ITEM_TREE) {
				if (is_tree_allowed($item['tree_id'], $report['user_id'])) {
					if ($item['tree_cascade'] == 'on') {
						$outstr .= expand_branch($report, $item, $item['branch_id'], $output, $format_ok, $theme);
					} elseif (reports_tree_has_graphs($item['tree_id'], $item['branch_id'], $report['user_id'], $item['graph_name_regexp'])) {
						$outstr .= reports_expand_tree($report, $item, $item['branch_id'], $output, $format_ok, $theme, false);
					}
				}
			} else {
				$outstr .= '<tr><td><br><hr><br></td></tr>';
			}
		}

		$outstr .= "\t</table>" . PHP_EOL;

		if ($output == REPORTS_OUTPUT_EMAIL && $include_body) {
			$outstr .= '</body>';
		}
	}

	if (grv('style') == 'false') {
		$outstr = str_replace('report_table', 'cactiTable', $outstr);
		$outstr = str_replace('title_row', 'cactiTableTitleRow', $outstr);
		$outstr = str_replace('text_row', 'cactiTableTitleRow', $outstr);
		$outstr = str_replace('text', 'center', $outstr);
		$outstr = str_replace('title', 'center', $outstr);
		$outstr = str_replace('image_table', 'cactiTable', $outstr);
		$outstr = str_replace('image_row', 'tableRow', $outstr);
		$outstr = str_replace('image_column\'', 'image_column\' style=\'text-align:center;\'', $outstr);
		$outstr = str_replace('image_column"', 'image_column" style="text-align:center;"', $outstr);
		$outstr = str_replace('<table>', '<table class="cactiTable">', $outstr);
	}

	if ($format_ok) {
		if ($report_tag) {
			return str_replace('<REPORT>', $outstr, $format_data);
		} else {
			return $format_data . PHP_EOL . $outstr;
		}
	} else {
		return $outstr;
	}
}

function expand_branch(array &$report, array &$item, int $branch_id, int $output = REPORTS_OUTPUT_STDOUT, bool $format_ok = false, string $theme = 'modern') : string {
	$outstr = '';

	if (reports_tree_has_graphs($item['tree_id'], $branch_id, $report['user_id'], $item['graph_name_regexp'])) {
		$outstr .= reports_expand_tree($report, $item, $branch_id, $output, $format_ok, $theme, true);
	}

	$tree_branches = db_fetch_assoc_prepared('SELECT id
		FROM graph_tree_items
		WHERE parent = ?
		AND host_id = 0
		AND local_graph_id = 0
		AND graph_tree_id = ?
		ORDER BY position', [$branch_id, $item['tree_id']]);

	if (cacti_sizeof($tree_branches)) {
		foreach ($tree_branches as $branch) {
			$outstr .= expand_branch($report, $item, $branch['id'], $output, $format_ok, $theme);
		}
	}

	return $outstr;
}

/**
 * return html code for an embedded image
 *
 * @param array $report   Parameters for this report mail report
 * @param array $item     Current graph item
 * @param array $timespan Timespan
 * @param int   $output   Type of output
 * @param mixed $theme    The theme to render with
 *
 * @return string generated html
 */
function reports_graph_image($report, $item, $timespan, $output = REPORTS_OUTPUT_STDOUT, $theme = 'modern') {
	$out = '';

	if ($output == REPORTS_OUTPUT_STDOUT) {
		$out = "<img class='image' alt='' src='" . htmle(CACTI_PATH_URL . 'graph_image.php' .
			'?graph_width=' . $report['graph_width'] .
			'&graph_height=' . $report['graph_height'] .
			($report['thumbnails'] == 'on' ? '&graph_nolegend=true' : '') .
			'&local_graph_id=' . $item['local_graph_id'] .
			'&graph_start=' . $timespan['begin_now'] .
			'&graph_end=' . $timespan['end_now'] .
			'&graph_theme=' . $theme .
			'&image_format=png' .
			'&rra_id=0') . "'>";
	} else {
		$out = '<GRAPH:' . $item['local_graph_id'] . ':' . $item['timespan'] . '>';
	}

	if ($report['graph_linked'] == 'on') {
		if (!str_starts_with(read_config_option('base_url'), 'http')) {
			if (read_config_option('force_https') == 'on') {
				$prefix = 'https://';
			} else {
				$prefix = 'http://';
			}

			set_config_option('base_url', $prefix . read_config_option('base_url'));
		}

		$out = "<a href='" . htmle(read_config_option('base_url', true) . '/graph.php?action=view&local_graph_id=' . $item['local_graph_id'] . '&rra_id=0') . "'>" . $out . '</a>';
	}

	return $out . PHP_EOL;
}

/**
 * expand a device for including into report
 *
 * @param array $report    Parameters for this report mail report
 * @param array $item      Current graph item
 * @param int   $device_id The id of the host to include
 * @param int   $output    Type of output
 * @param bool  $format_ok Use css styling
 * @param mixed $theme     The theme to use for output
 *
 * @return string html
 */
function reports_expand_device(array &$report, array $item, int $device_id, int $output = REPORTS_OUTPUT_STDOUT, bool $format_ok = false, mixed $theme = 'modern') : string {
	global $alignment;

	include(CACTI_PATH_INCLUDE . '/global_arrays.php');
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');
	include_once(CACTI_PATH_LIBRARY . '/html_tree.php');
	include_once(CACTI_PATH_LIBRARY . '/html_utility.php');

	$time = time();

	// get config option for first-day-of-the-week
	$first_weekdayid = read_user_setting('first_weekdayid');

	$user = $report['user_id'];

	$timespan = [];

	// get start/end time-since-epoch for actual time (now()) and given current-session-timespan
	get_timespan($timespan, $time, $item['timespan'], $first_weekdayid);

	$outstr = '';

	$graphs = [];

	$sql_where       = '';
	$title_delimiter = '';
	$search_key      = '';
	$title           = '';

	$description = db_fetch_cell_prepared('SELECT h.description
		FROM host AS h
		WHERE h.id = ?',
		[$device_id]);

	if ($description != '') {
		$title           = $title_delimiter . __('Device:') . ' ' . htmle($description);
		$title_delimiter = ' > ';
	}

	if ($item['graph_template_id'] == -1) {
		$graph_templates = array_rekey(
			db_fetch_assoc_prepared('SELECT DISTINCT
				gt.id, gt.name
				FROM graph_local AS gl
				INNER JOIN graph_templates AS gt
				ON gt.id=gl.graph_template_id
				INNER JOIN graph_templates_graph AS gtg
				ON gtg.local_graph_id=gl.id
				WHERE gl.host_id = ?
				ORDER BY gt.name',
				[$device_id]),
			'id', 'name'
		);

		// for graphs without a template
		$graph_templates[0] = __('(No Graph Template)');
	} else {
		$graph_templates = array_rekey(
			db_fetch_assoc_prepared('SELECT DISTINCT
				gt.id, gt.name
				FROM graph_templates AS gt
				WHERE id = ?
				ORDER BY gt.name',
				[$item['graph_template_id']]),
			'id', 'name'
		);
	}

	if (cacti_sizeof($graph_templates)) {
		foreach ($graph_templates as $id => $name) {
			// the (No Graph Template) group is not a template; each of its graphs is checked below
			if ($id != 0 && !is_graph_template_allowed($id, $user)) {
				unset($graph_templates[$id]);
			}
		}
	}

	$outgraphs = [];

	if ($item['graph_name_regexp'] != '') {
		$sql_where = ' AND title_cache REGEXP ' . db_qstr($item['graph_name_regexp']);
	}

	if (cacti_sizeof($graph_templates)) {
		foreach ($graph_templates as $id => $name) {
			$graphs = db_fetch_assoc_prepared("SELECT
				gtg.local_graph_id, gtg.title_cache
				FROM graph_local AS gl
				INNER JOIN graph_templates_graph AS gtg
				ON gtg.local_graph_id=gl.id
				WHERE gl.graph_template_id = ?
				AND gl.host_id = ?
				$sql_where
				ORDER BY gtg.title_cache",
				[$id, $device_id]);

			if (cacti_sizeof($graphs)) {
				foreach ($graphs as $key => $graph) {
					if (!is_graph_allowed($graph['local_graph_id'], $user)) {
						unset($graphs[$key]);
					}
				}
			}

			$outgraphs = array_merge($outgraphs, $graphs);
		}

		if (cacti_sizeof($outgraphs)) {
			// let's sort the graphs naturally
			usort($outgraphs, 'necturally_sort_graphs');

			// start graph display
			if ($title != '') {
				$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

				if ($format_ok) {
					$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
				} else {
					$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . PHP_EOL;
				}

				$outstr .= "\t\t\t\t<h3>$title</h3>" . PHP_EOL;
				$outstr .= "\t\t\t</td>" . PHP_EOL;
				$outstr .= "\t\t</tr>" . PHP_EOL;
			}

			$outstr .= reports_graph_area($outgraphs, $report, $item, $timespan, $output, $format_ok, $theme);
		}
	}

	return $outstr;
}

/**
 * expand a tree for including into report
 *
 * @param array $report    Parameters for this report mail report
 * @param array $item      Current graph item
 * @param int   $parent    The tree parent
 * @param int   $output    The type of output
 * @param bool  $format_ok Use css styling
 * @param bool  $nested    Nested tree?
 *
 * @return string html
 */
function reports_expand_tree(array &$report, array $item, int $parent, int $output, bool $format_ok, string $theme = 'modern', bool $nested = false) : string {
	global $alignment;

	include(CACTI_PATH_INCLUDE . '/global_arrays.php');
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');
	include_once(CACTI_PATH_LIBRARY . '/html_tree.php');
	include_once(CACTI_PATH_LIBRARY . '/html_utility.php');

	$tree_id = $item['tree_id'];
	$leaf_id = $item['branch_id'];

	$time = time();
	// get config option for first-day-of-the-week
	$first_weekdayid = read_user_setting('first_weekdayid');

	$user = $report['user_id'];

	$timespan = [];

	// get start/end time-since-epoch for actual time (now()) and given current-session-timespan
	get_timespan($timespan, $time, $item['timespan'], $first_weekdayid);

	if (empty($tree_id)) {
		return '';
	}

	$device_id = db_fetch_cell_prepared('SELECT host_id
		FROM graph_tree_items
		WHERE id = ?
		AND graph_tree_id = ?',
		[$parent, $tree_id]);

	$outstr = '';

	if ($device_id == 0) {
		$leaves = db_fetch_assoc_prepared('SELECT *
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND parent = ?
			ORDER BY position',
			[$tree_id, $parent]);
	} elseif (is_device_allowed($device_id, $user)) {
		$leaves = db_fetch_assoc_prepared('SELECT *
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND id = ?
			ORDER BY position',
			[$tree_id, $parent]);
	} else {
		$leaves = [];
	}

	$nested_graphs = [];
	$nested_title  = '';

	if (cacti_sizeof($leaves)) {
		foreach ($leaves as $leaf) {
			$sql_where       = '';
			$title           = '';
			$title_delimiter = '';
			$search_key      = '';
			$host_name       = '';
			$graph_name      = '';
			$leaf_id         = $leaf['id'];

			if (!empty($leaf_id)) {
				if ($leaf['local_graph_id'] == 0 && $leaf['host_id'] == 0) {
					$leaf_type = 'header';
				} elseif ($leaf['host_id'] > 0) {
					$leaf_type = 'host';
				} else {
					$leaf_type = 'graph';
				}
			} else {
				$leaf_type = 'header';
			}

			// get information for the headers
			$tree_name = db_fetch_cell_prepared('SELECT name
				FROM graph_tree
				WHERE id = ?',
				[$tree_id]);

			if (!empty($parent)) {
				$leaf_name = db_fetch_cell_prepared('SELECT title
					FROM graph_tree_items
					WHERE id = ?',
					[$parent]);
			}

			if (!empty($leaf_id)) {
				$host_name = db_fetch_cell_prepared('SELECT h.description
					FROM graph_tree_items AS gti
					INNER JOIN host AS h
					ON h.id = gti.host_id
					WHERE gti.id = ?',
					[$leaf_id]);
			}

			if ($leaf_type == 'graph') {
				$graph_name = db_fetch_cell_prepared('SELECT
					gtg.title_cache AS title
					FROM graph_templates_graph AS gtg
					WHERE gtg.local_graph_id = ?',
					[$leaf['local_graph_id']]);
			}

			if (!empty($tree_name) && empty($leaf_name) && empty($host_name)) {
				$title           = $title_delimiter . __('Tree:') . ' ' . htmle($tree_name);
				$title_delimiter = ' > ';
			}

			if (!empty($leaf_name)) {
				$title .= $title_delimiter . ' ' . htmle($leaf_name);
				$title_delimiter = ' > ';
			}

			if (!empty($host_name)) {
				$title .= $title_delimiter . ' ' . htmle($host_name);
				$title_delimiter = ' > ';
			}

			if (!empty($graph_name) && !$nested) {
				$title .= $title_delimiter . ' ' . htmle($graph_name);
				$title_delimiter = ' > ';
			}

			if ($item['graph_name_regexp'] != '') {
				$sql_where .= ' AND title_cache REGEXP ' . db_qstr($item['graph_name_regexp']);
			}

			if ($leaf_type == 'header' && $nested) {
				$mygraphs = [];

				$graphs = db_fetch_assoc_prepared("SELECT DISTINCT
					gti.local_graph_id, gtg.title_cache
					FROM graph_tree_items AS gti
					INNER JOIN graph_local AS gl
					ON gl.id=gti.local_graph_id
					INNER JOIN graph_templates_graph AS gtg
					ON gtg.local_graph_id=gl.id
					WHERE gti.graph_tree_id = ?
					AND gti.parent = ?
					AND gti.local_graph_id>0
					$sql_where
					ORDER BY gti.position", [$tree_id, $parent]);

				foreach ($graphs as $graph) {
					if (is_graph_allowed($graph['local_graph_id'], $user)) {
						$mygraphs[$graph['local_graph_id']] = $graph;
					}
				}

				if (cacti_sizeof($mygraphs)) {
					// start graph display
					if ($title != '') {
						$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

						if ($format_ok) {
							$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
						} else {
							$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . PHP_EOL;
						}
						$outstr .= "\t\t\t\t<h3>$title</h3>" . PHP_EOL;
						$outstr .= "\t\t\t</td>" . PHP_EOL;
						$outstr .= "\t\t</tr>" . PHP_EOL;
					}

					$outstr .= reports_graph_area($mygraphs, $report, $item, $timespan, $output, $format_ok, $theme);
				}
			} elseif ($leaf_type == 'graph' && $nested) {
				$gr_where = '';

				if ($item['graph_name_regexp'] != '') {
					$gr_where .= ' AND title_cache REGEXP ' . db_qstr($item['graph_name_regexp']);
				}

				$graph = db_fetch_row_prepared('SELECT local_graph_id, title_cache
					FROM graph_templates_graph
					WHERE local_graph_id = ?' . $gr_where, [$leaf['local_graph_id']]);

				if (cacti_sizeof($graph)) {
					if (is_graph_allowed($graph['local_graph_id'], $user)) {
						$nested_graphs[$graph['local_graph_id']] = $graph;
						$nested_title                            = $title;
					}
				}
			} elseif ($leaf_type == 'graph') {
				$gr_where = '';

				if ($item['graph_name_regexp'] != '') {
					$gr_where .= ' AND title_cache REGEXP ' . db_qstr($item['graph_name_regexp']);
				}

				$graph = db_fetch_cell_prepared('SELECT count(*)
					FROM graph_templates_graph
					WHERE local_graph_id = ?' . $gr_where, [$leaf['local_graph_id']]);

				// start graph display
				if ($graph > 0) {
					if ($title != '') {
						$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

						if ($format_ok) {
							$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
						} else {
							$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . PHP_EOL;
						}
						$outstr .= "\t\t\t\t<h3>$title</h3>" . PHP_EOL;
						$outstr .= "\t\t\t</td>" . PHP_EOL;
						$outstr .= "\t\t</tr>" . PHP_EOL;
					}
				}

				$graph_list = [['local_graph_id' => $leaf['local_graph_id'], 'title_cache' => $graph_name]];

				$outstr .= reports_graph_area($graph_list, $report, $item, $timespan, $output, $format_ok, $theme);
			} elseif ($leaf_type == 'host') {
				if ($item['tree_cascade'] == 'on') {
					// graph template grouping
					if ($leaf['host_grouping_type'] == HOST_GROUPING_GRAPH_TEMPLATE) {
						$graph_templates = array_rekey(
							db_fetch_assoc_prepared('SELECT DISTINCT
								gt.id, gt.name
								FROM graph_local AS gl
								INNER JOIN graph_templates AS gt
								ON gt.id=gl.graph_template_id
								INNER JOIN graph_templates_graph AS gtg
								ON gtg.local_graph_id=gl.id
								WHERE gl.host_id = ?
								ORDER BY gt.name',
								[$leaf['host_id']]),
							'id', 'name'
						);

						// for graphs without a template
						$graph_templates[0] = __('(No Graph Template)');

						if (cacti_sizeof($graph_templates)) {
							foreach ($graph_templates as $id => $name) {
								// the (No Graph Template) group is not a template; each of its graphs is checked below
								if ($id != 0 && !is_graph_template_allowed($id, $user)) {
									unset($graph_templates[$id]);
								}
							}
						}

						$outgraphs = [];

						if (cacti_sizeof($graph_templates)) {
							foreach ($graph_templates as $id => $name) {
								$graphs = db_fetch_assoc_prepared("SELECT
									gtg.local_graph_id, gtg.title_cache
									FROM graph_local AS gl
									INNER JOIN graph_templates_graph AS gtg
									ON gtg.local_graph_id=gl.id
									WHERE gl.graph_template_id = ?
									AND gl.host_id = ?
									$sql_where
									ORDER BY gtg.title_cache", [$id, $leaf['host_id']]);

								if (cacti_sizeof($graphs)) {
									foreach ($graphs as $key => $graph) {
										if (!is_graph_allowed($graph['local_graph_id'], $user)) {
											unset($graphs[$key]);
										}
									}
								}

								$outgraphs = array_merge($outgraphs, $graphs);
							}

							if (cacti_sizeof($outgraphs)) {
								// let's sort the graphs naturally
								usort($outgraphs, 'necturally_sort_graphs');

								// start graph display
								if ($title != '') {
									$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

									if ($format_ok) {
										$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
									} else {
										$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . PHP_EOL;
									}

									$outstr .= "\t\t\t\t<h3>$title</h3>" . PHP_EOL;
									$outstr .= "\t\t\t</td>" . PHP_EOL;
									$outstr .= "\t\t</tr>" . PHP_EOL;
								}

								$outstr .= reports_graph_area($outgraphs, $report, $item, $timespan, $output, $format_ok, $theme);
							}
						}
					} elseif ($leaf['host_grouping_type'] == HOST_GROUPING_DATA_QUERY_INDEX) {
						// data query index grouping
						$data_queries = db_fetch_assoc_prepared('SELECT DISTINCT
							sq.id, sq.name
							FROM graph_local AS gl
							INNER JOIN snmp_query AS sq
							ON gl.snmp_query_id=sq.id
							WHERE gl.host_id = ?
							ORDER BY sq.name',
							[$leaf['host_id']]);

						// for graphs without a data query
						if (empty($data_query_id)) {
							array_push($data_queries,
								[
									'id'   => '0',
									'name' => __('(Non Query Based)')
								]
							);
						}

						$i = 0;

						if (cacti_sizeof($data_queries)) {
							foreach ($data_queries as $data_query) {
								$snmp_index_to_graph = [];

								// fetch a list of field names that are sorted by the preferred sort field
								$sort_field_data = get_formatted_data_query_indexes($leaf['host_id'], $data_query['id']);

								// grab a list of all graphs for this host/data query combination
								$graphs = db_fetch_assoc_prepared("SELECT
									gtg.title_cache, gtg.local_graph_id, gl.snmp_index
									FROM graph_local AS gl
									INNER JOIN graph_templates_graph AS gtg
									ON gl.id=gtg.local_graph_id
									WHERE gl.snmp_query_id = ?
									AND gl.host_id = ?
									$sql_where
									ORDER BY gtg.title_cache", [$data_query['id'], $leaf['host_id']]);

								if (cacti_sizeof($graphs)) {
									foreach ($graphs as $key => $graph) {
										if (!is_graph_allowed($graph['local_graph_id'], $user)) {
											unset($graphs[$key]);
										}
									}
								}

								// re-key the results on data query index
								if (cacti_sizeof($graphs)) {
									if ($i == 0) {
										// start graph display
										if ($title != '') {
											$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

											if ($format_ok) {
												$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
											} else {
												$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . PHP_EOL;
											}
											$outstr .= "\t\t\t\t<h3>$title</h3>" . PHP_EOL;
											$outstr .= "\t\t\t</td>" . PHP_EOL;
											$outstr .= "\t\t</tr>" . PHP_EOL;
										}
									}
									$i++;

									$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

									if ($format_ok) {
										$outstr .= "\t\t\t<td class='text'>" . __('Data Query:') . ' ' . htmle($data_query['name']) . PHP_EOL;
										$outstr .= "\t\t\t</td>" . PHP_EOL;
										$outstr .= "\t\t</tr>" . PHP_EOL;
									} else {
										$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . __('Data Query:') . ' ' . htmle($data_query['name']) . PHP_EOL;
										$outstr .= "\t\t\t</td>" . PHP_EOL;
										$outstr .= "\t\t</tr>" . PHP_EOL;
									}

									// let's sort the graphs naturally
									usort($graphs, 'necturally_sort_graphs');

									foreach ($graphs as $graph) {
										$snmp_index_to_graph[$graph['snmp_index']][$graph['local_graph_id']] = $graph['title_cache'];
									}
								}

								// using the sorted data as they key; grab each snmp index from the master list
								$graph_list = [];

								foreach ($sort_field_data as $snmp_index => $sort_field_value) {
									// render each graph for the current data query index
									if (isset($snmp_index_to_graph[$snmp_index])) {
										foreach ($snmp_index_to_graph[$snmp_index] as $local_graph_id => $graph_title) {
											// reformat the array so it's compatible with the html_graph* area functions
											array_push($graph_list, ['local_graph_id' => $local_graph_id, 'title_cache' => $graph_title]);
										}
									}
								}

								if (cacti_sizeof($graph_list)) {
									$outstr .= reports_graph_area($graph_list, $report, $item, $timespan, $output, $format_ok, $theme);
								}
							}
						}
					}
				} else {
					$graphs = db_fetch_assoc_prepared("SELECT
						gtg.local_graph_id, gtg.title_cache
						FROM graph_local AS gl
						INNER JOIN graph_templates_graph AS gtg
						ON gtg.local_graph_id=gl.id
						WHERE gl.host_id = ?
						$sql_where
						ORDER BY gtg.title_cache", [$leaf['host_id']]);

					if (cacti_sizeof($graphs)) {
						foreach ($graphs as $key => $graph) {
							if (!is_graph_allowed($graph['local_graph_id'], $user)) {
								unset($graphs[$key]);
							}
						}
					}

					if (cacti_sizeof($graphs)) {
						// start graph display
						if ($title != '') {
							$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

							if ($format_ok) {
								$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
							} else {
								$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . PHP_EOL;
							}
							$outstr .= "\t\t\t\t<h3>$title</h3>" . PHP_EOL;
							$outstr .= "\t\t\t</td>" . PHP_EOL;
							$outstr .= "\t\t</tr>" . PHP_EOL;
						}

						$outstr .= reports_graph_area($graphs, $report, $item, $timespan, $output, $format_ok, $theme);
					}
				}
			}
		}

		if (cacti_sizeof($nested_graphs)) {
			// start graph display
			if ($nested_title != '') {
				$outstr .= "\t\t<tr class='text_row'>" . PHP_EOL;

				if ($format_ok) {
					$outstr .= "\t\t\t<td class='text'>" . PHP_EOL;
				} else {
					$outstr .= "\t\t\t<td class='text' style='text-align:" . $alignment[$item['align']] . ';font-size: ' . $item['font_size'] . "pt;'>" . PHP_EOL;
				}
				$outstr .= "\t\t\t\t<h3>$nested_title</h3>" . PHP_EOL;
				$outstr .= "\t\t\t</td>" . PHP_EOL;
				$outstr .= "\t\t</tr>" . PHP_EOL;
			}

			$outstr .= reports_graph_area($nested_graphs, $report, $item, $timespan, $output, $format_ok, $theme);
		}
	}

	return $outstr;
}

/**
 * natural sort function
 *
 * @param mixed $a The first string for sort
 * @param mixed $b The second string for sort
 *
 * @return int The case comparison
 */
function necturally_sort_graphs(mixed $a, mixed $b) : int {
	return strnatcasecmp($a['title_cache'], $b['title_cache']);
}

/**
 * draw graph area
 *
 * @param array  $graphs    Array of graphs
 * @param array  $report    Report parameters
 * @param array  $item      Current item
 * @param array  $timespan  Requested timespan
 * @param int    $output    Type of output
 * @param bool   $format_ok Use css styling
 * @param string $theme     The output format to use
 *
 * @return string
 */
function reports_graph_area(array $graphs, array &$report, array $item, array $timespan, int $output, bool $format_ok, string $theme = 'modern') : string {
	global $alignment;

	$outstr = '';
	$column = 0;

	if (cacti_sizeof($graphs)) {
		foreach ($graphs as $graph) {
			$item['local_graph_id'] = $graph['local_graph_id'];

			if ($column == 0) {
				$outstr .= "\t\t<tr class='image_row'>" . PHP_EOL;

				if ($format_ok) {
					$outstr .= "\t\t\t<td>" . PHP_EOL;
					$outstr .= "\t\t\t\t<table>" . PHP_EOL;
				} else {
					$outstr .= "\t\t\t<td style='text-align:" . $alignment[$item['align']] . ";'>" . PHP_EOL;
					$outstr .= "\t\t\t\t<table style='width:100%;'>" . PHP_EOL;
				}

				$outstr .= "\t\t\t\t\t<tr>" . PHP_EOL;
			}

			if ($format_ok) {
				$outstr .= "\t\t\t\t\t\t<td class='image_column'>" . PHP_EOL;
			} else {
				$outstr .= "\t\t\t\t\t\t<td style='padding:5px;text-align='" . $alignment[$item['align']] . ";'>" . PHP_EOL;
			}

			$outstr .= "\t\t\t\t\t\t\t" . reports_graph_image($report, $item, $timespan, $output, $theme) . PHP_EOL;
			$outstr .= "\t\t\t\t\t\t</td>" . PHP_EOL;

			if ($report['graph_columns'] > 1) {
				if (($column + 1) % $report['graph_columns'] == 0) {
					$column = 0;
				} else {
					$column++;
				}
			}

			if ($column == 0) {
				$outstr .= "\t\t\t\t\t</tr>" . PHP_EOL;
				$outstr .= "\t\t\t\t</table>" . PHP_EOL;
				$outstr .= "\t\t\t</td>" . PHP_EOL;
				$outstr .= "\t\t</tr>" . PHP_EOL;
			}
		}
	}

	if ($column > 0) {
		$outstr .= "\t\t\t\t\t</tr>" . PHP_EOL;
		$outstr .= "\t\t\t\t</table>" . PHP_EOL;
		$outstr .= "\t\t\t</td>" . PHP_EOL;
		$outstr .= "\t\t</tr>" . PHP_EOL;
	}

	return $outstr;
}

/**
 * convert png images stream to jpeg using php-gd
 *
 * @param string $png_data The png image as a stream
 *
 * @return string The jpeg image as a stream
 */
function png2jpeg(string $png_data) : string {
	$ImageData = '';

	if ($png_data != '') {
		// Decode the in-memory graph directly.  A predictable temporary file
		// can collide with concurrent reports and is vulnerable to symlink races.
		// Only accept real PNG data here; imagecreatefromstring() would also
		// happily decode a JPEG/GIF/WebP payload if GD supports it, and the
		// fallback image below is meant to run for anything that isn't PNG.
		$im = false;

		if (substr($png_data, 0, 8) === "\x89PNG\r\n\x1a\n") {
			$im = imagecreatefromstring($png_data);
		}

		if (!$im) {								// check for errors
			$im  = imagecreate(150, 30);		// create an empty image
			$bgc = imagecolorallocate($im, 255, 255, 255);
			$tc  = imagecolorallocate($im, 0, 0, 0);
			imagefilledrectangle($im, 0, 0, 150, 30, $bgc);
			// print error message
			imagestring($im, 1, 5, 5, 'Error while decoding PNG data', $tc);
		}

		ob_start(); // start a new output buffer to capture jpeg image stream
		imagejpeg($im);	// output to buffer
		$ImageData = ob_get_contents(); // fetch image from buffer

		ob_end_clean(); // stop this output buffer
	}

	return $ImageData;
}

/**
 * convert png images stream to gif using php-gd
 *
 * @param string $png_data The png image as a stream
 *
 * @return string The gif image as a stream
 */
function png2gif(string $png_data) : string {
	$ImageData = '';

	if ($png_data != '') {
		// Decode the in-memory graph directly.  A predictable temporary file
		// can collide with concurrent reports and is vulnerable to symlink races.
		// Only accept real PNG data here; imagecreatefromstring() would also
		// happily decode a JPEG/GIF/WebP payload if GD supports it, and the
		// fallback image below is meant to run for anything that isn't PNG.
		$im = false;

		if (substr($png_data, 0, 8) === "\x89PNG\r\n\x1a\n") {
			$im = imagecreatefromstring($png_data);
		}

		if (!$im) {								// check for errors
			$im  = imagecreate(150, 30);		// create an empty image
			$bgc = imagecolorallocate($im, 255, 255, 255);
			$tc  = imagecolorallocate($im, 0, 0, 0);
			imagefilledrectangle($im, 0, 0, 150, 30, $bgc);
			// print error message
			imagestring($im, 1, 5, 5, 'Error while decoding PNG data', $tc);
		}

		ob_start(); // start a new output buffer to capture gif image stream
		imagegif($im);	// output to buffer
		$ImageData = ob_get_contents(); // fetch image from buffer

		ob_end_clean(); // stop this output buffer
	}

	return $ImageData;
}

/**
 * get available format files for cacti reporting
 *
 * @return array Available format files
 */
function reports_get_format_files() : array {
	$formats = [];
	$files   = [];
	$dir     = CACTI_PATH_FORMATS . '';

	if (is_dir($dir)) {
		if (function_exists('scandir')) {
			$files = scandir($dir);
		} elseif ($dh = opendir($dir)) {
			while (($file = readdir($dh)) !== false) {
				$files[] = $file;
			}

			closedir($dh);
		}

		if (cacti_sizeof($files)) {
			foreach ($files as $file) {
				if (substr_count($file, '.format')) {
					$contents = file($dir . '/' . $file);

					if (cacti_sizeof($contents)) {
						foreach (($contents ?: []) as $line) {
							$line = trim($line);

							if (substr_count($line, 'Description:') && str_starts_with($line, '#')) {
								$arr            = explode(':', $line);
								$formats[$file] = trim($arr[1]) . ' (' . $file . ')';
							}
						}
					}
				}
			}
		}
	}

	return $formats;
}

/**
 * define the reports code that will be processed at the end of each polling event
 */
function reports_poller_bottom() : void {
	include_once(CACTI_PATH_LIBRARY . '/poller.php');

	$command_string = read_config_option('path_php_binary');
	$extra_args     = '-q ' . CACTI_PATH_BASE . '/poller_reports.php';
	exec_background($command_string, $extra_args);
}

/**
 * Setup the new dropdown action for Graph Management
 *
 * @param array $action Actions to be performed from dropdown
 */
function reports_graphs_action_array(array $action) : array {
	$action['reports'] = __('Add to Report');

	return $action;
}

/**
 * reports_graphs_action_prepare - perform reports_graph prepare action
 *
 * @param array $save
 *                    drp_action:  selected action from dropdown
 *                    graph_array: graphs titles selected from graph management's list
 *                    graph_list:  graphs selected from graph management's list
 *
 * @return mixed $save
 */
function reports_graphs_action_prepare(array $save) : mixed {
	global $graph_timespans, $alignment;

	if ($save['drp_action'] == 'reports') { // report
		print "<tr>
			<td class='textArea'>
				<p>" . __('Choose the Report to associate these graphs with.  The defaults for alignment will be used for each graph in the list below.') . '</p>
				<p>' . $save['graph_list'] . '</p>
				<p>' . __('Report:') . '<br>';

		form_dropdown('reports_id', db_fetch_assoc_prepared('SELECT reports.id, reports.name
					FROM reports
					WHERE user_id = ?
					ORDER by name',
			[$_SESSION[SESS_USER_ID]]), 'name', 'id', '', '', '0');

		print '<br><p>' . __('Graph Timespan:') . '<br>';
		form_dropdown('timespan', $graph_timespans, '', '', '0', '', '', '');

		print '<br><p>' . __('Graph Alignment:') . '<br>';
		form_dropdown('alignment', $alignment, '', '', '0', '', '', '');

		print '</p>
			</td>
		</tr>';

		return false;
	} else {
		return $save;
	}
}

/**
 * reports_graphs_action_execute - perform reports_graph execute action
 *
 * @param string $action Action to be performed
 *
 * @return string $action
 */
function reports_graphs_action_execute(string $action) : string {
	if ($action == 'reports') { // report
		$message = '';

		// loop through each of the graph_items selected on the previous page for skipped items
		if (isrv('selected_items')) {
			$selected_items = sanitize_unserialize_selected_items(gnrv('selected_items'));

			if ($selected_items != false) {
				$reports_id      = gfrv('reports_id');

				input_validate_input_number($reports_id, 'reports_id');
				gfrv('timespan');
				gfrv('alignment');

				$report = db_fetch_row_prepared('SELECT *
					FROM reports
					WHERE id = ?',
					[$reports_id]);

				foreach ($selected_items as $local_graph_id) {
					// see if the graph is already added
					$exists = db_fetch_cell_prepared('SELECT id
						FROM reports_items
						WHERE local_graph_id = ?
						AND report_id = ?
						AND timespan = ?',
						[$local_graph_id, $reports_id, gnrv('timespan')]);

					if (!$exists) {
						$sequence = db_fetch_cell_prepared('SELECT MAX(sequence)
							FROM reports_items
							WHERE report_id = ?',
							[$reports_id]);

						$sequence++;

						$graph_data = db_fetch_row_prepared('SELECT *
							FROM graph_local
							WHERE id = ?',
							[$local_graph_id]);

						if ($graph_data['host_id']) {
							$host_template = db_fetch_cell_prepared('SELECT host_template_id
								FROM host
								WHERE id = ?',
								[$graph_data['host_id']]);
						} else {
							$host_template = 0;
						}

						$save['id']                = 0;
						$save['report_id']         = $reports_id;
						$save['item_type']         = REPORTS_ITEM_GRAPH;
						$save['tree_id']           = 0;
						$save['branch_id']         = 0;
						$save['tree_cascade']      = '';
						$save['graph_name_regexp'] = '';
						$save['host_template_id']  = $host_template;
						$save['host_id']           = $graph_data['host_id'];
						$save['graph_template_id'] = $graph_data['graph_template_id'];
						$save['local_graph_id']    = $local_graph_id;
						$save['timespan']          = gnrv('timespan');
						$save['align']             = gnrv('alignment');
						$save['item_text']         = '';
						$save['font_size']         = $report['font_size'];
						$save['sequence']          = $sequence;

						$id = sql_save($save, 'reports_items');

						if ($id) {
							$message .= __('Created Report Graph Item \'<i>%s</i>\'', html_escape(get_graph_title($local_graph_id))) . '<br>';
						} else {
							$message .= __('Failed Adding Report Graph Item \'<i>%s</i>\' Already Exists', html_escape(get_graph_title($local_graph_id))) . '<br>';
						}
					} else {
						$message .= __('Skipped Report Graph Item \'<i>%s</i>\' Already Exists', html_escape(get_graph_title($local_graph_id))) . '<br>';
					}
				}
			}
		}

		if ($message != '') {
			raise_message_html('report_send', $message, MESSAGE_LEVEL_INFO);
		}
	}

	return $action;
}

/**
 * reports_log_and_notify - This function will perform the notification functions for Cacti reports.
 * It is being written to have a common platform to send notifications which can broaden to use
 * mechanisms outside of Email.  We are designing it first to work with existing plugins and core
 * cacti functionality and will extend it from there are required.
 *
 * The parameters include:
 *
 * @param int    $id          The report queue unique id number.
 * @param int    $start_time  The time that the report process started for logging
 * @param string $report_type The output type of the report.  To be used by the plugin for re-rendering
 * @param string $source      The plugin defined report source name.  For example: 'reports', 'reportit', 'flowview'
 * @param int    $source_id   The id as it is known to the source
 * @param string $subject     The notification subject
 * @param mixed  $raw_data    Data required to reproduce the report output at a future date
 * @param string $oput_raw    The Raw HTML output without CSS
 * @param string $oput_html   The Report Output with CSS
 * @param string $oput_text   The text output if any
 * @param array  $attachments The attachments required to reproduce the report
 * @param mixed  $headers     Any report specific Email headers
 *
 * @return void
 */
function reports_log_and_notify(int $id, int $start_time, string $report_type, string $source, int $source_id, string $subject,
	mixed &$raw_data, string &$oput_raw, string &$oput_html, string &$oput_text, array $attachments = [], mixed $headers = false) : void {
	$report = db_fetch_row_prepared('SELECT *
		FROM reports_queued
		WHERE id = ?',
		[$id]);

	if ($oput_text == null) {
		$oput_text = '';
	}

	$fromemail = read_config_option('settings_from_email');

	if ($fromemail == '') {
		$fromemail = 'cacti@cacti.net';
	}

	$fromname = read_config_option('settings_from_name');

	if ($fromname == '') {
		$fromname = __('Cacti %s', ucfirst($source));
	}

	$from['email'] = $fromemail;
	$from['name']  = $fromname;

	if (is_array($report) && cacti_sizeof($report)) {
		if ($report['notification'] != '') {
			$notifications = json_decode($report['notification'], true);

			if (!is_array($notifications)) {
				cacti_log(sprintf("WARNING: Report '%s' has an invalid notification payload; notifications were skipped", $report['name']), false, 'REPORTS');
				$notifications = [];
			}

			foreach ($notifications as $type => $data) {
				if (!is_array($data)) {
					cacti_log(sprintf("WARNING: Report '%s' has invalid notification data for type '%s'; notification was skipped", $report['name'], $type), false, 'REPORTS');

					continue;
				}

				switch($type) {
					case 'email':
						if (!isset($data['to_email'])) {
							cacti_log(sprintf("WARNING: Email Report '%s' not sent!  Missing 'to_email' attribute in request", $report['name']), false, 'REPORTS');

							break;
						} else {
							$to_emails = $data['to_email'];
						}

						if (isset($data['cc_email'])) {
							$cc_emails = $data['cc_email'];
						} else {
							$cc_emails = '';
						}

						if (isset($data['bcc_email'])) {
							$bcc_emails = $data['bcc_email'];
						} else {
							$bcc_emails = '';
						}

						if (isset($data['reply_to'])) {
							$reply_to = $data['reply_to'];
						} else {
							$reply_to = '';
						}

						if (isset($data['from']) && ((is_array($data['from']) && cacti_sizeof($data['from'])) || $data['from'] != '')) {
							$from = $data['from'];
						}

						mailer($from, $to_emails, $cc_emails, $bcc_emails, $reply_to, $subject, $oput_html, $oput_text, $attachments, $headers);

						break;
					case 'notification_list':
						if (!isset($data['id'])) {
							cacti_log(sprintf("WARNING: Email Report '%s' not sent!  Missing notification list 'id' attribute in request", $report['name']), false, 'REPORTS');

							break;
						} else {
							if (isset($data['from']) && ((is_array($data['from']) && cacti_sizeof($data['from'])) || $data['from'] != '')) {
								$from = $data['from'];
							}

							$list = db_fetch_row_prepared('SELECT *
								FROM plugin_notification_lists
								WHERE id = ?',
								[$data['id']]);

							if (is_array($list) && cacti_sizeof($list)) {
								$report_tag  = false;
								$theme       = 'modern';
								$output_html = '';
								$format      = $list['format_file'] != '' ? $list['format_file'] : 'default';

								$format_ok = reports_load_format_file($format, $output_html, $report_tag, $theme);

								if ($format_ok) {
									if ($report_tag) {
										$oput_html = str_replace('<REPORT>', $oput_html, $output_html);
									} else {
										$oput_html = $output_html . PHP_EOL . $oput_html;
									}
								}

								$to_emails  = $list['emails'];
								$cc_emails  = $list['cc_emails'] ?? '';
								$bcc_emails = $list['bcc_emails'];
								$reply_to   = $list['reply_to'] ?? '';

								if (isset($data['reply_to']) && $reply_to == '') {
									$reply_to = $data['reply_to'];
								} else {
									$reply_to = '';
								}

								mailer($from, $to_emails, $cc_emails, $bcc_emails, $reply_to, $subject, $oput_html, $oput_text, $attachments, $headers);
							} else {
								cacti_log(sprintf("WARNING: Email Report '%s' not sent!  Unable to locate notification list '%s'", $report['name'], $id), false, 'REPORTS');
							}
						}

						break;
					default:
						cacti_log(sprintf("WARNING: Email Report '%s' not sent!  Unknown notification type '%s' attribute in request", $report['name'], $type), false, 'REPORTS');

						break;
				}
			}
		}

		// prepare attachments for storage
		if (cacti_sizeof($attachments)) {
			foreach ($attachments as $index => $a) {
				if ($a['inline'] == 'attachment') {
					if (file_exists($a['attachment'])) {
						$attachments[$index]['attachment'] = file_get_contents($a['attachment']);
						$attachments[$index]['inline']     = 'inline';
					}
				}
			}
		}

		$end_time = microtime(true);

		$save = [];

		$save['id']                 = 0;
		$save['name']               = $report['name'];
		$save['source']             = $source;
		$save['source_id']          = $source_id;
		$save['report_output_type'] = $report_type;
		$save['report_raw_data']    = json_encode($raw_data);
		$save['report_raw_output']  = $oput_raw;
		$save['report_html_output'] = $oput_html;
		$save['report_txt_output']  = $oput_text;
		$save['report_attachments'] = base64_encode((string) json_encode($attachments));
		$save['send_type']          = $report['request_type'];
		$save['send_time']          = date('Y-m-d H:i:s');
		$save['run_time']           = $end_time - $start_time;
		$save['sent_by']            = $report['requested_by'];
		$save['sent_id']            = $report['requested_id'];
		$save['notification']       = $report['notification'];

		sql_save($save, 'reports_log');
	}
}

function reports_queue(string $name, int $request_type, string $source, int $source_id, string $command, array $notification) : mixed {
	if (isset($_SESSION['sess_user_id'])) {
		$requested_id = $_SESSION['sess_user_id'];
		$requested_by = db_fetch_cell_prepared('SELECT username
			FROM user_auth
			WHERE id = ?',
			[$requested_id]);

		if ($requested_by == '') {
			$requested_by = 'unknown';
		}
	} else {
		$requested_id = -1;
		$requested_by = 'system';
	}

	$save = [];

	$save['id']             = 0;
	$save['name']           = $name;
	$save['request_type']   = $request_type;
	$save['source']         = $source;
	$save['source_id']      = $source_id;
	$save['status']         = 'pending';
	$save['run_command']    = $command;
	$save['scheduled_time'] = date('Y-m-d H:i:s');
	$save['notification']   = json_encode($notification);
	$save['requested_by']   = $requested_by;
	$save['requested_id']   = $requested_id;

	$id = sql_save($save, 'reports_queued');

	if ($id > 0) {
		if ($requested_id > 0) {
			raise_message('report_scheduled', __("The Report '%s' from source %s with id %s is scheduled to run!", $name, $source, $source_id, 'flowview'), MESSAGE_LEVEL_INFO);
		} else {
			cacti_log(sprintf("The Report '%s' from source %s with id %s is scheduled to run!", $name, $source, $source_id), false, 'REPORTS', POLLER_VERBOSITY_MEDIUM);
		}
	} else {
		if ($requested_id > 0) {
			raise_message('report_not_scheduled', __("The Report '%s' from source %s with id %s was not scheduled to run due to an error!", $name, $source, $source_id, 'flowview'), MESSAGE_LEVEL_ERROR);
		} else {
			cacti_log(sprintf("FATAL: The Report '%s' from source %s with id %s was not scheduled to run due to an error!", $name, $source, $source_id), false, 'REPORTS');
		}
	}

	return $id;
}

function reports_run(int $id) : bool {
	include_once(CACTI_PATH_BASE . '/lib/poller.php');

	$report = db_fetch_row_prepared('SELECT *
		FROM reports_queued
		WHERE id = ?',
		[$id]);

	if (is_array($report) && cacti_sizeof($report)) {
		db_execute_prepared('UPDATE reports_queued
			SET status = ?, start_time = ?
			WHERE id = ?',
			['running', date('Y-m-d H:i:s'), $id]);
	} else {
		return false;
	}

	$start = microtime(true);

	$return_code = 0;
	$output      = [];
	$command     = cacti_escapeshellcmd($report['run_command']) . ' --report-id=' . $report['source_id'] . ' --queue-id=' . $id;
	$timeout     = $report['run_timeout'];
	$source      = cacti_strtoupper($report['source']);

	if ($timeout == 0) {
		$timeout = read_config_option('scheduler_timeout');
	}

	cacti_log("NOTE: Report:{$report['name']} Command:$command", false, 'REPORTS', POLLER_VERBOSITY_MEDIUM);

	$last_line = exec_with_timeout($command, $output, $return_code, $timeout);

	$end  = microtime(true);

	$stats = sprintf("$source STATS: Time:%0.2f Report:'%s' Id:'%s'", $end - $start, $report['name'], $report['source_id']);

	cacti_log($stats, false, 'SYSTEM');

	db_execute_prepared('DELETE FROM reports_queued WHERE id = ?', [$id]);

	return true;
}

function get_notification_emails(int $id = 0, string $recipient = 'to') : string {
	if ($id == 0 || $id === null) {
		return '';
	}

	if (function_exists('thold_notification_list_enabled')) {
		if (!thold_notification_list_enabled($id)) {
			return '';
		}
	}

	if ($id > 0) {
		if ($recipient == 'to') {
			return trim(db_fetch_cell_prepared('SELECT emails
				FROM plugin_notification_lists
				WHERE id = ?',
				[$id]));
		} else {
			return trim(db_fetch_cell_prepared('SELECT bcc_emails
				FROM plugin_notification_lists
				WHERE id = ?',
				[$id]));
		}
	} else {
		return '';
	}
}
