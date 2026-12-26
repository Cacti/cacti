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

namespace Cacti\Console\Command;

use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/md5sum.php (integrity:md5).
 */
final class Md5SumCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti md5sum Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'integrity:md5',
			Text::__('Create or verify MD5 checksums of a Cacti installation.'),
			aliases: ['md5sum'],
			parameters: [
				new Setting('basedir', Text::__('Base directory to search from.'), 'DIR', '', ['b']),
				new Flag('create', Text::__('Create an MD5 checksum file instead of verifying.'), ['c']),
				new Flag('confirm', Text::__('Overwrite an existing checksum file when creating.')),
				new Flag('debug', Text::__('Log additional output to aid in diagnosing issues.'), ['d']),
				new Flag('quiet', Text::__('Return only the exit status.'), ['q']),
				new Flag('show', Text::__('Show both stored and computed hashes on mismatch.'), ['s']),
				new Flag('show-hash', Text::__('Alias for --show.')),
				CommandOptions::version(),
				new Positional('filename', Text::__('Checksum file path (defaults to .md5sum in basedir).'), required: false),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		require_once $root . '/lib/CactiFilesystem.php';

		if (!class_exists(\CactiMd5FileFinder::class, false)) {
			require_once $root . '/lib/CactiMd5FileFinder.php';
		}

		$base_input = trim((string) $in->setting('basedir'));
		$base_dir   = $base_input !== '' ? $base_input : $root;
		$base_dir   = rtrim($base_dir, '/');
		$resolved   = realpath($base_dir);

		if ($resolved === false || !file_exists($resolved . '/include/config.php.dist')) {
			$out->fail(sprintf("Path '%s' is not a Cacti root folder", $resolved === false ? $base_dir : $resolved));

			return 2;
		}

		$filename = $in->positional('filename');
		$md5_file = ($filename !== null && $filename !== '') ? $filename : ($resolved . '/.md5sum');
		$create   = $in->flag('create');
		$confirm  = $in->flag('confirm');
		$quiet    = $in->flag('quiet');
		$debug    = $in->flag('debug');
		$show     = $in->flag('show') || $in->flag('show-hash');

		$ignore_files = [
			'\/\.$',
			'\/\.\.$',
			'/.md5sum$',
			'\.tmp$',
			'\.swp$',
			'\.log$',
			'.git$',
			'.htaccess$',
			'/cache$',
			'/log$',
			'/plugins$',
			'/rra$',
		];
		$ignore_regex         = '~(' . implode('|', array_map(static fn (string $p): string => '(' . $p . ')', $ignore_files)) . ')~';
		$excluded_directories = ['.git', 'cache', 'log', 'plugins', 'rra'];
		$file_finder          = new \CactiMd5FileFinder();
		$debug_callback       = null;

		if (!$quiet && $debug) {
			$out->line("Searching '$resolved' ...");
			$debug_callback = static function (string $message) use ($out): void {
				$out->line($message);
			};
		}

		try {
			$file_array = $file_finder->findHashes($resolved, $ignore_regex, $excluded_directories, $debug_callback);
		} catch (\RuntimeException|\InvalidArgumentException $e) {
			$out->fail($e->getMessage());

			return 6;
		}

		if ($create) {
			$lines = [];

			foreach ($file_array as $file => $md5) {
				$lines[] = "$md5  $file";
			}

			$payload = $lines === [] ? '' : implode(PHP_EOL, $lines) . PHP_EOL;

			if (!$quiet) {
				$out->line('Writing ' . count($file_array) . " entries to $md5_file");
			}

			if (!$confirm && file_exists($md5_file)) {
				$out->fail("MD5 file '$md5_file' exists, but not --confirm to overwrite");

				return 3;
			}

			try {
				$filesystem = new \CactiFilesystem();
				$filesystem->writeFile($md5_file, $payload);
			} catch (\RuntimeException) {
				$out->fail("Failed to write to MD5 file '$md5_file'");

				return 4;
			}

			return 0;
		}

		if (!file_exists($md5_file)) {
			$out->fail("MD5 file '$md5_file' is missing, cannot verify");

			return 5;
		}

		$contents = file_get_contents($md5_file);

		if ($contents === false) {
			$out->fail("Failed to read from MD5 file '$md5_file'");

			return 6;
		}

		$verify_array = [];
		$line_number  = 0;

		foreach (explode("\n", $contents) as $line) {
			$line_number++;

			if ($line === '') {
				continue;
			}

			if (strlen($line) < 34 || $line[32] !== ' ') {
				$out->fail(sprintf("Failed to parse line %d:\n      %s", $line_number, $line));

				return 7;
			}

			$file                = trim(substr($line, 33));
			$verify_array[$file] = substr($line, 0, 32);
		}

		$all_keys = array_unique(array_merge(array_keys($file_array), array_keys($verify_array)));

		foreach ($all_keys as $file) {
			$hash_read = $file_array[$file] ?? sprintf('%32s', 'Missing');
			$hash_file = $verify_array[$file] ?? sprintf('%32s', 'Missing');

			if ($hash_read !== $hash_file) {
				if ($quiet) {
					return 8;
				}

				$out->result("$file: FAILED");

				if ($debug || $show) {
					$out->result("  Read: [$hash_read]");
					$out->result("  File: [$hash_file]");
				}
			}
		}

		return 0;
	}
}
