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
	$this->created = [];
});

afterEach(function () : void {
	foreach (array_reverse($this->created) as $directory) {
		if (is_dir($directory)) {
			rmdir($directory);
		}
	}
});

function install_rmdir_probe_name() : string {
	return 'cacti-rmdir-' . bin2hex(random_bytes(6));
}

describe('install_rmdir', function () : void {
	it('removes an empty folder below the Cacti base given as an absolute path', function () : void {
		$directory = CACTI_PATH_BASE . '/cache/' . install_rmdir_probe_name();
		mkdir($directory, 0700);
		$this->created[] = $directory;

		install_rmdir($directory);

		expect($directory)->not->toBeDirectory();
	});

	it('resolves a relative path against the Cacti base', function () : void {
		$name      = install_rmdir_probe_name();
		$directory = CACTI_PATH_BASE . '/cache/' . $name;
		mkdir($directory, 0700);
		$this->created[] = $directory;

		install_rmdir('cache/' . $name);

		expect($directory)->not->toBeDirectory();
	});

	it('leaves a folder outside the Cacti base alone', function () : void {
		$directory = sys_get_temp_dir() . '/' . install_rmdir_probe_name();
		mkdir($directory, 0700);
		$this->created[] = $directory;

		install_rmdir($directory);

		expect($directory)->toBeDirectory();
	});

	it('does not follow dot-dot segments out of the Cacti base', function () : void {
		$directory = sys_get_temp_dir() . '/' . install_rmdir_probe_name();
		mkdir($directory, 0700);
		$this->created[] = $directory;

		// a relative path that climbs out of the base and into the temp folder
		$climb = str_repeat('../', substr_count(CACTI_PATH_BASE, '/')) . ltrim($directory, '/');
		install_rmdir($climb);

		expect($directory)->toBeDirectory();
	});

	it('never removes the Cacti base itself', function () : void {
		install_rmdir(CACTI_PATH_BASE);

		expect(CACTI_PATH_BASE)->toBeDirectory();
	});

	it('ignores a path that does not exist', function () : void {
		$missing = 'cache/' . install_rmdir_probe_name();

		expect(fn () => install_rmdir($missing))->not->toThrow(Throwable::class);
	});
});
