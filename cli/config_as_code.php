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

const CONFIG_AS_CODE_USAGE = "usage: config_as_code.php --action=export --id=ID [--type=TYPE] [--no-deps] [--include-secrets]\n" .
	"       config_as_code.php --action=diff --id=ID --file=PATH [--type=TYPE] [--no-deps] [--include-secrets]\n" .
	"       config_as_code.php --action=import --file=PATH [--dry-run|--apply] [--profile-id=ID]\n" .
	"The format is JSON (--format=json).\n" .
	"Values that look like secrets, such as SNMP communities and passwords, are left out unless --include-secrets is given.\n" .
	"They are found by field name and pattern, so check an exported file before you share it.\n";

$action         = 'export';
$type           = 'graph_template';
$id             = 0;
$format         = 'json';
$followDeps     = true;
$includeSecrets = false;
$dryRun         = true;
$profileId      = null;

// not $file: cli_check.php runs global_settings.php in this scope, which uses that name
$configFile = '';

// the options are read before cli_check.php so --help and bad options need no database
foreach (getopt('hHvV', ['action:', 'type:', 'id:', 'format:', 'file:', 'no-deps', 'include-secrets', 'apply', 'dry-run', 'profile-id:', 'help', 'version']) as $arg => $val) {
	// getopt() returns a list for a repeated option; refuse it rather than pick one
	if (is_array($val)) {
		fwrite(STDERR, sprintf("ERROR: Option --%s was given more than once.\n", $arg) . CONFIG_AS_CODE_USAGE);

		exit(1);
	}

	switch ($arg) {
		case 'v':
		case 'V':
		case 'version':
			print 'Cacti Config as Code Utility, Version ' . preg_replace(['/\.-1$/D', '/^(\d+\.\d+\.\d+)\.(\d+)$/D'], [' - Dev', '$1 - Beta $2'], trim((string) file_get_contents(__DIR__ . '/../include/cacti_version'))) . PHP_EOL;

			exit(0);
		case 'h':
		case 'H':
		case 'help':
			print CONFIG_AS_CODE_USAGE;

			exit(0);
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
			$configFile = is_string($val) ? $val : $configFile;

			break;
		case 'no-deps':
			$followDeps = false;

			break;
		case 'include-secrets':
			$includeSecrets = true;

			break;
		case 'apply':
			$dryRun = false;

			break;
		case 'dry-run':
			$dryRun = true;

			break;
		case 'profile-id':
			$profileId = is_scalar($val) ? (int) $val : 0;

			break;
	}
}

if (strtolower(trim($format)) !== 'json') {
	fwrite(STDERR, sprintf("ERROR: Unsupported config-as-code format '%s'; only json is supported.\n", $format));

	exit(1);
}

require(__DIR__ . '/../include/cli_check.php');
require_once(CACTI_PATH_LIBRARY . '/config_as_code.php');

global $remote_db_cnn_id;

/** @param list<string> $names */
function config_as_code_warn(string $message, array $names) : void {
	fwrite(STDERR, "WARNING: $message\n  " . implode("\n  ", $names) . "\n");
}

$omitted = [];
$methods = [];

try {
	// a collector holds only a copy of the templates, so use the main database
	if (POLLER_ID > 1) {
		if (!is_object($remote_db_cnn_id)) {
			throw new RuntimeException('The main Cacti database cannot be reached from this collector.');
		}

		db_switch_remote_to_main();
	}

	if ($action === 'export') {
		if ($id <= 0) {
			throw new InvalidArgumentException('--id must be a positive integer for export.');
		}

		$json = config_as_code_export_template($type, $id, $followDeps, $includeSecrets, $omitted);
		print $json;

		if (!$includeSecrets) {
			config_as_code_mask_input_strings(config_as_code_decode($json), $methods);
		}

		if ($omitted !== []) {
			config_as_code_warn(sprintf('values that look like secrets were left out (%d); use --include-secrets to export them.', count($omitted)), $omitted);
		}

		if ($methods !== []) {
			config_as_code_warn('the file contains what looks like a secret in these data input methods. It is part of the command, so it was not removed.', $methods);
		}

		if ($omitted !== [] || $methods !== []) {
			fwrite(STDERR, "Secrets are found by field name and pattern, so check the file before you share it.\n");
		}

		exit(0);
	}

	if ($configFile === '' || !is_file($configFile)) {
		throw new InvalidArgumentException('--file must point to an existing JSON file.');
	}

	$content = (string) file_get_contents($configFile);

	if ($action === 'diff') {
		if ($id <= 0) {
			throw new InvalidArgumentException('--id must be a positive integer for diff.');
		}

		$current   = config_as_code_export_template($type, $id, $followDeps, $includeSecrets, $omitted);
		$candidate = config_as_code_decode($content);

		// the file may hold secrets too, and must not differ only because this system's are left out
		if (!$includeSecrets) {
			$current   = config_as_code_encode(config_as_code_mask_input_strings(config_as_code_decode($current), $methods));
			$candidate = config_as_code_remove_secrets($candidate, $omittedInFile);
			$candidate = config_as_code_mask_input_strings($candidate, $methodsInFile);
			$omitted   = array_values(array_unique([...$omitted, ...$omittedInFile, ...$methods, ...$methodsInFile]));

			if ($omitted !== []) {
				config_as_code_warn(sprintf('values that look like secrets were left out of the comparison (%d); use --include-secrets to compare them.', count($omitted)), $omitted);
			}
		}

		print config_as_code_diff($current, config_as_code_encode($candidate));
		exit(0);
	}

	if ($action === 'import') {
		$usedProfile = config_as_code_profile_id($profileId ?? 0);

		if ($profileId !== null && $usedProfile !== $profileId) {
			fwrite(STDERR, sprintf("WARNING: Data Source Profile ID %d not found. Using the system default, ID %d.\n", $profileId, $usedProfile));
		}

		$res = config_as_code_import($content, $dryRun, $usedProfile);

		if ($res['empty'] !== []) {
			config_as_code_warn(sprintf('the file has no value for these fields and this system stores none, so they %s empty (%d).', $dryRun ? 'would be' : 'are', count($res['empty'])), $res['empty']);
		}

		if ($res['kept'] !== []) {
			config_as_code_warn(sprintf('the file has no value for these fields, so this system %s its own, which may differ (%d).', $dryRun ? 'would keep' : 'kept', count($res['kept'])), $res['kept']);
		}

		print json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
		exit($res['ok'] ? 0 : 1);
	}

	throw new InvalidArgumentException(sprintf("Unknown action '%s'.", $action));
} catch (Throwable $e) {
	fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
	exit(1);
}
