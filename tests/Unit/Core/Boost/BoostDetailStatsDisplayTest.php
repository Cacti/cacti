<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace BoostDetailStatsDisplayFixture;

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/SourceSlice.php';

cacti_fixture_source_function($root . '/lib/boost.php', 'boost_parse_detail_stats', __NAMESPACE__);

test('the detail statistics are read by name in the order poller_boost.php writes them', function () {
	$values = boost_parse_detail_stats('RRDUpdates:1656 WrittenSamples:1564 FailedSamples:0 QueuedSamples:0 DiscardedSamples:0 TotalTime:2.13 get_records:0.4 results_cycle:0 rrd_filename_and_template:0 rrd_lastupdate:1 rrdupdate:0.6 delete:0');

	expect($values['RRDUpdates'])->toBe('1656')
		->and($values['TotalTime'])->toBe('2.13')
		->and($values['get_records'])->toBe('0.4')
		->and($values['rrd_lastupdate'])->toBe('1')
		->and($values['rrdupdate'])->toBe('0.6')
		->and($values)->toHaveCount(12);
});

test('empty or malformed detail statistics yield no values', function () {
	expect(boost_parse_detail_stats(''))->toBe(array())
		->and(boost_parse_detail_stats('garbage :5'))->toBe(array());
});

test('the Boost status page labels each timer by its statistic name', function () use ($root) {
	$source = file_get_contents($root . '/utilities.php');

	expect($source)->toContain('$values = boost_parse_detail_stats($detail_stats);')
		->and($source)->toMatch("/\\\$stat\('RRDUpdates'\),\s*\\\$stat\('TotalTime'\),\s*\\\$stat\('get_records'\),\s*\\\$stat\('results_cycle'\),\s*\\\$stat\('rrd_filename_and_template'\),\s*\\\$stat\('rrd_lastupdate'\),\s*\\\$stat\('rrdupdate'\),\s*\\\$stat\('delete'\)\)/")
		->and($source)->not->toContain("\$time   = explode(':', \$values[1])[1];");
});
