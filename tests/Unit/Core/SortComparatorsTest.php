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
 * The comparators in lib/sort.php feed usort() when Cacti orders data query
 * indexes, template lists and Graph rows. The tests sort real lists so a
 * wrong sign or a swapped argument shows up as a wrong order.
 */

require_once dirname(__DIR__, 3) . '/lib/sort.php';

describe('usort_data_query_index', function () : void {
	it('compares each slash-separated chunk numerically when both are numbers', function (string $a, string $b, int $expected) : void {
		expect(usort_data_query_index($a, $b))->toBe($expected);
	})->with([
		'smaller port first'      => ['gi0/2', 'gi0/10', -1],
		'larger port second'      => ['gi0/10', 'gi0/2', 1],
		'plain numbers'           => ['10', '9', 1],
		'identical indexes'       => ['Gi1/0/1', 'Gi1/0/1', 0],
		'second chunk decides'    => ['1/2', '1/3', -1],
		'leading zeros are equal' => ['01', '1', 0],
	]);

	it('falls back to string comparison for a chunk that is not a number', function () : void {
		expect(usort_data_query_index('Gi0', 'Gi1'))->toBeLessThan(0)
			->and(usort_data_query_index('b', 'a'))->toBeGreaterThan(0);
	});

	it('puts switch ports in port order, not in text order', function () : void {
		$ports = ['Gi0/10', 'Gi1/1', 'Gi0/2', 'Gi0/1'];
		usort($ports, 'usort_data_query_index');

		expect($ports)->toBe(['Gi0/1', 'Gi0/2', 'Gi0/10', 'Gi1/1']);
	});
});

describe('usort_numeric', function () : void {
	it('orders by integer value', function (string $a, string $b, int $expected) : void {
		expect(usort_numeric($a, $b))->toBe($expected);
	})->with([
		'ten after nine'       => ['10', '9', 1],
		'nine before ten'      => ['9', '10', -1],
		'equal'                => ['7', '7', 0],
		'negative before zero' => ['-5', '3', -1],
	]);

	it('sorts a list of numeric strings numerically', function () : void {
		$values = ['34', '1', '76', '36'];
		usort($values, 'usort_numeric');

		expect($values)->toBe(['1', '34', '36', '76']);
	});
});

describe('usort_alphabetic and usort_natural', function () : void {
	it('orders alphabetically', function () : void {
		$values = ['xy', 'ab', 'ef', 'by'];
		usort($values, 'usort_alphabetic');

		expect($values)->toBe(['ab', 'by', 'ef', 'xy'])
			->and(usort_alphabetic('a', 'a'))->toBe(0);
	});

	it('keeps the number inside a name in numeric order', function () : void {
		$values = ['ab10', 'ab2', 'ab20', 'ab1', 'ab7'];
		usort($values, 'usort_natural');

		expect($values)->toBe(['ab1', 'ab2', 'ab7', 'ab10', 'ab20']);

		$text = $values;
		usort($text, 'usort_alphabetic');

		expect($text)->not->toBe($values);
	});
});

describe('sort_by_subkey', function () : void {
	beforeEach(function () : void {
		$this->rows = [
			'x' => ['name' => 'carrot', 'rank' => 3],
			'y' => ['name' => 'apple', 'rank' => 1],
			'z' => ['name' => 'beet', 'rank' => 2],
		];
	});

	it('sorts rows ascending by the named subkey and reports success', function () : void {
		$rows = $this->rows;

		expect(sort_by_subkey($rows, 'name'))->toBeTrue()
			->and(array_column($rows, 'name'))->toBe(['apple', 'beet', 'carrot']);
	});

	it('sorts descending when asked', function () : void {
		$rows = $this->rows;
		sort_by_subkey($rows, 'rank', SORT_DESC);

		expect(array_column($rows, 'rank'))->toBe([3, 2, 1]);
	});

	it('keeps string keys attached to their rows', function () : void {
		$rows = $this->rows;
		sort_by_subkey($rows, 'rank');

		expect(array_keys($rows))->toBe(['y', 'z', 'x'])
			->and($rows['y']['name'])->toBe('apple');
	});

	it('leaves an empty list alone', function () : void {
		$rows = [];

		expect(sort_by_subkey($rows, 'name'))->toBeTrue()
			->and($rows)->toBe([]);
	});
});
