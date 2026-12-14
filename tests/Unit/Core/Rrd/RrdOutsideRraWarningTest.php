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
require_once dirname(__DIR__, 4) . '/lib/rrd.php';

/* warns once per folder and process, so every test uses folders of its own */
beforeEach(function () {
	$this->saved = $GLOBALS['config'];
	$this->root  = realpath(sys_get_temp_dir()) . '/cacti-rra-warning-' . uniqid();

	foreach (array('', '/rra', '/rra/1', '/disk2', '/cache') as $folder) {
		mkdir($this->root . $folder, 0700);
	}

	symlink($this->root . '/disk2', $this->root . '/rra/linked');

	$GLOBALS['config']['poller_id']                                    = 1;
	$GLOBALS['config']['rra_path']                                     = $this->root . '/rra';
	$GLOBALS['config']['config_options_array']['storage_location']     = 0;
	$GLOBALS['config']['config_options_array']['realtime_cache_path']  = $this->root . '/cache/';
	$GLOBALS['config']['config_options_array']['log_destination']      = 1;
	$GLOBALS['config']['config_options_array']['log_verbosity']        = 2;
	$GLOBALS['config']['config_options_array']['path_cactilog']        = $this->root . '/cacti.log';
});

afterEach(function () {
	$GLOBALS['config'] = $this->saved;

	foreach (array('/rra/linked', '/rra/2.rrd', '/cacti.log') as $file) {
		if (is_link($this->root . $file) || is_file($this->root . $file)) {
			unlink($this->root . $file);
		}
	}

	foreach (array('/cache', '/disk2', '/rra/1', '/rra', '') as $folder) {
		rmdir($this->root . $folder);
	}
});

test('an RRDfile in the RRA folder raises no warning', function () {
	expect(rrdtool_warn_outside_rra($this->root . '/rra/1.rrd'))->toBeFalse()
		->and(rrdtool_warn_outside_rra($this->root . '/rra/1/1.rrd'))->toBeFalse()
		->and(rrdtool_warn_outside_rra($this->root . '/rra/not-yet/1.rrd'))->toBeFalse();
});

test('a folder outside the RRA folder is reported once', function () {
	expect(rrdtool_warn_outside_rra($this->root . '/disk2/1.rrd'))->toBeTrue()
		->and(rrdtool_warn_outside_rra($this->root . '/disk2/2.rrd'))->toBeFalse()
		->and((string) file_get_contents($this->root . '/cacti.log'))->toContain("'" . $this->root . "/disk2', which is outside the RRA folder");
});

test('a link that leads out of the RRA folder is reported', function () {
	symlink($this->root . '/disk2/2.rrd', $this->root . '/rra/2.rrd');
	touch($this->root . '/disk2/2.rrd');

	try {
		expect(rrdtool_warn_outside_rra($this->root . '/rra/linked/1.rrd'))->toBeTrue()
			->and(rrdtool_warn_outside_rra($this->root . '/rra/1.rrd'))->toBeFalse()
			->and(rrdtool_warn_outside_rra($this->root . '/rra/2.rrd'))->toBeTrue();
	} finally {
		unlink($this->root . '/disk2/2.rrd');
	}
});

test('realtime graph files and proxied files raise no warning', function () {
	expect(rrdtool_warn_outside_rra($this->root . '/cache/user_abc_1.rrd'))->toBeFalse();

	$GLOBALS['config']['config_options_array']['storage_location'] = 1;

	expect(rrdtool_warn_outside_rra($this->root . '/disk2/1.rrd'))->toBeFalse();
});

test('a process without an RRA folder in its configuration raises no warning', function () {
	unset($GLOBALS['config']['rra_path']);

	expect(rrdtool_warn_outside_rra($this->root . '/disk2/1.rrd'))->toBeFalse();
});
