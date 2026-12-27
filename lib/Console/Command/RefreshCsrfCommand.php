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
use Cacti\Console\Text;

/**
 * Native replacement for cli/refresh_csrf.php (security:refresh-csrf).
 */
final class RefreshCsrfCommand implements Command {
	public function __construct(private readonly string $root = '') {
	}

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'security:refresh-csrf',
			Text::__('Display CSRF secret deprecation notice.'),
			aliases: ['refresh_csrf'],
			parameters: [
				new Flag('version', Text::__('Show the command version.'), ['V', 'v']),
			]
		);
	}

	#[\Override]
	public function handle(Invocation $in, CommandConsole $out): int {
		if ($in->flag('version')) {
			$out->result('Cacti Refresh CSRF Secret Utility, Version ' . $this->readVersion());

			return 0;
		}

		$out->result(implode("\n", [
			'NOTE: CSRF tokens are now session-bound and are not derived from a shared secret,',
			'      so rotating the secret no longer invalidates anything.',
			'      This file is retained only to validate tokens issued before the upgrade',
			'      and will be removed in a future release.',
		]));

		return 0;
	}

	private function readVersion(): string {
		if (function_exists('get_cacti_cli_version')) {
			return (string) get_cacti_cli_version();
		}

		$path    = ($this->root !== '' ? $this->root : dirname(__DIR__, 3)) . '/include/cacti_version';
		$version = @file_get_contents($path);

		return $version === false ? 'unknown' : trim($version);
	}
}
