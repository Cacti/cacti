<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

namespace Cacti\Cdef;

use Closure;

/**
 * Resolves a CDEF and its nested type 5 references into an RPN string,
 * rejecting cycles, excessive nesting and oversized output.
 */
final class CdefResolver {
	/**
	 * @param CdefRepository        $repository Source of CDEF rows and item names.
	 * @param Closure(string): void $log        Receives each rejection reason.
	 */
	public function __construct(private readonly CdefRepository $repository, private readonly Closure $log) {
	}

	/**
	 * Resolve a CDEF with fresh state.
	 *
	 * @param int $cdef_id The CDEF to resolve.
	 *
	 * @return string|null The RPN string, or null when the CDEF is missing or rejected.
	 */
	public function resolve(int $cdef_id) : ?string {
		return $this->resolveWithState($cdef_id, new CdefResolutionState());
	}

	/**
	 * Resolve a CDEF using caller-owned state; resolve() always starts a fresh operation.
	 *
	 * @param int                 $cdef_id The CDEF to resolve.
	 * @param CdefResolutionState $state   Cycle, budget and cache state shared across calls.
	 *
	 * @return string|null The RPN string, or null when the CDEF is missing or rejected.
	 */
	public function resolveWithState(int $cdef_id, CdefResolutionState $state) : ?string {
		return $this->resolveNested($cdef_id, $state, true);
	}

	private function resolveNested(int $cdef_id, CdefResolutionState $state, bool $root) : ?string {
		if (isset($state->visited[$cdef_id])) {
			($this->log)(sprintf('ERROR: CDEF %d contains a recursive cycle.', $cdef_id));

			return null;
		}

		// Shared subexpressions must fit at every use, even on a cache hit.
		$remaining = 64 - count($state->visited);

		if (($state->heights[$cdef_id] ?? 1) > $remaining) {
			($this->log)(sprintf('ERROR: CDEF %d exceeds the resolver nesting depth.', $cdef_id));

			return null;
		}

		// Legacy calls carry strings without heights. Children are cached before
		// parents, so the cache size bounds the root's depth. Nested callers
		// need an exact height to record the path through their own parent.
		$cached = array_key_exists($cdef_id, $state->cache);

		if ($cached && (isset($state->heights[$cdef_id]) || ($root && count($state->cache) <= $remaining))) {
			return $state->cache[$cdef_id];
		}

		if (!$cached && ++$state->expansion > 4096) {
			($this->log)(sprintf('ERROR: CDEF %d exceeds the resolver expansion budget.', $cdef_id));

			return null;
		}

		$state->visited[$cdef_id] = true;
		$cdef_items               = $this->repository->items($cdef_id);

		if ($cdef_items === false) {
			unset($state->visited[$cdef_id]);
			($this->log)(sprintf('ERROR: Unable to load CDEF %d.', $cdef_id));

			return null;
		}

		if (count($cdef_items) === 0) {
			$cdef_exists = $this->repository->exists($cdef_id);

			unset($state->visited[$cdef_id]);

			if ($cdef_exists === null) {
				($this->log)(sprintf('ERROR: Unable to verify CDEF %d.', $cdef_id));

				return null;
			}

			if ($cdef_exists === false) {
				($this->log)(sprintf('ERROR: CDEF %d does not exist.', $cdef_id));

				return null;
			}

			$state->cache[$cdef_id] = '';

			return $state->cache[$cdef_id];
		}

		$height = 1;
		$parts  = [];
		$length = 0;

		foreach ($cdef_items as $cdef_item) {
			if ($cdef_item['type'] == 5) {
				$current_cdef_id = filter_var($cdef_item['value'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

				if ($current_cdef_id === false) {
					($this->log)(sprintf('ERROR: CDEF %d contains an invalid reference.', $cdef_id));
					unset($state->visited[$cdef_id]);

					return null;
				}

				$nested = $this->resolveNested($current_cdef_id, $state, false);

				if ($nested === null) {
					unset($state->visited[$cdef_id]);

					return null;
				}

				if ($nested === '') {
					($this->log)(sprintf('ERROR: CDEF %d references an empty definition.', $cdef_id));
					unset($state->visited[$cdef_id]);

					return null;
				}

				$height  = max($height, 1 + ($state->heights[$current_cdef_id] ?? 1));
				$length += strlen($nested) + ($parts === [] ? 0 : 1);

				if ($length > 1048576) {
					($this->log)(sprintf('ERROR: CDEF %d exceeds the resolver output budget.', $cdef_id));
					unset($state->visited[$cdef_id]);

					return null;
				}

				$parts[] = $nested;
			} else {
				$item_name = $this->repository->itemName($cdef_item['id']);

				if ($item_name === null) {
					unset($state->visited[$cdef_id]);

					return null;
				}

				if ($item_name === '') {
					($this->log)(sprintf('ERROR: CDEF %d contains an empty item.', $cdef_id));
					unset($state->visited[$cdef_id]);

					return null;
				}

				$length += strlen($item_name) + ($parts === [] ? 0 : 1);

				if ($length > 1048576) {
					($this->log)(sprintf('ERROR: CDEF %d exceeds the resolver output budget.', $cdef_id));
					unset($state->visited[$cdef_id]);

					return null;
				}

				$parts[] = $item_name;
			}
		}

		unset($state->visited[$cdef_id]);

		$state->heights[$cdef_id] = $height;
		$resolved                 = implode(',', $parts);

		if (!$cached && $state->cache_bytes + strlen($resolved) <= 8388608) {
			$state->cache_bytes    += strlen($resolved);
			$state->cache[$cdef_id] = $resolved;
		}

		return $resolved;
	}
}
