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
use Cacti\Console\Spec\Flag;
use Cacti\Console\Text;

/**
 * Native replacement for cli/poller_output_empty.php (poller:clear-empty-output).
 */
final class PollerOutputEmptyCommand implements Command {
	/** @var (\Closure(): int)|null */
	private readonly ?\Closure $processor;

	/**
	 * @param (\Closure(): int)|null $processor optional callback returning processed RRD count
	 */
	public function __construct(
		private readonly string $root = '',
		?callable $processor = null,
	) {
		$this->processor = $processor === null ? null : \Closure::fromCallable($processor);
	}

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'poller:clear-empty-output',
			Text::__('Process remaining entries in the poller_output table.'),
			aliases: ['poller_output_empty'],
			parameters: [
				new Flag('version', Text::__('Show the command version.'), ['V', 'v']),
			]
		);
	}

	#[\Override]
	public function handle(Invocation $in, CommandConsole $out): int {
		$root = $this->root !== '' ? $this->root : dirname(__DIR__, 3);

		if ($in->flag('version')) {
			$out->result(sprintf('Cacti Process Poller Output Utility, Version %s, %s', $this->readVersion($root), $this->readCopyright()));

			return 0;
		}

		if ($this->processor !== null) {
			$rrds_processed = ($this->processor)();
			$out->result("There were $rrds_processed RRD updates made this pass");

			return 0;
		}

		$this->bootCacti($root);

		$rrdtool_pipe   = rrd_init();
		$rrds_processed = 0;

		while (db_fetch_cell('SELECT COUNT(*) FROM poller_output') > 0) {
			$rrds_processed += (int) process_poller_output($rrdtool_pipe);
		}

		$out->result("There were $rrds_processed RRD updates made this pass");
		rrd_close($rrdtool_pipe);

		return 0;
	}

	private function bootCacti(string $root): void {
		CactiBootstrap::bootCli($root);

		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/dsstats.php';
		require_once CACTI_PATH_LIBRARY . '/dsdebug.php';
		require_once CACTI_PATH_LIBRARY . '/boost.php';
		require_once CACTI_PATH_LIBRARY . '/rrd.php';
	}

	private function readVersion(string $root): string {
		if (function_exists('get_cacti_cli_version')) {
			return (string) get_cacti_cli_version();
		}

		$version = @file_get_contents($root . '/include/cacti_version');

		return $version === false ? 'unknown' : trim($version);
	}

	private function readCopyright(): string {
		return defined('COPYRIGHT_YEARS') ? (string) COPYRIGHT_YEARS : 'Copyright (C) 2004-2026 The Cacti Group';
	}
}
