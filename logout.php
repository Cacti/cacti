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

define('CACTI_IN_INSTALL', 1);
require('./include/auth.php');

set_default_action();

// Web Basic Single Logout applies only to the user menu Logout. A bare
// logout.php is also used by recovery paths, which must not end the
// identity provider session.
$slo_url = (grv('action') == 'logout' ? auth_basic_logout_url() : '');

// A Single Logout also ends the identity provider session, so without a request token ask first
$slo_confirm = ($slo_url != '' && !auth_basic_logout_request_valid());

if (!$slo_confirm) {
	// forcibly unlock cacti if the user logg's out
	$admin_user = read_config_option('admin_user');
	$lockout    = read_config_option('cacti_lockout_status', true);

	if ($lockout != '') {
		$lockout = json_decode($lockout, true);

		if ($admin_user == $_SESSION[SESS_USER_ID] && $lockout['session'] == session_id()) {
			set_config_option('cacti_lockout_status', '');
		}
	}

	audit_logout_pre_session_destroy();

	api_plugin_hook('logout_pre_session_destroy');

	// Revoke the server-side remember-me token first: cacti_cookie_logout() unsets
	// $_COOKIE['cacti_remembers'], and clear_auth_cookie() reads that cookie to find
	// the row to delete. Running it afterwards (or only in the default branch below)
	// left the user_auth_cache token valid after every logout.
	clear_auth_cookie();

	// Clear session
	cacti_cookie_logout();
	cacti_session_destroy();

	audit_logout_post_session_destroy();

	api_plugin_hook('logout_post_session_destroy');
}

$version = CACTI_VERSION;

if ($slo_url != '' && !$slo_confirm) {
	header('Location: ' . $slo_url);

	exit;
}

// allow for plugin based logout page
if (!$slo_confirm && api_plugin_hook_function('custom_logout_message', OPER_MODE_NATIVE) === OPER_MODE_RESKIN) {
	exit;
}

if ($slo_confirm) {
	// The guard adds the request token to this local POST form. The button posts to
	// action=logout so a rejected token redirects back to this confirmation.
	html_auth_header('logout', __('Logout of Cacti'), __('Logout'), __('Logout of Cacti and your identity provider?'));
	print "<tr><td><button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active' formaction='logout.php?action=logout' value='logout'>" . __esc('Logout') . '</button> [<a href="index.php">' . __('Cancel') . '</a>]</td></tr>';
	html_auth_footer('logout', '', '');
} elseif (grv('action') == 'slo') {
	html_auth_header('logout', __('Logout of Cacti'), __('Logout'), __('You have been logged out of Cacti.'));
	print '<div>' . __('Please close your browser window to complete the logout.') . '</div>';
	html_auth_footer('logout', __('Cookies have been cleared'), '');
} elseif (grv('action') == 'timeout' || grv('action') == 'disabled' || grv('action') == 'remote') {
	$hook   = 'logout';
	$reason = __('a Session Timeout');

	if (grv('action') == 'disabled') {
		$hook   = 'disabled';
		$reason = __('an Account Suspension');
	} elseif (grv('action') == 'remote') {
		$hook   = 'logout';
		$reason = __('a change in state of the Remote Data Collector');
	}

	html_auth_header($hook, __('Logout of Cacti'),  __('Automatic Logout'), __('You have been logged out of Cacti due to %s.', $reason));
	print '<div>' . __('Please close your browser or %sLogin Again%s', '[<a href="index.php">', '</a>]') . '</div>';
	html_auth_footer($hook, __('Cookies have been cleared'), '');
} else {
	// Default action (the remember-me token was already revoked above)
	header('Location: index.php');
}
