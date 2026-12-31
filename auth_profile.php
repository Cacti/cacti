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
require_once(CACTI_PATH_LIBRARY . '/user_setting_validation.php');

use Cacti\Auth\BasicAuthLoginProvider;
use Cacti\Auth\CredentialLoginProviderInterface;
use Cacti\Auth\FreshAuthentication;
use Cacti\Auth\LocalAuthLoginProvider;
use Cacti\Auth\LoginProviderFactory;
use Cacti\Auth\LoginProviderInterface;
use Cacti\Auth\OpenIdLoginProvider;
use Cacti\Auth\SamlLoginProvider;

// set default action
set_default_action();

if (grv('action') === 'confirm_mfa_identity') {
	auth_profile_require_post();
	auth_profile_deny_guest_write();
	auth_profile_confirm_mfa_identity();
	exit;
}

if (in_array(grv('action'), ['enable_2fa', 'disable_2fa', 'verify_2fa'], true)
	&& !FreshAuthentication::isFresh((int) $_SESSION[SESS_USER_ID])) {
	auth_profile_require_post();
	auth_profile_deny_guest_write();
	http_response_code(403);
	print json_encode(['status' => 403, 'text' => __('Confirm your identity in the 2FA settings tab.')]);
	exit;
}

// These actions revoke sessions or delete stored settings, so they must
// arrive by POST with a CSRF token.
if (in_array(grv('action'), ['logout_everywhere', 'clear_user_settings', 'reset_default'], true)) {
	csrf_require_post();
}

switch (grv('action')) {
	case 'save':
		auth_profile_require_post();
		form_save();

		break;
	case 'logout_everywhere':
		api_auth_logout_everywhere();

		break;
	case 'clear_user_settings':
		api_auth_clear_user_settings();

		break;
	case 'reset_default':
		$name  = gnrv('name');

		if (is_string($name) && $name !== '') {
			api_auth_clear_user_setting($name);
		}

		break;
	case 'update_data':
		auth_profile_require_post();
		$name  = gnrv('name');
		$value = gnrv('value');

		$current_tab = gnrv('tab');

		if ($current_tab == 'general') {
			if (is_string($name) && is_string($value)) {
				api_auth_update_user_setting($name, $value);
			}
		} else {
			api_plugin_hook_function('auth_profile_update_data', $current_tab);
		}

		break;
	case 'disable_2fa':
		auth_profile_require_post();
		auth_profile_deny_guest_write();
		print disable_2fa($_SESSION[SESS_USER_ID]);

		exit;

	case 'enable_2fa':
		auth_profile_require_post();
		auth_profile_deny_guest_write();
		print enable_2fa($_SESSION[SESS_USER_ID]);

		exit;

	case 'verify_2fa':
		auth_profile_require_post();
		auth_profile_deny_guest_write();
		print verify_2fa($_SESSION[SESS_USER_ID], substr('000000' . gnrv('code'), -6));

		exit;

	default:
		// We must exempt ourselves from the page refresh, or else the settings page could update while the user is making changes
		$_SESSION['custom'] = 1;
		general_header();

		unset($_SESSION['custom']);

		// ================= input validation =================
		gfrv('tab', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([0-9a-z_A-Z]+)$/']]);
		// ====================================================

		// present a tabbed interface
		$tabs = [
			'general'  => [
				'display' => __('General'),
				'url'     => CACTI_PATH_URL . 'auth_profile.php?tab=general'
			],
			'2fa' => [
				'display' => __('2FA'),
				'url'     => CACTI_PATH_URL . 'auth_profile.php?tab=2fa'
			],
		];

		if (read_config_option('secpass_2fa_enabled') == '') {
			unset($tabs['2fa']);
		}

		// keys are kept on the main server
		if (POLLER_ID == 1 && read_config_option('api_enabled') == 'on' && is_realm_allowed(30)) {
			$tabs['rest_api'] = [
				'display' => __('API Keys'),
				'url'     => CACTI_PATH_URL . 'auth_profile.php?tab=rest_api'
			];
		}

		$tabs = api_plugin_hook_function('auth_profile_tabs', $tabs);

		// set the default tab
		load_current_session_value('tab', 'sess_profile_tabs', 'general');
		$current_tab = gnrv('tab');

		if (cacti_sizeof($tabs) > 1) {
			$i = 0;

			// draw the tabs
			print "<div class='tabs'><nav><ul role='tablist'>";

			foreach ($tabs as $tab_short_name => $attribs) {
				print "<li class='subTab'><a class='tab" . (($tab_short_name == $current_tab) ? " selected'" : "'") .
					" href='" . htmle($attribs['url']) .
					"'>" . $attribs['display'] . '</a></li>';

				$i++;
			}

			print '</ul></nav></div>';
		}

		if ($current_tab == 'general') {
			settings();
			settings_javascript();
		} elseif ($current_tab == 'rest_api' && isset($tabs['rest_api'])) {
			require_once(CACTI_PATH_BASE . '/api/include/rest/loader.php');
			require_once(CACTI_PATH_BASE . '/api/include/rest/ui/ui.php');

			rest_api_ui_keys_panel((int) $_SESSION[SESS_USER_ID], 'auth_profile.php?tab=rest_api');
		} elseif ($current_tab == '2fa') {
			settings_2fa();
		} else {
			api_plugin_hook_function('auth_profile_run_action', grv('tab'));
		}

		bottom_footer();

		break;
}

function auth_profile_require_post() : void {
	if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
		http_response_code(405);
		print json_encode(['status' => 405, 'text' => __('Method not allowed')]);

		exit;
	}
}

function auth_profile_deny_guest_write() : void {
	$user = $_SESSION[SESS_USER_ID] ?? 0;

	if (empty($user) || cacti_user_is_guest_account($user, get_guest_account())) {
		http_response_code(403);
		print json_encode(['status' => 403, 'text' => __('Permission Denied')]);

		exit;
	}
}

function api_auth_logout_everywhere() : void {
	$user = $_SESSION[SESS_USER_ID] ?? 0;

	if (cacti_user_is_guest_account($user, get_guest_account())) {
		http_response_code(403);

		return;
	}

	if (!empty($user)) {
		db_execute_prepared('DELETE FROM user_auth_cache
			WHERE user_id = ?',
			[$user]
		);

		// Revoking the remember-me tokens is not enough: a database session on
		// another device stays authenticated until it expires. Terminate the
		// user's other sessions too, keeping the current one so the action does
		// not log the caller out mid-request.
		db_execute_prepared('DELETE FROM sessions
			WHERE user_id = ?
			AND id != ?',
			[$user, session_id()]);
	}
}

function api_auth_clear_user_settings() : void {
	$user = $_SESSION[SESS_USER_ID] ?? 0;

	if (cacti_user_is_guest_account($user, get_guest_account()) || !is_view_allowed('graph_settings')) {
		http_response_code(403);

		return;
	}

	if (!empty($user)) {
		if (isrv('tab') && gnrv('tab') == 'general') {
			db_execute_prepared('DELETE FROM settings_user
				WHERE user_id = ?',
				[$user]
			);

			kill_session_var(OPTIONS_USER);
		} elseif (isrv('tab')) {
			api_plugin_hook('auth_profile_reset');
		}

		raise_message('37');
	}
}

function api_auth_clear_user_setting(string $name) : void {
	global $settings_user;

	$user = $_SESSION[SESS_USER_ID] ?? 0;

	if (cacti_user_is_guest_account($user, get_guest_account()) || !is_view_allowed('graph_settings')) {
		http_response_code(403);

		return;
	}

	if (read_config_option('client_timezone_support') == '0') {
		unset($settings_user['client_timezone_support']);
	}

	if (!empty($user)) {
		if (isrv('tab') && gnrv('tab') == 'general') {
			db_execute_prepared('DELETE FROM settings_user
				WHERE user_id = ?
				AND name = ?',
				[$user, $name]
			);

			foreach ($settings_user as $settings) {
				if (isset($settings[$name])) {
					if (isset($settings[$name]['default'])) {
						db_execute_prepared('INSERT INTO settings_user
							(name, value, user_id)
							VALUES (?, ?, ?)',
							[$name, $settings[$name]['default'], $user]
						);

						header('Content-Type: application/json');
						print json_encode(['id' => $name, 'value' => $settings[$name]['default']]);

						kill_session_var(OPTIONS_USER);

						break;
					}
				}
			}
		} else {
			api_plugin_hook_function('auth_profile_reset_value', $name);
		}
	}
}

function api_auth_update_user_setting(string $name, string $value) : void {
	global $settings_user;

	$user = $_SESSION[SESS_USER_ID] ?? 0;

	if (cacti_user_is_guest_account($user, get_guest_account())) {
		http_response_code(403);

		return;
	}

	if (!empty($user)) {
		if ($name == 'full_name' || $name == 'email_address') {
			db_execute_prepared("UPDATE user_auth
				SET $name = ?
				WHERE id = ?",
				[$value, $user]
			);
		} else {
			if (!is_view_allowed('graph_settings')) {
				http_response_code(403);

				return;
			}

			foreach ($settings_user as $settings) {
				if (isset($settings[$name])) {
					$validated_value = cacti_validate_user_setting_value($name, $value, $settings[$name]);

					if ($validated_value === false) {
						http_response_code(400);

						return;
					}

					db_execute_prepared('REPLACE INTO settings_user
						(name, value, user_id)
						VALUES (?, ?, ?)',
						[$name, $validated_value, $user]
					);

					kill_session_var(OPTIONS_USER);
					kill_session_var('selected_theme');
					kill_session_var(SESS_USER_LANGUAGE);

					break;
				}
			}
		}
	}
}

function form_save() : void {
	global $errors, $settings_user;

	auth_profile_deny_guest_write();

	// Save the users profile information
	if (isrv('full_name') && isrv('email_address') && isset($_SESSION[SESS_USER_ID])) {
		db_execute_prepared('UPDATE user_auth
			SET full_name = ?, email_address = ?
			WHERE id = ?',
			[
				gnrv('full_name'),
				gnrv('email_address'),
				$_SESSION[SESS_USER_ID]
			]
		);
	}

	$errors = [];

	$currentTab = '';

	if (isrv('tab')) {
		// ================= input validation =================
		gfrv('tab', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([0-9a-z_A-Z]+)$/']]);
		// ====================================================
		$currentTab = (string) gnrv('tab');
	}

	// Save the users graph settings if they have permission
	if (is_view_allowed('graph_settings') == true && $currentTab === 'general') {
		save_user_settings($_SESSION[SESS_USER_ID]);
	} elseif ($currentTab !== '') {
		api_plugin_hook('auth_profile_save');
	}

	if (cacti_sizeof($errors) == 0) {
		raise_message(1);
	} else {
		raise_message(35);

		foreach ($errors as $error) { // @phpstan-ignore-line
			raise_message($error);
		}
	}

	// reset local settings cache so the user sees the new settings
	kill_session_var(SESS_USER_LANGUAGE);
	kill_session_var(OPTIONS_USER);
	kill_session_var('selected_theme');

	$tab = ($currentTab !== '') ? ('?tab=' . rawurlencode($currentTab)) : '';
	header('Location: auth_profile.php' . $tab);
}

function settings() : bool {
	global $tabs_graphs, $settings_user, $current_user, $graph_views, $current_user;

	// you cannot have per-user graph settings if cacti's user management is not turned on
	if (read_config_option('auth_method') == AUTH_METHOD_NONE) {
		raise_message(6);

		return false;
	}

	$referer = validate_redirect_url($_SERVER['HTTP_REFERER'] ?? '', 'graph_view.php');

	if (!str_contains($referer, 'auth_profile.php')) {
		$timespan_sel_pos = strpos($referer, '&predefined_timespan');

		if ($timespan_sel_pos !== false) {
			$referer = substr($referer, 0, $timespan_sel_pos);
		}

		$_SESSION['profile_referer'] = $referer;
	}

	form_start('auth_profile.php', 'chk');

	html_start_box(__('User Account Details'), '100%', true, 3, 'center', '');

	$current_user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE id = ?',
		[$_SESSION[SESS_USER_ID]]
	);

	if (!cacti_sizeof($current_user)) {
		return false;
	}

	// Set the graph views the user has permission to
	unset($graph_views);

	if (is_view_allowed('show_tree')) {
		$graph_views[1] = __('Tree View');
	}

	if (is_view_allowed('show_list')) {
		$graph_views[2] = __('List View');
	}

	if (is_view_allowed('show_preview')) {
		$graph_views[3] = __('Preview View');
	}

	if (isset($graph_views) && cacti_sizeof($graph_views)) {
		$settings_user['general']['default_view_mode']['array'] = $graph_views;
	} else {
		unset($settings_user['general']['default_view_mode']);
	}

	// file: user_admin.php, action: user_edit (host)
	$fields_user = [
		'username' => [
			'method'        => 'value',
			'friendly_name' => __('User Name'),
			'description'   => __('The login name for this user.'),
			'value'         => '|arg1:username|',
			'max_length'    => '40',
			'size'          => '40'
		],
		'full_name' => [
			'method'        => 'textbox',
			'friendly_name' => __('Full Name'),
			'description'   => __('A more descriptive name for this user, that can include spaces or special characters.'),
			'value'         => '|arg1:full_name|',
			'max_length'    => '120',
			'size'          => '60'
		],
		'email_address' => [
			'method'        => 'textbox',
			'type'          => 'email',
			'friendly_name' => __('Email Address'),
			'description'   => __('An Email Address you be reached at.'),
			'value'         => '|arg1:email_address|',
			'max_length'    => '60',
			'size'          => '60'
		],
		'clear_settings' => [
			'method'        => 'button',
			'friendly_name' => __('Clear User Settings'),
			'description'   => __('Return all User Settings to Default values.'),
			'value'         => __('Clear User Settings'),
			'on_click'      => 'clearUserSettings()'
		],
		'private_data' => [
			'method'        => 'button',
			'friendly_name' => __('Clear Private Data'),
			'description'   => __('Clear Private Data including Column sizing.'),
			'value'         => __('Clear Private Data'),
			'on_click'      => 'clearPrivateData()'
		]
	];

	if (read_config_option('auth_cache_enabled') == 'on') {
		$fields_user += [
			'logout_everywhere' => [
				'method'        => 'button',
				'friendly_name' => __('Logout Everywhere'),
				'description'   => __('Clear all your Login Session Tokens from all devices that you have logged into using your session cookies.'),
				'value'         => __('Logout Everywhere'),
				'on_click'      => 'logoutEverywhere()'
			]
		];
	}

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($fields_user, $current_user)
		]
	);

	html_end_box(true, true);

	if (is_view_allowed('graph_settings') == true) {
		if (read_config_option('client_timezone_support') == 0) {
			unset($settings_user['general']['client_timezone_support']);
		}

		$settings_user['tree']['default_tree_id']['sql'] = get_allowed_trees(false, true);

		html_start_box(__('User Settings'), '100%', true, 3, 'center', '');

		foreach ($settings_user as $tab_short_name => $tab_fields) {
			$collapsible = true;

			print "<div class='spacer formHeader collapsible' id='row_$tab_short_name'><div class='formHeaderText'>" . $tabs_graphs[$tab_short_name] . "<div style='float:right;padding-right:4px;'><i class='ti ti-chevrons-up'></i></div>" . '</div></div>';

			$form_array = [];

			foreach ($tab_fields as $field_name => $field_array) {
				$form_array += [$field_name => $tab_fields[$field_name]];

				if ((isset($field_array['items'])) && (is_array($field_array['items']))) {
					foreach ($field_array['items'] as $sub_field_name => $sub_field_array) {
						if (user_setting_exists($sub_field_name, $_SESSION[SESS_USER_ID])) {
							$form_array[$field_name]['items'][$sub_field_name]['form_id'] = 1;
						}

						$form_array[$field_name]['items'][$sub_field_name]['value'] =  db_fetch_cell_prepared('SELECT value
							FROM settings_user
							WHERE name = ?
							AND user_id = ?',
							[$sub_field_name, $_SESSION[SESS_USER_ID]]
						);
					}
				} else {
					if (user_setting_exists($field_name, $_SESSION[SESS_USER_ID])) {
						$form_array[$field_name]['form_id'] = 1;
					}

					$user_row = db_fetch_row_prepared('SELECT value
						FROM settings_user
						WHERE name = ?
						AND user_id = ?',
						[$field_name, $_SESSION[SESS_USER_ID]]
					);

					if (cacti_sizeof($user_row)) {
						$form_array[$field_name]['user_set'] = true;
						$form_array[$field_name]['value']    = $user_row['value'];
					} else {
						$form_array[$field_name]['user_set'] = false;
						$form_array[$field_name]['value']    = null;
					}
				}
			}

			draw_edit_form(
				[
					'config' => [
						'no_form_tag' => true
					],
					'fields' => $form_array
				]
			);
		}

		print '</td></tr>';

		html_end_box(true, true);
	}

	form_hidden_box('save_component_graph_config', '1', '');

	$buttons = [
		[
			'id'     => 'return',
			'value'  => __('Return'),
			'method' => 'return'
		]
	];

	form_save_buttons($buttons, $_SESSION['profile_referer']);

	form_end();

	return true;
}

/**
 * Return the sign-in provider for an account's realm.
 *
 * Local (0) and Web Basic Authentication (2) accounts have no login_providers
 * row, so they are built here the way auth_login.php builds them.
 *
 * @param int $realm The account's realm.
 *
 * @return LoginProviderInterface|null The provider, or null when the realm has none.
 */
function auth_profile_login_provider(int $realm) : ?LoginProviderInterface {
	return match ($realm) {
		0       => new LocalAuthLoginProvider(),
		2       => new BasicAuthLoginProvider(),
		default => LoginProviderFactory::fromRealm($realm),
	};
}

/** Resolve a challenge from the signed-in account's registered realm. */
function auth_profile_confirm_mfa_identity() : void {
	if (filter_has_var(INPUT_POST, 'cancel_confirmation')) {
		unset($_SESSION['sess_mfa_challenge']);
		cacti_redirect(CACTI_PATH_URL . 'graph_view.php');
	}

	$user = db_fetch_row_prepared('SELECT id, username, realm, enabled, locked, tfa_enabled, tfa_secret FROM user_auth WHERE id = ?', [$_SESSION[SESS_USER_ID]]);

	if (!is_array($user) || !$user || $user['enabled'] !== 'on' || $user['locked'] === 'on') {
		http_response_code(403);

		return;
	}

	$user_id  = (int) $user['id'];
	$realm    = (int) $user['realm'];
	$provider = auth_profile_login_provider($realm);

	if ($provider instanceof OpenIdLoginProvider || $provider instanceof SamlLoginProvider) {
		$provider->challenge(FreshAuthentication::begin($user_id, $realm));
	}

	if ($provider instanceof BasicAuthLoginProvider && $provider->isEnabled()) {
		// the same sanitized form include/auth.php uses to find the realm 2 account
		$server_user = get_basic_auth_username();
		$tfa_secret  = $user['tfa_enabled'] === 'on' ? (string) $user['tfa_secret'] : '';
		$code        = filter_input(INPUT_POST, 'confirmation_code', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR);
		$code        = is_string($code) ? trim($code) : '';

		auth_checkclear_lockout($user['username'], $realm);

		// Only a submitted authenticator code is a guess; the server-authenticated
		// name alone is not, so it is neither counted nor refused.
		$guess = $tfa_secret !== '' && $code !== '';

		if (!auth_process_lockout_check($user['username'], $realm)
			&& !($guess && auth_throttle_attempt('confirm', $user['username'], auth_realm_token($realm), userId: $user_id) !== null)) {
			if (FreshAuthentication::confirmServerAuthenticated($user_id, $user['username'],
				$server_user === false ? false : sanitize_search_string($server_user), $tfa_secret, $code)) {
				if ($guess) {
					auth_throttle_clear('confirm', $user['username'], auth_realm_token($realm), userId: $user_id);
				}

				cacti_redirect(CACTI_PATH_URL . 'auth_profile.php', ['tab' => '2fa']);
			}

			// a wrong authenticator code counts toward the account lockout, like a wrong password
			if ($tfa_secret !== '' && $code !== '') {
				auth_process_lockout($user['username'], $realm);
			}
		}
	}

	$password = filter_input(INPUT_POST, 'confirmation_password', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR);

	if ($provider instanceof CredentialLoginProviderInterface && is_string($password) && $password !== '') {
		auth_checkclear_lockout($user['username'], $realm);

		// Sign-in Throttling counts each confirmation before the password is checked.
		if (!auth_process_lockout_check($user['username'], $realm)
			&& auth_throttle_attempt('confirm', $user['username'], auth_realm_token($realm), userId: $user_id) === null) {
			$result = $provider->authenticate($user['username'], $password);

			if ($result->success && $result->username === $user['username']) {
				auth_throttle_clear('confirm', $user['username'], auth_realm_token($realm), userId: $user_id);
				FreshAuthentication::record($user_id, time());
				cacti_redirect(CACTI_PATH_URL . 'auth_profile.php', ['tab' => '2fa']);
			}

			if ($result->isCredentialFailure && $realm !== 0) {
				auth_process_lockout($user['username'], $realm);
			}
		}
	}

	http_response_code(403);
	print __esc('Unable to confirm your identity.');
	print ' <a href="auth_profile.php?tab=2fa">' . __esc('Try Again') . '</a>';
}

function settings_2fa() : bool {
	global $tabs_graphs, $settings_user, $current_user, $graph_views, $current_user;

	// you cannot have per-user graph settings if cacti's user management is not turned on
	if (read_config_option('auth_method') == AUTH_METHOD_NONE) {
		raise_message(6);

		return false;
	}

	if (isset($_SERVER['HTTP_REFERER'])) {
		$referer = $_SERVER['HTTP_REFERER'];

		if (!str_contains($referer, 'auth_profile.php')) {
			$timespan_sel_pos = strpos($referer, '&predefined_timespan');

			if ($timespan_sel_pos !== false) {
				$referer = substr($referer, 0, $timespan_sel_pos);
			}

			$_SESSION['profile_referer'] = validate_redirect_url($referer, 'graph_view.php');
		} elseif (!isset($_SESSION['profile_referer'])) {
			$_SESSION['profile_referer'] = 'graph_view.php';
		}
	} elseif (!isset($_SESSION['profile_referer'])) {
		$_SESSION['profile_referer'] = 'graph_view.php';
	}

	if (!FreshAuthentication::isFresh((int) $_SESSION[SESS_USER_ID])) {
		$realm    = (int) db_fetch_cell_prepared('SELECT realm FROM user_auth WHERE id = ?', [$_SESSION[SESS_USER_ID]]);
		$provider = auth_profile_login_provider($realm);

		if (!$provider instanceof CredentialLoginProviderInterface && !$provider instanceof OpenIdLoginProvider
			&& !$provider instanceof SamlLoginProvider && !($provider instanceof BasicAuthLoginProvider && $provider->isEnabled())) {
			print '<p>' . __esc('Your sign-in provider cannot confirm a recent authentication for changes to 2FA settings.') . '</p>';

			return false;
		}

		form_start('auth_profile.php', 'mfa_identity');
		form_hidden_box('action', 'confirm_mfa_identity', '');
		print '<p>' . __esc('Confirm your identity to change your 2FA settings.') . '</p>';

		if ($provider instanceof CredentialLoginProviderInterface) {
			print '<label>' . __esc('Password') . ' <input type="password" name="confirmation_password" autocomplete="current-password" required></label> ';
		} elseif ($provider instanceof BasicAuthLoginProvider && db_fetch_cell_prepared('SELECT tfa_enabled FROM user_auth WHERE id = ?', [$_SESSION[SESS_USER_ID]]) === 'on') {
			print '<label>' . __esc('Authenticator Code') . ' <input type="text" name="confirmation_code" inputmode="numeric" autocomplete="one-time-code" required></label> ';
		}
		print '<button type="submit">' . __esc('Confirm') . '</button> ';
		print '<button type="submit" name="cancel_confirmation" value="1" formnovalidate>' . __esc('Cancel') . '</button>';
		form_end(false);

		return true;
	}

	form_start('auth_profile.php', 'chk');

	html_start_box(__('2FA Settings'), '100%', true, 3, 'center', '');

	$current_user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE id = ?',
		[$_SESSION[SESS_USER_ID]]
	);

	if (!is_array($current_user) || !cacti_sizeof($current_user)) {
		return false;
	}

	$fields_user = [
		'username' => [
			'method'        => 'value',
			'friendly_name' => __('User Name'),
			'description'   => __('The login name for this user.'),
			'value'         => '|arg1:username|',
			'max_length'    => '40',
			'size'          => '40',
		],
		'tfa_enabled' => [
			'method'        => 'checkbox',
			'friendly_name' => __('2FA Enabled'),
			'description'   => __('Whether 2FA is enabled for this user.'),
			'value'         => '|arg1:tfa_enabled|',
			'on_click'      => 'toggle2FA()',
			'max_length'    => '40',
			'size'          => '40',
		],
		'tfa_qr_code' => [
			'method'        => 'value',
			'friendly_name' => __('2FA QA Code'),
			'description'   => __('The 2FA QA Code to be scanned with Google Authenticator, Authy or any compatible 2FA app'),
			'value'         => '	',
			'max_length'    => '40',
			'size'          => '40',
		],
		'tfa_token' => [
			'method'        => 'textbox',
			'friendly_name' => __('2FA App Token'),
			'description'   => __('The token generated by Google Authenticator, Auth or any compatible 2FA app'),
			'value'         => '',
			'max_length'    => '40',
			'size'          => '40',
		],
		'tfa_verify' => [
			'method'        => 'button',
			'friendly_name' => __('Verify App Token'),
			'description'   => __('Verify the 2FA App token entered above'),
			'value'         => __('Verify App Token'),
			'max_length'    => '40',
			'size'          => '40',
		],
	];

	draw_edit_form(
		[
			'config' => ['no_form_tag' => true],
			'fields' => inject_form_variables($fields_user, $current_user),
		]
	);

	html_end_box(true, true);

	$buttons = [
		[
			'id'     => 'return',
			'value'  => __('Return'),
			'method' => 'return'
		]
	];

	form_save_buttons($buttons, $_SESSION['profile_referer']);

	?>
	<script type='text/javascript'>
		var tfa_enabled = <?php print $current_user['tfa_enabled'] != '' ? 'true' : 'false'; ?>;
		var tfa_text = <?php print cacti_js_encode($current_user['tfa_enabled'] != '' ? __('Enabled') : __('Disabled')); ?>;
		var tfa_verified = false;
		var tfa_enabling = <?php print cacti_js_encode(__('Enabling...')); ?>;

		function set2FAText(text, id, cls) {
			if (id === undefined) {
				id = 'tfa_qr_code';
			}

			if (cls !== undefined) {
				cls = ' class=\'' + cls + '\'';
			}
			$('#' + id).html('<div id=\'' + id + '\'' + cls + '>' + text + '</div>');
		}

		function reloadMfaSettings(xhr) {
			if (xhr.status === 403) {
				window.location.assign('auth_profile.php?tab=2fa');
			}
		}

		$(function() {
			$('#row_tfa_token,#row_tfa_verify').hide();
			$('#tfa_qr_code').parent().parent().html('<div id=\'tfa_qr_code\'></div>');
			$('#tfa_verify').parent().append('<div id="tfa_error" class="textError"></div>');

			set2FAText(tfa_text);
			$('#tfa_enabled').change(function(e) {
				$('#tfa_enabled').prop('disabled', true);

				if ($('#tfa_enabled').is(':checked')) {
					if (!tfa_verified) {
						set2FAText(tfa_enabling);
						$.post('auth_profile.php?action=enable_2fa', {__csrf_magic: csrfMagicToken}, function(data) {
							$('#tfa_enabled').prop('disabled', false);

							if (data.status == 200) {
								var link = '<a target="_new" href="' + data.link + '"><img src="' + data.link + '"/></a>';

								set2FAText(link);
								$('#row_tfa_token,#row_tfa_verify').show();
							} else {
								set2FAText(data.status + ' - ' + data.text);
							}
						}, 'json').fail(reloadMfaSettings);
					} else {
						$('#tfa_enabled').prop('disabled', false);
					}
				} else {
					$.post('auth_profile.php?action=disable_2fa', {__csrf_magic: csrfMagicToken}, function(data) {
						$('#tfa_enabled').prop('disabled', false);
						set2FAText(<?php print cacti_js_encode(__('Disabled')); ?>);
						$('#row_tfa_token,#row_tfa_verify').hide();
					}, 'json').fail(reloadMfaSettings);
				}
			});
			$('#tfa_verify').click(function(e) {
				var code = $('#tfa_token').val();
				$.post('auth_profile.php?action=verify_2fa', {code: code, __csrf_magic: csrfMagicToken}, function(data) {
					var tfa_error = $('#tfa_error');
					if (!(tfa_error.length > 0)) {}
					$('#tfa_token').val('');
					if (data.status == 200) {
						set2FAText(data.text);
						$('#row_tfa_token,#row_tfa_verify').hide();
						data.text = '';
					}
					set2FAText(data.text, 'tfa_error', 'textError');
				}, 'json').fail(reloadMfaSettings);
			});
		});
	</script>
	<?php

	form_end();

	return true;
}

function settings_javascript() : void {
	?>
	<script type='text/javascript'>
		var themeFonts = <?php print (int) read_config_option('font_method'); ?>;
		var currentTab = <?php print json_encode((string) grv('tab')); ?>;
		var currentTheme = <?php print cacti_js_encode((string) get_selected_theme()); ?>;
		var currentLang = <?php print cacti_js_encode((string) read_config_option('user_language')); ?>;
		var authMethod = <?php print cacti_js_encode((string) read_config_option('auth_method')); ?>;

		function clearUserSettings() {
			$('#clear_settings').blur();

			loadUrl({
				url: 'auth_profile.php?action=clear_user_settings',
				redirect: 'auth_profile.php?newtheme=1',
			});
		}

		function clearPrivateData() {
			Storages.localStorage.removeAll();
			Storages.sessionStorage.removeAll();

			$('body').append('<div style="display:none;" id="cleared" title="<?php print __esc('Private Data Cleared'); ?>"><p><?php print __('Your Private Data has been cleared.'); ?></p></div>');

			$('#private_data').blur();
			$('#cleared').dialog({
				modal: true,
				resizable: false,
				draggable: false,
				height: 140,
				buttons: {
					Ok: function() {
						$(this).dialog('close');
						$('#cleared').remove();
					}
				}
			});

			$('#cleared').dialog('open');
		}

		function logoutEverywhere(fields = {}) {
			$('#logout_everywhere').blur();
			var request = cactiPreparePostRequest('auth_profile.php', Object.assign({action: 'logout_everywhere'}, fields));

			$.post(request.url, request.data, function(data) {
				$('body').append('<div style="display:none;" id="cleared" title="<?php print __esc('User Sessions Cleared'); ?>"><p><?php print __('All your login sessions have been cleared.'); ?></p></div>');

				$('#cleared').dialog({
					modal: true,
					resizable: false,
					draggable: false,
					height: 140,
					buttons: {
						Ok: function() {
							$(this).dialog('close');
							$('#cleared').remove();
						}
					}
				});

				$('#cleared').dialog('open');
			});
		}

		function graphSettings() {
			var showField = themeFonts == 1 && $('#custom_fonts').is(':checked');

			toggleFields({
				fonts: themeFonts == 1,
				title_size: showField,
				title_font: showField,
				legend_size: showField,
				legend_font: showField,
				axis_size: showField,
				axis_font: showField,
				unit_size: showField,
				unit_font: showField,
			});
		}

		function resetUserSettingsFinalise(options, data) {
			var item = $('#' + data.id);

			if (item.is(':checkbox')) {
				if (data.value == 'on') {
					item.prop('checked', true);
				} else {
					item.prop('checked', false);
				}
			} else {
				item.val(data.value);
				if (item.selectmenu('instance')) {
					item.selectmenu('refresh');
				}
			}
		}


		$(function() {
			graphSettings();

			$('#navigation, #navigation_right').show();
			$('#tabs').find('li a.selected').removeClass('selected');

			if (authMethod == <?= AUTH_METHOD_BASIC ?>) {
				$('#row_logout_everywhere').hide();
			}

			$('#auth_profile_general2 .formData, #auth_profile_edit2 .formData, #auth_profile_noreturn2 .formData').each(function() {
				if ($(this).find('select, input[type!="button"]').length) {
					$(this).parent().hover(
						function() {
							var id = $(this).find('select, input[type!="button"]').attr('id');

							$('<a class="resetHover" style="padding-left:10px" href="#"></a>').attr('data-id', id).text(<?php print cacti_js_encode(__('Reset')); ?>).appendTo($(this));
							$('.resetHover').on('click', function(event) {
								event.preventDefault();

								var id = $(this).attr('data-id');

								if (id != undefined) {
									var resetOptions = {
										url: 'auth_profile.php?tab=' + currentTab + '&action=reset_default&name=' + id,
										noState: true,
									};

									if (id != 'selected_theme' && id != 'user_language' && id != 'enable_hscroll') {
										resetOptions.funcEnd = 'resetUserSettingsFinalise';
									} else {
										resetOptions.redirect = 'auth_profile.php?action=edit';
									}

									loadUrl(resetOptions);
								}
							});
						},
						function() {
							$('.resetHover').remove();
						}
					);
				}
			});

			$('select, input:not([data-scope="theme"], [type="button"])').unbind().delayKeyup(function() {
				var name = $(this).attr('id');

				if ($(this).attr('type') == 'checkbox') {
					if ($(this).is(':checked')) {
						value = 'on';
					} else {
						value = '';
					}
				} else {
					value = $(this).val();
				}

				var options = {
					url: 'auth_profile.php?tab=' + currentTab + '&action=update_data',
					handle: false
				}

				var data = {
					__csrf_magic: csrfMagicToken,
					name: name,
					value: value
				}

				postUrl(options, data);
			}).change(function() {
				var name = $(this).attr('id');

				if ($(this).attr('type') == 'checkbox') {
					if ($(this).is(':checked')) {
						value = 'on';
					} else {
						value = '';
					}
				} else {
					value = $(this).val();
				}

				var options = {
					url: 'auth_profile.php?tab=' + currentTab + '&action=update_data',
					handle: false
				}

				if (name == 'selected_theme' || name == 'user_language') {
					options.redirect = 'auth_profile.php?action=edit';
				}

				var data = {
					__csrf_magic: csrfMagicToken,
					name: name,
					value: value
				}

				postUrl(options, data);
			});

			// set the buttons active
			$('#clear_settings, #private_data, #logout_everywhere').addClass('ui-state-active');
		});
	</script>
<?php
}
