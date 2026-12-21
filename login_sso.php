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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Public entry point for redirect-based Login Providers (SAML2/OpenID).
 *
 * Unlike LDAP/AD, these providers cannot authenticate from Cacti's own
 * username+password form; the browser is sent to the external Identity
 * Provider and comes back here. Three actions are handled:
 *   - login:    send the browser to the IdP (SamlLoginProvider::initiate() /
 *               OpenIdLoginProvider::initiate())
 *   - acs/callback: validate the IdP's response and complete the login
 *   - metadata: publish this Cacti instance's SAML2 SP metadata (SAML2 only)
 */

// Run before session_start(): a cross-site IdP POST does not carry Cacti's
// Strict cookie. Opening a new session here would replace the original cookie
// and lose the request ID saved before the IdP redirect. These protocol fields
// cannot use the ordinary request wrappers until the bootstrap has loaded.
require_once(__DIR__ . '/lib/Auth/SamlPostRelay.php');
$samlQuery = [
	'action' => filter_input(INPUT_GET, 'action', FILTER_UNSAFE_RAW),
	'realm'  => filter_input(INPUT_GET, 'realm', FILTER_VALIDATE_INT)
];
$samlFields = [
	'SAMLResponse'     => filter_input(INPUT_POST, 'SAMLResponse', FILTER_UNSAFE_RAW),
	'RelayState'       => filter_input(INPUT_POST, 'RelayState', FILTER_UNSAFE_RAW),
	'cacti_saml_relay' => filter_input(INPUT_POST, 'cacti_saml_relay', FILTER_UNSAFE_RAW)
];
$samlPost = \Cacti\Auth\SamlPostRelay::isCallbackPost($_SERVER['REQUEST_METHOD'] ?? 'GET', $samlQuery, $samlFields);

if ($samlPost && $samlFields['cacti_saml_relay'] !== '1') {
	\Cacti\Auth\SamlPostRelay::relay($samlQuery, $samlFields);
}

if ($samlPost) {
	define('CACTI_SAML_POST_CALLBACK', true);
}

require_once('./include/auth.php');

use Cacti\Auth\FreshAuthentication;
use Cacti\Auth\LoginProviderFactory;
use Cacti\Auth\OpenIdLoginProvider;
use Cacti\Auth\RedirectLoginProviderInterface;
use Cacti\Auth\SamlLoginProvider;

// Login Providers must be the active global authentication method; leaving
// an SSO row enabled after switching back to local/basic auth must not
// leave a bookmarked/guessed login_sso.php URL still able to authenticate.
if ((int) read_config_option('auth_method') !== AUTH_METHOD_PROVIDERS) {
	auth_display_custom_error_message(__('Access Denied!  Login Failed.'));

	exit;
}

$realm = gfrv('realm');

if ($realm < 1000) {
	auth_display_custom_error_message(__('Access Denied!  Login Failed.'));

	exit;
}

try {
	$provider = LoginProviderFactory::fromRealm((int) $realm);

	if (!$provider instanceof RedirectLoginProviderInterface) {
		auth_display_custom_error_message(__('Access Denied!  Login Failed.'));

		exit;
	}

	switch (grv('action')) {
		case 'metadata':
			if (!$provider instanceof SamlLoginProvider) {
				header('HTTP/1.1 404 Not Found');

				exit;
			}

			header('Content-Type: text/xml');
			print $provider->getMetadata();

			break;
		case 'login':
			// initiate() never returns; break satisfies static analysis.
			$provider->initiate();

			break;

		case 'sls':
			if (!$provider instanceof SamlLoginProvider) {
				header('HTTP/1.1 404 Not Found');

				exit;
			}

			// SLS carries LogoutRequest/LogoutResponse messages, not the
			// AuthnResponse login_sso_complete()/complete() understand.
			// processLogout() never returns; no break needed (or reachable) after it.
			$provider->processLogout();
		case 'acs':
		case 'callback':
			login_sso_complete($provider, (int) $realm);

			break;
		default:
			header('HTTP/1.1 404 Not Found');

			break;
	}
} catch (\Throwable $e) {
	// A temporary IdP outage or bad configuration (e.g. discovery/JSON/XML
	// failures inside the provider classes) must not surface a raw
	// exception/HTTP 500 at this unauthenticated public boundary.
	$providerName = isset($provider) ? $provider->getName() : 'realm ' . $realm;

	cacti_log('LOGIN FAILED: SSO Provider \'' . $providerName . '\' threw ' . get_class($e) . ': ' . $e->getMessage(), false, 'AUTH');

	if (($_SESSION['sess_mfa_challenge']['realm'] ?? null) === (int) $realm) {
		unset($_SESSION['sess_mfa_challenge']);
		http_response_code(403);
		print __esc('Unable to confirm your identity.');
	} else {
		auth_display_custom_error_message(__('Access Denied!  Login Failed.'));
	}

	exit;
}

/**
 * Validates the IdP's callback, and on success completes the same
 * session/cookie transition auth_login.php performs for a password login.
 *
 * @param RedirectLoginProviderInterface $provider The provider handling this callback.
 * @param int                            $realm    The login realm (1000 + provider id).
 */
function login_sso_complete(RedirectLoginProviderInterface $provider, int $realm) : void {
	$result = $provider->complete();

	if (!$result->success) {
		if (($_SESSION['sess_mfa_challenge']['realm'] ?? null) === $realm) {
			unset($_SESSION['sess_mfa_challenge']);
			http_response_code(403);
			print __esc('Unable to confirm your identity.');

			return;
		}
		cacti_log(sprintf("LOGIN FAILED: SSO Provider '%s' Error from IP address %s: %s", $provider->getName(), get_client_addr(), $result->error), false, 'AUTH');

		auth_display_custom_error_message($result->error !== '' ? $result->error : __('Access Denied!  Login Failed.'));

		exit;
	}

	$user = db_fetch_row_prepared('SELECT *
		FROM user_auth
		WHERE username = ?
		AND realm = ?',
		[$result->username, $realm]);

	$user = is_array($user) ? $user : [];

	if ($result->mfaChallenge !== '') {
		// A step-up proves the person who signed in; an OpenID Connect identity
		// that is not already linked to the account proves nothing about it.
		$unlinked = $provider instanceof OpenIdLoginProvider && ($result->claims['link'] ?? '') !== OpenIdLoginProvider::LINK_KEPT;

		if ($unlinked || !$user || $user['enabled'] !== 'on' || $user['locked'] === 'on' || !auth_user_has_access($user)
			|| !FreshAuthentication::complete($result->mfaChallenge, (int) $user['id'], $realm, $result->authenticatedAt)) {
			http_response_code(403);
			print __esc('Unable to confirm your identity.');

			return;
		}

		cacti_redirect(CACTI_PATH_URL . 'auth_profile.php', ['tab' => '2fa']);
	}

	$templateUserId = method_exists($provider, 'getTemplateUserId') ? $provider->getTemplateUserId() : 0;

	if (!cacti_sizeof($user) && $templateUserId > 0 && $result->username != '') {
		$template = db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE id = ?',
			[$templateUserId]);

		$template = is_array($template) ? $template : [];

		if (!cacti_sizeof($template)) {
			cacti_log("LOGIN FAILED: Template user id '" . $templateUserId . "' does not exist.", false, 'AUTH');

			auth_display_custom_error_message(__('Access Denied!  Template user id %s does not exist.  Please contact your Administrator.', $templateUserId));

			exit;
		}

		$createdId = user_copy($template['username'], $result->username, 0, $realm, false, [
			'full_name'     => $result->claims['full_name'] ?? '',
			'email_address' => $result->claims['email'] ?? '',
		]);

		$user = $createdId === false ? [] : db_fetch_row_prepared('SELECT *
			FROM user_auth
			WHERE username = ?
			AND realm = ?',
			[$result->username, $realm]);

		$user = is_array($user) ? $user : [];

		// Only the account this request created may continue. A failed copy, or
		// a lookup that finds another account of that name, as a concurrent
		// first sign-in can create, is refused without changing any account.
		if (!cacti_sizeof($user) || (int) $user['id'] !== (int) $createdId) {
			cacti_log(sprintf("LOGIN FAILED: User '%s' could not be created from the template of SSO Provider '%s'.", $result->username, $provider->getName()), false, 'AUTH');

			auth_display_custom_error_message(__('Access Denied!  Login Failed.'));

			exit;
		}

		// The account was just made for this OpenID Connect identity, so it is
		// linked now: if a check below refuses the sign-in, the account must not
		// be left unlinked for another identity to claim later.
		if ($provider instanceof OpenIdLoginProvider && !$provider->linkIdentity((int) $user['id'], $result->claims)) {
			// Left in place, the unlinked account could be claimed by username
			// later. It is removed only while no identity is linked to it.
			$removed = OpenIdLoginProvider::removeUnlinkedAccount((int) $user['id']);

			cacti_log(sprintf("LOGIN FAILED: User '%s' could not be linked to the identity asserted by SSO Provider '%s'%s.", $user['username'], $provider->getName(), $removed ? ', so the new account is removed' : ''), false, 'AUTH');

			auth_display_custom_error_message(__('Access Denied!  Login Failed.'));

			exit;
		}
	}

	if (!cacti_sizeof($user)) {
		cacti_log("LOGIN FAILED: user '" . $result->username . "' authenticated but the provider has no template and no existing account.", false, 'AUTH');

		auth_display_custom_error_message(__('Access Denied!  Provider template is not configured.  Please contact your Administrator.'));

		exit;
	}

	// A subject linked to another account, or an account linked to another
	// subject, is refused before the account's groups are touched.
	if ($provider instanceof OpenIdLoginProvider && $provider->identityConflicts((int) $user['id'], $result->claims)) {
		cacti_log(sprintf("LOGIN FAILED: User '%s' is linked to a different identity than the one asserted by SSO Provider '%s'.", $user['username'], $provider->getName()), false, 'AUTH');

		auth_display_custom_error_message(__('Access Denied!  Login Failed.'));

		exit;
	}

	// Reconcile automatic User Group assignments from the IdP's group claim
	// before the access checks below, so a group that grants (or was meant to
	// grant) access is reflected on this very login.
	if (method_exists($provider, 'applyAutoAssignments')) {
		$provider->applyAutoAssignments((int) $user['id'], $result->username, $result->claims['groups'] ?? []);
	}

	if (($user['enabled'] ?? '') != 'on') {
		auth_display_custom_error_message(__('Access Denied!  User account disabled.'));

		exit;
	}

	if (!auth_user_has_access($user)) {
		auth_display_custom_error_message(__('You do not have access to any area of Cacti.  Contact your administrator.'));

		exit;
	}

	// A locked account is refused before an identity link is written for it.
	if (($user['locked'] ?? '') == 'on') {
		auth_display_custom_error_message(__('Access Denied! User account locked.'));

		exit;
	}

	// OpenID Connect accounts follow the ID token's issuer and subject from
	// here on. The link is only written for an account allowed to sign in.
	if ($provider instanceof OpenIdLoginProvider && !$provider->linkIdentity((int) $user['id'], $result->claims)) {
		cacti_log(sprintf("LOGIN FAILED: User '%s' could not be linked to the identity asserted by SSO Provider '%s'.", $user['username'], $provider->getName()), false, 'AUTH');

		auth_display_custom_error_message(__('Access Denied!  Login Failed.'));

		exit;
	}

	if (!cacti_auth_transition((int) $user['id'], 'sso_login')) {
		auth_display_custom_error_message(__('Access Denied! User account locked.'));

		exit;
	}

	$client_addr = get_client_addr();

	cacti_log(sprintf("LOGIN: User '%s' authenticated via SSO Provider '%s' from IP Address '%s'", $user['username'], $provider->getName(), $client_addr), false, 'AUTH');

	db_execute_prepared('INSERT IGNORE INTO user_log
		(username, user_id, result, ip, time)
		VALUES (?, ?, 1, ?, NOW())',
		[$user['username'], $user['id'], $client_addr]);

	FreshAuthentication::record((int) $user['id'], $result->authenticatedAt);

	$_SESSION[SESS_USER_ID]     = $user['id'];
	$_SESSION[SESS_USER_AGENT]  = $_SERVER['HTTP_USER_AGENT'] ?? '';
	$_SESSION[SESS_CLIENT_ADDR] = $client_addr;

	if ($result->rememberMe && $provider->allowsAuthCookies() && read_config_option('auth_cache_enabled') == 'on') {
		set_auth_cookie($user);
	}

	if (user_setting_exists('user_language', $_SESSION[SESS_USER_ID])) {
		$_SESSION[SESS_USER_LANGUAGE] = read_user_setting('user_language');
	}

	$user = auth_apply_group_login_opts($user);

	auth_login_redirect($user['login_opts']);
}
