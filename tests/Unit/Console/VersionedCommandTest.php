<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\AddDataQueryCommand;
use Cacti\Console\Command\VersionedCommand;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Testing\ConsoleTester;

mutates(VersionedCommand::class);

/**
 * A command that reads its version from the installation's include/cacti_version
 * file, as a command does when Cacti's runtime is not loaded.
 */
function file_versioned_command(string $root = ''): VersionedCommand {
	return new class ($root) extends VersionedCommand {
		protected const VERSION_FORMAT = 'Cacti Probe Utility, Version %s, %s';

		public function spec(): CommandSpec {
			return self::commandSpec('probe:run', 'Probe.', 'probe', []);
		}

		protected function readVersion(string $root): string {
			return $this->fileVersion($root);
		}

		protected function execute(Invocation $in, CommandConsole $out, string $root): int {
			return 0;
		}
	};
}

it('uses the bundled version for a command with no explicit installation', function (): void {
	$version = trim(file_get_contents(dirname(__DIR__, 3) . '/include/cacti_version'));
	$run     = ConsoleTester::of(file_versioned_command())->run(['probe:run', '-V']);

	expect($run->status)->toBe(0)
		->and($run->errors)->toBe('')
		->and($run->output)->toBe("Cacti Probe Utility, Version $version, " . COPYRIGHT_YEARS . "\n");
});

it('reads the requested installation before boot and falls back when the file is missing', function (): void {
	$root = sys_get_temp_dir() . '/cacti-version-' . bin2hex(random_bytes(8));
	mkdir($root . '/include', 0700, true);
	$file = $root . '/include/cacti_version';

	try {
		$tester  = ConsoleTester::of(file_versioned_command($root));
		$missing = $tester->run(['probe', '--version']);
		expect($missing->status)->toBe(0)
			->and($missing->output)->toContain('Version 1.3.0, ');

		file_put_contents($file, "  9.8.7-dev\r\n");
		$installed = $tester->run(['probe', '-v']);
		expect($installed->status)->toBe(0)
			->and($installed->output)->toContain('Version 9.8.7-dev, ');
	} finally {
		if (is_file($file)) {
			unlink($file);
		}
		rmdir($root . '/include');
		rmdir($root);
	}
});

it('prefers the loaded runtime version over a missing installation file', function (): void {
	$run = ConsoleTester::of(new AddDataQueryCommand(__DIR__))->run(['add_data_query', '--version']);

	expect($run->status)->toBe(0)
		->and($run->output)->toBe('Cacti Add Data Query Utility, Version ' . get_cacti_cli_version() . ', ' . COPYRIGHT_YEARS . "\n");
});
