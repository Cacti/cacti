<?php
declare(strict_types = 1);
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

use Hayageek\OAuth2\Client\Provider\Yahoo;
use IpwSystems\OAuth2\Client\Provider\EntraID;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Google;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak;
use Stevenmaguire\OAuth2\Client\Provider\Microsoft;

class CactiOAuth {
	/**
	 * Get an OAuth2 provider based on configuration.
	 *
	 * The stored provider name 'azure' maps to the Microsoft Entra ID provider,
	 * which takes the same clientId, clientSecret, redirectUri and tenantId options.
	 *
	 * @param string $providerName The provider name (google, microsoft, azure, yahoo, keycloak).
	 * @param array  $params       The configuration parameters (clientId, clientSecret, etc).
	 */
	public static function getProvider(string $providerName, array $params): ?AbstractProvider {
		return match ($providerName) {
			'google'    => new Google($params),
			'microsoft' => new Microsoft($params),
			'azure'     => new EntraID($params),
			'yahoo'     => new Yahoo($params),
			'keycloak'  => new Keycloak($params),
			default     => null,
		};
	}

	/**
	 * Get the default options for a provider.
	 *
	 * keycloak: scopes are realm-specific; caller must supply via params, not defaults.
	 *
	 * @param string $providerName The provider name.
	 */
	public static function getDefaultOptions(string $providerName): array {
		return match ($providerName) {
			'google' => [
				'scope' => ['https://mail.google.com/']
			],
			'microsoft' => [
				'scope' => ['wl.imap', 'wl.offline_access']
			],
			'azure' => [
				'scope' => ['https://outlook.office.com/SMTP.Send', 'offline_access']
			],
			default => [],
		};
	}

	/**
	 * Keep the provider's PKCE code verifier for the authorization callback.
	 *
	 * Call this after getAuthorizationUrl(), which generates the verifier.
	 * Providers that do not use PKCE have no verifier, and nothing is stored.
	 *
	 * @param AbstractProvider $provider The provider that built the authorization URL.
	 */
	public static function rememberPkceCode(AbstractProvider $provider): void {
		$pkceCode = $provider->getPkceCode();

		if (is_string($pkceCode) && $pkceCode !== '') {
			$_SESSION['oauth2pkce'] = $pkceCode;
		} else {
			unset($_SESSION['oauth2pkce']);
		}
	}

	/**
	 * Give the provider the PKCE code verifier saved by rememberPkceCode().
	 *
	 * Call this in the callback before exchanging the authorization code. The
	 * saved verifier is removed from the session so that it is used only once.
	 *
	 * @param AbstractProvider $provider The provider that redeems the authorization code.
	 */
	public static function restorePkceCode(AbstractProvider $provider): void {
		$pkceCode = $_SESSION['oauth2pkce'] ?? null;

		unset($_SESSION['oauth2pkce']);

		if (is_string($pkceCode) && $pkceCode !== '') {
			$provider->setPkceCode($pkceCode);
		}
	}
}
