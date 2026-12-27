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

use Cacti\Console\Output\Progress;
use Cacti\Console\Output\Table;

mutates(Table::class, Progress::class);

describe('tables', function (): void {
	it('aligns columns two spaces apart under a dashed rule, numbers to the right', function (): void {
		expect(Table::render(['Id', 'Device Template'], [[1, 'Cisco Router'], ['12', 'Generic SNMP Device'], [3.5, 'x']]))->toBe([
			'Id   Device Template',
			'---  -------------------',
			'  1  Cisco Router',
			' 12  Generic SNMP Device',
			'3.5  x',
		]);
	});

	it('keeps a column left-aligned when any value is not a number or all are empty', function (): void {
		expect(Table::render(['A', 'B', 'C'], [['1', '', 'x'], ['22', '', '7'], ['', '', '']]))->toBe([
			'A   B  C',
			'--  -  -',
			' 1     x',
			'22     7',
			'',
		]);
	});

	it('measures wide characters by their terminal columns', function (): void {
		expect(Table::render(['Name', 'N'], [['日本', 'a']]))->toBe([
			'Name  N',
			'----  -',
			'日本  a',
		]);
	});

	it('cleans the headings too', function (): void {
		expect(Table::render(["A\e"], [['1']]))->toBe(["A\u{FFFD}", '--', ' 1']);
	});

	it('cleans values and puts line breaks and tabs on one line', function (): void {
		expect(Table::render(['V'], [["a\nb\r\nc\td\e"], [null], [true]]))->toBe([
			'V',
			'--------',
			"a b c d\u{FFFD}",
			'',
			'1',
		]);
	});

	it('pads short rows and widens for rows longer than the heading', function (): void {
		expect(Table::render(['A'], [['x', 'y'], ['z']]))->toBe([
			'A',
			'-  -',
			'x  y',
			'z',
		]);
	});

	it('leaves out the heading and rule when there are no headings', function (): void {
		expect(Table::render([], [['name', 'summary'], ['n', 's']]))->toBe(['name  summary', 'n     s'])
			->and(Table::render([], [['', 'x']]))->toBe(['  x'])
			->and(Table::render([], []))->toBe([])
			->and(Table::render(['Only'], []))->toBe(['Only', '----']);
	});

	it('makes the headings bold when asked', function (): void {
		expect(Table::render(['A', 'B'], [['1', '2']], true))->toBe(["\e[1mA  B\e[0m", '-  -', '1  2']);
	});

	it('reads rows from any iterable, by position', function (): void {
		$rows = (static function (): Generator {
			yield ['id' => 4, 'name' => 'four'];
		})();

		expect(Table::render(['Id', 'Name'], $rows))->toBe(['Id  Name', '--  ----', ' 4  four']);
	});
});

/**
 * @return array{Progress, \Closure(): string}
 */
function console_progress(?int $total, bool $redraw): array {
	$written = '';
	$write   = static function (string $text) use (&$written): void {
		$written .= $text;
	};

	return [new Progress($write, 'Rebuild', $total, $redraw), static function () use (&$written): string {
		$seen    = $written;
		$written = '';

		return $seen;
	}];
}

describe('progress', function (): void {
	it('writes a line into a log each time another tenth is done, and at the end', function (): void {
		[$progress, $read] = console_progress(20, false);

		$progress->add();
		$first = $read();
		$progress->add();
		$second = $read();
		$progress->add(3);
		$third = $read();
		$progress->reach(20);
		$fourth = $read();
		$progress->complete();

		expect($first)->toBe('')
			->and($second)->toBe("Rebuild: 2 of 20 (10%)\n")
			->and($third)->toBe("Rebuild: 5 of 20 (25%)\n")
			->and($fourth)->toBe("Rebuild: 20 of 20 (100%)\n")
			->and($read())->toBe('')
			->and($progress->count())->toBe(20);
	});

	it('waits for a whole tenth before writing into a log, and rounds the percentage down', function (): void {
		[$progress, $read] = console_progress(300, false);

		$progress->reach(29);
		$below = $read();
		$progress->reach(200);

		expect($below)->toBe('')
			->and($read())->toBe("Rebuild: 200 of 300 (66%)\n");
	});

	it('writes the final count into a log when the last tenth was not reached', function (): void {
		$written  = '';
		$progress = new Progress(static function (string $text) use (&$written): void {
			$written .= $text;
		}, 'Rebuild', 100, false);

		$progress->add(95);
		$progress->add(3);
		$progress->complete();

		expect($written)->toBe("Rebuild: 95 of 100 (95%)\nRebuild: 98 of 100 (98%)\n");
	});

	it('writes only the final count of a job of unknown size into a log', function (): void {
		[$progress, $read] = console_progress(null, false);

		$progress->add(5);
		$progress->add(100);
		$during = $read();
		$progress->complete();

		expect($during)->toBe('')
			->and($read())->toBe("Rebuild: 105\n");
	});

	it('rewrites one line on a terminal when the count changes, and ends it on finish', function (): void {
		[$progress, $read] = console_progress(4, true);

		$progress->add();
		$progress->add(0);
		$progress->add();
		$during = $read();
		$progress->complete();
		$progress->complete();
		$progress->add();

		expect($during)->toBe("\rRebuild: 1 of 4 (25%)\e[K\rRebuild: 2 of 4 (50%)\e[K")
			->and($read())->toBe("\n")
			->and($progress->count())->toBe(2);
	});

	it('draws the count once on a terminal when finished before any work', function (): void {
		[$progress, $read] = console_progress(null, true);

		$progress->complete();

		expect($read())->toBe("\rRebuild: 0\e[K\n");
	});

	it('caps the percentage at 100, treats an empty job as done and never counts below zero', function (): void {
		[$over, $readOver]   = console_progress(2, true);
		[$empty, $readEmpty] = console_progress(0, true);
		[$back, $readBack]   = console_progress(10, true);

		$over->reach(5);
		$empty->complete();
		$back->reach(-3);

		expect($readOver())->toBe("\rRebuild: 5 of 2 (100%)\e[K")
			->and($readEmpty())->toBe("\rRebuild: 0 of 0 (100%)\e[K\n")
			->and($readBack())->toBe("\rRebuild: 0 of 10 (0%)\e[K")
			->and($back->count())->toBe(0);
	});

	it('ends lines with the line end it was given', function (): void {
		$written  = '';
		$progress = new Progress(static function (string $text) use (&$written): void {
			$written .= $text;
		}, 'Job', 1, false, "\r\n");
		$progress->add();

		expect($written)->toBe("Job: 1 of 1 (100%)\r\n");
	});
});
