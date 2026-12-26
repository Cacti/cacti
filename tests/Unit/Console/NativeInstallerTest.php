<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\InstallCactiCommand;
use Cacti\Console\Command\InstallerDouble;
use Cacti\Console\Command\UpgradeDatabaseCommand;
use Cacti\Console\Testing\ConsoleTester;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/fixtures/Console/IsolatedBootstrap.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NativeInstallerTest extends TestCase {
	private string $root;
	private FakeMySQLPDO $db;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
		require_once dirname(__DIR__, 2) . '/fixtures/Console/NativeInstallerDependencies.php';
		global $database_sessions, $database_hostname, $database_port, $database_default;

		$this->db                                                                 = new FakeMySQLPDO();
		$database_sessions["$database_hostname:$database_port:$database_default"] = $this->db;
		$this->db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
		$this->db->exec('CREATE TABLE version (cacti TEXT)');
		$this->db->exec("INSERT INTO version VALUES ('1.2.31')");
		$GLOBALS['installerLocked']     = false;
		$GLOBALS['installerReleased']   = [];
		$GLOBALS['installerLog']        = [];
		$GLOBALS['cacti_version_codes'] = ['1.2.31' => true, CACTI_VERSION => true];

		$this->root = sys_get_temp_dir() . '/cacti-console-install-' . bin2hex(random_bytes(8));
		mkdir($this->root . '/install/upgrades', 0700, true);
		define('Cacti\Console\Command\CACTI_PATH_INSTALL', $this->root . '/install');
		touch($this->root . '/install/preflight.php');
		touch($this->root . '/install/functions.php');
		require_once CACTI_PATH_INSTALL . '/functions.php';
	}

	protected function tearDown(): void {
		foreach (glob($this->root . '/install/upgrades/*.php') as $path) {
			unlink($path);
		}
		rmdir($this->root . '/install/upgrades');

		foreach (glob($this->root . '/install/*') as $path) {
			unlink($path);
		}
		rmdir($this->root . '/install');
		rmdir($this->root);
		parent::tearDown();
	}

	private function installer(): ConsoleTester {
		require_once CACTI_PATH_LIBRARY . '/Installer/UpgradePlan.php';
		// The native command includes the global Installer after acquiring its lock.
		// Limit the replacement and its library path to this isolated test.
		define('Cacti\Console\Command\CACTI_PATH_LIBRARY', $this->root . '/install');

		foreach (['poller', 'api_automation', 'api_automation_tools', 'api_data_source', 'api_device', 'data_query', 'import', 'installer', 'utility'] as $file) {
			touch($this->root . '/install/' . $file . '.php');
		}
		class_alias(InstallerDouble::class, 'Installer');

		return ConsoleTester::of(new InstallCactiCommand($this->root));
	}

	public function testVersionUsesLoadedRuntimeOrFallsBackToTheInstallationFile(): void {
		$installer = ConsoleTester::of(new InstallCactiCommand($this->root));
		$upgrade   = ConsoleTester::of(new UpgradeDatabaseCommand($this->root));
		$this->assertStringContainsString('Version ' . get_cacti_cli_version(), $installer->run(['system:install', '-V'])->output);
		$this->assertStringContainsString('(DB: v1.2.31)', $upgrade->run(['database:upgrade', '--version'])->output);

		$GLOBALS['installerColdStart'] = true;
		mkdir($this->root . '/include');
		$file = $this->root . '/include/cacti_version';
		file_put_contents($file, "9.8.7-dev\n");

		try {
			foreach (['system:install' => $installer, 'database:upgrade' => $upgrade] as $name => $tester) {
				$run = $tester->run([$name, '--version']);
				$this->assertSame(0, $run->status);
				$this->assertStringContainsString('Version 9.8.7-dev, Copyright', $run->output);
			}
		} finally {
			unlink($file);
			rmdir($this->root . '/include');
		}
	}

	public function testInstallerAppliesOverridesAndReportsCompletion(): void {
		$file = $this->root . '/install/options.json';
		file_put_contents($file, '{"Profile":"2","Theme":"classic","Paths":{"path_rrdtool":"/bin/rrdtool"}}');
		$this->db->exec("INSERT INTO settings VALUES ('log_install_step','4'), ('install_eula','1'), ('retained','value')");
		$run = $this->installer()->run([
			'system:install', '--json=' . $file, '--install', '--force', '--accept-eula',
			'--theme=modern', '--notifyadmin=true', '--adminemailaddress=ops@example.org',
			'--debug', '--debug-level=json:3', '--path=php_binary:/bin/php', '--template=Router.xml.gz:1',
		]);

		$this->assertSame(0, $run->status, $run->errors);
		$this->assertSame('-b', InstallerDouble::$started);
		$this->assertSame([
			'Profile'           => '2', 'Theme' => 'modern',
			'Paths'             => ['path_rrdtool' => '/bin/rrdtool', 'path_php_binary' => '/bin/php'],
			'Runtime'           => 'Cli', 'Eula' => 'Accepted', 'notify_admin' => 'on',
			'AdminEmailAddress' => 'ops@example.org', 'Templates' => ['chk_template_Router_xml_gz' => '1'],
			'Step'              => InstallerDouble::STEP_INSTALL_CONFIRM,
		], InstallerDouble::$options);
		$this->assertSame(['log_install' => (string) POLLER_VERBOSITY_DEBUG, 'log_install_json' => '3', 'retained' => 'value'],
			$this->db->query('SELECT name, value FROM settings ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR));
		$this->assertStringContainsString('1.2.31', $run->output);
		$this->assertStringContainsString('Collector synchronization needs attention', $run->errors);
		$messages = implode("\n", array_column($GLOBALS['installerLog'], 1));
		$this->assertStringContainsString('prepared for UPGRADE', $messages);
		$this->assertStringContainsString('back up the database', $messages);
		$this->assertStringContainsString('Installation has now completed', $messages);
		$this->assertSame([['install', 'master', 0]], $GLOBALS['installerReleased']);
	}

	public function testDebugDiagnosticsKeepOptionValuesOutOfTheLogAndConsole(): void {
		$marker = 'synthetic-private-value';
		$file   = $this->root . '/install/options.json';
		file_put_contents($file, json_encode(['SnmpPassword' => $marker], JSON_THROW_ON_ERROR));
		$GLOBALS['installerLog'] = [];
		$run                     = $this->installer()->run(['system:install', '--json=' . $file, '--debug']);

		$this->assertSame(0, $run->status, $run->errors);
		$this->assertSame($marker, InstallerDouble::$options['SnmpPassword']);
		$this->assertStringNotContainsString($marker, $run->output . $run->errors);
		$this->assertStringNotContainsString($marker, json_encode($GLOBALS['installerLog'], JSON_THROW_ON_ERROR));
	}

	public function testPreviewStopsBeforeInstallation(): void {
		$file = $this->root . '/install/options.ini';
		file_put_contents($file, "Profile=7\nTheme=classic\n");
		$run = $this->installer()->run(['system:install', '--ini=' . $file, '--notifyadmin=false']);

		$this->assertSame(0, $run->status, $run->errors);
		$this->assertSame('7', InstallerDouble::$options['Profile']);
		$this->assertSame('', InstallerDouble::$options['notify_admin']);
		$this->assertNull(InstallerDouble::$started);
		$this->assertSame('', $run->output . $run->errors);
		$this->assertStringContainsString('Install not performed as --install not specified', implode("\n", array_column($GLOBALS['installerLog'], 1)));
	}

	public function testPreviewLogsThePreparedAction(): void {
		$tester = $this->installer();

		foreach ([1 => 'INSTALL CORE', 2 => 'INSTALL POLLER', 4 => 'DOWNGRADE', 0 => 'no'] as $mode => $action) {
			InstallerDouble::$mode   = $mode;
			$GLOBALS['installerLog'] = [];
			$this->assertSame(0, $tester->run(['system:install'])->status);
			$this->assertContains(['cli', "Installer prepared for $action action"], $GLOBALS['installerLog']);
		}
	}

	public function testInvalidOptionsFailBeforeAcquiringTheLock(): void {
		$tester = $this->installer();
		$file   = $this->root . '/install/bad';
		$run    = $tester->run(['system:install', '--ini=' . $file]);
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('does not exist or is not readable', $run->errors);

		foreach ([
			['ini', '', 'Unable to import options'],
			['json', '', 'Unable to import options'],
			['json', '{bad', 'Failed to decode options'],
			['adminemailaddress', '', 'Invalid email address'],
		] as [$option, $contents, $error]) {
			file_put_contents($file, $contents);
			$run = $tester->run(['system:install', "--$option=$file"]);
			$this->assertSame(1, $run->status);
			$this->assertStringContainsString($error, $run->errors);
		}
		$this->assertSame([], InstallerDouble::$options);
		$this->assertSame([], $GLOBALS['installerReleased']);
	}

	public function testErrorsAndIncompleteStepsFailAndReleaseTheLock(): void {
		$tester                  = $this->installer();
		$args                    = ['system:install', '--install'];
		InstallerDouble::$errors = ['Database' => ['connection' => 'unavailable'], 'Paths' => []];
		$run                     = $tester->run($args);
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('Database connection: unavailable', $run->errors);
		$this->assertStringContainsString('Unable to continue as 1 issue in 1 section', $run->errors);
		$this->assertNull(InstallerDouble::$started);

		InstallerDouble::$errors  = ['Paths' => []];
		InstallerDouble::$success = false;
		$run                      = $tester->run($args);
		$this->assertSame(1, $run->status);
		$this->assertSame('', InstallerDouble::$started);
		$this->assertStringContainsString('Installation failed', $run->errors);

		// errors the installer records while it runs are shown, not only logged
		InstallerDouble::$found = ['Install' => ['Exception' => 'disk full'], 'Theme' => ['Invalid Theme Specified'], '' => ['already started', 404]];
		$run                    = $tester->run($args);
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('Install Exception: disk full', $run->errors);
		// an error from a list has no name to show, so its position is left out
		$this->assertStringContainsString('ERROR: Theme: Invalid Theme Specified', $run->errors);
		$this->assertStringContainsString('ERROR: already started', $run->errors);
		$this->assertStringContainsString('ERROR: 404', $run->errors);
		InstallerDouble::$found  = [];
		InstallerDouble::$errors = [];

		InstallerDouble::$success = true;
		InstallerDouble::$end     = 97;
		$run                      = $tester->run($args);
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('Installation stopped at step 97', $run->errors);
		$this->assertSame(array_fill(0, 4, ['install', 'master', 0]), $GLOBALS['installerReleased']);
	}

	public function testNeitherCommandDisturbsAnActiveInstaller(): void {
		$GLOBALS['installerLocked'] = true;
		$this->db->exec("INSERT INTO settings VALUES ('log_install_json','4')");
		$run = ConsoleTester::of(new UpgradeDatabaseCommand($this->root))->run(['database:upgrade', '--forcever=1.2.31']);
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('already in progress', $run->errors);
		$run = $this->installer()->run(['system:install', '--install', '--debug-level=json:1']);
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('already in progress', $run->errors);
		$this->assertSame([], $GLOBALS['installerReleased']);
		$this->assertSame(['log_install_json' => '4'], $this->db->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR));
	}

	private function upgrade(string $body = '', array $args = []): \Cacti\Console\Testing\TestRun {
		$version = str_replace('.', '_', CACTI_VERSION);
		$script  = $body === 'missing' ? '' : "<?php function upgrade_to_$version(): void { $body }";
		file_put_contents($this->root . "/install/upgrades/$version.php", $script);

		return ConsoleTester::of(new UpgradeDatabaseCommand($this->root))->run(['database:upgrade', ...$args]);
	}

	private function report(): array {
		$this->assertSame([['install', 'master', 0]], $GLOBALS['installerReleased']);
		$json = $this->db->query("SELECT value FROM settings WHERE name='maintenance_lastrun_installer_report'")->fetchColumn();

		return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
	}

	public function testUpgradePreservesWarnings(): void {
		define('Cacti\Console\Command\POLLER_ID', 2);
		$run = $this->upgrade();

		$this->assertSame(0, $run->status, $run->errors);
		$this->assertTrue($GLOBALS['installerSwitched']);
		$this->assertStringContainsString('Repairing Tables for Main Database', $run->output);
		$this->assertStringContainsString('automation_devices.sysUptime', $run->errors);
		$this->assertStringContainsString('realms 1009', $run->errors);
		$this->assertSame(CACTI_VERSION_FULL, $this->db->query('SELECT cacti FROM version')->fetchColumn());
		$report = $this->report();
		$this->assertSame('completed_with_warnings', $report['state']);
		$this->assertSame([1009], $report['warnings']['authentication']['realms_without_provider']);
		$this->assertSame(['migration', 'schema', 'authentication', 'version'], array_column($report['operations'], 'operation'));
	}

	public function testUpgradeRejectsUnsupportedAndCurrentVersions(): void {
		$tester = ConsoleTester::of(new UpgradeDatabaseCommand($this->root));

		foreach ([CACTI_VERSION => 'already up to date', '0.6.5' => '0.6.x database', '1.2.98' => 'Unable to identify version'] as $version => $reason) {
			$run = $tester->run(['database:upgrade', '--forcever=' . $version]);
			$this->assertSame(1, $run->status);
			$this->assertStringContainsString($reason, $run->errors);
		}
		$this->assertSame([], $GLOBALS['installerReleased']);
	}

	public function testEmptyVersionRequiresImportingTheSchema(): void {
		$this->db->exec("UPDATE version SET cacti = ''");
		$run = ConsoleTester::of(new UpgradeDatabaseCommand($this->root))->run(['database:upgrade']);

		$this->assertSame(1, $run->status);
		$this->assertStringContainsString("not yet imported the 'cacti.sql' file", $run->errors);
		$this->assertStringNotContainsString('0.6.x database', $run->errors);
		$this->assertSame([], $GLOBALS['installerReleased']);
	}

	public function testMissingMigrationFunctionFails(): void {
		$run = $this->upgrade('missing');
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('not found', $run->errors);
		$this->assertSame('failed', $this->report()['state']);
	}

	public function testThrownMigrationReportsFailureAndRecoveryInstructions(): void {
		$run = $this->upgrade('throw new RuntimeException("upgrade interrupted");');
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('upgrade interrupted', $run->errors);
		$this->assertStringContainsString('docs/INSTALLER_RECOVERY.md', $run->errors);
		$this->assertSame([['INSTALL', 'ERROR: Unexpected upgrade failure: upgrade interrupted']], $GLOBALS['installerLog']);
		$this->assertSame([false], array_column($this->report()['operations'], 'succeeded'));
	}

	public function testMigrationErrorStopsBeforeVerification(): void {
		$GLOBALS['database_upgrade_status'][CACTI_VERSION] = [
			['status' => DB_STATUS_ERROR, 'error' => 'failed change', 'sql' => 'ALTER TABLE host'],
			['status' => DB_STATUS_SUCCESS, 'error' => '', 'sql' => 'SELECT 1'],
		];
		$run = $this->upgrade('', ['--debug', '--local']);
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString('failed change', $run->output);
		$this->assertStringContainsString('SELECT 1', $run->output);
		$this->assertSame(['migration' => false], array_column($this->report()['operations'], 'succeeded', 'operation'));
	}

	public function testSchemaFailurePreventsVersionUpdate(): void {
		$GLOBALS['schemaError'] = 'Missing required columns: data_template.templates';
		$run                    = $this->upgrade();
		$this->assertSame(1, $run->status);
		$this->assertStringContainsString($GLOBALS['schemaError'], $run->errors);
		$this->assertSame('1.2.31', $this->db->query('SELECT cacti FROM version')->fetchColumn());
		$this->assertSame(['migration' => true, 'schema' => false], array_column($this->report()['operations'], 'succeeded', 'operation'));
	}

	public function testVersionWriteRequiresExactlyOneRow(): void {
		$this->db->exec("INSERT INTO version VALUES ('1.2.31')");
		$run = $this->upgrade();
		$this->assertSame(1, $run->status);
		$this->assertSame(false, array_column($this->report()['operations'], 'succeeded', 'operation')['version']);
	}
}
