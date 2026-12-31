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

namespace CactiFixture\Rrd;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require __DIR__ . '/FunctionHarness.php';

function boost_debug(string $message) : void {
}

load_rrd_functions('rrd_check_path', 'rrd_is_realtime_cache_file', 'rrd_path_is_writable_location', 'rrdtool_file_exists', 'rrdtool_valid_ds_name', 'rrdtool_function_create', 'rrdtool_create_file', 'rrdtool_function_update', 'rrdtool_update_values');

foreach (['boost_rrdtool_function_create', 'boost_rrdtool_function_update'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/boost.php', $function, __NAMESPACE__);
}

touch(CACTI_PATH_RRA . '/present.rrd');

/**
 * Stand in for RRDtool: create adds the file and an update needs one.
 *
 * @param string|null $refused The command that RRDtool rejects
 */
$rrdtool = static fn (?string $refused = null) : callable => static function (string $command) use ($refused) : string|false {
	[$verb, $file] = explode(' ', str_replace("'", '', $command));

	if ($verb === $refused || ($verb === 'update' && !is_file($file))) {
		return false;
	}

	touch($file);

	return '';
};

// Reduce each command to its verb, its file and, for an update, the template and values.
$summary = static function (string $command) : string {
	preg_match('/^(\w+) \'([^\']+)\'(?:.*--template (.*))?/s', $command, $matches);

	return $matches[1] . ' ' . basename($matches[2]) . (isset($matches[3]) ? ' ' . $matches[3] : '');
};

/**
 * Update the given files and report the commands, the acknowledged samples and the count.
 *
 * @param array<string, array<int, array<string, string>>> $files   The samples by file name and time
 * @param array<string, mixed>                             $options Changes to the harness state
 */
$run = static function (array $files, array $options = []) use ($summary, $rrdtool) : array {
	$saved            = $GLOBALS['probe'];
	$GLOBALS['probe'] = array_replace($saved, ['path' => CACTI_PATH_RRA . '/missing.rrd', 'execute' => $rrdtool()], $options);
	$updates          = [];
	$acknowledged     = [];

	foreach ($files as $name => $times) {
		$updates[CACTI_PATH_RRA . '/' . $name] = ['local_data_id' => 1, 'times' => $times];
	}

	$processed = rrdtool_function_update($updates, null, $acknowledged);
	$verdict   = [
		'processed'    => $processed,
		'commands'     => array_map($summary, $GLOBALS['probe']['commands']),
		'acknowledged' => array_combine(array_map(basename(...), array_keys($acknowledged)), array_map(array_keys(...), $acknowledged)),
		'log'          => $GLOBALS['probe']['log']
	];

	$GLOBALS['probe'] = $saved;

	if (is_file(CACTI_PATH_RRA . '/missing.rrd')) {
		unlink(CACTI_PATH_RRA . '/missing.rrd');
	}

	return $verdict;
};

// The first Boost flush of a Data Source, whose RRDfile does not exist yet.
$boost = static function (?string $refused, array $options = []) use ($summary, $rrdtool) : array {
	$saved  = $GLOBALS['probe'];
	$file   = CACTI_PATH_RRA . '/boost.rrd';
	$values = '1700000100:1 1700000400:2';

	$GLOBALS['probe'] = array_replace($saved, ['path' => $file, 'execute' => $rrdtool($refused)], $options);

	$verdict = ['result' => boost_rrdtool_function_update(1, $file, 'traffic_in', $values), 'commands' => array_map($summary, $GLOBALS['probe']['commands'])];

	$GLOBALS['probe'] = $saved;

	if (is_file($file)) {
		unlink($file);
	}

	return $verdict;
};

$sample = static fn (string $value) : array => ['traffic_in' => $value];
$both   = ['missing.rrd' => [1700000100 => $sample('1'), 1700000400 => $sample('2')], 'present.rrd' => [1700000100 => $sample('3')]];

finish([
	// the create is refused before RRDtool runs, because the stored Data Source name is not valid
	'refused'  => $run($both, ['names' => [1 => 'traffic in']]),
	// RRDtool rejects the create command
	'rejected' => $run($both, ['execute' => $rrdtool('create')]),
	'created'  => $run($both),
	// create returns -1, because the path it looks up itself already has an RRDfile
	'raced'    => $run($both, ['path' => CACTI_PATH_RRA . '/present.rrd', 'execute' => '']),
	'gap'      => $run(['present.rrd' => [1700000100 => [], 1700000400 => $sample('2'), 1700000700 => []]]),
	'empty'    => $run(['present.rrd' => [1700000100 => [], 1700000400 => []]]),
	// a rejected sample still stops its file, so that it can be retried in order
	'stopped'  => $run(['present.rrd' => [1700000100 => $sample('1'), 1700000400 => $sample('2')]], ['execute' => $rrdtool('update')]),
	'boost'    => ['created' => $boost(null), 'rejected create' => $boost('create'), 'rejected update' => $boost('update'), 'removed' => $boost(null, ['items' => []])]
]);
