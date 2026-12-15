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

if (isset_request_var('error')) {
	/* Only a script file name is meaningful here, and the value is logged and mailed */
	$page  = preg_replace('/[^A-Za-z0-9_.\-]/', '', basename(get_nfilter_request_var('page')));
	$error = get_filter_request_var('error');

	if (isset($_SESSION['sess_user_id'])) {
		$username = get_username($_SESSION['sess_user_id']);
	} else {
		$username = 'unknown';
	}

	$message = sprintf('WARNING: Cacti Page:%s for User:%s Generated a Fatal Error:%d', $page, $username, $error);

	cacti_log($message, false);

	if (debounce_run_notification('page_error_' . $page)) {
		admin_email(__('Cacti System Warning'), __('WARNING: Cacti Page:%s for User:%s Generated a Fatal Error %d!', $page, $username, $error));
	}
} elseif (isset_request_var('page')) {
	get_filter_request_var('page', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));

	/* a help page is a bare file name such as Devices.html, so nothing else reaches the url */
	$page = preg_replace('/[^A-Za-z0-9_.\-]/', '', basename(get_request_var('page')));
	$page = preg_replace('/\.(html|md)$/i', '', $page);

	header('Content-Type: application/json');

	if ($page == '') {
		print json_encode(
			array(
				'status'  => 'Not Found',
				'title'   => __('Help Not Found'),
				'message' => __('This page has no Help page.')
			)
		);
	} elseif (read_config_option('local_documentation') != 'on') {
		print json_encode(
			array(
				'status'   => 'Success',
				'location' => 'https://www.cacti.net/docs/' . $page . '.html'
			)
		);
	} elseif (file_exists($config['base_path'] . '/docs/' . $page . '.html')) {
		print json_encode(
			array(
				'status'   => 'Success',
				'location' => $config['url_path'] . 'docs/' . $page . '.html'
			)
		);
	} elseif (file_exists($config['base_path'] . '/docs/' . $page . '.md')) {
		print json_encode(
			array(
				'status'   => 'Success',
				'location' => $config['url_path'] . 'docs/' . $page . '.md'
			)
		);
	} else {
		print json_encode(
			array(
				'status'  => 'Not Found',
				'title'   => __('Help Not Found'),
				'message' => __('The Help page \'%s\' is not in the local documentation.  Download the documentation into the \'docs\' folder, or uncheck \'Local Page Help Only\' to use the Cacti website.', html_escape($page))
			)
		);
	}
}
