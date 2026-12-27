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

	public function testRemotePollerCannotFetchImportOrChangeInputMethods(): void {
		define('Cacti\Console\Command\POLLER_ID', 2);

		foreach (['security:input-whitelist', 'plugin:fetch', 'package:import'] as $name) {
			self::assertStringContainsString('main Data Collector only', $this->command(1, $name)->errors);
		}

		self::assertSame([], State::$imports);
		self::assertSame([], State::$actions);
	}

	public function testWhitelistUpdatePushesOnlyChangedMethodsAndAuditDoesNotWrite(): void {
		define('Cacti\Console\Command\POLLER_ID', 1);
		$cmd = 'security:input-whitelist';
		unset($GLOBALS['config']['input_whitelist']);
		self::assertStringContainsString('not defined', $this->command(0, $cmd)->output);
		$file = $GLOBALS['config']['input_whitelist'] = $this->root . '/inputs.json';
		self::assertStringContainsString('--audit', $this->command(0, $cmd)->output);
		self::assertStringContainsString('does not exist', $this->command(1, $cmd, '--audit')->errors);
		self::assertStringContainsString('No Data Input records', $this->command(1, $cmd, '--update')->errors);
		State::$inputs = [
			['id' => 7, 'name' => 'Traffic', 'hash' => 'a', 'input_string' => 'read traffic'],
			['id' => 8, 'name' => 'Storage', 'hash' => 'b', 'input_string' => 'read storage'],
		];
		file_put_contents($file, 'invalid json');
		$this->command(0, $cmd, '--update', '--push');
		self::assertSame([], State::$pushes);
		self::assertStringContainsString('Audits successful for total of 2', $this->command(0, $cmd, '--audit')->output);
		$before                           = file_get_contents($file);
		State::$inputs[0]['input_string'] = 'read bytes';
		// a failed audit is a failure for scripts and monitoring that check the exit status
		$audit                            = $this->command(1, $cmd, '--audit');
		self::assertStringContainsString('1 audits failed out of a total of 2', $audit->errors);
		self::assertStringContainsString("Command:   read bytes\nWhitelist: read traffic", $audit->output);
		self::assertSame($before, file_get_contents($file));
		self::assertStringContainsString('Traffic (7)', $this->command(0, $cmd, '-U', '-P')->output);
		self::assertSame([7], State::$pushes);
		self::assertSame(['a' => 'read bytes', 'b' => 'read storage'], json_decode(file_get_contents($file), true));
	}

	public function testWhitelistAuditFailsWhenTheFileCannotBeUsed(): void {
		define('Cacti\Console\Command\POLLER_ID', 1);
		$cmd                                  = 'security:input-whitelist';
		$file                                 = $this->root . '/inputs.json';
		$GLOBALS['config']['input_whitelist'] = $file;

		foreach (['invalid json', '[]', '{}', '"text"'] as $contents) {
			file_put_contents($file, $contents);
			$audit = $this->command(1, $cmd, '--audit');
			self::assertStringContainsString("Data Input Whitelist file '$file' could not be read or is empty.", $audit->errors, $contents);
			self::assertStringNotContainsString('SUCCESS', $audit->output, $contents);
		}
	}

	public function testWhitelistAuditFailsForAnEntryThatIsNoLongerInstalled(): void {
		define('Cacti\Console\Command\POLLER_ID', 1);
		$file                                 = $this->root . '/inputs.json';
		$GLOBALS['config']['input_whitelist'] = $file;
		file_put_contents($file, '{"gone":"read traffic"}');
		$audit = $this->command(1, 'security:input-whitelist', '--audit');
		self::assertStringContainsString('ID: unknown, Name: unknown (gone), Status: Failed', $audit->output);
		self::assertStringContainsString('1 audits failed', $audit->errors);
	}

	public function testWhitelistWriteFailuresDoNotPushChanges(): void {
		define('Cacti\Console\Command\POLLER_ID', 1);
		$cmd                                  = 'security:input-whitelist';
		$GLOBALS['config']['input_whitelist'] = $this->root . '/missing/list';
		self::assertStringContainsString('not writeable', $this->command(1, $cmd, '--update')->errors);
		State::$inputs                        = [['id' => 7, 'name' => 'Traffic', 'hash' => 'a', 'input_string' => 'read bytes']];
		$GLOBALS['config']['input_whitelist'] = $this->root . '/list';
		symlink('list', $this->root . '/list');
		self::assertStringContainsString('could not be updated', $this->command(1, $cmd, '--update', '--push')->errors);
		self::assertSame([], State::$pushes);
	}

	public function testInstallAndEnablePluginsWithAdminPermissions(): void {
		$cmd = 'plugin:manage';
		mkdir($this->root . '/stats');
		mkdir($this->root . '/charts');
		State::$realms['stats']   = [['id' => 6], ['id' => 8]];
		$_SESSION['sess_user_id'] = 12;
		$run                      = $this->command(0, $cmd, '--install', '--enable', '--allperms', '--plugin=stats', '--plugin=charts');
		self::assertStringContainsString('Plugin stats enabled', $run->output);
		self::assertSame([[5, 106], [5, 108], [12, 106], [12, 108]], State::$grants);
		self::assertSame(['stats' => 1, 'charts' => 1], State::$plugins);
		State::$actions = [];
		self::assertStringContainsString('already installed', $this->command(0, $cmd, '--install', '--plugin=stats')->errors);
		$this->command(0, $cmd, '--plugin=stats', '--enable');
		$this->command(0, $cmd, '--plugin=stats', '--disable', '--uninstall');
		self::assertSame([['enable', 'stats'], ['disable', 'stats'], ['uninstall', 'stats']], State::$actions);
		self::assertSame(['charts' => 1], State::$plugins);
		self::assertStringContainsString('Awaiting Upgrade', $this->command(1, $cmd, '--plugin=pending', '--enable')->errors);
		self::assertStringContainsString('can not be combined', $this->command(1, $cmd, '--plugin=pending', '--upgrade', '--disable')->errors);
		self::assertStringContainsString('upgrade requested', $this->command(0, $cmd, '--plugin=pending', '--upgrade')->output);
		self::assertSame(['upgrade', 'pending'], end(State::$actions));
	}

	public function testFailedPluginInstallsAreReportedAndNeverGrantRealms(): void {
		foreach (['broken', 'configure', 'blocked', 'disabled'] as $name) {
			mkdir($this->root . '/' . $name);
			State::$realms[$name] = [['id' => 1]];
		}

		$run = $this->command(1, 'plugin:manage', '--install', '--enable', '--allperms', '--plugin=absent', '--plugin=broken', '--plugin=configure', '--plugin=blocked', '--plugin=disabled');

		foreach (['missing plugin directory', 'installation failed', 'needs configuration', 'dependency missing', 'could not be enabled'] as $reason) {
			self::assertStringContainsString($reason, $run->errors);
		}

		self::assertStringContainsString('needs configuration', $this->command(1, 'plugin:manage', '--install', '--plugin=configure')->errors);
		self::assertSame([], State::$grants);
	}

	public function testRealmFailuresChangeExitStatus(): void {
		mkdir($this->root . '/stats');
		State::$realms['stats'] = [['id' => 6]];
		State::$userExists      = false;
		self::assertStringContainsString('administrative account not found', $this->command(1, 'plugin:manage', '--plugin=stats', '--install', '--allperms')->errors);
		self::assertSame([], State::$grants);
		State::$userExists = true;
		State::$failure    = 'grant';
		self::assertStringContainsString('permissions could not be granted', $this->command(1, 'plugin:manage', '--plugin=stats', '--install', '--allperms')->errors);
		self::assertSame([[5, 106]], State::$grants);
	}

	public function testFetchHonorsLockAndForceBypassesRegistration(): void {
		define('Cacti\Console\Command\POLLER_ID', 1);
		State::$lock = false;
		self::assertStringContainsString('Another plugin fetch', $this->command(0, 'plugin:fetch')->errors);
		$start = ['start', 'pfetch', 'master', 0, 900];
		self::assertSame([$start], State::$actions);
		State::$lock = true;
		$output      = $this->command(0, 'plugin:fetch', '--debug')->output;
		self::assertStringContainsString("DEBUG: Queueing Plugin cacti/plugin_fixture\n", $output);
		self::assertStringContainsString('Completed in', $output);
		self::assertSame([$start, $start, ['fetch'], ['stop', 'pfetch', 'master', 0]], State::$actions);
		State::$actions = [];
		self::assertStringContainsString('being forced', $this->command(0, 'plugin:fetch', '-f', '--debug')->output);
		self::assertSame([['fetch']], State::$actions);
		self::assertSame('', $this->command(0, 'plugin:fetch', '--force')->output);
	}

	public function testVerificationChecksThePackageWithoutImporting(): void {
		define('Cacti\Console\Command\POLLER_ID', 1);
		$file = '--filename=' . dirname(__DIR__, 3) . '/install/templates/ACME.xml.gz';
		$run  = $this->command(0, 'package:import', $file, '--verify', '--info');
		self::assertStringContainsString('signed with a trusted key', $run->output);
		self::assertStringContainsString('File: ', $run->output);
		self::assertStringContainsString('scripts/ss_hstats.php', $run->output);
		$missing = $this->command(1, 'package:import', '--verify', '--filename=' . $this->root . '/absent');
		self::assertStringContainsString('unreadable', $missing->errors);
		self::assertSame([], State::$imports);
		self::assertSame([], State::$display);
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

	public function testPluginLifecycleFailuresSetTheExitStatus(): void {
		State::$plugins = ['locked' => 1, 'disabled' => 4];

		foreach ([
			['--upgrade', 'locked', 'upgrade requested'],
			['--uninstall', 'locked', 'uninstall failed'],
			['--enable', 'disabled', 'could not be enabled'],
			['--disable', 'locked', 'could not be disabled'],
		] as [$action, $plugin, $message]) {
			$run = $this->command(1, 'plugin:manage', $action, '--plugin=' . $plugin);
			self::assertStringContainsString($message, $run->errors);
		}

		self::assertSame(['locked' => 1, 'disabled' => 4], State::$plugins);
	}

}
