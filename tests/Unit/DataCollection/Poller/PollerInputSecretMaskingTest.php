<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A script or Script Server data input method can take a secret as an input
 * field, for example a password that the user types as a custom data value.
 * The poller logs the command of a data source, and masks such a field by its
 * position in the command.  The production functions are loaded unchanged
 * into a fixture namespace; only logging and the database are replaced, and
 * real processes are run.
 */

namespace CactiPollerInputSecretFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/script_server.php';

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', 'unix');
}

$GLOBALS['input_secret_log']     = [];
$GLOBALS['input_secret_queries'] = 0;

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['input_secret_log'][] = $string;
}

// every line of the functions below is written
function read_config_option($name, $force = false) {
	return $name === 'log_verbosity' ? POLLER_VERBOSITY_DEBUG : '';
}

function get_selective_log_level() : mixed {
	return -1;
}

// the input fields of four data input methods: a script and a Script Server
// function with a secret field, a script without one, and a script whose
// secret field is not in its input string
function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['input_secret_queries']++;
	$GLOBALS['input_secret_conn'] = $db_conn;

	$rows = [];

	foreach ([
		1 => ['<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', ['host' => 'hostname', 'port' => '', 'password' => '']],
		2 => ['<path_cacti>/scripts/ss_in.php ss_in <host> <arg2> <api_token>', ['host' => 'hostname', 'arg2' => 'snmp_community', 'api_token' => '']],
		3 => ['<path_cacti>/scripts/plain.php <host> <port>', ['host' => 'hostname', 'port' => '']],
		4 => ['<path_cacti>/scripts/unused.php <host>', ['host' => 'hostname', 'password' => '']],
		5 => ['<path_cacti>/scripts/ss_plain.php ss_plain <host> <port>', ['host' => 'hostname', 'port' => '']],
	] as $id => [$input_string, $fields]) {
		foreach ($fields as $data_name => $type_code) {
			$rows[] = ['id' => $id, 'input_string' => $input_string, 'data_name' => $data_name, 'type_code' => $type_code];
		}
	}

	return $rows;
}

// the Script Server compares its arguments with the credentials of the devices
function db_fetch_assoc($sql) {
	return [['snmp_community' => 'c0mmunity', 'snmp_password' => 'authpass1', 'snmp_priv_passphrase' => '']];
}

if (!function_exists(__NAMESPACE__ . '\\poller_redact_input_secrets')) {
	foreach (['poller_redact_snmp_secrets', 'poller_input_field_is_secret', 'poller_secret_input_pattern', 'poller_secret_input_key', 'poller_secret_input_methods', 'poller_secret_input_patterns', 'poller_redact_input_secrets', 'poller_redact_input_output', 'poller_log_level_enabled', 'script_server_log_level_enabled', 'exec_poll', 'exec_with_timeout', 'script_server_log_request', 'script_server_log_response', 'script_server_request_secrets', 'script_server_redact_params'] as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/poller.php', $function, __NAMESPACE__);
	}
}

/**
 * The pattern of a data input method whose fields have no special type code.
 *
 * @param string $input_string The input string.
 * @param array  $data_names   The data names of its input fields.
 *
 * @return array The pattern, as poller_redact_input_secrets() takes it.
 */
function input_secret_patterns(string $input_string, array $data_names) : array {
	$fields = [];

	foreach ($data_names as $data_name) {
		$fields[] = ['data_name' => $data_name, 'type_code' => null];
	}

	return [poller_secret_input_pattern($input_string, $fields)];
}

/**
 * Masks a command with the given patterns.
 *
 * @param string $command  The command.
 * @param array  $patterns The patterns from input_secret_patterns().
 * @param bool   $query    Whether the command is that of a Data Query item.
 *
 * @return string The masked command.
 */
function input_secret_mask(string $command, array $patterns, bool $query = false) : string {
	return poller_redact_input_secrets($command, $patterns, $query ? ['snmp_query_id' => '3', 'arg1' => $command] : [])[0];
}

/**
 * Builds a command as get_full_script_path() builds it: each value is quoted,
 * the path tokens are local configuration, and a token that no value resolves
 * is removed.
 *
 * @param string $input_string The input string of the data input method.
 * @param array  $values       The custom data of the data source, by data name.
 *
 * @return string The command of the poller item.
 */
function input_secret_command(string $input_string, array $values) : string {
	$escaped = [];

	foreach ($values as $data_name => $value) {
		$escaped[$data_name] = \cacti_escapeshellarg_cmd($value);
	}

	$escaped += ['path_cacti' => '/var/www/cacti', 'path_snmpget' => '/usr/bin/snmpget', 'path_php_binary' => '/usr/bin/php'];

	return (string) preg_replace('/(<[A-Za-z0-9_]+>)+/', '', \substitute_script_path($input_string, $escaped));
}

beforeEach(function () {
	$GLOBALS['input_secret_log'] = [];
});

test('an input field is secret by its data name or its SNMP credential type code', function (string $data_name, string $type_code, bool $secret) {
	expect(poller_input_field_is_secret($data_name, $type_code))->toBe($secret);
})->with([
	'password'             => ['password', '', true],
	'mixed case'           => ['Password', '', true],
	'passwd'               => ['db_passwd', '', true],
	'passphrase'           => ['passphrase', '', true],
	'pwd'                  => ['pwd', '', true],
	'secret'               => ['client_secret', '', true],
	'token'                => ['api_token', '', true],
	'apikey'               => ['apikey', '', true],
	'api_key'              => ['api_key', '', true],
	'authkey'              => ['authkey', '', true],
	'priv_key'             => ['priv_key', '', true],
	'access key'           => ['aws_access_key_id', '', true],
	'community'            => ['community', '', true],
	'credential'           => ['credentials', '', true],
	'private_key'          => ['private_key', '', true],
	'privatekey'           => ['PrivateKey', '', true],
	'ssh_key'              => ['ssh_key', '', true],
	'sshkey'               => ['sshkey_file', '', true],
	'psk'                  => ['wifi_psk', '', true],
	'bearer'               => ['bearer', '', true],
	'pw'                   => ['pw', '', true],
	'upper case pw'        => ['PW', '', true],
	'cred'                 => ['cred', '', true],
	'creds'                => ['creds', '', true],
	'auth'                 => ['auth', '', true],
	'pass'                 => ['pass', '', true],
	'pass at the end'      => ['db_pass', '', true],
	'authpass'             => ['authpass', '', true],
	'privpass'             => ['PrivPass', '', true],
	'userpass'             => ['userpass', '', true],
	'mypass'               => ['mypass', '', true],
	'pass_word'            => ['pass_word', '', true],
	'token value'          => ['token_value', '', true],
	'community str'        => ['communitystr', '', true],
	'pass with a number'   => ['pass2', '', true],
	'password in a word'   => ['dbpassword', '', true],
	'passcode'             => ['passcode', '', true],
	'pwd at the end'       => ['db_pwd', '', true],
	'token at the end'     => ['access_token', '', true],
	'token alone'          => ['token', '', true],
	'community at the end' => ['snmp_community', '', true],
	'community string'     => ['community_string', '', true],
	'authorization'        => ['Authorization', '', true],
	'auth_header'          => ['auth_header', '', true],
	'http_auth'            => ['http_auth', '', true],
	'basic_auth'           => ['basic_auth', '', true],
	'authpw'               => ['authpw', '', true],
	'privpw'               => ['privpw', '', true],
	'pw suffix'            => ['snmp_pw', '', true],
	'encryption_key'       => ['encryption_key', '', true],
	'shared_key'           => ['shared_key', '', true],
	'client_key'           => ['client_key', '', true],
	'signing_key'          => ['signing_key', '', true],
	'jwt'                  => ['jwt', '', true],
	'otp'                  => ['otp', '', true],
	'snmp_community code'  => ['arg1', 'snmp_community', true],
	'upper case code'      => ['arg1', 'SNMP_PASSWORD', true],
	'priv passphrase code' => ['arg1', 'snmp_priv_passphrase', true],
	'hostname'             => ['hostname', 'hostname', false],
	'port'                 => ['port', '', false],
	'user name code'       => ['username', 'snmp_username', false],
	'auth protocol code'   => ['auth_protocol', 'snmp_auth_protocol', false],
	'key'                  => ['key', '', false],
	'keyspace'             => ['keyspace', '', false],
	'power'                => ['power', '', false],
	'pw in a word'         => ['pwm_channel', '', false],
	'author'               => ['author', '', false],
	'auth in a word'       => ['auth_type', '', false],
	'cred in a word'       => ['credit', '', false],
	'private'              => ['private', '', false],
	'ssh'                  => ['ssh_port', '', false],
	'passive'              => ['passive', '', false],
	'bypass'               => ['bypass', '', false],
	'compass'              => ['compass', '', false],
	'unknown pass word'    => ['overpass', '', true],
	'pass with a suffix'   => ['pass_ro', '', true],
	'pwd with a suffix'    => ['pwd_admin', '', true],
	'token with a suffix'  => ['token_v2', '', true],
	'community suffix'     => ['community_rw', '', true],
	'community_name'       => ['community_name', '', true],
	'excluded, upper case' => ['PassThrough', '', false],
	'excluded with a type' => ['passive', 'snmp_password', true],
	'pass_count'           => ['pass_count', '', false],
	'passthrough'          => ['passthrough', '', false],
	'tokens'               => ['tokens', '', false],
	'token_count'          => ['token_count', '', false],
	'token_type'           => ['token_type', '', false],
	'pwd_dir'              => ['pwd_dir', '', false],
	'comm'                 => ['comm', '', false],
	'cookie'               => ['cookie', '', false],
	'session_id'           => ['session_id', '', false],
	'pin'                  => ['pin', '', false],
	'jwt in a word'        => ['jwt_alg', '', false],
	'otp in a word'        => ['hotplug', '', false],
	'client key id'        => ['client_key_id', '', false],
	'authorization level'  => ['authorization_level', '', false],
	'pw in the middle'     => ['x_pw_len', '', false],
	'section'              => ['section', '', false],
	'index'                => ['index', 'index_value', false],
]);

test('a name that the earlier, broader rule took as secret is still secret unless it is listed as harmless', function () {
	// the rule before the harmless names were listed
	$before   = '/pass|pwd|secret|token|credential|community|bearer|psk|(?:api|auth|priv(?:ate)?|access|ssh)_?key|^(?:pw|creds?|auth)$/i';
	$harmless = ['passive', 'bypass', 'compass', 'passthrough', 'pass_count', 'token_count', 'token_type', 'tokens', 'pwd_dir'];
	$names    = array_merge($harmless, ['pw', 'cred', 'creds', 'auth', 'Password', 'PASSWD', 'snmp_priv_passphrase']);

	// each word of the rule alone, and with the prefixes and suffixes that
	// name a role, a version, a number or a kind
	foreach (['pass', 'password', 'passwd', 'passphrase', 'pwd', 'secret', 'token', 'credential', 'community', 'bearer', 'psk', 'api_key', 'apikey', 'auth_key', 'priv_key', 'private_key', 'access_key', 'ssh_key'] as $word) {
		foreach (['', 'snmp_', 'db', 'my', 'ro_', 'by', 'com', 'x-'] as $prefix) {
			foreach (['', '_ro', '_rw', '_admin', '_v2', '2', '_name', '_string', '_file', '_count', '_type', '_dir', 's', 'ive', 'through', '-1'] as $suffix) {
				$names[] = $prefix . $word . $suffix;
			}
		}
	}

	$lost = [];

	foreach (array_unique($names) as $name) {
		$expected = preg_match($before, $name) === 1 && !in_array(strtolower($name), $harmless, true);

		if ($expected !== poller_input_field_is_secret($name, '')) {
			$lost[] = $name;
		}
	}

	expect(count(array_unique($names)))->toBeGreaterThan(2000)
		->and($lost)->toBe([]);

	foreach ($harmless as $name) {
		expect(poller_input_field_is_secret($name, ''))->toBeFalse();
	}
});

test('a secret field is masked by its position and the rest of the command is unchanged', function (string $secret) {
	$patterns = input_secret_patterns('<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', ['host', 'port', 'password']);
	$command  = "/usr/bin/php -q /var/www/cacti/scripts/in.php 'host1' '6379' " . \cacti_escapeshellarg($secret) . ' ok';

	expect(input_secret_mask($command, $patterns))->toBe("/usr/bin/php -q /var/www/cacti/scripts/in.php 'host1' '6379' '********' ok");
})->with([
	'plain'             => ['s3cr3t-value'],
	'same as the port'  => ['6379'],
	'same as a literal' => ['ok'],
	'one character'     => ['1'],
	'apostrophe'        => ["it's a 'secret'"],
	'double quote'      => ['say "secret"'],
	'backslash'         => ['back\\slash\\'],
	'space'             => ['secret with spaces'],
	'looks like a mask' => ["' '6379' 'x"],
]);

test('an empty secret field stays as it is', function () {
	$patterns = input_secret_patterns('<path_cacti>/scripts/in.php <host> <password> ok', ['host', 'password']);

	expect(input_secret_mask("/c/scripts/in.php 'host1' '' ok", $patterns))->toBe("/c/scripts/in.php 'host1' '' ok");
});

test('a field without a value on the data source does not move the mask', function () {
	$patterns = input_secret_patterns('<path_cacti>/scripts/in.php <host> <port> <password> ok', ['host', 'port', 'password']);

	// get_full_script_path() removes the token of a field that has no value
	expect(input_secret_mask("/c/scripts/in.php 'host1'  'hidden' ok", $patterns))->toBe("/c/scripts/in.php 'host1'  '********' ok")
		->and(input_secret_mask("/c/scripts/in.php  '6379' 'hidden' ok", $patterns))->toBe("/c/scripts/in.php  '6379' '********' ok")
		->and(input_secret_mask("/c/scripts/in.php 'host1' '6379'  ok", $patterns))->toBe("/c/scripts/in.php 'host1' '6379'  ok");
});

test('the path tokens match any installation path', function () {
	$patterns = input_secret_patterns('<path_php_binary> -q <path_cacti>/scripts/in.php <password>', ['password']);

	expect(input_secret_mask("/opt/php 8/bin/php -q /srv/cacti/scripts/in.php 'hidden'", $patterns))->toBe("/opt/php 8/bin/php -q /srv/cacti/scripts/in.php '********'")
		->and(input_secret_mask('C:/php/php.exe -q C:/cacti/scripts/in.php "hid den"', $patterns))->toBe('C:/php/php.exe -q C:/cacti/scripts/in.php "********"');
});

test('a secret field inside a larger word is masked alone', function (string $input_string, string $command, string $masked) {
	expect(input_secret_mask($command, input_secret_patterns($input_string, ['user', 'password'])))->toBe($masked);
})->with([
	'option value'    => ['<path_cacti>/scripts/x.sh --user=<user> --password=<password>', "/c/scripts/x.sh --user='bob' --password='hidden'", "/c/scripts/x.sh --user='bob' --password='********'"],
	'template quotes' => ['<path_cacti>/scripts/x.sh "<user>" "<password>"', "/c/scripts/x.sh 'bob' 'hidden'", "/c/scripts/x.sh 'bob' '********'"],
	'quoted prefix'   => ['<path_cacti>/scripts/x.sh "<user>:<password>"', "/c/scripts/x.sh \"\"'bob'\":\"'hidden'\"\"", "/c/scripts/x.sh \"\"'bob'\":\"'********'\"\""],
	'two secrets'     => ['<path_cacti>/scripts/x.sh <password> <user> <password>', "/c/scripts/x.sh 'hidden' 'bob' 'hidden'", "/c/scripts/x.sh '********' 'bob' '********'"],
]);

test('the commands built by the template substitution are masked', function (string $input_string) {
	$values = ['user' => \cacti_escapeshellarg('bob'), 'password' => \cacti_escapeshellarg("hid'den one"), 'path_cacti' => '/c'];
	$masked = ['user' => \cacti_escapeshellarg('bob'), 'password' => "'********'", 'path_cacti' => '/c'];

	expect(input_secret_mask(\substitute_script_path($input_string, $values), input_secret_patterns($input_string, ['user', 'password'])))
		->toBe(\substitute_script_path($input_string, $masked));
})->with([
	['<path_cacti>/scripts/x.sh <user> <password>'],
	['<path_cacti>/scripts/x.sh --user=<user> --password=<password>'],
	['<path_cacti>/scripts/x.sh "<user>" \'<password>\''],
	['<path_cacti>/scripts/x.sh "<user>:<password>" tail'],
	['"<path_cacti>/scripts/x.sh" -p<password> -u <user> | grep -c .'],
]);

test('a command of a Data Query item that no method explains, or without a quoted word, is not changed', function (string $command) {
	$patterns = input_secret_patterns('<path_cacti>/scripts/in.php <host> <password> ok', ['host', 'password']);

	expect(input_secret_mask($command, $patterns, true))->toBe($command);
})->with([
	'another script'  => ["/c/scripts/other.php 'host1' 'value' ok"],
	'unquoted value'  => ['/c/scripts/in.php host1 value ok'],
	'a data query'    => ['/usr/bin/php -q /c/scripts/query_host_cpu.php host1 1 2:161:500:1:10:public get usage 0'],
	'quoted query'    => ["/c/scripts/query_unix_partitions.pl 'get' 'available' '/dev/sda1'"],
	'empty'           => [''],
]);

test('a command that no method explains has every quoted word masked when it is not known to be one of a Data Query', function (array $item) {
	$patterns = input_secret_patterns('<path_cacti>/scripts/in.php <host> <password> ok', ['host', 'password']);
	$command  = "/c/scripts/other.php 'host1' 'value' ok";

	expect(poller_redact_input_secrets($command, $patterns, $item))->toBe(["/c/scripts/other.php '********' '********' ok", ['value', 'host1']])
		->and(poller_redact_input_secrets('/c/scripts/other.php host1 value ok', $patterns, $item))->toBe(['/c/scripts/other.php host1 value ok', []]);
})->with([
	'no item, as in the Script Server'         => [[]],
	'an item without the column'               => [['arg1' => "/c/scripts/other.php 'host1' 'value' ok"]],
	'a row that a remote poller does not have' => [['snmp_query_id' => null, 'arg1' => "/c/scripts/other.php 'host1' 'value' ok"]],
	'an item made from an input string'        => [['snmp_query_id' => '0', 'arg1' => "/c/scripts/other.php 'host1' 'value' ok"]],
	'a Data Query item with another command'   => [['snmp_query_id' => '3', 'arg1' => "/c/scripts/item.php 'host1'"]],
]);

test('a data input method has no secret pattern without a secret field in its input string', function (string $input_string, array $data_names) {
	$pattern = input_secret_patterns($input_string, $data_names)[0];

	expect($pattern['secret'])->toBeFalse()
		->and($pattern['prefix'])->toBe('')
		->and(input_secret_mask("/c/scripts/in.php 'host1' '6379'", [$pattern], true))->toBe("/c/scripts/in.php 'host1' '6379'");
})->with([
	'no secret field'   => ['<path_cacti>/scripts/in.php <host> <port>', ['host', 'port']],
	'field not used'    => ['<path_cacti>/scripts/in.php <host>', ['host', 'password']],
	'no fields'         => ['<path_cacti>/scripts/in.php', []],
	'refused template'  => ['<path_cacti>/scripts/in.php `echo <password>`', ['password']],
	'empty input'       => ['', ['password']],
]);

test('the script of an input string is the last word before its first field', function (string $input_string, string $key) {
	expect(poller_secret_input_key($input_string))->toBe($key);
})->with([
	'php script'         => ['<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', 'in.php'],
	'function'           => ['<path_cacti>/scripts/ss_in.php ss_in <host> <password>', 'ss_in'],
	'field in an option' => ['perl <path_cacti>/scripts/x.pl --pass=<password>', 'x.pl'],
	'backslashes'        => ['C:\\cacti\\scripts\\x.bat <password>', 'x.bat'],
	'tabs'               => ["/bin/sh\t/opt/run.sh\t<password>", 'run.sh'],
	'binary alone'       => ['<path_snmpget> <community>', ''],
	'field in the name'  => ['<path_cacti>/scripts/<name>.sh <password>', ''],
	'field first'        => ['<password> /opt/run.sh', ''],
	'empty'              => ['', ''],
]);

test('the methods are read once for the process and found by the script of a command', function () {
	$in = poller_secret_input_patterns("/usr/bin/php -q /c/scripts/in.php 'host1' '6379' 'value3' ok");

	// two of the four methods have a secret field in their input string, and
	// a command is compared with those that name one of its words
	expect($in)->toHaveCount(1)
		->and($in[0]['secret'])->toBeTrue()
		->and(poller_secret_input_patterns("/usr/bin/php -q /c/scripts/in.php 'host1'"))->toBe($in)
		->and(poller_secret_input_patterns("/c/scripts/plain.php 'host1' '6379'"))->toBe([])
		->and(poller_secret_input_patterns("/c/scripts/unused.php 'host1'"))->toBe([])
		->and(poller_secret_input_patterns("/c/scripts/in.php\t/c/scripts/ss_in.php ss_in"))->toHaveCount(2)
		->and($GLOBALS['input_secret_queries'])->toBe(1)
		->and($GLOBALS['input_secret_conn'])->toBeFalse();

	// the type code makes the second field of the Script Server method secret
	expect(poller_redact_input_secrets("/c/scripts/ss_in.php ss_in 'host1' 'value2' 'it'\\''s 3'"))->toBe(["/c/scripts/ss_in.php ss_in 'host1' '********' '********'", ["it's 3", 'value2']])
		->and(poller_redact_input_secrets("/c/scripts/plain.php 'host1' '6379'"))->toBe(["/c/scripts/plain.php 'host1' '6379'", []])
		->and(poller_redact_input_secrets("/c/scripts/unused.php 'host1'"))->toBe(["/c/scripts/unused.php 'host1'", []])
		->and(poller_redact_input_secrets('C:/c/scripts/ss_in.php ss_in "host1" "" "it\'\\\'\'s"')[1])->toBe(["it'\\''s"])
		->and($GLOBALS['input_secret_queries'])->toBe(1);
});

test('a failing script logs its command with the secret field masked', function () {
	$directory = sys_get_temp_dir() . '/cacti-input-secret-' . bin2hex(random_bytes(6));

	mkdir($directory . '/scripts', 0700, true);
	file_put_contents($directory . '/scripts/in.php', '<?php fwrite(STDERR, "refused\n"); exit(3);');

	$command = PHP_BINARY . ' -q ' . $directory . "/scripts/in.php 'host1' '6379' 'hidden-value' ok";

	try {
		expect(exec_poll($command, 5, ['snmp_community' => 'host1']))->toBe('U');
	} finally {
		unlink($directory . '/scripts/in.php');
		rmdir($directory . '/scripts');
		rmdir($directory);
	}

	$masked = PHP_BINARY . ' -q ' . $directory . "/scripts/in.php '********' '6379' '********' ok";

	// the device credential is masked by its value, the input field by its position
	expect($GLOBALS['input_secret_log'])->toBe([
		"WARNING: Command '$masked' exited with code 3, stderr: refused",
		"WARNING: Script:$masked, ErrorCode:3, Output:",
	]);
});

test('the Script Server masks the secret fields of a request by their position', function () {
	$request = "/c/scripts/ss_in.php ss_in 'host1' 'host1' 'it'\\''s hidden'";

	script_server_log_request(12, 3, '/c/scripts/ss_in.php', 'ss_in', ['host1', 'host1', "it's hidden"], true, $request);
	script_server_log_request(12, 4, '/c/scripts/ss_plain.php', 'ss_plain', ['host1', '6379'], true, "/c/scripts/ss_plain.php ss_plain 'host1' '6379'");
	script_server_log_request(12, 5, '/c/scripts/ss_in.php', 'ss_in', ['host1', 'value2', 'value3'], true);

	// the Script Server has no poller item: a request that no current method
	// produces can be an earlier one of a method, or one of a Data Query
	script_server_log_request(12, 6, '/c/scripts/ss_old.php', 'ss_old', ['host1', 'hidden-value'], true, "/c/scripts/ss_old.php ss_old 'host1' 'hidden-value'");
	script_server_log_request(12, 7, '/c/scripts/ss_query.php', 'ss_query', ['host1', 'get', 'total', '4'], true, "/c/scripts/ss_query.php ss_query 'host1' 'get' 'total' '4'");
	script_server_log_request(12, 8, '/c/scripts/ss_query.php', 'ss_query', ['host1', 'index'], true, '/c/scripts/ss_query.php ss_query host1 index');

	expect($GLOBALS['input_secret_log'])->toBe([
		"DEBUG: PID[12] CTR[3] INC: 'ss_in.php' FUNC: 'ss_in' PARMS: 'host1', '********', '********'",
		"DEBUG: PID[12] CTR[4] INC: 'ss_plain.php' FUNC: 'ss_plain' PARMS: 'host1', '6379'",
		"DEBUG: PID[12] CTR[5] INC: 'ss_in.php' FUNC: 'ss_in' PARMS: 'host1', 'value2', 'value3'",
		"DEBUG: PID[12] CTR[6] INC: 'ss_old.php' FUNC: 'ss_old' PARMS: '********', '********'",
		"DEBUG: PID[12] CTR[7] INC: 'ss_query.php' FUNC: 'ss_query' PARMS: '********', '********', '********', '********'",
		"DEBUG: PID[12] CTR[8] INC: 'ss_query.php' FUNC: 'ss_query' PARMS: 'host1', 'index'",
	]);
});

test('the values of a Script Server request that no method produces are those of its quoted words, unless its item is one of a Data Query', function () {
	$request = "/c/scripts/ss_old.php ss_old 'host1' 'hidden-value'";

	// without an item, as in the Script Server itself, and with an item that was made from an input string
	expect(script_server_request_secrets($request))->toBe(['hidden-value', 'host1'])
		->and(script_server_request_secrets($request, ['snmp_query_id' => '0', 'arg1' => $request]))->toBe(['hidden-value', 'host1'])
		->and(poller_redact_input_output('no login for hidden-value', script_server_request_secrets($request)))->toBe('no login for ********');

	// the item of a Data Query keeps what its function wrote, as before
	expect(script_server_request_secrets($request, ['snmp_query_id' => '3', 'arg1' => $request]))->toBe([]);

	// the Script Server itself has no item: the result of a Data Query function
	// is masked where it repeats an argument, and withheld when the argument is short
	$GLOBALS['input_secret_log'] = [];

	script_server_log_response(12, 7, 'eth0:42', true, "/c/scripts/ss_query.php ss_query 'host1' 'query' 'total' 'eth0'");
	script_server_log_response(12, 8, '7:42', true, "/c/scripts/ss_query.php ss_query 'host1' 'query' 'total' '7'");
	script_server_log_response(12, 9, '42', true, "/c/scripts/ss_query.php ss_query 'host1' 'query' 'total' '7'");

	expect($GLOBALS['input_secret_log'])->toBe([
		"DEBUG: PID[12] CTR[7] RESPONSE:'********:42'",
		"DEBUG: PID[12] CTR[8] RESPONSE:'********'",
		"DEBUG: PID[12] CTR[9] RESPONSE:'42'",
	]);

	// a script that is run directly, without a Script Server, is given the item of its caller
	expect((string) file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php'))->toContain('return poller_redact_input_output($string, script_server_request_secrets($command, $item));')
		->and((string) file_get_contents(dirname(__DIR__, 4) . '/cmd.php'))->toContain('exec_poll_php($item[\'arg1\'], $using_proc_function, $pipes, $cactiphp, (float) $script_timeout, $worker_healthy, $item)');
});

test('the Script Server masks a secret field that a function repeats in its result', function () {
	$request = "/c/scripts/ss_in.php ss_in 'host1' 'k7' 'it'\\''s hidden'";

	script_server_log_response(12, 3, "no login for it's hidden", true, $request);
	script_server_log_response(12, 4, ['error' => "it's hidden"], true, $request);
	script_server_log_response(12, 5, 'u:k7', true, $request);
	script_server_log_response(12, 6, '42', true, $request);
	script_server_log_response(12, 7, "it's hidden", true);
	script_server_log_response(12, 8, ['error' => 'hid\\den/"value"'], true, "/c/scripts/ss_in.php ss_in 'host1' 'hid\\den/\"value\"' ''");

	expect($GLOBALS['input_secret_log'])->toBe([
		"DEBUG: PID[12] CTR[3] RESPONSE:'no login for ********'",
		"DEBUG: PID[12] CTR[4] RESPONSE:'{\"error\":\"********\"}'",
		"DEBUG: PID[12] CTR[5] RESPONSE:'********'",
		"DEBUG: PID[12] CTR[6] RESPONSE:'42'",
		"DEBUG: PID[12] CTR[7] RESPONSE:'it's hidden'",
		"DEBUG: PID[12] CTR[8] RESPONSE:'{\"error\":\"********\"}'",
	]);
});

test('the Script Server masks a device credential of its request that a function repeats in its result', function () {
	// a credential as an argument of its own, and the SNMP fields of a data query request
	script_server_log_response(12, 3, 'no reply for c0mmunity', true, "/c/scripts/ss_q.php ss_q 'host1' 'c0mmunity' get");
	script_server_log_response(12, 4, 'no reply for c0mmunity', true, '/c/scripts/ss_q.php ss_q host1 7 2:161:500:1:10:c0mmunity:::::: get x');
	script_server_log_response(12, 5, 'no reply for 0ther-community as user-one', true, '/c/scripts/ss_q.php ss_q host1 7 3:161:500:1:10:0ther-community:user-one:authpass1:SHA:privpass2:AES: get x');
	script_server_log_response(12, 6, 'privpass2 and authpass1 refused', true, '/c/scripts/ss_q.php ss_q host1 7 3:161:500:1:10:0ther-community:user-one:authpass1:SHA:privpass2:AES: get x');
	script_server_log_response(12, 7, '42', true, '/c/scripts/ss_q.php ss_q host1 7 2:161:500:1:10:c0mmunity:::::: get x');
	script_server_log_response(12, 8, 'host1 has no index 7', true, '/c/scripts/ss_q.php ss_q host1 7 2:161:500:1:10:c0mmunity:::::: get x');

	expect($GLOBALS['input_secret_log'])->toBe([
		"DEBUG: PID[12] CTR[3] RESPONSE:'no reply for ********'",
		"DEBUG: PID[12] CTR[4] RESPONSE:'no reply for ********'",
		"DEBUG: PID[12] CTR[5] RESPONSE:'no reply for ******** as ********'",
		"DEBUG: PID[12] CTR[6] RESPONSE:'******** and ******** refused'",
		"DEBUG: PID[12] CTR[7] RESPONSE:'42'",
		"DEBUG: PID[12] CTR[8] RESPONSE:'host1 has no index 7'",
	]);
});

test('the Script Server passes the request line to its request and response logs', function () {
	expect((string) file_get_contents(dirname(__DIR__, 4) . '/script_server.php'))
		->toContain('script_server_log_request((int) $pid, $ctr, $include_file, $function, $parameter_array, true, $input_string);')
		->toContain('script_server_log_response((int) $pid, $ctr, $result, true, $input_string);');
});

/*
 * The values that a user can type as custom data, in every place that a secret
 * field can take in the input string.  The command is built as the poller
 * cache builds it.
 */
$input_secret_values = [
	'plain'           => 'hidden-value',
	'single quote'    => "it's hid'den",
	'only a quote'    => "'",
	'double quote'    => 'say "hidden"',
	'spaces'          => 'hid den value',
	'dollar'          => '$HOME$(id)hidden',
	'backslash'       => 'hid\\den\\',
	'newline'         => "hid\nden",
	'percent'         => '%PATH%hidden',
	'shell words'     => "a' 'b; c | d & e",
	'like a mask'     => "'********'",
];

$input_secret_shapes = [
	'the last argument'       => ['<path_cacti>/scripts/x.sh <host> <port> <password>', ['host' => 'host1', 'port' => '6379']],
	'the first argument'      => ['<path_cacti>/scripts/x.sh <password> <host> <port>', ['host' => 'host1', 'port' => '6379']],
	'a middle argument'       => ['<path_php_binary> -q <path_cacti>/scripts/x.php <host> <password> <port> ok', ['host' => 'host1', 'port' => '6379']],
	'after an empty field'    => ['<path_cacti>/scripts/x.sh <host> <port> <password>', ['host' => 'host1', 'port' => '']],
	'after a missing field'   => ['<path_cacti>/scripts/x.sh <host> <port> <password>', ['host' => 'host1']],
	'before a missing field'  => ['<path_cacti>/scripts/x.sh <password> <host> <port>', ['port' => '6379']],
	'an option value'         => ['<path_cacti>/scripts/x.sh --host=<host> --password=<password> -p <port>', ['host' => 'host1', 'port' => '6379']],
	'a quoted template word'  => ['<path_cacti>/scripts/x.sh "<host>:<port>" "<password>"', ['host' => 'host1', 'port' => '6379']],
	'a Script Server request' => ['<path_cacti>/scripts/ss_x.php ss_x <host> <password> <port>', ['host' => 'host1', 'port' => '6379']],
];

foreach ($input_secret_shapes as $shape => [$input_string, $others]) {
	foreach ($input_secret_values as $kind => $secret) {
		test("a secret field with a $kind value is masked as $shape", function () use ($input_string, $others, $secret) {
			$patterns = input_secret_patterns($input_string, ['host', 'port', 'password']);
			$command  = input_secret_command($input_string, $others + ['password' => $secret]);
			$masked   = input_secret_mask($command, $patterns);
			$expected = input_secret_command($input_string, $others + ['password' => '********']);

			// the rest of the command is as it was built
			expect($masked)->toBe($expected);

			// the value is gone in the form that was typed and in the form that is run,
			// unless the form is a part of every such command, like a lone quote
			foreach ([$secret, str_replace(["\n", "\r"], '', $secret), \cacti_escapeshellarg($secret, false)] as $form) {
				if (!str_contains($expected, $form)) {
					expect($masked)->not->toContain($form);
				}
			}
		});
	}
}

test('two secret fields are masked and the field between them is kept', function (string $first, string $second) {
	$input_string = '<path_cacti>/scripts/x.sh <password> <host> <api_token>';
	$patterns     = input_secret_patterns($input_string, ['password', 'host', 'api_token']);
	$masked       = input_secret_mask(input_secret_command($input_string, ['password' => $first, 'host' => 'host1', 'api_token' => $second]), $patterns);

	expect($masked)->toBe("/var/www/cacti/scripts/x.sh '********' 'host1' '********'");
})->with([
	'plain'        => ['hidden-one', 'hidden-two'],
	'same values'  => ['hidden', 'hidden'],
	'quotes'       => ["it's", "' 'host1' '"],
	'like a field' => ['host1', 'host1'],
]);

test('an empty secret field stays empty and the fields around it are kept', function () {
	$input_string = '<path_cacti>/scripts/x.sh <host> <password> <port>';
	$patterns     = input_secret_patterns($input_string, ['host', 'password', 'port']);
	$command      = input_secret_command($input_string, ['host' => 'host1', 'password' => '', 'port' => '6379']);

	expect($command)->toBe("/var/www/cacti/scripts/x.sh 'host1' '' '6379'")
		->and(input_secret_mask($command, $patterns))->toBe($command);
});

test('fields with nothing between them are masked together, so a missing field does not move the mask', function () {
	$input_string = '<path_cacti>/scripts/x.sh -a<user><password> <host>';
	$patterns     = input_secret_patterns($input_string, ['user', 'password', 'host']);

	expect(input_secret_mask(input_secret_command($input_string, ['password' => 'hidden', 'host' => 'host1']), $patterns))
		->toBe("/var/www/cacti/scripts/x.sh -a'********' 'host1'")
		->and(input_secret_mask(input_secret_command($input_string, ['user' => 'bob', 'password' => 'hidden', 'host' => 'host1']), $patterns))
		->toBe("/var/www/cacti/scripts/x.sh -a'********''********' 'host1'");
});

test('a command of a secret method that its pattern does not explain has every quoted word masked', function (string $command, string $masked) {
	// the input string was changed after the poller cache was built
	$patterns = input_secret_patterns('<path_php_binary> -q <path_cacti>/scripts/x.php --check <host> <port> <password>', ['host', 'port', 'password']);

	expect(input_secret_mask($command, $patterns))->toBe($masked);
})->with([
	'fewer fields'    => ["/usr/bin/php -q /c/scripts/x.php --check 'hidden' 'host1'", "/usr/bin/php -q /c/scripts/x.php --check '********' '********'"],
	'more fields'     => ["/usr/bin/php -q /c/scripts/x.php --check 'host1' '6379' 'user' 'hid''den' x", "/usr/bin/php -q /c/scripts/x.php --check '********' '********' '********' '********''********' x"],
	'other literals'  => ["/usr/bin/php -q /c/scripts/x.php --check -p 'hidden' -h 'host1'", "/usr/bin/php -q /c/scripts/x.php --check -p '********' -h '********'"],
	'win32 quoting'   => ['C:/php/php.exe -q C:/c/scripts/x.php --check -p "hid den" ""', 'C:/php/php.exe -q C:/c/scripts/x.php --check -p "********" ""'],
	'another script'  => ["/usr/bin/php -q /c/scripts/y.php --check 'value' 'host1'", "/usr/bin/php -q /c/scripts/y.php --check '********' '********'"],
	'another option'  => ["/usr/bin/php -q /c/scripts/x.php --list 'value' 'host1'", "/usr/bin/php -q /c/scripts/x.php --list '********' '********'"],
]);

test('a command of a Data Query item is masked only where it starts like the commands of a secret method', function (string $command, string $masked) {
	$patterns = input_secret_patterns('<path_php_binary> -q <path_cacti>/scripts/x.php --check <host> <port> <password>', ['host', 'port', 'password']);

	expect(input_secret_mask($command, $patterns, true))->toBe($masked);
})->with([
	'the same start'  => ["/usr/bin/php -q /c/scripts/x.php --check 'value' 'host1'", "/usr/bin/php -q /c/scripts/x.php --check '********' '********'"],
	'another script'  => ["/usr/bin/php -q /c/scripts/y.php --check 'value' 'host1'", "/usr/bin/php -q /c/scripts/y.php --check 'value' 'host1'"],
	'another option'  => ["/usr/bin/php -q /c/scripts/x.php --list 'value' 'host1'", "/usr/bin/php -q /c/scripts/x.php --list 'value' 'host1'"],
]);

test('a command that starts like those of a secret method is masked whole when only a method without a secret field explains it', function () {
	// both methods run the same script, and only one has a secret field; the
	// text of a command does not tell which of them made it, and a command of
	// the secret method from an earlier input string can have the same form
	$patterns = array_merge(
		input_secret_patterns('<path_cacti>/scripts/x.sh <host> <port> <password>', ['host', 'port', 'password']),
		input_secret_patterns('<path_cacti>/scripts/x.sh <host> status <port>', ['host', 'port'])
	);

	expect(input_secret_mask("/c/scripts/x.sh 'hidden' status 'host1'", $patterns))->toBe("/c/scripts/x.sh '********' status '********'")
		->and(input_secret_mask("/c/scripts/x.sh 'host1' '6379' 'hidden'", $patterns))->toBe("/c/scripts/x.sh 'host1' '6379' '********'")
		->and(input_secret_mask("/c/scripts/x.sh 'host1' other '6379'", $patterns))->toBe("/c/scripts/x.sh '********' other '********'")
		->and(input_secret_mask("/c/scripts/y.sh 'host1' status '6379'", $patterns))->toBe("/c/scripts/y.sh '********' status '********'")
		->and(input_secret_mask("/c/scripts/y.sh 'host1' status '6379'", $patterns, true))->toBe("/c/scripts/y.sh 'host1' status '6379'");
});

test('two secret methods that run the same script keep the fields of each other in place', function () {
	$patterns = array_merge(
		input_secret_patterns('<path_cacti>/scripts/x.sh <host> <port> <password> ok', ['host', 'port', 'password']),
		input_secret_patterns('<path_cacti>/scripts/x.sh <host> <port> <password> fail', ['host', 'port', 'password'])
	);

	expect(input_secret_mask("/c/scripts/x.sh 'host1' '6379' 'hidden' ok", $patterns))->toBe("/c/scripts/x.sh 'host1' '6379' '********' ok")
		->and(input_secret_mask("/c/scripts/x.sh 'host1' '6379' 'hidden' fail", $patterns))->toBe("/c/scripts/x.sh 'host1' '6379' '********' fail");
});

test('every quoted word is masked when a pattern cannot be evaluated', function (string $limit, string $path, string $expected) {
	$patterns = input_secret_patterns('<path_cacti>/scripts/limit.sh <host> <password> ok', ['host', 'password']);
	$before   = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];

	ini_set('pcre.jit', '0');
	ini_set('pcre.backtrack_limit', $limit);

	try {
		$masked = @input_secret_mask($path . "/scripts/limit.sh 'host1' 'hidden' ok", $patterns);
	} finally {
		ini_set('pcre.jit', (string) $before[0]);
		ini_set('pcre.backtrack_limit', (string) $before[1]);
	}

	expect($masked)->toBe($expected);
})->with([
	// a long path takes the pattern over the limit, and the quoted words stay within it
	'the words can be found'    => ['300', '/c' . str_repeat('/d', 1000), '/c' . str_repeat('/d', 1000) . "/scripts/limit.sh '********' '********' ok"],
	'the words cannot be found' => ['1', '/c', '********'],
]);

test('a name that cannot be tested is taken as secret, and a pattern that cannot be built masks every quoted word', function () {
	$before = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];

	ini_set('pcre.jit', '0');
	ini_set('pcre.backtrack_limit', '1');

	try {
		$secret  = @poller_input_field_is_secret('a_long_name_of_a_field_that_is_not_a_secret_at_all', '');
		$pattern = @poller_secret_input_pattern('<path_cacti>/scripts/limit.sh <host> <password> ok', [['data_name' => 'host', 'type_code' => ''], ['data_name' => 'password', 'type_code' => '']]);
	} finally {
		ini_set('pcre.jit', (string) $before[0]);
		ini_set('pcre.backtrack_limit', (string) $before[1]);
	}

	expect($secret)->toBeTrue()
		->and($pattern)->toBe(['pattern' => '', 'secret' => true, 'prefix' => ''])
		->and(poller_redact_input_secrets("/c/scripts/limit.sh 'host1' 'hidden' ok", [$pattern]))->toBe(["/c/scripts/limit.sh '********' '********' ok", ['hidden', 'host1']]);
});

test('the output of a script is withheld when the words of its command cannot be found', function () {
	$patterns = input_secret_patterns('<path_cacti>/scripts/limit.sh <host> <password> ok', ['host', 'password']);
	$before   = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];

	ini_set('pcre.jit', '0');
	ini_set('pcre.backtrack_limit', '1');

	try {
		$masked = @poller_redact_input_secrets("/c/scripts/limit.sh 'host1' 'hidden' ok", $patterns);
	} finally {
		ini_set('pcre.jit', (string) $before[0]);
		ini_set('pcre.backtrack_limit', (string) $before[1]);
	}

	// no values: the output is withheld whole, and an empty output stays empty
	expect($masked)->toBe(['********', null])
		->and(poller_redact_input_output('no login for hidden', $masked[1]))->toBe('********')
		->and(poller_redact_input_output('42', $masked[1], ['snmp_community' => 'c0mmunity']))->toBe('********')
		->and(poller_redact_input_output('', $masked[1]))->toBe('');
});

test('a long value with many quotes beside a secret field keeps the field and the output masked', function (string $jit, int $repeats) {
	$neighbour = \cacti_escapeshellarg(str_repeat("a'", $repeats));
	$command   = "/usr/bin/php -q /c/scripts/in.php $neighbour '6379' 'hidden-value' ok";
	$before    = ini_get('pcre.jit');

	ini_set('pcre.jit', $jit);

	try {
		[$masked, $values] = @poller_redact_input_secrets($command);
		$script            = @poller_redact_input_secrets("/c/scripts/other.sh $neighbour 'hidden-value'", null, ['snmp_query_id' => 0, 'arg1' => "/c/scripts/other.sh $neighbour 'hidden-value'"]);
		$request           = @script_server_request_secrets("/c/scripts/ss_in.php ss_in $neighbour 'value2' 'hidden-value'");
	} finally {
		ini_set('pcre.jit', (string) $before);
	}

	// the field by its position, with the value beside it as it was
	expect($masked)->toBe("/usr/bin/php -q /c/scripts/in.php $neighbour '6379' '********' ok")
		->and($values)->toBe(['hidden-value'])
		->and(poller_redact_input_output('no login for hidden-value', $values))->toBe('no login for ********');

	// every quoted word of a command that no method produces
	expect($script[0])->toBe("/c/scripts/other.sh '********' '********'")
		->and($script[1])->toContain('hidden-value');

	expect($request)->toContain('hidden-value');
})->with([
	'pcre.jit on'               => ['1', 12300],
	'pcre.jit on, a megabyte'   => ['1', 250000],
	'pcre.jit off'              => ['0', 12300],
	'pcre.jit off, a megabyte'  => ['0', 250000],
]);

test('the Script Server withholds its result when the values of the request are not known', function () {
	$before = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];

	ini_set('pcre.jit', '0');
	ini_set('pcre.backtrack_limit', '1');

	try {
		$values = @script_server_request_secrets("/c/scripts/ss_in.php ss_in 'host1' 'value2' 'hidden-value'");

		@script_server_log_response(1, 9, 'no login for hidden-value', true, "/c/scripts/ss_in.php ss_in 'host1' 'value2' 'hidden-value'");
	} finally {
		ini_set('pcre.jit', (string) $before[0]);
		ini_set('pcre.backtrack_limit', (string) $before[1]);
	}

	expect($values)->toBeNull()
		->and(implode("\n", $GLOBALS['input_secret_log']))->toContain("CTR[9] RESPONSE:'********'")
		->and(implode("\n", $GLOBALS['input_secret_log']))->not->toContain('hidden');
});

test('a failing script that repeats its secret field has it masked in the output and in stderr', function (string $secret, string $output, string $stderr) {
	$directory = sys_get_temp_dir() . '/cacti-input-secret-' . bin2hex(random_bytes(6));

	mkdir($directory . '/scripts', 0700, true);
	file_put_contents($directory . '/scripts/in.php', '<?php fwrite(STDOUT, "bad login with " . $argv[3] . "\n"); fwrite(STDERR, "usage: in.php " . implode(" ", array_slice($argv, 1)) . "\n"); exit(3);');

	$command = PHP_BINARY . ' -q ' . $directory . "/scripts/in.php 'host1' '6379' " . \cacti_escapeshellarg($secret) . ' ok';

	try {
		expect(exec_poll($command, 5, []))->toBe('bad login with ' . $secret);
	} finally {
		unlink($directory . '/scripts/in.php');
		rmdir($directory . '/scripts');
		rmdir($directory);
	}

	$masked = PHP_BINARY . ' -q ' . $directory . "/scripts/in.php 'host1' '6379' '********' ok";

	expect($GLOBALS['input_secret_log'])->toBe([
		"WARNING: Command '$masked' exited with code 3, stderr: $stderr",
		"WARNING: Script:$masked, ErrorCode:3, Output:$output",
	]);
})->with([
	'a value'             => ['hidden-value', 'bad login with ********,', 'usage: in.php host1 6379 ******** ok'],
	'a value with quotes' => ["hid'den \"value\"", 'bad login with ********,', 'usage: in.php host1 6379 ******** ok'],
	'a short value'       => ['63', '********', '********'],
	'a one character one' => ['3', '********', '********'],
]);

test('a failing script has a device credential that contains its secret field masked whole', function () {
	$directory = sys_get_temp_dir() . '/cacti-input-secret-' . bin2hex(random_bytes(6));

	mkdir($directory . '/scripts', 0700, true);
	file_put_contents($directory . '/scripts/in.php', '<?php fwrite(STDOUT, "bad login with x" . $argv[3] . "y\n"); fwrite(STDERR, "no x" . $argv[3] . "y\n"); exit(3);');

	$command = PHP_BINARY . ' -q ' . $directory . "/scripts/in.php 'host1' '6379' 'hidden-value' ok";

	try {
		expect(exec_poll($command, 5, ['snmp_community' => 'xhidden-valuey']))->toBe('bad login with xhidden-valuey');
	} finally {
		unlink($directory . '/scripts/in.php');
		rmdir($directory . '/scripts');
		rmdir($directory);
	}

	$masked = PHP_BINARY . ' -q ' . $directory . "/scripts/in.php 'host1' '6379' '********' ok";

	expect($GLOBALS['input_secret_log'])->toBe([
		"WARNING: Command '$masked' exited with code 3, stderr: no ********",
		"WARNING: Script:$masked, ErrorCode:3, Output:bad login with ********,",
	]);
});

test('the secret fields and the device credentials are masked in one pass, longest first', function () {
	$item = ['snmp_community' => 'xhidden-valuey', 'snmp_password' => 'dden', 'snmp_priv_passphrase' => ''];

	expect(poller_redact_input_output('a xhidden-valuey b hidden-value c dden', ['hidden-value'], $item))->toBe('a ******** b ******** c ********')
		->and(poller_redact_input_output('u:15 v:27', ['15'], $item))->toBe('********')
		->and(poller_redact_input_output('u:15 v:27', [], ['snmp_community' => '15']))->toBe('u:******** v:27');
});

test('output without a secret value is logged as it is', function () {
	expect(poller_redact_input_output('u:15 v:27', ['hidden-value', '3x']))->toBe('u:15 v:27')
		->and(poller_redact_input_output('u:15 v:27', []))->toBe('u:15 v:27')
		->and(poller_redact_input_output('u:15 v:27', ['15']))->toBe('********')
		->and(poller_redact_input_output("no login for it's hidden", ["it's hidden"]))->toBe('no login for ********');
});
