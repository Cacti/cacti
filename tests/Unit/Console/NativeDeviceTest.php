<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\NativeApplication;
use Cacti\Console\Command\AddDeviceCommand;
use Cacti\Console\Command\DeviceFixture as Device;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/fixtures/Console/IsolatedBootstrap.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NativeDeviceTest extends TestCase {
	private ConsoleTester $tester;
	private const HOST = [
		'id'                 => 42, 'host_template_id' => 8, 'description' => 'Gateway', 'hostname' => 'gw.example.org',
		'snmp_community'     => 'test', 'snmp_version' => 2, 'snmp_username' => 'monitor', 'snmp_password' => 'sample',
		'snmp_port'          => 161, 'snmp_timeout' => 500, 'disabled' => '', 'availability_method' => 0,
		'ping_method'        => 1, 'ping_port' => 80, 'ping_timeout' => 200, 'ping_retries' => 3, 'notes' => 'original',
		'snmp_auth_protocol' => 'SHA', 'snmp_priv_passphrase' => 'fixture', 'snmp_priv_protocol' => 'AES',
		'snmp_context'       => '', 'snmp_engine_id' => '', 'max_oids' => 5, 'device_threads' => 1,
		'poller_id'          => 1, 'site_id' => 2, 'external_id' => 'inventory', 'location' => 'HQ',
		'bulk_walk_size'     => -1, 'snmp_options' => 0, 'snmp_retries' => 3,
	];

	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/fixtures/Console/NativeDeviceFixture.php';
		$this->tester                       = new ConsoleTester(NativeApplication::create(dirname(__DIR__, 3)));
		$GLOBALS['snmp_auth_protocols']     = ['SHA' => 'SHA', '[None]' => 'None'];
		$GLOBALS['snmp_priv_protocols']     = ['AES' => 'AES', '[None]' => 'None'];
		Device::$rows                       = ['SELECT * FROM host WHERE id' => static fn ($params) => $params === [42] ? self::HOST : []];
	}

	private function command(int $expected, string ...$args): TestRun {
		$run = $this->tester->run(array_values($args));
		self::assertSame($expected, $run->status, implode(' ', $args) . "\n" . $run->errors . $run->output);

		return $run;
	}

	public function testAddForwardsOnlyExplicitOptionsUsingLegacySpellings(): void {
		$root = sys_get_temp_dir() . '/cacti-add-device-' . bin2hex(random_bytes(8));
		mkdir($root . '/cli', 0700, true);
		$file = $root . '/cli/add_device.php';
		file_put_contents($file, '<?php echo json_encode(array_slice($argv, 1));');

		try {
			$this->tester = ConsoleTester::of(new AddDeviceCommand($root));
			$run          = $this->command(0, 'device:add', '--description=Gateway East', '--ip=gw.example.org', '--snmp-version=2', '--quiet', '--debug');
			self::assertSame(['--description=Gateway East', '--ip=gw.example.org', '--version=2', '--quiet', '-d'], json_decode($run->output, true, flags: JSON_THROW_ON_ERROR));

			// the script's own spellings, and -q apart from --quiet
			$run = $this->command(0, 'device:add', '--ip=gw.example.org', '--version=3', '-q', '--verbose');
			self::assertSame(['--ip=gw.example.org', '--version=3', '-q', '--verbose'], json_decode($run->output, true, flags: JSON_THROW_ON_ERROR));
			self::assertStringContainsString('Cacti Add Device Utility, Version', $this->command(0, 'device:add', '--version')->output);
		} finally {
			unlink($file);
			rmdir($root . '/cli');
			rmdir($root);
		}
	}

	public function testChangeReadsTheSnmpVersionFromTheVersionOption(): void {
		self::assertStringContainsString('Invalid snmp version', $this->command(1, 'device:change', '--id=42', '--version=4')->errors);
		self::assertStringContainsString('Cacti Change Device Utility, Version', $this->command(0, 'device:change', '--version')->output);
	}

	public function testChangeRejectsInvalidDeviceSettingsBeforeSaving(): void {
		foreach ([
			'--id=0'                    => '--id is mandatory',
			'--id=99'                   => 'device-id 99 not found',
			'--template=10'             => 'Unknown template id',
			'--template=1.5'            => 'Invalid template ID',
			'--site=-1'                 => 'Invalid site ID',
			'--poller=bad'              => 'Invalid poller ID',
			'--description=  '          => 'cannot be empty',
			'--ip='                     => 'cannot be empty',
			'--snmp-version=4'          => 'Invalid snmp version',
			'--port=65535'              => 'Invalid port',
			'--timeout=20001'           => 'Invalid timeout',
			'--security-level=authPriv' => 'only valid with SNMP version 3',
			'--disable=yes'             => 'Invalid disable flag',
			'--avail=bad'               => 'Invalid Availability',
			'--ping_method=other'       => 'Invalid Ping Method',
			'--ping_port=0'             => 'Invalid Ping Port',
			'--ping_retries=-1'         => 'Invalid Ping Retries',
			'--max_oids=no'             => 'Invalid Max OIDS',
			'--bulk_walk=0'             => 'Invalid Bulk Walk Size',
		] as $option => $reason) {
			$run = $this->command(1, 'device:change', '--id=42', $option);
			self::assertStringContainsString($reason, $run->errors, $option);
		}
		self::assertSame([], Device::$saves);
	}

	public function testChangePreservesUntouchedFieldsAndMapsOptionsInSaveOrder(): void {
		$run = $this->command(0, 'device:change', '--id=42', '--template=9', '--ip=sw.example.org', '--description= Switch ',
			'--disable=on', '--avail=pingorsnmp', '--ping_method=TCP', '--ping_port=443', '--ping_retries=4',
			'--ping_timeout=350', '--max_oids=12', '--threads=3', '--site=7', '--poller=2', '--bulk_walk=10');
		self::assertStringContainsString('Changing device-id: 42 to Switch (sw.example.org) as "Switch" using SNMP v2 with community "test"', $run->output);
		self::assertStringContainsString('Success', $run->output);
		self::assertSame([42, 9, 'Switch', 'sw.example.org', 'test', 2, 'monitor', 'sample', 161, 500, 'on',
			AVAIL_SNMP_OR_PING, PING_TCP, 443, 350, 4, 'original', 'SHA', 'fixture', 'AES', '', '', 12, 3, 2, 7,
			'inventory', 'HQ', 10, 0, 3], Device::$saves[0]);

		Device::$success = false;
		$failed          = $this->command(1, 'device:change', '--id=42', '--quiet');
		self::assertStringContainsString('Failed to change this device (42-0)', $failed->errors);
		self::assertSame('', $failed->output);
	}

	public function testAvailabilityAndPingMethods(): void {
		$availability = ['none' => 0, 'ping' => AVAIL_PING, 'snmp' => AVAIL_SNMP, 'pingsnmp' => AVAIL_SNMP_AND_PING];

		foreach ($availability as $method => $expected) {
			$run = $this->command(0, 'device:change', '--id=42', '--quiet', '--avail=' . $method, '--disable=off', '--ping_method=icmp');
			self::assertSame('', $run->output);
			self::assertSame(['', $expected, PING_ICMP], array_slice(end(Device::$saves), 10, 3));
		}
		$this->command(0, 'device:change', '--id=42', '--ping_method=udp');
		self::assertSame(PING_UDP, end(Device::$saves)[12]);
	}

	public function testSnmpThreeRequiresConsistentSettings(): void {
		$args = ['device:change', '--id=42', '--snmp-version=3'];

		foreach ([
			[['--authproto=invalid'], 'Invalid SNMP auth protocol'],
			[['--privproto=invalid'], 'Invalid SNMP priv protocol'],
			[['--security-level=unknown'], 'security level incorrect'],
			[['--security-level=authNoPriv', '--authproto=[None]'], 'must supply an auth protocol'],
			[['--security-level=authPriv', '--privpass='], 'priv protocol and priv passphrase'],
			[['--username='], 'must supply an username'],
			[['--password='], 'must supply a password'],
		] as [$options, $error]) {
			self::assertStringContainsString($error, $this->command(1, ...$args, ...$options)->errors);
		}
		self::assertSame([], Device::$saves);

		$output = [];

		foreach (['noAuthNoPriv', 'authNoPriv', 'authPriv'] as $level) {
			$output[] = $this->command(0, ...[...$args, '--security-level=' . $level])->output;
		}
		self::assertStringContainsString('as "Router" using SNMP v3 with user "monitor" (noAuthNoPriv)', $output[0]);
		self::assertStringContainsString('with user "monitor" (authNoPriv, SHA)', $output[1]);
		self::assertStringContainsString('with user "monitor" (authPriv, SHA/AES)', $output[2]);
		self::assertStringContainsString('(authNoPriv, SHA)', $this->command(0, ...[...$args, '--privproto='])->output);
		self::assertSame('', Device::$saves[0][7]);
		self::assertSame(['[None]', '', '[None]'], array_slice(Device::$saves[0], 17, 3));
		self::assertSame(['SHA', '', '[None]'], array_slice(Device::$saves[1], 17, 3));
		self::assertSame(['SHA', 'fixture', 'AES'], array_slice(Device::$saves[2], 17, 3));
	}

	public function testRemoveRejectsInvalidAndUnmatchedSelectors(): void {
		Device::$rows = ['description RLIKE' => [], 'hostname RLIKE' => []];

		foreach ([
			[[], 'Supply an IP'],
			[['--id=1,0'], 'positive device IDs'],
			[['--description=missing'], 'matching description (missing)'],
			[['--ip=unknown'], 'matching IP (unknown)'],
		] as [$options, $message]) {
			self::assertStringContainsString($message, $this->command(1, 'device:remove', '--confirm', ...$options)->errors);
		}
		self::assertSame([], Device::$removed);
	}

	public function testRemoveCombinesSelectorsAndOnlyRemovesMatchedIdsOnConfirmation(): void {
		define('Cacti\Console\Command\POLLER_ID', 2);
		Device::$rows = [
			'description RLIKE'  => static fn ($params) => $params === ['Gate', '%Gate%'] ? [['id' => 42]] : [],
			'hostname RLIKE'     => static fn ($params) => $params === ['edge', '%edge%'] ? [['id' => 13]] : [],
			'id IN (?, ?, ?, ?)' => static fn ($params) => $params === [42, 13, '7', '99'] ? [
				self::HOST, ['id' => 13, 'hostname' => 'edge.example.org', 'description' => 'Edge'],
				['id' => 7, 'hostname' => 'switch.example.org', 'description' => 'Switch'],
			] : [],
		];
		$args    = ['device:remove', '--id=7,99', '--ip=edge', '--description=Gate', '--debug'];
		$preview = $this->command(0, ...$args);
		self::assertStringContainsString('Gateway', $preview->output);
		self::assertStringContainsString('edge.example.org', $preview->output);
		self::assertStringContainsString('Switch', $preview->output);
		self::assertStringContainsString('--confirm', $preview->errors);
		self::assertSame([], Device::$removed);
		self::assertSame(['switch'], Device::$actions);
		self::assertStringContainsString('description', Device::$logs[0]);
		self::assertStringContainsString('IP', Device::$logs[1]);

		$removed = $this->command(0, ...[...$args, '--confirm']);
		self::assertSame([[42, 13, 7]], Device::$removed);
		self::assertStringContainsString('Removing devices with ids: 42, 13, 7', $removed->output);
		self::assertStringContainsString('Success - removed device-ids: 42, 13, 7', $removed->output);
		self::assertStringContainsString('Device ID: 7, Hostname: switch.example.org, Description: Switch', end(Device::$logs));
	}

	public function testRemoveReportsEmptyResultsAndApiFailures(): void {
		Device::$rows = ['id IN' => []];
		$run          = $this->command(0, '--verbose', 'device:remove', '--id=42', '--confirm');
		self::assertStringContainsString('No devices found', $run->output);
		self::assertSame([], Device::$removed);
		Device::$rows       = ['id IN' => [self::HOST]];
		Device::$errors     = ['remove failed'];
		$run                = $this->command(1, 'device:remove', '--id=42', '--confirm', '--quiet');
		self::assertStringContainsString('Failed to remove devices', $run->errors);
		self::assertSame('', $run->output);
		self::assertSame([], Device::$logs);
	}

	public function testTemplateRefreshRequiresBothSelectorsAndAnExistingTemplate(): void {
		$cmd      = 'device:update-template';
		$this->command(0, $cmd, '--list-host-templates');
		self::assertSame([['templates', [8 => 'Router', 9 => 'Switch']]], Device::$actions);
		self::assertStringContainsString('specify either a host_id', $this->command(1, $cmd)->errors);
		self::assertStringContainsString('specify a Host Template', $this->command(1, $cmd, '--host-id=42')->errors);
		self::assertStringContainsString('does not exist', $this->command(1, $cmd, '--host-id=all', '--host-template=22')->errors);
		self::assertSame([], Device::$writes);
	}

	public function testRefreshReappliesQueriesAndGraphsAndInvalidatesDeviceTotals(): void {
		define('Cacti\Console\Command\POLLER_ID', 2);
		Device::$rows = [
			'WHERE id = ? AND host_template_id = ?' => static fn ($params) => $params === [42, 8] ? [self::HOST] : [],
			'FROM host_template_snmp_query'         => static fn ($params) => $params === [8] ? [['snmp_query_id' => 4]] : [],
			'FROM host_template_graph'              => static fn ($params) => $params === [8] ? [['graph_template_id' => 6]] : [],
		];
		$run = $this->command(0, 'device:update-template', '--host-id=42', '--host-template-id=8');
		self::assertStringContainsString("Updating Host 'Gateway'", $run->output);
		self::assertStringContainsString("Updating Data Query ID '4'", $run->output);
		self::assertSame([
			['INSERT IGNORE INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (?, ?, ?)', [42, 4, DATA_QUERY_AUTOINDEX_BACKWARDS_UPTIME]],
			['INSERT IGNORE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)', [42, 6]],
		], Device::$writes);
		self::assertSame([
			'switch', ['query', 42, 4], ['device_state', 42, false], ['automation', 42, 6],
			['add_graph_template_to_host', ['host_id' => 42, 'graph_template_id' => 6]],
			['device_state', 42, true], ['update', 'diff'],
		], Device::$actions);
	}

	public function testRefreshAllTargetsOnlyHostsWithTheRequestedTemplate(): void {
		Device::$rows = [
			'FROM host WHERE host_template_id = ?' => static fn ($params) => $params === [8] ? [self::HOST] : [],
			'FROM host_template_snmp_query'        => [],
			'FROM host_template_graph'             => [],
		];
		$run = $this->command(0, 'device:update-template', '--host-id=ALL', '--host-template=8');
		self::assertStringContainsString("Updating Host 'Gateway'", $run->output);
		self::assertSame([], Device::$writes);
		self::assertSame([['device_state', 42, false], ['device_state', 42, true], ['update', 'diff']], Device::$actions);
	}

	public function testCloneIsRestrictedToTheMainCollector(): void {
		define('Cacti\Console\Command\POLLER_ID', 2);
		$run = $this->command(1, 'device-template:clone', '--device-template=8', '--quiet');
		self::assertStringContainsString('main Data Collector only', $run->errors);
		self::assertSame([], Device::$prechecks);
		self::assertSame([], Device::$clones);
	}

	public function testCloneListsAllTemplatesAndSpecificTemplateDetails(): void {
		$cmd                           = 'device-template:clone';
		$GLOBALS['device_classes']     = [3 => 'Network'];
		$template                      = ['id' => 8, 'name' => 'Router', 'class' => 3];
		Device::$rows                  = [
			'FROM host_template ORDER BY name' => [],
			'FROM host_template WHERE id'      => static fn ($params) => $params === [8] ? $template : [],
		];
		self::assertStringContainsString('No Device Templates Found', $this->command(0, $cmd, '--list-all')->output);
		Device::$rows['FROM host_template ORDER BY name'] = [$template];
		$list                                             = $this->command(0, $cmd, '--list-all');
		self::assertStringContainsString('Router', $list->output);
		self::assertStringContainsString('Network', $list->output);
		$one = $this->command(0, $cmd, '--list-template=8');
		self::assertStringContainsString('Id:    8', $one->output);
		self::assertStringContainsString('Name:  Router', $one->output);
		self::assertStringContainsString('Class: Network', $one->output);
		self::assertStringContainsString('Template 9 does not exist', $this->command(1, $cmd, '--list-template=9')->errors);
		self::assertSame([], Device::$clones);
	}

	public function testCloneStopsOnValidationErrorsAndRequiresConfirmation(): void {
		$cmd = 'device-template:clone';
		self::assertStringContainsString('specify a Device Template ID', $this->command(1, $cmd)->errors);
		Device::$errors = ['duplicate name'];
		self::assertStringContainsString('duplicate name', $this->command(1, $cmd, '--device-template=8', '--quiet')->errors);
		Device::$errors = [];
		$aborted        = $this->tester->run([$cmd, '--device-template=8'], ['no']);
		self::assertSame(1, $aborted->status);
		self::assertStringContainsString('does not wish to proceed', $aborted->output);
		self::assertSame([], Device::$clones);
		$confirmed = $this->tester->run([$cmd, '--device-template=8'], ['yes']);
		self::assertSame(0, $confirmed->status);
		self::assertSame([[8, '', 'all', '', 'all', '', 'all', '', '', false, false]], Device::$clones);
	}

	public function testClonePreservesSelectedIdsAndReportsWarningsAndFailure(): void {
		Device::$warnings     = ['Existing script will be reused'];
		Device::$success      = false;
		$run                  = $this->command(1, 'device-template:clone', '--device-template=8', '--device-template-name=Branch',
			'--include-graph-templates=1,2', '--clone-graph-templates=3', '--clone-data-queries=all',
			'--include-data-templates=4', '--suffix=-branch', '--clone-xml', '--clone-scripts', '--quiet');
		self::assertStringContainsString('Existing script will be reused', $run->errors);
		self::assertStringContainsString('Proceeding with Device Template Cloning', $run->output);
		self::assertSame([[8, 'Branch', '1,2', '3', '', 'all', '4', '', '-branch', true, true]], Device::$prechecks);
		self::assertSame(Device::$prechecks, Device::$clones);
	}
}
