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

/*
 * Give the real runner a private test tree. A stand-in for the Pest binary
 * returns each file's chosen status so this exercises PHP's actual process
 * handling without recursively launching the unit suite.
 */
it('reports the outcome of isolated Pest workers', function (array $codes, int $expected, string $message) {
	$root = sys_get_temp_dir() . '/cacti-pest-' . bin2hex(random_bytes(8));
	mkdir($root, 0700);

	try {
		mkdir($root . '/Unit');
		mkdir($root . '/tools');
		mkdir($root . '/vendor/bin', 0700, true);
		copy(dirname(__DIR__, 3) . '/tools/run_pest_parallel.php', $root . '/tools/run_pest_parallel.php');
		file_put_contents($root . '/vendor/bin/pest', '<?php exit((int) file_get_contents(end($argv)));');

		foreach ($codes as $i => $code) {
			file_put_contents($root . "/Unit/Worker{$i}Test.php", (string) $code);
		}

		$process = proc_open(
			[PHP_BINARY, $root . '/tools/run_pest_parallel.php', '--suite=Unit', '--jobs=2'],
			[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
			$pipes
		);
		expect($process)->toBeResource();

		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);

		expect(proc_close($process))->toBe($expected)
			->and($output)->toContain($message);
	} finally {
		$entries = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);

		foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
			if ($entry->isDir()) {
				rmdir($entry->getPathname());
			} else {
				unlink($entry->getPathname());
			}
		}

		rmdir($root);
	}
})->with([
	'all pass'       => [[0, 0], 0, '2 passed, 0 failed'],
	'one fails'      => [[0, 7], 1, 'Worker1Test.php (exit 7)'],
	'no files found' => [[], 1, 'No test files'],
]);
