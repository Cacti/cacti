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
 * The token generations a submitted value can belong to.
 *
 * The shapes do not overlap, so a value is checked only against the
 * generation it claims to be.
 */
enum TokenFormat: string {
	/** "ct1." followed by one base64url field; issued by TokenManager. */
	case Native = 'native';

	/**
	 * Three dot-separated fields, the first lowercase hex (possibly empty);
	 * rendered by the implementation this one replaced.
	 */
	case PreUpgrade = 'pre-upgrade';

	/** "sid:" followed by an HMAC and a time; rendered by csrf-magic. */
	case CsrfMagic = 'csrf-magic';

	case Unknown = 'unknown';

	/**
	 * Classify a submitted value by its shape alone; nothing is verified.
	 *
	 * @param string $token The submitted value.
	 *
	 * @return self The generation the value claims to be, or Unknown.
	 */
	public static function detect(string $token): self {
		if (str_starts_with($token, 'sid:')) {
			return self::CsrfMagic;
		}

		$fields = explode('.', $token);
		$count  = count($fields);

		if ($count === 2 && $fields[0] === TokenManager::VERSION) {
			return self::Native;
		}

		if ($count === 3 && preg_match('/^[0-9a-f]*$/D', $fields[0]) === 1) {
			return self::PreUpgrade;
		}

		return self::Unknown;
	}
}
