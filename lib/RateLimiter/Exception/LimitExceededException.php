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
use DateTimeImmutable;

/**
 * Raised by Decision::orFail() when the attempt was refused.
 */
final class LimitExceededException extends \RuntimeException implements LimiterException {
	/**
	 * @param Decision $decision The refusal.
	 */
	public function __construct(private readonly Decision $decision) {
		parent::__construct(sprintf('Too many attempts; try again at %s.', $decision->retryAt()->format(DATE_ATOM)));
	}

	public function decision() : Decision {
		return $this->decision;
	}

	public function retryAt() : DateTimeImmutable {
		return $this->decision->retryAt();
	}

	public function remaining() : ?int {
		return $this->decision->remaining();
	}

	public function capacity() : ?int {
		return $this->decision->capacity();
	}
}
