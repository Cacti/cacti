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

namespace CactiFixture\CachedImage;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 4);
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
define('CACTI_PATH_LIBRARY', $root . '/lib');

/** @var array<int, int> $results What the update of each Data Source returns, by its id */
$results  = json_decode($argv[1] ?? '[]', true, 4, JSON_THROW_ON_ERROR);
$rejected = true;

function boost_poller_id_check() : bool {
	return true;
}

function boost_check_correct_enabled() : bool {
	return true;
}

function cacti_sizeof(mixed $values) : int {
	return is_array($values) ? count($values) : 0;
}

/**
 * @param array<int, mixed> $params
 *
 * @return array<int, array{local_data_id: int}>
 */
function db_fetch_assoc_prepared(string $sql, array $params) : array {
	return array_map(static fn (int $id) : array => ['local_data_id' => $id], array_keys($GLOBALS['results']));
}

function boost_process_poller_output(int $local_data_id, mixed $rrdtool_pipe = []) : int {
	return $GLOBALS['results'][$local_data_id];
}

/**
 * Reaching this check means that the cached image may be used.
 *
 * @param array<string, mixed> $graph_data_array
 */
function boost_return_cached_image(array &$graph_data_array) : bool {
	$GLOBALS['rejected'] = false;

	return false;
}

\cacti_fixture_source_function($root . '/lib/boost.php', 'boost_error_handler', '');
\cacti_fixture_source_function($root . '/lib/boost.php', 'boost_graph_cache_check', __NAMESPACE__);

boost_graph_cache_check(1, 0);

print json_encode(['rejected' => $rejected], JSON_THROW_ON_ERROR);
