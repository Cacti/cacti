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
 * tests/tools/plugin-harness/patch-coverage.php, the changed-line coverage
 * gate of the reusable plugin test workflow (#9106), run against a throwaway
 * Git repository the way a plugin job runs it.
 */

const PLUGIN_PATCH_COVERAGE_SCRIPT = __DIR__ . '/../../tools/plugin-harness/patch-coverage.php';

/**
 * @param list<string> $command
 *
 * @return array{status: int, stdout: string, stderr: string}
 */
function plugin_patch_coverage_exec(array $command, string $cwd) : array {
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);

	if (!is_resource($process)) {
		throw new RuntimeException('Cannot start ' . $command[0]);
	}

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return ['status' => proc_close($process), 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

/** @param array<string, string> $files */
function plugin_patch_coverage_commit(string $repo, array $files, string $message) : void {
	foreach ($files as $path => $contents) {
		if (!is_dir(dirname($repo . '/' . $path))) {
			mkdir(dirname($repo . '/' . $path), 0700, true);
		}

		file_put_contents($repo . '/' . $path, $contents);
	}

	foreach ([['add', '--all'], ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', $message]] as $args) {
		$run = plugin_patch_coverage_exec(array_merge(['git'], $args), $repo);

		if ($run['status'] !== 0) {
			throw new RuntimeException($run['stderr']);
		}
	}
}

/**
 * Writes a Clover report with one entry per file: line number => hit count.
 *
 * @param array<string, array<int, int>> $files
 */
function plugin_patch_coverage_clover(string $path, string $prefix, array $files) : void {
	$xml = "<?xml version=\"1.0\"?>\n<coverage><project>\n";

	foreach ($files as $file => $lines) {
		$xml .= '<file name="' . htmlspecialchars($prefix . $file) . "\">\n<line num=\"1\" type=\"method\" name=\"f\" count=\"1\"/>\n";

		foreach ($lines as $num => $count) {
			$xml .= '<line num="' . $num . '" type="stmt" count="' . $count . "\"/>\n";
		}

		$xml .= "</file>\n";
	}

	file_put_contents($path, $xml . "</project></coverage>\n");
}

function plugin_patch_coverage_remove(string $path) : void {
	if (is_dir($path) && !is_link($path)) {
		foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
			plugin_patch_coverage_remove($path . '/' . $entry);
		}

		rmdir($path);
	} elseif (file_exists($path) || is_link($path)) {
		unlink($path);
	}
}

describe('the plugin patch coverage gate', function () {
	beforeEach(function () {
		$this->repo = sys_get_temp_dir() . '/cacti-patch-coverage-' . bin2hex(random_bytes(6));
		mkdir($this->repo, 0700);

		$init = plugin_patch_coverage_exec(['git', 'init', '-q', '-b', 'develop'], $this->repo);

		if ($init['status'] !== 0) {
			// Known only after running the command above.
			$this->markTestSkipped('git is not available');
		}

		plugin_patch_coverage_commit($this->repo, [
			'setup.php'          => "<?php\n\$a = 1;\n\$b = 2;\n",
			'app/functions.php'  => "<?php\n\$c = 3;\n",
		], 'base');

		// Changes setup.php lines 3 and 4, adds functions.php and changes app/functions.php line 3.
		// app/ sorts before functions.php, so a first or last match would both be wrong once.
		plugin_patch_coverage_commit($this->repo, [
			'setup.php'               => "<?php\n\$a = 1;\n\$b = 20;\n\$d = 4;\n",
			'functions.php'           => "<?php\n\$e = 5;\n",
			'app/functions.php'       => "<?php\n\$c = 3;\n\$f = 6;\n",
			'tests/SetupTest.php'     => "<?php\n\$t = 1;\n",
			'README.md'               => "changed\n",
		], 'change');

		$this->clover = $this->repo . '/coverage/clover.xml';
		mkdir(dirname($this->clover));

		$this->gate = fn (string $minimum, string ...$unmeasured) => plugin_patch_coverage_exec(
			array_merge([PHP_BINARY, PLUGIN_PATCH_COVERAGE_SCRIPT, $this->clover, 'HEAD~1', $minimum], $unmeasured),
			$this->repo
		);
	});

	afterEach(function () {
		plugin_patch_coverage_remove($this->repo);
	});

	it('passes when every changed statement is covered', function () {
		plugin_patch_coverage_clover($this->clover, '/ci/cacti/plugins/demo/', [
			'setup.php'              => [2 => 0, 3 => 1, 4 => 2],
			'functions.php'          => [2 => 1],
			'app/functions.php'      => [2 => 0, 3 => 1],
		]);

		$run = ($this->gate)('100');

		expect($run['stdout'])->toBe("Patch coverage: 100.00% (4/4 lines)\n");
		expect($run['status'])->toBe(0);
	});

	it('fails below the minimum and lists the uncovered changed lines', function () {
		plugin_patch_coverage_clover($this->clover, '/ci/cacti/plugins/demo/', [
			'setup.php'              => [3 => 1, 4 => 0],
			'functions.php'          => [2 => 1],
			'app/functions.php'      => [3 => 0],
		]);

		$run = ($this->gate)('75');

		expect($run['status'])->toBe(1);
		expect($run['stdout'])->toContain("Patch coverage: 50.00% (2/4 lines)\nUncovered changed lines:\n  setup.php:4\n  app/functions.php:3\n");
		expect($run['stdout'])->toContain('FAIL: patch coverage 50.00% is below the 75.00% minimum');
		expect(($this->gate)('50')['status'])->toBe(0);
	});

	it('attributes a report entry to the longest matching changed path', function () {
		// Only app/functions.php is in the report; it must not count as functions.php.
		plugin_patch_coverage_clover($this->clover, '/ci/cacti/plugins/demo/', [
			'setup.php'              => [3 => 1, 4 => 1],
			'app/functions.php'      => [3 => 1],
		]);

		$run = ($this->gate)('100');

		expect($run['status'])->toBe(1);
		expect($run['stdout'])->toContain("Changed production files absent from the coverage report:\n  functions.php\n");
		expect($run['stdout'])->toContain('FAIL: changed production file is not in the coverage report and not listed as unmeasured: functions.php');
	});

	it('accepts an unmeasured changed file only when it is listed', function () {
		plugin_patch_coverage_clover($this->clover, '/ci/cacti/plugins/demo/', [
			'setup.php' => [3 => 1, 4 => 1],
		]);

		expect(($this->gate)('100', 'functions.php')['status'])->toBe(1);

		$run = ($this->gate)('100', 'functions.php', 'app/functions.php');

		expect($run['stdout'])->toContain('Patch coverage: 100.00% (2/2 lines)');
		expect($run['status'])->toBe(0);
	});

	it('does not pass on a missing or unreadable report', function () {
		$missing = ($this->gate)('100');

		file_put_contents($this->clover, 'not xml');
		$broken = ($this->gate)('100');

		expect($missing['status'])->toBe(2);
		expect($missing['stderr'])->toContain('Cannot read the coverage report');
		expect($broken['status'])->toBe(2);
	});

	it('rejects a bad minimum or base ref', function (string $minimum, string $base) {
		plugin_patch_coverage_clover($this->clover, '', ['setup.php' => [3 => 1, 4 => 1]]);

		$run = plugin_patch_coverage_exec([PHP_BINARY, PLUGIN_PATCH_COVERAGE_SCRIPT, $this->clover, $base, $minimum], $this->repo);

		expect($run['status'])->toBe(2);
	})->with([
		'not a number'  => ['all', 'HEAD~1'],
		'above 100'     => ['101', 'HEAD~1'],
		'unknown ref'   => ['100', 'no-such-ref'],
		'option as ref' => ['100', '--output=/dev/null'],
	]);
});
