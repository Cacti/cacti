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
include('./include/auth.php');

global $config;

set_default_action();

/**
 * Web Basic Single Logout applies only to the user menu Logout. A bare
 * logout.php is also used by recovery paths, which must not end the
 * identity provider session.
 */
$slo_url = get_request_var('action') == 'logout' ? auth_basic_logout_url() : '';

/* A Single Logout also ends the identity provider session, so without a request token ask first */
$slo_confirm = $slo_url != '' && !auth_basic_logout_request_valid();

if (!$slo_confirm) {
	api_plugin_hook('logout_pre_session_destroy');

	/* Revoke persistent authentication on every logout path, before browser state. */
	clear_auth_cookie();

	/* Note: logout is reachable via GET without CSRF token. Impact is limited
	 * to forced-logout (annoyance, no privilege escalation). SameSite=Strict
	 * on the session cookie prevents cross-site exploitation on modern browsers.
	 * Tracked in issue #7051 (csrf-magic evaluation). */


	/* Clear session */
	cacti_cookie_logout();
	cacti_session_destroy();

	api_plugin_hook('logout_post_session_destroy');
}

$version = get_cacti_version();

if ($slo_url != '' && !$slo_confirm) {
	header('Location: ' . $slo_url);
	exit;
}

/* allow for plugin based logout page */
if (!$slo_confirm && api_plugin_hook_function('custom_logout_message', OPER_MODE_NATIVE) === OPER_MODE_RESKIN) {
	exit;
}

/* Check to see if we are using Web Basic Auth */
if ($slo_confirm || get_request_var('action') == 'timeout' || get_request_var('action') == 'disabled' || get_request_var('action') == 'remote' || get_request_var('action') == 'slo') {
	$title = __('Automatic Logout');

	if ($slo_confirm) {
		$title   = __('Logout');
		$message = __('Logout of Cacti and your identity provider?');
	} elseif (get_request_var('action') == 'timeout') {
		$message = __('You have been logged out of Cacti due to a session timeout.');
	} elseif (get_request_var('action') == 'disabled') {
		$message = __('You have been logged out of Cacti due to an account suspension.');
	} elseif (get_request_var('action') == 'remove') {
		$message = __('You have been logged out of Cacti due to a Remote Data Collector state change');
	} elseif (get_request_var('action') == 'slo') {
		$title   = __('Logout');
		$message = __('You have been logged out of Cacti.');
	} else {
		$message = '';
	}

	if ($slo_confirm) {
		/* csrf-magic adds the request token to this local POST form */
		$close = "<form method='post' action='logout.php'><input type='hidden' name='action' value='logout'><input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Logout') . "'></form><center>[<a href='index.php'>" . __('Cancel') . '</a>]</center>';
	} elseif (get_request_var('action') == 'slo') {
		$close = '<p>' . __('Please close your browser window to complete the logout.') . '</p>';
	} else {
		$close = '<p>' . __('Please close your browser or %sLogin Again%s', '</p><center>[<a href="index.php">', '</a>]</center>');
	}

	print "<!DOCTYPE HTML PUBLIC '-//W3C//DTD HTML 4.01 Transitional//EN' 'http://www.w3.org/TR/html4/loose.dtd'>";
	print "<html lang='" . CACTI_LOCALE . "' dir='" . get_locale_direction() . "'>";
	print "<head>";
	html_common_header(__('Logout of Cacti'));
	print "</head>";
	print "<body class='logoutBody'>
	<div class='logoutLeft'></div>
	<div class='logoutCenter'>
		<div class='logoutArea'>
			<div class='cactiLogoutLogo'></div>
			<legend>" . $title . "</legend>
			<div class='logoutTitle'>
				<p>" . $message . "</p>
				" . $close . "
			</div>
			<div class='logoutErrors'></div>
		</div>
		<div class='versionInfo'>" . __('Version %s', $version) . " | " . COPYRIGHT_YEARS_SHORT . "</div>
	</div>
	<div class='logoutRight'></div>
	<script type='text/javascript' " . CactiSecureHeaders::getNonceAttribute() . ">
	$(function() {
		if (typeof myRefresh != 'undefined') {
			clearTimeout(myRefresh);
		}

		$('.loginLeft').css('width',parseInt($(window).width()*0.33)+'px');
		$('.loginRight').css('width',parseInt($(window).width()*0.33)+'px');
	});
	</script>";
	include('./include/global_session.php');
	print "</body>
	</html>";
} else {
	/* Default action */
	header('Location: index.php');
}
