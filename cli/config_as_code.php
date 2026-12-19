#!/usr/bin/env php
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
 */

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
	print "usage: config_as_code.php --action=export|diff|import [--type=TYPE --id=ID] [--format=yaml|json] [--file=PATH] [--no-deps] [--dry-run|--apply]\n";
	exit(0);
}

require(__DIR__ . '/../include/cli_check.php');
require_once(CACTI_PATH_LIBRARY . '/config_as_code.php');

$action     = 'export';
$type       = 'graph_template';
$id         = 0;
$format     = 'yaml';
$file       = '';
$followDeps = true;
$dryRun     = true;
$profileId  = 1;

foreach (getopt('', ['action:', 'type:', 'id:', 'format:', 'file:', 'no-deps', 'apply', 'dry-run', 'profile-id:', 'help']) as $arg => $val) {
	switch ($arg) {
		case 'action':
			$action = is_string($val) ? $val : $action;

			break;
		case 'type':
			$type = is_string($val) ? $val : $type;

			break;
		case 'id':
			$id = is_scalar($val) ? (int) $val : 0;

			break;
		case 'format':
			$format = is_string($val) ? $val : $format;

			break;
		case 'file':
			$file = is_string($val) ? $val : $file;

			break;
		case 'no-deps':
			$followDeps = false;

			break;
		case 'apply':
			$dryRun = false;

			break;
		case 'dry-run':
			$dryRun = true;

			break;
		case 'profile-id':
			$profileId = is_scalar($val) ? (int) $val : 1;

			break;
		case 'help':
			print "usage: config_as_code.php --action=export|diff|import [--type=TYPE --id=ID] [--format=yaml|json] [--file=PATH] [--no-deps] [--dry-run|--apply]\n";
			exit(0);
	}
}

try {
	if ($action === 'export') {
		if ($id <= 0) {
			throw new InvalidArgumentException('--id must be a positive integer for export.');
		}

		print config_as_code_export_template($type, $id, $followDeps, $format);
		exit(0);
	}

	if ($file === '' || !is_file($file)) {
		throw new InvalidArgumentException('--file must point to an existing YAML or JSON file.');
	}

	$content = (string) file_get_contents($file);

	if ($action === 'diff') {
		if ($id <= 0) {
			throw new InvalidArgumentException('--id must be a positive integer for diff.');
		}

		$current   = config_as_code_export_template($type, $id, $followDeps, $format);
		$candidate = config_as_code_encode(config_as_code_decode($content, 'auto'), $format);
		print config_as_code_diff($current, $candidate);
		exit(0);
	}

	if ($action === 'import') {
		$res = config_as_code_import($content, 'auto', $dryRun, $profileId);
		print json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
		exit($res['ok'] ? 0 : 1);
	}

	throw new InvalidArgumentException(sprintf("Unknown action '%s'.", $action));
} catch (Throwable $e) {
	fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
	exit(1);
}
