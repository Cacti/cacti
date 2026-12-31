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
 * Native replacement for cli/show_perms.php (permissions:show).
 */
final class ShowPermsCommand implements Command {
	/** @var (\Closure(): array<string, array<string, bool|int>>)|null */
	private readonly ?\Closure $perms_provider;

	/** @var (\Closure(): list<array<int|string, string>>)|null */
	private readonly ?\Closure $grants_provider;

	/**
	 * @param (\Closure(): array<string, array<string, bool|int>>)|null $perms_provider
	 * @param (\Closure(): list<array<int|string, string>>)|null        $grants_provider
	 */
	public function __construct(
		private readonly string $root = '',
		?callable $perms_provider = null,
		?callable $grants_provider = null,
	) {
		$this->perms_provider  = $perms_provider  === null ? null : \Closure::fromCallable($perms_provider);
		$this->grants_provider = $grants_provider === null ? null : \Closure::fromCallable($grants_provider);
	}

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'permissions:show',
			Text::__('Audit and display Cacti database permissions.'),
			aliases: ['show_perms'],
			parameters: [
				new Flag('json', Text::__('Output permissions as JSON.'), ['J', 'j']),
				new Flag('grant', Text::__('Include raw SQL GRANT statements.'), ['G', 'g']),
				new Flag('grants', Text::__('Alias for --grant.')),
				new Flag('version', Text::__('Show the command version.'), ['V', 'v']),
			]
		);
	}

	#[\Override]
	public function handle(Invocation $in, CommandConsole $out): int {
		$root = $this->root !== '' ? $this->root : dirname(__DIR__, 3);

		if ($in->flag('version')) {
			$out->result(sprintf('Cacti Database Permission Utility, Version %s, %s', $this->readVersion($root), $this->readCopyright()));

			return 0;
		}

		if ($this->perms_provider === null) {
			CactiBootstrap::bootCli($root);
		}

		$perms = $this->perms_provider !== null
			? ($this->perms_provider)()
			: db_get_permissions(true);

		if ($in->flag('json')) {
			$out->result(strtolower((string) json_encode($perms, JSON_PRETTY_PRINT)));

			return 0;
		}

		$output = '';

		if ($in->flag('grant') || $in->flag('grants')) {
			$pad     = str_repeat('-', 20);
			$output .= sprintf("\n %20s %-12s %20s\n\n", $pad, '   Grants', $pad);
			$grants  = $this->grants_provider !== null
				? ($this->grants_provider)()
				: db_get_grants();

			foreach ($grants as $grant_row) {
				foreach ($grant_row as $grant) {
					$output .= $grant . PHP_EOL;
				}
			}

			$output .= sprintf("\n %20s %-12s %20s\n\n", $pad, ' Permission', $pad);
		}

		$output .= self::formatPermissions($perms);
		$out->result(rtrim($output, "\n"));

		return 0;
	}

	/**
	 * @param array<string, array<string, bool|int>> $perms
	 */
	public static function formatPermissions(array $perms): string {
		$output = '';

		foreach ($perms as $database => $database_perms) {
			$output .= PHP_EOL . ' ' . $database . PHP_EOL;
			$count   = 0;

			foreach ($database_perms as $perm => $value) {
				$count++;
				$output .= sprintf('%25s %5s    ', $perm, $value ? 'Yes' : 'No');

				if ($count % 2 === 0) {
					$output .= PHP_EOL;
				}
			}

			if ($count % 2 === 1) {
				$output .= PHP_EOL;
			}
		}

		return $output;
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
