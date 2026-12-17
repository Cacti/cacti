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

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once CACTI_PATH_BASE . '/install/functions.php';

beforeEach(function () : void {
	$this->environment = ['PATH' => getenv('PATH'), 'PHP_BINDIR' => getenv('PHP_BINDIR')];
	$this->directories = [];
});

afterEach(function () : void {
	foreach ($this->environment as $name => $value) {
		putenv($value === false ? $name : $name . '=' . $value);
	}

	foreach ($this->directories as $directory) {
		array_map('unlink', glob($directory . '/*') ?: []);
		rmdir($directory);
	}
});

describe('find_search_paths', function () : void {
	it('puts the PATH folders before the built-in unix locations', function () : void {
		putenv('PATH=/opt/first:/opt/second');
		putenv('PHP_BINDIR');

		$paths = array_values(find_search_paths('unix'));

		expect(array_slice($paths, 0, 2))->toBe(['/opt/first', '/opt/second'])
			->and($paths)->toContain('/usr/bin', '/usr/local/spine/bin');
	});

	it('puts PHP_BINDIR before the PATH folders', function () : void {
		putenv('PATH=/opt/first');
		putenv('PHP_BINDIR=/opt/php/bin');

		expect(array_values(find_search_paths('unix'))[0])->toBe('/opt/php/bin');
	});

	it('lists a folder once and drops blank entries', function () : void {
		putenv('PATH=/opt/first::/usr/bin:/opt/first:');
		putenv('PHP_BINDIR');

		$paths = array_values(find_search_paths('unix'));

		expect($paths)->not->toContain('')
			->and(array_count_values($paths)['/opt/first'])->toBe(1)
			->and(array_count_values($paths)['/usr/bin'])->toBe(1);
	});

	it('splits a Windows PATH on semicolons and converts its backslashes', function () : void {
		putenv('PATH=C:\\tools\\rrd;D:\\spine');
		putenv('PHP_BINDIR');

		$paths = array_values(find_search_paths('win32'));

		expect(array_slice($paths, 0, 2))->toBe(['C:/tools/rrd', 'D:/spine'])
			->and($paths)->toContain('c:/rrdtool', 'd:/progra~1/spine/bin')
			->and($paths)->not->toContain('/usr/bin');
	});

	it('does not split a unix PATH on semicolons', function () : void {
		putenv('PATH=/opt/a;b');
		putenv('PHP_BINDIR');

		expect(find_search_paths('unix'))->toContain('/opt/a;b');
	});
});

describe('find_best_path', function () : void {
	it('returns the first readable match in search order', function () : void {
		$first  = sys_get_temp_dir() . '/cacti-search-' . bin2hex(random_bytes(6));
		$second = sys_get_temp_dir() . '/cacti-search-' . bin2hex(random_bytes(6));

		foreach ([$first, $second] as $directory) {
			mkdir($directory, 0700);
			file_put_contents($directory . '/cactitool', '#!/bin/sh');
			$this->directories[] = $directory;
		}

		putenv('PHP_BINDIR');
		putenv('PATH=' . $second . ':' . $first);

		expect(find_best_path('cactitool'))->toBe($second . '/cactitool');
	});

	it('skips a folder that lacks the binary and finds it in a later one', function () : void {
		$empty = sys_get_temp_dir() . '/cacti-search-' . bin2hex(random_bytes(6));
		$tool  = sys_get_temp_dir() . '/cacti-search-' . bin2hex(random_bytes(6));

		foreach ([$empty, $tool] as $directory) {
			mkdir($directory, 0700);
			$this->directories[] = $directory;
		}
		file_put_contents($tool . '/cactitool', '#!/bin/sh');

		putenv('PHP_BINDIR');
		putenv('PATH=' . $empty . ':' . $tool);

		expect(find_best_path('cactitool'))->toBe($tool . '/cactitool');
	});

	it('returns an empty string when no folder holds the binary', function () : void {
		putenv('PATH=/nonexistent-cacti-folder');
		putenv('PHP_BINDIR');

		expect(find_best_path('cacti-no-such-binary-' . bin2hex(random_bytes(4))))->toBe('');
	});
});
