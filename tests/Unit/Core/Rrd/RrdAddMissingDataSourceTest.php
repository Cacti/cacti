<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* 'Add Missing Data Sources' adds a Data Source that Cacti defines but the RRDfile lacks with
 * 'rrdtool tune' and retries the update, for both the poller and Boost update paths. */

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

function rrdAddMissingDataSource(string $path, string $setting, string $defined = 'defined') : array {
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/Rrd/AddMissingDataSource.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture) . ' ' . escapeshellarg($path) . ' ' . escapeshellarg($setting) . ' ' . escapeshellarg($defined), $output, $status);
	expect($status)->toBe(0, implode("\n", $output));

	return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
}

test('rrdtool_is_missing_ds_error recognizes only the missing Data Source update errors', function () {
	expect(rrdtool_is_missing_ds_error("ERROR: unknown DS name 'TxDrop'"))->toBeTrue()
		->and(rrdtool_is_missing_ds_error('ERROR: tmplt contains more DS definitions than RRD'))->toBeTrue()
		->and(rrdtool_is_missing_ds_error('ERROR: illegal attempt to update using time 1 when last update time is 2'))->toBeFalse()
		->and(rrdtool_is_missing_ds_error(false))->toBeFalse();
});

test('a missing Data Source is left alone when the setting is off', function (string $path) {
	$result = rrdAddMissingDataSource($path, 'off');

	expect($result['extra'])->toBe([])
		->and($result['log'])->not->toContain('automatically added');

	if ($path === 'boost') {
		expect($result['results'])->toBe(['ERROR: tmplt contains more DS definitions than RRD', 'ERROR: tmplt contains more DS definitions than RRD']);
	} else {
		expect($result['results'])->toBe([0, 0]);
	}
})->with(['poller', 'boost'])->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('a missing Data Source is added once, logged, and the update retried when the setting is on', function (string $path) {
	$result = rrdAddMissingDataSource($path, 'on');

	expect($result['extra'])->toBe([
			'ds[extra].type = "GAUGE"',
			'ds[extra].minimal_heartbeat = 600',
			'ds[extra].min = 0.0000000000e+00',
			'ds[extra].max = NaN',
		])
		->and($result['lastupdate'])->toBe('1700000020: 2 2')
		->and(substr_count($result['log'], "WARNING: Data Source 'extra' was missing from RRDfile"))->toBe(1)
		->and($result['log'])->toContain('was automatically added (DS:extra:GAUGE:600:0:U)');

	expect($result['results'])->toBe($path === 'boost' ? ['OK', 'OK'] : [1, 1]);

	if ($path === 'boost') {
		expect($result['notemplate'])->toBe('OK');
	}
})->with(['poller', 'boost'])->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('a Data Source Cacti does not define is not added', function () {
	$result = rrdAddMissingDataSource('boost', 'on', 'undefined');

	expect($result['extra'])->toBe([])
		->and($result['results'])->toBe(['ERROR: tmplt contains more DS definitions than RRD', 'ERROR: tmplt contains more DS definitions than RRD'])
		->and(substr_count($result['log'], "Unable to add missing Data Source 'extra'"))->toBe(1)
		->and($result['log'])->toContain('Cacti does not define that Data Source');
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('every missing Data Source is added before the single retry', function (string $path) {
	$result = rrdAddMissingDataSource($path, 'on', 'two');

	expect($result['extra2'])->toBe(['ds[extra2].type = "GAUGE"'])
		->and($result['lastupdate'])->toBe('1700000020: 2 2 2')
		->and(substr_count($result['log'], 'was automatically added'))->toBe(2);

	expect($result['results'])->toBe($path === 'boost' ? ['OK', 'OK'] : [1, 1]);
})->with(['poller', 'boost'])->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('the Data Source definition resolves its maximum the way RRDfile creation does', function () {
	$result = rrdAddMissingDataSource('edges', 'on');

	expect($result['specs'])->toBe([
		'speed'   => 'DS:speed:COUNTER:600:0:10000000',
		'field'   => 'DS:field:DERIVE:600:0:5000',
		'gauge'   => 'DS:gauge:GAUGE:300:10:U',
		'counter' => 'DS:counter:COUNTER:300:10:11',
		'badtype' => false,
		'nothing' => false,
		'qzero'   => 'DS:qzero:COUNTER:600:0:U',
		'spaced'  => 'DS:spaced:GAUGE:300:5:10',
		'badhb'   => false,
		'compute' => false,
		'sci'     => 'DS:sci:GAUGE:600:-1e3:1e12',
		'half'    => 'DS:half:GAUGE:600:.5:5.',
	]);
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('nothing is retried when the RRDfile cannot be read, nothing is missing, or the tune fails', function () {
	$result = rrdAddMissingDataSource('edges', 'on');

	expect($result['log'])->toContain('The RRDfile is a symbolic link');

	expect($result['edges'])->toBe([
		'symlink'     => false,
		'link_kept'   => true,
		'newline'     => false,
		'unreadable'  => false,
		'none'        => false,
		'no_tmpl'     => false,
		// root ignores the read-only mode, so the tune only fails for a non-root poller
		'read_only'   => $result['root'],
	]);

	// root ignores the read-only mode, so the tune only fails for a non-root poller
	if (!$result['root']) {
		expect($result['log'])->toContain("ERROR: Unable to add missing Data Source 'extra2'")
			->and($result['log'])->toContain('Permission denied');
	}
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('the owner, group and mode an RRDfile had before the tune are restored', function () {
	$result = rrdAddMissingDataSource('edges', 'on');

	expect($result['restore']['mode'])->toBeTrue()
		->and($result['restore']['mode_now'])->toBe('640')
		->and($result['restore']['gone'])->toBeFalse()
		->and($result['log'])->toContain('no longer a regular file');

	// a non-root poller cannot move an RRDfile into a group it does not belong to
	if (!$result['root']) {
		expect($result['restore']['group'])->toBeFalse()
			->and($result['restore']['owner'])->toBeFalse()
			->and($result['log'])->toContain('its previous owner, group or mode could not be restored');
	}
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('a numeric Data Source name is added', function () {
	$result = rrdAddMissingDataSource('boost', 'on', 'numeric');

	expect($result['results'])->toBe(['OK', 'OK'])
		->and($result['log'])->toContain("WARNING: Data Source '123' was missing from RRDfile");
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('a Data Source is not added before RRDtool 1.5', function () {
	$result = rrdAddMissingDataSource('edges', 'on', 'old');

	expect($result['added'])->toBeFalse()
		->and($result['log'])->toContain("Unable to add missing Data Source(s) 'extra'")
		->and($result['log'])->toContain('Adding a Data Source requires RRDtool 1.5 or later');
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('the owner and group of an RRDfile are restored without following a symbolic link', function () {
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/RrdRestoreFileOwnership.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture) . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output))
		->and(implode("\n", $output))->toBe('{"passed":"rrd-restore-file-ownership"}');
});

test('adding a data source restores a large multi-archive dump and accepts both values', function () {
	expect(rrdAddMissingDataSource('append', 'off'))->toBe([true, '1700000100: 42 UNKN', 0, '1700000160: 43 12']);
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool restore');
