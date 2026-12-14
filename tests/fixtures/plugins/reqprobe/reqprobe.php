<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

chdir('../../');
include('./include/auth.php');

switch (get_nfilter_request_var('action')) {
	case 'manage':
		api_plugin_require_realm('reqprobe_manage.php', 'reqprobe');
		print 'MANAGE-OK';

		break;
	case 'manage_id':
		api_plugin_require_realm((int) db_fetch_cell("SELECT id + 100 FROM plugin_realms WHERE plugin = 'reqprobe' AND file = 'reqprobe_manage.php'"), 'reqprobe');
		print 'MANAGE-OK';

		break;
	case 'unregistered':
		api_plugin_require_realm('reqprobe_missing.php', 'reqprobe');
		print 'UNREGISTERED-OK';

		break;
	case 'save':
		csrf_require_post();
		print 'SAVED';

		break;
	case 'method':
		print is_post_request() ? 'METHOD-POST' : 'METHOD-OTHER';

		break;
	case 'sort':
		$display_text = array(
			'name'        => array('display' => 'Name', 'sort' => 'ASC'),
			'description' => array('display' => 'Description', 'sort' => 'ASC'),
			'nosort'      => array('display' => 'Actions')
		);

		validate_store_request_vars(array(
			'sort_column'    => array('filter' => FILTER_CALLBACK, 'default' => 'name', 'options' => array('options' => 'sanitize_search_string')),
			'sort_direction' => array('filter' => FILTER_CALLBACK, 'default' => 'ASC', 'options' => array('options' => 'sanitize_search_string'))
		), 'sess_reqprobe', $display_text);

		print 'ORDER[' . get_order_string() . ']';

		break;
	default:
		/* csrf-magic adds its token to the forms of an HTML page */
		print "<html><head><title>reqprobe</title></head><body>VIEW-OK<form method='post' action='reqprobe.php'></form></body></html>";
}
