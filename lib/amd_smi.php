<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/exporter.php';

function amd_smi_profile():array {
	static $profile = null;

	if ($profile === null) {
		$text    = file_get_contents(__DIR__ . '/../resource/telemetry/amd_smi_profile.json');
		$data    = is_string($text) ? json_decode($text,true) : null;
		$profile = is_array($data) ? $data : ['fields'=>[]];
	}

	return $profile;
}

/** Local node and assigned poller checks prevent a remote host record reading this collector's GPUs. */
function amd_smi_configuration(int $host_id,int $poller_id,?callable $lookup = null):?array {
	if ($host_id < 1 || $poller_id < 1) {
		return null;
	}
	$lookup ??= static function (int $id,string $key):array|false {
		$row = db_fetch_row_prepared('SELECT h.hostname,h.poller_id,s.value FROM host h INNER JOIN settings s ON s.name = ? WHERE h.id = ?',[$key, $id]);

		return is_array($row) ? $row : false;
	};
	$row = $lookup($host_id,'path_amd_smi_' . $host_id);

	if (!is_array($row) || !isset($row['hostname'],$row['poller_id'],$row['value']) || (int)$row['poller_id'] !== $poller_id || !is_string($row['value'])) {
		return null;
	}
	$config = json_decode($row['value'],true);

	return is_array($config) && amd_smi_validate_config($config) && $row['hostname'] === $config['node'] ? $config : null;
}

function amd_smi_validate_config(array $config):bool {
	$keys = array_keys($config);
	sort($keys);

	return $keys                                                                       === ['binary', 'max_devices', 'node', 'schema', 'timeout_ms'] &&
		$config['schema']                                                                 === 'rocm-7.1.0' && is_string($config['binary']) && str_starts_with($config['binary'],'/') &&
		!preg_match('/[\x00-\x1f\x7f]/',$config['binary']) && realpath($config['binary']) === $config['binary'] && is_file($config['binary']) && is_executable($config['binary']) &&
		is_string($config['node']) && $config['node'] !== '' && $config['node']           === gethostname() &&
		is_int($config['max_devices']) && $config['max_devices'] >= 1 && $config['max_devices'] <= 8 &&
		is_int($config['timeout_ms']) && $config['timeout_ms'] >= 100 && $config['timeout_ms'] <= 750;
}

/**
 * Read-only argv, concurrent pipe draining and finite budgets. Never expose captured diagnostics.
 * @param list<string> $arguments
 */
function amd_smi_run(array $config,array $arguments):?string {
	if (!amd_smi_validate_config($config) || !array_is_list($arguments) || !amd_smi_arguments($arguments)) {
		return null;
	}
	$pipes   = [];
	$process = @proc_open(array_merge([$config['binary']],$arguments),[0=>['file', '/dev/null', 'r'], 1=>['pipe', 'w'], 2=>['pipe', 'w']],$pipes,null,null,['bypass_shell'=>true]);

	if (!is_resource($process)) {
		return null;
	}

	foreach ($pipes as $pipe) {
		stream_set_blocking($pipe,false);
	}
	$deadline   = hrtime(true) + $config['timeout_ms'] * 1000000;
	$output     = '';
	$diagnostic = '';
	$exit       = null;
	$valid      = true;

	try {
		while (true) {
			$read = [];

			foreach ($pipes as $pipe) {
				if (!feof($pipe)) {
					$read[] = $pipe;
				}
			}

			if ($read) {
				$write  = null;
				$except = null;

				if (@stream_select($read,$write,$except,0,10000) === false) {
					$valid = false;

					break;
				}

				foreach ($read as $pipe) {
					$chunk = fread($pipe,8192);

					if ($chunk === false) {
						$valid = false;

						break 2;
					}

					if ($pipe === $pipes[1]) {
						$output .= $chunk;
					} else {
						$diagnostic .= $chunk;
					}

					if (strlen($output) > 1048576 || strlen($diagnostic) > 65536) {
						$valid = false;

						break 2;
					}
				}
			}

			if (!$read) {
				usleep(1000);
			}
			$status = proc_get_status($process);

			if (!is_array($status)) {
				$valid = false;

				break;
			}

			if (!$status['running']) {
				if ($status['exitcode'] >= 0) {
					$exit = $status['exitcode'];
				}

				if (!$read || feof($pipes[1]) && feof($pipes[2])) {
					break;
				}
			}

			if (hrtime(true) >= $deadline) {
				$valid = false;

				break;
			}
		}
	} finally {
		if (!$valid) {
			proc_terminate($process,9);
		}

		foreach ($pipes as $pipe) {
			fclose($pipe);
		}
		$closed = proc_close($process);

		if ($closed >= 0) {
			$exit = $closed;
		}
	}

	return $valid && $exit === 0 && $diagnostic === '' && $output !== '' ? $output : null;
}

/** Only the inspected list and one-UUID metric forms are accepted by this provider. */
function amd_smi_arguments(array $args):bool {
	if ($args === ['list', '--json', '--loglevel', 'ERROR']) {
		return true;
	}

	if (count($args) !== 13 || !is_string($args[2] ?? null) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$args[2])) {
		return false;
	}

	return array_slice($args,0,2) === ['metric', '--gpu'] && array_slice($args,3) === ['--json', '--usage', '--power', '--temperature', '--mem-usage', '--ecc', '--pcie', '--fan', '--loglevel', 'ERROR'];
}

/** @return array<string,array<string,string>> */
function amd_smi_parse_list(string $text,string $node,int $maximum):array {
	if (strlen($text) > 1048576 || $maximum < 1 || $maximum > 8) {
		return [];
	}
	$data = json_decode($text,true,32,JSON_BIGINT_AS_STRING);

	if (!is_array($data) || !array_is_list($data) || count($data) > $maximum) {
		return [];
	}
	$rows     = [];
	$uuids    = [];
	$bdfs     = [];
	$packages = [];
	$ordinals = [];

	foreach ($data as $device) {
		if (!is_array($device) || !isset($device['gpu'],$device['uuid'],$device['bdf']) || !is_int($device['gpu']) || $device['gpu'] < 0 || !is_string($device['uuid']) || !is_string($device['bdf'])) {
			return [];
		}
		$uuid = strtolower($device['uuid']);
		$bdf  = strtolower($device['bdf']);

		if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$uuid) || $uuid === '00000000-0000-0000-0000-000000000000' || !preg_match('/^[a-f0-9]{4}:[a-f0-9]{2}:[01][a-f0-9]\.[0-7]$/D',$bdf) || isset($uuids[$uuid]) || isset($bdfs[$bdf]) || isset($ordinals[$device['gpu']])) {
			return [];
		}
		$uuids[$uuid]             = true;
		$bdfs[$bdf]               = true;
		$ordinals[$device['gpu']] = true;
		$package                  = substr($bdf,0,-2);
		$packages[$package]       = ($packages[$package] ?? 0) + 1;
		$index                    = hash('sha256',$node . "\0" . $uuid);
		$rows[$index]             = array_fill_keys(array_filter(array_keys(amd_smi_profile()['fields']),'is_string'),'U') + ['index'=>$index, 'identity'=>$index, 'uuid'=>$uuid, 'name'=>'AMD GPU ' . $uuid, 'bdf'=>$bdf];
	}

	// MI300 partition metrics mix physical power/thermal data with logical usage; do not silently combine scopes.
	foreach ($rows as $index=>$row) {
		if ($packages[substr($row['bdf'],0,-2)] !== 1) {
			unset($rows[$index]);
		}
	}
	ksort($rows);

	return $rows;
}

/** One UUID was selected by argv; the returned ordinal must never become the identity join key. */
function amd_smi_parse_metric(string $text,array $device):array {
	$fields = amd_smi_profile()['fields'];
	$row    = array_fill_keys(array_keys($fields),'U') + $device;
	$data   = strlen($text) <= 1048576 ? json_decode($text,true,32,JSON_BIGINT_AS_STRING) : null;

	if (!is_array($data) || !isset($data['gpu_data']) || !is_array($data['gpu_data']) || !array_is_list($data['gpu_data']) || count($data['gpu_data']) !== 1 || !is_array($data['gpu_data'][0]) || !isset($data['gpu_data'][0]['gpu']) || !is_int($data['gpu_data'][0]['gpu']) || $data['gpu_data'][0]['gpu'] < 0) {
		return $row;
	}

	foreach ($fields as $name=>$definition) {
		$value = $data['gpu_data'][0];

		foreach ($definition['path'] as $part) {
			$value = is_array($value) ? ($value[$part] ?? null) : null;
		}

		if (isset($definition['enum'])) {
			$row[$name] = is_string($value) ? ($definition['enum'][$value] ?? 'U') : 'U';

			continue;
		}

		if ($definition['source_unit'] !== null) {
			if (!is_array($value) || ($value['unit'] ?? null) !== $definition['source_unit'] || !array_key_exists('value',$value)) {
				continue;
			}
			$value = $value['value'];
		}

		if (!is_int($value) && !is_float($value) && !is_string($value)) {
			continue;
		}
		$text = (string)$value;

		if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$|^-(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D',$text) || !is_finite((float)$text) || (float)$text < $definition['min'] || ($definition['max'] !== null && (float)$text > $definition['max'])) {
			continue;
		}

		if ($definition['integer'] && (!ctype_digit($text) || strlen($text) > 20 || (strlen($text) === 20 && strcmp($text,'18446744073709551615') > 0))) {
			continue;
		}
		$row[$name] = $text;
	}

	if ($row['vramTotalMiB'] !== 'U' && $row['vramUsedMiB'] !== 'U' && $row['vramFreeMiB'] !== 'U' && ((float)$row['vramUsedMiB'] > (float)$row['vramTotalMiB'] || (float)$row['vramFreeMiB'] !== (float)$row['vramTotalMiB'] - (float)$row['vramUsedMiB'])) {
		foreach (['vramTotalMiB', 'vramUsedMiB', 'vramFreeMiB'] as $name) {
			$row[$name] = 'U';
		}
	}

	return $row;
}

/** Resident script-server cache only. Administrative discovery processes deliberately share no disk cache. */
final class CactiAmdSmiSnapshots {
	private Closure $configuration;
	private Closure $run;
	private array $hosts = [];
	public function __construct(callable $configuration,callable $run) {
		$this->configuration = Closure::fromCallable($configuration);
		$this->run           = Closure::fromCallable($run);
	}
	public function read(int $host_id,string $index = '',bool $metrics = true,?float $now = null):array {
		if ($host_id < 1 || ($index !== '' && !preg_match('/^[a-f0-9]{64}$/D',$index))) {
			return [];
		}
		$now ??= hrtime(true) / 1000000000;

		if (!isset($this->hosts[$host_id]) || $now >= $this->hosts[$host_id]['expires']) {
			unset($this->hosts[$host_id]);

			if (count($this->hosts) >= 8) {
				unset($this->hosts[array_key_first($this->hosts)]);
			}
			$config                = ($this->configuration)($host_id);
			$text                  = is_array($config) && amd_smi_validate_config($config) ? ($this->run)($config,['list', '--json', '--loglevel', 'ERROR']) : null;
			$devices               = is_array($config) && is_string($text) ? amd_smi_parse_list($text,$config['node'],$config['max_devices']) : [];
			$this->hosts[$host_id] = ['expires'=>$now + 5, 'config'=>$config, 'devices'=>$devices, 'samples'=>[]];
		}
		$host    = &$this->hosts[$host_id];
		$devices = $index === '' ? $host['devices'] : (isset($host['devices'][$index]) ? [$index=>$host['devices'][$index]] : []);

		if (!$metrics) {
			return $devices;
		}

		foreach ($devices as $key=>$device) {
			if (!array_key_exists($key,$host['samples'])) {
				$args                  = ['metric', '--gpu', $device['uuid'], '--json', '--usage', '--power', '--temperature', '--mem-usage', '--ecc', '--pcie', '--fan', '--loglevel', 'ERROR'];
				$raw                   = ($this->run)($host['config'],$args);
				$host['samples'][$key] = amd_smi_parse_metric(is_string($raw) ? $raw : '',$device);
			}
			$devices[$key] = $host['samples'][$key];
		}

		return $devices;
	}
}
