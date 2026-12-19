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

/**
 * Encode an XOAUTH2 SASL initial client response for Microsoft 365 or Gmail SMTP.
 */
function mail_oauth2_xoauth2_string(string $userEmail, string $accessToken) : string {
	$email = trim($userEmail);
	$token = trim($accessToken);

	if ($email === '' || str_contains($email, "\001") || str_contains($email, "\r") || str_contains($email, "\n")) {
		throw new InvalidArgumentException('Invalid user email for XOAUTH2.');
	}

	if ($token === '' || str_contains($token, "\001") || str_contains($token, "\r") || str_contains($token, "\n")) {
		throw new InvalidArgumentException('Invalid access token for XOAUTH2.');
	}

	return base64_encode("user={$email}\001auth=Bearer {$token}\001\001");
}

/**
 * Build an OAuth2 token-endpoint request descriptor for Microsoft 365 or Google Workspace.
 *
 * @return array{url: string, params: array<string, string>}
 */
function mail_oauth2_token_request(string $provider, string $clientId, string $clientSecret,
	string $refreshToken = '', string $tenantId = '') : array {
	$prov = strtolower(trim($provider));

	if (trim($clientId) === '' || trim($clientSecret) === '') {
		throw new InvalidArgumentException('OAuth2 client_id and client_secret are required.');
	}

	if ($prov === 'microsoft365' || $prov === 'office365' || $prov === 'entra') {
		$tenant = trim($tenantId);

		if ($tenant === '' || preg_match('/^[A-Za-z0-9.-]+$/', $tenant) !== 1) {
			throw new InvalidArgumentException('A valid Microsoft 365 tenant ID is required.');
		}

		$params = [
			'client_id'     => $clientId,
			'client_secret' => $clientSecret,
			'scope'         => 'https://outlook.office365.com/.default',
			'grant_type'    => $refreshToken !== '' ? 'refresh_token' : 'client_credentials',
		];

		if ($refreshToken !== '') {
			$params['refresh_token'] = $refreshToken;
		}

		return [
			'url'    => sprintf('https://login.microsoftonline.com/%s/oauth2/v2.0/token', $tenant),
			'params' => $params,
		];
	}

	if ($prov === 'google' || $prov === 'google_workspace') {
		if (trim($refreshToken) === '') {
			throw new InvalidArgumentException('Google Workspace OAuth2 mail requires a refresh_token.');
		}

		return [
			'url'    => 'https://oauth2.googleapis.com/token',
			'params' => [
				'client_id'     => $clientId,
				'client_secret' => $clientSecret,
				'refresh_token' => $refreshToken,
				'grant_type'    => 'refresh_token',
			],
		];
	}

	throw new InvalidArgumentException(sprintf("Unsupported OAuth2 mail provider '%s'.", $provider));
}

/**
 * Build a Symfony Mailer SMTP DSN authenticated with an OAuth2 access token.
 */
function mail_oauth2_smtp_dsn(string $provider, string $userEmail, string $accessToken) : string {
	$prov = strtolower(trim($provider));
	$host = match ($prov) {
		'microsoft365', 'office365', 'entra' => 'smtp.office365.com',
		'google', 'google_workspace'         => 'smtp.gmail.com',
		default                              => throw new InvalidArgumentException(sprintf("Unsupported OAuth2 mail provider '%s'.", $provider)),
	};

	if (trim($userEmail) === '' || trim($accessToken) === '') {
		throw new InvalidArgumentException('User email and access token are required.');
	}

	return sprintf(
		'smtp://%s:%s@%s:587?encryption=tls',
		rawurlencode(trim($userEmail)),
		rawurlencode(trim($accessToken)),
		$host
	);
}
