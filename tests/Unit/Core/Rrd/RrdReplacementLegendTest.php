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
 * The replacement legend lists each plotted item with its colour. A custom
 * legend wins, otherwise the Data Source name and consolidation function
 * label the item; an aggregate graph prefixes the item's own text.
 */

namespace RrdReplacementLegendFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['rrd_legend']['params'] = $params;

	return $GLOBALS['rrd_legend']['rows'];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return $GLOBALS['rrd_legend']['aggregate'];
}

beforeAll(function () : void {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_replacement_legend', __NAMESPACE__);
});

afterEach(function () : void {
	unset($GLOBALS['rrd_legend']);
});

function item(array $override = []) : array {
	return $override + ['legend' => '', 'data_source_name' => 'traffic_in', 'consolidation_function_id' => 1, 'hex' => 'FF0000', 'alpha' => 'FF', 'text_format' => ''];
}

function legend(array $rows, int $aggregate = 0) : array {
	$GLOBALS['rrd_legend'] = ['rows' => $rows, 'aggregate' => $aggregate];

	return rrdtool_replacement_legend(7);
}

it('queries the graph it was given', function () : void {
	legend([]);

	expect($GLOBALS['rrd_legend']['params'])->toBe([7]);
});

it('returns an empty legend for a graph without items', function () : void {
	expect(legend([]))->toBe([]);
});

it('names an item without legend text after its Data Source and consolidation function', function (int $cf, string $suffix) : void {
	expect(legend([item(['consolidation_function_id' => $cf])]))
		->toBe([['legend' => 'Traffic In' . $suffix, 'color' => '#FF0000FF']]);
})->with([
	'average' => [1, ' (AVG)'],
	'min'     => [2, ' (MIN)'],
	'max'     => [3, ' (MAX)'],
	'last'    => [4, ' (LAST)'],
	'none'    => [0, ''],
	'unknown' => [9, ''],
]);

it('uses custom legend text as it is', function () : void {
	expect(legend([item(['legend' => 'Inbound', 'hex' => '00FF00', 'alpha' => '80'])]))
		->toBe([['legend' => 'Inbound', 'color' => '#00FF0080']]);
});

it('falls back to Unknown for an item with no Data Source name', function () : void {
	expect(legend([item(['data_source_name' => '', 'consolidation_function_id' => 3])]))
		->toBe([['legend' => 'Unknown (MAX)', 'color' => '#FF0000FF']]);
});

it('keeps the item order the query returned', function () : void {
	$names = array_column(legend([item(['legend' => 'one']), item(['legend' => 'two']), item(['legend' => 'three'])]), 'legend');

	expect($names)->toBe(['one', 'two', 'three']);
});

describe('on an aggregate graph', function () : void {
	it('prefixes the item text to a custom legend and a generated one', function () : void {
		$rows = [item(['legend' => 'Inbound', 'text_format' => 'Router 1']), item(['text_format' => 'Router 2'])];

		expect(array_column(legend($rows, 1), 'legend'))->toBe(['Router 1 - Inbound', 'Router 2 - Traffic In (AVG)']);
	});

	it('adds no prefix when the item has no text', function () : void {
		expect(array_column(legend([item(['legend' => 'Inbound'])], 1), 'legend'))->toBe(['Inbound']);
	});
});

it('ignores item text on a graph that is not an aggregate', function () : void {
	expect(array_column(legend([item(['legend' => 'Inbound', 'text_format' => 'Router 1'])]), 'legend'))->toBe(['Inbound']);
});
