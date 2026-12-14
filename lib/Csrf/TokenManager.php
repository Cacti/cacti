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
 * Issues and checks session-bound, time-limited CSRF tokens.
 *
 * A token is "ct1." followed by base64url(mask || (payload XOR mask)), where
 * payload is the 8 byte big-endian issue time followed by
 * HMAC-SHA256(session secret, intent NUL issue time).  The mask is fresh
 * random bytes on every call, so no two rendered tokens share bytes even
 * when they carry the same payload, which keeps a compressed response from
 * revealing the payload a byte at a time.
 */
final readonly class TokenManager {
	/** The version field every issued token starts with. */
	public const string VERSION = 'ct1';

	/**
	 * Seconds a session keeps accepting pre-upgrade tokens after its first
	 * request on this code; csrf-magic tokens expired after the same time.
	 */
	public const int UPGRADE_WINDOW = 7200;

	/**
	 * Seconds a token's issue time may lie ahead of this server's clock.  Web
	 * nodes sharing database sessions do not keep identical time.
	 */
	public const int CLOCK_SKEW = 60;

	/** The longest maximum age accepted: one week. */
	public const int MAX_AGE_LIMIT = 604800;

	private const int TIME_BYTES = 8;

	private const int MAC_BYTES = 32;

	private const string MAC_ALGORITHM = 'sha256';

	/**
	 * By default a token is valid for the life of its session: a tab that
	 * navigates only by AJAX keeps the token it loaded, so a time limit would
	 * break it.  Rotation and the end of the session retire tokens instead.
	 *
	 * @param SessionSecretStore $store  Where the session secret lives.
	 * @param int|null           $maxAge Seconds a token stays valid, or null for
	 *                                   no time limit.
	 * @param Clock              $clock  The time source.
	 *
	 * @throws InvalidTokenLifetime When $maxAge is outside 1..MAX_AGE_LIMIT.
	 */
	public function __construct(
		private SessionSecretStore $store,
		private ?int $maxAge = null,
		private Clock $clock = new SystemClock(),
	) {
		if ($maxAge !== null && ($maxAge < 1 || $maxAge > self::MAX_AGE_LIMIT)) {
			throw InvalidTokenLifetime::fromSeconds($maxAge);
		}
	}

	/**
	 * @return int|null Seconds a token stays valid, or null for no time limit.
	 */
	public function maxAge(): ?int {
		return $this->maxAge;
	}

	/**
	 * Issue a freshly masked token for $intent in this session.
	 *
	 * @param string $intent What the token may be used for.
	 *
	 * @return string The token.
	 */
	public function issue(string $intent): string {
		$now = $this->clock->now();

		// The first token a pre-upgrade session sees starts its window.
		$this->store->preUpgradeValue($intent, $now, self::UPGRADE_WINDOW);

		$payload = pack('J', $now) . $this->mac($this->store->secret(), $intent, $now);
		$mask    = random_bytes(self::TIME_BYTES + self::MAC_BYTES);

		// The halves are interchangeable (XOR is symmetric), so their order is
		// a convention, not a check.
		// @pest-mutate-ignore: ConcatSwitchSides
		$masked = $mask . ($payload ^ $mask);

		return self::VERSION . '.' . Base64Url::encode($masked);
	}

	/**
	 * @param string $intent What the token must have been issued for.
	 * @param string $token  The submitted value.
	 *
	 * @return bool True only for a token issued for $intent in this session
	 *              (and within the maximum age, when one is set), or a
	 *              pre-upgrade token inside the upgrade window.
	 */
	public function isValid(string $intent, string $token): bool {
		return match (TokenFormat::detect($token)) {
			TokenFormat::Native     => $this->isValidNative($intent, $token),
			TokenFormat::PreUpgrade => $this->isValidPreUpgrade($intent, $token),
			default                 => false,
		};
	}

	/**
	 * Replace the session secret.  Every token issued before this call stops
	 * validating, including pre-upgrade tokens.
	 */
	public function rotate(): void {
		$this->store->rotate();
	}

	private function isValidNative(string $intent, string $token): bool {
		$secret = $this->store->existingSecret();
		$bytes  = Base64Url::decode(substr($token, strlen(self::VERSION) + 1));
		$length = self::TIME_BYTES + self::MAC_BYTES;

		if ($secret === null || $bytes === null || strlen($bytes) !== 2 * $length) {
			return false;
		}

		// XOR stops at the shorter operand: the first half against the second.
		$payload = $bytes ^ substr($bytes, $length);
		$issued  = unpack('J', $payload)[1]; // @phpstan-ignore offsetAccess.nonOffsetAccessible (the length check above guarantees 8 bytes)
		$now     = $this->clock->now();

		if ($issued > $now + self::CLOCK_SKEW || ($this->maxAge !== null && $now - $issued >= $this->maxAge)) {
			return false;
		}

		return hash_equals($this->mac($secret, $intent, $issued), substr($payload, self::TIME_BYTES));
	}

	/**
	 * Accept a token rendered by the replaced implementation.  It carried the
	 * session value XORed with a random key, the key repeated to the value's
	 * length, after a hex filler field that held no information.
	 *
	 * Removal: a session accepts these for UPGRADE_WINDOW seconds after its
	 * first request on this code, and sessions created afterwards never hold the value they
	 * need.  Drop this method, TokenFormat::PreUpgrade and the pre-upgrade keys
	 * of SessionSecretStore in the first release after the one that ships this
	 * class; a session that idles across both upgrades gets one csrf_timeout
	 * reload, as an expired token always has.
	 */
	private function isValidPreUpgrade(string $intent, string $token): bool {
		$expected = $this->store->preUpgradeValue($intent, $this->clock->now(), self::UPGRADE_WINDOW);

		[, $key, $masked] = explode('.', $token);

		$key    = Base64Url::decode($key);
		$masked = Base64Url::decode($masked);

		if ($expected === null || $key === null || $key === '' || $masked === null) {
			return false;
		}

		return hash_equals($expected, $masked ^ str_pad('', strlen($masked), $key));
	}

	private function mac(string $secret, string $intent, int $issued): string {
		return hash_hmac(self::MAC_ALGORITHM, $intent . "\0" . pack('J', $issued), $secret, true);
	}
}
