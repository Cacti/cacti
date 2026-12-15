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

include('./include/auth.php');

$notification_actions = array(
	1 => __('Delete'),
	2 => __('Enable'),
	3 => __('Disable'),
	4 => __('Change Debounce Interval')
);

set_default_action();

switch (get_request_var('action')) {
	case 'save':
		form_save();

		break;
	case 'actions':
		form_actions();

		break;
	case 'reset':
		admin_notifications_reset();

		break;
	case 'edit':
		top_header();

		admin_notifications_edit();

		bottom_footer();

		break;
	default:
		top_header();

		admin_notifications();

		bottom_footer();

		break;
}

/**
 * Returns the debounce intervals offered for a notification, including an
 * interval a plugin registered that is not one of the standard intervals.
 *
 * @param int $current The notification's current interval in seconds.
 *
 * @return array Interval seconds keyed to their display text.
 */
function admin_notifications_interval_array($current = 0) {
	$intervals = admin_notification_intervals();

	if (!isset($intervals[$current])) {
		$intervals[$current] = __('%d Seconds', $current);

		ksort($intervals);
	}

	return $intervals;
}

/**
 * Validates a submitted debounce interval.
 *
 * @param mixed $frequency The submitted interval.
 * @param int|null $current The notification's current interval, which is also accepted.
 *
 * @return int|false The interval in seconds, or false when it is not offered.
 */
function admin_notifications_valid_interval($frequency, $current = null) {
	if (!is_numeric($frequency)) {
		return false;
	}

	$frequency = (int) $frequency;

	if (array_key_exists($frequency, admin_notification_intervals()) || ($current !== null && $frequency === (int) $current)) {
		return $frequency;
	}

	return false;
}

/**
 * Builds the WHERE clause that selects the Admin Notifications the filter shows.
 *
 * @param string $filter The search text.
 * @param string $source 'core', a plugin name, or -1 for every source.
 *
 * @return array The WHERE clause and its parameters.
 */
function admin_notifications_sql_where($filter, $source) {
	$sql_where  = '';
	$sql_params = array();

	if ($filter != '') {
		$sql_where    = 'WHERE (name LIKE ? OR pattern LIKE ? OR source LIKE ?)';
		$sql_params[] = '%' . $filter . '%';
		$sql_params[] = '%' . $filter . '%';
		$sql_params[] = '%' . $filter . '%';
	}

	if ($source != '-1') {
		$sql_where   .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'source = ?';
		$sql_params[] = $source;
	}

	return array($sql_where, $sql_params);
}

/**
 * Clears when the Admin Notifications the filter shows, and each of their
 * ids, were last sent, so that the next occurrence of each is sent.  Their
 * totals are kept.
 *
 * @return void No value is returned.
 */
function admin_notifications_reset() {
	csrf_require_post();

	$filter = get_nfilter_request_var('filter', '');
	$source = get_nfilter_request_var('source', '-1');

	if (!is_string($filter)) {
		$filter = '';
	}

	if (!is_string($source) || !preg_match('/^(-1|[A-Za-z0-9_\-]+)$/', $source)) {
		$source = '-1';
	}

	list($sql_where, $sql_params) = admin_notifications_sql_where($filter, $source);

	db_execute_prepared("UPDATE admin_notifications_state
		SET last_sent = 0
		WHERE notification_id IN (
			SELECT id
			FROM admin_notifications
			$sql_where
		)",
		$sql_params);

	db_execute_prepared("UPDATE admin_notifications
		SET last_sent = 0
		$sql_where",
		$sql_params);

	raise_message('notification_reset', __('The Admin Notifications were Reset.  The next occurrence of each will be sent.'), MESSAGE_LEVEL_INFO);

	header('Location: admin_notifications.php?header=false');
	exit;
}

/**
 * Saves the status and interval of a notification, and the name and pattern
 * of a plugin notification.
 *
 * @return void No value is returned.
 */
function form_save() {
	csrf_require_post();

	if (!isset_request_var('save_component_notification')) {
		header('Location: admin_notifications.php?header=false');
		exit;
	}

	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	$notification = db_fetch_row_prepared('SELECT *
		FROM admin_notifications
		WHERE id = ?',
		array(get_request_var('id')));

	if (!cacti_sizeof($notification)) {
		raise_message('notification_not_found', __('Admin Notification not found.'), MESSAGE_LEVEL_ERROR);

		header('Location: admin_notifications.php?header=false');
		exit;
	}

	$name       = $notification['name'];
	$pattern    = $notification['pattern'];
	$match_type = $notification['match_type'];

	/* a core notification keeps the name and pattern Cacti raises it with */
	if (!admin_notification_is_fixed($notification)) {
		$name = form_input_validate(trim(get_nfilter_request_var('name')), 'name', '', false, 3);

		list($pattern, $match_type) = admin_notification_parse_pattern(form_input_validate(trim(get_nfilter_request_var('pattern')), 'pattern', '', false, 3));

		if ($pattern === '') {
			raise_message(3);
			$_SESSION['sess_error_fields']['pattern'] = 'pattern';
		} elseif (db_fetch_cell_prepared('SELECT COUNT(*)
			FROM admin_notifications
			WHERE pattern = ?
			AND match_type = ?
			AND id != ?',
			array($pattern, $match_type, $notification['id']))) {
			raise_message('notification_pattern_exists', __('Another Admin Notification already uses the Notification Pattern %s.', admin_notification_format_pattern($pattern, $match_type)), MESSAGE_LEVEL_ERROR);
			$_SESSION['sess_error_fields']['pattern'] = 'pattern';
		}
	}

	$frequency = admin_notifications_valid_interval(get_nfilter_request_var('frequency'), $notification['frequency']);

	if ($frequency === false) {
		raise_message(3);
		$_SESSION['sess_error_fields']['frequency'] = 'frequency';
	}

	if (!is_error_message()) {
		db_execute_prepared('UPDATE admin_notifications
			SET name = ?, pattern = ?, match_type = ?, enabled = ?, frequency = ?, custom = "on"
			WHERE id = ?',
			array(
				substr($name, 0, 128),
				$pattern,
				$match_type,
				isset_request_var('enabled') ? 'on' : '',
				$frequency,
				$notification['id']
			)
		);

		raise_message(1);

		header('Location: admin_notifications.php?header=false');
		exit;
	}

	header('Location: admin_notifications.php?header=false&action=edit&id=' . $notification['id']);
	exit;
}

/**
 * Confirms and then applies a bulk action to the selected notifications.
 *
 * @return void No value is returned.
 */
function form_actions() {
	global $notification_actions;

	/* ================= input validation ================= */
	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([1-4])$/')));
	/* ==================================================== */

	if (isset_request_var('selected_items')) {
		csrf_require_post();

		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false && cacti_sizeof($selected_items)) {
			$sql_in = implode(',', array_fill(0, cacti_sizeof($selected_items), '?'));

			switch (get_nfilter_request_var('drp_action')) {
				case '1': /* delete */
					$core = db_fetch_cell_prepared("SELECT COUNT(*)
						FROM admin_notifications
						WHERE id IN ($sql_in)
						AND source = 'core'
						AND discovered != 'on'",
						$selected_items);

					if ($core > 0) {
						raise_message('notification_core_delete', __('Core Admin Notifications can not be deleted.  They were skipped.'), MESSAGE_LEVEL_WARN);
					}

					db_execute_prepared("DELETE FROM admin_notifications_state
						WHERE notification_id IN (
							SELECT id
							FROM admin_notifications
							WHERE id IN ($sql_in)
							AND (source != 'core' OR discovered = 'on')
						)",
						$selected_items);

					db_execute_prepared("DELETE FROM admin_notifications
						WHERE id IN ($sql_in)
						AND (source != 'core' OR discovered = 'on')",
						$selected_items);

					break;
				case '2': /* enable */
					db_execute_prepared("UPDATE admin_notifications
						SET enabled = 'on', custom = 'on'
						WHERE id IN ($sql_in)",
						$selected_items);

					break;
				case '3': /* disable */
					db_execute_prepared("UPDATE admin_notifications
						SET enabled = '', custom = 'on'
						WHERE id IN ($sql_in)",
						$selected_items);

					break;
				case '4': /* change interval */
					$frequency = admin_notifications_valid_interval(get_nfilter_request_var('frequency'));

					if ($frequency === false) {
						raise_message(3);
					} else {
						db_execute_prepared("UPDATE admin_notifications
							SET frequency = ?, custom = 'on'
							WHERE id IN ($sql_in)",
							array_merge(array($frequency), $selected_items));
					}

					break;
			}
		}

		header('Location: admin_notifications.php?header=false');
		exit;
	}

	$notification_list  = '';
	$notification_array = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			/* ================= input validation ================= */
			input_validate_input_number($matches[1]);
			/* ==================================================== */

			$notification = db_fetch_row_prepared('SELECT name, pattern, match_type, source, discovered
				FROM admin_notifications
				WHERE id = ?',
				array($matches[1]));

			if (!cacti_sizeof($notification)) {
				continue;
			}

			/* only plugin notifications can be deleted */
			if (get_nfilter_request_var('drp_action') == '1' && admin_notification_is_fixed($notification)) {
				continue;
			}

			$notification_list   .= '<li>' . html_escape($notification['name'] . ' (' . admin_notification_format_pattern($notification['pattern'], $notification['match_type']) . ')') . '</li>';
			$notification_array[] = $matches[1];
		}
	}

	top_header();

	form_start('admin_notifications.php');

	html_start_box(escape_page_action($notification_actions, get_nfilter_request_var('drp_action')), '60%', '', '3', 'center', '');

	if (cacti_sizeof($notification_array)) {
		switch (get_nfilter_request_var('drp_action')) {
			case '1':
				$message = __('Click \'Continue\' to Delete the following Admin Notification(s).  They are registered again the next time they are raised.');
				$title   = __esc('Delete Admin Notification(s)');

				break;
			case '2':
				$message = __('Click \'Continue\' to Enable the following Admin Notification(s).');
				$title   = __esc('Enable Admin Notification(s)');

				break;
			case '3':
				$message = __('Click \'Continue\' to Disable the following Admin Notification(s).  They will no longer be sent.');
				$title   = __esc('Disable Admin Notification(s)');

				break;
			default:
				$message = __('Click \'Continue\' to change the Debounce Interval of the following Admin Notification(s).');
				$title   = __esc('Change Debounce Interval');

				break;
		}

		print "<tr>
			<td class='textArea'>
				<p>" . html_escape($message) . "</p>
				<div class='itemlist'><ul>$notification_list</ul></div>";

		if (get_nfilter_request_var('drp_action') == '4') {
			print '<p>' . __('Debounce Interval') . ' ';
			form_dropdown('frequency', admin_notification_intervals(), '', '', '7200', '', '');
			print '</p>';
		}

		print "</td>
		</tr>\n";

		$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . $title . "'>";
	} else {
		if (get_nfilter_request_var('drp_action') == '1') {
			raise_message('notification_core_delete', __('Core Admin Notifications can not be deleted.'), MESSAGE_LEVEL_ERROR);
		} else {
			raise_message(40);
		}

		header('Location: admin_notifications.php?header=false');
		exit;
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($notification_array) . "'>
			<input type='hidden' name='drp_action' value='" . html_escape(get_nfilter_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>\n";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Draws the edit form of a notification.  The name and pattern of a core
 * notification are fixed.
 *
 * @return void No value is returned.
 */
function admin_notifications_edit() {
	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	$notification = db_fetch_row_prepared('SELECT *
		FROM admin_notifications
		WHERE id = ?',
		array(get_request_var('id')));

	if (!cacti_sizeof($notification)) {
		raise_message('notification_not_found', __('Admin Notification not found.'), MESSAGE_LEVEL_ERROR);

		cacti_header('admin_notifications.php');
		exit;
	}

	$notification['pattern'] = admin_notification_format_pattern($notification['pattern'], $notification['match_type']);

	$pattern_help = __('The notification ids this Admin Notification applies to.  A pattern ending in \'*\' matches every id that begins with the text before the \'*\', for example \'thold_breach:*\'.  Each matching id is debounced separately.');

	if (admin_notification_is_fixed($notification)) {
		$name_field = array(
			'method'        => 'custom',
			'friendly_name' => __('Name'),
			'description'   => __('The name of this Admin Notification.'),
			'value'         => html_escape($notification['name'])
		);

		$pattern_field = array(
			'method'        => 'custom',
			'friendly_name' => __('Notification Pattern'),
			'description'   => $pattern_help,
			'value'         => html_escape($notification['pattern'])
		);
	} else {
		$name_field = array(
			'method'        => 'textbox',
			'friendly_name' => __('Name'),
			'description'   => __('The name of this Admin Notification.'),
			'value'         => '|arg1:name|',
			'max_length'    => '128',
			'size'          => '60'
		);

		$pattern_field = array(
			'method'        => 'textbox',
			'friendly_name' => __('Notification Pattern'),
			'description'   => $pattern_help,
			'value'         => '|arg1:pattern|',
			'max_length'    => '256',
			'size'          => '60'
		);
	}

	$fields = array(
		'name'    => $name_field,
		'pattern' => $pattern_field,
		'source' => array(
			'method'        => 'custom',
			'friendly_name' => __('Source'),
			'description'   => __('Whether Cacti, core, or the named Plugin raises this Admin Notification.'),
			'value'         => html_escape($notification['source'] == 'core' ? __('Core') : $notification['source'])
		),
		'enabled' => array(
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled'),
			'description'   => __('Send this Admin Notification.  A disabled Admin Notification is still counted, but never sent.'),
			'value'         => '|arg1:enabled|',
			'default'       => 'on',
			'form_id'       => $notification['id']
		),
		'frequency' => array(
			'method'        => 'drop_array',
			'friendly_name' => __('Debounce Interval'),
			'description'   => __('After this Admin Notification is sent, how long to suppress it before it can be sent again.  \'Always Notify\' sends every occurrence.'),
			'value'         => '|arg1:frequency|',
			'array'         => admin_notifications_interval_array((int) $notification['frequency'])
		),
		'id' => array(
			'method' => 'hidden_zero',
			'value'  => '|arg1:id|'
		),
		'save_component_notification' => array(
			'method' => 'hidden',
			'value'  => '1'
		)
	);

	form_start('admin_notifications.php', 'admin_notifications');

	html_start_box(__esc('Admin Notification [edit: %s]', $notification['name']), '100%', true, '3', 'center', '');

	draw_edit_form(
		array(
			'config' => array('no_form_tag' => true),
			'fields' => inject_form_variables($fields, $notification)
		)
	);

	html_end_box(true, true);

	form_save_button('admin_notifications.php');
}

/**
 * Draws the filter, and the list of Admin Notifications.
 *
 * @return void No value is returned.
 */
function admin_notifications() {
	global $notification_actions;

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
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
			),
		'source' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(-1|[A-Za-z0-9_\-]+)$/')),
			'pageset' => true,
			'default' => '-1'
			),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'name',
			'options' => array('options' => 'sanitize_search_string')
			),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
			)
	);

	validate_store_request_vars($filters, 'sess_admin_notifications');
	/* ================= input validation and session storage ================= */

	/* list every core notification, including those never raised on a new install */
	$core_count = db_fetch_cell('SELECT COUNT(*)
		FROM admin_notifications
		WHERE source = "core"
		AND discovered != "on"');

	if ($core_count < cacti_sizeof(admin_notification_known())) {
		admin_notification_register_known();
	}

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	$sources = array_rekey(
		db_fetch_assoc("SELECT DISTINCT source
			FROM admin_notifications
			WHERE source != 'core'
			ORDER BY source"),
		'source', 'source'
	);

	html_start_box(__('Admin Notifications'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_notifications' action='admin_notifications.php'>
			<table role='presentation' class='filterTable'>
				<tr>
					<?php html_search_filter(true);?>
					<td>
						<label for='source'><?php print __('Source');?></label>
					</td>
					<td>
						<select id='source' name='source'>
							<option value='-1'<?php print (get_request_var('source') == '-1' ? ' selected':'');?>><?php print __('All');?></option>
							<option value='core'<?php print (get_request_var('source') == 'core' ? ' selected':'');?>><?php print __('Core');?></option>
							<?php
							foreach ($sources as $source) {
								print "<option value='" . html_escape($source) . "'" . (get_request_var('source') == $source ? ' selected':'') . '>' . html_escape($source) . '</option>';
							}
							?>
						</select>
					</td>
					<?php html_rows_filter(__('Rows'));?>
					<td>
						<span>
							<input type='submit' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go');?>' title='<?php print __esc('Set/Refresh Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>' title='<?php print __esc('Clear Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='reset' value='<?php print __esc('Reset');?>' title='<?php print __esc('Clear when the Admin Notifications shown were last sent, so the next occurrence of each is sent');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

			function applyFilter() {
				strURL  = 'admin_notifications.php?header=false';
				strURL += '&filter='+encodeURIComponent($('#filter').val());
				strURL += '&source='+encodeURIComponent($('#source').val());
				strURL += '&rows='+$('#rows').val();
				loadPageNoHeader(strURL);
			}

			function clearFilter() {
				strURL = 'admin_notifications.php?clear=1&header=false';
				loadPageNoHeader(strURL);
			}

			$(function() {
				$('#source, #rows').on('change', function() {
					applyFilter();
				});

				$('#clear').on('click', function() {
					clearFilter();
				});

				$('#reset').on('click', function() {
					$('#notificationReset').remove();

					$('body').append(
						"<div id='notificationReset' style='display:none'>" +
						"<p>" + <?php print json_encode(__esc('Reset the Admin Notifications shown by the current filter?')); ?> + "</p>" +
						"<p>" + <?php print json_encode(__esc('When each of them, and each id their patterns matched, was last sent is cleared, so the next occurrence of each is sent immediately.  Their totals are kept.')); ?> + "</p>" +
						"</div>"
					);

					$('#notificationReset').dialog({
						modal: false,
						resizable: false,
						draggable: false,
						width: 520,
						title: <?php print json_encode(__('Reset Admin Notifications')); ?>,
						buttons: [
							{
								text: <?php print json_encode(__('Cancel')); ?>,
								click: function() {
									$(this).dialog('close');
								}
							},
							{
								text: <?php print json_encode(__('Reset')); ?>,
								click: function() {
									$(this).dialog('close');

									/* the filter the list was drawn with, not unapplied edits to it */
									loadPageUsingPostAction('admin_notifications.php?action=reset' +
										'&filter=' + encodeURIComponent(<?php print json_encode((string) get_request_var('filter')); ?>) +
										'&source=' + encodeURIComponent(<?php print json_encode((string) get_request_var('source')); ?>));
								}
							}
						]
					});
				});

				$('#form_notifications').on('submit', function(event) {
					event.preventDefault();
					applyFilter();
				});
			});

			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	list($sql_where, $sql_params) = admin_notifications_sql_where(get_request_var('filter'), get_request_var('source'));

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM admin_notifications
		$sql_where",
		$sql_params);

	$now = time();

	/* -1 is a disabled notification, 0 is sent immediately */
	$sql_order = get_order_string(array('name', 'pattern', 'source', 'enabled', 'frequency', 'instances', 'last_sent', 'total_logged', 'total_sent', 'next_send'));
	$sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;

	$notifications = db_fetch_assoc_prepared("SELECT *,
		(SELECT COUNT(*) FROM admin_notifications_state AS ans WHERE ans.notification_id = admin_notifications.id) AS instances,
		CASE
			WHEN enabled != 'on' THEN -1
			WHEN frequency <= 0 OR last_sent = 0 OR CAST(last_sent AS SIGNED) + frequency < ? THEN 0
			ELSE CAST(last_sent AS SIGNED) + frequency + 1
		END AS next_send
		FROM admin_notifications
		$sql_where
		$sql_order
		$sql_limit",
		array_merge(array($now), $sql_params));

	$display_text = array(
		'name' => array(
			'display' => __('Name'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The name of this Admin Notification.  Only the name of an Admin Notification from a Plugin can be changed.')
		),
		'pattern' => array(
			'display' => __('Notification Pattern'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The notification ids this Admin Notification applies to.  A pattern ending in \'*\' matches every id that begins with the text before the \'*\'.  Each matching id is debounced separately.')
		),
		'source' => array(
			'display' => __('Source'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('Whether the Admin Notification is raised by Cacti, core, or by the named Plugin.')
		),
		'enabled' => array(
			'display' => __('Status'),
			'align'   => 'left',
			'sort'    => 'DESC',
			'tip'     => __('Whether the Admin Notification is sent.')
		),
		'frequency' => array(
			'display' => __('Debounce Interval'),
			'align'   => 'right',
			'sort'    => 'ASC',
			'tip'     => __('After the Admin Notification is sent, how long it is suppressed before it can be sent again.')
		),
		'instances' => array(
			'display' => __('Instances'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of different ids this Admin Notification Pattern has matched.  Each is debounced separately.')
		),
		'last_sent' => array(
			'display' => __('Last Sent'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The last time the Admin Notification was sent.')
		),
		'total_logged' => array(
			'display' => __('Total Logged'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of times the Admin Notification was raised, including the times it was suppressed.')
		),
		'total_sent' => array(
			'display' => __('Total Sent'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of times the Admin Notification was sent.')
		),
		'next_send' => array(
			'display' => __('Next Send'),
			'align'   => 'right',
			'sort'    => 'ASC',
			'tip'     => __('The earliest time the Admin Notification is sent again for the id it was last sent for.  Another id that the pattern matches is debounced separately.')
		)
	);

	$nav = html_nav_bar('admin_notifications.php?filter=' . urlencode(get_request_var('filter')), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, cacti_sizeof($display_text) + 1, __('Admin Notifications'), 'page', 'main');

	form_start('admin_notifications.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($notifications)) {
		foreach ($notifications as $notification) {
			$intervals = admin_notifications_interval_array((int) $notification['frequency']);

			$name = filter_value($notification['name'], get_request_var('filter'), 'admin_notifications.php?action=edit&id=' . $notification['id']);

			if ($notification['next_send'] == -1) {
				$next_send = __('Disabled');
			} elseif ($notification['next_send'] == 0) {
				$next_send = __('Immediately');
			} else {
				$next_send = date('Y-m-d H:i:s', $notification['next_send']);
			}

			form_alternate_row('line' . $notification['id'], true);
			form_selectable_cell($name, $notification['id']);
			form_selectable_cell(filter_value(admin_notification_format_pattern($notification['pattern'], $notification['match_type']), get_request_var('filter')), $notification['id']);
			form_selectable_cell(filter_value($notification['source'] == 'core' ? __('Core') : $notification['source'], get_request_var('filter')), $notification['id']);
			form_selectable_cell($notification['enabled'] == 'on' ? __('Enabled') : "<span class='deviceDisabled'>" . __('Disabled') . '</span>', $notification['id']);
			form_selectable_ecell($intervals[(int) $notification['frequency']], $notification['id'], '', 'right');
			form_selectable_cell(number_format_i18n($notification['instances'], '-1'), $notification['id'], '', 'right');
			form_selectable_ecell($notification['last_sent'] > 0 ? date('Y-m-d H:i:s', $notification['last_sent']) : __('Never'), $notification['id'], '', 'right');
			form_selectable_cell(number_format_i18n($notification['total_logged'], '-1'), $notification['id'], '', 'right');
			form_selectable_cell(number_format_i18n($notification['total_sent'], '-1'), $notification['id'], '', 'right');
			form_selectable_ecell($next_send, $notification['id'], '', 'right');
			form_checkbox_cell($notification['name'], $notification['id']);
			form_end_row();
		}
	} else {
		print "<tr class='tableRow'><td colspan='" . (cacti_sizeof($display_text) + 1) . "'><em>" . __('No Admin Notifications Found') . "</em></td></tr>\n";
	}

	html_end_box(false);

	if (cacti_sizeof($notifications)) {
		print $nav;
	}

	draw_actions_dropdown($notification_actions);

	form_end();
}
