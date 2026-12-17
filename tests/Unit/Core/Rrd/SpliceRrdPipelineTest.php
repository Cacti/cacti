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
 * splice_rrd.php dumps two RRDfiles to XML, fills the gaps of the new one from
 * the old one and writes the result back. The script runs on load, so each
 * function is taken from the real source. The steps are chained here the way
 * the script chains them.
 */

namespace SpliceRrdPipelineFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

const FUNCTIONS = ['preProcessXML', 'processXML', 'XMLrip', 'flattenXML', 'getOldRRDValue', 'spliceRRDs', 'recreateXML', 'getMaxValue', 'getAvgValue'];

function debug(string $string) : void {
}

beforeAll(function () : void {
	foreach (FUNCTIONS as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cli/splice_rrd.php', $function, __NAMESPACE__);
	}
});

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('debug', 'use_db');
});

beforeEach(function () : void {
	foreach (['use_db', 'db', 'debug'] as $name) {
		$this->saved[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
	}

	$GLOBALS['use_db'] = false;
	$GLOBALS['debug']  = false;
});

afterEach(function () : void {
	foreach ($this->saved as $name => [$present, $value]) {
		if ($present) {
			$GLOBALS[$name] = $value;
		} else {
			unset($GLOBALS[$name]);
		}
	}
});

/** An RRD dump as `rrdtool dump` prints it: one RRA of two rows, one DS. */
function dump_lines(string $cf = 'AVERAGE', array $rows = [[1700001000, '1.0'], [1700000900, 'NaN']]) : array {
	$lines = [
		'<?xml version="1.0" encoding="utf-8"?>',
		'<!-- Round Robin Database Dump -->',
		'<rrd>',
		'	<version> 0003 </version>',
		'	<step> 100 </step> <!-- Seconds -->',
		'	<lastupdate> 1700001000 </lastupdate> <!-- 1970-01-01 00:16:40 UTC -->',
		'	<ds>',
		'		<name> in </name>',
		'		<type> GAUGE </type>',
		'		<minimal_heartbeat> 200 </minimal_heartbeat>',
		'		<min> 0.0 </min>',
		'		<max> NaN </max>',
		'		<last_ds> 1 </last_ds>',
		'		<value> 0.0 </value>',
		'		<unknown_sec> 0 </unknown_sec>',
		'	</ds>',
		'	<rra>',
		"		<cf> $cf </cf>",
		'		<pdp_per_row> 1 </pdp_per_row> <!-- 100 seconds -->',
		'		<params>',
		'		<xff> 5.0000000000e-01 </xff>',
		'		</params>',
		'		<cdp_prep>',
		'			<ds>',
		'			<primary_value> 1.0 </primary_value>',
		'			<secondary_value> 2.0 </secondary_value>',
		'			<value> NaN </value>',
		'			<unknown_datapoints> 0 </unknown_datapoints>',
		'			</ds>',
		'		</cdp_prep>',
		'		<database>',
	];

	foreach ($rows as [$time, $value]) {
		$lines[] = "			<!-- 1970-01-01 / $time --> <row><v> $value </v></row>";
	}

	return array_merge($lines, ['		</database>', '	</rra>', '</rrd>']);
}

function parse(array $lines) : array {
	$clean = preProcessXML($lines);

	return processXML($clean);
}

describe('preProcessXML', function () : void {
	it('drops blank lines and comments', function () : void {
		$lines = ['', '  <!-- only a comment -->  ', '<step> 100 </step> <!-- Seconds -->', '   <rrd>'];

		expect(preProcessXML($lines))->toBe(['<step> 100 </step>', '<rrd>']);
	});

	it('moves the timestamp of a row comment into the row', function () : void {
		$lines = ['<!-- 1970-01-01 / 1700001000 --> <row><v> 1 </v></row>'];

		expect(preProcessXML($lines)[0])->toBe('<row><date> 1700001000 </date><v> 1 </v></row>');
	});
});

describe('processXML', function () : void {
	it('reads the header of a dump', function () : void {
		$rrd = parse(dump_lines());

		expect($rrd['version'])->toBe('0003')
			->and($rrd['step'])->toBe('100')
			->and($rrd['lastupdate'])->toBe('1700001000')
			->and($rrd['ds'][0])->toBe([
				'name'              => 'in',
				'type'              => 'GAUGE',
				'minimal_heartbeat' => '200',
				'min'               => '0.0',
				'max'               => 'NaN',
				'last_ds'           => '1',
				'value'             => '0.0',
				'unknown_sec'       => '0',
			])
			->and($rrd['dsnames'])->toBe(['in' => 0]);
	});

	it('reads each RRA with its CDP state and rows keyed by time', function () : void {
		$rra = parse(dump_lines())['rra'][0];

		expect($rra['cf'])->toBe('AVERAGE')
			->and($rra['pdp_per_row'])->toBe('1')
			->and($rra['params']['xff'])->toBe('5.0000000000e-01')
			->and($rra['cdp_prep'][0])->toBe(['primary_value' => '1.0', 'secondary_value' => '2.0', 'value' => 'NaN', 'unknown_datapoints' => '0'])
			->and($rra['database'][0])->toBe(['1700001000' => '1.0', '1700000900' => 'NaN']);
	});

	it('numbers several Data Sources and RRAs in document order', function () : void {
		$lines = ['<ds>', '<name> a </name>', '</ds>', '<ds>', '<name> b </name>', '</ds>',
			'<rra>', '<cf> AVERAGE </cf>', '</rra>', '<rra>', '<cf> MAX </cf>', '</rra>'];
		$rrd = processXML($lines);

		expect($rrd['dsnames'])->toBe(['a' => 0, 'b' => 1])
			->and($rrd['ds'][1]['name'])->toBe('b')
			->and($rrd['rra'][1]['cf'])->toBe('MAX');
	});

	it('returns an empty array for no lines', function () : void {
		$lines = [];

		expect(processXML($lines))->toBe([]);
	});
});

describe('flattenXML', function () : void {
	it('orders each series newest first and fills NaN from the older value', function () : void {
		$rrd  = parse(dump_lines('AVERAGE', [[1700000700, '5'], [1700000800, 'NaN'], [1700000900, '7']]));
		$flat = flattenXML($rrd);

		expect($flat[0]['AVERAGE'])->toBe([1700000900 => '7', 1700000800 => '5', 1700000700 => '5'])
			->and($flat['mintime'])->toBe(1700000700);
	});

	it('reports NaN as the oldest time when there is no data', function () : void {
		$rrd = ['rra' => []];

		expect(flattenXML($rrd))->toBe(['mintime' => 'NaN']);
	});
});

describe('getOldRRDValue', function () : void {
	it('returns the value at or before the requested time', function (int $time, string $expected) : void {
		$flat = [0 => ['AVERAGE' => [900 => '9', 800 => '8', 700 => '7']]];

		expect(getOldRRDValue($flat, 0, 'AVERAGE', $time))->toBe($expected);
	})->with([
		'exact newest'    => [900, '9'],
		'between samples' => [850, '8'],
		'oldest'          => [700, '7'],
		'older than all'  => [100, 'NaN'],
		'newer than all'  => [950, 'NaN'],
	]);

	it('returns NaN for a consolidation function the old file lacks', function () : void {
		$flat = [0 => ['AVERAGE' => [900 => '9']]];

		expect(getOldRRDValue($flat, 0, 'MAX', 900))->toBe('NaN');
	});
});

describe('spliceRRDs', function () : void {
	it('fills unknown and zero points of the new file from the old file', function () : void {
		$new  = parse(dump_lines('AVERAGE', [[1700001000, '1.0'], [1700000900, 'NaN'], [1700000800, '0'], [1700000700, 'NaN']]));
		$old  = parse(dump_lines('AVERAGE', [[1700000900, '9'], [1700000800, '8'], [1700000700, '7']]));
		$flat = flattenXML($old);

		spliceRRDs($new, $flat, $old['dsnames']);

		expect($new['rra'][0]['database'][0])->toBe(['1700001000' => '1.0', '1700000900' => '9', '1700000800' => '8', '1700000700' => '7']);
	});

	it('keeps measured values of the new file', function () : void {
		$new  = parse(dump_lines('AVERAGE', [[1700000900, '4']]));
		$old  = parse(dump_lines('AVERAGE', [[1700000900, '9']]));
		$flat = flattenXML($old);

		spliceRRDs($new, $flat, $old['dsnames']);

		expect($new['rra'][0]['database'][0])->toBe(['1700000900' => '4']);
	});

	it('does not invent data older than the old file', function () : void {
		$new  = parse(dump_lines('AVERAGE', [[1700000900, '9'], [1700000100, 'NaN']]));
		$old  = parse(dump_lines('AVERAGE', [[1700000900, '9']]));
		$flat = flattenXML($old);

		spliceRRDs($new, $flat, $old['dsnames']);

		expect($new['rra'][0]['database'][0]['1700000100'])->toBe('NaN');
	});

	it('reports an invalid RRD instead of changing it', function (array $new, array $flat, string $message) : void {
		ob_start();
		$names = [];

		spliceRRDs($new, $flat, $names);
		$output = ob_get_clean();

		expect($output)->toContain($message);
	})->with([
		'empty new file' => [[], ['mintime' => 1], 'One of RRD'],
		'empty old file' => [['rra' => [1]], [], 'One of RRD'],
		'no RRA'         => [['x' => 1], ['mintime' => 1], 'One of RRA'],
	]);
});

describe('recreateXML', function () : void {
	it('writes the header, the Data Source, the RRA and one row per time', function () : void {
		$rrd = parse(dump_lines('AVERAGE', [[1700001000, '1.0'], [1700000900, '2.0']]));
		$dom = new \DOMDocument();
		$dom->loadXML(recreateXML($rrd));

		$text = static fn (string $tag) : string => trim($dom->getElementsByTagName($tag)->item(0)->nodeValue);
		$rows = [];

		foreach ($dom->getElementsByTagName('row') as $row) {
			$rows[] = array_map(static fn ($v) : string => trim($v->nodeValue), iterator_to_array($row->getElementsByTagName('v')));
		}

		expect($text('version'))->toBe('0003')
			->and($text('step'))->toBe('100')
			->and($text('lastupdate'))->toBe('1700001000')
			->and($text('name'))->toBe('in')
			->and($text('cf'))->toBe('AVERAGE')
			->and($text('xff'))->toBe('5.0000000000e-01')
			->and($rows)->toBe([['1.0'], ['2.0']]);
	});

	it('writes a document RRDtool can read as XML', function () : void {
		$dom = new \DOMDocument();

		expect($dom->loadXML(recreateXML(parse(dump_lines()))))->toBeTrue();
	});
});

describe('XMLrip', function () : void {
	it('returns the text between a tag pair', function (string $line, string $expected) : void {
		expect(XMLrip('step', $line))->toBe($expected);
	})->with([
		'padded'   => ['<step> 300 </step>', '300'],
		'tight'    => ['<step>5</step>', '5'],
		'no tag'   => ['  text  ', 'text'],
	]);
});

describe('getMaxValue and getAvgValue', function () : void {
	it('finds the largest value and ignores NaN', function () : void {
		$data = [1 => '3', 2 => 'NaN', 3 => '9.5', 4 => '1'];

		expect(getMaxValue($data))->toBe(9.5);
	});

	it('returns zero for an empty series or one that is all NaN', function (array $data) : void {
		expect(getMaxValue($data))->toBe(0.0);
	})->with(['empty' => [[]], 'NaN' => [['NaN', 'NaN']]]);

	it('averages the values of a series', function () : void {
		$data = [2, 4, 9];

		expect(getAvgValue($data))->toBe(5.0);
	});

	it('returns zero for an empty series', function () : void {
		$data = [];

		expect(getAvgValue($data))->toBe(0.0);
	});
});

afterEach(function () : void {
	$this->restoreGlobals();
});
