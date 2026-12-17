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
 * The Boost status page sorts its statistics rows by one or more columns and
 * shows sizes in the largest unit that keeps the number readable.
 */

namespace BoostDisplayHelpersFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

beforeAll(function () : void {
	foreach (['boost_array_orderby', 'boost_file_size_display'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/boost.php', $function, __NAMESPACE__);
	}
});

function rows() : array {
	return [
		['name' => 'b', 'size' => 20, 'id' => 1],
		['name' => 'a', 'size' => 20, 'id' => 2],
		['name' => 'c', 'size' => 5, 'id' => 3],
	];
}

describe('boost_array_orderby', function () : void {
	it('sorts rows by a named field', function (array $args, array $ids) : void {
		expect(array_column(boost_array_orderby(rows(), ...$args), 'id'))->toBe($ids);
	})->with([
		'ascending by default'       => [['name'], [2, 1, 3]],
		'descending'                 => [['name', SORT_DESC], [3, 1, 2]],
		'numeric field'              => [['id', SORT_DESC, SORT_NUMERIC], [3, 2, 1]],
		'second field breaks a tie'  => [['size', SORT_DESC, 'name', SORT_ASC], [2, 1, 3]],
		'tie in the other direction' => [['size', SORT_DESC, 'name', SORT_DESC], [1, 2, 3]],
	]);

	it('keeps every row intact', function () : void {
		$sorted = boost_array_orderby(rows(), 'name');

		expect($sorted)->toHaveCount(3)
			->and($sorted[0])->toBe(['name' => 'a', 'size' => 20, 'id' => 2]);
	});

	it('returns an empty array for no rows', function () : void {
		expect(boost_array_orderby([], 'name'))->toBe([]);
	});
});

describe('boost_file_size_display', function () : void {
	it('shows the unit that keeps the number below 1024', function (float|int $bytes, string $expected) : void {
		expect(boost_file_size_display($bytes))->toBe($expected);
	})->with([
		'zero'          => [0, '0 Bytes'],
		'bytes'         => [512, '512 Bytes'],
		'kilobytes'     => [1536, '1.5 KBytes'],
		'megabytes'     => [5 * 1024 * 1024 + 524288, '5.5 MBytes'],
		'gigabytes'     => [3 * 1024 ** 3, '3 GBytes'],
		'float input'   => [2048.0, '2 KBytes'],
	]);

	it('keeps a size just below 1 KByte in bytes', function () : void {
		expect(boost_file_size_display(1010))->toEndWith(' Bytes')->not->toContain('KBytes');
	});

	it('honours the number of digits', function (int $digits, string $expected) : void {
		expect(boost_file_size_display(1536, $digits))->toBe($expected);
	})->with([
		'none' => [0, '2 KBytes'],
		'four' => [4, '1.5 KBytes'],
	]);
});
