<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

use Cacti\Console\Command\DeviceFixture as Device;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Testing\TestRun;
use Cacti\Console\Verbosity;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Helpers/NativeCommands.php';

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
		$this->tester                       = native_console_tester(dirname(__DIR__, 3));
		$GLOBALS['snmp_auth_protocols']     = ['SHA' => 'SHA', '[None]' => 'None'];
		$GLOBALS['snmp_priv_protocols']     = ['AES' => 'AES', '[None]' => 'None'];
		Device::$rows                       = ['SELECT * FROM host WHERE id' => static fn ($params) => $params === [42] ? self::HOST : []];
	}

	private function command(int $expected, string ...$args): TestRun {
		$run = $this->tester->run(array_values($args));
		self::assertSame($expected, $run->status, implode(' ', $args) . "\n" . $run->errors . $run->output);

		return $run;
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
		// the community is a credential, so the message only says that one is set
		self::assertStringContainsString('Changing device-id: 42 to Switch (sw.example.org) as "Switch" using SNMP v2 with a community string set', $run->output);
		self::assertStringNotContainsString('"test"', $run->output . $run->errors);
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
		$run          = $this->tester->run(['device:remove', '--id=42', '--confirm'], verbosity: Verbosity::Medium);
		self::assertSame(0, $run->status, $run->errors . $run->output);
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

}
