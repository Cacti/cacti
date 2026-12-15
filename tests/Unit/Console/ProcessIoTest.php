<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Process\CactiProcess;
use Cacti\Process\CactiProcessException;
use Cacti\Process\Process;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/fixtures/Console/IsolatedBootstrap.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProcessIoTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 3) . '/lib/Process/CactiProcess.php';
		require_once dirname(__DIR__, 2) . '/fixtures/Console/ProcessIo.php';
	}

	public function testReadFailureReapsChild(): void {
		$input                  = fopen('php://memory', 'w+');
		$GLOBALS['failedInput'] = $input;
		$process                = new Process([PHP_BINARY, '-r', 'echo stream_get_contents(STDIN);'], input: $input);

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('Input read failed');
			$process->launch();
			$process->awaitExit();
		} finally {
			fclose($input);
			// 128 plus SIGKILL: the child was ended and reaped
			self::assertSame(137, $process->awaitExit());
		}
	}

	public function testBrokenInputPipeStillDeliversChildOutput(): void {
		$GLOBALS['brokenPipe']  = true;
		$GLOBALS['interrupted'] = true;
		$process                = new Process([PHP_BINARY, '-r', 'echo strlen(stream_get_contents(STDIN));'], input: 'payload');
		$process->launch();
		self::assertSame(0, $process->awaitExit());
		self::assertSame('0', $process->capturedOutput());
	}

	public function testOneShotInheritsOnlyNamedVariablesAndSplitsOutput(): void {
		putenv('CACTI_TEST_INCLUDED=first');
		putenv('CACTI_TEST_OMITTED=unexpected');

		$result = CactiProcess::capture([
			PHP_BINARY,
			'-r',
			'echo getenv("CACTI_TEST_INCLUDED"), "  \r\n", getenv("CACTI_TEST_OMITTED"), "\nlast\n";',
		], ['env' => ['CACTI_TEST_INCLUDED']]);

		self::assertSame("first  \r\n\nlast\n", $result->stdout());
		self::assertSame(['first', '', 'last'], $result->outputLines());
		self::assertSame(['last'], CactiProcess::capture([PHP_BINARY, '-r', 'echo "last";'])->outputLines());
	}

	public function testUnexpectedExitCodeIsReported(): void {
		$this->expectException(CactiProcessException::class);
		$this->expectExceptionCode(7);
		CactiProcess::capture([PHP_BINARY, '-r', 'exit(7);']);
	}
}
