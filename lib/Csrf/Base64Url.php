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
 * The unpadded base64url encoding of RFC 4648 section 5.
 *
 * Tokens travel in form fields, query strings and inline script literals, so
 * they use only characters that need no escaping in any of those contexts.
 */
final class Base64Url {
	/**
	 * @param string $bytes Raw bytes.
	 *
	 * @return string The unpadded base64url text.
	 */
	public static function encode(string $bytes): string {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}

	/**
	 * Decode strictly: anything except the canonical encoding of some bytes is
	 * refused rather than repaired.
	 *
	 * @param string $text Unpadded base64url text.
	 *
	 * @return string|null The bytes, or null when the text is not valid.
	 */
	public static function decode(string $text): ?string {
		// Strict mode is belt and braces: the round trip below already refuses
		// everything it would.
		$bytes = base64_decode(strtr($text, '-_', '+/'), true); // @pest-mutate-ignore: TrueToFalse

		// Re-encoding gives the one canonical spelling, so this refuses other
		// alphabets, padding, whitespace, impossible lengths and set unused bits.
		return $bytes !== false && self::encode($bytes) === $text ? $bytes : null;
	}
}
