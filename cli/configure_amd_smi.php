#!/usr/bin/env php
<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/amd_smi.php';

$options = [];

foreach (array_slice($_SERVER['argv'],1) as $argument) {
	if (!preg_match('/^--(host-id|binary|node|schema|max-devices|timeout-ms)=(.+)$/D',$argument,$match)) {
		if (in_array($argument, ['--version', '-V', '-v'], true)) {
			print 'Cacti AMD-SMI Configuration Utility, Version ' . get_cacti_cli_version() . ', ' . COPYRIGHT_YEARS . PHP_EOL;
			exit(0);
		}

		if (in_array($argument, ['--help', '-H', '-h'], true)) {
			print "Configure read-only AMD-SMI on this collector node only.\nUsage: configure_amd_smi.php --host-id=ID --binary=/absolute/amd-smi --node=LOCAL_HOSTNAME --schema=rocm-7.1.0 [--max-devices=8] [--timeout-ms=750]\nRemove: configure_amd_smi.php --host-id=ID --remove\n";
			exit(0);
		}

		if ($argument === '--remove' && !isset($options['remove'])) {
			$options['remove'] = true;

			continue;
		}
		fwrite(STDERR,"Invalid or repeated option. Use --help.\n");
		exit(1);
	}

	if (isset($options[$match[1]])) {
		fwrite(STDERR,"Repeated option.\n");
		exit(1);
	}
	$options[$match[1]] = $match[2];
}
$id = $options['host-id'] ?? '';

if (!preg_match('/^[1-9][0-9]{0,9}$/D',$id) || (float)$id > 2147483647) {
	fwrite(STDERR,"A valid --host-id is required.\n");
	exit(1);
}
$poller_id = cacti_exporter_poller_id();

if ($poller_id < 1) {
	fwrite(STDERR, "Collector identity is unavailable.\n");
	exit(1);
}
$host = db_fetch_row_prepared('SELECT hostname,poller_id FROM host WHERE id = ?',[(int)$id]);

if (!is_array($host) || !$host || (int)$host['poller_id'] !== $poller_id) {
	fwrite(STDERR,"Device must belong to this collector.\n");
	exit(1);
}
$key = 'path_amd_smi_' . $id;

if (isset($options['remove'])) {
	if (count($options) !== 2) {
		fwrite(STDERR,"--remove accepts only --host-id.\n");
		exit(1);
	}

	if (!cacti_exporter_write_setting($key, null)) {
		fwrite(STDERR,"AMD-SMI configuration removal failed.\n");
		exit(1);
	}
	print "AMD-SMI configuration removed; existing graphs will become unknown after the resident cache expires.\n";
	exit(0);
}
$binary  = $options['binary'] ?? '';
$maximum = $options['max-devices'] ?? '8';
$timeout = $options['timeout-ms'] ?? '750';

if (!str_starts_with($binary,'/') || !preg_match('/^[1-8]$/D',$maximum) || !preg_match('/^[1-7][0-9]{2}$/D',$timeout)) {
	fwrite(STDERR,"Invalid executable path, device limit, or command timeout.\n");
	exit(1);
}
$config = ['binary'=>realpath($binary), 'node'=>$options['node'] ?? '', 'schema'=>$options['schema'] ?? '', 'max_devices'=>(int)$maximum, 'timeout_ms'=>(int)$timeout];

if (!amd_smi_validate_config($config) || $host['hostname'] !== $config['node']) {
	fwrite(STDERR,"Device hostname and --node must exactly match this machine's hostname; use an absolute executable and the supported schema.\n");
	exit(1);
}
$encoded = cacti_exporter_serialize_config($config);

if ($encoded === null || !cacti_exporter_write_setting($key, $encoded)) {
	fwrite(STDERR,"AMD-SMI configuration save was not confirmed.\n");
	exit(1);
}
print "AMD-SMI local provider configured. Run its data query to discover accessible metrics.\n";
