<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\PackageFixture as State;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';

require_once dirname(__DIR__, 2) . '/fixtures/Console/IsolatedBootstrap.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NativePackageTest extends TestCase {
	private string $root;
	private ConsoleTester $tester;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/fixtures/Console/NativePackageFixture.php';
		$this->root = sys_get_temp_dir() . '/cacti-package-' . bin2hex(random_bytes(8));
		mkdir($this->root, 0700);
		define('Cacti\Console\Command\CACTI_PATH_PLUGINS', $this->root);
		define('Cacti\Console\Command\CACTI_PATH_PKI', $this->root);
		$this->tester = native_console_tester(dirname(__DIR__, 3));
	}

	protected function tearDown(): void {
		require_once CACTI_PATH_LIBRARY . '/CactiFilesystem.php';
		CactiFilesystem::remove($this->root);
		parent::tearDown();
	}

	private function command(int $status, string ...$args): TestRun {
		$run = $this->tester->run(array_values($args));
		self::assertSame($status, $run->status, implode(' ', $args) . "\n" . $run->output . $run->errors);

		return $run;
	}

}
