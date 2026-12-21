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

	public function testRemotePollerCannotImport(): void {
		define('Cacti\Console\Command\POLLER_ID', 2);
		self::assertStringContainsString('main Data Collector only', $this->command(1, 'package:import')->errors);
		self::assertSame([], State::$imports);
		self::assertSame([], State::$actions);
	}

	public function testImportOptionsAndFailedPackages(): void {
		define('Cacti\Console\Command\POLLER_ID', 1);
		$cmd  = 'package:import';
		$path = $this->root . '/data.xml.gz';
		$file = '--filename=' . $path;
		self::assertStringContainsString('in conjunction', $this->command(1, $cmd, '--with-profile', '--profile-id=3')->errors);
		self::assertStringContainsString('does not exist', $this->command(1, $cmd, '--info', $file)->errors);
		self::assertStringContainsString('Profile ID 4', $this->command(1, $cmd, '--profile-id=4')->errors);
		self::assertStringContainsString('no filename', $this->command(1, $cmd)->errors);
		self::assertStringContainsString('not readable', $this->command(1, $cmd, $file)->errors);
		self::assertSame([], State::$imports);
		file_put_contents($path, gzencode('<package/>'));
		self::assertSame(['name' => 'Example'], json_decode($this->command(0, $cmd, '--info', $file)->output, true));
		self::assertSame([], State::$display);
		$run = $this->command(0, $cmd, $file, '--profile-id=3', '--remove-orphans', '--replace-svalues', '--preview');
		self::assertStringContainsString('Read ' . filesize($path) . ' bytes', $run->output);
		self::assertSame([[['result'], ['files'], false, true]], State::$display);
		self::assertSame([$path, 3, true, true, true, false], State::$imports[1]);
		State::$importSuccess = false;
		self::assertStringContainsString('Info not returned', $this->command(1, $cmd, $file, '--info')->errors);
		self::assertStringContainsString('import process failed', $this->command(1, $cmd, $file)->errors);
		self::assertSame([$path, 9, false, false, false, false], State::$imports[3]);
		self::assertCount(1, State::$display);
	}

}
