<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Help;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/change_device.php (device:change).
 */
final class ChangeDeviceCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Change Device Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'device:change',
			Text::__('Modify properties of an existing Cacti device.'),
			'change_device',
			[
				new Setting('id', Text::__('Target device ID.'), 'ID', '0'),
				...DeviceOptions::settings(),
				new Flag('proxy', Text::__('Allow adding a second host with the same IP.')),
				new Flag('quiet', Text::__('Suppress verbose output.'), ['q']),
				new Flag('debug', Text::__('Enable debug mode.'), ['d']),
			],
			// change_device.php --version=N sets the SNMP version
			'snmp-version'
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		// change_device.php printed its help when it was given nothing
		if (InvocationArgv::toArgv($in) === []) {
			$out->result(implode("\n", Help::command('cacti', $this->spec())));

			return 0;
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_device.php';
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';
		require_once CACTI_PATH_LIBRARY . '/api_tree.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/snmp.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';

		$deviceId = filter_var($in->setting('id'), FILTER_VALIDATE_INT);

		if ($deviceId === false || $deviceId <= 0) {
			$out->fail('ERROR: --id is mandatory parameter.');

			return 1;
		}

		$host = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$deviceId]);

		if (!is_array($host) || !cacti_sizeof($host)) {
			$out->fail("ERROR: device-id $deviceId not found.");

			return 1;
		}

		$overrides = $this->collectOverrides($in, $out);

		if ($overrides === null) {
			return 1;
		}

		$host = array_merge($host, $overrides);

		if (isset($overrides['ip'])) {
			$host['hostname'] = $overrides['ip'];
		}

		$hostTemplates = getHostTemplates();

		if (!isset($hostTemplates[$host['host_template_id']])) {
			$out->fail('ERROR: Unknown template id (' . $host['host_template_id'] . ')');

			return 1;
		}

		if ($host['description'] === '' || $host['hostname'] === '') {
			$out->fail('ERROR: Device description and hostname/IP cannot be empty.');

			return 1;
		}

		$snmpVersion = filter_var($host['snmp_version'], FILTER_VALIDATE_INT);

		if ($snmpVersion === false || $snmpVersion < 0 || $snmpVersion > 3) {
			$out->fail("Invalid snmp version ({$host['snmp_version']})");

			return 1;
		}

		if ($snmpVersion > 0) {
			if ((int) $host['snmp_port'] <= 1 || (int) $host['snmp_port'] > 65534) {
				$out->fail('ERROR: Invalid port.  Valid values are from 1-65534');

				return 1;
			}

			if ((int) $host['snmp_timeout'] <= 0 || (int) $host['snmp_timeout'] > 20000) {
				$out->fail('ERROR: Invalid timeout.  Valid values are from 1 to 20000');

				return 1;
			}
		}

		$securityLevel = cacti_strtolower(trim((string) $in->setting('security-level')));

		if ($snmpVersion < 3) {
			if ($securityLevel !== '') {
				$out->fail('ERROR: --security-level is only valid with SNMP version 3');

				return 1;
			}
		} else {
			global $snmp_auth_protocols, $snmp_priv_protocols;

			if ($host['snmp_auth_protocol'] !== '' && !array_key_exists($host['snmp_auth_protocol'], $snmp_auth_protocols)) {
				$out->fail("ERROR: Invalid SNMP auth protocol ({$host['snmp_auth_protocol']}).  Valid values are " . implode(', ', array_keys($snmp_auth_protocols)));

				return 1;
			}

			if ($host['snmp_priv_protocol'] !== '' && !array_key_exists($host['snmp_priv_protocol'], $snmp_priv_protocols)) {
				$out->fail("ERROR: Invalid SNMP priv protocol ({$host['snmp_priv_protocol']}).  Valid values are " . implode(', ', array_keys($snmp_priv_protocols)));

				return 1;
			}

			if ($securityLevel === 'noauthnopriv') {
				$host['snmp_auth_protocol']   = '[None]';
				$host['snmp_password']        = '';
				$host['snmp_priv_protocol']   = '[None]';
				$host['snmp_priv_passphrase'] = '';
			} elseif ($securityLevel === 'authnopriv') {
				if ($host['snmp_auth_protocol'] === '' || $host['snmp_auth_protocol'] === '[None]') {
					$out->fail('ERROR: For SNMP security level authNoPriv, you must supply an auth protocol other than [None]');

					return 1;
				}

				$host['snmp_priv_protocol']   = '[None]';
				$host['snmp_priv_passphrase'] = '';
			} elseif ($securityLevel === 'authpriv') {
				if ($host['snmp_auth_protocol']   === '' || $host['snmp_auth_protocol'] === '[None]'
					|| $host['snmp_priv_protocol']   === '' || $host['snmp_priv_protocol'] === '[None]'
					|| $host['snmp_priv_passphrase'] === '') {
					$out->fail('ERROR: For SNMP security level authPriv, you must supply an auth protocol, priv protocol and priv passphrase');

					return 1;
				}
			} elseif ($securityLevel !== '') {
				$out->fail('ERROR: SNMP security level incorrect. Correct values are noAuthNoPriv, authNoPriv or authPriv.');

				return 1;
			}

			if ($host['snmp_username'] === '') {
				$out->fail('ERROR: When using snmpv3 you must supply an username');

				return 1;
			}

			if ($host['snmp_auth_protocol'] !== '[None]' && $host['snmp_password'] === '') {
				$out->fail('ERROR: When using snmpv3 with an auth protocol you must supply a password');

				return 1;
			}
		}

		$quietMode = $in->flag('quiet');

		if (!$quietMode) {
			$template = $hostTemplates[$host['host_template_id']];
			$out->line("Changing device-id: $deviceId to {$host['description']} ({$host['hostname']}) as \"$template\" using SNMP v$snmpVersion " . self::credentials($host));
		}

		$hostId = api_device_save(
			$deviceId,
			(int) $host['host_template_id'],
			(string) $host['description'],
			(string) $host['hostname'],
			(string) $host['snmp_community'],
			$snmpVersion,
			(string) $host['snmp_username'],
			(string) $host['snmp_password'],
			(int) $host['snmp_port'],
			(int) $host['snmp_timeout'],
			(string) $host['disabled'],
			(int) $host['availability_method'],
			(int) $host['ping_method'],
			(int) $host['ping_port'],
			(int) $host['ping_timeout'],
			(int) $host['ping_retries'],
			(string) $host['notes'],
			(string) $host['snmp_auth_protocol'],
			(string) $host['snmp_priv_passphrase'],
			(string) $host['snmp_priv_protocol'],
			(string) $host['snmp_context'],
			(string) $host['snmp_engine_id'],
			(int) $host['max_oids'],
			(int) $host['device_threads'],
			(int) $host['poller_id'],
			(int) $host['site_id'],
			(string) $host['external_id'],
			(string) $host['location'],
			(int) $host['bulk_walk_size'],
			(int) $host['snmp_options'],
			(int) $host['snmp_retries']
		);

		if (is_error_message() || (int) $hostId !== $deviceId) {
			$out->fail("ERROR: Failed to change this device ($deviceId-$hostId)");

			return 1;
		}

		if (!$quietMode) {
			$out->result('Success');
		}

		return 0;
	}

	/**
	 * What the device is polled with, without its passwords.
	 *
	 * @param array<string, mixed> $host
	 */
	private static function credentials(array $host): string {
		if ((int) $host['snmp_version'] !== 3) {
			return 'with a community string set';
		}

		if ($host['snmp_auth_protocol'] === '[None]') {
			$level = 'noAuthNoPriv';
		} elseif (in_array($host['snmp_priv_protocol'], ['', '[None]'], true)) {
			$level = "authNoPriv, {$host['snmp_auth_protocol']}";
		} else {
			$level = "authPriv, {$host['snmp_auth_protocol']}/{$host['snmp_priv_protocol']}";
		}

		return "with user \"{$host['snmp_username']}\" ($level)";
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function collectOverrides(Invocation $in, CommandConsole $out): ?array {
		$overrides = [];
		$directMap = [
			'description'  => 'description',
			'ip'           => 'ip',
			'template'     => 'host_template_id',
			'community'    => 'snmp_community',
			'notes'        => 'notes',
			'location'     => 'location',
			'site'         => 'site_id',
			'poller'       => 'poller_id',
			'external-id'  => 'external_id',
			'snmp-version' => 'snmp_version',
			'username'     => 'snmp_username',
			'password'     => 'snmp_password',
			'authproto'    => 'snmp_auth_protocol',
			'privproto'    => 'snmp_priv_protocol',
			'privpass'     => 'snmp_priv_passphrase',
			'context'      => 'snmp_context',
			'engineid'     => 'snmp_engine_id',
			'port'         => 'snmp_port',
			'timeout'      => 'snmp_timeout',
			'retries'      => 'snmp_retries',
			'options'      => 'snmp_options',
			'ping_timeout' => 'ping_timeout',
			'threads'      => 'device_threads',
		];

		foreach ($directMap as $opt => $col) {
			if (!$in->given($opt)) {
				continue;
			}

			$val = trim((string) $in->setting($opt));

			if (in_array($opt, ['site', 'poller', 'template'], true) && (filter_var($val, FILTER_VALIDATE_INT) === false || (int) $val < 0)) {
				$out->fail("Invalid $opt ID ($val)");

				return null;
			}

			$overrides[$col] = $val;
		}

		$disable = trim((string) $in->setting('disable'));

		if ($in->given('disable')) {
			if (!in_array($disable, ['1', '0', 'on', 'off'], true)) {
				$out->fail("Invalid disable flag ($disable)");

				return null;
			}

			$overrides['disabled'] = $disable === '1' || $disable === 'on' ? 'on' : '';
		}

		$avail = (string) $in->setting('avail');

		if ($avail !== '') {
			$mapped = match ($avail) {
				'none'       => '0',
				'ping'       => AVAIL_PING,
				'snmp'       => AVAIL_SNMP,
				'pingsnmp'   => AVAIL_SNMP_AND_PING,
				'pingorsnmp' => AVAIL_SNMP_OR_PING,
				default      => null,
			};

			if ($mapped === null) {
				$out->fail("ERROR: Invalid Availability Parameter: ($avail)");

				return null;
			}

			$overrides['availability_method'] = $mapped;
		}

		$pingMethod = (string) $in->setting('ping_method');

		if ($pingMethod !== '') {
			$mapped = match (cacti_strtolower($pingMethod)) {
				'icmp'  => PING_ICMP,
				'tcp'   => PING_TCP,
				'udp'   => PING_UDP,
				default => null,
			};

			if ($mapped === null) {
				$out->fail("ERROR: Invalid Ping Method: ($pingMethod)");

				return null;
			}

			$overrides['ping_method'] = $mapped;
		}

		foreach (['ping_port' => 'Ping Port', 'ping_retries' => 'Ping Retries', 'max_oids' => 'Max OIDS'] as $opt => $label) {
			$val = (string) $in->setting($opt);

			if ($val !== '') {
				if (!is_numeric($val) || (int) $val <= 0) {
					$out->fail("ERROR: Invalid $label: ($val)");

					return null;
				}

				$overrides[$opt] = (int) $val;
			}
		}

		$bulkWalk = (string) $in->setting('bulk_walk');

		if ($bulkWalk !== '') {
			if (!is_numeric($bulkWalk) || (int) $bulkWalk < -1 || (int) $bulkWalk === 0) {
				$out->fail("ERROR: Invalid Bulk Walk Size: ($bulkWalk)");

				return null;
			}

			$overrides['bulk_walk_size'] = (int) $bulkWalk;
		}

		return $overrides;
	}
}
