<?php

error_reporting(0);

if (!isset($called_by_script_server)) {
	include_once(dirname(__FILE__) . '/../include/cli_check.php');
	include_once(dirname(__FILE__) . '/../lib/snmp.php');

	array_shift($_SERVER['argv']);
	print call_user_func_array('ss_aruba_oscx', $_SERVER['argv']);
} else {
	include_once(dirname(__FILE__) . '/../lib/snmp.php');
}

function ss_aruba_oscx($host_id = 0, $object = 'fan', $cmd = 'index', $what = '', $index = '') {

	// object = fan, temp, ...
	$oids['fan'] = array(
		'index' => '.1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.4',
		'name'  => '.1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.4',
		'state' => '.1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.5',
		'rpm'   => '.1.3.6.1.4.1.47196.4.1.1.3.11.5.1.1.8'
	);

	$oids['temp'] = array(
		'index'  => '.1.3.6.1.4.1.47196.4.1.1.3.11.3.1.1.5',
		'name'   => '.1.3.6.1.4.1.47196.4.1.1.3.11.3.1.1.5',
		'state'  => '.1.3.6.1.4.1.47196.4.1.1.3.11.3.1.1.6',
		'actual' => '.1.3.6.1.4.1.47196.4.1.1.3.11.3.1.1.7'
	);

	$oids['power'] = array(
		'index'  => '.1.3.6.1.4.1.47196.4.1.1.3.11.2.1.1.3',
		'name'   => '.1.3.6.1.4.1.47196.4.1.1.3.11.2.1.1.3',
		'state'  => '.1.3.6.1.4.1.47196.4.1.1.3.11.2.1.1.4',
		'actual' => '.1.3.6.1.4.1.47196.4.1.1.3.11.2.1.1.7'
	);

	if (empty($host_id) || $host_id === NULL || !is_numeric($host_id))  {
		return 'U';
	}

	$host = db_fetch_row_prepared('SELECT *
		FROM host
		WHERE id = ?',
		array($host_id));

	if ($cmd == 'index') {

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

				if ($object == 'power') {
					$index = $parts[$count-2] . '.' . $parts[$count-1];
				} elseif ($object == 'fan') {
					$index = $parts[$count-3] . '.' . $parts[$count-2] . '.' . $parts[$count-1];
				} elseif ($object == 'temp') {
					$index = $parts[$count-4] . '.' . $parts[$count-3] . '.' . $parts[$count-2] . '.' . $parts[$count-1];
				}
				print $index . PHP_EOL;
			}
		
	} elseif ($cmd == 'num_index') {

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
		
	} elseif ($cmd == 'query') {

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

					if ($object == 'power') {
						$index = $parts[$count-2] . '.' . $parts[$count-1];
					} elseif ($object == 'fan') {
						$index = $parts[$count-3] . '.' . $parts[$count-2] . '.' . $parts[$count-1];
					} elseif ($object == 'temp') {
						$index = $parts[$count-4] . '.' .$parts[$count-3] . '.' . $parts[$count-2] . '.' . $parts[$count-1];
					}

					// ok = fan, normal = tempsensor
					if ($what == 'state') {
						if ($object == 'fan' || $object == 'power') {
							print $index . ':' . (strtolower($value['value']) == 'ok' ? '1':'0') . PHP_EOL;
						} elseif ($object == 'temp') {
							print $index . ':' . (strtolower($value['value']) == 'normal' ? '1':'0') . PHP_EOL;
						}
					} elseif ($what == 'actual') {
						if ($object == 'temp') {
							print $index . ':' . ($value['value']/1000) . PHP_EOL;
						} else {
							print $index . ':' . $value['value'] . PHP_EOL;
						}
					} else {
						print $index . ':' . $value['value'] . PHP_EOL;
					}
				}
			
	} elseif ($cmd == "get") {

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
		
		if ($what == 'state') {
			if ($object == 'fan' || $object == 'power') {
				return (strtolower($return_val) == 'ok' ? '1':'0');
			} elseif ($object == 'temp') {
				return (strtolower($return_val) == 'normal' ? '1':'0');
			}
		} elseif ($what == 'actual') {
			if ($object == 'temp') {
				return ($return_val/1000);
			} else {
				return $return_val;
			}
		} else {
			return $return_val;
		}
	}
}

?>