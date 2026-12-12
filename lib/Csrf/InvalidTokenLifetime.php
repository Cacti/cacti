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
 * A token maximum age that cannot work was configured.
 */
final class InvalidTokenLifetime extends \InvalidArgumentException implements CsrfException {
	/**
	 * @param int $lifetime The rejected maximum age in seconds.
	 */
	public static function fromSeconds(int $lifetime): self {
		return new self(sprintf('A CSRF token maximum age must be between one second and one week, %d given', $lifetime));
	}
}
