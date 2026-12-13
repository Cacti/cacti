<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/**
 * Read legacy scripts' boolean flags in argument order. Keep -v for version
 * and ignore an attached =value, as the original flag-only scripts did.
 *
 * @param string[] $arguments Arguments after the script name
 * @param string[] $allowed   Additional accepted flag spellings
 *
 * @return array<string, true> Flags present, with -d normalized to --debug
 */
function cacti_cli_flags(array $arguments, array $allowed, callable $help, callable $version) : array {
	$flags = [];

	foreach ($arguments as $argument) {
		$flag = explode('=', $argument, 2)[0];

		switch ($flag) {
			case '-d':
			case '--debug':
				$flags['--debug'] = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				$version();

				exit(0);
			case '--help':
			case '-H':
			case '-h':
				$help();

				exit(0);
			default:
				if (!in_array($flag, $allowed, true)) {
					print 'ERROR: Invalid Parameter ' . $argument . PHP_EOL . PHP_EOL;
					$help();

					exit(1);
				}

				$flags[$flag] = true;
		}
	}

	return $flags;
}
