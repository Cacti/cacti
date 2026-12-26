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
 * The utilities that add, delete and clone an RRA edit a dumped RRD as XML.
 * Each edit must touch exactly the RRA the caller named and nothing else.
 */

namespace RrdXmlRraEditFixture;

use DOMDocument;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

beforeAll(function () : void {
	foreach (['rrd_append_value', 'rrd_delete_rra', 'rrd_copy_rra'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', $function, __NAMESPACE__);
	}
});

/** An RRD dump reduced to the elements the edits read: RRAs of (cf, pdp, xff, rows). */
function dump(array $rras, int $ds_count = 2) : DOMDocument {
	$xml = '<rrd>';

	foreach ($rras as [$cf, $pdp, $xff, $rows]) {
		$xml .= "<rra><cf>$cf</cf><pdp_per_row>$pdp</pdp_per_row><params><xff>$xff</xff></params><database>";
		$xml .= str_repeat('<row>' . str_repeat('<v>1</v>', $ds_count) . '</row>', $rows);
		$xml .= '</database></rra>';
	}

	$dom = new DOMDocument();
	$dom->loadXML($xml . '</rrd>');

	return $dom;
}

/** The (cf, pdp_per_row, rows) of every RRA, in document order. */
function shape(DOMDocument $dom) : array {
	$shape = [];

	foreach ($dom->getElementsByTagName('rra') as $rra) {
		$shape[] = [
			$rra->getElementsByTagName('cf')->item(0)->nodeValue,
			$rra->getElementsByTagName('pdp_per_row')->item(0)->nodeValue,
			$rra->getElementsByTagName('row')->length,
		];
	}

	return $shape;
}

describe('rrd_delete_rra', function () : void {
	it('removes only the RRA that matches all four parameters', function (array $param, array $expected) : void {
		$dom = dump([['AVERAGE', 1, '0.5', 3], ['AVERAGE', 6, '0.5', 3], ['MAX', 1, '0.5', 3], ['AVERAGE', 1, '0.5', 4]]);

		ob_start();
		$result = rrd_delete_rra($dom, $param);
		$output = ob_get_clean();

		expect($result)->toBe($dom)
			->and(shape($dom))->toBe($expected)
			->and($output)->not->toBe('');
	})->with([
		'cf, pdp and rows' => [
			['cf' => 'AVERAGE', 'pdp_per_row' => '6', 'xff' => '0.5', 'rows' => 3],
			[['AVERAGE', '1', 3], ['MAX', '1', 3], ['AVERAGE', '1', 4]],
		],
		'rows tell two equal RRAs apart' => [
			['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 4],
			[['AVERAGE', '1', 3], ['AVERAGE', '6', 3], ['MAX', '1', 3]],
		],
		'a numeric xff compares by value' => [
			['cf' => 'MAX', 'pdp_per_row' => '1', 'xff' => '0.50', 'rows' => 3],
			[['AVERAGE', '1', 3], ['AVERAGE', '6', 3], ['AVERAGE', '1', 4]],
		],
	]);

	it('removes one RRA when two are identical', function () : void {
		$dom = dump([['AVERAGE', 1, '0.5', 3], ['AVERAGE', 1, '0.5', 3]]);

		ob_start();
		rrd_delete_rra($dom, ['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 3]);
		ob_end_clean();

		expect(shape($dom))->toHaveCount(1);
	});

	it('leaves the document alone and prints nothing when no RRA matches', function (array $param) : void {
		$dom    = dump([['AVERAGE', 1, '0.5', 3]]);
		$before = $dom->saveXML();

		ob_start();
		rrd_delete_rra($dom, $param);
		$output = ob_get_clean();

		expect($dom->saveXML())->toBe($before)
			->and($output)->toBe('');
	})->with([
		'other cf'   => [['cf' => 'MIN', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 3]],
		'other pdp'  => [['cf' => 'AVERAGE', 'pdp_per_row' => '2', 'xff' => '0.5', 'rows' => 3]],
		'other xff'  => [['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.1', 'rows' => 3]],
		'other rows' => [['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 2]],
	]);

	it('returns a value that is not a DOMDocument unchanged', function () : void {
		$object = new \stdClass();

		expect(rrd_delete_rra($object, ['cf' => 'AVERAGE']))->toBe($object);
	});
});

describe('rrd_copy_rra', function () : void {
	it('appends a copy of the matching RRA with the new consolidation function', function () : void {
		$dom = dump([['AVERAGE', 1, '0.5', 3], ['AVERAGE', 6, '0.5', 2]]);

		ob_start();
		rrd_copy_rra($dom, 'MAX', ['cf' => 'AVERAGE', 'pdp_per_row' => '6', 'xff' => '0.5', 'rows' => 2]);
		$output = ob_get_clean();

		expect(shape($dom))->toBe([['AVERAGE', '1', 3], ['AVERAGE', '6', 2], ['MAX', '6', 2]])
			->and($output)->toContain('MAX');
	});

	it('keeps the source RRA unchanged', function () : void {
		$dom = dump([['AVERAGE', 1, '0.5', 3]]);

		ob_start();
		rrd_copy_rra($dom, 'MIN', ['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 3]);
		ob_end_clean();

		expect($dom->getElementsByTagName('cf')->item(0)->nodeValue)->toBe('AVERAGE');
	});

	it('copies once even when several RRAs match', function () : void {
		$dom = dump([['AVERAGE', 1, '0.5', 3], ['AVERAGE', 1, '0.5', 3]]);

		ob_start();
		rrd_copy_rra($dom, 'LAST', ['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 3]);
		ob_end_clean();

		expect(shape($dom))->toHaveCount(3);
	});

	it('adds nothing when no RRA matches', function () : void {
		$dom = dump([['AVERAGE', 1, '0.5', 3]]);

		ob_start();
		rrd_copy_rra($dom, 'MAX', ['cf' => 'AVERAGE', 'pdp_per_row' => '1', 'xff' => '0.5', 'rows' => 9]);
		ob_end_clean();

		expect(shape($dom))->toBe([['AVERAGE', '1', 3]]);
	});
});

describe('rrd_append_value', function () : void {
	it('appends one NaN value to every row of every RRA', function () : void {
		$dom = dump([['AVERAGE', 1, '0.5', 3], ['MAX', 6, '0.5', 2]]);

		rrd_append_value($dom);

		$rows = $dom->getElementsByTagName('row');

		expect($rows)->toHaveCount(5);

		foreach ($rows as $row) {
			$values = $row->getElementsByTagName('v');

			expect($values)->toHaveCount(3)
				->and(trim($values->item(2)->nodeValue))->toBe('NaN')
				->and(trim($values->item(0)->nodeValue))->toBe('1');
		}
	});

	it('does nothing to a document without rows', function () : void {
		$dom = dump([]);
		$xml = $dom->saveXML();

		rrd_append_value($dom);

		expect($dom->saveXML())->toBe($xml);
	});

	it('returns a value that is not a DOMDocument unchanged', function () : void {
		$object = new \stdClass();

		expect(rrd_append_value($object))->toBe($object);
	});
});
