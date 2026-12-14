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

require('./include/auth.php');
require_once(CACTI_PATH_LIBRARY . '/help_error_guard.php');

if (isrv('error')) {
	$known_pages = is_array($GLOBALS['user_auth_realm_filenames'] ?? null) ? $GLOBALS['user_auth_realm_filenames'] : [];
	$page        = help_resolve_error_page((string) gnrv('page'), $known_pages, CACTI_PATH_BASE);
	$error       = gfrv('error');

	if ($page === null || !help_error_status_is_valid($error)) {
		return;
	}

	if (isset($_SESSION['sess_user_id'])) {
		$username = get_username($_SESSION['sess_user_id']);
	} else {
		$username = 'unknown';
	}

	$message = sprintf('WARNING: Cacti Page:%s for User:%s Generated a Fatal Error:%d', $page, $username, $error);

	cacti_log($message, false);

	if (debounce_run_notification('page_error_' . $page)) {
		admin_email(__('Cacti System Warning'), __('WARNING: Cacti Page:%s for User:%s Generated a Fatal Error %d!', html_escape($page), html_escape($username), $error));
	}
} elseif (isrv('page')) {
	gfrv('page', FILTER_CALLBACK, ['options' => 'sanitize_search_string']);

	$page       = help_doc_page_name((string) grv('page'));
	$local_only = read_config_option('local_documentation') == 'on';
	$location   = $page === null ? null : help_doc_location($page, $local_only, CACTI_PATH_DOCS, CACTI_PATH_URL . 'docs/');

	header('Content-Type: application/json');

	if ($location !== null) {
		print json_encode(
			[
				'status'   => 'Success',
				'location' => $location
			]
		);
	} elseif ($page === null) {
		print json_encode(
			[
				'status'  => 'Not Found',
				'title'   => __('Help Not Found'),
				'message' => __('This page has no Help page.')
			]
		);
	} else {
		print json_encode(
			[
				'status'  => 'Not Found',
				'title'   => __('Help Not Found'),
				'message' => __('The Help page \'%s\' is not in the local documentation.  Download the documentation into the \'docs\' folder, or uncheck \'Local Page Help Only\' to use the Cacti website.', html_escape($page))
			]
		);
	}
}
