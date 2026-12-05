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

use Cacti\RateLimiter\Decision;

/**
 * A booking would start later than the caller was willing to wait. Nothing
 * was recorded.
 */
final class WaitTooLongException extends \RuntimeException implements LimiterException {
	/**
	 * @param float    $wait     Seconds until the tokens would be free.
	 * @param float    $maximum  The longest wait the caller accepted.
	 * @param Decision $decision The refusal, carrying the time the tokens are free.
	 */
	public function __construct(float $wait, float $maximum, private readonly Decision $decision) {
		parent::__construct(sprintf('The tokens would only be free in %s seconds; the caller allowed %s.', $wait, $maximum));
	}

	public function decision() : Decision {
		return $this->decision;
	}
}
