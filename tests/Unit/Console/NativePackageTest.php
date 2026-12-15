<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\NativeApplication;
use Cacti\Console\Command\PackageFixture as State;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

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
		$this->tester = new ConsoleTester(NativeApplication::create(dirname(__DIR__, 3)));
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

	public function testPackageVersions(): void {
		foreach (['package:generate-manifest', 'security:generate-key'] as $command) {
			State::$version = 'runtime';
			self::assertStringContainsString(CACTI_VERSION, $this->command(0, $command, '--version')->output);
			State::$version = 'function';
			self::assertStringContainsString('8.7.6', $this->command(0, $command, '--version')->output);
			State::$version = 'file';
			self::assertStringContainsString(trim(file_get_contents(CACTI_PATH_INCLUDE . '/cacti_version')), $this->command(0, $command, '--version')->output);
		}
	}

	public function testManifestListsAndWritesCompressedPackages(): void {
		$command = 'package:generate-manifest';
		$dir     = '--directory=' . $this->root;
		$path    = $this->root . '/package.manifest';
		self::assertStringContainsString('no public keys', $this->command(0, $command, '--list', $dir)->output);
		$package = '<package><info><name>Traffic</name><version>2</version></info><publickey>' . base64_encode('key') . '</publickey>';

		foreach ([
			'first'      => $package . '</package>',
			'second'     => $package . '<publickeyname>key</publickeyname></package>',
			'empty'      => '',
			'unknown'    => '<package><extra/></package>',
			'unreadable' => $package . '</package>',
			'invalid'    => '<package>',
		] as $name => $xml) {
			file_put_contents($this->root . "/$name.xml.gz", gzencode($xml));
		}

		$previous = libxml_use_internal_errors(true);

		try {
			$list = $this->command(0, $command, '--list', $dir, '--debug');
			self::assertStringContainsString('Processing file:', $list->output);
			self::assertStringContainsString('"key"', $list->output);
			self::assertFileDoesNotExist($path);
			$run = $this->command(0, $command, '--generate', $dir . '/missing', $dir);
			self::assertStringContainsString('Skipping!', $run->errors);
			self::assertStringContainsString('written to ' . $path, $run->output);
			$data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
			self::assertSame(['key'], $data['keys']);
			self::assertCount(2, $data['manifest']);
			self::assertSame(['kind' => 'Package', 'name' => 'Traffic', 'filename' => 'first.xml.gz', 'metadata' => ['version' => '2']], $data['manifest'][0]);
			self::assertSame('second.xml.gz', $data['manifest'][1]['filename']);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	public function testManifestReportsBothDirectoryAndFileWriteFailures(): void {
		$dir             = '--directory=' . $this->root;
		State::$writable = false;
		self::assertStringContainsString('must be writable', $this->command(0, 'package:generate-manifest', '--generate', $dir)->errors);
		State::$writable = true;
		mkdir($this->root . '/package.manifest');
		self::assertStringContainsString('Unable to write', $this->command(0, 'package:generate-manifest', '--generate', $dir)->errors);
		self::assertDirectoryExists($this->root . '/package.manifest');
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
		$audit                            = $this->command(0, $cmd, '--audit');
		self::assertStringContainsString('1 audits failed out of a total of 2', $audit->errors);
		self::assertStringContainsString("Command:   read bytes\nWhitelist: read traffic", $audit->output);
		self::assertSame($before, file_get_contents($file));
		self::assertStringContainsString('Traffic (7)', $this->command(0, $cmd, '-U', '-P')->output);
		self::assertSame([7], State::$pushes);
		self::assertSame(['a' => 'read bytes', 'b' => 'read storage'], json_decode(file_get_contents($file), true));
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

	public function testAuthorAndKeyFileValidationPrecedesCertificateGeneration(): void {
		$args = ['security:generate-key', '--generate'];

		foreach (['author' => 'Author', 'homepage' => 'example.test', 'email' => 'author@example.test'] as $field => $value) {
			self::assertStringContainsString("--$field is required", $this->command(1, ...$args)->errors);
			$args[] = "--$field=$value";
		}

		$path    = $this->root . '/input';
		$private = '--privkey=' . $path;
		$public  = '--pubkey=' . $path;
		self::assertStringContainsString('Private key', $this->command(1, ...[...$args, $private])->errors);
		self::assertStringContainsString('Public key', $this->command(1, ...[...$args, $public])->errors);
		touch($path);
		self::assertStringContainsString('both public and private', $this->command(1, ...[...$args, $public])->errors);
		self::assertFileDoesNotExist($this->root . '/package.info');
		self::assertStringContainsString('Unable to open your private', $this->command(1, ...[...$args, $private, $public])->errors);

		$this->tester = ConsoleTester::of(new Cacti\Console\Command\GenerateKeyCommand(dirname(__DIR__, 3), $path));
		self::assertStringContainsString('Unable to prepare package key directory', $this->command(1, ...$args)->errors);
	}

	public function testCertificateReplacementReusesProvidedKeysAndChecksPermissions(): void {
		$args = ['security:generate-key', '--replace', '--author=Author', '--homepage=example.test', '--email=user@example.test'];
		$this->command(0, ...$args);
		$private = $this->root . '/package.key';
		$public  = $this->root . '/package.pub';
		$digest  = hash_file('sha256', $private);
		$args[]  = '--privkey=' . $private;
		self::assertStringContainsString('Unable to open your public', $this->command(1, ...[...$args, '--pubkey=' . $this->root . '/package.info'])->errors);
		$args[]         = '--pubkey=' . $public;
		State::$failure = 'permissions';
		self::assertStringContainsString('restrictive permissions', $this->command(1, ...$args)->errors);
		State::$failure = '';
		self::assertStringContainsString('existing packaging private key', $this->command(0, ...$args)->output);
		self::assertSame($digest, hash_file('sha256', $private));
		self::assertTrue(openssl_x509_check_private_key('file://' . $this->root . '/package.pem', 'file://' . $private));
	}

	public function testPackageMetadataShortWriteAbortsBeforeKeyGeneration(): void {
		State::$failure = 'metadata';
		$run            = $this->command(1, 'security:generate-key', '--replace', '--author=Author', '--homepage=example.test', '--email=user@example.test');
		self::assertStringContainsString('package.info', $run->errors);
		self::assertStringNotContainsString('SUCCESS', $run->output);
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

	public function testGenerationFailuresDoNotReportSuccess(): void {
		foreach ([
			'create'      => 'generate private key.',
			'export'      => 'export private key.',
			'details'     => 'get key details.',
			'request'     => 'create CSR record.',
			'sign'        => 'Sign CSR record.',
			'certificate' => 'generate certificate file package.pem.',
			'private'     => 'generate private key file package.key.',
			'public'      => 'generate public key file package.pub.',
		] as $failure => $reason) {
			State::$failure = $failure;
			$run            = $this->command(1, 'security:generate-key', '--replace', '--author=Author', '--homepage=example.test', '--email=user@example.test');
			self::assertStringContainsString('Unable to ' . $reason, $run->errors);
			self::assertStringNotContainsString('SUCCESS', $run->output);
		}
	}
}
