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
 * graph_realtime.php and poller_realtime.php keep real-time RRD files and
 * graphs on the Cacti server even when Storage Location is the RRDtool Proxy
 * Server. Their override must use the $config key lib/rrd.php reads, or every
 * real-time create, update and graph goes to the proxy instead.
 */

require_once CACTI_PATH_LIBRARY . '/rrd.php';

/**
 * Applies the local storage override an entry point sets to $config.
 *
 * @param string $file The entry point, relative to the Cacti root.
 *
 * @return void
 */
function realtime_local_storage_apply_override(string $file) : void {
	global $config;

	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	expect(preg_match('/^\$config\[\'([a-z_]+)\'\]\s*=\s*true;/m', $source, $match))->toBe(1);

	$config[$match[1]] = true;
}

beforeEach(function () {
	global $config;

	$this->realtimeConfig = $config;
	$config[OPTIONS_CLI]  = array_merge($config[OPTIONS_CLI] ?? [], ['font_method' => 1, 'storage_location' => 1]);

	unset($config['local_storage'], $config['force_storage_location_local']);
});

afterEach(function () {
	global $config;

	$config = $this->realtimeConfig;
});

it('keeps real-time graphs local through the override lib/rrd.php reads', function (string $file) {
	$themefonts = ['title' => ['font' => '/usr/share/fonts/dejavu/DejaVuSans.ttf', 'size' => 10]];

	// without the override, proxy storage drops the local font file
	expect(rrdtool_function_set_font('title', '', $themefonts))->toBe('--font TITLE:10:' . RRD_NL);

	realtime_local_storage_apply_override($file);

	expect(rrdtool_function_set_font('title', '', $themefonts))->toBe("--font TITLE:10:'/usr/share/fonts/dejavu/DejaVuSans.ttf'" . RRD_NL);
})->with(['graph_realtime.php', 'poller_realtime.php']);
