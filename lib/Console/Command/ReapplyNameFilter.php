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

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\Input\Invocation;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/** Host selection for graph and data source name updates. */
final class ReapplyNameFilter {
	/** @return list<Setting> */
	public static function parameters(string $summary): array {
		return [
			CommandOptions::hostSelection(),
			new Setting('id', Text::__('Alias for --host-id.'), 'ID|all', ''),
			new Setting('filter', $summary, 'PATTERN', '', ['s']),
		];
	}

	/** @return list<int>|null Empty selects all hosts, null means invalid input. */
	public static function hosts(Invocation $in): ?array {
		$value = (string) $in->setting('host-id');

		if ($value === '') {
			$value = (string) $in->setting('id');
		}

		if (strtolower($value) === 'all') {
			return [];
		}

		if ($value === '0') {
			return [0];
		}

		$ids = [];

		foreach (explode(',', $value) as $part) {
			if (is_numeric($part) && (int) $part > 0) {
				$ids[] = (int) $part;
			}
		}

		return $ids === [] ? null : $ids;
	}
}
