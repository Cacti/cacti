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

namespace Cacti\Tests\Helpers\Lock;

use PDO;

/**
 * A sqlite connection that claims a driver the database backend does not
 * support.
 */
final class UnsupportedDriverPdo extends PDO {
	public function __construct() {
		parent::__construct('sqlite::memory:');
	}

	#[\Override]
	public function getAttribute(int $attribute) : mixed {
		return $attribute === PDO::ATTR_DRIVER_NAME ? 'oci' : parent::getAttribute($attribute);
	}
}
