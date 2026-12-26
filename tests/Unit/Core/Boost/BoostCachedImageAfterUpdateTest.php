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

/*
 * A cached graph image is out of date once Boost stored samples for any of its Data Sources. An
 * update returns the number of samples, or -1 when RRDtool rejected one.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('a cached image is used only when no Data Source changed', function (array $results, bool $rejected) : void {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Boost/CachedImageAfterUpdate.php', [json_encode($results, JSON_FORCE_OBJECT)]);

	expect($verdict['rejected'])->toBe($rejected);
})->with([
	'nothing was queued'                           => [[1 => 0, 2 => 0], false],
	'samples were stored'                          => [[1 => 0, 2 => 3], true],
	'a failed update'                              => [[1 => -1, 2 => 0], true],
	'a failed update beside one stored sample'     => [[1 => 1, 2 => -1], true],
	'two failed updates beside two stored samples' => [[1 => -1, 2 => 2, 3 => -1], true]
]);
