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

include('./include/global.php');

set_default_action();

/* a list posted in place of the text is read as empty, as on the sign-in form */
foreach (array('password', 'password_confirm', 'current_password', 'ref') as $field) {
	if (!is_string(get_nfilter_request_var($field))) {
		set_request_var($field, '');
	}
}

$action = get_request_var('action');
switch ($action) {
	case 'checkpass':
		$error = secpass_check_pass(get_nfilter_request_var('password'));

		if ($error != '') {
			print $error;
		} else {
			print 'ok';
		}

		exit;

		break;
	default:
		/* a session ended by Logout Everywhere may not change the password */
		if (isset($_SESSION['sess_user_id']) && auth_session_revoked($_SESSION['sess_user_id'])) {
			kill_session_var('sess_user_id');
			auth_clear_session_caches();
		}

		/**
		 * If the user is not logged in, redirect back to the page they came
		 * of the login page.
		 */
		if (!isset($_SESSION['sess_user_id'])) {
			cacti_header('index.php');

			exit;
		}
}

$return = validate_redirect_url($_SERVER['HTTP_REFERER'] ?? '', 'index.php');

if (basename($return) != 'auth_changepassword.php') {
	if (strpos($return, '/plugins/') !== false) {
		$parts  = explode('/plugins/', $return);
		$return = $config['url_path'] . 'plugins/' . $parts[1];
	} else {
		$return = $config['url_path'] . basename($return);
	}

	$_SESSION['acp_return'] = $return;
} else {
	if (isset($_SESSION['acp_return'])) {
		$return = $_SESSION['acp_return'];
	} else {
		$return = $config['url_path'] . 'index.php';
	}
}

$user = db_fetch_row_prepared('SELECT *
	FROM user_auth
	WHERE id = ?',
	array($_SESSION['sess_user_id']));

$version = get_cacti_version();

if (!cacti_sizeof($user) || $user['realm'] != 0 || $user['enabled'] != 'on') {
	if (!cacti_sizeof($user)) {
		raise_message(44);
	} elseif ($user['realm'] != 0) {
		raise_message('nodomainpassword');
	} else {
		/* an account disabled while this session was open may not set a password */
		raise_message('nopassword');
	}

	cacti_redirect($return);

	exit;
}

if ($user['password_change'] != 'on') {
	raise_message('nopassword');

	/* destroy session information */
	kill_session_var('sess_user_id');

	// GHSA-cg45-2mww-g98p: revoke the server-side remember-me row too, not just the browser cookie.
	clear_auth_cookie();
	cacti_cookie_logout();

	cacti_header('index.php');

	exit;
}

/* find out if we are logged in as a 'guest user' or not, if we are redirect away from password change */
if (cacti_sizeof($user) && $user['id'] === get_guest_account()) {
	header('Location: graph_view.php');
	exit;
}

/* default to !bad_password */
$bad_password = false;
$errorMessage = '';

switch ($action) {
case 'changepassword':
	// Get current user
	$user_id = intval($_SESSION['sess_user_id']);

	// Get passwords entered for change
	$password         = get_nfilter_request_var('password');
	$password_confirm = get_nfilter_request_var('password_confirm');

	// Get current password as entered
	$current_password = get_nfilter_request_var('current_password');

	// Check the current password first, so the checks below reveal nothing to someone who does not know it
	if ((!empty($user['password']) || !empty($current_password)) && !compat_password_verify($current_password, $user['password'])) {
		$bad_password = true;
		$errorMessage = "<span class='badpassword_message'>" . __('Your current password is not correct. Please try again.') . "</span>";
		break;
	}

	// Secpass checking
	$error = secpass_check_pass($password);

	// Check new password passes basic checks
	if ($error != 'ok') {
		$bad_password = true;
		$errorMessage = "<span class='badpassword_message'>$error</span>";
		break;
	}

	// Check user password history
	if (!secpass_check_history($user_id, $password)) {
		$bad_password = true;
		$errorMessage = "<span class='badpassword_message'>" . __('You cannot use a previously entered password!') . "</span>";
		break;
	}

	// Password and Confirmed password checks
	if ($password !== $password_confirm) {
		$bad_password = true;
		$errorMessage = "<span class='badpassword_message'>" . __('Your new passwords do not match, please retype.') . "</span>";
		break;
	}

	// Check new password does not match stored password
	if (compat_password_verify($password, $user['password'])) {
		$bad_password = true;
		$errorMessage = "<span class='badpassword_message'>" . __('Your new password cannot be the same as the old password. Please try again.') . "</span>";
		break;
	}

	// If password isn't blank, password change is good to go
	if ($password != '') {
		if (read_config_option('secpass_expirepass') > 0) {
			db_execute_prepared("UPDATE user_auth
				SET lastchange = ?
				WHERE id = ?
				AND realm = 0
				AND enabled = 'on'",
				array(time(), $user_id));
		}

		$history = intval(read_config_option('secpass_history'));
		if ($history > 0) {
			$h = db_fetch_row_prepared("SELECT password, password_history
				FROM user_auth
				WHERE id = ?
				AND realm = 0
				AND enabled = 'on'",
				array($user_id));

			/* only an enabled local account keeps a history */
			if (cacti_sizeof($h)) {
				$op = $h['password'];
				$h  = explode('|', $h['password_history']);

				while (cacti_count($h) > $history - 1) {
					array_shift($h);
				}

				$h[] = $op;
				$h   = implode('|', $h);

				db_execute_prepared("UPDATE user_auth
					SET password_history = ?
					WHERE id = ?
					AND realm = 0
					AND enabled = 'on'",
					array($h, $user_id));
			}
		}

		db_execute_prepared('INSERT IGNORE INTO user_log
			(username, result, time, ip)
			VALUES (?, 3, NOW(), ?)',
			array($user['username'], get_client_addr()));

		db_check_password_length();

		db_execute_prepared("UPDATE user_auth
			SET must_change_password = '', password = ?
			WHERE id = ?",
			array(compat_password_hash($password, PASSWORD_DEFAULT), $user_id));

		// Clear the auth cache for the user
		db_execute_prepared("DELETE FROM user_auth_cache
			WHERE user_id = ?",
			array($_SESSION['sess_user_id']));

		// End the user's sessions, also those kept in files, and this one below
		auth_revoke_user_sessions($_SESSION['sess_user_id']);

		kill_session_var('sess_change_password');
		kill_session_var('sess_user_id');

		raise_message('password_success');

		// Redirect to login with new password
		header('Location: logout.php');

		exit;
	} else {
		$bad_password = true;
	}

	break;
}

if (api_plugin_hook_function('custom_password', OPER_MODE_NATIVE) == OPER_MODE_RESKIN) {
	exit;
}

if (get_request_var('action') == 'force') {
	$errorMessage = "<span class='loginErrors'>*** " . __('Forced password change') . " ***</span>";
}

/* Create tooltip for password complexity */
$secpass_tooltip = "<span style='font-weight:normal;'>" . __('Password requirements include:') . "</span><br>";
$secpass_body    = '';

if (read_config_option('secpass_minlen') > 0) {
	$secpass_body .= __('Must be at least %d characters in length', read_config_option('secpass_minlen'));
}

if (read_config_option('secpass_reqmixcase') == 'on') {
	$secpass_body .= ($secpass_body != '' ? '<br>':'') . __('Must include mixed case');
}

if (read_config_option('secpass_reqnum') == 'on') {
	$secpass_body .= ($secpass_body != '' ? '<br>':'') . __('Must include at least 1 number');
}

if (read_config_option('secpass_reqspec') == 'on') {
	$secpass_body .= ($secpass_body != '' ? '<br>':'') . __('Must include at least 1 special character');
}

if (read_config_option('secpass_history') != '0') {
	$secpass_body .= ($secpass_body != '' ? '<br>':'') . __('Cannot be reused for %d password changes', read_config_option('secpass_history')+1);
}

$secpass_tooltip .= $secpass_body;

$selectedTheme = get_selected_theme();

if (isset_request_var('ref')) {
	$ref       = (string) get_nfilter_request_var('ref');
	$ref_parts = parse_url($ref);
	$valid     = true;

	if (!is_array($ref_parts) || trim($ref) !== $ref || preg_match('/[\x00-\x1f\x7f\\\\]/', $ref)) {
		/* unparseable, padded, CR/LF or other control characters, or a backslash that browsers read as '/' */
		$valid = false;
	} elseif (isset($ref_parts['user']) || isset($ref_parts['pass'])) {
		$valid = false;
	} elseif (isset($ref_parts['scheme']) && !in_array(strtolower($ref_parts['scheme']), array('http', 'https'), true)) {
		$valid = false;
	} elseif (!isset($ref_parts['host'])) {
		/* only a relative ref may omit the host, 'https:evil.test' is not relative */
		$valid = !isset($ref_parts['scheme']) && strpos($ref, '//') !== 0;
	} else {
		/**
		 * The ref may only name this server: the host the request was sent to,
		 * or a name the server is known or configured by.  The ref host is
		 * never resolved, so no attacker chosen name is looked up.
		 */
		$known_hosts = array();
		$known_ports = array();

		$authorities = array(
			isset($_SERVER['HTTP_HOST'])   ? $_SERVER['HTTP_HOST']   : '',
			isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '',
			isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '',
			gethostname(),
			preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim((string) read_config_option('base_url'))),
		);

		foreach ($authorities as $authority) {
			$authority = trim((string) $authority);

			if ($authority === '') {
				continue;
			}

			if (filter_var($authority, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
				$authority = '[' . $authority . ']';
			}

			$authority_parts = parse_url('//' . $authority);

			if (is_array($authority_parts) && isset($authority_parts['host']) && $authority_parts['host'] !== '') {
				$known_hosts[] = strtolower(rtrim(trim($authority_parts['host'], '[]'), '.'));

				if (isset($authority_parts['port'])) {
					$known_ports[] = (int) $authority_parts['port'];
				}
			}
		}

		if (isset($_SERVER['SERVER_PORT']) && is_numeric($_SERVER['SERVER_PORT'])) {
			$known_ports[] = (int) $_SERVER['SERVER_PORT'];
		}

		$valid = in_array(strtolower(rtrim(trim($ref_parts['host'], '[]'), '.')), $known_hosts, true);

		/* an explicit port must be the scheme default or a port this server is reached on */
		if ($valid && isset($ref_parts['port'])) {
			$ref_scheme   = isset($ref_parts['scheme']) ? strtolower($ref_parts['scheme']) : '';
			$default_port = ($ref_scheme == 'https' ? 443 : ($ref_scheme == 'http' ? 80 : 0));
			$valid        = ((int) $ref_parts['port'] === $default_port || in_array((int) $ref_parts['port'], $known_ports, true));
		}
	}

	if (!$valid) {
		cacti_log('WARNING: User attempted to access Cacti from unknown URL', false, 'AUTH');

		raise_message('problems_with_page', __('There are problems with the Change Password page.  Contact your Cacti administrator right away.'), MESSAGE_LEVEL_ERROR);
		header('Location:index.php');
		exit;
	}
}

?>
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd">
<html lang='<?php print CACTI_LOCALE;?>' dir='<?php print get_locale_direction();?>'>
<head>
	<?php html_common_header(api_plugin_hook_function('change_password_title', __('Change Password')));?>
	<?php print get_md5_include_css('include/css/auth.css');?>
</head>
<body class='loginBody'>
	<div class='loginLeft'></div>
	<div class='loginCenter'>
		<div class='loginArea'>
			<div class='cactiLogoutLogo'></div>
			<form name='login' method='post' action='<?php print get_current_page();?>'>
				<fieldset class='cactiAuthFieldset'>
				<legend><?php print __('Change Password');?></legend>
				<input type='hidden' name='action' value='changepassword'>
				<input type='hidden' name='ref' value='<?php print html_escape(get_nfilter_request_var('ref')); ?>'>
				<input type='hidden' name='name' value='<?php print isset($user['username']) ? html_escape($user['username']) : '';?>'>
				<div class='loginTitle'>
<?php
$skip_current = (empty($user['password']));

if ($skip_current) {
	$title_message = __('Please enter your new Cacti password.');
} else {
	$title_message = __('Please enter your current password and your new<br>Cacti password.');
}
?>					<p><?php print $title_message;?></p>
				</div>
				<div class='cactiLogin'>
					<table role='presentation' class='cactiLoginTable'>
						<tr>
<?php if ($skip_current) { ?>
							<td><?php print __('Username');?></td>
							<td class='nowrap'><input type='hidden' id='current' name='current_password' autocomplete='current-password' value=''><?php print html_escape($user['username']);?></td>
<?php } else { ?>
							<td><label for='current'><?php print __('Current password');?></label></td>
							<td class='nowrap'><input type='password' class='ui-state-default ui-corner-all' id='current' name='current_password' autocomplete='current-password' size='20' placeholder='********'></td>
<?php } ?>
						</tr>
						<tr>
							<td><label for='password'><?php print __('New password');?></label></td>
							<td class='nowrap'><input type='password' class='ui-state-default ui-corner-all' id='password' name='password' autocomplete='off' size='20' placeholder='********'><?php print display_tooltip($secpass_tooltip);?></td>
						</tr>
						<tr>
							<td><label for='password_confirm'><?php print __('Confirm new password');?></label></td>
							<td class='nowrap'><input type='password' class='ui-state-default ui-corner-all' id='password_confirm' name='password_confirm' autocomplete='off' size='20' placeholder='********'></td>
						</tr>
						<tr>
							<td class='nowrap' colspan='2'><input type='submit' class='ui-button ui-corner-all ui-widget' value='<?php print __esc('Save'); ?>'>
								<?php if ($user['must_change_password'] != 'on') { ?>
								<input type='button' class='ui-button ui-corner-all ui-widget passwordReturn' data-location='<?php print $return;?>' value='<?php print __esc('Return'); ?>'>
								<?php } ?>
							</td>
						</tr>
					</table>
				</div>
				</fieldset>
			</form>
			<div class='loginErrors'><?php print $errorMessage ?></div>
		</div>
		<div class='versionInfo'><?php print __('Version %s | %s', $version, COPYRIGHT_YEARS_SHORT); ?></div>
	</div>
	<div class='loginRight'></div>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

	var minChars=<?php print json_encode((int) read_config_option('secpass_minlen'));?>;

	function checkPassword() {
		if ($('#password').val().length == 0) {
			$('#pass').remove();
			$('#passconfirm').remove();
		} else if ($('#password').val().length < minChars) {
			$('#pass').remove();
			$('#password').after('<div id="pass" class="password badpassword fa fa-times" title="<?php print __esc('Password Too Short');?>"></div>');
			$('.password').tooltip();
		} else {
			$.post('auth_changepassword.php?action=checkpass', { password: $('#password').val(), password_confirm: $('#password_confirm').val(), __csrf_magic: csrfMagicToken } ).done(function(data) {
				if (data == 'ok') {
					$('#pass').remove();
					$('#password').after('<div id="pass" class="password goodpassword fa fa-check" title="<?php print __esc('Password Validation Passes');?>"></div>');
					$('.password').tooltip();
					checkPasswordConfirm();
				} else {
					$('#pass').remove();
					$('#password').after('<div id="pass" class="password badpassword fa fa-times" title="'+data+'"></div>');
					$('.password').tooltip();
				}
			});
		}
	}

	function checkPasswordConfirm() {
		if ($('#password_confirm').val().length > 0) {
			if ($('#password').val() != $('#password_confirm').val()) {
				$('#passconfirm').remove();
				$('#password_confirm').after('<div id="passconfirm" class="passconfirm badpassword fa fa-times" title="<?php print __esc('Passwords do Not Match');?>"></div>');
				$('.passconfirm').tooltip();
			} else {
				$('#passconfirm').remove();
				$('#password_confirm').after('<div id="passconfirm" class="passconfirm goodpassword fa fa-check" title="<?php print __esc('Passwords Match');?>"></div>');
				$('.passconfirm').tooltip();
			}
		} else {
			$('#passconfirm').remove();
		}
	}

	var password_change = $('#password_change').is(':checked');

	$(function() {
		$('.passwordReturn').on('click', function() {
			var url = $(this).data('location');

			document.location = url;
		});

		$('#current').focus();

		/* clear passwords */
		$('#password').val('');
		$('#password_confirm').val('');

		$('#password').on('keyup', function() {
			checkPassword();
		});

		$('#password_confirm').on('keyup', function() {
			checkPasswordConfirm();
		});
	});
	</script>
<?php

include_once('./include/global_session.php');

print "</body>
	</html>\n";
