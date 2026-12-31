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

declare(strict_types = 1);

/*
 * When the administrator enables unknown-data shading, the graph gets a CDEF
 * that is infinite wherever any plotted DEF is unknown, and an AREA that draws
 * it. The export metadata must say that one item was added.
 */

namespace RrdUnknownDataFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const RRD_NL = " \\\n";

function read_config_option(string $name) : mixed {
	return $GLOBALS['rrd_unknown']['settings'][$name] ?? '';
}

function get_color(int $id) : string {
	return $GLOBALS['rrd_unknown']['colors'][$id];
}

beforeAll(function () : void {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'add_unknown_data', __NAMESPACE__);
});

afterEach(function () : void {
	unset($GLOBALS['rrd_unknown']);
});

/** The graph array as the graph builder passes it: DEF names and the text so far. */
function graph(array $defs = ["DEF:a='x.rrd':'a':AVERAGE", "DEF:b='x.rrd':'b':AVERAGE"]) : array {
	return ['defs' => $defs, 'graph_defs' => 'GD' . RRD_NL];
}

function configure(array $settings, array $colors = []) : void {
	$GLOBALS['rrd_unknown'] = ['settings' => $settings, 'colors' => $colors];
}

it('changes nothing while the setting is off', function (string $value) : void {
	configure(['graph_unknown_data' => $value]);
	$meta   = [];
	$result = add_unknown_data(graph(), $meta);

	expect($result)->toBe(graph())
		->and($meta)->toBe([]);
})->with(['off' => ['off'], 'empty' => ['']]);

it('ORs every DEF into one CDEF that is infinite where any is unknown', function () : void {
	configure(['graph_unknown_data' => 'on']);
	$meta = [];

	$text = add_unknown_data(graph(["DEF:a='x'", "DEF:b='x'", "DEF:c='x'"]), $meta)['graph_defs'];

	expect($text)->toContain("CDEF:unknowndata='DEF:a='x',UN,DEF:b='x',UN,DEF:c='x',UN,+,+,INF,UNKN,IF'");
});

it('needs no plus operator for a single DEF', function () : void {
	configure(['graph_unknown_data' => 'on']);
	$meta = [];

	expect(add_unknown_data(graph(['A']), $meta)['graph_defs'])->toContain("CDEF:unknowndata='A,UN,INF,UNKN,IF'");
});

it('counts the item it added in the export metadata', function (array $meta, int $expected) : void {
	configure(['graph_unknown_data' => 'on']);

	add_unknown_data(graph(), $meta);

	expect($meta['ignoreItems'])->toBe($expected);
})->with([
	'first'      => [[], 1],
	'additional' => [['ignoreItems' => 2], 3],
]);

it('draws the area with the configured colour and opacity', function () : void {
	configure(['graph_unknown_data' => 'on', 'graph_unknown_color' => '12', 'graph_unknown_opacity' => '40'], [12 => 'AABBCC']);
	$meta = [];

	expect(add_unknown_data(graph(), $meta)['graph_defs'])->toEndWith('AREA:unknowndata#AABBCC40:' . RRD_NL);
});

it('uses a grey and 7F opacity when no colour or opacity is configured', function (mixed $color) : void {
	configure(['graph_unknown_data' => 'on', 'graph_unknown_color' => $color]);
	$meta = [];

	expect(add_unknown_data(graph(), $meta)['graph_defs'])->toContain('AREA:unknowndata#8F92867F:');
})->with(['unset' => [''], 'zero' => ['0'], 'not a number' => ['abc']]);

it('keeps the text already in the graph definition', function () : void {
	configure(['graph_unknown_data' => 'on']);
	$meta = [];

	expect(add_unknown_data(graph(), $meta)['graph_defs'])->toStartWith('GD' . RRD_NL);
});

it('adds no CDEF or area for a graph without DEFs', function () : void {
	configure(['graph_unknown_data' => 'on']);
	$meta = [];

	$result = add_unknown_data(graph([]), $meta);

	expect($result['graph_defs'])->not->toContain('unknowndata');
});
