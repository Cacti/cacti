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
 */

/*
 * The REST API top tab. Every REST API page is a sub-tab of this script:
 * documentation, column reference, graph export help and the caller's own
 * keys for everyone with the REST API User realm, plus usage, keys,
 * limits, plugin resources and status for REST API administrators.
 */

require('./include/auth.php');
require_once(CACTI_PATH_BASE . '/api/include/router.php');
require_once(CACTI_PATH_BASE . '/api/include/rest/loader.php');
require_once(CACTI_PATH_BASE . '/api/include/rest/ui/ui.php');
require_once(CACTI_PATH_BASE . '/api/include/rest/ui/cards.php');
require_once(CACTI_PATH_BASE . '/api/include/rest/ui/page_docs.php');
require_once(CACTI_PATH_BASE . '/api/include/rest/ui/page_keys.php');
require_once(CACTI_PATH_BASE . '/api/include/rest/ui/page_admin.php');

$rest_api_user  = rest_api_int($_SESSION['sess_user_id']);
$rest_api_admin = rest_api_user_has_realm($rest_api_user, 'rest_api_admin.php');

set_default_action();

$rest_api_action = get_request_var('action');

if (in_array($rest_api_action, ['create', 'renew', 'revoke'], true)) {
	rest_api_keys_post($rest_api_action, $rest_api_user);
}

if (in_array($rest_api_action, ['revoke_key', 'save_limit', 'save_page_size', 'delete_limit', 'approve', 'unapprove', 'builtin_hide', 'builtin_show', 'run_maintenance', 'card', 'cards_layout', 'cards_refresh', 'ajax_users'], true)) {
	if (!$rest_api_admin) {
		http_response_code(403);

		exit;
	}

	if (in_array($rest_api_action, ['card', 'cards_layout', 'cards_refresh'], true)) {
		rest_api_admin_cards_ajax($rest_api_action, $rest_api_user);
	}

	if ($rest_api_action === 'ajax_users') {
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: private, no-cache');

		print json_encode(rest_api_user_search(rest_api_str(get_nfilter_request_var('term'))));

		exit;
	}

	rest_api_admin_post($rest_api_action, $rest_api_user);
}

if ($rest_api_action === 'spec') {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: private, no-cache');
	header('X-Content-Type-Options: nosniff');

	print json_encode(rest_api_openapi_spec($rest_api_user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

	exit;
}

$rest_api_tabs = rest_api_page_tabs($rest_api_admin);
$rest_api_tab  = rest_api_str(get_nfilter_request_var('tab'));

if (!isset($rest_api_tabs[$rest_api_tab])) {
	$rest_api_tab = (string) array_key_first($rest_api_tabs);
}

general_header();

rest_api_ui_assets();

print "<div class='tabs'><nav><ul role='tablist'>";

foreach ($rest_api_tabs as $name => $label) {
	print "<li class='subTab'><a class='tab" . ($name === $rest_api_tab ? ' selected' : '') . "' href='" . html_escape(rest_api_ui_url('rest_api.php?tab=' . $name)) . "'>" . html_escape($label) . '</a></li>';
}

print '</ul></nav></div>';

switch ($rest_api_tab) {
	case 'columns':
		rest_api_docs_columns($rest_api_user);

		break;
	case 'export':
		rest_api_docs_export($rest_api_user);

		break;
	case 'mykeys':
		rest_api_ui_keys_panel($rest_api_user, 'rest_api.php?tab=mykeys');

		break;
	case 'usage':
		rest_api_admin_usage();

		break;
	case 'keys':
		rest_api_admin_keys();

		break;
	case 'limits':
		rest_api_admin_limits();

		break;
	case 'resources':
		rest_api_admin_resources();

		break;
	case 'status':
		rest_api_admin_status();

		break;
	default:
		rest_api_docs_page($rest_api_user);
}

bottom_footer();

/**
 * Sub-tabs of the REST API tab the user may open, in display order; the
 * first is the default. Administrators start on Status, followed by the
 * other administration tabs and then the tabs every API user has.
 *
 * @param bool $admin User holds the REST API Admin realm.
 *
 * @return array<string,string> tab => label
 */
function rest_api_page_tabs(bool $admin) : array {
	$tabs = [];

	if ($admin) {
		$tabs = [
			'status'    => __('Status'),
			'usage'     => __('Usage'),
			'limits'    => __('Limits'),
			'keys'      => __('All Keys'),
			'resources' => __('Plugin Resources'),
		];
	}

	return $tabs + [
		'docs'    => __('Endpoints'),
		'export'  => __('Graph Export'),
		'mykeys'  => __('My API Keys'),
		'columns' => __('Column Reference'),
	];
}
