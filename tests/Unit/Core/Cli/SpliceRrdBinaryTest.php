<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * splice_rrd runs the RRDtool binary through a shell four times. Its path must reach the shell as
 * one word, whatever it contains, for the version check and both dumps as well as the restore.
 */

/**
 * @return array{0: int, 1: string} The exit status and the output of the script
 */
function splice_rrd_run(string ...$arguments) : array {
	exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 3) . '/Fixtures/Core/Cli/SpliceRrdBinary.php', ...$arguments])) . ' 2>&1', $output, $status);

	return [$status, implode("\n", $output)];
}

/** A dump with one Data Source and one value per row. */
function splice_rrd_xml(array $rows) : string {
	$xml = "<rrd>\n<version> 0003 </version>\n<step> 300 </step>\n<lastupdate> 1700000900 </lastupdate>\n<ds>\n<name> value </name>\n<type> GAUGE </type>\n<minimal_heartbeat> 600 </minimal_heartbeat>\n<min> 0 </min>\n<max> NaN </max>\n<last_ds> U </last_ds>\n<value> 0 </value>\n<unknown_sec> 0 </unknown_sec>\n</ds>\n"
		. "<rra>\n<cf> AVERAGE </cf>\n<pdp_per_row> 1 </pdp_per_row>\n<params>\n<xff> 0.5 </xff>\n</params>\n<cdp_prep>\n<ds>\n<primary_value> 0 </primary_value>\n<secondary_value> 0 </secondary_value>\n<value> NaN </value>\n<unknown_datapoints> 0 </unknown_datapoints>\n</ds>\n</cdp_prep>\n<database>\n";

	foreach ($rows as $time => $value) {
		$xml .= "\t\t\t<!-- 2023-11-14 22:13:20 UTC / $time --> <row><v> $value </v></row>\n";
	}

	return $xml . "</database>\n</rra>\n</rrd>\n";
}

beforeEach(function () : void {
	$this->directory = realpath(sys_get_temp_dir()) . '/cacti-splice-' . bin2hex(random_bytes(8));
	mkdir($this->directory, 0700);

	$this->place = function (string $folder, ?string $target = null) : string {
		mkdir($this->directory . '/' . $folder, 0700);
		$binary = $this->directory . '/' . $folder . '/rrdtool';

		if ($target !== null) {
			symlink($target, $binary);

			return $binary;
		}

		// stands in for RRDtool, with the dump itself as the RRDfile
		file_put_contents($binary, "#!/bin/sh\ncase \"\$1\" in\n'') echo 'RRDtool 1.7.2  Copyright by Tobias Oetiker' ;;\ndump) cat \"\$2\" ;;\nrestore) cp \"\$4\" \"\$5\" ;;\nesac\n");
		chmod($binary, 0700);

		return $binary;
	};
});

afterEach(function () : void {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($files as $file) {
		$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}

	rmdir($this->directory);
});

test('the RRDfiles are spliced with RRDtool in any folder', function (string $folder) : void {
	$binary = ($this->place)($folder);
	file_put_contents($this->directory . '/old.rrd', splice_rrd_xml([1700000100 => '4.2', 1700000400 => '4.3', 1700000700 => '4.4']));
	file_put_contents($this->directory . '/new.rrd', splice_rrd_xml([1700000100 => 'NaN', 1700000400 => 'NaN', 1700000700 => '9.9']));

	[$status, $output] = splice_rrd_run($binary, $this->directory . '/old.rrd', $this->directory . '/new.rrd', $this->directory . '/final.rrd');

	expect($output)->toContain('NOTE: Using RRDtool Version 1.7.2')
		->toContain('Restored Correctly')
		->not->toContain('FATAL')
		->and($status)->toBe(0)
		->and(file_get_contents($this->directory . '/final.rrd'))->toContain('<v> 4.2 </v>', '<v> 4.3 </v>', '<v> 9.9 </v>')
		->and(file_exists($this->directory . '/marker'))->toBeFalse();
})->with([
	'a plain name'           => 'rrdtool',
	'a space'                => 'rrd tool',
	'a quote'                => "rrd's",
	'a shell command'        => 'a;touch marker;b',
	'a variable and a glob'  => '$HOME *',
]);

test('a file RRDtool cannot dump is reported by name', function (string $broken) : void {
	$binary = ($this->place)('rrdtool');
	file_put_contents($this->directory . '/old.rrd', splice_rrd_xml([1700000100 => '4.2']));
	file_put_contents($this->directory . '/new.rrd', splice_rrd_xml([1700000100 => 'NaN']));
	file_put_contents($this->directory . '/' . $broken, '');

	[$status, $output] = splice_rrd_run($binary, $this->directory . '/old.rrd', $this->directory . '/new.rrd', $this->directory . '/final.rrd');

	expect($status)->not->toBe(0)
		->and($output)->toContain("FATAL: RRDtool Command Failed on '" . $this->directory . '/' . $broken . "'")
		->and(file_exists($this->directory . '/final.rrd'))->toBeFalse();
})->with(['old.rrd', 'new.rrd']);

test('a missing RRDtool is reported before any file is written', function () : void {
	touch($this->directory . '/old.rrd');
	touch($this->directory . '/new.rrd');
	symlink('/bin/true', $this->directory . '/silent');

	[$status, $output] = splice_rrd_run($this->directory . '/silent', $this->directory . '/old.rrd', $this->directory . '/new.rrd', $this->directory . '/final.rrd');

	expect($status)->toBe(1)
		->and($output)->toContain('FATAL: RRDTool not found')
		->and(file_exists($this->directory . '/final.rrd'))->toBeFalse();
});

test('RRDfiles are spliced with the installed RRDtool through a path with a space', function () : void {
	$rrdtool = trim((string) shell_exec('command -v rrdtool'));
	$binary  = ($this->place)('rrd tool', $rrdtool);

	foreach (['old' => [1, 6], 'new' => [7, 9]] as $name => [$from, $to]) {
		$updates = implode(' ', array_map(static fn (int $i) : string => (1700000100 + $i * 300) . ':' . $i, range($from, $to)));
		$file    = escapeshellarg($this->directory . '/' . $name . '.rrd');
		exec(escapeshellarg($rrdtool) . " create $file --start 1700000100 --step 300 DS:value:GAUGE:600:0:U RRA:AVERAGE:0.5:1:20 && " . escapeshellarg($rrdtool) . " update $file $updates", $output, $status);
		expect($status)->toBe(0);
	}

	[$status, $output] = splice_rrd_run($binary, $this->directory . '/old.rrd', $this->directory . '/new.rrd', $this->directory . '/final.rrd');
	exec(escapeshellarg($rrdtool) . ' fetch ' . escapeshellarg($this->directory . '/final.rrd') . ' AVERAGE -s 1700000400 -e 1700002500', $fetched);

	// sample 2 comes from the old RRDfile and sample 9 from the new one
	expect($output)->toContain('Restored Correctly')
		->and($status)->toBe(0)
		->and(implode("\n", $fetched))->toMatch('/^1700000700: 2\.0/m')
		->toMatch('/^1700002800: 9\.0/m');
})->skip(trim((string) shell_exec('command -v rrdtool')) === '', 'RRDtool is not installed.');
