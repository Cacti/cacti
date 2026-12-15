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

require('./include/auth.php');

$notification_actions = [
	1 => __('Delete'),
	2 => __('Enable'),
	3 => __('Disable'),
	4 => __('Change Debounce Interval')
];

set_default_action();

switch (grv('action')) {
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
 * @return array<int,string> Interval seconds keyed to their display text.
 */
function admin_notifications_interval_array(int $current = 0) : array {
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
 * @param mixed    $frequency The submitted interval.
 * @param int|null $current   The notification's current interval, which is also accepted.
 *
 * @return int|false The interval in seconds, or false when it is not offered.
 */
function admin_notifications_valid_interval(mixed $frequency, ?int $current = null) : int|false {
	if (!is_numeric($frequency)) {
		return false;
	}

	$frequency = (int) $frequency;

	if (array_key_exists($frequency, admin_notification_intervals()) || ($current !== null && $frequency === $current)) {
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
 * @return array{0:string,1:array<int,string>} The WHERE clause and its parameters.
 */
function admin_notifications_sql_where(string $filter, string $source) : array {
	$sql_where  = '';
	$sql_params = [];

	if ($filter != '') {
		$sql_where    = 'WHERE (name LIKE ? OR pattern LIKE ? OR source LIKE ?)';
		$sql_params[] = '%' . $filter . '%';
		$sql_params[] = '%' . $filter . '%';
		$sql_params[] = '%' . $filter . '%';
	}

	if ($source != '-1') {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'source = ?';
		$sql_params[] = $source;
	}

	return [$sql_where, $sql_params];
}

/**
 * Clears when the Admin Notifications the filter shows, and each of their
 * ids, were last sent, so that the next occurrence of each is sent.  Their
 * totals are kept.
 */
function admin_notifications_reset() : void {
	csrf_require_post();

	$filter = gnrv('filter', '');
	$source = gnrv('source', '-1');

	if (!is_string($filter)) {
		$filter = '';
	}

	if (!is_string($source) || !preg_match('/^(-1|[A-Za-z0-9_\-]+)$/', $source)) {
		$source = '-1';
	}

	[$sql_where, $sql_params] = admin_notifications_sql_where($filter, $source);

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

	header('Location: admin_notifications.php');

	exit;
}

/**
 * Saves the status and interval of a notification, and the name and pattern
 * of a plugin notification.
 */
function form_save() : void {
	csrf_require_post();

	if (!isrv('save_component_notification')) {
		header('Location: admin_notifications.php');

		exit;
	}

	// ================= input validation =================
	gfrv('id');
	// ====================================================

	$notification = db_fetch_row_prepared('SELECT *
		FROM admin_notifications
		WHERE id = ?',
		[grv('id')]);

	if (!is_array($notification) || !cacti_sizeof($notification)) {
		raise_message('notification_not_found', __('Admin Notification not found.'), MESSAGE_LEVEL_ERROR);

		header('Location: admin_notifications.php');

		exit;
	}

	$name       = $notification['name'];
	$pattern    = $notification['pattern'];
	$match_type = $notification['match_type'];

	// a core notification keeps the name and pattern Cacti raises it with
	if (!admin_notification_is_fixed($notification)) {
		$name = form_input_validate(trim((string) gnrv('name')), 'name', '', false, 3);

		[$pattern, $match_type] = admin_notification_parse_pattern(form_input_validate(trim((string) gnrv('pattern')), 'pattern', '', false, 3));

		if ($pattern === '') {
			raise_message(3);
			$_SESSION[SESS_ERROR_FIELDS]['pattern'] = 'pattern';
		} elseif (db_fetch_cell_prepared('SELECT COUNT(*)
			FROM admin_notifications
			WHERE pattern = ?
			AND match_type = ?
			AND id != ?',
			[$pattern, $match_type, $notification['id']])) {
			raise_message('notification_pattern_exists', __('Another Admin Notification already uses the Notification Pattern %s.', admin_notification_format_pattern($pattern, $match_type)), MESSAGE_LEVEL_ERROR);
			$_SESSION[SESS_ERROR_FIELDS]['pattern'] = 'pattern';
		}
	}

	$frequency = admin_notifications_valid_interval(gnrv('frequency'), (int) $notification['frequency']);

	if ($frequency === false) {
		raise_message(3);
		$_SESSION[SESS_ERROR_FIELDS]['frequency'] = 'frequency';
	}

	if (!is_error_message()) {
		db_execute_prepared('UPDATE admin_notifications
			SET name = ?, pattern = ?, match_type = ?, enabled = ?, frequency = ?, custom = "on"
			WHERE id = ?',
			[
				substr($name, 0, 128),
				$pattern,
				$match_type,
				isrv('enabled') ? 'on' : '',
				$frequency,
				$notification['id']
			]
		);

		raise_message(1);

		header('Location: admin_notifications.php');

		exit;
	}

	header('Location: admin_notifications.php?action=edit&id=' . $notification['id']);

	exit;
}

/**
 * Confirms and then applies a bulk action to the selected notifications.
 */
function form_actions() : void {
	global $notification_actions;

	// ================= input validation =================
	gfrv('drp_action', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([1-4])$/']]);
	// ====================================================

	if (isrv('selected_items')) {
		csrf_require_post();

		$selected_items = sanitize_unserialize_selected_items(gnrv('selected_items'));

		if ($selected_items != false && cacti_sizeof($selected_items)) {
			$sql_in = implode(',', array_fill(0, cacti_sizeof($selected_items), '?'));

			switch (gnrv('drp_action')) {
				case '1': // delete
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
				case '2': // enable
					db_execute_prepared("UPDATE admin_notifications
						SET enabled = 'on', custom = 'on'
						WHERE id IN ($sql_in)",
						$selected_items);

					break;
				case '3': // disable
					db_execute_prepared("UPDATE admin_notifications
						SET enabled = '', custom = 'on'
						WHERE id IN ($sql_in)",
						$selected_items);

					break;
				case '4': // change interval
					$frequency = admin_notifications_valid_interval(gnrv('frequency'));

					if ($frequency === false) {
						raise_message(3);
					} else {
						db_execute_prepared("UPDATE admin_notifications
							SET frequency = ?, custom = 'on'
							WHERE id IN ($sql_in)",
							array_merge([$frequency], $selected_items));
					}

					break;
			}
		}

		header('Location: admin_notifications.php');

		exit;
	}

	$ilist  = '';
	$iarray = [];

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			// ================= input validation =================
			input_validate_input_number($matches[1], 'chk[1]');
			// ====================================================

			$notification = db_fetch_row_prepared('SELECT name, pattern, match_type, source, discovered
				FROM admin_notifications
				WHERE id = ?',
				[$matches[1]]);

			if (!is_array($notification) || !cacti_sizeof($notification)) {
				continue;
			}

			// only plugin notifications can be deleted
			if (gnrv('drp_action') == '1' && admin_notification_is_fixed($notification)) {
				continue;
			}

			$ilist .= '<li>' . html_escape($notification['name'] . ' (' . admin_notification_format_pattern($notification['pattern'], $notification['match_type']) . ')') . '</li>';
			$iarray[] = $matches[1];
		}
	}

	if (!cacti_sizeof($iarray) && gnrv('drp_action') == '1') {
		raise_message('notification_core_delete', __('Core Admin Notifications can not be deleted.'), MESSAGE_LEVEL_ERROR);

		header('Location: admin_notifications.php');

		exit;
	}

	ob_start();

	print __('Debounce Interval') . ' ';

	form_dropdown('frequency', admin_notification_intervals(), '', '', '7200', '', '');

	$interval_select = ob_get_clean();

	$form_data = [
		'general' => [
			'page'       => 'admin_notifications.php',
			'actions'    => $notification_actions,
			'optvar'     => 'drp_action',
			'item_array' => $iarray,
			'item_list'  => $ilist
		],
		'options' => [
			1 => [
				'smessage' => __('Click \'Continue\' to Delete the following Admin Notification.  It is registered again the next time it is raised.'),
				'pmessage' => __('Click \'Continue\' to Delete the following Admin Notifications.  They are registered again the next time they are raised.'),
				'scont'    => __('Delete Admin Notification'),
				'pcont'    => __('Delete Admin Notifications')
			],
			2 => [
				'smessage' => __('Click \'Continue\' to Enable the following Admin Notification.'),
				'pmessage' => __('Click \'Continue\' to Enable the following Admin Notifications.'),
				'scont'    => __('Enable Admin Notification'),
				'pcont'    => __('Enable Admin Notifications')
			],
			3 => [
				'smessage' => __('Click \'Continue\' to Disable the following Admin Notification.  It will no longer be sent.'),
				'pmessage' => __('Click \'Continue\' to Disable the following Admin Notifications.  They will no longer be sent.'),
				'scont'    => __('Disable Admin Notification'),
				'pcont'    => __('Disable Admin Notifications')
			],
			4 => [
				'smessage' => __('Click \'Continue\' to change the Debounce Interval of the following Admin Notification.'),
				'pmessage' => __('Click \'Continue\' to change the Debounce Interval of the following Admin Notifications.'),
				'scont'    => __('Change Debounce Interval'),
				'pcont'    => __('Change Debounce Interval'),
				'header'   => $interval_select
			],
		]
	];

	form_continue_confirmation($form_data);
}

/**
 * Draws the edit form of a notification.  The name and pattern of a core
 * notification are fixed.
 */
function admin_notifications_edit() : void {
	// ================= input validation =================
	gfrv('id');
	// ====================================================

	$notification = db_fetch_row_prepared('SELECT *
		FROM admin_notifications
		WHERE id = ?',
		[grv('id')]);

	if (!is_array($notification) || !cacti_sizeof($notification)) {
		raise_message('notification_not_found', __('Admin Notification not found.'), MESSAGE_LEVEL_ERROR);

		header('Location: admin_notifications.php');

		exit;
	}

	$notification['pattern'] = admin_notification_format_pattern($notification['pattern'], $notification['match_type']);

	$pattern_help = __('The notification ids this Admin Notification applies to.  A pattern ending in \'*\' matches every id that begins with the text before the \'*\', for example \'thold_breach:*\'.  Each matching id is debounced separately.');

	if (admin_notification_is_fixed($notification)) {
		$name_field = [
			'method'        => 'custom',
			'friendly_name' => __('Name'),
			'description'   => __('The name of this Admin Notification.'),
			'value'         => html_escape($notification['name'])
		];

		$pattern_field = [
			'method'        => 'custom',
			'friendly_name' => __('Notification Pattern'),
			'description'   => $pattern_help,
			'value'         => html_escape($notification['pattern'])
		];
	} else {
		$name_field = [
			'method'        => 'textbox',
			'friendly_name' => __('Name'),
			'description'   => __('The name of this Admin Notification.'),
			'value'         => '|arg1:name|',
			'max_length'    => '128',
			'size'          => '60'
		];

		$pattern_field = [
			'method'        => 'textbox',
			'friendly_name' => __('Notification Pattern'),
			'description'   => $pattern_help,
			'value'         => '|arg1:pattern|',
			'max_length'    => '256',
			'size'          => '60'
		];
	}

	$fields = [
		'name'    => $name_field,
		'pattern' => $pattern_field,
		'source'  => [
			'method'        => 'custom',
			'friendly_name' => __('Source'),
			'description'   => __('Whether Cacti, core, or the named Plugin raises this Admin Notification.'),
			'value'         => html_escape($notification['source'] == 'core' ? __('Core') : $notification['source'])
		],
		'enabled' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled'),
			'description'   => __('Send this Admin Notification.  A disabled Admin Notification is still counted, but never sent.'),
			'value'         => '|arg1:enabled|',
			'default'       => 'on',
			'form_id'       => $notification['id']
		],
		'frequency' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Debounce Interval'),
			'description'   => __('After this Admin Notification is sent, how long to suppress it before it can be sent again.  \'Always Notify\' sends every occurrence.'),
			'value'         => '|arg1:frequency|',
			'array'         => admin_notifications_interval_array((int) $notification['frequency'])
		],
		'id' => [
			'method' => 'hidden_zero',
			'value'  => '|arg1:id|'
		],
		'save_component_notification' => [
			'method' => 'hidden',
			'value'  => '1'
		]
	];

	form_start('admin_notifications.php', 'admin_notifications');

	html_start_box(__esc('Admin Notification [edit: %s]', $notification['name']), '100%', true, 3, 'center', '');

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($fields, $notification)
		]
	);

	html_end_box(true, true);

	form_save_button('admin_notifications.php');
}

/**
 * Returns the filter of the Admin Notifications list.
 *
 * @return array<string,mixed> The CactiTableFilter definition.
 */
function admin_notifications_filter() : array {
	global $item_rows;

	$sources = ['-1' => __('All'), 'core' => __('Core')];

	foreach ((array) db_fetch_assoc("SELECT DISTINCT source
		FROM admin_notifications
		WHERE source != 'core'
		ORDER BY source") as $row) {
		$sources[$row['source']] = $row['source'];
	}

	$reset_title   = json_encode(__('Reset Admin Notifications'));
	$reset_text    = json_encode('<p>' . __esc('Reset the Admin Notifications shown by the current filter?') . '</p><p>' . __esc('When each of them, and each id their patterns matched, was last sent is cleared, so the next occurrence of each is sent immediately.  Their totals are kept.') . '</p>');
	$reset_cancel  = json_encode(__('Cancel'));
	$reset_confirm = json_encode(__('Reset'));

	return [
		'rows' => [
			[
				'filter' => [
					'method'         => 'textbox',
					'friendly_name'  => __('Search'),
					'filter'         => FILTER_CALLBACK,
					'filter_options' => ['options' => 'sanitize_search_string'],
					'placeholder'    => __('Enter a search term'),
					'size'           => '30',
					'default'        => '',
					'pageset'        => true,
					'max_length'     => '120',
					'value'          => ''
				],
				'source' => [
					'method'         => 'drop_array',
					'friendly_name'  => __('Source'),
					'filter'         => FILTER_VALIDATE_REGEXP,
					'filter_options' => ['options' => ['regexp' => '/^(-1|[A-Za-z0-9_\-]+)$/']],
					'default'        => '-1',
					'pageset'        => true,
					'array'          => $sources,
					'value'          => '-1'
				],
				'rows' => [
					'method'        => 'drop_array',
					'friendly_name' => __('Rows'),
					'filter'        => FILTER_VALIDATE_INT,
					'default'       => '-1',
					'pageset'       => true,
					'array'         => $item_rows,
					'value'         => '-1'
				]
			]
		],
		'buttons' => [
			'go' => [
				'method'  => 'submit',
				'display' => __('Go'),
				'title'   => __('Apply filter to table'),
			],
			'clear' => [
				'method'  => 'button',
				'display' => __('Clear'),
				'title'   => __('Reset filter to default values'),
			],
			'reset' => [
				'method'   => 'button',
				'display'  => __('Reset'),
				'action'   => 'default',
				'title'    => __('Clear when the Admin Notifications shown were last sent, so the next occurrence of each is sent'),
				'callback' => "adminNotificationsReset($reset_title, $reset_text, $reset_cancel, $reset_confirm)"
			]
		],
		'sort' => [
			'sort_column'    => 'name',
			'sort_direction' => 'ASC'
		]
	];
}

/**
 * Draws the filter, and the list of Admin Notifications.
 */
function admin_notifications() : void {
	global $notification_actions;

	// list every core notification, including those never raised on a new install
	$core_count = db_fetch_cell('SELECT COUNT(*)
		FROM admin_notifications
		WHERE source = "core"
		AND discovered != "on"');

	if ($core_count < cacti_sizeof(admin_notification_known())) {
		admin_notification_register_known();
	}

	$pageFilter = new CactiTableFilter(__('Admin Notifications'), 'admin_notifications.php', 'form_notifications', 'sess_admin_notifications');

	$pageFilter->rows_label = __('Admin Notifications');
	$pageFilter->set_filter_array(admin_notifications_filter());
	$pageFilter->render();

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute(); ?>>
	function adminNotificationsReset(title, text, cancel, confirm) {
		$('#notificationReset').remove();

		$('body').append("<div id='notificationReset' style='display:none'></div>");
		$('#notificationReset').html(text);

		$('#notificationReset').dialog({
			modal: false,
			resizable: false,
			draggable: false,
			width: 520,
			title: title,
			buttons: [
				{
					text: cancel,
					click: function() {
						$(this).dialog('close');
					}
				},
				{
					text: confirm,
					click: function() {
						$(this).dialog('close');

						postUrl({ url: 'admin_notifications.php?action=reset' +
							'&filter=' + encodeURIComponent(<?php print json_encode((string) grv('filter')); ?>) +
							'&source=' + encodeURIComponent(<?php print json_encode((string) grv('source')); ?>) },
							{ __csrf_magic: csrfMagicToken });
					}
				}
			]
		});
	}
	</script>
	<?php

	if (grv('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = grv('rows');
	}

	[$sql_where, $sql_params] = admin_notifications_sql_where((string) grv('filter'), (string) grv('source'));

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM admin_notifications
		$sql_where",
		$sql_params);

	// -1 is a disabled notification, 0 is sent immediately
	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows * (grv('page') - 1)) . ',' . $rows;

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
		array_merge([time()], $sql_params));

	$display_text = [
		'name' => [
			'display' => __('Name'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The name of this Admin Notification.  Only the name of an Admin Notification from a Plugin can be changed.')
		],
		'pattern' => [
			'display' => __('Notification Pattern'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The notification ids this Admin Notification applies to.  A pattern ending in \'*\' matches every id that begins with the text before the \'*\'.  Each matching id is debounced separately.')
		],
		'source' => [
			'display' => __('Source'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('Whether the Admin Notification is raised by Cacti, core, or by the named Plugin.')
		],
		'enabled' => [
			'display' => __('Status'),
			'align'   => 'left',
			'sort'    => 'DESC',
			'tip'     => __('Whether the Admin Notification is sent.')
		],
		'frequency' => [
			'display' => __('Debounce Interval'),
			'align'   => 'right',
			'sort'    => 'ASC',
			'tip'     => __('After the Admin Notification is sent, how long it is suppressed before it can be sent again.')
		],
		'instances' => [
			'display' => __('Instances'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of different ids this Admin Notification Pattern has matched.  Each is debounced separately.')
		],
		'last_sent' => [
			'display' => __('Last Sent'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The last time the Admin Notification was sent.')
		],
		'total_logged' => [
			'display' => __('Total Logged'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of times the Admin Notification was raised, including the times it was suppressed.')
		],
		'total_sent' => [
			'display' => __('Total Sent'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of times the Admin Notification was sent.')
		],
		'next_send' => [
			'display' => __('Next Send'),
			'align'   => 'right',
			'sort'    => 'ASC',
			'tip'     => __('The earliest time the Admin Notification is sent again for the id it was last sent for.  Another id that the pattern matches is debounced separately.')
		]
	];

	$nav = html_nav_bar('admin_notifications.php?filter=' . urlencode(grv('filter')), MAX_DISPLAY_PAGES, grv('page'), $rows, $total_rows, cacti_sizeof($display_text) + 1, __('Admin Notifications'), 'page', 'main');

	form_start('admin_notifications.php', 'chk');

	print $nav;

	html_start_box('', '100%', false, 3, 'center', '');

	html_header_sort_checkbox($display_text, grv('sort_column'), grv('sort_direction'), false);

	if (cacti_sizeof($notifications)) {
		foreach ($notifications as $notification) {
			$intervals = admin_notifications_interval_array((int) $notification['frequency']);

			$name = filter_value($notification['name'], grv('filter'), 'admin_notifications.php?action=edit&id=' . $notification['id']);

			if ($notification['next_send'] == -1) {
				$next_send = __('Disabled');
			} elseif ($notification['next_send'] == 0) {
				$next_send = __('Immediately');
			} else {
				$next_send = date('Y-m-d H:i:s', $notification['next_send']);
			}

			form_alternate_row('line' . $notification['id'], true);
			form_selectable_cell($name, $notification['id']);
			form_selectable_cell(filter_value(admin_notification_format_pattern($notification['pattern'], $notification['match_type']), grv('filter')), $notification['id']);
			form_selectable_cell(filter_value($notification['source'] == 'core' ? __('Core') : $notification['source'], grv('filter')), $notification['id']);
			form_selectable_cell($notification['enabled'] == 'on' ? __('Enabled') : "<span class='deviceDisabled'>" . __('Disabled') . '</span>', $notification['id']);
			form_selectable_ecell($intervals[(int) $notification['frequency']], $notification['id'], '', 'right');
			form_selectable_cell(number_format_i18n($notification['instances'], -1), $notification['id'], '', 'right');
			form_selectable_ecell($notification['last_sent'] > 0 ? date('Y-m-d H:i:s', $notification['last_sent']) : __('Never'), $notification['id'], '', 'right');
			form_selectable_cell(number_format_i18n($notification['total_logged'], -1), $notification['id'], '', 'right');
			form_selectable_cell(number_format_i18n($notification['total_sent'], -1), $notification['id'], '', 'right');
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
