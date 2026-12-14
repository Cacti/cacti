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

namespace Cacti\Csrf;

/**
 * Keeps the per-session CSRF secret in $_SESSION.
 *
 * The superglobal is read on every call instead of being captured once,
 * because cacti_session_destroy() followed by session_start() replaces the
 * array a captured reference would still point at.
 */
final readonly class SessionSecretStore {
	/** Holds the base64url form of the 32 byte secret. */
	public const string SECRET_KEY = 'sess_csrf_secret';

	/**
	 * The entry the replaced implementation kept its per-intent values under.
	 * Read only to honour tokens rendered before the upgrade.
	 */
	public const string PRE_UPGRADE_KEY = '_csrf';

	/** Unix time after which pre-upgrade tokens stop being accepted. */
	public const string UPGRADE_UNTIL_KEY = 'sess_csrf_upgrade_until';

	/**
	 * The replaced implementation filed a value under the intent with this
	 * prefix when the request arrived over HTTPS, and under the bare intent
	 * otherwise.
	 */
	private const string PRE_UPGRADE_HTTPS_PREFIX = 'https-';

	private const int SECRET_BYTES = 32;

	/**
	 * Return the session secret, creating it on first use.
	 *
	 * Called while the session is still writable: include/session.php closes
	 * the session from a shutdown function before output buffers flush.
	 *
	 * @return string The 32 raw secret bytes.
	 */
	public function secret(): string {
		return $this->existingSecret() ?? $this->mint();
	}

	/**
	 * @return string|null The session secret, or null when there is none yet.
	 */
	public function existingSecret(): ?string {
		$stored = $_SESSION[self::SECRET_KEY] ?? null;
		$secret = is_string($stored) ? Base64Url::decode($stored) : null;

		return $secret !== null && strlen($secret) === self::SECRET_BYTES ? $secret : null;
	}

	/**
	 * Replace the secret, invalidating every token issued under the old one,
	 * and stop accepting pre-upgrade tokens.
	 */
	public function rotate(): void {
		unset($_SESSION[self::PRE_UPGRADE_KEY], $_SESSION[self::UPGRADE_UNTIL_KEY]);

		$this->mint();
	}

	/**
	 * The value a pre-upgrade token for $intent must unmask to.
	 *
	 * The window opens the first time a session is seen after the upgrade and
	 * lasts $lifetime seconds.  A deadline that is present but not an integer
	 * closes it.  Sessions started after the upgrade never hold
	 * a pre-upgrade value, so once every older session has either expired or
	 * outlived its window this path is dead.
	 *
	 * @param string $intent   The token intent.
	 * @param int    $now      The current Unix time.
	 * @param int    $lifetime Seconds the window stays open.
	 *
	 * @return string|null The value, or null when none may be accepted.
	 */
	public function preUpgradeValue(string $intent, int $now, int $lifetime): ?string {
		$values = $_SESSION[self::PRE_UPGRADE_KEY] ?? null;

		if (!is_array($values)) {
			return null;
		}

		if (!array_key_exists(self::UPGRADE_UNTIL_KEY, $_SESSION)) {
			$_SESSION[self::UPGRADE_UNTIL_KEY] = $now + $lifetime;
		}

		$until = $_SESSION[self::UPGRADE_UNTIL_KEY];

		if (!is_int($until) || $now >= $until) {
			unset($_SESSION[self::PRE_UPGRADE_KEY], $_SESSION[self::UPGRADE_UNTIL_KEY]);

			return null;
		}

		// Read the entry the same way it was written, or a site served over
		// HTTPS would never find the value its open pages were rendered with.
		$https  = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
		$prefix = in_array($https, ['', '0', 'off'], true) ? '' : self::PRE_UPGRADE_HTTPS_PREFIX;
		$value  = $values[$prefix . $intent] ?? null;

		return is_string($value) && $value !== '' ? $value : null;
	}

	private function mint(): string {
		$secret = random_bytes(self::SECRET_BYTES);

		$_SESSION[self::SECRET_KEY] = Base64Url::encode($secret);

		return $secret;
	}
}
