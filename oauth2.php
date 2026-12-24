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

// This is the administrator flow that exchanges an authorization code for the
// mail refresh token using the stored client secret, so it requires a login
// and the Settings/Utilities realm like the settings page that launches it.
require('./include/auth.php');
require_once(CACTI_PATH_LIBRARY . '/CactiOAuth.php');

if (read_config_option('settings_how') != 3) {
	cacti_log('WARNING: Trying get OAuth2 token but different mail method is configured');

	die('OAuth is not configured');
}

$clientId     = read_config_option('settings_oauth2_client_id');
$clientSecret = (string) read_config_option('settings_oauth2_client_secret');
$redirectUri  = read_config_option('settings_oauth2_redirect_uri');
// for azure only
$tenantId = read_config_option('settings_oauth2_tenant_id');

$params = [
	'clientId'     => $clientId,
	'clientSecret' => $clientSecret,
	'redirectUri'  => $redirectUri,
	'accessType'   => 'offline'
];

$options = [];

$providerName = read_config_option('settings_oauth2_provider');

if ($providerName == 'azure') {
	$params['tenantId'] = (string) $tenantId;
}

// a list sent in place of the text is read as empty
foreach (['code', 'state', 'error'] as $field) {
	if (isrv($field) && !is_string(gnrv($field))) {
		srv($field, '');
	}
}

// The administrator gets a fixed message; the reason may repeat the request.
$fail = static function (string $reason) : never {
	cacti_log('ERROR: OAuth2 authorization failed: ' . $reason);

	die(__('The OAuth2 provider did not authorize Cacti. The Cacti log has the reason.'));
};

try {
	$provider = CactiOAuth::getProvider($providerName, $params);
} catch (Throwable $e) {
	$fail(CactiOAuth::describeFailure($e, [$clientSecret]));
}

$options = CactiOAuth::getDefaultOptions($providerName);

if ($provider === null) {
	cacti_log('ERROR: Unknown OAuth2 provider');
	die('Provider missing');
}

// A provider that refuses returns an error and no code. Only a request with
// neither starts an authorization, or the two would redirect without end.
if (!isrv('code') && !isrv('error')) { // If we don't have an authorization code then get one
	try {
		$authUrl = $provider->getAuthorizationUrl($options);
	} catch (Throwable $e) {
		$fail(CactiOAuth::describeFailure($e, [$clientSecret]));
	}

	$_SESSION['oauth2state'] = $provider->getState();
	CactiOAuth::rememberPkceCode($provider);
	header('Location: ' . $authUrl);

	exit;

	// Check given state against previously stored one to mitigate CSRF attack
}

if (isempty_request_var('state') || empty($_SESSION['oauth2state']) ||
	!hash_equals((string) $_SESSION['oauth2state'], (string) grv('state'))) {
	unset($_SESSION['oauth2state'], $_SESSION['oauth2pkce']);

	exit('Invalid state');
} else { // Try to get an access token (using the authorization code grant)
	unset($_SESSION['oauth2state']);
	CactiOAuth::restorePkceCode($provider);

	if (isrv('error')) {
		$fail(auth_log_value(gnrv('error')));
	}

	try {
		$token = $provider->getAccessToken(
			'authorization_code',
			[
				'code' => grv('code')
			]
		);
	} catch (Throwable $e) {
		$fail(CactiOAuth::describeFailure($e, [$clientSecret, grv('code')]));
	}

	// Use this to interact with an API on the users behalf
	// Use this to get a new access token if the old one expires
	print __('Refresh Token: ') . htmle((string) $token->getRefreshToken());
	print '<br/>' . __('Store this token in Settings -> Mail/Reporting/DNS -> Oauth2 refresh token. ');
	print '<br/>' . __('If the token is empty, it means it stays the same. The Oatuh2 provider will not resend it in that case. ');
}
