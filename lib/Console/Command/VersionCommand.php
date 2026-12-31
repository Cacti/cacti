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
 * Native replacement for cli/version.php (system:version).
 */
final class VersionCommand implements Command {
	/** @var (\Closure(): array{cli: string, copyright: string, version: string, full: string, text: string, text_full: string, db_version: string, install_needed: bool, text_false: string, text_true: string})|null */
	private readonly ?\Closure $runtime_info;

	/**
	 * @param (\Closure(): array{cli: string, copyright: string, version: string, full: string, text: string, text_full: string, db_version: string, install_needed: bool, text_false: string, text_true: string})|null $runtime_info
	 */
	public function __construct(
		private readonly string $root = '',
		?callable $runtime_info = null,
	) {
		$this->runtime_info = $runtime_info === null ? null : \Closure::fromCallable($runtime_info);
	}

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'system:version',
			Text::__('Display Cacti version and upgrade diagnostics.'),
			aliases: ['version'],
			parameters: [
				new Flag('dev', Text::__('Show development upgrade version (generated).'), ['d']),
				new Flag('quiet', Text::__('No headers.'), ['q']),
				new Flag('debug', Text::__('Show debug testing and matrix.')),
				new Flag('version', Text::__('Show the command version.'), ['V', 'v']),
			]
		);
	}

	#[\Override]
	public function handle(Invocation $in, CommandConsole $out): int {
		$info = $this->loadRuntimeInfo();

		if ($in->flag('version')) {
			$out->result(sprintf('Cacti Version Utility, Version %s, %s', $info['cli'], $info['copyright']));

			return 0;
		}

		if ($in->flag('debug')) {
			$lines   = [];
			$lines[] = sprintf('Cacti Version Utility, Version %s, %s', $info['cli'], $info['copyright']);
			$tests   = [
				'CACTI_VERSION'          => $info['version'],
				'CACTI_VERSION_FULL'     => $info['full'],
				'get_cacti_db_version()' => $info['db_version'],
				'is_install_needed()'    => $info['install_needed'] ? '1' : '',
			];

			foreach ($tests as $name => $value) {
				$rel     = function_exists('is_cacti_release') ? (string) is_cacti_release($value) : '';
				$dev     = function_exists('is_cacti_develop') ? (string) is_cacti_develop($value) : '';
				$lines[] = sprintf('%35s = (Rel %1s, Dev %1s) %s', $name, $rel, $dev, $value);
			}

			$lines[] = '';
			$lines[] = sprintf('%35s = %s', 'CACTI_VERSION_TEXT', $info['text']);
			$lines[] = sprintf('%35s = %s', 'CACTI_VERSION_TEXT_FULL', $info['text_full']);
			$lines[] = sprintf('%35s = %s', 'CACTI_VERSION_TEXT_CLI', defined('CACTI_VERSION_TEXT_CLI') ? CACTI_VERSION_TEXT_CLI : '');
			$lines[] = sprintf('%35s = %s', 'get_cacti_version_text(false)', $info['text_false']);
			$lines[] = sprintf('%35s = %s', 'get_cacti_version_text(true)', $info['text_true']);

			$out->result(implode("\n", [...$lines, '', ...$this->upgradeMatrix()]));

			return 0;
		}

		if ($in->flag('dev')) {
			$out->result($info['version'] . '.99.' . time());

			return 0;
		}

		if ($in->flag('quiet')) {
			$out->result($info['full']);

			return 0;
		}

		$db_formatted = function_exists('format_cacti_version') ? (string) format_cacti_version($info['db_version']) : $info['db_version'];
		$out->result(implode("\n", [
			sprintf('Cacti Version Utility, Version %s, %s', $info['cli'], $info['copyright']),
			'',
			'Full: ' . $info['text_full'],
			'Code: ' . $info['full'],
			'Data: ' . $db_formatted,
			'Dev.: ' . $info['version'] . '.99.' . time(),
		]));

		return 0;
	}

	/**
	 * Show which of some known versions the comparison code would upgrade.
	 *
	 * @return list<string>
	 */
	private function upgradeMatrix(): array {
		$versions = [
			'Fresh'       => 'new_install',
			'1.3 Dev 328' => '1.3.0.99.1553092328.12f20874',
			'0.8.8h'      => '0.8.8h',
		];
		$lines  = [];
		$matrix = ['  ' . implode(' ', range('a', chr(ord('a') + count($versions) - 1))) . ' '];

		foreach ($versions as $from => $version) {
			$formatted = format_cacti_version($version);
			$row       = chr(ord('a') + count($matrix) - 1);
			$lines[]   = sprintf(
				'%15s (Rel %1s, Dev %1s) => %s (%s)',
				$from,
				(string) is_cacti_release($formatted),
				(string) is_cacti_develop($formatted),
				$formatted,
				(string) version_to_bits($formatted, false)
			);

			foreach ($versions as $to => $target) {
				$upgrade = cacti_version_compare($formatted, $target, '<');
				$row .= $upgrade ? ' +' : ' .';
				$lines[] = sprintf('  =>  %15s = %-15s (%20s)', $to, $upgrade ? 'Upgrade' : 'Not Required', (string) version_to_bits($target, false));
			}
			$lines[]  = '';
			$matrix[] = $row . ' ' . $from;
		}

		return [...$lines, ...$matrix];
	}

	/**
	 * @return array{cli: string, copyright: string, version: string, full: string, text: string, text_full: string, db_version: string, install_needed: bool, text_false: string, text_true: string}
	 */
	private function loadRuntimeInfo(): array {
		if ($this->runtime_info !== null) {
			return ($this->runtime_info)();
		}

		$root = $this->root !== '' ? $this->root : dirname(__DIR__, 3);

		if (!defined('CACTI_VERSION')) {
			CactiBootstrap::bootCli($root);
		}

		return [
			'cli'            => (string) get_cacti_cli_version(),
			'copyright'      => (string) COPYRIGHT_YEARS,
			'version'        => (string) CACTI_VERSION,
			'full'           => (string) CACTI_VERSION_FULL,
			'text'           => (string) CACTI_VERSION_TEXT,
			'text_full'      => (string) CACTI_VERSION_TEXT_FULL,
			'db_version'     => (string) get_cacti_db_version(),
			'install_needed' => (bool) is_install_needed(),
			'text_false'     => (string) get_cacti_version_text(false),
			'text_true'      => (string) get_cacti_version_text(true),
		];
	}
}
