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
*/

declare(strict_types = 1);

namespace Cacti\Http;

/**
 * The proxy an administrator set under Internet Proxy Settings.
 */
final class ProxySetting {
	/**
	 * Read the proxy from the Cacti settings.
	 *
	 * @param (callable(string): mixed)|null $read Returns a setting by name. Defaults to read_config_option().
	 *
	 * @return string The proxy URL, or '' when no proxy is set.
	 *
	 * @throws UnsafeTargetException When the address is not valid.
	 */
	public static function fromSettings(?callable $read = null) : string {
		$read ??= \read_config_option(...);

		return self::url(
			(string) $read('settings_proxy_server'),
			(string) $read('settings_proxy_user'),
			(string) $read('settings_proxy_password')
		);
	}

	/**
	 * Build the proxy URL. An address that is not valid is an error rather than
	 * no proxy, so a typing mistake cannot send requests out directly.
	 *
	 * @param string $server   The proxy as host:port, with an IPv6 address in brackets.
	 * @param string $user     The user name, or '' for none.
	 * @param string $password The password.
	 *
	 * @return string The proxy URL, or '' when no proxy is set.
	 *
	 * @throws UnsafeTargetException When the address is not valid.
	 */
	public static function url(string $server, string $user, string $password) : string {
		$server = trim($server);

		if ($server === '') {
			return '';
		}

		if (preg_match('~^(?:http://)?((?:[a-z0-9._-]+|\[[0-9a-f:.]+\]):([0-9]{1,5}))/?\z~i', $server, $matches) !== 1 || (int) $matches[2] < 1 || (int) $matches[2] > 65535) {
			throw new UnsafeTargetException('The Internet Proxy Address is not valid');
		}

		$credentials = $user !== '' ? rawurlencode($user) . ':' . rawurlencode($password) . '@' : '';

		return 'http://' . $credentials . $matches[1]; // NOSONAR the scheme of the proxy itself; HTTPS requests stay encrypted through its tunnel
	}
}
