<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\PermissionsFixture as DB;
use Cacti\Console\Command\ShowPermsCommand;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';

require_once dirname(__DIR__, 2) . '/fixtures/Console/IsolatedBootstrap.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NativePermissionsTest extends TestCase {
	private ConsoleTester $tester;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/fixtures/Console/NativePermissionsFixture.php';
		DB::initialize();
		define('Cacti\Console\Command\POLLER_ID', 2);
		$this->tester = native_console_tester(dirname(__DIR__, 3));
	}

	private function command(int $status, string ...$words): TestRun {
		$run = $this->tester->run(array_values($words));
		self::assertSame($status, $run->status, $run->errors . $run->output);

		return $run;
	}

	public function testListsRespectQuietModeAndRequireAnExistingHostForGraphs(): void {
		foreach (['group:add', 'permissions:add'] as $cmd) {
			$this->command(1, $cmd, '--list-groups', '--quiet');
			$this->command(1, $cmd, '--list-users');
			$this->command(1, $cmd, '--list-hosts', '-q');
			self::assertSame([['groups', true], ['users', false], ['hosts', true, [['id' => 13, 'hostname' => 'edge']]]], DB::$listed);
			DB::$listed = [];
		}
		$cmd = 'group:permissions:add';

		foreach ([0, 99] as $id) {
			$run = $this->command(1, $cmd, '--list-graphs', "--host-id=$id");
			self::assertStringContainsString('valid host_id', $run->errors);
			self::assertStringContainsString('--list-hosts', $run->errors);
		}
		$this->command(1, $cmd, '--list-trees');
		$this->command(1, $cmd, '--list-graphs', '--host-id=13', '--quiet');
		$this->command(1, $cmd, '--list-graph-templates');
		self::assertSame([['trees', false], ['graphs', true, 13], ['graph-templates', false, [['id' => 14, 'name' => 'Traffic']]]], DB::$listed);
		self::assertSame([], DB::$saved);
		self::assertSame([], DB::$invalidated);
	}

	public function testInvalidTargetsAndItemsNeverGrantAccess(): void {
		$user  = 'permissions:add';
		$group = 'group:permissions:add';
		self::assertStringContainsString('Invalid Userid: (55)', $this->command(1, $user, '--user-id=55')->errors);
		self::assertStringContainsString('Invalid Groupid: (56)', $this->command(1, $group, '--group-id=56')->errors);
		self::assertStringContainsString('--item-type missing', $this->command(1, $user, '--user-id=7')->errors);
		self::assertStringContainsString('Invalid Item Type: (site)', $this->command(1, $group, '--group-id=9', '--item-type=site')->errors);
		self::assertStringContainsString('--item-id missing', $this->command(1, $user, '--item-type=host')->errors);

		foreach (['graph' => 'Graph', 'tree' => 'Tree', 'host' => 'Host', 'graph_template' => 'Graph Template'] as $type => $label) {
			self::assertStringContainsString("Invalid $label item id: (99)", $this->command(1, $user, '--user-id=7', "--item-type=$type", '--item-id=99')->errors);
		}
		self::assertSame([], DB::$saved);
		self::assertSame([], DB::$invalidated);
		self::assertSame(0, DB::$db->query('SELECT COUNT(*) FROM user_auth_perms')->fetchColumn());
	}

	public function testGrantsUseDistinctItemTypesAndInvalidateTheTargetUser(): void {
		foreach (['graph' => 11, 'tree' => 12, 'host' => 13, 'graph_template' => 14] as $type => $id) {
			$this->command(0, 'permissions:add', '--user-id=7', "--item-type=$type", "--item-id=$id");
		}
		$this->command(0, 'permissions:add', '--user-id=7', '--item-type=host', '--item-id=13');
		self::assertSame([[7, 11, 1], [7, 12, 2], [7, 13, 3], [7, 14, 4]], DB::$db->query('SELECT user_id,item_id,type FROM user_auth_perms ORDER BY type')->fetchAll(PDO::FETCH_NUM));
		self::assertSame(array_fill(0, 5, 7), DB::$invalidated);
		$run = $this->command(0, 'group:permissions:add', '--group-id=9', '--item-type=host', '--item-id=13');
		self::assertSame([[9, 13, 3]], DB::$db->query('SELECT group_id,item_id,type FROM user_auth_group_perms')->fetchAll(PDO::FETCH_NUM));
		self::assertStringContainsString('Operators', $run->output);
		self::assertStringContainsString('13 - edge', $run->output);
		self::assertSame(6, DB::$switches);
		// members of the group get their cached permissions rebuilt
		self::assertSame([9], DB::$groupsReset);
	}

	public function testGroupGrantReportsAFailedSave(): void {
		DB::$writeFails = true;
		$run            = $this->command(1, 'group:permissions:add', '--group-id=9', '--item-type=host', '--item-id=13');
		DB::$writeFails = false;
		self::assertStringContainsString('Failed to save group permissions', $run->errors);
		self::assertStringNotContainsString('Created', $run->output);
		self::assertSame([], DB::$groupsReset);
	}

	public function testGroupCreationRejectsInvalidInputAndHandlesSaveFailure(): void {
		$cmd         = 'group:add';
		$type        = '--type=add_group';
		$description = '--description= Team ';
		self::assertStringContainsString('Invalid Groupid', $this->command(1, $cmd, '--group-id=100')->errors);
		self::assertStringContainsString('--type=', $this->command(1, $cmd)->errors);
		self::assertStringContainsString('--name', $this->command(1, $cmd, $type, '--name=  ')->errors);
		self::assertStringContainsString('--description', $this->command(1, $cmd, $type, '--name=Ops')->errors);
		self::assertStringContainsString('already exists - group-id: (9)', $this->command(1, $cmd, $type, '--name=Operators', $description)->errors);
		self::assertSame([], DB::$saved);
		DB::$saveFails = true;
		self::assertStringContainsString('Failed to save group', $this->command(1, $cmd, $type, '--name=Ops', $description)->errors);
		DB::$saveFails = false;
		$run           = $this->command(0, $cmd, $type, '--name= Ops ', $description, '--group-id=9');
		self::assertStringContainsString('Group Created - Group-id: (17)', $run->output);
		self::assertSame(['user_auth_group', [
			'id'             => 0, 'name' => 'Ops', 'description' => 'Team',
			'graph_settings' => 'on', 'login_opts' => 1, 'show_tree' => 2,
			'show_list'      => 3, 'show_preview' => 2, 'policy_graphs' => 2,
			'policy_trees'   => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 1, 'enabled' => 'on',
		]], DB::$saved[1]);
		self::assertSame(7, DB::$switches);
	}

	public function testCopyRejectsInvalidFlagsAndRequiresALocalTemplate(): void {
		$cmd = 'user:copy';
		self::assertStringContainsString('provide both', $this->command(1, $cmd, 'reader')->errors);
		self::assertStringContainsString('Locked', $this->command(1, $cmd, 'reader', 'new', '--locked=maybe')->errors);
		self::assertStringContainsString('Require Change', $this->command(1, $cmd, 'reader', 'new', '--require-change=maybe')->errors);
		self::assertSame(0, DB::$switches);
		self::assertStringContainsString('Template user does not exist', $this->command(1, $cmd, 'external', 'new')->errors);
		self::assertSame([], DB::$copied);
		DB::$copyFails = true;
		self::assertStringContainsString('User not copied', $this->command(1, $cmd, 'reader', 'new')->errors);
		DB::$copyFails  = false;
		DB::$skipInsert = true;
		self::assertStringContainsString('User missing', $this->command(1, $cmd, 'reader', 'new')->errors);
	}

	public function testCopyDefaultsAndOverrides(): void {
		$run = $this->command(0, 'user:copy', 'reader', 'new');
		self::assertStringContainsString('Initial password: not set, set a password before the user signs in', $run->output);
		self::assertSame(['reader', 'new', 0, 0, false, ['tfa_enabled' => '', 'tfa_secret' => '']], DB::$copied[0]);
		$prefix = bin2hex(random_bytes(6));
		$token  = bin2hex(random_bytes(8));
		$run    = $this->command(0, 'user:copy', 'reader', 'analyst', '--full-name=Ops Analyst', '--email=ops@example.org', '--locked=ON', '--require-change=No', "--tfa-secret=$token", "--salt=$prefix");
		self::assertStringContainsString('4 extra option(s)', $run->output);
		self::assertStringContainsString('User copied successfully', $run->output);
		// the prefix makes the initial password, so it is never echoed
		self::assertStringContainsString('Initial password: set', $run->output);
		self::assertStringNotContainsString($prefix, $run->output . $run->errors);
		$data = DB::$copied[1][5];
		self::assertTrue(password_verify($prefix . '_analyst', $data['password']));
		unset($data['password']);
		self::assertSame(['tfa_enabled' => 'on', 'tfa_secret' => $token, 'full_name' => 'Ops Analyst', 'email_address' => 'ops@example.org', 'locked' => 'on', 'must_change_password' => ''], $data);
		self::assertSame(2, DB::$switches);
	}

	/**
	 * user_auth stores a checkbox as 'on' or ''; yes/no and on/off are both accepted.
	 */
	public function testCopyStoresBooleansAsTheyAreKeptInUserAuth(): void {
		foreach (['yes' => 'on', 'ON' => 'on', 'No' => '', 'off' => ''] as $given => $stored) {
			DB::$copied = [];
			$this->command(0, 'user:copy', 'reader', 'new', "--locked=$given", "--require-change=$given");
			self::assertSame($stored, DB::$copied[0][5]['locked'], $given);
			self::assertSame($stored, DB::$copied[0][5]['must_change_password'], $given);
		}
	}

	public function testPermissionReportsSeparateJsonGrantsAndTabularOutput(): void {
		$run = $this->command(0, 'permissions:show', '--json', '--grants');
		self::assertSame(['metrics' => ['select' => true, 'delete' => false, 'other' => 1]], json_decode($run->output, true, flags: JSON_THROW_ON_ERROR));
		$table = $this->command(0, 'show_perms', '-g')->output;
		self::assertStringContainsString('GRANT SELECT ON Metrics.*', $table);
		self::assertMatchesRegularExpression('/SELECT +Yes +DELETE +No *\R +OTHER +Yes/', $table);
		$tester = ConsoleTester::of(new ShowPermsCommand(perms_provider: static fn () => ['Other' => ['UPDATE' => false]], grants_provider: static fn () => [['first', 'second']]));
		$run    = $tester->run(['permissions:show', '--grants']);
		self::assertSame(0, $run->status);
		self::assertStringContainsString("first\nsecond", $run->output);
		self::assertMatchesRegularExpression('/Other\s+UPDATE +No/', $run->output);
		self::assertStringNotContainsString('first',$tester->run(['permissions:show'])->output);
	}

	public function testReportVersionUsesRuntimeOrFallsBackToTheInstallationFile(): void {
		self::assertStringContainsString(get_cacti_cli_version(),$this->command(0,'permissions:show','-V')->output);
		DB::$coldStart = true;
		$version       = trim(file_get_contents(dirname(__DIR__,3) . '/include/cacti_version'));
		self::assertStringContainsString('Version ' . $version . ',',$this->command(0,'permissions:show','--version')->output);
		$tester = ConsoleTester::of(new ShowPermsCommand(__DIR__));
		self::assertStringContainsString('Version unknown,',$tester->run(['permissions:show', '--version'])->output);
	}
}
