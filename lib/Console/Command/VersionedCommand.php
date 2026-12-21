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

use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Parameter;

/** Handle version requests before bootstrapping the installation. */
abstract class VersionedCommand implements Command {
	protected const VERSION_FORMAT   = '%s, %s';
	protected const VERSION_FALLBACK = '1.3.0';

	public function __construct(protected readonly string $root = '') {
	}

	/**
	 * @param list<Parameter>             $parameters
	 * @param string                      $versionFor the setting that receives VALUE of --version=VALUE
	 * @param list<int>                   $stopOn     signals that stop the command
	 * @param array<string, list<string>> $sections   help headings and the options under each
	 * @param list<string>                $notes      help lines after the options
	 */
	final protected static function commandSpec(string $name, string $summary, string $script, array $parameters, string $versionFor = '', array $stopOn = [], array $sections = [], array $notes = []): CommandSpec {
		$parameters[] = CommandOptions::version($versionFor);

		return new CommandSpec($name, $summary, aliases: [$script], parameters: $parameters, stopOn: $stopOn, sections: $sections, notes: $notes);
	}

	#[\Override]
	final public function handle(Invocation $in, CommandConsole $out): int {
		$root = $this->root !== '' ? $this->root : dirname(__DIR__, 3);

		if ($in->flag('version')) {
			$copyright = 'Copyright (C) 2004-' . date('Y') . ' The Cacti Group';
			$out->result(sprintf(static::VERSION_FORMAT, $this->readVersion($root), $copyright));

			return 0;
		}

		return $this->execute($in, $out, $root);
	}

	protected function readVersion(string $root): string {
		return function_exists('get_cacti_cli_version') ? get_cacti_cli_version() : $this->fileVersion($root);
	}

	final protected function fileVersion(string $root): string {
		$version = @file_get_contents($root . '/include/cacti_version');

		return $version === false ? static::VERSION_FALLBACK : trim($version);
	}

	abstract protected function execute(Invocation $in, CommandConsole $out, string $root): int;
}
