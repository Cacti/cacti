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

use Greew\OAuth2\Client\Provider\Azure;
use Hayageek\OAuth2\Client\Provider\Yahoo;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Google;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak;
use Stevenmaguire\OAuth2\Client\Provider\Microsoft;

class CactiOAuth {
	/**
	 * Get an OAuth2 provider based on configuration.
	 *
	 * @param string $providerName The provider name (google, microsoft, azure, yahoo, keycloak).
	 * @param array  $params       The configuration parameters (clientId, clientSecret, etc).
	 *
	 * @return AbstractProvider|null
	 */
	public static function getProvider(string $providerName, array $params): ?AbstractProvider {
		return match ($providerName) {
			'google'    => new Google($params),
			'microsoft' => new Microsoft($params),
			'azure'     => new Azure($params),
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
	 *
	 * @return array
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
}
