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

// the input fields of four data input methods: a script and a Script Server
// function with a secret field, a script without one, and a script whose
// secret field is not in its input string
function db_fetch_assoc_prepared($sql, $params = []) {
	$GLOBALS['input_secret_queries']++;

	$rows = [];

	foreach ([
		1 => ['<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', ['host' => 'hostname', 'port' => '', 'password' => '']],
		2 => ['<path_cacti>/scripts/ss_in.php ss_in <host> <arg2> <api_token>', ['host' => 'hostname', 'arg2' => 'snmp_community', 'api_token' => '']],
		3 => ['<path_cacti>/scripts/plain.php <host> <port>', ['host' => 'hostname', 'port' => '']],
		4 => ['<path_cacti>/scripts/unused.php <host>', ['host' => 'hostname', 'password' => '']],
	] as $id => [$input_string, $fields]) {
		foreach ($fields as $data_name => $type_code) {
			$rows[] = ['id' => $id, 'input_string' => $input_string, 'data_name' => $data_name, 'type_code' => $type_code];
		}
	}

	return $rows;
}

// the Script Server compares its arguments with the device credentials
function db_fetch_assoc($sql) {
	return [];
}

if (!function_exists(__NAMESPACE__ . '\\poller_redact_input_secrets')) {
	foreach (['poller_redact_snmp_secrets', 'poller_input_field_is_secret', 'poller_secret_input_pattern', 'poller_secret_input_patterns', 'poller_redact_input_secrets', 'exec_poll', 'exec_with_timeout', 'script_server_log_request', 'script_server_redact_params'] as $function) {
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
	'snmp_community code'  => ['arg1', 'snmp_community', true],
	'upper case code'      => ['arg1', 'SNMP_PASSWORD', true],
	'priv passphrase code' => ['arg1', 'snmp_priv_passphrase', true],
	'hostname'             => ['hostname', 'hostname', false],
	'port'                 => ['port', '', false],
	'user name code'       => ['username', 'snmp_username', false],
	'auth protocol code'   => ['auth_protocol', 'snmp_auth_protocol', false],
	'key'                  => ['key', '', false],
	'keyspace'             => ['keyspace', '', false],
	'section'              => ['section', '', false],
	'index'                => ['index', 'index_value', false],
]);

test('a secret field is masked by its position and the rest of the command is unchanged', function (string $secret) {
	$patterns = input_secret_patterns('<path_php_binary> -q <path_cacti>/scripts/in.php <host> <port> <password> ok', ['host', 'port', 'password']);
	$command  = "/usr/bin/php -q /var/www/cacti/scripts/in.php 'host1' '6379' " . \cacti_escapeshellarg($secret) . ' ok';

	expect(poller_redact_input_secrets($command, $patterns))->toBe("/usr/bin/php -q /var/www/cacti/scripts/in.php 'host1' '6379' '********' ok");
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

	expect(poller_redact_input_secrets("/c/scripts/in.php 'host1' '' ok", $patterns))->toBe("/c/scripts/in.php 'host1' '' ok");
});

test('a field without a value on the data source does not move the mask', function () {
	$patterns = input_secret_patterns('<path_cacti>/scripts/in.php <host> <port> <password> ok', ['host', 'port', 'password']);

	// get_full_script_path() removes the token of a field that has no value
	expect(poller_redact_input_secrets("/c/scripts/in.php 'host1'  'hidden' ok", $patterns))->toBe("/c/scripts/in.php 'host1'  '********' ok")
		->and(poller_redact_input_secrets("/c/scripts/in.php  '6379' 'hidden' ok", $patterns))->toBe("/c/scripts/in.php  '6379' '********' ok")
		->and(poller_redact_input_secrets("/c/scripts/in.php 'host1' '6379'  ok", $patterns))->toBe("/c/scripts/in.php 'host1' '6379'  ok");
});

test('the path tokens match any installation path', function () {
	$patterns = input_secret_patterns('<path_php_binary> -q <path_cacti>/scripts/in.php <password>', ['password']);

	expect(poller_redact_input_secrets("/opt/php 8/bin/php -q /srv/cacti/scripts/in.php 'hidden'", $patterns))->toBe("/opt/php 8/bin/php -q /srv/cacti/scripts/in.php '********'")
		->and(poller_redact_input_secrets('C:/php/php.exe -q C:/cacti/scripts/in.php "hid den"', $patterns))->toBe('C:/php/php.exe -q C:/cacti/scripts/in.php "********"');
});

test('a secret field inside a larger word is masked alone', function (string $input_string, string $command, string $masked) {
	expect(poller_redact_input_secrets($command, input_secret_patterns($input_string, ['user', 'password'])))->toBe($masked);
})->with([
	'option value'    => ['<path_cacti>/scripts/x.sh --user=<user> --password=<password>', "/c/scripts/x.sh --user='bob' --password='hidden'", "/c/scripts/x.sh --user='bob' --password='********'"],
	'template quotes' => ['<path_cacti>/scripts/x.sh "<user>" "<password>"', "/c/scripts/x.sh 'bob' 'hidden'", "/c/scripts/x.sh 'bob' '********'"],
	'quoted prefix'   => ['<path_cacti>/scripts/x.sh "<user>:<password>"', "/c/scripts/x.sh \"\"'bob'\":\"'hidden'\"\"", "/c/scripts/x.sh \"\"'bob'\":\"'********'\"\""],
	'two secrets'     => ['<path_cacti>/scripts/x.sh <password> <user> <password>', "/c/scripts/x.sh 'hidden' 'bob' 'hidden'", "/c/scripts/x.sh '********' 'bob' '********'"],
]);

test('the commands built by the template substitution are masked', function (string $input_string) {
	$values = ['user' => \cacti_escapeshellarg('bob'), 'password' => \cacti_escapeshellarg("hid'den one"), 'path_cacti' => '/c'];
	$masked = ['user' => \cacti_escapeshellarg('bob'), 'password' => "'********'", 'path_cacti' => '/c'];

	expect(poller_redact_input_secrets(\substitute_script_path($input_string, $values), input_secret_patterns($input_string, ['user', 'password'])))
		->toBe(\substitute_script_path($input_string, $masked));
})->with([
	['<path_cacti>/scripts/x.sh <user> <password>'],
	['<path_cacti>/scripts/x.sh --user=<user> --password=<password>'],
	['<path_cacti>/scripts/x.sh "<user>" \'<password>\''],
	['<path_cacti>/scripts/x.sh "<user>:<password>" tail'],
	['"<path_cacti>/scripts/x.sh" -p<password> -u <user> | grep -c .'],
]);

test('a command of another script or another shape is not changed', function (string $command) {
	$patterns = input_secret_patterns('<path_cacti>/scripts/in.php <host> <password> ok', ['host', 'password']);

	expect(poller_redact_input_secrets($command, $patterns))->toBe($command);
})->with([
	'another script'  => ["/c/scripts/other.php 'host1' 'value' ok"],
	'another literal' => ["/c/scripts/in.php 'host1' 'value' fail"],
	'more arguments'  => ["/c/scripts/in.php 'host1' 'value' 'more' ok"],
	'unquoted value'  => ['/c/scripts/in.php host1 value ok'],
	'a data query'    => ['/usr/bin/php -q /c/scripts/query_host_cpu.php host1 1 2:161:500:1:10:public get usage 0'],
	'empty'           => [''],
]);

test('a data input method has no pattern without a secret field in its input string', function (string $input_string, array $data_names) {
	expect(input_secret_patterns($input_string, $data_names))->toBe(['']);
})->with([
	'no secret field'   => ['<path_cacti>/scripts/in.php <host> <port>', ['host', 'port']],
	'field not used'    => ['<path_cacti>/scripts/in.php <host>', ['host', 'password']],
	'no fields'         => ['<path_cacti>/scripts/in.php', []],
	'refused template'  => ['<path_cacti>/scripts/in.php `echo <password>`', ['password']],
	'empty input'       => ['', ['password']],
]);

test('the patterns are read once for the process', function () {
	$patterns = poller_secret_input_patterns();

	expect($patterns)->toHaveCount(2)
		->and(poller_secret_input_patterns())->toBe($patterns)
		->and($GLOBALS['input_secret_queries'])->toBe(1);

	// the type code makes the second field of the Script Server method secret
	expect(poller_redact_input_secrets("/c/scripts/ss_in.php ss_in 'host1' 'value2' 'value3'"))->toBe("/c/scripts/ss_in.php ss_in 'host1' '********' '********'")
		->and(poller_redact_input_secrets("/c/scripts/plain.php 'host1' '6379'"))->toBe("/c/scripts/plain.php 'host1' '6379'")
		->and(poller_redact_input_secrets("/c/scripts/unused.php 'host1'"))->toBe("/c/scripts/unused.php 'host1'")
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
	script_server_log_request(12, 4, '/c/scripts/plain.php', 'plain', ['host1', '6379'], true, "/c/scripts/plain.php plain 'host1' '6379'");
	script_server_log_request(12, 5, '/c/scripts/ss_in.php', 'ss_in', ['host1', 'value2', 'value3'], true);

	expect($GLOBALS['input_secret_log'])->toBe([
		"DEBUG: PID[12] CTR[3] INC: 'ss_in.php' FUNC: 'ss_in' PARMS: 'host1', '********', '********'",
		"DEBUG: PID[12] CTR[4] INC: 'plain.php' FUNC: 'plain' PARMS: 'host1', '6379'",
		"DEBUG: PID[12] CTR[5] INC: 'ss_in.php' FUNC: 'ss_in' PARMS: 'host1', 'value2', 'value3'",
	]);
});

test('the Script Server passes the request line to its request log', function () {
	expect((string) file_get_contents(dirname(__DIR__, 4) . '/script_server.php'))
		->toContain('script_server_log_request((int) $pid, $ctr, $include_file, $function, $parameter_array, true, $input_string);');
});
