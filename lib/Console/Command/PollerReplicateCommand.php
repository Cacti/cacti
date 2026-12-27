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
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/poller_replicate.php (poller:replicate).
 */
final class PollerReplicateCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti Poller Full Sync Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'poller:replicate',
			Text::__('Synchronize Remote Data Collectors from the main poller.'),
			'poller_replicate',
			[
				new Setting('poller', Text::__('Remote poller ID, or 0 for all enabled remote pollers.'), 'ID', '0', ['P', 'p']),
				new Setting('class', Text::__('Replication class: all, data, auth or settings.'), 'CLASS', 'all', ['C', 'c']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		$class     = (string) $in->setting('class');
		$poller_id = filter_var($in->setting('poller'), FILTER_VALIDATE_INT);

		if (!preg_match('/^(all|data|auth|settings)$/', $class)) {
			$out->fail("The class $class is NOT valid!");

			return 1;
		}

		// 0 means every remote poller, so a mistyped id must not become one
		if ($poller_id === false) {
			$out->fail('The poller specified must be a number, or 0 for all enabled remote pollers!');

			return 1;
		}

		if ($poller_id < 0) {
			$out->fail('The poller needs to be greater than 0!');

			return 1;
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/poller.php';

		if (POLLER_ID > 1) {
			$out->fail('This utility is designed for the main Data Collector only');

			return 1;
		}

		ini_set('memory_limit', '-1');
		ini_set('max_execution_time', '900');

		$pollers = $poller_id === 0
			? db_fetch_assoc('SELECT id FROM poller WHERE id > 1 AND disabled = ""')
			: db_fetch_assoc_prepared('SELECT id FROM poller WHERE id != 1 AND id = ? AND disabled = ""', [$poller_id]);

		if (!is_array($pollers) || !cacti_sizeof($pollers)) {
			$out->fail("The poller specified $poller_id is either disabled, or does not exist!");

			return 1;
		}

		if (!register_process_start('psync', "POLLER:$poller_id", 0, 900)) {
			cacti_log('WARNING: Another Sync Operations is already running', true, 'POLLER');

			return 0;
		}

		try {
			$failed = 0;

			foreach ($pollers as $poller) {
				// only a full sync answers a request, 'go' tells it from a new one that is made while the sync runs
				if ($class == 'all') {
					db_execute_prepared('UPDATE poller
						SET requires_sync = "go"
						WHERE id = ?
						AND requires_sync = "on"',
						[$poller['id']]);
				}

				if (replicate_out($poller['id'], $class)) {
					if ($class == 'all') {
						db_execute_prepared('UPDATE poller
							SET last_sync = NOW(), requires_sync = IF(requires_sync = "go", "", requires_sync)
							WHERE id = ?',
							[$poller['id']]);
					}

					cacti_log('STATS: Poller ID ' . $poller['id'] . ' fully Replicated', false, 'POLLER');
				} else {
					if ($class == 'all') {
						db_execute_prepared('UPDATE poller
							SET requires_sync = "on"
							WHERE id = ?
							AND requires_sync = "go"',
							[$poller['id']]);
					}

					cacti_log('WARNING: Poller ID ' . $poller['id'] . ' was not Replicated', true, 'POLLER');

					$failed++;
				}
			}
		} finally {
			unregister_process('psync', "POLLER:$poller_id", 0);
		}

		return $failed > 0 ? 1 : 0;
	}
}
