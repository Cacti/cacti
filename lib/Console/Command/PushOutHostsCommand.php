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
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/push_out_hosts.php (poller:push-hosts).
 */
final class PushOutHostsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Repopulate poller cache Tool, Version %s %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'poller:push-hosts',
			Text::__('Deprecated wrapper that delegates to poller:rebuild-cache.'),
			'push_out_hosts',
			[
				new Setting('host-id', Text::__('Limit rebuild to a specific host ID or comma-separated IDs.'), 'ID', ''),
				// the options of poller:rebuild-cache, which the script handed on untouched
				new Setting('host-template-id', Text::__('Limit rebuild to a device template ID.'), 'ID', ''),
				new Setting('data-template-id', Text::__('Limit rebuild to a data template ID.'), 'ID', ''),
				new Setting('type', Text::__('Process role: rmaster or child.'), 'TYPE', ''),
				new Setting('threads', Text::__('Number of worker threads.'), 'N', ''),
				new Setting('child', Text::__('Child thread index.'), 'N', ''),
				new Flag('force', Text::__('Force rebuild execution.')),
				new Flag('quiet', Text::__('Suppress non-error output.'), ['q']),
				CommandOptions::debugOutput(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/utility.php';

		cacti_log('WARNING: Deprecated script push_out_hosts.php. Please use rebuild_poller_cache.php.', false, 'PUSHOUT');
		$out->warn('Deprecated script push_out_hosts.php. Please use rebuild_poller_cache.php.');

		return self::rebuildCache(InvocationArgv::toArgv($in), read_config_option('path_php_binary'));
	}

	/** @param list<string> $forwardArgs */
	public static function rebuildCache(array $forwardArgs, mixed $phpBinary): int {
		if (!is_string($phpBinary) || trim($phpBinary) === '') {
			cacti_log('ERROR: Rejected an empty PHP binary.', false, 'SYSTEM');

			return 1;
		}

		if (str_starts_with(trim($phpBinary), '-')) {
			cacti_log('ERROR: Rejected PHP binary starting with dash: ' . $phpBinary, false, 'SYSTEM');

			return 1;
		}

		$args     = array_merge([CACTI_PATH_CLI . '/rebuild_poller_cache.php'], $forwardArgs);
		$command  = cacti_escapeshellarg($phpBinary) . ' ' . implode(' ', array_map('cacti_escapeshellarg', $args));
		$exitCode = 0;

		passthru($command, $exitCode);

		return $exitCode;
	}

	#[\Override]
	protected function readVersion(string $root): string {
		if (defined('CACTI_VERSION')) {
			return (string) CACTI_VERSION;
		}

		return $this->fileVersion($root);
	}
}
