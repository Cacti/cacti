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
 * Requests Cacti sends to the RRDtool Proxy Server must match what the proxy
 * accepts: argument lists are quoted like local commands, and local font file
 * paths are not sent because the proxy cannot read them and rejects paths in
 * graph options.
 */

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

beforeEach(function () {
	global $config, $encryption;

	$this->savedOptions    = $config['config_options_array'];
	$this->savedOs         = $config['cacti_server_os'] ?? null;
	$this->savedRraPath    = $config['rra_path'] ?? null;
	$this->savedEncryption = $encryption;

	/* the proxy runs on Unix and decodes Unix shell quoting */
	$config['cacti_server_os'] = 'unix';
	$config['rra_path']        = '/var/lib/cacti/rra';
});

afterEach(function () {
	global $config, $encryption;

	$config['config_options_array'] = $this->savedOptions;
	$encryption                     = $this->savedEncryption;

	foreach (array('cacti_server_os' => $this->savedOs, 'rra_path' => $this->savedRraPath) as $key => $value) {
		if ($value === null) {
			unset($config[$key]);
		} else {
			$config[$key] = $value;
		}
	}
});

test('an argument list is quoted before it is sent to the proxy', function () {
	global $encryption;

	/* without encryption the request reaches the socket as plain text */
	$encryption = false;
	$sockets    = array();

	expect(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets))->toBeTrue();

	socket_write($sockets[1], "OK u:0.00\n_EOT_\r\n");

	$result  = __rrd_proxy_execute(array('fetch', 'sub dir/a.rrd', 'LAST'), false, RRDTOOL_OUTPUT_BOOLEAN, array($sockets[0], 'unused'));
	$request = socket_read($sockets[1], 4096, PHP_BINARY_READ);

	socket_close($sockets[0]);
	socket_close($sockets[1]);

	expect($result)->toBeTrue()
		->and($request)->toBe("fetch 'sub dir/a.rrd' 'LAST'_EOT_\r\n");
});

test('a local font file path is not sent when RRD storage is on the proxy', function () {
	global $config;

	$themefonts = array(
		'title'  => array('font' => '/usr/share/fonts/dejavu/DejaVuSans.ttf', 'size' => 10),
		'legend' => array('font' => 'DejaVu Sans Mono', 'size' => 8),
	);

	$config['config_options_array']['font_method']      = 1;
	$config['config_options_array']['storage_location'] = 1;

	expect(rrdtool_function_set_font('title', '', $themefonts))->toBe('--font TITLE:10:' . RRD_NL)
		->and(rrdtool_function_set_font('legend', '', $themefonts))->toBe("--font LEGEND:8:'DejaVu Sans Mono'" . RRD_NL);

	$config['config_options_array']['storage_location'] = 0;

	expect(rrdtool_function_set_font('title', '', $themefonts))->toBe("--font TITLE:10:'/usr/share/fonts/dejavu/DejaVuSans.ttf'" . RRD_NL);
});

test('a graph forced to render locally keeps its font file path under proxy storage', function () {
	global $config;

	$themefonts = array('title' => array('font' => '/usr/share/fonts/dejavu/DejaVuSans.ttf', 'size' => 10));
	$saved      = $config['force_storage_location_local'] ?? null;

	$config['config_options_array']['font_method']      = 1;
	$config['config_options_array']['storage_location'] = 1;
	$config['force_storage_location_local']             = true;

	$font = rrdtool_function_set_font('title', '', $themefonts);

	if ($saved === null) {
		unset($config['force_storage_location_local']);
	} else {
		$config['force_storage_location_local'] = $saved;
	}

	expect($font)->toBe("--font TITLE:10:'/usr/share/fonts/dejavu/DejaVuSans.ttf'" . RRD_NL);
});
