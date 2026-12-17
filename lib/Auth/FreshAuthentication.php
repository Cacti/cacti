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

namespace Cacti\Auth;

/** Server-side evidence for the MFA settings challenge. */
final class FreshAuthentication {
	public const WINDOW = 300;

	/** Seconds an identity provider's clock may differ from this server's. */
	public const CLOCK_SKEW = 60;

	public static function isFresh(int $userId) : bool {
		$proof = $_SESSION['sess_fresh_auth'] ?? [];

		// Session data of another shape is no proof.
		return $userId > 0 && is_array($proof) && is_int($proof['user'] ?? null) && is_int($proof['time'] ?? null)
			&& $proof['user'] === $userId && self::recent($proof['time']);
	}

	private static function recent(int $timestamp) : bool {
		$now = time();

		return $timestamp > 0 && $timestamp <= $now && $now - $timestamp < self::WINDOW;
	}

	public static function record(int $userId, int $timestamp) : void {
		$now = time();

		// A provider stamps the sign-in with its own clock, which can be ahead.
		if ($timestamp > $now && $timestamp <= $now + self::CLOCK_SKEW) {
			$timestamp = $now;
		}

		if ($userId > 0 && self::recent($timestamp)) {
			$_SESSION['sess_fresh_auth'] = ['user' => $userId, 'time' => $timestamp];
		}
	}

	/**
	 * Record freshness for a Web Basic Authentication account from the current request.
	 *
	 * Cacti has no password to check for this realm, and the browser re-sends the
	 * cached web server credential on its own, so the verified server identity only
	 * shows that the request comes from the signed-in account's browser. That is
	 * enough to enroll a first authenticator, which only adds a factor. Once an
	 * authenticator is enrolled, a current code from it is also required, so an
	 * unattended browser cannot remove or replace it.
	 *
	 * @param int          $userId     The signed-in user id.
	 * @param string       $username   The signed-in account's stored username.
	 * @param string|false $serverUser The sanitized username the web server verified, or false.
	 * @param string       $tfaSecret  The account's enrolled authenticator secret, or '' when none.
	 * @param string       $code       The authenticator code submitted with the confirmation.
	 *
	 * @return bool True when the request confirms the signed-in account.
	 */
	public static function confirmServerAuthenticated(int $userId, string $username, string|false $serverUser,
		string $tfaSecret = '', string $code = '') : bool {
		if ($userId <= 0 || !isset($_SESSION[SESS_USER_ID]) || $userId !== (int) $_SESSION[SESS_USER_ID]
			|| !is_string($serverUser) || $serverUser === '' || !hash_equals($username, $serverUser)) {
			return false;
		}

		if ($tfaSecret !== '' && ($code === '' || !(new \Sonata\GoogleAuthenticator\GoogleAuthenticator())->checkCode($tfaSecret, $code))) {
			return false;
		}

		self::record($userId, time());

		return true;
	}

	public static function begin(int $userId, int $realm) : string {
		unset($_SESSION['sess_fresh_auth']);
		$id                             = bin2hex(random_bytes(16));
		$_SESSION['sess_mfa_challenge'] = ['id' => $id, 'user' => $userId, 'realm' => $realm, 'start' => time()];

		return $id;
	}

	public static function complete(string $challengeId, int $userId, int $realm, int $authenticatedAt) : bool {
		$challenge = $_SESSION['sess_mfa_challenge'] ?? [];

		if (!is_array($challenge) || !is_string($challenge['id'] ?? null) || !hash_equals($challenge['id'], $challengeId)) {
			return false;
		}
		unset($_SESSION['sess_mfa_challenge']);

		// A challenge of another shape was not stored by begin() and proves nothing.
		if (!is_int($challenge['user'] ?? null) || !is_int($challenge['realm'] ?? null) || !is_int($challenge['start'] ?? null)) {
			return false;
		}

		$now = time();

		// The provider stamps the sign-in with its own clock, so a time up to
		// CLOCK_SKEW seconds outside the challenge is accepted and recorded inside it.
		if ($userId !== $challenge['user']
			|| $userId !== (int) ($_SESSION[SESS_USER_ID] ?? 0) || $realm !== $challenge['realm']
			|| !self::recent($challenge['start'])
			|| $authenticatedAt < $challenge['start'] - self::CLOCK_SKEW || $authenticatedAt > $now + self::CLOCK_SKEW) {
			return false;
		}

		self::record($userId, min(max($authenticatedAt, $challenge['start']), $now));

		return true;
	}
}
