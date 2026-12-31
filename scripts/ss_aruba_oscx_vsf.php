<?php

error_reporting(0);

if (!isset($called_by_script_server)) {
	include_once(dirname(__FILE__) . '/../include/cli_check.php');
	include_once(dirname(__FILE__) . '/../lib/snmp.php');

	array_shift($_SERVER['argv']);
	print call_user_func_array('ss_aruba_oscx_vsf', $_SERVER['argv']);
} else {
	include_once(dirname(__FILE__) . '/../lib/snmp.php');
}

function ss_aruba_oscx_vsf($host_id = 0, $object = 'vsf', $cmd = 'index', $what = '', $index = '') {

	$state_table = array(
		'not_present'           => 1,
		'booting'               => 2,
		'ready'                 => 3,
		'version_mismatch'      => 4,
		'communication_failure' => 5,
		'in_other_fragment'     => 6
		);

	$oids['vsf_standalone'] = array(
		'index'  => '.1.3.6.1.4.1.47196.4.1.1.3.22.1.0.1.1.3',
		'name'   => '.1.3.6.1.2.1.1.5',
		// fake state = snmp answer = state ok
		'cpu'    => '.1.3.6.1.4.1.47196.4.1.1.3.22.1.0.1.1.3',
		'memory' => '.1.3.6.1.4.1.47196.4.1.1.3.22.1.0.1.1.4',
		'uptime' => '.1.3.6.1.2.1.1.3'
	);

	$oids['vsf_member'] = array(
		'index'  => '.1.3.6.1.4.1.47196.4.1.1.3.10.0.3.1.7',
		'name'   => '.1.3.6.1.4.1.47196.4.1.1.3.10.0.3.1.7',
		'state'  => '.1.3.6.1.4.1.47196.4.1.1.3.10.0.3.1.3',
		'cpu'    => '.1.3.6.1.4.1.47196.4.1.1.3.10.0.3.1.9',
		'memory' => '.1.3.6.1.4.1.47196.4.1.1.3.10.0.3.1.10',
		'uptime' => '.1.3.6.1.4.1.47196.4.1.1.3.10.0.3.1.11'
	);

	$vsf_standalone = true;

	if (empty($host_id) || $host_id === NULL || !is_numeric($host_id))  {
		return 'U';
	}

	$host = db_fetch_row_prepared('SELECT *
		FROM host
		WHERE id = ?',
		array($host_id));

	// is it standalone switch or VSF stack member?
	if ($object == 'vsf') {
		$members = cacti_snmp_walk(
			$host['hostname'],
			$host['snmp_community'],
			$oids['vsf_member']['index'],
			$host['snmp_version'],
			$host['snmp_username'],
			$host['snmp_password'],
			$host['snmp_auth_protocol'],
			$host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'],
			$host['snmp_context'],
			$host['snmp_port'],
			$host['snmp_timeout'],
			$host['ping_retries'],
			SNMP_POLLER,
			$host['snmp_engine_id']
		);

		$vsf_standalone = (cacti_sizeof($members) <= 1);
		$oids['vsf'] = $vsf_standalone ? $oids['vsf_standalone'] : $oids['vsf_member'];
	}

	if ($cmd == 'index') {

		if ($vsf_standalone && $object == 'vsf') {
			print '1' . PHP_EOL;
		} else {

			$return_arr  = cacti_snmp_walk($host['hostname'],
				$host['snmp_community'],
				current($oids[$object]),
				$host['snmp_version'],
				$host['snmp_username'],
				$host['snmp_password'],
				$host['snmp_auth_protocol'],
				$host['snmp_priv_passphrase'],
				$host['snmp_priv_protocol'],
				$host['snmp_context'],
				$host['snmp_port'],
				$host['snmp_timeout'],
				$host['ping_retries'],
				SNMP_POLLER,
				$host['snmp_engine_id']);

			foreach ($return_arr as $key=>$value) {
				$parts = explode('.', $value['oid']);
				$count = cacti_sizeof($parts);
				$index = $parts[$count-1];

				print $index . PHP_EOL;
			}
		}
	} elseif ($cmd == 'num_index') {

		if ($vsf_standalone && $object == 'vsf') {
			print '1' . PHP_EOL;
		} else {

		print cacti_sizeof(cacti_snmp_walk($host['hostname'],
			$host['snmp_community'],
			current($oids[$object]),
			$host['snmp_version'],
			$host['snmp_username'],
			$host['snmp_password'],
			$host['snmp_auth_protocol'],
			$host['snmp_priv_passphrase'],
			$host['snmp_priv_protocol'],
			$host['snmp_context'],
			$host['snmp_port'],
			$host['snmp_timeout'],
			$host['ping_retries'],
			SNMP_POLLER,
			$host['snmp_engine_id']));
		}
	} elseif ($cmd == 'query') {

		// fake state for standalone switch
		if ($vsf_standalone && $object == 'vsf' && $what == 'state') {
			print '1:3' . PHP_EOL;
		} else {

			$return_arr  = cacti_snmp_walk($host['hostname'],
				$host['snmp_community'],
				$oids[$object][$what],
				$host['snmp_version'],
				$host['snmp_username'],
				$host['snmp_password'],
				$host['snmp_auth_protocol'],
				$host['snmp_priv_passphrase'],
				$host['snmp_priv_protocol'],
				$host['snmp_context'],
				$host['snmp_port'],
				$host['snmp_timeout'],
				$host['ping_retries'],
				SNMP_POLLER,
				$host['snmp_engine_id']);

				foreach ($return_arr as $key=>$value) {
					$parts = explode('.', $value['oid']);
					$count = cacti_sizeof($parts);

					if ($object == 'vsf') {
						if ($vsf_standalone) {
							$index = 1;
						} else {
							$index = $parts[$count-1];
						}
					}

					// ok = fan, normal = tempsensor
					if ($what == 'state') {
						print $index . ':' . $state_table[$value['value']] . PHP_EOL;
					} elseif ($what == 'actual') {
						print $index . ':' . $value['value'] . PHP_EOL;
					} else {
						print $index . ':' . $value['value'] . PHP_EOL;
					}
				}
			}
	} elseif ($cmd == "get") {

		// fake for standalone device
		if ($vsf_standalone && $object == 'vsf') {
			if ($what == 'state') {
				return 3;
			} else {
			$return_val = cacti_snmp_getnext($host['hostname'],
				$host['snmp_community'],
				$oids[$object][$what],
				$host['snmp_version'],
				$host['snmp_username'],
				$host['snmp_password'],
				$host['snmp_auth_protocol'],
				$host['snmp_priv_passphrase'],
				$host['snmp_priv_protocol'],
				$host['snmp_context'],
				$host['snmp_port'],
				$host['snmp_timeout'],
				$host['ping_retries'],
				SNMP_POLLER,
				$host['snmp_engine_id']);
			}
		} else {
			$return_val = cacti_snmp_get($host['hostname'],
				$host['snmp_community'],
				$oids[$object][$what] . '.' . $index,
				$host['snmp_version'],
				$host['snmp_username'],
				$host['snmp_password'],
				$host['snmp_auth_protocol'],
				$host['snmp_priv_passphrase'],
				$host['snmp_priv_protocol'],
				$host['snmp_context'],
				$host['snmp_port'],
				$host['snmp_timeout'],
				$host['ping_retries'],
				SNMP_POLLER,
				$host['snmp_engine_id']);
		}
		
		if ($what == 'state') {
			return $state_table[$return_val];
		} elseif ($what == 'actual') {
			return $return_val;
		} else {
			return $return_val;
		}
	}
}

?>