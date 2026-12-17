<?php

error_reporting(0);

if (!isset($called_by_script_server)) {
	include_once(dirname(__FILE__) . '/../include/cli_check.php');
	include_once(dirname(__FILE__) . '/../lib/snmp.php');

	array_shift($_SERVER['argv']);
	print call_user_func_array('ss_nimble_alletra_volumes', $_SERVER['argv']);
} else {
	include_once(dirname(__FILE__) . '/../lib/snmp.php');
}

function ss_nimble_alletra_volumes($host_id = 0, $cmd = 'index', $what = '', $index = '') {

	$oids = array(
		'index' => '.1.3.6.1.4.1.37447.1.2.1.2',
		'name'  => '.1.3.6.1.4.1.37447.1.2.1.3',
		'size' => array(
			'low' => '.1.3.6.1.4.1.37447.1.2.1.4',
			'high' => '.1.3.6.1.4.1.37447.1.2.1.5'
		),
		'used' => array(
			'low' => '.1.3.6.1.4.1.37447.1.2.1.6',
			'high' => '.1.3.6.1.4.1.37447.1.2.1.7'
		),
		'data' => array(
			'low' => '.1.3.6.1.4.1.37447.1.2.1.52',
			'high' => '.1.3.6.1.4.1.37447.1.2.1.53'
		),
		'snapshot' => array(
			'low' => '.1.3.6.1.4.1.37447.1.2.1.54',
			'high' => '.1.3.6.1.4.1.37447.1.2.1.55'
		)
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
			$oids['index'],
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
		
	} elseif ($cmd == 'num_index') {

		print cacti_sizeof(cacti_snmp_walk($host['hostname'],
			$host['snmp_community'],
			$oids['index'],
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

		if ($what == 'index' || $what == 'name') {

			$return_arr  = cacti_snmp_walk($host['hostname'],
				$host['snmp_community'],
				$oids[$what],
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

				print $index . ':' . $value['value'] . PHP_EOL;
			
			}
		} else {

			$return_arr_low  = cacti_snmp_walk($host['hostname'],
				$host['snmp_community'],
				$oids[$what]['low'],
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

			$return_arr_high  = cacti_snmp_walk($host['hostname'],
				$host['snmp_community'],
				$oids[$what]['high'],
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

			$low  = array();
			$high = array();

			foreach ($return_arr_low as $value) {
				$parts = explode('.', $value['oid']);
				$index = $parts[count($parts) - 1];
				$number = (string) $value['value'];

				$low[$index] = ctype_digit($number) ? str_pad(decbin((int) $number), 32, '0', STR_PAD_LEFT) : null;
			}

			foreach ($return_arr_high as $value) {
				$parts = explode('.', $value['oid']);
				$index = $parts[count($parts) - 1];
				$number = (string) $value['value'];

				$high[$index] = ctype_digit($number) ? str_pad(decbin((int) $number), 32, '0', STR_PAD_LEFT) : null;
			}

			foreach ($low as $index => $low_bits) {
				if ($low_bits === null || !isset($high[$index])) {
					print $index . ':U' . PHP_EOL;
					continue;
				}

				$long = $high[$index] . $low_bits;

				if ($what == 'data' || $what == 'snapshot') {
					print $index . ':' . bindec($long) . PHP_EOL;
				} else {
					print $index . ':' . bindec($long) * 1000000 . PHP_EOL;
				}
			}
		}
	} elseif ($cmd == "get") {

		if ($what == 'index' || $what == 'name') {

			$return_val_low = cacti_snmp_get($host['hostname'],
				$host['snmp_community'],
				$oids[$what] . '.' . $index,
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

			return $return_val_low;
		} else {

			$return_val_low = cacti_snmp_get($host['hostname'],
				$host['snmp_community'],
				$oids[$what]['low'] . '.' . $index,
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

			$return_val_high = cacti_snmp_get($host['hostname'],
				$host['snmp_community'],
				$oids[$what]['high'] . '.' . $index,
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

			if (!ctype_digit((string) $return_val_low) || !ctype_digit((string) $return_val_high)) {
				return 'U';
			}

			$low  = str_pad(decbin((int)$return_val_low), 32, '0', STR_PAD_LEFT);
			$high = str_pad(decbin((int)$return_val_high), 32, '0', STR_PAD_LEFT);

			if ($what == 'data' || $what == 'snapshot') {
				return bindec($high . $low);
			} else {
				return bindec($high . $low)*1000000;
			}
		}
	}
}

function nimble_alletra_bits($value) {
	$value = trim((string) $value);

	if (!ctype_digit($value)) {
		return null;
	}

	return str_pad(decbin((int) $value), 32, '0', STR_PAD_LEFT);
}


?>