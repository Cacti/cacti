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

/*
 * Run cmd.php against a database of its own and print, as JSON, what it wrote
 * to the Cacti log at each log verbosity.
 *
 * The device has three data sources whose data input methods take a password
 * field: a script, a Script Server function and a script that fails. The
 * poller runs from a copy of the entry points in a temporary directory, with
 * a configuration, scripts and a log of its own, so the checkout is not
 * changed. For each verbosity the output holds the number of times the
 * password is in the log and the log lines that name one of the scripts.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

const INPUT_SECRET_VALUE = 'Fld-Value-4821';

if (getenv('INPUT_SECRET_ROOT')) {
	// the child: create the data sources with the unchanged Cacti libraries
	require_once getenv('INPUT_SECRET_ROOT') . '/include/cli_check.php';
	require_once CACTI_PATH_LIBRARY . '/utility.php';
	require_once CACTI_PATH_LIBRARY . '/api_poller.php';

	db_execute_prepared('UPDATE version SET cacti = ?', [CACTI_VERSION]);

	foreach ([
		'path_php_binary'    => PHP_BINARY,
		'path_cactilog'      => CACTI_PATH_BASE . '/log/cacti.log',
		'log_destination'    => '1',
		'poller_type'        => '1',
		'spine_log_level'    => '2',
		'script_timeout'     => '10',
		'automation_enabled' => '',
	] as $name => $value) {
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
	}

	$host_id = sql_save([
		'id'                   => 0,
		'description'          => 'input secret',
		'hostname'             => '127.0.0.1',
		'poller_id'            => 1,
		'availability_method'  => 0,
		'snmp_version'         => 0,
		'snmp_community'       => '',
		'snmp_username'        => '',
		'snmp_password'        => '',
		'snmp_auth_protocol'   => '',
		'snmp_priv_passphrase' => '',
		'snmp_priv_protocol'   => '',
		'snmp_context'         => '',
		'snmp_engine_id'       => '',
		'snmp_port'            => 161,
		'snmp_timeout'         => 500,
		'status'               => 3,
		'disabled'             => '',
	], 'host');

	foreach ([
		'script' => [DATA_INPUT_TYPE_SCRIPT, '<path_php_binary> -q <path_cacti>/scripts/input_secret.php <host> <port> <password> ok'],
		'server' => [DATA_INPUT_TYPE_PHP_SCRIPT_SERVER, '<path_cacti>/scripts/ss_input_secret.php ss_input_secret <host> <port> <password> ok'],
		'failed' => [DATA_INPUT_TYPE_SCRIPT, '<path_php_binary> -q <path_cacti>/scripts/input_secret.php <host> <port> <password> fail'],
	] as $name => [$type, $input_string]) {
		$data_input_id = sql_save(['id' => 0, 'hash' => md5($name), 'name' => $name, 'input_string' => $input_string, 'type_id' => $type], 'data_input');
		$local_data_id = sql_save(['id' => 0, 'data_template_id' => 0, 'host_id' => $host_id], 'data_local');
		$data_id       = sql_save([
			'id'                     => 0,
			'local_data_id'          => $local_data_id,
			'data_input_id'          => $data_input_id,
			'name'                   => $name,
			'name_cache'             => $name,
			'active'                 => 'on',
			'rrd_step'               => 300,
			'data_source_profile_id' => 1,
			'data_source_path'       => '<path_rra>/input_secret_' . $local_data_id . '.rrd',
		], 'data_template_data');

		sql_save(['id' => 0, 'hash' => md5($name . 'out'), 'data_input_id' => $data_input_id, 'name' => 'out', 'data_name' => 'out', 'input_output' => 'out', 'update_rra' => 'on'], 'data_input_fields');
		sql_save(['id' => 0, 'local_data_id' => $local_data_id, 'data_source_name' => 'out', 'rrd_maximum' => 100, 'rrd_minimum' => 0, 'rrd_heartbeat' => 600, 'data_source_type_id' => 1], 'data_template_rrd');

		foreach (['host' => ['hostname', '127.0.0.1'], 'port' => ['', '6379'], 'password' => ['', INPUT_SECRET_VALUE]] as $data_name => [$type_code, $value]) {
			$field_id = sql_save(['id' => 0, 'hash' => md5($name . $data_name), 'data_input_id' => $data_input_id, 'name' => $data_name, 'data_name' => $data_name, 'input_output' => 'in', 'type_code' => $type_code], 'data_input_fields');

			db_execute_prepared('REPLACE INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (?, ?, ?, ?)', [$field_id, $data_id, '', $value]);
		}

		update_poller_cache($local_data_id, true);
	}

	exit(0);
}

$root = dirname(__DIR__, 4);

// the coverage run has the server in CACTI_DQ_DB_* instead
preg_match('/host=([^;]+)(?:;port=(\d+))?/', getenv('CACTI_PROCESS_TEST_DSN') ?: 'host=' . getenv('CACTI_DQ_DB_HOST') . ';port=' . getenv('CACTI_DQ_DB_PORT'), $server);

$hostname = $server[1];
$port     = (int) ($server[2] ?? 3306);
$user     = getenv('CACTI_TEST_MYSQL_USER') ?: 'root';
$password = getenv('CACTI_TEST_MYSQL_PASS') ?: 'root';
$name     = 'input_secret_' . bin2hex(random_bytes(4));
$work     = sys_get_temp_dir() . '/cacti-poll-' . bin2hex(random_bytes(4));
$admin    = new PDO("mysql:host=$hostname;port=$port;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$result   = [];

$run = static function (array $command, array $environment = []) : int {
	$process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $environment + getenv());

	return proc_close($process);
};

$remove = static function (string $directory) use (&$remove) : void {
	foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
		$path = $directory . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			$remove($path);
		} else {
			unlink($path);
		}
	}

	rmdir($directory);
};

try {
	$admin->exec("CREATE DATABASE $name");

	$connection = new PDO("mysql:host=$hostname;port=$port;charset=utf8mb4;dbname=$name", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$connection->exec("SET SESSION sql_mode = ''");
	$statement = $connection->query((string) file_get_contents($root . '/cacti.sql'));

	while ($statement->nextRowset()) {
	}

	$statement->closeCursor();

	// include/global.php reads the configuration beside itself, and the entry
	// points load it from beside themselves, so those are copied; the rest of
	// the tree is linked
	foreach (['include', 'scripts', 'log', 'rra', 'cache', 'plugins'] as $directory) {
		mkdir($work . '/' . $directory, 0700, true);
	}

	foreach (array_diff((array) scandir($root), ['.', '..', 'include', 'scripts', 'log', 'rra', 'cache', 'plugins']) as $entry) {
		if (is_dir($root . '/' . $entry)) {
			symlink($root . '/' . $entry, $work . '/' . $entry);
		} elseif ($entry === 'cmd.php' || $entry === 'script_server.php') {
			copy($root . '/' . $entry, $work . '/' . $entry);
		}
	}

	foreach (array_diff((array) scandir($root . '/include'), ['.', '..', 'config.php']) as $entry) {
		if (is_dir($root . '/include/' . $entry)) {
			symlink($root . '/include/' . $entry, $work . '/include/' . $entry);
		} else {
			copy($root . '/include/' . $entry, $work . '/include/' . $entry);
		}
	}

	file_put_contents($work . '/include/config.php', '<?php' . PHP_EOL .
		'$database_type = \'mysql\';' . PHP_EOL .
		'$database_default = ' . var_export($name, true) . ';' . PHP_EOL .
		'$database_hostname = ' . var_export($hostname, true) . ';' . PHP_EOL .
		'$database_username = ' . var_export($user, true) . ';' . PHP_EOL .
		'$database_password = ' . var_export($password, true) . ';' . PHP_EOL .
		'$database_port = ' . $port . ';' . PHP_EOL .
		'$database_retries = 1;' . PHP_EOL .
		'$database_ssl = false;' . PHP_EOL .
		'$database_persist = false;' . PHP_EOL .
		'$poller_id = 1;' . PHP_EOL .
		'$disable_log_rotation = true;' . PHP_EOL);

	file_put_contents($work . '/scripts/input_secret.php', '<?php' . PHP_EOL .
		'if (end($argv) === \'fail\') {' . PHP_EOL .
		'	fwrite(STDERR, \'refused\' . PHP_EOL);' . PHP_EOL .
		'	exit(3);' . PHP_EOL .
		'}' . PHP_EOL .
		'print \'5\';' . PHP_EOL);

	file_put_contents($work . '/scripts/ss_input_secret.php', '<?php' . PHP_EOL .
		'function ss_input_secret($host = \'\', $port = \'\', $password = \'\', $mode = \'\') {' . PHP_EOL .
		'	return \'7\';' . PHP_EOL .
		'}' . PHP_EOL);

	if ($run([PHP_BINARY, __FILE__], ['INPUT_SECRET_ROOT' => $work]) !== 0) {
		throw new RuntimeException('The data sources were not created');
	}

	$setting = $connection->prepare("REPLACE INTO settings (name, value) VALUES ('log_verbosity', ?)");

	foreach (['low' => 2, 'medium' => 3, 'debug' => 5] as $label => $verbosity) {
		$setting->execute([$verbosity]);
		file_put_contents($work . '/log/cacti.log', '');

		$status = $run([PHP_BINARY, '-q', $work . '/cmd.php', '--poller=1', '--first=1', '--last=1']);
		$log    = (string) file_get_contents($work . '/log/cacti.log');
		$lines  = [];

		foreach (explode(PHP_EOL, $log) as $line) {
			if (str_contains($line, 'input_secret')) {
				// leave out the time and the parts that differ from run to run
				$line    = preg_replace(['/^\S+ \S+ - /', '/\b(PID|CTR|TT)\[[\d.]+\]/'], ['', '$1[n]'], $line);
				$lines[] = str_replace([$work, PHP_BINARY], ['ROOT', 'PHP'], (string) $line);
			}
		}

		sort($lines);

		$result[$label] = ['status' => $status, 'secret' => substr_count($log, INPUT_SECRET_VALUE), 'lines' => $lines];
	}

	print json_encode($result) . PHP_EOL;
} finally {
	$admin->exec("DROP DATABASE IF EXISTS $name");

	if (is_dir($work)) {
		$remove($work);
	}
}
