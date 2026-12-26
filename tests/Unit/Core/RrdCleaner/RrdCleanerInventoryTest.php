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
		$results[$fixture] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/' . $fixture . '.php');
	}

	return $results[$fixture];
}

test('a scan lists regular RRDfiles outside the archive directory', function () {
	$scan = rrdcleaner_probe('RrdCleanerInventory')['local'];

	expect($scan['listed'])->toBe(["host's file.rrd", 'plain.rrd', 'sub/archive/valid.rrd'])
		->and($scan['queue'])->toBe([])
		->and($scan['status'])->toBe(200)
		->and($scan['logs'])->toHaveCount(1)
		->and($scan['logs'][0])->toContain('cannot list 1 file(s)');
});

test('a scan does not list the file of a Data Source, whatever spelling its path has', function () {
	expect(rrdcleaner_probe('RrdCleanerInventory')['spelled']['listed'])->toBe(['free.rrd', 'h/free.rrd']);
});

test('the page queues a checked file only when no Data Source uses it', function () {
	expect(rrdcleaner_probe('RrdCleanerPage'))->toBe(['queue' => [['unused.rrd', 0, '1']], 'left' => [8], 'complete' => true]);
});

test('a scan stores more files than one statement holds', function () {
	expect(rrdcleaner_probe('RrdCleanerInventory')['batches'])->toBe(401);
});

test('a scan that is interrupted gives its lock back', function () {
	expect(rrdcleaner_probe('RrdCleanerInventory')['interrupted'])->toBe('released rrdclean:' . substr(hash('sha256', 'cacti'), 0, 40));
});

test('a scan stops at the archive directory when it is the RRA directory', function () {
	expect(rrdcleaner_probe('RrdCleanerInventory')['archive-is-rra'])->toBe([]);
});

test('a scan that cannot finish keeps the list and the queue and reports why', function (string $case, string $reason) {
	$scan = rrdcleaner_probe('RrdCleanerInventory')['failures'][$case];

	expect($scan['listed'])->toBe(['stale.rrd'])
		->and($scan['queue'])->toBe(['queued.rrd'])
		->and($scan['status'])->toBe(500)
		->and($scan['logs'][0])->toContain('RRD cleaner scan incomplete')->toContain($reason);
})->with([
	['begin', 'Could not publish the completed RRD inventory'],
	['clear', 'Could not publish the completed RRD inventory'],
	['stage', 'Could not initialize the RRD inventory'],
	['batch', 'Could not store inventory batch 1'],
	['sources', 'Could not read the Data Sources'],
	['publish', 'Could not publish the completed RRD inventory'],
	['commit', 'Could not publish the completed RRD inventory'],
	['root', 'RRD directory is unavailable'],
	['proxy', 'RRDproxy inventory is unavailable'],
]);

test('a scan leaves out subdirectories that it cannot read and reports them once', function () {
	$probe = rrdcleaner_probe('RrdCleanerInventory');

	if ($probe['reads-everything']) {
		// Known only after the permission change above, which some users bypass.
		$this->markTestSkipped('This user can read mode 0000');
	}
	$scan = $probe['restricted'];

	expect($scan['listed'])->toBe(['open/item.rrd'])
		->and($scan['status'])->toBe(200)
		->and($scan['logs'])->toHaveCount(1)
		->and($scan['logs'][0])->toContain('cannot read 2 subdirectory(ies)')->toMatch('/restricted.+(closed|unsearchable)/');
});

test('a scan changes nothing when it cannot read the RRA directory', function () {
	$probe = rrdcleaner_probe('RrdCleanerInventory');

	if ($probe['reads-everything']) {
		// Known only after the permission change above, which some users bypass.
		$this->markTestSkipped('This user can read mode 0000');
	}
	$scan = $probe['restricted-root'];

	expect($scan['listed'])->toBe(['stale.rrd'])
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

	expect($queue['files'])->toBe(['outside/other.rrd', 'rra/Used.rrd', 'rra/absolute.rrd', 'rra/archive/again.1.rrd', 'rra/archive/again.2.rrd',
		'rra/archive/again.rrd', 'rra/archive/saved.rrd', 'rra/archive/sub/with space.rrd', 'rra/blank.rrd', 'rra/blocked/item.rrd', 'rra/double.rrd',
		'rra/kept.rrd', 'rra/late.rrd', 'rra/notes.txt', 'rra/placeholder.rrd', 'rra/slow.rrd', 'rra/sub/inner.rrd', 'rra/used.rrd'])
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

test('maintenance keeps the file of a Data Source, whatever spelling its path has', function () {
	expect(rrdcleaner_probe('RrdCleanerLocalQueue')['spelled'])->toBe(['a Data Source uses it' => 3]);
});

test('maintenance keeps the file of a Data Source that is saved while the queue is processed', function (string $case) {
	expect(rrdcleaner_probe('RrdCleanerLocalQueue')[$case])->toBe(['a Data Source uses it' => 1]);
})->with(['after the first batch' => ['late'], 'during a slow batch' => ['slow']]);

test('maintenance does not overwrite an archived file', function () {
	$again = rrdcleaner_probe('RrdCleanerLocalQueue')['again'];

	expect($again['files'])->toBe(['again.1.rrd' => 'second', 'again.2.rrd' => 'fixture', 'again.rrd' => 'first'])
		->and($again['log'])->toHaveCount(1)
		->and($again['log'][0])->toContain('again.rrd')->toContain('again.2.rrd');
});

test('archiving copes with another run or a link at each step', function (string $case, array $expected) {
	expect(rrdcleaner_probe('RrdCleanerArchiveRace')[$case])->toBe($expected);
})->with([
	'source taken before the move'      => ['taken', ['moved' => false, 'source' => false, 'archive' => []]],
	'source taken after the copy'       => ['copied', ['moved' => false, 'source' => false, 'archive' => ['item.rrd' => 'sample']]],
	'source that cannot be removed'     => ['stuck', ['moved' => false, 'source' => true, 'archive' => []]],
	'name taken just before it is used' => ['name', ['moved' => true, 'source' => false, 'archive' => ['item.1.rrd' => 'sample', 'item.rrd' => 'other']]],
	'source that does not exist'        => ['gone', ['moved' => false, 'source' => false, 'archive' => []]],
	'copy that fails'                   => ['full', ['moved' => false, 'source' => true, 'archive' => []]],
	'copy that cannot be written out'   => ['unsynced', ['moved' => false, 'source' => true, 'archive' => []]],
	'copy that cannot get its name'     => ['refused', ['moved' => false, 'source' => true, 'archive' => []]],
	'copy gone when its time is set'    => ['vanished', ['moved' => false, 'source' => true, 'archive' => []]],
	'copy emptied before the move'      => ['emptied', ['moved' => false, 'source' => true, 'archive' => []]],
	'directory replaced by a link'      => ['folder', ['moved' => false, 'source' => true, 'archive' => ['other' => [], 'sub' => 'link']]],
	'link without a target as the name' => ['link', ['moved' => true, 'source' => false, 'archive' => ['item.1.rrd' => 'sample', 'item.rrd' => 'link']]],
]);

test('maintenance removes a copy of a stopped run after a day, also when the queue is empty', function () {
	expect(rrdcleaner_probe('RrdCleanerArchiveRace')['copy'])->toBe(['recent' => true, 'proxy' => true, 'old' => false]);
});

test('maintenance reports an archive directory that it cannot list once', function () {
	$logs = rrdcleaner_probe('RrdCleanerArchiveRace')['unlisted'];

	expect($logs)->toHaveCount(1)->and($logs[0])->toContain('cannot list the archive directory');
});

test('maintenance ends when the Data Sources cannot be read', function () {
	expect(rrdcleaner_probe('RrdCleanerArchiveRace')['batches'])->toBe(1);
});

test('maintenance keeps the file when the archive cannot be created', function () {
	$result = rrdcleaner_probe('RrdCleanerLocalQueue');

	expect($result['no-archive']['kept'])->toBeTrue()->and($result['no-archive']['archived'])->toBe($result['counts'][1] + 2)
		->and($result['no-archive']['logs'])->toBe(2);
});

test('maintenance moves a file to an archive on another file system', function () {
	expect(rrdcleaner_probe('RrdCleanerLocalQueue')['other'])->toBe(['moved.rrd' => 'fixture']);
});

test('maintenance stops and keeps the queue when it cannot read the Data Sources', function () {
	$queue = rrdcleaner_probe('RrdCleanerLocalQueue');

	expect($queue['unreadable'])->toBe(['kept' => true, 'finished' => false, 'dequeued' => [], 'logs' => [1]]);
});

test('maintenance keeps the cleanup of a Data Source whose file is already gone', function () {
	expect(rrdcleaner_probe('RrdCleanerLocalQueue')['removed'])->toBe([42]);
});
