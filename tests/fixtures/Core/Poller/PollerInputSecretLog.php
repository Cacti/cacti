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
 *
 * A second set of data sources, INPUT_SECRET_CASES, takes the values and the
 * input strings that are hard to mask, each as a script and as a Script
 * Server function. Their scripts record the arguments that they receive. The
 * output holds the values that are in the log lines of the poller (logged)
 * and in those of the Script Server itself (server), the recorded arguments
 * (ran) and the log lines of the cases whose script repeats its value or
 * whose data input method was changed after the poller cache was built.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

const INPUT_SECRET_VALUE = 'Fld-Value-4821';

// case => the fields of the input string, the custom data of the data source
// (a field that is not listed has none), and the change that is made to the
// data input method after the poller cache is built: other fields, other text
// in the input string, or an input field that is removed; with query, the data
// source is marked as one of a Data Query, whose commands no method produces
const INPUT_SECRET_CASES = [
	'quote'     => ['<host> <password>', ['host' => '127.0.0.1', 'password' => "it's 'Tok01Zq' x"]],
	'dquote'    => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'say "Tok02Zq" x']],
	'spaces'    => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'two Tok03Zq words']],
	'dollar'    => ['<host> <password>', ['host' => '127.0.0.1', 'password' => '$HOME$(id)Tok04Zq']],
	'backslash' => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'Tok05Zq\\back\\']],
	'newline'   => ['<host> <password>', ['host' => '127.0.0.1', 'password' => "Tok06Zq\nTok07Zq"]],
	'empty'     => ['<host> <password> <port>', ['host' => '127.0.0.1', 'password' => '', 'port' => '6379']],
	'blank'     => ['<host> <port> <password>', ['host' => '127.0.0.1', 'port' => '', 'password' => 'Tok08Zq']],
	'absent'    => ['<host> <port> <password>', ['host' => '127.0.0.1', 'password' => 'Tok09Zq']],
	'first'     => ['<password> <host> <port>', ['host' => '127.0.0.1', 'port' => '6379', 'password' => 'Tok10Zq']],
	'last'      => ['<host> <port> <password>', ['host' => '127.0.0.1', 'port' => '6379', 'password' => 'Tok11Zq']],
	'two'       => ['<password> <host> <api_token>', ['host' => '127.0.0.1', 'password' => 'Tok12Zq', 'api_token' => 'Tok13Zq']],
	'stale'     => ['<password> <host>', ['host' => '127.0.0.1', 'password' => 'Tok14Zq'], ['fields' => '<host> <port> <password>']],
	'echo'      => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'Tok15Zq']],
	'short'     => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'zq9']],
	'pair'      => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'Tok16Zq']],
	'moved'     => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'Tok17Zq'], ['replace' => ['secret_case.php' => 'secret_moved.php']]],
	'dropped'   => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'Tok18Zq'], ['remove' => 'password']],
	'prefix'    => ['<host> <password>', ['host' => '127.0.0.1', 'password' => 'Tok19Zq'], ['replace' => ['<path_php_binary> -q ' => '/usr/bin/env php ', '<path_cacti>/scripts/ss_' => '/opt/cacti/scripts/ss_']]],
	'dq'        => ['<host> <port>', ['host' => '127.0.0.1', 'port' => 'eth0'], ['replace' => ['secret_case.php' => 'secret_query.php'], 'query' => true]],
];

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

	// a data input method with its input fields, and one data source with its custom data
	$create = static function (string $name, int $type, string $input_string, array $values, array $fields) use ($host_id) : int {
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

		foreach ($fields as $data_name) {
			$field_id = sql_save(['id' => 0, 'hash' => md5($name . $data_name), 'data_input_id' => $data_input_id, 'name' => $data_name, 'data_name' => $data_name, 'input_output' => 'in', 'type_code' => $data_name === 'host' ? 'hostname' : ''], 'data_input_fields');

			if (isset($values[$data_name])) {
				db_execute_prepared('REPLACE INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (?, ?, ?, ?)', [$field_id, $data_id, '', $values[$data_name]]);
			}
		}

		update_poller_cache($local_data_id, true);

		return $data_input_id;
	};

	$values = ['host' => '127.0.0.1', 'port' => '6379', 'password' => INPUT_SECRET_VALUE];

	$create('script', DATA_INPUT_TYPE_SCRIPT, '<path_php_binary> -q <path_cacti>/scripts/input_secret.php <host> <port> <password> ok', $values, array_keys($values));
	$create('server', DATA_INPUT_TYPE_PHP_SCRIPT_SERVER, '<path_cacti>/scripts/ss_input_secret.php ss_input_secret <host> <port> <password> ok', $values, array_keys($values));
	$create('failed', DATA_INPUT_TYPE_SCRIPT, '<path_php_binary> -q <path_cacti>/scripts/input_secret.php <host> <port> <password> fail', $values, array_keys($values));

	foreach (INPUT_SECRET_CASES as $case => $definition) {
		foreach ([
			DATA_INPUT_TYPE_SCRIPT            => '<path_php_binary> -q <path_cacti>/scripts/secret_case.php ' . $case . ' ',
			DATA_INPUT_TYPE_PHP_SCRIPT_SERVER => '<path_cacti>/scripts/ss_secret_case.php ss_secret_case ' . $case . ' ',
		] as $type => $script) {
			$data_input_id = $create($case . $type, $type, $script . $definition[0], $definition[1], ['host', 'port', 'password', 'api_token']);

			// the poller cache keeps the command of the first input string
			if (isset($definition[2])) {
				$replace = $definition[2]['replace'] ?? [];
				$changed = str_replace(array_keys($replace), array_values($replace), $script . ($definition[2]['fields'] ?? $definition[0]));

				db_execute_prepared('UPDATE data_input SET input_string = ? WHERE id = ?', [$changed, $data_input_id]);
				db_execute_prepared('DELETE FROM data_input_fields WHERE data_input_id = ? AND data_name = ?', [$data_input_id, $definition[2]['remove'] ?? '']);

				if (isset($definition[2]['query'])) {
					db_execute_prepared('UPDATE data_local SET snmp_query_id = 1 WHERE id = (SELECT local_data_id FROM data_template_data WHERE data_input_id = ?)', [$data_input_id]);
				}
			}
		}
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
	$admin->exec("CREATE DATABASE $name"); // NOSONAR: the name is made above from a fixed prefix and hexadecimal digits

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

	// the scripts of the cases record what they are run with; two cases repeat
	// their value in what they write, as a failed login would, and one repeats
	// it in a reply that the poller accepts as a name and a value
	file_put_contents($work . '/scripts/secret_case.php', '<?php' . PHP_EOL .
		'file_put_contents(dirname(__DIR__) . \'/log/args.log\', json_encode(array_merge([\'script\'], array_slice($argv, 1))) . PHP_EOL, FILE_APPEND);' . PHP_EOL .
		'if ($argv[1] === \'echo\' || $argv[1] === \'short\') {' . PHP_EOL .
		'	fwrite(STDERR, \'no login for \' . $argv[3] . PHP_EOL);' . PHP_EOL .
		'	print \'no login for \' . $argv[3];' . PHP_EOL .
		'	exit(3);' . PHP_EOL .
		'}' . PHP_EOL .
		'print $argv[1] === \'pair\' ? \'err:\' . $argv[3] : \'5\';' . PHP_EOL);

	file_put_contents($work . '/scripts/ss_secret_case.php', '<?php' . PHP_EOL .
		'function ss_secret_case($case = \'\', $first = \'\', $second = \'\', $third = \'\') {' . PHP_EOL .
		'	file_put_contents(dirname(__DIR__) . \'/log/args.log\', json_encode(array_merge([\'server\'], func_get_args())) . PHP_EOL, FILE_APPEND);' . PHP_EOL .
		'	if ($case === \'pair\') {' . PHP_EOL .
		'		return \'err:\' . $second;' . PHP_EOL .
		'	}' . PHP_EOL .
		'	return $case === \'echo\' || $case === \'short\' ? \'no login for \' . $second : \'7\';' . PHP_EOL .
		'}' . PHP_EOL);

	// what must not be in the log: each value as it was typed and as it is
	// run, and the marker that each value carries
	$needles = [];

	foreach (INPUT_SECRET_CASES as $case => $definition) {
		foreach (['password', 'api_token'] as $data_name) {
			$value = $definition[1][$data_name] ?? '';

			if ($value !== '') {
				preg_match_all('/Tok\d\dZq/', $value, $markers);

				$needles[$case] = array_merge($needles[$case] ?? [], [$value, str_replace("\n", '', $value)], $markers[0]);
			}
		}
	}

	if ($run([PHP_BINARY, __FILE__], ['INPUT_SECRET_ROOT' => $work]) !== 0) {
		throw new RuntimeException('The data sources were not created');
	}

	$setting = $connection->prepare("REPLACE INTO settings (name, value) VALUES ('log_verbosity', ?)");

	foreach (['low' => 2, 'medium' => 3, 'debug' => 5] as $label => $verbosity) {
		$setting->execute([$verbosity]);
		file_put_contents($work . '/log/cacti.log', '');
		file_put_contents($work . '/log/args.log', '');

		$status = $run([PHP_BINARY, '-q', $work . '/cmd.php', '--poller=1', '--first=1', '--last=1']);
		$log    = (string) file_get_contents($work . '/log/cacti.log');
		$lines  = [];
		$cases  = [];
		$parts  = ['poller' => '', 'server' => ''];

		foreach (explode(PHP_EOL, $log) as $line) {
			$case = preg_match('/secret_case\b.*\b(stale|echo|short|pair|moved|dropped|prefix|dq)\b/', $line) === 1;

			// the lines that the Script Server writes itself, and all others
			$parts[preg_match('/^\S+ \S+ - PHPSVR /', $line) === 1 ? 'server' : 'poller'] .= $line . PHP_EOL;

			if ($case || str_contains($line, 'input_secret')) {
				// leave out the time and the parts that differ from run to run
				$line = preg_replace(['/^\S+ \S+ - /', '/\b(PID|CTR|TT)\[[\d.]+\]/'], ['', '$1[n]'], $line);
				$line = str_replace([$work, PHP_BINARY], ['ROOT', 'PHP'], (string) $line);

				if ($case) {
					$cases[] = $line;
				} else {
					$lines[] = $line;
				}
			}
		}

		$logged = [];

		foreach ($parts as $part => $text) {
			$logged[$part] = array_keys(array_filter($needles, static function (array $values) use ($text) : bool {
				return str_replace($values, '', $text) !== $text;
			}));
		}

		$ran = array_filter(explode(PHP_EOL, (string) file_get_contents($work . '/log/args.log')));

		sort($lines);
		sort($cases);
		sort($ran);

		$result[$label] = ['status' => $status, 'secret' => substr_count($log, INPUT_SECRET_VALUE), 'lines' => $lines, 'logged' => $logged['poller'], 'server' => $logged['server'], 'ran' => array_map('json_decode', $ran), 'cases' => $cases];
	}

	print json_encode($result) . PHP_EOL;
} finally {
	$admin->exec("DROP DATABASE IF EXISTS $name"); // NOSONAR: the name is made above from a fixed prefix and hexadecimal digits

	if (is_dir($work)) {
		$remove($work);
	}
}
