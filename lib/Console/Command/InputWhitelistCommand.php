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

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Help;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Text;

/**
 * Native replacement for cli/input_whitelist.php (security:input-whitelist).
 */
final class InputWhitelistCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti Data Input Whitelist Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'security:input-whitelist',
			Text::__('Audit or update the Data Input whitelist file.'),
			'input_whitelist',
			[
				new Flag('audit', Text::__('Audit but do not update the whitelist file.'), ['A']),
				new Flag('update', Text::__('Update the whitelist file with latest information.'), ['U']),
				new Flag('push', Text::__('Push out Data Input Methods when input strings change.'), ['P']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		$this->bootCacti($root);

		if (POLLER_ID > 1) {
			$out->fail('This utility is designed for the main Data Collector only');

			return 1;
		}

		global $config;

		if (!isset($config['input_whitelist'])) {
			$out->line('NOTICE: Data Input Whitelist file not defined in config.php.');

			return 0;
		}

		$whitelist = (string) $config['input_whitelist'];

		if ($in->flag('audit')) {
			if (!file_exists($whitelist)) {
				$out->fail("Data Input Whitelist file '$whitelist' does not exist.  Please run with the '--update' option.");

				return 1;
			}

			$contents = @file_get_contents($whitelist);
			$input    = $contents === false ? null : json_decode($contents, true);

			// an audit with nothing to check must not read as a pass
			if (!is_array($input) || $input === []) {
				$out->fail("Data Input Whitelist file '$whitelist' could not be read or is empty.  Please run with the '--update' option.");

				return 1;
			}

			$items  = count($input);
			$totals = 0;
			$out->line('Data Input Methods Whitelist Verification' . PHP_EOL);
			$out->line(str_repeat('-', 108));

			foreach ($input as $hash => $input_string) {
				$aud = verify_data_input((string) $hash, (string) $input_string);

				// an entry whose method was removed has no row to describe it
				$label = 'ID: ' . ($aud['id'] ?? 'unknown') . ', Name: ' . ($aud['name'] ?? "unknown ($hash)");

				if (!empty($aud['status'])) {
					$out->line($label . ', Status: Success');
				} else {
					$out->line($label . ', Status: Failed');
					$totals++;
				}

				$out->line(str_repeat('-', 108));
				$out->line('Command:   ' . ($aud['input_string'] ?? '') . PHP_EOL . 'Whitelist: ' . $input_string);
				$out->line(str_repeat('-', 108) . PHP_EOL);
			}

			if ($totals > 0) {
				$out->fail("$totals audits failed out of a total of $items Data Input Methods");

				return 1;
			}

			$out->result("SUCCESS: Audits successful for total of $items Data Input Methods");

			return 0;
		}

		if ($in->flag('update')) {
			if (!is_writable(dirname($whitelist))) {
				$out->fail("Data Input whitelist file '$whitelist' not writeable.");

				return 1;
			}

			$input_db = db_fetch_assoc('SELECT id, name, hash, input_string FROM data_input WHERE input_string != ""');
			$input_ws = file_exists($whitelist) ? json_decode((string) file_get_contents($whitelist), true) : [];

			if (!is_array($input_ws)) {
				$input_ws = [];
			}

			if (!is_array($input_db) || $input_db === []) {
				$out->fail('No Data Input records found.');

				return 1;
			}

			$input  = [];
			$pushes = [];
			$push   = $in->flag('push');

			foreach ($input_db as $value) {
				if ($push && isset($input_ws[$value['hash']]) && $value['input_string'] !== $input_ws[$value['hash']]) {
					$pushes[$value['id']] = $value['name'];
				}

				$input[$value['hash']] = $value['input_string'];
			}

			try {
				$filesystem = new \CactiFilesystem();
				$filesystem->writeFile($whitelist, (string) json_encode($input));
			} catch (\RuntimeException) {
				$out->fail("Data Input Whitelist file '$whitelist' could not be updated.");

				return 1;
			}

			$out->result("SUCCESS: Data Input Whitelist file '$whitelist' successfully updated.");

			foreach ($pushes as $data_input_method => $name) {
				$out->line("NOTE: Pushing Out Data Input Method: $name ($data_input_method)");
				push_out_data_input_method($data_input_method);
			}

			return 0;
		}

		$out->result(implode("\n", Help::command('cacti', $this->spec())));

		return 0;
	}

	private function bootCacti(string $root): void {
		CactiBootstrap::bootCli($root);

		require_once CACTI_PATH_LIBRARY . '/CactiFilesystem.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';
	}
}
