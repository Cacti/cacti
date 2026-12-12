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

namespace Cacti\RateLimiter\Exception;

/**
 * The record of a key could not be locked or updated in time, typically
 * because other requests for the same key hold it. The attempt was not
 * counted, so a caller enforcing a limit must refuse it rather than let it
 * through.
 */
final class StorageContentionException extends \RuntimeException implements LimiterException {
}
