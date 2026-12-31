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

/* get the format files */
$formats = reports_get_format_files();

$fields_reports_edit = array(
	'genhead' => array(
		'friendly_name' => __('General Settings'),
		'method' => 'spacer',
		'collapsible' => 'true'
		),
	'name' => array(
		'friendly_name' => __('Report Name'),
		'method' => 'textbox',
		'default' => __('New Report'),
		'description' => __('Give this Report a descriptive Name'),
		'max_length' => 99,
		'value' => '|arg1:name|'
		),
	'enabled' => array(
		'friendly_name' => __('Enable Report'),
		'method' => 'checkbox',
		'default' => '',
		'description' => __('Check this box to enable this Report.'),
		'value' => '|arg1:enabled|',
		'form_id' => false
		),
	'formathead' => array(
		'friendly_name' => __('Output Formatting'),
		'method' => 'spacer',
		'collapsible' => 'true'
		),
	'cformat' => array(
		'friendly_name' => __('Use Custom Format HTML'),
		'method' => 'checkbox',
		'default' => '',
		'description' => __('Check this box if you want to use custom html and CSS for the report.'),
		'value' => '|arg1:cformat|',
		'form_id' => false
		),
	'format_file' => array(
		'friendly_name' => __('Format File to Use'),
		'method' => 'drop_array',
		'default' => 'default.format',
		'description' => __('Choose the custom html wrapper and CSS file to use.  This file contains both html and CSS to wrap around your report.  If it contains more than simply CSS, you need to place a special <REPORT> tag inside of the file.  This format tag will be replaced by the report content.  These files are located in the \'formats\' directory.'),
		'value' => '|arg1:format_file|',
		'array' => $formats
		),
	'font_size' => array(
		'friendly_name' => __('Default Text Font Size'),
		'description' => __('Defines the default font size for all text in the report including the Report Title.'),
		'default' => 16,
		'method' => 'drop_array',
		'array' => array(7 => 7, 8 => 8, 10 => 10, 12 => 12, 14 => 14, 16 => 16, 18 => 18, 20 => 20, 24 => 24, 28 => 28, 32 => 32),
		'value' => '|arg1:font_size|'
		),
	'alignment' => array(
		'friendly_name' => __('Default Object Alignment'),
		'description' => __('Defines the default Alignment for Text and Graphs.'),
		'default' => 0,
		'method' => 'drop_array',
		'array' => $alignment,
		'value' => '|arg1:alignment|'
		),
	'graph_linked' => array(
		'friendly_name' => __('Graph Linked'),
		'method' => 'checkbox',
		'default' => '',
		'description' => __('Should the Graphs be linked back to the Cacti site?'),
		'value' => '|arg1:graph_linked|'
		),
	'graphhead' => array(
		'friendly_name' => __('Graph Settings'),
		'method' => 'spacer',
		'collapsible' => 'true'
		),
	'graph_columns' => array(
		'friendly_name' => __('Graph Columns'),
		'method' => 'drop_array',
		'default' => '1',
		'array' => array(1 => 1, 2, 3, 4, 5),
		'description' => __('The number of Graph columns.'),
		'value' => '|arg1:graph_columns|'
		),
	'graph_width' => array(
		'friendly_name' => __('Graph Width'),
		'method' => 'drop_array',
		'default' => '300',
		'array' => array(100 => 100, 150 => 150, 200 => 200, 250 => 250, 300 => 300, 350 => 350, 400 => 400, 500 => 500, 600 => 600, 700 => 700, 800 => 800, 900 => 900, 1000 => 1000),
		'description' => __('The Graph width in pixels.'),
		'value' => '|arg1:graph_width|'
		),
	'graph_height' => array(
		'friendly_name' => __('Graph Height'),
		'method' => 'drop_array',
		'default' => '125',
		'array' => array(75 => 75, 100 => 100, 125 => 125, 150 => 150, 175 => 175, 200 => 200, 250 => 250, 300 => 300),
		'description' => __('The Graph height in pixels.'),
		'value' => '|arg1:graph_height|'
		),
	'thumbnails' => array(
		'friendly_name' => __('Thumbnails'),
		'method' => 'checkbox',
		'default' => '',
		'description' => __('Should the Graphs be rendered as Thumbnails?'),
		'value' => '|arg1:thumbnails|'
		),
	'freqhead' => array(
		'friendly_name' => __('Email Frequency'),
		'method' => 'spacer',
		'collapsible' => 'true'
		),
	'mailtime' => array(
		'friendly_name' => __('Next Timestamp for Sending Mail Report'),
		'description' => __('Start time for [first|next] mail to take place. All future mailing times will be based upon this start time. A good example would be 2:00am. The time must be in the future.  If a fractional time is used, say 2:00am, it is assumed to be in the future.'),
		'default' => 0,
		'method' => 'textbox',
		'size' => 20,
		'max_length' => 20,
		'value' => '|arg1:mailtime|'
		),
	'intrvl' => array(
		'friendly_name' => __('Report Interval'),
		'description' => __('Defines a Report Frequency relative to the given Mailtime above.') . '<br>' .
			__('e.g. \'Week(s)\' represents a weekly Reporting Interval.'),
		'default' => REPORTS_SCHED_INTVL_DAY,
		'method' => 'drop_array',
		'array' => $reports_interval,
		'value' => '|arg1:intrvl|'
		),
	'count' => array(
		'friendly_name' => __('Interval Frequency'),
		'description' => __('Based upon the Timespan of the Report Interval above, defines the Frequency within that Interval.') . '<br>' .
			__('e.g. If the Report Interval is \'Month(s)\', then \'2\' indicates Every \'2 Month(s) from the next Mailtime.\' Lastly, if using the Month(s) Report Intervals, the \'Day of Week\' and the \'Day of Month\' are both calculated based upon the Mailtime you specify above.'),
		'default' => REPORTS_SCHED_COUNT,
		'method' => 'textbox',
		'size' => 10,
		'max_length' => 10,
		'value' => '|arg1:count|'
		),
	'emailhead' => array(
		'friendly_name' => __('Email Sender/Receiver Details'),
		'method' => 'spacer',
		'collapsible' => 'true'
		),
	'subject' => array(
		'friendly_name' => __('Subject'),
		'method' => 'textbox',
		'default' => __('Cacti Report'),
		'description' => __('This value will be used as the default Email subject.  The report name will be used if left blank.'),
		'max_length' => 255,
		'value' => '|arg1:subject|'
		),
	'from_name' => array(
		'friendly_name' => __('From Name'),
		'method' => 'textbox',
		'default' => read_config_option('settings_from_name'),
		'description' => __('This Name will be used as the default E-mail Sender'),
		'max_length' => 255,
		'value' => '|arg1:from_name|'
		),
	'from_email' => array(
		'friendly_name' => __('From Email Address'),
		'method' => 'textbox',
		'default' => read_config_option('settings_from_email'),
		'description' => __('This Address will be used as the E-mail Senders address'),
		'max_length' => 255,
		'value' => '|arg1:from_email|'
		),
	'email' => array(
		'friendly_name' => __('To Email Address(es)'),
		'method' => 'textarea',
		'textarea_rows' => '5',
		'textarea_cols' => '60',
		'class' => 'textAreaNotes',
		'default' => '',
		'description' => __('Please separate multiple addresses by comma (,)'),
		'max_length' => 255,
		'value' => '|arg1:email|'
		),
	'bcc' => array(
		'friendly_name' => __('BCC Address(es)'),
		'method' => 'textarea',
		'textarea_rows' => '5',
		'textarea_cols' => '60',
		'class' => 'textAreaNotes',
		'default' => '',
		'description' => __('Blind carbon copy. Please separate multiple addresses by comma (,)'),
		'max_length' => 255,
		'value' => '|arg1:bcc|'
		),
	'attachment_type' => array(
		'friendly_name' => __('Image attach type'),
		'method' => 'drop_array',
		'default' => read_config_option('reports_default_image_format'),
		'description' => __('Select one of the given Types for the Image Attachments'),
		'value' => '|arg1:attachment_type|',
		'array' => $attach_types
		),
);

/**
 * Updates the sequence of report items based on the provided order. This function validates the
 * input, retrieves the report items from the request, and updates their sequence in the database.
 * Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_item_dnd() {
	/* ================= Input validation ================= */
	get_filter_request_var('id');
	/* ================= Input validation ================= */

	if (!cacti_authorize_resource($_SESSION['sess_user_id'], (int) get_request_var('id'), 'reports')) {
		return;
	}

	$continue = true;

	if (isset_request_var('report_item') && is_array(get_nfilter_request_var('report_item'))) {
        $report_items = get_nfilter_request_var('report_item');

        if (cacti_sizeof($report_items)) {
            $sequence = 1;
            foreach($report_items as $item) {
                $item_id = str_replace('line', '', $item);
                input_validate_input_number($item_id);

                db_execute_prepared('UPDATE reports_items
                    SET sequence = ?
                    WHERE id = ?
					AND report_id = ?',
                    array($sequence, $item_id, get_request_var('id')));

                $sequence++;
            }
        }
    }
}

/**
 * Checks a comma separated list of report email addresses the way the mailer
 * reads them. A name without a domain is a local sendmail recipient.
 *
 * @param string $emails The address list, which may be empty.
 *
 * @return bool True when every address in the list can be mailed.
 */
function reports_email_list_valid($emails) {
	foreach (explode(',', $emails) as $email) {
		if (trim($email) == '') {
			continue;
		}

		$address = split_emaildetail($email)['email'];

		if ($address == '' || preg_match('/[\s<>"\';]/', $address) || (strpos($address, '@') !== false && split_emaildetail($address)['email'] == '')) {
			return false;
		}
	}

	return true;
}

/**
 * Save the report form data. This function handles the saving of report form data, including
 * validation and database operations. It processes both the main report and individual report
 * items. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_form_save() {
	csrf_require_post();

	global $config, $messages;

	if (isset_request_var('save_component_report')) {
		/* ================= input validation ================= */
		get_filter_request_var('id');
		get_filter_request_var('font_size');
		get_filter_request_var('graph_width');
		get_filter_request_var('graph_height');
		get_filter_request_var('graph_columns');
		/* ==================================================== */
		$now = time();

		if (isempty_request_var('id')) {
			$save['user_id'] = $_SESSION['sess_user_id'];
		} else {
			if (!cacti_authorize_resource($_SESSION['sess_user_id'], (int) get_nfilter_request_var('id'), 'reports')) {
				raise_message('permission_denied');
				header('Location: ' . get_reports_page());

				exit;
			}

			$save['user_id'] = db_fetch_cell_prepared('SELECT user_id FROM reports WHERE id = ?', array(get_nfilter_request_var('id')));
		}

		$save['id']            = get_nfilter_request_var('id');
		$save['name']          = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
		$save['email']         = form_input_validate(get_nfilter_request_var('email'), 'email', '', false, 3);
		$save['enabled']       = (isset_request_var('enabled') ? 'on' : '');

		$save['cformat']       = (isset_request_var('cformat') ? 'on' : '');
		$save['format_file']   = basename(get_nfilter_request_var('format_file'));
		$save['font_size']     = form_input_validate(get_nfilter_request_var('font_size'), 'font_size', '^[0-9]+$', false, 3);
		$save['alignment']     = form_input_validate(get_nfilter_request_var('alignment'), 'alignment', '^[0-9]+$', false, 3);
		$save['graph_linked']  = (isset_request_var('graph_linked') ? 'on' : '');

		$save['graph_columns'] = form_input_validate(get_nfilter_request_var('graph_columns'), 'graph_columns', '^[0-9]+$', false, 3);
		$save['graph_width']   = form_input_validate(get_nfilter_request_var('graph_width'), 'graph_width', '^[0-9]+$', false, 3);
		$save['graph_height']  = form_input_validate(get_nfilter_request_var('graph_height'), 'graph_height', '^[0-9]+$', false, 3);
		$save['thumbnails']    = form_input_validate((isset_request_var('thumbnails') ? get_nfilter_request_var('thumbnails'):''), 'thumbnails', '', true, 3);

		/* only an interval the schedule knows, which the report list can name */
		$intervals = array(REPORTS_SCHED_INTVL_MINUTE, REPORTS_SCHED_INTVL_HOUR, REPORTS_SCHED_INTVL_DAY, REPORTS_SCHED_INTVL_WEEK,
			REPORTS_SCHED_INTVL_MONTH_DAY, REPORTS_SCHED_INTVL_MONTH_WEEKDAY, REPORTS_SCHED_INTVL_YEAR);

		$save['intrvl']        = form_input_validate(get_nfilter_request_var('intrvl'), 'intrvl', '^(' . implode('|', $intervals) . ')$', false, 3);
		$save['count']         = form_input_validate(get_nfilter_request_var('count'), 'count', '^[1-9][0-9]*$', false, 3);
		$save['offset']        = '0';

		/* adjust mailtime according to rules */
		$timestamp = strtotime(get_nfilter_request_var('mailtime'));
		if ($timestamp === false) {
			/* an unreadable time fails the mailtime validation below rather than becoming now */
			$timestamp = get_nfilter_request_var('mailtime');
		} elseif (($timestamp + read_poller_interval()) < $now) {
			$timestamp += 86400;

			/* if the time is far into the past, make it the correct time, but tomorrow */
			if (($timestamp + read_poller_interval()) < $now) {
				$timestamp = strtotime('12:00am') + 86400 + date('H', $timestamp) * 3600 + date('i', $timestamp) * 60 + date('s', $timestamp);
			}

			raise_message('report_message', __('Date/Time moved to the same time Tomorrow'), MESSAGE_LEVEL_INFO);
		}

		$save['mailtime']     = form_input_validate($timestamp, 'mailtime', '^[0-9]+$', false, 3);

		if (get_nfilter_request_var('subject') != '') {
			$save['subject'] = get_nfilter_request_var('subject');
		} else {
			$save['subject'] = $save['name'];
		}

		$save['from_name']        = get_nfilter_request_var('from_name');
		$save['from_email']       = form_input_validate(get_nfilter_request_var('from_email'), 'from_email', '', true, 3);
		$save['bcc']              = form_input_validate(get_nfilter_request_var('bcc'), 'bcc', '', true, 3);

		foreach (array('email', 'from_email', 'bcc') as $field) {
			if (!reports_email_list_valid($save[$field]) || ($field == 'from_email' && strpos($save[$field], ',') !== false)) {
				raise_message(3);
				$_SESSION['sess_error_fields'][$field] = $field;
			}
		}

		$atype = get_nfilter_request_var('attachment_type');
		if (($atype != REPORTS_TYPE_INLINE_PNG) &&
			($atype != REPORTS_TYPE_INLINE_JPG) &&
			($atype != REPORTS_TYPE_INLINE_GIF) &&
			($atype != REPORTS_TYPE_ATTACH_PNG) &&
			($atype != REPORTS_TYPE_ATTACH_JPG) &&
			($atype != REPORTS_TYPE_ATTACH_GIF) &&
			($atype != REPORTS_TYPE_INLINE_PNG_LN) &&
			($atype != REPORTS_TYPE_INLINE_JPG_LN) &&
			($atype != REPORTS_TYPE_INLINE_GIF_LN)) {
			$atype = REPORTS_TYPE_INLINE_PNG;
		}

		$save['attachment_type']  = form_input_validate($atype, 'attachment_type', '^[0-9]+$', false, 3);
		$save['lastsent']         = 0;
		$save['retry_count']      = 0;
		$save['retry_time']       = 0;

		if (!is_error_message()) {
			$id = sql_save($save, 'reports');

			if ($id) {
				raise_message('reports_save');
			} else {
				raise_message('reports_save_failed');
			}
		}

		header('Location: ' . get_reports_page() . '?action=edit&header=false&id=' . (empty($id) ? get_nfilter_request_var('id') : $id));

		exit;
	} elseif (isset_request_var('save_component_report_item')) {
		/* ================= input validation ================= */
		get_filter_request_var('report_id');
		get_filter_request_var('id');
		/* ==================================================== */

		unset($_SESSION['sess_error_fields']);

		$save = array();

		$save['id']                = get_nfilter_request_var('id');
		$save['report_id']         = form_input_validate(get_nfilter_request_var('report_id'), 'report_id', '^[0-9]+$', false, 3);

		/* the destination report, and the existing item when editing, must belong to the user */
		if (!cacti_authorize_resource($_SESSION['sess_user_id'], (int) $save['report_id'], 'reports')) {
			raise_message('permission_denied');
			header('Location: ' . get_reports_page());
			exit;
		}

		if (!isempty_request_var('id')) {
			$existing_report_id = db_fetch_cell_prepared('SELECT report_id FROM reports_items WHERE id = ?', array($save['id']));

			if ($existing_report_id === false || !cacti_authorize_resource($_SESSION['sess_user_id'], (int) $existing_report_id, 'reports')) {
				raise_message('permission_denied');
				header('Location: ' . get_reports_page());
				exit;
			}
		}

		if (isempty_request_var('id')) {
			$save['sequence'] = db_fetch_cell_prepared('SELECT MAX(sequence)+1
				FROM reports_items
				WHERE report_id = ?',
				array(get_request_var('report_id')));
		} else {
			$save['sequence'] = form_input_validate(get_nfilter_request_var('sequence'), 'sequence', '^[0-9]+$', false, 3);
		}

		$save['item_type']         = (int) form_input_validate(get_nfilter_request_var('item_type'), 'item_type', '^[-0-9]+$', false, 3);
		$save['tree_id']           = (isset_request_var('tree_id') ? form_input_validate(get_nfilter_request_var('tree_id'), 'tree_id', '^[-0-9]+$', true, 3) : 0);
		$save['branch_id']         = (isset_request_var('branch_id') ? form_input_validate(get_nfilter_request_var('branch_id'), 'branch_id', '^[-0-9]+$', true, 3) : 0);
		$save['tree_cascade']      = (isset_request_var('tree_cascade') ? 'on':'');
		$save['graph_name_regexp'] = get_nfilter_request_var('graph_name_regexp');
		$save['site_id']           = (isset_request_var('site_id') ? form_input_validate(get_nfilter_request_var('site_id'), 'site_id', '^[-0-9]+$', true, 3) : 0);
		$save['host_template_id']  = (isset_request_var('host_template_id') ? form_input_validate(get_nfilter_request_var('host_template_id'), 'host_template_id', '^[-0-9]+$', true, 3) : 0);
		$save['host_id']           = (isset_request_var('host_id') ? form_input_validate(get_nfilter_request_var('host_id'), 'host_id', '^[-0-9]+$', true, 3) : 0);
		$save['graph_template_id'] = (isset_request_var('graph_template_id') ? form_input_validate(get_nfilter_request_var('graph_template_id'), 'graph_template_id', '^[-0-9]+$', true, 3) : 0);
		$save['local_graph_id']    = (isset_request_var('local_graph_id') ? form_input_validate(get_nfilter_request_var('local_graph_id'), 'local_graph_id', '^[0-9]+$', true, 3) : 0);
		$save['timespan']          = (isset_request_var('timespan') ? form_input_validate(get_nfilter_request_var('timespan'), 'timespan', '^[0-9]+$', true, 3) : 0);
		$save['item_text']         = (isset_request_var('item_text') ? form_input_validate(get_nfilter_request_var('item_text'), 'item_text', '', true, 3) : '');
		$save['align']             = (isset_request_var('align') ? form_input_validate(get_nfilter_request_var('align'), 'align', '^[0-9]+$', true, 3) : REPORTS_ALIGN_LEFT);
		$save['font_size']         = (isset_request_var('font_size') ? form_input_validate(get_nfilter_request_var('font_size'), 'font_size', '^[0-9]+$', true, 3) : REPORTS_FONT_SIZE);

		/* each item type needs the object it shows */
		if ($save['item_type'] == REPORTS_ITEM_GRAPH) {
			form_input_validate($save['local_graph_id'], 'local_graph_id', '^[1-9][0-9]*$', false, 3);
		} elseif ($save['item_type'] == REPORTS_ITEM_HOST) {
			form_input_validate($save['host_id'], 'host_id', '^[1-9][0-9]*$', false, 3);
		} elseif ($save['item_type'] == REPORTS_ITEM_TEXT && trim($save['item_text']) == '') {
			raise_message(3);
			$_SESSION['sess_error_fields']['item_text'] = 'item_text';
		}

		/* an item may only show what the user may view; its other fields only filter what it shows */
		$shown = array(
			REPORTS_ITEM_GRAPH => array('local_graph_id' => 'graph'),
			REPORTS_ITEM_HOST  => array('host_id' => 'device'),
			REPORTS_ITEM_TREE  => array('tree_id' => 'tree'),
		);

		foreach ($shown[$save['item_type']] ?? array() as $field => $type) {
			if ($save[$field] > 0 && !reports_item_object_allowed($type, $save[$field])) {
				raise_message(3);
				$_SESSION['sess_error_fields'][$field] = $field;
			}
		}

		/* a branch must belong to the selected tree and be one the user may see */
		if ($save['item_type'] == REPORTS_ITEM_TREE && $save['branch_id'] > 0 && !reports_item_branch_allowed($save['tree_id'], $save['branch_id'])) {
			raise_message(3);
			$_SESSION['sess_error_fields']['branch_id'] = 'branch_id';
		}

		if (!is_error_message()) {
			$item_id = sql_save($save, 'reports_items');

			reports_item_resequence($save['report_id']);

			if ($item_id) {
				raise_message('reports_item_save');
			} else {
				raise_message('reports_item_save_failed');
			}
		}

		header('Location: ' . get_reports_page() . '?action=item_edit&id=' . get_nfilter_request_var('report_id') . '&item_id=' . (empty($item_id) ? get_nfilter_request_var('id') : $item_id));
	} else {
		header('Location: ' . get_reports_page() . '?header=false');
	}

	exit;
}


/* ------------------------
 The 'actions' function
 ------------------------ */
/**
 * ------------------------ The 'actions' function ------------------------. Used as part of
 * Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_form_actions() {
	global $config, $reports_actions;

	/* ================= input validation ================= */
	get_filter_request_var('drp_action');
	/* ==================================================== */

	/* if we are to save this form, instead of display it */
	if (isset_request_var('selected_items')) {
		csrf_require_post();

		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		/* Drop any report id the current user is not authorised to mutate so
		 * every action branch below runs only on rows owned by the caller or
		 * accessible to a reports admin (realm 21). */
		if (is_array($selected_items)) {
			$selected_items = array_values(array_filter(
				$selected_items,
				function ($rid) {
					return cacti_authorize_resource($_SESSION['sess_user_id'], (int) $rid, 'reports');
				}
			));

			if (cacti_sizeof($selected_items) === 0) {
				$selected_items = false;
			}
		}

		if ($selected_items != false) {
			if (get_nfilter_request_var('drp_action') == REPORTS_DELETE) { // delete
				db_execute_prepared('DELETE FROM reports WHERE id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
				db_execute_prepared('DELETE FROM reports_items WHERE report_id IN (' . implode(',', array_fill(0, cacti_sizeof($selected_items), '?')) . ')', $selected_items);
			} elseif (get_nfilter_request_var('drp_action') == REPORTS_OWN) { // take ownership
				for ($i=0;($i<cacti_count($selected_items));$i++) {
					reports_log(__FUNCTION__ . ', takeown: ' . $selected_items[$i] . ' user: ' . $_SESSION['sess_user_id'], false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

					db_execute_prepared('UPDATE reports
						SET user_id = ?
						WHERE id = ?',
						array($_SESSION['sess_user_id'], $selected_items[$i]));
				}
			} elseif (get_nfilter_request_var('drp_action') == REPORTS_DUPLICATE) { // duplicate
				for ($i=0;($i<cacti_count($selected_items));$i++) {
					reports_log(__FUNCTION__ . ', duplicate: ' . $selected_items[$i] . ' name: ' . get_nfilter_request_var('name_format'), false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

					duplicate_reports($selected_items[$i], get_nfilter_request_var('name_format'));
				}
			} elseif (get_nfilter_request_var('drp_action') == REPORTS_ENABLE) { // enable
				for ($i=0;($i<cacti_count($selected_items));$i++) {
					reports_log(__FUNCTION__ . ', enable: ' . $selected_items[$i], false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

					db_execute_prepared('UPDATE reports
						SET enabled="on", retry_count = 0, retry_time = 0
						WHERE id = ?',
						array($selected_items[$i]));
				}
			} elseif (get_nfilter_request_var('drp_action') == REPORTS_DISABLE) { // disable
				for ($i=0;($i<cacti_count($selected_items));$i++) {
					reports_log(__FUNCTION__ . ', disable: ' . $selected_items[$i], false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

					db_execute_prepared('UPDATE reports
						SET enabled=""
						WHERE id = ?',
						array($selected_items[$i]));
				}
			} elseif (get_nfilter_request_var('drp_action') == REPORTS_SEND_NOW) { // send now
				$message = '';

				for ($i=0;($i<cacti_count($selected_items));$i++) {
					reports_send($selected_items[$i]);
				}
			}
		}

		/* ReportIt's reports, listed on this page next to the classic ones */
		if (reports_reportit_available()) {
			reports_reportit_form_actions(get_nfilter_request_var('drp_action'));
		}

		force_session_data();

		header('Location: ' . get_reports_page() . '?header=false');
		exit;
	}

	/* setup some variables */
	$reports_list = ''; $i = 0;
	$reportit     = reports_reportit_available();
	/* loop through each of the graphs selected on the previous page and get more info about them */
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			/* ================= input validation ================= */
			input_validate_input_number($matches[1]);
			/* ==================================================== */

			/* list, and post back, only the reports the action branch above will act on */
			if (!cacti_authorize_resource($_SESSION['sess_user_id'], (int) $matches[1], 'reports')) {
				continue;
			}

			$reports_list .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM reports WHERE id = ?', array($matches[1]))) . '</li>';

			$reports_array[$i] = $matches[1];

			$i++;
		} elseif (preg_match('/^chk_reportit_([0-9]+)$/', $var, $matches) && $reportit && reports_reportit_authorized((int) $matches[1])) {
			$reports_list .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM plugin_reportit_reports WHERE id = ?', array($matches[1]))) . '</li>';

			$reportit_array[] = $matches[1];
		}
	}

	general_header();

	form_start(get_reports_page(), 'report');

	html_start_box(escape_page_action(reports_page_actions(), get_nfilter_request_var('drp_action')), '60%', '', '3', 'center', '');

	if (!isset($reports_array) && !isset($reportit_array)) {
		raise_message(40);
		header('Location: ' . get_reports_page() . '?header=false');
		exit;
	} else {
		$save_html = "<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' name='save'>";

		if (get_nfilter_request_var('drp_action') == REPORTS_DELETE) { // delete
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to delete the following Report(s).') . "</p>
					<div class='itemlist'><ul>$reports_list</ul></div>
				</td>
			</tr>\n";
		} elseif ((is_reports_admin() || ($reportit && reports_reportit_access() == 'admin')) && get_nfilter_request_var('drp_action') == REPORTS_OWN) { // take ownership
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to take ownership of the following Report(s).') . "</p>
					<div class='itemlist'><ul>$reports_list</ul></div>
				</td>
			</tr>\n";
		} elseif (get_nfilter_request_var('drp_action') == REPORTS_DUPLICATE) { // duplicate
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to duplicate the following Report(s).  You may optionally change the title for the new Reports') . ".</p>
					<div class='itemlist'><ul>$reports_list</ul></div>
					<p>" . __('Name Format:') . "<br>\n";

			form_text_box('name_format', '<name> (1)', '', '255', '30', 'text');

			print "</p>
				</td>
			</tr>\n";
		} elseif (get_nfilter_request_var('drp_action') == REPORTS_ENABLE) { // enable
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to enable the following Report(s).') . "</p>
					<div class='itemlist'><ul>$reports_list</ul></div>
					<p>" . __('Please be certain that those Report(s) have successfully been tested first!') . "</p>
				</td>
			</tr>\n";
		} elseif (get_nfilter_request_var('drp_action') == REPORTS_DISABLE) { // disable
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to disable the following Reports.') . "</p>
					<div class='itemlist'><ul>$reports_list</ul></div>
				</td>
			</tr>\n";
		} elseif (get_nfilter_request_var('drp_action') == REPORTS_SEND_NOW) { // send now
			print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to send the following Report(s) now.') . "</p>
					<div class='itemlist'><ul>$reports_list</ul></div>
				</td>
			</tr>\n";
		}
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($reports_array) ? serialize($reports_array) : '') . "'>
			<input type='hidden' name='selected_reportit' value='" . (isset($reportit_array) ? serialize($reportit_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . html_escape(get_nfilter_request_var('drp_action')) . "'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . ($save_html == '' ? __esc('Return') : __esc('Cancel')) . "' name='cancel'>
			$save_html
		</td>
	</tr>\n";

	html_end_box();

	form_end();

	bottom_footer();
}

/* --------------------------
 Report Item Functions
 -------------------------- */
/**
 * -------------------------- Report Item Functions --------------------------. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $id The ID of the report to be sent.
 *
 * @return void No value is returned.
 */
function reports_send($id) {
	global $config;

	/* ================= input validation ================= */
	input_validate_input_number($id);
	/* ==================================================== */

	$report = db_fetch_row_prepared('SELECT *
		FROM reports
		WHERE id = ?',
		array($id));

	if (!cacti_sizeof($report)) {
		/* set error condition */
	} elseif ($report['user_id'] == $_SESSION['sess_user_id'] || is_realm_allowed(21)) {
		reports_log(__FUNCTION__ . ', send now, report_id: ' . $id, false, 'REPORTS TRACE', POLLER_VERBOSITY_MEDIUM);

		/* use report name as default EMail title */
		if ($report['subject'] == '') {
			$report['subject'] = $report['name'];
		}

		if ($report['email'] == '') {
			raise_message('report_message', __('Unable to send Report \'%s\'.  Please set destination e-mail addresses',  $report['name']), MESSAGE_LEVEL_ERROR);
		} elseif ($report['subject'] == '') {
			raise_message('report_message', __('Unable to send Report \'%s\'.  Please set an e-mail subject',  $report['name']), MESSAGE_LEVEL_ERROR);
		} elseif ($report['from_name'] == '') {
			raise_message('report_message', __('Unable to send Report \'%s\'.  Please set an e-mail From Name',  $report['name']), MESSAGE_LEVEL_ERROR);
		} elseif ($report['from_email'] == '') {
			raise_message('report_message', __('Unable to send Report \'%s\'.  Please set an e-mail from address',  $report['name']), MESSAGE_LEVEL_ERROR);
		} else {
			generate_report($report, true);
		}
	}
}

/**
 * Moves a report item down in the order. This function validates the input parameters and then
 * calls the move_item_down function to move the specified report item down in the order within
 * the report. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_item_movedown() {
	/* ================= input validation ================= */
	get_filter_request_var('item_id');
	get_filter_request_var('id');
	/* ==================================================== */

	if (!cacti_authorize_resource($_SESSION['sess_user_id'], (int) get_request_var('id'), 'reports')) {
		return;
	}

	move_item_down('reports_items', get_request_var('item_id'), 'report_id=' . get_request_var('id'));
}

/**
 * Moves a report item up in the order. This function handles the movement of a report item up in
 * the order within the reports_items table. It retrieves the item_id and id from the request
 * variables, and then calls the move_item_up function to perform the actual movement. Used as
 * part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_item_moveup() {
	/* ================= input validation ================= */
	get_filter_request_var('item_id');
	get_filter_request_var('id');
	/* ==================================================== */

	if (!cacti_authorize_resource($_SESSION['sess_user_id'], (int) get_request_var('id'), 'reports')) {
		return;
	}

	move_item_up('reports_items', get_request_var('item_id'), 'report_id=' . get_request_var('id'));
}

/**
 * Removes a report item from the database. This function deletes a report item from the
 * `reports_items` table based on the provided `item_id`. The `item_id` is retrieved from the
 * request variables. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_item_remove() {
	/* ================= input validation ================= */
	get_filter_request_var('item_id');
	/* ==================================================== */

	$item_id = (int) get_request_var('item_id');

	if (!cacti_authorize_resource($_SESSION['sess_user_id'], $item_id, 'report_item')) {
		return;
	}

	db_execute_prepared('DELETE FROM reports_items WHERE id = ?', array($item_id));
}

/**
 * Resequence the items of a report based on their current sequence. This function fetches all
 * items of a given report, ordered by their current sequence, and then updates each item's
 * sequence to ensure they are sequentially numbered starting from 1. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $report_id The ID of the report whose items need to be resequenced.
 *
 * @return void No value is returned.
 */
function reports_item_resequence($report_id) {
	$items = db_fetch_assoc_prepared('SELECT *
		FROM reports_items
		WHERE report_id = ?
		ORDER BY sequence',
		array($report_id));

	if (cacti_sizeof($items)) {
		$sequence = 1;

		foreach($items as $i) {
			db_execute_prepared('UPDATE reports_items
				SET sequence = ?
				WHERE id = ?',
				array($sequence, $i['id']));

			$sequence++;
		}
	}
}

/**
 * Validates and stores report item request variables in the session. This function performs input
 * validation and session storage for various report item request variables. It checks if the
 * request variables have changed and validates them against the database. If any validation
 * fails, it resets the corresponding request variables. Used as part of Cacti's lib
 * functionality.
 *
 * @return string JSON encoded array of reset request variables.
 */
function reports_item_validate() {
	/* ================= input validation and session storage ================= */
	$filters = array(
		'tree_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		),
		'branch_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		),
		'site_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		),
		'host_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		),
		'host_template_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		),
		'graph_template_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		),
		'local_graph_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '0'
		)
	);

	$changed = array();

	foreach($filters as $item => $filter) {
		if (isset($_SESSION['sess_report_item_' . $item])) {
			if (isset_request_var($item)) {
				if ($_SESSION['sess_report_item_' . $item] != get_nfilter_request_var($item)) {
					$changed[$item] = true;
				}
			}
		}
	}

	validate_store_request_vars($filters, 'sess_report_item');
	/* ================= input validation ================= */

	$reset = array();

	if (cacti_sizeof($changed)) {
		foreach($changed as $id => $value) {
			switch($id) {
			case 'host_id':
				if (get_request_var('host_id') != '-1') {
					if (get_request_var('local_graph_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT id
							FROM graph_local
							WHERE host_id = ?
							AND id = ?',
							array(get_request_var('host_id'), get_request_var('local_graph_id')));

						if (empty($valid)) {
							$reset['local_graph_id'] = true;
						}
					}

					if (get_request_var('host_template_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT id
							FROM host
							WHERE host_template_id = ?
							AND id = ?',
							array(get_request_var('host_template_id'), get_request_var('host_id')));

						if (empty($valid)) {
							$reset['host_template_id'] = true;
						}
					}

					if (get_request_var('graph_template_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT id
							FROM graph_local
							WHERE graph_template_id = ?
							AND host_id = ?',
							array(get_request_var('graph_template_id'), get_request_var('host_id')));

						if (empty($valid)) {
							$reset['graph_template_id'] = true;
						}
					}

					if (get_request_var('site_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT id
							FROM host
							WHERE site_id = ?
							AND id = ?',
							array(get_request_var('site_id'), get_request_var('host_id')));

						if (empty($valid)) {
							$reset['site_id'] = true;
						}
					}
				}

				break;
			case 'site_id':
				if (get_request_var('site_id') != '-1') {
					if (get_request_var('host_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT id
							FROM host
							WHERE site_id = ?
							AND id = ?',
							array(get_request_var('site_id'), get_request_var('host_id')));

						if (empty($valid)) {
							$reset['host_id'] = true;
						}
					}

					if (get_request_var('local_graph_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT gl.id
							FROM graph_local AS gl
							INNER JOIN host AS h
							ON gl.host_id = h.id
							WHERE site_id = ?
							AND gl.id = ?',
							array(get_request_var('site_id'), get_request_var('local_graph_id')));

						if (empty($valid)) {
							$reset['local_graph_id'] = true;
						}
					}
				}

				break;
			case 'host_template_id':
				if (get_request_var('host_template_id') != '-1') {
					if (get_request_var('local_graph_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT gl.id
							FROM graph_local AS gl
							INNER JOIN host AS h
							ON gl.host_id = h.id
							WHERE host_template_id = ?
							AND gl.id = ?',
							array(get_request_var('host_template_id'), get_request_var('local_graph_id')));

						if (empty($valid)) {
							$reset['local_graph_id'] = true;
						}
					}

					if (get_request_var('host_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT id
							FROM host
							WHERE host_template_id = ?
							AND id = ?',
							array(get_request_var('host_template_id'), get_request_var('host_id')));

						if (empty($valid)) {
							$reset['host_id'] = true;
						}
					}
				}

				break;
			case 'graph_template_id':
				if (get_request_var('graph_template_id') != '-1') {
					if (get_request_var('local_graph_id') > 0) {
						$valid = db_fetch_cell_prepared('SELECT id
							FROM graph_local
							WHERE graph_template_id = ?
							AND id = ?',
							array(get_request_var('graph_template_id'), get_request_var('local_graph_id')));

						if (empty($valid)) {
							$reset['local_graph_id'] = true;
						}
					}
				}

				break;
			}
		}
	}

	return json_encode($reset);
}

/**
 * Checks whether the current user may view the graph, device, graph template or tree a report
 * item uses. A tree must also be published, as in the tree navigation, which shows a tree that
 * is not published to no user. Used as part of Cacti's lib functionality.
 *
 * @param string $type The object type: graph, device, graph_template or tree.
 * @param int    $id   The id of the object.
 *
 * @return bool True when the user may view the object.
 */
function reports_item_object_allowed($type, $id) {
	switch ($type) {
		case 'graph':
			return is_graph_allowed($id);
		case 'device':
			return is_device_allowed($id);
		case 'graph_template':
			return is_graph_template_allowed($id);
		default:
			return is_tree_allowed($id) && db_fetch_cell_prepared('SELECT enabled FROM graph_tree WHERE id = ?', array($id)) == 'on';
	}
}

/**
 * Checks whether a report item's branch belongs to the item's tree, which the item must be
 * allowed to use, and is one the current user may see in that tree. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $tree_id   The id of the item's tree.
 * @param int $branch_id The id of the item's branch.
 *
 * @return bool True when the branch may be used and named.
 */
function reports_item_branch_allowed($tree_id, $branch_id) {
	$branch_tree = db_fetch_cell_prepared('SELECT graph_tree_id
		FROM graph_tree_items
		WHERE id = ?',
		array($branch_id));

	if ($branch_tree === false || (int) $branch_tree !== (int) $tree_id || !reports_item_object_allowed('tree', $tree_id)) {
		return false;
	}

	if (is_tree_item_allowed($branch_id)) {
		return true;
	}

	/* the form also offers empty branches to a user without restrictions */
	return cacti_sizeof(get_allowed_branches('gt.id=' . (int) $tree_id . ' AND gti.id=' . (int) $branch_id)) > 0;
}

/**
 * Checks whether the branch of a report item is still in a tree. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $branch_id The id of the branch.
 *
 * @return bool True when the branch exists.
 */
function reports_item_branch_exists($branch_id) {
	return db_fetch_cell_prepared('SELECT id
		FROM graph_tree_items
		WHERE id = ?',
		array($branch_id)) > 0;
}

/**
 * Names the graph, device, graph template or tree a report item uses, Restricted when the
 * current user may not view it, or Deleted when it is gone. Used as part of Cacti's lib functionality.
 *
 * @param string $type The object type: graph, device, graph_template or tree.
 * @param int    $id   The id of the object.
 *
 * @return string The name to show.
 */
function reports_item_object_name($type, $id) {
	if ($id <= 0) {
		return $id == -1 ? __('Any') : __('None');
	}

	$sql = array(
		'graph'          => 'SELECT title_cache FROM graph_templates_graph WHERE local_graph_id = ?',
		'device'         => 'SELECT description FROM host WHERE id = ?',
		'graph_template' => 'SELECT name FROM graph_templates WHERE id = ?',
		'tree'           => 'SELECT name FROM graph_tree WHERE id = ?',
	);

	$name = db_fetch_cell_prepared($sql[$type], array($id));

	if ($name === false || $name === null) {
		return __('Deleted');
	}

	return reports_item_object_allowed($type, $id) ? $name : __('Restricted');
}

/**
 * Lists the sites a report item can filter by: Any, None and the sites holding a device the
 * current user may view, as the Site filters list them, or every site for a user who may view
 * every device. A saved site that is not listed is kept as Restricted or Deleted, so editing the
 * item does not select another site by itself. Used as part of Cacti's lib functionality.
 *
 * @param int $site_id The saved site of the report item.
 *
 * @return array The site names keyed by site id.
 */
function reports_item_sites($site_id = 0) {
	$sites = array(-1 => __('Any'), 0 => __('None'));

	if (read_config_option('auth_method') != 0 && !get_simple_device_perms($_SESSION['sess_user_id'])) {
		$sites += array_column(get_allowed_sites(), 'name', 'id');
	} else {
		$sites += array_column(db_fetch_assoc('SELECT id, name FROM sites ORDER BY name'), 'name', 'id');
	}

	if ($site_id > 0 && !isset($sites[$site_id])) {
		$exists = db_fetch_cell_prepared('SELECT name FROM sites WHERE id = ?', array($site_id));

		$sites[$site_id] = ($exists === false || $exists === null) ? __('Deleted') : __('Restricted');
	}

	return $sites;
}

/**
 * Edit a report item. This function handles the editing of a report item, including fetching
 * existing data, initializing form fields, and rendering the form for editing. Used as part of
 * Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_item_edit() {
	global $config, $item_types, $graph_timespans, $alignment;

	$trees           = array();
	$branches        = array();

	$report_item = array();
	$report_item['item_type']         = REPORTS_ITEM_GRAPH;
	$report_item['site_id']           = -1;
	$report_item['host_template_id']  = -1;
	$report_item['graph_template_id'] = -1;
	$report_item['host_id']           = -1;
	$report_item['tree_id']           = -1;

	if (isset_request_var('item_id') && get_filter_request_var('item_id') > 0) {
		$report_item = db_fetch_row_prepared('SELECT *
			FROM reports_items WHERE id = ?',
			array(get_request_var('item_id')));

		/* the item must belong to the requested report, and that report to the user */
		if (!cacti_sizeof($report_item) || $report_item['report_id'] != get_request_var('id') ||
			!cacti_authorize_resource($_SESSION['sess_user_id'], (int) $report_item['report_id'], 'reports')) {
			raise_message('permission_denied');
			header('Location: ' . get_reports_page());
			exit;
		}
	} else {
		if (!cacti_authorize_resource($_SESSION['sess_user_id'], (int) get_request_var('id'), 'reports')) {
			raise_message('permission_denied');
			header('Location: ' . get_reports_page());
			exit;
		}

		$report_item['report_id']      = get_request_var('id');
		$report_item['local_graph_id'] = 0;

		unset($_SESSION['sess_report_item_host_id']);
		unset($_SESSION['sess_report_item_host_template_id']);
		unset($_SESSION['sess_report_item_site_id']);
		unset($_SESSION['sess_report_item_graph_template_id']);
		unset($_SESSION['sess_report_item_local_graph_id']);
	}

	// Initialize for AutoComplete Values from existing Report Item
	$checks = array('graph_template_id', 'host_id');

	foreach($checks as $check) {
		if ($report_item[$check] == '-1') {
			switch($check) {
				case 'graph_template_id':
					$graph_template_description = __('Any');

					break;
				case 'host_id':
					$host_description = __('Any');

					break;
			}
		} elseif ($report_item[$check] == '0') {
			switch($check) {
				case 'graph_template_id':
					$graph_template_description = __('None');

					break;
				case 'host_id':
					$host_description = __('None');

					break;
			}
		} else {
			switch($check) {
				case 'graph_template_id':
					$graph_template_description = reports_item_object_name('graph_template', $report_item[$check]);

					break;
				case 'host_id':
					$host_description = reports_item_object_name('device', $report_item[$check]);

					break;
			}
		}
	}

	if ($report_item['local_graph_id'] > 0) {
		$title_cache = reports_item_object_name('graph', $report_item['local_graph_id']);
	} else {
		$title_cache = __('None');
	}

	// Get Tree Information
	$trees = array_rekey(
		get_allowed_trees(),
		'id', 'name'
	);

	// Get Branch Information
	// If the tree_id is not set, set the first tree and branch
	$sql_where = '';
	if ($report_item['tree_id'] > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . 'gt.id=' . $report_item['tree_id'];
	} elseif (cacti_sizeof($trees)) {
		foreach($trees as $id => $name) {
			$report_item['tree_id'] = $id;
			$sql_where .= ($sql_where != '' ? ' AND ':'') . 'gt.id=' . $report_item['tree_id'];
			break;
		}
	}

	if ($report_item['tree_id'] > 0) {
		$branches = array_rekey(
			get_allowed_branches($sql_where),
			'id', 'name'
		);
	} else {
		$branches = array();
	}

	/* keep a saved tree or branch that is not in the list, or the form would select another one by itself */
	if ($report_item['item_type'] == REPORTS_ITEM_TREE && !empty($report_item['id'])) {
		if ($report_item['tree_id'] > 0 && !isset($trees[$report_item['tree_id']])) {
			$trees[$report_item['tree_id']] = reports_item_object_name('tree', $report_item['tree_id']);
		}

		if ($report_item['branch_id'] > 0 && !isset($branches[$report_item['branch_id']])) {
			$branches[$report_item['branch_id']] = reports_item_branch_exists($report_item['branch_id']) ? __('Restricted') : __('Deleted');
		}
	}

	/* the classic theme lists every choice of a callback field, so list only those the user may view */
	$choices = array('host' => array(-1), 'graph_template' => array(-1), 'graph' => array(-1));

	if (get_selected_theme() == 'classic' || read_config_option('autocomplete') > 0) {
		$choices['host']           = array_merge($choices['host'], array_column(get_allowed_devices(), 'id'));
		$choices['graph_template'] = array_merge($choices['graph_template'], array_column(get_allowed_graph_templates(), 'id'));
		$choices['graph']          = array_merge($choices['graph'], array_column(get_allowed_graphs(), 'local_graph_id'));
	}

	foreach ($choices as $choice => $ids) {
		$choices[$choice] = implode(',', array_map('intval', $ids));
	}

	// Prepare the form with all data
	$fields_reports_item_edit = array(
		'item_type' => array(
			'friendly_name' => __('Type'),
			'method' => 'drop_array',
			'default' => REPORTS_ITEM_GRAPH,
			'description' => __('Item Type to be added.'),
			'value' => '|arg1:item_type|',
			'on_change' => 'toggle_item_type()',
			'array' => $item_types
		),
		'tree_id' => array(
			'friendly_name' => __('Graph Tree'),
			'method' => 'drop_array',
			'default' => REPORTS_TREE_NONE,
			'description' => __('Select a Tree to use.'),
			'value' => '|arg1:tree_id|',
			'on_change' => 'changeTree()',
			'array' => $trees
		),
		'branch_id' => array(
			'friendly_name' => __('Graph Tree Branch'),
			'method' => 'drop_array',
			'default' => REPORTS_TREE_NONE,
			'none_value' => __('All'),
			'description' => __('Select a Tree Branch to use for Graphs and Devices.  Devices will be considered as Branches.'),
			'value' => '|arg1:branch_id|',
			'array' => $branches
		),
		'tree_cascade' => array(
			'friendly_name' => __('Cascade to Branches'),
			'method' => 'checkbox',
			'default' => '',
			'description' => __('Should all Branch Graphs be rendered?'),
			'value' => '|arg1:tree_cascade|'
		),
		'site_id' => array(
			'friendly_name' => __('Site'),
			'method' => 'drop_array',
			'default' => 0,
			'description' => __('Select a Site to filter for Devices and Graphs.'),
			'value' => '|arg1:site_id|',
			'on_change' => 'changeSite()',
			'array' => reports_item_sites($report_item['site_id'])
		),
		'host_template_id' => array(
			'friendly_name' => __('Device Template'),
			'method' => 'drop_sql',
			'default' => REPORTS_HOST_NONE,
			'description' => __('Select a Device Template to use to filter for Devices or Graphs.'),
			'value' => '|arg1:host_template_id|',
			'on_change' => 'changeDeviceTemplate()',
			'sql' => "SELECT -1 AS id, '" . __('Any') . "' AS name UNION SELECT 0 AS id, '" . __('None') . "' AS name UNION (SELECT DISTINCT ht.id, ht.name FROM host_template AS ht INNER JOIN host AS h ON h.host_template_id=ht.id WHERE h.deleted = '' AND h.disabled = '' ORDER BY name)"
		),
		'host_id' => array(
			'friendly_name' => __('Device'),
			'method' => 'drop_callback',
			'description' => __('Select a Device to be used to filter for of select for Graphs in the case of a Device Type.'),
			'sql' => 'SELECT id, description as name FROM host WHERE id IN (' . $choices['host'] . ') ORDER BY name',
			'action' => 'ajax_hosts',
			'none_value' => __('None'),
			'on_change' => 'changeDevice()',
			'id' => $report_item['host_id'],
			'value' => $host_description
		),
		'graph_template_id' => array(
			'friendly_name' => __('Graph Template'),
			'method' => 'drop_callback',
			'description' => __('Select a Graph Template for the Device to be used to filter for or select Graphs in the case of a Device Type.'),
			'sql' => 'SELECT id, name FROM graph_templates WHERE id IN (' . $choices['graph_template'] . ') ORDER BY name',
			'action' => 'ajax_graph_template',
			'none_value' => __('None'),
			'on_change' => 'changeGraphTemplate()',
			'id' => $report_item['graph_template_id'],
			'value' => $graph_template_description
		),
		'graph_name_regexp' => array(
			'friendly_name' => __('Graph Name Regular Expression'),
			'method' => 'textbox',
			'default' => '',
			'description' => __('A Perl compatible regular expression (REGEXP) used to select Graphs to include from the Tree or Device.'),
			'max_length' => 255,
			'size' => 80,
			'value' => '|arg1:graph_name_regexp|'
		),
		'local_graph_id' => array(
			'friendly_name' => __('Graph Name'),
			'method' => 'drop_callback',
			'description' => __('The Graph to use for this report item.'),
			'sql' => 'SELECT local_graph_id AS id, title_cache AS name FROM graph_templates_graph WHERE local_graph_id IN (' . $choices['graph'] . ') ORDER BY title_cache',
			'action' => 'ajax_graphs',
			'none_value' => __('None'),
			'on_change' => 'changeGraph()',
			'id' => $report_item['local_graph_id'],
			'value' => $title_cache
		),
		'timespan' => array(
			'friendly_name' => __('Graph Timespan'),
			'method' => 'drop_array',
			'default' => GT_LAST_DAY,
			'description' => __('The Graph End time will be set to the scheduled report send time.  So, if you wish the end time on the various Graphs to be midnight, ensure you send the report at midnight.  The Graph Start time will be the End Time minus the Graph Timespan.'),
			'array' => $graph_timespans,
			'value' => '|arg1:timespan|'
		),
		'align' => array(
			'friendly_name' => __('Alignment'),
			'method' => 'drop_array',
			'default' => REPORTS_ALIGN_LEFT,
			'description' => __('Alignment of the Item'),
			'value' => '|arg1:align|',
			'array' => $alignment
		),
		'item_text' => array(
			'friendly_name' => __('Fixed Text'),
			'method' => 'textbox',
			'default' => '',
			'description' => __('Enter descriptive Text'),
			'max_length' => 255,
			'value' => '|arg1:item_text|'
		),
		'font_size' => array(
			'friendly_name' => __('Font Size'),
			'method' => 'drop_array',
			'default' => REPORTS_FONT_SIZE,
			'array' => array(7 => 7, 8 => 8, 10 => 10, 12 => 12, 14 => 14, 16 => 16, 18 => 18, 20 => 20, 24 => 24, 28 => 28, 32 => 32),
			'description' => __('Font Size of the Item'),
			'value' => '|arg1:font_size|'
		),
		'sequence' => array(
			'method' => 'view',
			'friendly_name' => __('Sequence'),
			'description' => __('Sequence of Item.'),
			'value' => '|arg1:sequence|'
		),
	);

	// fetch the current report record
	$report = db_fetch_row_prepared('SELECT *
		FROM reports
		WHERE id = ?',
		array(get_filter_request_var('id')));

	# if an existing item was requested, fetch data for it
	if (isset_request_var('item_id') && (get_filter_request_var('item_id') > 0)) {
		$header_label = __esc('Report Item [edit Report: %s]', $report['name']);
	} else {
		$header_label = __esc('Report Item [new Report: %s]', $report['name']);
	}

	/* set the default item alignment and size */
	$fields_reports_item_edit['align']['default']     = $report['alignment'];
	$fields_reports_item_edit['font_size']['default'] = $report['font_size'];

	/* draw the tabs */
	set_request_var('tab', 'items');
	reports_tabs(get_request_var('id'));

	form_start(get_current_page(), 'chk');

	# ready for displaying the fields
	html_start_box($header_label, '100%', true, '3', 'center', get_reports_page() . '?action=item_edit&id=' . get_request_var('id'));

	draw_edit_form(
		array(
			'config' => array('no_form_tag' => true),
			'fields' => inject_form_variables($fields_reports_item_edit, (isset($report_item) ? $report_item : array()))
		)
	);

	html_end_box(true, true);

	form_hidden_box('id', (isset($report_item['id']) ? $report_item['id'] : '0'), '');
	form_hidden_box('report_id', (isset($report_item['report_id']) ? $report_item['report_id'] : '0'), '');
	form_hidden_box('save_component_report_item', '1', '');

	form_save_button(get_reports_page() . '?action=edit&tab=items&id=' . get_request_var('id'), 'return');

	print "<table id='graphdiv' style='text-align:center;width:100%;display:none;'><tr><td class='center' style='padding:5px' id='graph'></td></tr></table>";

	if (isset($report_item['item_type']) && $report_item['item_type'] == REPORTS_ITEM_GRAPH) {
		$timespan = array();
		# get config option for first-day-of-the-week
		$first_weekdayid = read_user_setting('first_weekdayid');
		# get start/end time-since-epoch for actual time (now()) and given current-session-timespan
		if (isset($report_item['timespan'])) {
			$current_ts = $report_item['timespan'];
		} else {
			$current_ts = 7;
		}

		get_timespan($timespan, time(), $current_ts, $first_weekdayid);
	}

	/* don't cache previews */
	$_SESSION['custom'] = 'true';

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

	useCss=<?php print ($report['cformat'] == 'on' ? 'true':'false');?>;

	function toggle_item_type() {
		$('#chk').hide();
		// right bracket ')' does not come with a field
		if ($('#item_type').val() == '<?php print REPORTS_ITEM_GRAPH;?>') {
			$('#row_align').show();
			$('#row_tree_id').hide();
			$('#row_branch_id').hide();
			$('#row_tree_cascade').hide();
			$('#row_graph_name_regexp').hide();
			$('#row_site_id').show();
			$('#row_host_template_id').show();
			$('#row_host_id').show();
			$('#row_graph_template_id').show();
			$('#row_local_graph_id').show();
			$('#row_timespan').show();
			$('#item_text').val('');
			$('#row_item_text').hide();
			$('#row_font_size').hide();
		} else if ($('#item_type').val() == '<?php print REPORTS_ITEM_HOST;?>') {
			$('#row_align').show();
			$('#row_tree_id').hide();
			$('#row_branch_id').hide();
			$('#row_tree_cascade').hide();
			$('#row_graph_name_regexp').show();
			$('#row_site_id').show();
			$('#row_host_template_id').show();
			$('#row_host_id').show();
			$('#row_graph_template_id').show();
			$('#row_local_graph_id').hide();
			$('#row_timespan').show();
			$('#item_text').val('');
			$('#row_item_text').hide();
			$('#row_font_size').hide();
		} else if ($('#item_type').val() == '<?php print REPORTS_ITEM_TEXT;?>') {
			$('#row_align').show();
			$('#row_tree_id').hide();
			$('#row_branch_id').hide();
			$('#row_tree_cascade').hide();
			$('#row_graph_name_regexp').hide();
			$('#row_site_id').hide();
			$('#row_host_template_id').hide();
			$('#row_host_id').hide();
			$('#row_graph_template_id').hide();
			$('#row_local_graph_id').hide();
			$('#row_timespan').hide();
			$('#row_item_text').show();
			if (useCss) {
				$('#row_font_size').hide();
			} else {
				$('#row_font_size').show();
			}
		} else if ($('#item_type').val() == '<?php print REPORTS_ITEM_TREE;?>') {
			$('#row_align').show();
			$('#row_tree_id').show();
			$('#row_branch_id').show();
			$('#row_tree_cascade').show();
			$('#row_graph_name_regexp').show();
			$('#row_site_id').hide();
			$('#row_host_template_id').hide();
			$('#row_host_id').hide();
			$('#row_graph_template_id').hide();
			$('#row_local_graph_id').hide();
			$('#row_timespan').show();
			$('#row_item_text').hide();
			if (useCss) {
				$('#row_font_size').hide();
			} else {
				$('#row_font_size').show();
			}
		} else {
			$('#row_tree_id').hide();
			$('#row_branch_id').hide();
			$('#row_tree_cascade').hide();
			$('#row_graph_name_regexp').hide();
			$('#row_site_id').hide();
			$('#row_host_template_id').hide();
			$('#row_host_id').hide();
			$('#row_graph_template_id').hide();
			$('#row_local_graph_id').hide();
			$('#row_timespan').hide();
			$('#row_item_text').hide();
			$('#row_font_size').hide();
			$('#row_align').hide();
		}
		$('#chk').show();
	}

	function changeTree() {
		strURL = '?action=setvar&tree_id=' + $('#tree_id').val();
		$.getJSON(strURL, function(data) {
			$.get('?action=ajax_get_branches&tree_id=' + $('#tree_id').val(), function(data) {
				var selectmenu = $('#branch_id').selectmenu('instance');
				var select2    = $('#branch_id').hasClass('select2-hidden-accessible');

				/* replaceWith() only swaps the <select> itself; a live Select2 instance's
				 * sibling .select2-container is left orphaned in the DOM unless torn down
				 * first, which would leave a duplicate control once re-initialized below */
				if (select2) {
					$('#branch_id').select2('destroy');
				}

				$('#branch_id').replaceWith(data);

				if (selectmenu) {
					$('#branch_id').selectmenu();
				} else if (select2) {
					$('#branch_id').select2({
						minimumResultsForSearch: select2SearchRows
					});
				}
			});
		});
	}

	function changeDevice() {
		strURL = '?action=setvar' +
			'&site_id=' + $('#site_id').val() +
			'&host_id=' + $('#host_id').val() +
			'&host_template_id='  + $('#host_template_id').val() +
			'&graph_template_id=' + $('#graph_template_id').val() +
			'&local_graph_id='    + $('#local_graph_id').val();

		$.getJSON(strURL, function(data) {
			resetSelects(data);
		});
	}

	function changeSite() {
		strURL = '?action=setvar' +
			'&site_id=' + $('#site_id').val() +
			'&host_id=' + $('#host_id').val() +
			'&host_template_id='  + $('#host_template_id').val() +
			'&graph_template_id=' + $('#graph_template_id').val() +
			'&local_graph_id='    + $('#local_graph_id').val();

		$.getJSON(strURL, function(data) {
			resetSelects(data);
		});
	}

	function resetSelects(data) {
		if (data.site_id) {
			$('#site_id').val('-1');

			if ($('#site_id').selectmenu('instance')) {
				$('#site_id').selectmenu('refresh');
			} else if ($('#site_id').hasClass('select2-hidden-accessible')) {
				$('#site_id').trigger('change.select2');
			}
		}

		if (data.host_template_id) {
			$('#host_template_id').val('-1');

			if ($('#host_template_id').selectmenu('instance')) {
				$('#host_template_id').selectmenu('refresh');
			} else if ($('#host_template_id').hasClass('select2-hidden-accessible')) {
				$('#host_template_id').trigger('change.select2');
			}
		}

		if (data.host_id) {
			$('#host_id_input').val(<?php print json_encode(__('None'));?>);
			$('#host_id').val(0);
		}

		if (data.graph_template_id) {
			$('#graph_template_id_input').val(<?php print json_encode(__('None'));?>);
			$('#graph_template_id').val(0);
		}

		if (data.local_graph_id) {
			$('#local_graph_id_input').val(<?php print json_encode(__('None'));?>);
			$('#local_graph_id').val(0);
		}
	}

	function changeDeviceTemplate() {
		strURL = '?action=setvar' +
			'&site_id=' + $('#site_id').val() +
			'&host_id=' + $('#host_id').val() +
			'&host_template_id='  + $('#host_template_id').val() +
			'&graph_template_id=' + $('#graph_template_id').val() +
			'&local_graph_id='    + $('#local_graph_id').val();

		$.getJSON(strURL, function(data) {
			resetSelects(data);
		});
	}

	function changeGraphTemplate() {
		strURL = '?action=setvar' +
			'&site_id=' + $('#site_id').val() +
			'&host_id=' + $('#host_id').val() +
			'&host_template_id='  + $('#host_template_id').val() +
			'&graph_template_id=' + $('#graph_template_id').val() +
			'&local_graph_id='    + $('#local_graph_id').val();

		$.getJSON(strURL, function(data) {
			resetSelects(data);
		});
	}

	function changeGraph() {
		graphImage($('#local_graph_id').val());
	}

	function graphImage(graphId) {
		if (graphId > 0) {
			$('#graphdiv').show();
			$('#graph').html("<img class='center' src='<?php print $config['url_path'];?>graph_image.php"+
				"?local_graph_id="+graphId+
				"&image_format=png"+
				"<?php print (($report['graph_width'] > 0) ? '&graph_width=' . $report['graph_width']:'');?>"+
				"<?php print (($report['graph_height'] > 0) ? '&graph_height=' . $report['graph_height']:'');?>"+
				"<?php print (($report['thumbnails'] == 'on') ? '&graph_nolegend=true':'');?>"+
				"<?php print ((isset($timespan['begin_now'])) ? '&graph_start=' . $timespan['begin_now']:'');?>"+
				"<?php print ((isset($timespan['end_now'])) ? '&graph_end=' . $timespan['end_now']:'');?>"+
				"&rra_id=0'>");
		} else {
			$('#graphdiv').hide();
			$('#graph').html('');
		}
	}

	$(function() {
		toggle_item_type();

		if ($('#item_type').val() == 1) {
			graphImage($('#local_graph_id').val());
		}
	});
	</script>
	<?php
}

/* ---------------------
 Report Functions
 --------------------- */
/**
 * --------------------- Report Functions ---------------------. Used as part of Cacti's lib
 * functionality.
 *
 * @param int $report_id The ID of the report. If greater than 0, additional tabs are shown.
 *
 * @return void No value is returned.
 */

function reports_tabs($report_id) {
	global $config;

	if ($report_id > 0) {
		$tabs = array('details' => __('Details'), 'items' => __('Items'), 'preview' => __('Preview'), 'events' => __('Events'));
	} else {
		$tabs = array('details' => __('Details'));
	}

	/* set the default settings category */
	if (!isset_request_var('tab')) {
		set_request_var('tab', 'details');
	}

	$current_tab = get_request_var('tab');

	if (cacti_sizeof($tabs) && isset_request_var('id')) {
		$i = 0;

		/* draw the tabs */
		print "<div class='tabs'><nav><ul role='tablist'>\n";

		foreach (array_keys($tabs) as $tab_short_name) {
			print "<li class='subTab'><a class='tab" . (($tab_short_name == $current_tab) ? " selected'" : "'") .
				" href='" . html_escape($config['url_path'] .
				get_reports_page() . '?action=edit&id=' . (int) get_request_var('id') .
				'&tab=' . $tab_short_name) .
				"'>" . $tabs[$tab_short_name] . "</a></li>\n";

			$i++;
		}


		if (!isempty_request_var('id')) {
			print "<li style='float:right;position:relative;'><a class='tab cactiPostAction' href='#' data-url='" . html_escape(get_reports_page() . '?action=send&id=' . (int) get_request_var('id') . '&tab=' . rawurlencode((string) get_request_var('tab'))) . "'>" . __('Send Report') . "</a></li>\n";
		}

		print "</ul></nav></div>\n";
	}
}

/**
 * Edit and manage reports. This function handles the editing and management of reports, including
 * input validation, session storage, and displaying the report details, items, events, and
 * preview. Used as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports_edit() {
	global $config, $attach_types, $alignment, $reports_interval, $fields_reports_edit;

	/* ================= input validation and session storage ================= */
	$filters = array(
		'rows' => array(
			'filter' => FILTER_VALIDATE_INT,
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
		'name' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'name',
			'options' => array('options' => 'sanitize_search_string')
			),
		'tab' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'details',
			'options' => array('options' => 'sanitize_search_string')
			)
	);

	validate_store_request_vars($filters, 'sess_reports');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	/* display the report */
	$report = array();
	if (get_filter_request_var('id') > 0) {
		$report = db_fetch_row_prepared('SELECT * FROM reports WHERE id = ?', array(get_request_var('id')));

		if (!empty($report) && !cacti_authorize_resource($_SESSION['sess_user_id'], (int) get_request_var('id'), 'reports')) {
			raise_message('permission_denied');
			header('Location: ' . get_reports_page());

			exit;
		}
	}

	/* the tab is remembered in the session, but a report that is not saved yet only has details */
	if (!isset($report['id'])) {
		set_request_var('tab', 'details');
	}

	reports_tabs(get_request_var('id'));

	if (isset($report['id'])) {
		$report['mailtime'] = date('Y-m-d H:i', strtotime(date('Y-m-d H:i:00', $report['mailtime'])));
		$header_label = __('[edit: %s]', $report['name']);
	} else {
		/* an unset poller_interval reads back empty, and rounding the current
		   time to it divides by that. PHP 8 makes it fatal, so fall back to the
		   default interval the setting itself declares. */
		$interval = (int) read_config_option('poller_interval');

		if ($interval < 1) {
			$interval = 300;
		}

		$report['mailtime'] = date('Y-m-d H:i', strtotime(date('Y-m-d H:i:00', floor(time() / $interval) * $interval)));
		$header_label = __('[new]');
	}

	/* if there was an error on the form, display the date in the correct format */
	if (isset($_SESSION['sess_field_values']['mailtime'])) {
		$_SESSION['sess_field_values']['mailtime'] = date(reports_date_time_format(), $_SESSION['sess_field_values']['mailtime']);
	}

	switch(get_request_var('tab')) {
	case 'details':
		form_start(get_reports_page());

		html_start_box(__esc('Details %s', $header_label), '100%', true, '3', 'center', '');

		draw_edit_form(array(
			'config' => array('no_form_tag' => true),
			'fields' => inject_form_variables($fields_reports_edit, $report)
		));

		html_end_box(true, true);

		form_hidden_box('id', (isset($report['id']) ? $report['id'] : '0'), '');
		form_hidden_box('save_component_report', '1', '');

		?>
		<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
		function changeFormat() {
			if (cformat && cformat.checked) {
				$('#row_font_size').hide();
				$('#row_alignment').hide();
				$('#row_format_file').show();
			} else {
				$('#row_font_size').show();
				$('#row_alignment').show();
				$('#row_format_file').hide();
			}
		}

		$(function() {
			$('#mailtime').datetimepicker({
				minuteGrid: 10,
				stepMinute: 1,
				showSecond: false,
				showAnim: 'slideDown',
				numberOfMonths: 1,
				timeFormat: 'HH:mm',
				dateFormat: 'yy-mm-dd'
			});

			$('#cformat').on('click', function() {
				changeFormat();
			});

			changeFormat();
		});
		</script>
		<?php

		form_save_button(get_reports_page(), 'return');

		break;
	case 'items':
		html_start_box(__esc('Report Items %s', $header_label), '100%', '', '3', 'center', get_reports_page() . '?action=item_edit&id=' . get_request_var('id'));

		/* display the items */
		if (!empty($report['id'])) {
			display_reports_items($report['id']);
		}

		html_end_box();

		if (!empty($report['id']) && read_config_option('drag_and_drop') == 'on') {
			?>
			<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
			var reportsPage = '<?php print get_reports_page();?>';
			var reportId    = <?php print $report['id'];?>;

			// Switch the table name
			$('#reports_admin_edit1_child, #reports_user_edit1_child').attr('id', 'report_item');

			$(function() {
				$('#report_item').tableDnD({
					onDrop: function(table, row) {
						/* reordering changes state, so send it as a POST and then redraw the items */
						var request = cactiPreparePostRequestFromUrl(reportsPage+'?action=ajax_dnd&id='+reportId+'&'+$.tableDnD.serialize());

						$.post(request.url, request.data)
							.done(function() {
								loadPage(reportsPage+'?action=edit&tab=items&id='+reportId);
							})
							.fail(function(data) {
								getPresentHTTPError(data);
							});
					}
				});
			});
			</script>
			<?php
		}

		break;
	case 'events':
		if (($timestamp = strtotime($report['mailtime'])) === false) {
			$timestamp = time();
		}
		$poller_interval = read_poller_interval();

		$timestamp   = floor($timestamp / $poller_interval) * $poller_interval;
		$next        = reports_interval_start($report['intrvl'], $report['count'], $report['offset'], $timestamp);
		$date_format = reports_date_time_format() . ' - l';

		html_start_box(__esc('Scheduled Events %s', $header_label), '100%', '', '3', 'center', '');
		for ($i=0; $i<14; $i++) {
			form_alternate_row('line' . $i, true);
			form_selectable_cell(date($date_format, $next), $i);
			form_end_row();
			$next = reports_interval_start($report['intrvl'], $report['count'], $report['offset'], $next);
		}
		html_end_box(false);

		break;
	case 'preview':
		html_start_box(__esc('Report Preview %s', $header_label), '100%', '', '0', 'center', '');
		print "\t\t\t\t\t<tr><td>\n";
		print reports_generate_html($report['id'], REPORTS_OUTPUT_STDOUT);
		print "\t\t\t\t\t</td></tr>\n";
		html_end_box(false);

		break;
	}
}

/**
 * Display_reports_items display the list of all items related to a single report * @arg
 * $report_id id of the report. Used as part of Cacti's lib functionality.
 *
 * @param int $report_id The ID of the report whose items are to be displayed.
 *
 * @return void No value is returned.
 */
function display_reports_items($report_id) {
	global $graph_timespans;
	global $item_types, $alignment;

	$items = db_fetch_assoc_prepared('SELECT *
		FROM reports_items
		WHERE report_id = ?
		ORDER BY sequence', array($report_id));

	$css = db_fetch_cell_prepared('SELECT cformat FROM reports WHERE id = ?', array($report_id));

	html_header(
		array(
			array('display' => __('Item'),         'align' => 'left'),
			array('display' => __('Sequence'),     'align' => 'left'),
			array('display' => __('Type'),         'align' => 'left'),
			array('display' => __('Item Details'), 'align' => 'left'),
			array('display' => __('Timespan'),     'align' => 'left'),
			array('display' => __('Alignment'),    'align' => 'left'),
			array('display' => __('Font Size'),    'align' => 'left'),
			array('display' => __('Actions'),      'align' => 'right')
		), 2);

	$i = 1;
	if (cacti_sizeof($items)) {
		foreach ($items as $item) {
			switch ($item['item_type']) {
			case REPORTS_ITEM_GRAPH:
				$item_details = __('Graph: %s', reports_item_object_name('graph', $item['local_graph_id']));

				if ($css == 'on') {
					$align = __('Using CSS');
				} else {
					$align = ($item['align'] > 0 ? $alignment[$item['align']] : '');
				}

				$size     = __('N/A');
				$timespan = ($item['timespan'] > 0 ? $graph_timespans[$item['timespan']] : '');

				break;
			case REPORTS_ITEM_HOST:
				$item_details = __('Device: %s', reports_item_object_name('device', $item['host_id']));

				if ($item['graph_template_id'] == -1) {
					$item_details .= __(', Graph Template: All Templates');
				} else {
					$item_details .= __(', Graph Template: %s', reports_item_object_name('graph_template', $item['graph_template_id']));
				}

				if ($item['graph_name_regexp'] != '') {
					$item_details .= __(', Using RegEx: "%s"', $item['graph_name_regexp']);
				}

				if ($css == 'on') {
					$align = __('Using CSS');
				} else {
					$align = ($item['align'] > 0 ? $alignment[$item['align']] : '');
				}

				$size     = __('N/A');
				$timespan = ($item['timespan'] > 0 ? $graph_timespans[$item['timespan']] : '');

				break;
			case REPORTS_ITEM_TEXT:
				$item_details = $item['item_text'];

				if ($css == 'on') {
					$align = __('Using CSS');
					$size  = __('Using CSS');
				} else {
					$align = ($item['align'] > 0 ? $alignment[$item['align']] : '');
					$size  = ($item['font_size'] > 0 ? $item['font_size'] : '');
				}

				$timespan = '';

				break;
			case REPORTS_ITEM_TREE:
				if ($item['branch_id'] > 0) {
					$branch_details = db_fetch_row_prepared('SELECT *
						FROM graph_tree_items
						WHERE id = ?',
						array($item['branch_id']));
				} else {
					$branch_details = array();
				}

				$tree_name = reports_item_object_name('tree', $item['tree_id']);

				$item_details = __('Tree: %s', $tree_name);
				if ($item['branch_id'] > 0 && reports_item_branch_allowed($item['tree_id'], $item['branch_id'])) {
					if ($branch_details['host_id'] > 0) {
						$description = reports_item_object_name('device', $branch_details['host_id']);

						$item_details .= __(', Device: %s', $description);
					} else {
						$item_details .= __(', Branch: %s', $branch_details['title']);

						if ($item['tree_cascade'] == 'on') {
							$item_details .= ' ' . __('(All Branches)');
						} else {
							$item_details .= ' ' . __('(Current Branch)');
						}
					}
				} elseif ($item['branch_id'] > 0) {
					$item_details .= __(', Branch: %s', cacti_sizeof($branch_details) ? __('Restricted') : __('Deleted'));
				}

				if ($item['graph_name_regexp'] != '') {
					$item_details .= __(', Using RegEx: "%s"', $item['graph_name_regexp']);
				}

				if ($css == 'on') {
					$align    = __('Using CSS');
					$size     = __('Using CSS');
				} else {
					$align    = ($item['align']     > 0 ? $alignment[$item['align']] : '');
					$size     = ($item['font_size'] > 0 ? $item['font_size'] : '');
				}

				$timespan = ($item['timespan']  > 0 ? $graph_timespans[$item['timespan']] : '');

				break;
			default:
				$item_details = '';

				$align    = __('N/A');
				$size     = __('N/A');
				$timespan = __('N/A');
			}

			form_alternate_row('line' . $item['id'], false);
			$form_data = '<td><a class="linkEditMain" href="' . html_escape(get_reports_page() . '?action=item_edit&id=' . $report_id. '&item_id=' . $item['id']) . '">' . __('Item # %d', $i) . '</a></td>';
			$form_data .= '<td>' . $item['sequence'] . '</td>';
			$form_data .= '<td>' . $item_types[$item['item_type']] . '</td>';
			$form_data .= '<td class="nowrap">' . html_escape($item_details) . '</td>';
			$form_data .= '<td class="nowrap">' . $timespan . '</td>';
			$form_data .= '<td>' . $align . '</td>';
			$form_data .= '<td>' . $size . '</td>';

			if ($i == 1) {
				$form_data .= '<td class="right nowrap"><a class="pic remover fa fa-caret-down moveArrow cactiPostAction" style="padding:3px" title="' . __esc('Move Down') . '" href="#" data-url="' . html_escape(get_reports_page() . '?action=item_movedown&item_id=' . $item['id'] . '&id=' . $report_id) . '"></a>' . '<span style="padding:5ps" class="moveArrowNone"></span>';
			} elseif ($i > 1 && $i < cacti_sizeof($items)) {
				$form_data .= '<td class="right nowrap"><a class="pic remover fa fa-caret-down moveArrow cactiPostAction" style="padding:3px" title="' . __esc('Move Down') . '" href="#" data-url="' . html_escape(get_reports_page() . '?action=item_movedown&item_id=' . $item['id'] . '&id=' . $report_id) . '"></a>' . '<a class="remover fa fa-caret-up moveArrow cactiPostAction" style="padding:3px" title="' . __esc('Move Up') . '" href="#" data-url="' . html_escape(get_reports_page() . '?action=item_moveup&item_id=' . $item['id'] .	'&id=' . $report_id) . '"></a>';
			} else {
				$form_data .= '<td class="right nowrap"><span style="padding:3px" class="moveArrowNone"></span>' . '<a class="remover fa fa-caret-up moveArrow cactiPostAction" style="padding:3px" title="' . __esc('Move Up') . '" href="#" data-url="' . html_escape(get_reports_page() . '?action=item_moveup&item_id=' . $item['id'] .	'&id=' . $report_id) . '"></a>';
			}

			$form_data .= '<a class="pic deleteMarker fa fa-times cactiPostAction" style="padding:3px" href="#" data-url="' . html_escape(get_reports_page() . '?action=item_remove&item_id=' . $item['id'] . '&id=' . $report_id) . '" title="' . __esc('Delete') . '"></a>' . '</td></tr>';

			print $form_data;

			$i++;
		}
	} else {
		print '<tr><td colspan="9"><em>' . __('No Report Items') . '</em></td></tr>';
	}
}

/**
 * Retrieves the appropriate reports page based on the user's permissions. Used as part of Cacti's
 * lib functionality.
 *
 * @return string The path to the appropriate reports page.
 */
function get_reports_page() {
	return (is_realm_allowed(21) ? 'reports_admin.php' : 'reports_user.php');
}

/**
 * Checks if the current user has administrative privileges for reports. Used as part of Cacti's
 * lib functionality.
 *
 * @return bool Returns true if the user has reports administrative privileges, false otherwise.
 */
function is_reports_admin() {
	return (is_realm_allowed(21) ? true:false);
}

/**
 * Generates and displays the reports page with filtering, sorting, and pagination options. Used
 * as part of Cacti's lib functionality.
 *
 * @return void No value is returned.
 */
function reports() {
	global $config, $item_rows, $reports_interval;
	global $reports_actions, $attach_types;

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
		'status' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '-1'
			),
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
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
			),
		'has_graphs' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'pageset' => true,
			'default' => 'true'
			),
		'report_type' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(-1|reports|reportit)$/')),
			'pageset' => true,
			'default' => '-1'
			)
	);

	validate_store_request_vars($filters, 'sess_reports');
	/* ================= input validation ================= */

	if (get_request_var('rows') == -1) {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	if ((!empty($_SESSION['sess_status'])) && (!isempty_request_var('status'))) {
		if ($_SESSION['sess_status'] != get_request_var('status')) {
			set_request_var('page', '1');
		}
	}

	form_start(get_reports_page(), 'form_report');

	html_start_box(__('Reports [%s]', (is_reports_admin() ? __('Administrator Level'):__('User Level'))), '100%', '', '3', 'center', get_reports_page() . '?action=edit&tab=details');

	print "<tr class='even'>
		<td>
			<table class='filterTable'>
				<tr>
					<td>
						" . __('Search') . "
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='" . html_escape_request_var('filter') . "'>
					</td>
					<td>
						" . __('Status') . "
					</td>
					<td>
						<select id='status'>
							<option value='-1'" . (get_request_var('status') == '-1' ? ' selected':'') . ">" . __('Any') . "</option>
							<option value='-2'" . (get_request_var('status') == '-2' ? ' selected':'') . ">" . __('Enabled') . "</option>
							<option value='-3'" . (get_request_var('status') == '-3' ? ' selected':'') . ">" . __('Disabled') . "</option>
						</select>
					</td>
					" . reports_reportit_type_filter() . "
					<td>
						" . __('Reports') . "
					</td>
					<td>
						<select id='rows'>
							<option value='-1'" . (get_request_var('rows') == '-1' ? ' selected':'') . '>' . __('Default') . '</option>';
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'" .
										(get_request_var('rows') == $key ? ' selected':'') . ">$value</option>\n";
								}
							}
	print "				</select>
					</td>
					<td>
						<span>
							<input id='refresh' type='button' class='ui-button ui-corner-all ui-widget' value='" . __esc('Go') . "' name='go'>
							<input id='clear' type='button' class='ui-button ui-corner-all ui-widget' value='" . __esc('Clear') . "' name='clear'>
						</span>
					</td>
				</tr>
			</table>
		</td>
	</tr>\n";

	html_end_box(true);

	form_end();

	$params = array();

	/* form the 'where' clause for our main sql query */
	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE (reports.name LIKE ?)';
		$params[] = '%' . get_request_var('filter') . '%';
	} else {
		$sql_where = '';
	}

	if (get_request_var('status') == '-1') {
		/* Show all items */
	} elseif (get_request_var('status') == '-2') {
		$sql_where .= ($sql_where != '' ? " AND reports.enabled = 'on'" : " WHERE reports.enabled = 'on'");
	} elseif (get_request_var('status') == '-3') {
		$sql_where .= ($sql_where != '' ? " AND reports.enabled = ''" : " WHERE reports.enabled = ''");
	}

	$reportit = reports_reportit_available();

	/* ReportIt's reports go by ReportIt's realms: all of them for its
	 * administrators, their own for its report owners */
	if ($reportit) {
		$reportit_filter = reports_owner_filter(reports_reportit_access() == 'admin', $sql_where, $params);
	}

	/* account for permissions */
	list($sql_join, $sql_where, $params) = reports_owner_filter(is_reports_admin(), $sql_where, $params);

	if ($reportit && get_request_var('report_type') != 'reports') {
		/* ReportIt's reports, by themselves or with the classic ones */
		list($total_rows, $reports_list) = reports_reportit_list(array($sql_join, $sql_where, $params), $reportit_filter, $rows);
	} else {
		$total_rows   = get_total_row_data($_SESSION['sess_user_id'], "SELECT COUNT(reports.id) FROM reports $sql_join $sql_where", $params);
		$reports_list = reports_classic_list($sql_join, $sql_where, $params, $rows);
	}

	form_start(get_reports_page(), 'chk');

	$nav = html_nav_bar(get_reports_page() . '?filter=' . rawurlencode((string) get_request_var('filter')) . '&host_id=' . (int) get_request_var('host_id'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 10, __('Reports'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	if (is_reports_admin()) {
		$display_text = array(
			'name'            => array('display' => __('Report Name'), 'align' => 'left', 'sort' => 'ASC'),
			'full_name'       => array('display' => __('Owner'),       'align' => 'left', 'sort' => 'ASC'),
			'cint'            => array('display' => __('Frequency'),   'align' => 'left', 'sort' => 'ASC'),
			'lastsent'        => array('display' => __('Last Run'),    'align' => 'left', 'sort' => 'ASC'),
			'mailtime'        => array('display' => __('Next Run'),    'align' => 'left', 'sort' => 'ASC'),
			'from_name'       => array('display' => __('From'),        'align' => 'left', 'sort' => 'ASC'),
			'nosort'          => array('display' => __('To'),          'align' => 'left', 'sort' => 'ASC'),
			'attachment_type' => array('display' => __('Type'),        'align' => 'left', 'sort' => 'ASC'),
			'enabled'         => array('display' => __('Enabled'),     'align' => 'left', 'sort' => 'ASC'),
		);
	} else {
		$display_text = array(
			'name'            => array('display' => __('Report Title'), 'align' => 'left', 'sort' => 'ASC'),
			'cint'            => array('display' => __('Frequency'),    'align' => 'left', 'sort' => 'ASC'),
			'lastsent'        => array('display' => __('Last Run'),     'align' => 'left', 'sort' => 'ASC'),
			'mailtime'        => array('display' => __('Next Run'),     'align' => 'left', 'sort' => 'ASC'),
			'from_name'       => array('display' => __('From'),         'align' => 'left', 'sort' => 'ASC'),
			'nosort'          => array('display' => __('To'),           'align' => 'left', 'sort' => 'ASC'),
			'attachment_type' => array('display' => __('Type'),         'align' => 'left', 'sort' => 'ASC'),
			'enabled'         => array('display' => __('Enabled'),      'align' => 'left', 'sort' => 'ASC'),
		);
	}

	if ($reportit) {
		$display_text = array_slice($display_text, 0, 1, true) + array('type' => array('display' => __('Report Type'), 'align' => 'left', 'sort' => 'ASC')) + array_slice($display_text, 1, null, true);

		/* each list sorts only by the columns its query has */
		$relabel = (get_request_var('report_type') == 'reports' ? 'type' : 'cint');
		$columns = array();

		foreach ($display_text as $column => $header) {
			$columns[$column == $relabel ? 'nosort_' . $column : $column] = $header;
		}

		$display_text = $columns;
	}

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$i = 0;
	if (cacti_sizeof($reports_list)) {
		$date_format = reports_date_time_format();

		foreach ($reports_list as $report) {
			if (($report['type'] ?? 'reports') == 'reportit') {
				reports_reportit_row($report, $date_format);

				continue;
			}

			if (!reports_html_account_exists($report['user_id'])) {
				reports_html_report_disable($report['id']);
				$report['enabled'] = '';
			}

			form_alternate_row('line' . $report['id'], true);

			form_selectable_cell(filter_value($report['name'], get_request_var('filter'), get_reports_page() . '?action=edit&tab=details&id=' . $report['id'] . '&page=1'), $report['id']);

			if ($reportit) {
				form_selectable_cell(__('Classic'), $report['id']);
			}

			if (is_reports_admin()) {
				if (reports_html_account_exists($report['user_id'])) {
					form_selectable_ecell($report['full_name'] ? $report['full_name'] : $report['username'], $report['id']);
				} else {
					form_selectable_cell(__('Report Disabled - No Owner'), $report['id']);
				}
			}

			/* a report saved before the interval was validated can hold one the schedule does not know */
			$interval = __('Every') . ' ' . $report['count'] . ' ' . ($reports_interval[$report['intrvl']] ?? __('Invalid'));

			form_selectable_cell($interval, $report['id']);
			form_selectable_cell(($report['lastsent'] == 0) ? __('Never') : date($date_format, $report['lastsent']), $report['lastsent']);
			form_selectable_cell(date($date_format, $report['mailtime']), $report['id']);
			form_selectable_ecell($report['from_name'], $report['id']);
			form_selectable_ecell((substr_count($report['email'], ',') ? __('Multiple'): $report['email']), $report['id']);
			form_selectable_cell((isset($attach_types[$report['attachment_type']])) ? $attach_types[$report['attachment_type']] : __('Invalid'), $report['id']);
			form_selectable_cell($report['enabled'] ? __('Enabled'):__('Disabled'), $report['id']);
			form_checkbox_cell($report['name'], $report['id']);

			form_end_row();
		}
	} else {
		print "<tr><td colspan='" . (cacti_sizeof($display_text)+1) . "'><em>" . __('No Reports Found') . "</em></td></tr>\n";
	}

	html_end_box(false);

	if (cacti_sizeof($reports_list)) {
		print $nav;
	}

	/* draw the dropdown containing a list of available actions for this form */
	draw_actions_dropdown(reports_page_actions());

	form_end();

	?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	function applyFilter() {
		strURL  = '<?php print get_reports_page();?>?header=false&status=' + $('#status').val();
		strURL += '&rows=' + $('#rows').val();
		strURL += '&filter=' + encodeURIComponent($('#filter').val());
		strURL += '&report_type=' + ($('#report_type').length ? $('#report_type').val() : '-1');
		loadPageNoHeader(strURL);
	}

	function clearFilter() {
		strURL = '<?php print get_reports_page();?>?header=false&clear=1';
		loadPageNoHeader(strURL);
	}

	$(function() {
		$('#refresh').on('click', function() {
			applyFilter();
		});

		$('#rows, #status, #report_type').on('change', function() {
			applyFilter();
		});

		$('#clear').on('click', function() {
			clearFilter();
		});

		$('#form_report').on('submit', function(event) {
			event.preventDefault();
			applyFilter();
		});
	});
	</script>
	<?php
}

/**
 * The classic reports of the Reports page, sorted and paged.
 *
 * @param string $sql_join   The join to the report owners.
 * @param string $sql_where  The filter of the page.
 * @param array  $params     The values bound into the filter.
 * @param int    $rows       The reports per page.
 *
 * @return array The reports.
 */
function reports_classic_list($sql_join, $sql_where, $params, $rows) {
	$sort_columns = array(
		'name'            => 'reports.name',
		'full_name'       => 'user_auth.full_name',
		'cint'            => 'cint',
		'lastsent'        => 'reports.lastsent',
		'mailtime'        => 'reports.mailtime',
		'from_name'       => 'reports.from_name',
		'attachment_type' => 'reports.attachment_type',
		'enabled'         => 'reports.enabled'
	);

	$sort_column = cacti_validate_sort_column(get_request_var('sort_column'), array_keys($sort_columns), 'name');
	$sortby      = $sort_columns[$sort_column];

	return db_fetch_assoc_prepared("SELECT
		user_auth.full_name, user_auth.username,
		reports.*,
		CONCAT_WS('', intrvl, ' ', count, ' ', `offset`, '') AS cint
		FROM reports
		$sql_join
		$sql_where
		ORDER BY $sortby " .
		(strtoupper(get_request_var('sort_direction')) === 'DESC' ? 'DESC' : 'ASC') .
		' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows, $params);
}

/**
 * Limits a report list to the current user's reports, unless the user may see
 * everyone's.
 *
 * @param bool   $all        Whether the user may see every user's reports.
 * @param string $sql_where  The filter of the page.
 * @param array  $params     The values bound into the filter.
 *
 * @return array The join to the report owners, the filter, and its values.
 */
function reports_owner_filter($all, $sql_where, $params) {
	if ($all) {
		return array('LEFT JOIN user_auth ON user_auth.id=reports.user_id', $sql_where, $params);
	}

	$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' user_auth.id = ?';
	$params[]   = $_SESSION['sess_user_id'];

	return array('INNER JOIN user_auth ON user_auth.id=reports.user_id', $sql_where, $params);
}

/**
 * The current user's access to ReportIt's reports, by ReportIt's own realms:
 * Manage Reports for every user's reports, Create Reports for the user's own.
 * ReportIt defines the realm constants while it is loaded.
 *
 * @return string 'admin', 'owner', or '' for none.
 */
function reports_reportit_access() {
	if (defined('REPORTIT_USER_ADMIN') && is_realm_allowed(REPORTIT_USER_ADMIN)) {
		return 'admin';
	} elseif (defined('REPORTIT_USER_OWNER') && is_realm_allowed(REPORTIT_USER_OWNER)) {
		return 'owner';
	}

	return '';
}

/**
 * The bulk actions of the Reports page: Take Ownership for reports
 * administrators, and for ReportIt's administrators while ReportIt's reports
 * are listed.
 *
 * @return array The actions, by action id.
 */
function reports_page_actions() {
	global $reports_actions;

	$actions = $reports_actions;

	if (!isset($actions[REPORTS_OWN]) && reports_reportit_available() && reports_reportit_access() == 'admin') {
		$actions[REPORTS_OWN] = __('Take Ownership');
	}

	return $actions;
}

/**
 * Whether the ReportIt plugin's reports are listed and managed on the Reports
 * page: the plugin is enabled, its reports have the scheduler columns and its
 * report functions of ReportIt 4.0 and later, and the user has one of
 * ReportIt's realms.  ReportIt's report functions are loaded when they are.
 *
 * @return bool True when ReportIt's reports are available.
 */
function reports_reportit_available() {
	global $config;

	if (!api_plugin_is_enabled('reportit') || !db_table_exists('plugin_reportit_reports') || !db_column_exists('plugin_reportit_reports', 'sched_type')) {
		return false;
	}

	if (file_exists($config['base_path'] . '/plugins/reportit/lib/funct_reports.php')) {
		include_once($config['base_path'] . '/plugins/reportit/lib/funct_reports.php');
	}

	return function_exists('api_reportit_delete_report') && reports_reportit_access() != '';
}

/**
 * Whether the current user may act on a ReportIt report from the Reports
 * page: a ReportIt administrator, or the report's owner with ReportIt's
 * Create Reports realm.
 *
 * @param int $report_id The ReportIt report.
 *
 * @return bool True when the user may act on it.
 */
function reports_reportit_authorized($report_id) {
	/* as ReportIt's own pages, never a report that is running */
	$owner = db_fetch_cell_prepared('SELECT user_id
		FROM plugin_reportit_reports
		WHERE id = ?
		AND state <> 1',
		array($report_id));

	if ($owner === false || $owner === null || $owner === '') {
		return false;
	}

	$access = reports_reportit_access();

	return $access == 'admin' || ($access == 'owner' && (int) $owner === (int) $_SESSION['sess_user_id']);
}

/**
 * The Report Type filter of the Reports page, when ReportIt's reports are
 * listed too.
 *
 * @return string The filter cells, or nothing without ReportIt.
 */
function reports_reportit_type_filter() {
	if (!reports_reportit_available()) {
		return '';
	}

	$types = array(
		'-1'       => __('All'),
		'reports'  => __('Classic'),
		'reportit' => __('ReportIt')
	);

	$html = '<td>' . __('Type') . "</td><td><select id='report_type'>";

	foreach ($types as $value => $name) {
		$html .= "<option value='" . $value . "'" . (get_request_var('report_type') == $value ? ' selected' : '') . '>' . html_escape($name) . '</option>';
	}

	return $html . '</select></td>';
}

/**
 * The ReportIt reports of the Reports page, alone or with the classic
 * reports, sorted and paged.  ReportIt's reports take the classic columns: the
 * last and next run as timestamps to sort by, and no sender, recipients or
 * attachment.  Their last and next run are TIMESTAMP columns, so
 * UNIX_TIMESTAMP() gives the instant they hold whatever the session's time
 * zone, comparable with the classic reports' epochs.  They come along as
 * text too, shown as ReportIt's own pages show them.
 *
 * @param array $classic          The join to the classic reports' owners, their filter, and its values.
 * @param array $reportit_filter  The same for ReportIt's reports, on the reports alias.
 * @param int   $rows             The reports per page.
 *
 * @return array The number of reports, and the reports of the page.
 */
function reports_reportit_list($classic, $reportit_filter, $rows) {
	list($sql_join, $sql_where, $params) = $reportit_filter;

	$reportit = "SELECT 'reportit' AS type, reports.id, reports.user_id, reports.name, reports.enabled,
		user_auth.full_name, user_auth.username, 0 AS intrvl, 0 AS count, reports.sched_type,
		IF(reports.last_started > '1971-01-01', UNIX_TIMESTAMP(reports.last_started), 0) AS lastsent,
		IF(reports.sched_type > 1 AND reports.next_start > '1971-01-01', UNIX_TIMESTAMP(reports.next_start), 0) AS mailtime,
		'' AS from_name, '' AS email, 0 AS attachment_type, reports.last_started, reports.next_start
		FROM plugin_reportit_reports AS reports
		$sql_join
		$sql_where";

	if (get_request_var('report_type') == 'reportit') {
		$sql        = $reportit;
		$sql_params = $params;
	} else {
		list($classic_join, $classic_where, $classic_params) = $classic;

		$sql = "SELECT 'reports' AS type, reports.id, reports.user_id, reports.name, reports.enabled,
			user_auth.full_name, user_auth.username, reports.intrvl, reports.count, 0 AS sched_type,
			reports.lastsent, reports.mailtime, reports.from_name, reports.email, reports.attachment_type,
			NULL AS last_started, NULL AS next_start
			FROM reports
			$classic_join
			$classic_where
			UNION ALL
			$reportit";

		$sql_params = array_merge($classic_params, $params);
	}

	/* a combined list sorts by the columns both kinds of report have */
	$sort_columns = array(
		'name'            => 'name',
		'type'            => 'type',
		'full_name'       => 'full_name',
		'lastsent'        => 'lastsent',
		'mailtime'        => 'mailtime',
		'from_name'       => 'from_name',
		'attachment_type' => 'attachment_type',
		'enabled'         => 'enabled'
	);

	$sort_column = cacti_validate_sort_column((string) get_request_var('sort_column'), array_keys($sort_columns), 'name');

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM ($sql) AS report_list",
		$sql_params);

	$reports_list = db_fetch_assoc_prepared("$sql
		ORDER BY " . $sort_columns[$sort_column] . ' ' .
		(strtoupper(get_request_var('sort_direction')) === 'DESC' ? 'DESC' : 'ASC') .
		', type, id LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows, $sql_params);

	return array($total_rows, $reports_list);
}

/**
 * Prints a ReportIt report's row of the Reports page, linked to its ReportIt
 * editor.
 *
 * @param array  $report      The report, as reports_reportit_list() gives it.
 * @param string $date_format The date format of the page.
 *
 * @return void
 */
function reports_reportit_row($report, $date_format) {
	global $config;

	$schedules = array(
		1 => __('Manual'),
		6 => __('Hourly'),
		2 => __('Daily'),
		3 => __('Weekly'),
		4 => __('Monthly'),
		5 => __('Monthly on Day')
	);

	$id = 'reportit_' . $report['id'];

	form_alternate_row('line' . $id, true);

	form_selectable_cell(filter_value($report['name'], get_request_var('filter'), $config['url_path'] . 'plugins/reportit/reportit.php?action=report_edit&id=' . $report['id']), $id);
	form_selectable_cell(__('ReportIt'), $id);

	if (is_reports_admin()) {
		form_selectable_ecell($report['full_name'] != '' ? $report['full_name'] : (string) $report['username'], $id);
	}

	form_selectable_cell(isset($schedules[$report['sched_type']]) ? $schedules[$report['sched_type']] : __('Manual'), $id);
	form_selectable_cell($report['lastsent'] == 0 ? __('Never') : date($date_format, strtotime($report['last_started'])), $id);
	form_selectable_cell($report['mailtime'] == 0 ? __('N/A') : date($date_format, strtotime($report['next_start'])), $id);
	form_selectable_cell('-', $id);
	form_selectable_cell('-', $id);
	form_selectable_cell('-', $id);
	form_selectable_cell($report['enabled'] ? __('Enabled') : __('Disabled'), $id);
	form_checkbox_cell($report['name'], $id);

	form_end_row();
}

/**
 * Applies a bulk action of the Reports page to the selected ReportIt reports
 * the user may act on, through ReportIt's report functions.
 *
 * @param mixed $action The bulk action.
 *
 * @return void
 */
function reports_reportit_form_actions($action) {
	$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_reportit'));

	if (!is_array($selected)) {
		return;
	}

	foreach ($selected as $id) {
		$id = (int) $id;

		if ($id <= 0 || !reports_reportit_authorized($id)) {
			continue;
		}

		if ($action == REPORTS_DELETE && function_exists('api_reportit_delete_report')) {
			api_reportit_delete_report($id);
		} elseif ($action == REPORTS_OWN && reports_reportit_access() == 'admin' && function_exists('api_reportit_take_ownership')) {
			api_reportit_take_ownership($id, (int) $_SESSION['sess_user_id']);
		} elseif ($action == REPORTS_DUPLICATE && function_exists('api_reportit_duplicate_report')) {
			/* ReportIt names its copies with <report_title> where the page uses <name> */
			api_reportit_duplicate_report($id, str_replace('<name>', '<report_title>', get_nfilter_request_var('name_format')));
		} elseif ($action == REPORTS_ENABLE && function_exists('api_reportit_enable_report')) {
			api_reportit_enable_report($id);
		} elseif ($action == REPORTS_DISABLE && function_exists('api_reportit_disable_report')) {
			api_reportit_disable_report($id);
		} elseif ($action == REPORTS_SEND_NOW && function_exists('api_reportit_run_report')) {
			api_reportit_run_report($id);
		}
	}
}

/**
 * Checks if an account exists for the given user ID. Used as part of Cacti's lib functionality.
 *
 * @param int $user_id The ID of the user to check.
 *
 * @return mixed The ID of the user if the account exists, or false if it does not.
 */
function reports_html_account_exists($user_id) {
	return db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', array($user_id));
}

/**
 * Disables an HTML report by setting its 'enabled' field to an empty string. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $report_id The ID of the report to disable.
 *
 * @return void No value is returned.
 */
function reports_html_report_disable($report_id) {
	db_execute_prepared('UPDATE reports SET enabled="" WHERE id = ?', array($report_id));
}

/**
 * Sets a variable in the reports item array based on the request variable. Used as part of
 * Cacti's lib functionality.
 *
 * @param array $reports_item The reports item array to be modified.
 * @param string $var_id The ID of the request variable to check and set.
 *
 * @return array The modified reports item array.
 */
function set_reports_item_var($reports_item, $var_id) {
	// if a different host_id was selected, use it
	if (isset_request_var($var_id) && get_filter_request_var($var_id) >= 0) {
		$reports_item[$var_id] = get_request_var($var_id);
	}

	// Check that we have set a host_id, if not, default to 0
	if (!isset($reports_item[$var_id])) {
		$reports_item[$var_id] = 0;
	}

	return $reports_item;
}

/**
 * Generates a HTML select element for branches based on the provided tree ID. Used as part of
 * Cacti's lib functionality.
 *
 * @param int $tree_id The ID of the tree to filter branches by. If 0 or not provided, all
 *   branches are shown.
 *
 * @return string The HTML select element as a string.
 */
function reports_get_branch_select($tree_id) {
	$sql_where = '';
	if ($tree_id > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ':'') . 'gt.id=' . $tree_id;
	}

	$branches = array_rekey(
		get_allowed_branches($sql_where),
		'id', 'name'
	);

	$output = '<select id="branch_id" name="branch_id">';

	$output .= '<option value="0">' . __('All') . '</option>';

	if (cacti_sizeof($branches)) {
		foreach($branches as $id => $name) {
			$output .= "<option value='$id'>" . html_escape($name) . "</option>";
		}
	}

	$output .= '</select>';

	return $output;
}
