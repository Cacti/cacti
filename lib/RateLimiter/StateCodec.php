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

namespace Cacti\RateLimiter;

/**
 * Turns limiter state into JSON for storage and back.
 *
 * Anything that does not decode to a known, well-formed state is treated as
 * no state at all, so a damaged row starts the limiter afresh rather than
 * failing the request.
 */
final class StateCodec {
	private const array TYPES = [
		'window' => WindowState::class,
		'bucket' => BucketState::class,
	];

	public static function encode(LimiterState $state) : string {
		$type = array_search($state::class, self::TYPES, true);

		return json_encode(['type' => $type] + $state->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
	}

	public static function decode(string $key, string $payload) : ?LimiterState {
		if (!json_validate($payload)) {
			return null;
		}

		$data  = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
		$type  = is_array($data) ? $data['type'] ?? null : null;
		$class = is_string($type) ? self::TYPES[$type] ?? null : null;

		return $class === null ? null : $class::fromArray($key, $data);
	}
}
