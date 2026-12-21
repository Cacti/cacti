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

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Text;

/**
 * Native replacement for cli/fetch_plugins.php (plugin:fetch).
 */
final class FetchPluginsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Fetch Latest Plugins Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'plugin:fetch',
			Text::__('Fetch the latest official plugins from the Cacti GitHub organization.'),
			'fetch_plugins',
			[
				CommandOptions::debug(),
				new Flag('force', Text::__('Force running even if another fetch process is registered.'), ['f']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/plugins.php';

		ini_set('max_execution_time', '0');
		ini_set('memory_limit', '-1');

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		$debug = $in->flag('debug');
		$force = $in->flag('force');

		$fstart = microtime(true);

		if (!$force) {
			if (!register_process_start('pfetch', 'master', 0, 900)) {
				$out->warn('WARNING: Another plugin fetch process is running');

				return 0;
			}
		} elseif ($debug) {
			$out->line('DEBUG: Fetch Process is being forced');
		}

		if ($debug) {
			$out->line('DEBUG: About to fetch Cacti Plugins from GitHub');
		}

		plugin_fetch_latest_plugins(null, static function (string $message) use ($debug, $out): void {
			if ($debug) {
				$out->line('DEBUG: ' . trim($message));
			}
		});

		if (!$force) {
			unregister_process('pfetch', 'master', 0);
		}

		$fend = microtime(true);

		if ($debug) {
			$out->line(sprintf('DEBUG: Fetch Process has Completed in %0.2f seconds', $fend - $fstart));
		}

		return 0;
	}
}
