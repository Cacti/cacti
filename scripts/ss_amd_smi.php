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

global $config;

if (!isset($called_by_script_server)) {
	require_once __DIR__ . '/../include/cli_check.php';
}
require_once __DIR__ . '/../lib/amd_smi.php';

if (!isset($called_by_script_server)) {
	array_shift($_SERVER['argv']);
	$_SERVER['argv'][0] = isset($_SERVER['argv'][0]) && ctype_digit($_SERVER['argv'][0]) ? (int)$_SERVER['argv'][0] : 0;
	print ss_amd_smi(...$_SERVER['argv']);
}

/** UUID-selected local collection; neither a URL nor an executable comes from graph arguments. */
function ss_amd_smi(int $host_id = 0,string $cmd = 'index',string $field = '',string $index = '',?callable $reader = null):mixed {
	$profile = amd_smi_profile();

	if ($reader === null) {
		static $snapshots = null;
		$snapshots ??= new CactiAmdSmiSnapshots(static fn (int $id):?array =>amd_smi_configuration($id,cacti_exporter_poller_id()),'amd_smi_run');
		$reader = static fn (int $id,string $provider):array =>$snapshots->read($id,$cmd === 'get' ? $index : '',isset($profile['fields'][$field]));
	}

	return cacti_exporter_query($host_id,'amd_smi',$cmd,$field,$index,$reader,['amd_smi'=>$profile]);
}
