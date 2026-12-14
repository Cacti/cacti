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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function rrdcleaner_probe(string $fixture) : array {
	static $results = [];

	if (!isset($results[$fixture])) {
		$results[$fixture] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/' . $fixture . '.php');
	}

	return $results[$fixture];
}

test('a scan lists regular RRDfiles outside the archive directory', function () {
	$scan = rrdcleaner_probe('RrdCleanerInventory')['local'];

	expect($scan['listed'])->toBe(["host's file.rrd", 'plain.rrd', 'sub/archive/valid.rrd'])
		->and($scan['status'])->toBe(200)
		->and($scan['logs'])->toHaveCount(1)
		->and($scan['logs'][0])->toContain('cannot list 1 file(s)');
});

test('a scan stops at the archive directory when it is the RRA directory', function () {
	expect(rrdcleaner_probe('RrdCleanerInventory')['archive-is-rra'])->toBe([]);
});

test('a scan that cannot finish publishes nothing and reports why', function (string $case, string $reason) {
	$scan = rrdcleaner_probe('RrdCleanerInventory')['failures'][$case];

	expect($scan['listed'])->toBe([])
		->and($scan['status'])->toBe(500)
		->and($scan['logs'][0])->toContain('RRD cleaner scan incomplete')->toContain($reason);
})->with([
	['clear', 'Could not clear the previous RRD inventory'],
	['stage', 'Could not initialize the RRD inventory'],
	['batch', 'Could not store inventory batch 1'],
	['publish', 'Could not publish the completed RRD inventory'],
	['root', 'RRD directory is unavailable'],
	['proxy', 'RRDproxy inventory is unavailable'],
]);

test('a scan leaves out subdirectories that it cannot read and reports them once', function () {
	$probe = rrdcleaner_probe('RrdCleanerInventory');

	if ($probe['reads-everything']) {
		$this->markTestSkipped('This user can read mode 0000');
	}
	$scan = $probe['restricted'];

	expect($scan['listed'])->toBe(['open/item.rrd'])
		->and($scan['status'])->toBe(200)
		->and($scan['logs'])->toHaveCount(1)
		->and($scan['logs'][0])->toContain('cannot read 2 subdirectory(ies)')->toMatch('/restricted.+(closed|unsearchable)/');
});

test('a scan publishes nothing when it cannot read the RRA directory', function () {
	$probe = rrdcleaner_probe('RrdCleanerInventory');

	if ($probe['reads-everything']) {
		$this->markTestSkipped('This user can read mode 0000');
	}
	$scan = $probe['restricted-root'];

	expect($scan['listed'])->toBe([])
		->and($scan['status'])->toBe(500)
		->and($scan['logs'])->toHaveCount(1)
		->and($scan['logs'][0])->toContain('RRD directory is unavailable');
});

test('a scan continues when files and directories are removed or replaced while it runs', function () {
	$scan = rrdcleaner_probe('RrdCleanerInventory')['changing'];

	expect($scan['listed'])->toBeTrue()
		->and($scan['logs'])->toHaveCount(1)
		->and($scan['logs'][0])->toContain('cannot read 2 subdirectory(ies)');
});

test('a second scan leaves the list to the scan that is running', function () {
	$scan = rrdcleaner_probe('RrdCleanerInventory')['failures']['lock'];

	expect($scan['listed'])->toBe(['stale.rrd'])
		->and($scan['status'])->toBe(500)
		->and($scan['logs'][0])->toContain('Another RRD scan is in progress');
});

test('a proxy scan keeps commas and quotes and skips incomplete records', function () {
	expect(rrdcleaner_probe('RrdCleanerInventory')['proxy'])->toBe(['a,b.rrd', "it's.rrd", 'one.rrd']);
});

test('a relative archive setting starts at the Cacti directory', function () {
	expect(rrdcleaner_probe('RrdCleanerInventory')['archive-paths'])
		->toBe(['/rra/archive', '/cacti/rra/old', '/data/old', '/', 'D:/old']);
});

test('maintenance deletes and archives queued files below the RRA directory only', function () {
	$queue = rrdcleaner_probe('RrdCleanerLocalQueue');

	expect($queue['files'])->toBe(['outside/other.rrd', 'rra/Used.rrd', 'rra/absolute.rrd', 'rra/archive/saved.rrd', 'rra/archive/sub/with space.rrd',
		'rra/blocked/item.rrd', 'rra/kept.rrd', 'rra/notes.txt', 'rra/placeholder.rrd', 'rra/used.rrd'])
		->and($queue['counts'])->toBe([1, 1])
		->and($queue['outside'])->toBe('outside')
		->and($queue['links'])->toBe([true, true]);
});

test('maintenance takes every entry off the queue and says why it skipped one', function () {
	$queue = rrdcleaner_probe('RrdCleanerLocalQueue');

	expect($queue['dequeued'])->toBe($queue['queued'])
		->and($queue['reasons'])->toBe([
			'a Data Source uses it'                                               => 3,
			'it is not a path below the RRA directory'                            => 5,
			'it is not a regular RRDfile, or it could not be deleted or archived' => 4,
		]);
});

test('maintenance skips the files when it cannot read the Data Sources', function () {
	$queue = rrdcleaner_probe('RrdCleanerLocalQueue');

	expect($queue['unreadable'])->toBe(['kept' => true, 'reasons' => ['the Data Sources could not be read' => 1]]);
});

test('maintenance keeps the cleanup of a Data Source whose file is already gone', function () {
	expect(rrdcleaner_probe('RrdCleanerLocalQueue')['removed'])->toBe([42]);
});
