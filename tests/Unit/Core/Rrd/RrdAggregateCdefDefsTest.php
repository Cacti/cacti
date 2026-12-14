<?php

// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.

/* A CDEF can name a graph's DEFs directly (a,b,-). An aggregate graph numbers its DEFs across
 * every member graph, so each member's names have to be pointed at that member's own DEFs. */

namespace RrdAggregateCdefDefsTest;

/** Run the real lib/rrd.php helpers in their own process, with fake database rows. */
function results() {
	static $results = null;

	if ($results === null) {
		$fixture = dirname(__DIR__, 3) . '/fixtures/Core/Rrd/AggregateCdefDefs.php';
		exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);
		expect($status)->toBe(0);
		$results = json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
	}

	return $results;
}

test('each member lists its own DEFs in the order its graph names them', function (): void {
	expect(results()['map'])->toBe([
		'owner'   => [201 => [0 => 0], 202 => [0 => 0], 351 => [1 => 1], 352 => [1 => 1]],
		'members' => [[[201, 1], [202, 1], [201, 3]], [[351, 1], [352, 1], [351, 3]]],
	]);
});

test('every member graph is read with one query', function (): void {
	expect(results()['queries'])->toBe(1);
});

test('a graph that is not an aggregate needs no mapping', function (): void {
	expect(results()['not_aggregate'])->toBe([]);
});

test('a member item names the DEFs of its own member graph', function (): void {
	expect(results()['first_member'])->toBe('b,a,-')
		->and(results()['second'])->toBe('e,d,-')
		->and(results()['special'])->toBe('CURRENT_DATA_SOURCE,f,/');
});

test('a totalling item sums the named DEF across every member', function (): void {
	$now = results()['total_now'];

	expect(results()['total'])->toBeIn([
		"SIMILAR_DATA_SOURCES_NODUPS,TIME,$now,GT,a,a,UN,0,a,IF,IF,TIME,$now,GT,d,d,UN,0,d,IF,IF,+,-",
		'SIMILAR_DATA_SOURCES_NODUPS,TIME,' . ($now + 1) . ',GT,a,a,UN,0,a,IF,IF,TIME,' . ($now + 1) . ',GT,d,d,UN,0,d,IF,IF,+,-',
	])->and(results()['single_total'])->toBe('a,8,*');
});

test('names that are not DEFs of the member are left alone', function (): void {
	expect(results()['untouched'])->toBe('cdefe,0,EQ,j,ab,UN,IF')
		->and(results()['unresolved'])->toBe('a,8,*');
});

test('a member DEF the aggregate does not draw becomes unknown rather than another DEF', function (): void {
	expect(results()['skipped'])->toBe('CURRENT_DATA_SOURCE,POP,UNKN,a,-')
		->and(results()['skipped_total'])->toBe('CURRENT_DATA_SOURCE,POP,UNKN,8,*');
});

test('shared data sources resolve only when member DEF positions agree', function (): void {
	expect(results()['shared_same'])->toBe('a,8,*')
		->and(results()['shared_different'])->toBe('a,CURRENT_DATA_SOURCE,POP,UNKN,+')
		->and(results()['shared_missing'])->toBe('CURRENT_DATA_SOURCE,POP,UNKN,8,*');
});

test('graph items keep the consolidation function their DEFs are built with', function (): void {
	// a GPRINT follows the CF of the graph item before it, once there is one
	expect(results()['cfs'])->toBe([4, 3, 3, 1, 4, 3, 2, 3]);
});

test('a member DEF that falls back to another CF is not listed twice', function (): void {
	expect(results()['average_only'])->toBe([[351, 1], [352, 1]]);
});

test('rrdtool_function_graph applies the member mapping to a CDEF that names DEFs', function (): void {
	expect(results()['graph'])->toBe([
		'cf_reference'  => 3,
		'reset'         => [0, true],
		'aggregate'     => 'e,d,-',
		'not_aggregate' => 'b,a,-',
	]);
});

test('RRDtool evaluates member CDEFs and their total using distinct member values', function (): void {
	$output  = [];
	$status  = 0;
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/Rrd/AggregateCdefDefs.php';

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' real-rrd 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output));

	$results = json_decode(implode("\n", $output), true);

	expect($results['rrd_values'])->toBe([1, 10, 100, 111])
		->and($results['rrd_unknown'])->toBeTrue();
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real aggregate calculation');
