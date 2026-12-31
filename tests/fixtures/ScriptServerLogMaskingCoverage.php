<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Request-coverage probe for the Script Server response and credential masking
// changes in lib/script_server.php, lib/poller.php and cmd.php. The unit tests load
// the same functions into a fixture namespace from temporary files, which the
// unit coverage report cannot attribute to the real sources. This probe loads
// the unchanged functions at their original line numbers, runs them against
// minimal stand-ins, checks each result and lets RequestCoverage remap the hits
// to the real files. The Script Server main loop and cmd.php's top level need a
// full poller environment and are covered by the unit tests' source contracts.

namespace CactiCmdDeviceFixture;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__) . '/Helpers/CmdDeviceStubs.php';

$root = dirname(__DIR__, 2);

require_once $root . '/include/global_constants.php';

if (!defined('CACTI_SERVER_OS')) {
	define('CACTI_SERVER_OS', 'unix');
}

if (!defined('CACTI_CONNECTION')) {
	define('CACTI_CONNECTION', 'online');
}

$GLOBALS['ss_cov_log'] = [];

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['ss_cov_log'][] = $string;
}

function db_fetch_assoc($sql) {
	return [
		['snmp_community' => 'c0mmunity', 'snmp_password' => 'authpass', 'snmp_priv_passphrase' => ''],
	];
}

function dsv_log(string $message, mixed $data = null, int $level = POLLER_VERBOSITY_LOW) : void {
}

function ss_cov_multiline() {
	return "a:1\r\nb:2\nc:3";
}

function ss_cov_quiet() {
	return '7';
}

function ss_cov_check(bool $passed, string $case) : void {
	if (!$passed) {
		throw new \RuntimeException('Script Server log masking probe failed: ' . $case);
	}
}

function ss_cov_log() : string {
	$log                     = implode("\n", $GLOBALS['ss_cov_log']);
	$GLOBALS['ss_cov_log']   = [];

	return $log;
}

foreach (['cacti_sizeof', 'cacti_count', 'prepare_validate_result', 'is_hexadecimal', 'strip_alpha', 'cacti_escapeshellcmd', 'substitute_script_path'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

foreach (['parseArgs', 'script_server_log_token', 'script_server_redact_args', 'script_server_redact_command', 'script_server_dispatch', 'script_server_normalize_response', 'script_server_split_request'] as $function) {
	cacti_fixture_source_function($root . '/lib/script_server.php', $function, __NAMESPACE__);
}

foreach (['script_server_process_descriptors', 'script_server_log_request', 'script_server_redact_params', 'poller_redact_snmp_secrets', 'poller_input_field_is_secret', 'poller_secret_input_pattern', 'poller_secret_input_key', 'poller_secret_input_methods', 'poller_secret_input_patterns', 'poller_redact_input_secrets', 'poller_redact_input_output', 'poller_redact_script_item', 'script_server_log_level_enabled', 'poller_log_level_enabled', 'script_server_request_secrets', 'script_server_log_response', 'exec_poll', 'exec_with_timeout'] as $function) {
	cacti_fixture_source_function($root . '/lib/poller.php', $function, __NAMESPACE__);
}

foreach (['collect_device_data', 'ping_and_reindex_check'] as $function) {
	cacti_fixture_source_function($root . '/cmd.php', $function, __NAMESPACE__);
}

// the script data input methods: two with a password field, one without a
// secret field and one whose secret field is not in its input string
foreach ([
	1 => ['<path_php_binary> -q <path_cacti>/scripts/in_cov.php <host> <port> <password> ok', ['host' => 'hostname', 'port' => '', 'password' => '']],
	2 => ['<path_cacti>/scripts/ss_in_cov.php ss_in_cov <host> <password>', ['host' => 'hostname', 'password' => '']],
	3 => ['<path_cacti>/scripts/plain_cov.php <host>', ['host' => 'hostname']],
	4 => ['<path_cacti>/scripts/unused_cov.php <host>', ['host' => 'hostname', 'password' => '']],
] as $id => [$input_string, $fields]) {
	foreach ($fields as $data_name => $type_code) {
		$GLOBALS['cmd_device_inputs'][] = ['id' => $id, 'input_string' => $input_string, 'data_name' => $data_name, 'type_code' => $type_code];
	}
}

// while the methods cannot be read, every quoted word of a command is masked:
// on a remote poller without its main database, and after a read that fails
$inputs    = $GLOBALS['cmd_device_inputs'];
$poller_id = $GLOBALS['config']['poller_id'] ?? null;

$GLOBALS['config']['poller_id'] = 2;
$GLOBALS['remote_db_cnn_id']    = false;
ss_cov_check(poller_redact_input_secrets("/x/scripts/plain_cov.php 'host1'") === ["/x/scripts/plain_cov.php '********'", ['host1']] && !isset($GLOBALS['cmd_device_input_reads']), 'remote poller without its main database');

$GLOBALS['remote_db_cnn_id']  = new \stdClass();
$GLOBALS['cmd_device_inputs'] = false;
ss_cov_check(poller_redact_input_secrets("/x/scripts/plain_cov.php 'host1'")[0] === "/x/scripts/plain_cov.php '********'" && poller_secret_input_patterns('/x/scripts/in_cov.php') === null, 'failed read masks every quoted word');
ss_cov_check(ss_cov_log() === 'WARNING: Unable to read the Data Input Methods.  Every quoted argument of a script is masked in the log until they can be read.', 'missing methods noted once');

// a failed read is tried again after a minute
$GLOBALS['cmd_device_inputs'] = $inputs;
ss_cov_check(poller_secret_input_patterns('/x/scripts/in_cov.php') === null && $GLOBALS['cmd_device_input_reads'] === 1, 'failed read not repeated within a minute');
$GLOBALS['cmd_device_clock'] = 61;
ss_cov_check(poller_redact_input_secrets("/x/scripts/plain_cov.php 'host1'") === ["/x/scripts/plain_cov.php 'host1'", []], 'methods read after a failed read');
unset($GLOBALS['cmd_device_clock']);

if ($poller_id === null) {
	unset($GLOBALS['config']['poller_id']);
} else {
	$GLOBALS['config']['poller_id'] = $poller_id;
}

// the word that names the script of an input string
ss_cov_check(poller_secret_input_key('<path_php_binary> -q <path_cacti>/scripts/in_cov.php <host> <password>') === 'in_cov.php' && poller_secret_input_key('C:\\x\\in_cov.bat <password>') === 'in_cov.bat' && poller_secret_input_key('<password> /x/in_cov.php') === '', 'script word of an input string');

// a line is written at its level, and a line without a level always
$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_LOW;
ss_cov_check(poller_log_level_enabled('') && poller_log_level_enabled(POLLER_VERBOSITY_LOW) && !poller_log_level_enabled(POLLER_VERBOSITY_MEDIUM), 'log level of a line');
unset($GLOBALS['cmd_device_verbosity']);

// script_server_dispatch(): one line per reply
$result = script_server_dispatch(__NAMESPACE__ . '\\ss_cov_quiet', []);
ss_cov_check($result === '7' && ss_cov_log() === '', 'quiet function logs nothing');

$result = script_server_dispatch(__NAMESPACE__ . '\\ss_cov_multiline', []);
ss_cov_check($result === 'a:1 b:2 c:3', 'multipart reply on one line');
ss_cov_check(script_server_normalize_response(['a' => 1]) === 'U', 'array result reported as U');

// parseArgs(): a parse error is printed only when debugging
$parsed = [];
ob_start();
$ok      = parseArgs("'host1 'c0mmunity'", $parsed);
$printed = ob_get_clean();
ss_cov_check($ok === false && $printed === '', 'parse error silent without debug');

ob_start();
parseArgs("'host1 'c0mmunity'", $parsed, true);
$printed = ob_get_clean();
ss_cov_check(str_contains($printed, 'ERROR: '), 'parse error printed when debugging');

// the debug request log never logs a credential
script_server_log_request(1, 1, '/x/ss_cov.php', 'ss_cov_missing', ['host1', 'c0mmunity', '3:161:500:1:10::user:authpass:SHA'], true);
$log = ss_cov_log();
ss_cov_check(str_contains($log, "PARMS: 'host1', '********', '3:161:500:1:10:<redacted>'") && !str_contains($log, 'authpass'), 'request arguments masked');

// a secret input field is masked by its position in the command, not by its value
ss_cov_check(poller_input_field_is_secret('arg1', 'SNMP_COMMUNITY') && poller_input_field_is_secret('db_password', '') && !poller_input_field_is_secret('port', ''), 'secret input fields recognised');
ss_cov_check(count(poller_secret_input_patterns("/x/scripts/in_cov.php 'host1'")) === 1 && count(poller_secret_input_patterns('/x/scripts/in_cov.php /x/scripts/ss_in_cov.php ss_in_cov')) === 2 && poller_secret_input_patterns("/x/scripts/unused_cov.php 'host1'") === [], 'methods found by the script of a command');
ss_cov_check(poller_redact_input_secrets("/usr/bin/php -q /x/scripts/in_cov.php 'host1' '6379' '6379' ok") === ["/usr/bin/php -q /x/scripts/in_cov.php 'host1' '6379' '********' ok", ['6379']], 'input field masked by position');
ss_cov_check(poller_redact_input_secrets("/usr/bin/php -q /x/scripts/in_cov.php 'host1' '6379' '' ok")[0] === "/usr/bin/php -q /x/scripts/in_cov.php 'host1' '6379' '' ok", 'empty input field kept');
ss_cov_check(poller_redact_input_secrets("/x/scripts/plain_cov.php 'host1'") === ["/x/scripts/plain_cov.php 'host1'", []], 'method without a secret field kept');
ss_cov_check(poller_redact_input_secrets('C:/php.exe -q C:/x/scripts/in_cov.php "host1" "6379" "hid den" ok') === ['C:/php.exe -q C:/x/scripts/in_cov.php "host1" "6379" "********" ok', ['hid den']], 'win32 input field masked');

// a command that starts like those of a method with a secret field, and that
// no method produces, has every quoted word masked
ss_cov_check(poller_redact_input_secrets("/usr/bin/php -q /x/scripts/in_cov.php 'hidden' 'host1'") === ["/usr/bin/php -q /x/scripts/in_cov.php '********' '********'", ['host1', 'hidden']], 'unexplained command masked');

// so has a command that no current method produces, unless it is known to be one of a Data Query
ss_cov_check(poller_redact_input_secrets("/x/scripts/other_cov.php 'value'", null, ['snmp_query_id' => '3', 'arg1' => "/x/scripts/other_cov.php 'value'"]) === ["/x/scripts/other_cov.php 'value'", []], 'command of a Data Query item kept');
ss_cov_check(poller_redact_input_secrets("/x/scripts/other_cov.php 'value'", null, ['snmp_query_id' => '0', 'arg1' => "/x/scripts/other_cov.php 'value'"]) === ["/x/scripts/other_cov.php '********'", ['value']], 'earlier command of a method masked');
ss_cov_check(poller_redact_input_secrets("/x/scripts/other_cov.php 'value'") === ["/x/scripts/other_cov.php '********'", ['value']], 'command of unknown origin masked');
ss_cov_check(poller_redact_input_secrets("/x/scripts/plain_cov.php 'host1'", null, ['snmp_query_id' => '0', 'arg1' => "/x/scripts/plain_cov.php 'host1'"]) === ["/x/scripts/plain_cov.php 'host1'", []], 'current command of a method without a secret field kept');
ss_cov_check(!poller_input_field_is_secret('passive', '') && poller_input_field_is_secret('passive', 'snmp_password') && poller_input_field_is_secret('pass_ro', ''), 'harmless names listed');

// a pattern that cannot be evaluated masks every quoted word, and the command
// itself when those cannot be found either
$limits = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];
ini_set('pcre.jit', '0');
ini_set('pcre.backtrack_limit', '1');
$fields = [['data_name' => 'host', 'type_code' => ''], ['data_name' => 'password', 'type_code' => '']];
$whole  = @poller_redact_input_secrets("/x/scripts/limit_cov.php 'host1' 'hidden' ok", [poller_secret_input_pattern('<path_cacti>/scripts/limit_cov.php <host> <password> ok', $fields)]);
// a long path takes the pattern over the limit, and the quoted words stay within it
ini_set('pcre.backtrack_limit', '300');
$words = @poller_redact_input_secrets('/x' . str_repeat('/d', 1000) . "/scripts/words_cov.php 'h' 'p' ok", [poller_secret_input_pattern('<path_cacti>/scripts/words_cov.php <host> <password> ok', $fields)]);
// a name that cannot be tested is secret, and a pattern that cannot be built masks every quoted word
ini_set('pcre.backtrack_limit', '1');
$name    = @poller_input_field_is_secret('a_long_name_of_a_field_that_is_not_a_secret_at_all', '');
$unbuilt = @poller_secret_input_pattern('<path_cacti>/scripts/limit_cov.php <host> <password> ok', $fields);
$request = @script_server_request_secrets("/x/scripts/ss_in_cov.php ss_in_cov 'host1' 'hidden'");
@script_server_log_response(1, 7, 'no login for hidden', true, "/x/scripts/ss_in_cov.php ss_in_cov 'host1' 'hidden'");
ini_set('pcre.jit', (string) $limits[0]);
ini_set('pcre.backtrack_limit', (string) $limits[1]);
ss_cov_check($whole === ['********', null], 'command withheld when it cannot be read');
ss_cov_check(poller_redact_input_output('no login for hidden', $whole[1]) === '********' && poller_redact_input_output('', $whole[1]) === '', 'output withheld when the command cannot be read');
ss_cov_check($name === true && $unbuilt === ['pattern' => '', 'secret' => true, 'prefix' => ''] && poller_redact_input_secrets("/x/scripts/limit_cov.php 'host1' 'hidden' ok", [$unbuilt])[0] === "/x/scripts/limit_cov.php '********' '********' ok", 'pattern that cannot be built');
ss_cov_check($request === null && str_contains(ss_cov_log(), "CTR[7] RESPONSE:'********'"), 'response withheld when the request cannot be read');
ss_cov_check(str_ends_with($words[0], "/d/scripts/words_cov.php '********' '********' ok") && $words[1] === ['p', 'h'], 'quoted words masked when the pattern cannot be read');

// fields with nothing between them are masked together
$fields[] = ['data_name' => 'user', 'type_code' => ''];
ss_cov_check(poller_redact_input_secrets("/x/scripts/run_cov.php 'hidden' 'host1'", [poller_secret_input_pattern('<path_cacti>/scripts/run_cov.php <user><password> <host>', $fields)])[0] === "/x/scripts/run_cov.php '********' 'host1'", 'adjacent fields masked together');

// what a script wrote is masked by value, and withheld for a short value
ss_cov_check(poller_redact_input_output('no login for hidden', ['hidden']) === 'no login for ********' && poller_redact_input_output('u:63', ['63']) === '********' && poller_redact_input_output('u:5', ['63']) === 'u:5', 'script output masked');

script_server_log_request(1, 2, '/x/scripts/ss_in_cov.php', 'ss_in_cov', ['host1', 'hidden'], true, "/x/scripts/ss_in_cov.php ss_in_cov 'host1' 'hidden'");
$log = ss_cov_log();
ss_cov_check(str_contains($log, "PARMS: 'host1', '********'") && !str_contains($log, 'hidden'), 'request input field masked');

// the response log masks what the request log masks, when the function repeats it
script_server_log_response(1, 3, 'no login for hidden', true, "/x/scripts/ss_in_cov.php ss_in_cov 'host1' 'hidden'");
script_server_log_response(1, 4, ['error' => 'c0mmunity and user'], true, '/x/ss_cov.php ss_cov host1 c0mmunity 3:161:500:1:10::user:authpass:SHA');
script_server_log_response(1, 5, null, true);
script_server_log_response(1, 6, 'not logged', false);
$log = ss_cov_log();
ss_cov_check(str_contains($log, "CTR[3] RESPONSE:'no login for ********'") && str_contains($log, 'CTR[4] RESPONSE:\'{"error":"******** and ********"}\'') && str_contains($log, "CTR[5] RESPONSE:''") && !str_contains($log, 'CTR[6]'), 'response masked');

// poller_redact_snmp_secrets(): every escaped form, longest credential first
$item = ['snmp_community' => 'pub', 'snmp_password' => "pubp'ass\"x", 'snmp_priv_passphrase' => ''];
ss_cov_check(poller_redact_snmp_secrets("f 'pub' 'pubp'\\''ass\"x' \"pubp'ass\\\"x\" pubp'assx", $item) === "f '********' '********' \"********\" ********", 'escaped forms masked');
ss_cov_check(poller_redact_snmp_secrets('no secrets here', ['snmp_community' => '']) === 'no secrets here', 'no credentials leaves the string');

// exec_poll(): a failing script is logged with the device credentials masked,
// and its first line of output is the result
$failing = PHP_BINARY . ' -r ' . escapeshellarg('fwrite(STDOUT, "out " . $argv[1] . "\n"); fwrite(STDERR, "err " . $argv[1] . "\n"); exit(3);') . ' ' . escapeshellarg('c0mmunity');
ss_cov_check(exec_poll($failing, 5, ['snmp_community' => 'c0mmunity']) === 'out c0mmunity', 'failing script first line');
$log = ss_cov_log();
ss_cov_check(str_contains($log, 'ErrorCode:3') && str_contains($log, 'exited with code 3') && !str_contains($log, 'c0mmunity'), 'failing script log masked');
ss_cov_check(exec_poll(PHP_BINARY . ' -r ' . escapeshellarg('print "7\n";'), 5) === '7', 'newline terminated output');

// exec_with_timeout(): the command is masked when its output passes the limit
$output = [];
$code   = 0;
exec_with_timeout(PHP_BINARY . ' -r ' . escapeshellarg('print str_repeat("x", 64);') . " 'hidden'", $output, $code, 5, function (string $string) : string {
	return str_replace('hidden', '********', $string);
}, 8);
ss_cov_check($code === 1 && str_contains(ss_cov_log(), "'********'' exceeded its output limit"), 'command masked at the output limit');

// exec_with_timeout(): the mask is not called for a line that the log level drops
$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_LOW;
$masks                           = 0;
exec_with_timeout($failing, $output, $code, 5, function (string $string) use (&$masks) : string {
	$masks++;

	return $string;
});
ss_cov_check($code === 3 && $masks === 0 && ss_cov_log() === '', 'mask not called for a dropped line');
unset($GLOBALS['cmd_device_verbosity']);

// exec_poll(): a failing script is logged with its password input field masked
$scripts = sys_get_temp_dir() . '/cacti-in-cov-' . bin2hex(random_bytes(6)) . '/scripts';
mkdir($scripts, 0700, true);
file_put_contents($scripts . '/in_cov.php', '<?php fwrite(STDERR, "no login for " . $argv[3]); exit(3);');
$result = exec_poll(PHP_BINARY . ' -q ' . $scripts . "/in_cov.php 'host1' '6379' 'hidden' ok", 5, []);
unlink($scripts . '/in_cov.php');
rmdir($scripts);
rmdir(dirname($scripts));
$log = ss_cov_log();
ss_cov_check($result === 'U' && str_contains($log, "/in_cov.php 'host1' '6379' '********' ok, ErrorCode:3") && str_contains($log, 'stderr: no login for ********') && !str_contains($log, 'hidden'), 'failing script input field masked');

// cmd.php data source and recache logs mask the device credentials
$GLOBALS['print_data_to_stdout'] = false;
$GLOBALS['using_proc_function']  = true;
$GLOBALS['pipes']                = [];
$GLOBALS['cactiphp']             = null;
$GLOBALS['poller_id']            = 1;
$GLOBALS['set_spike_kill']       = false;

$args = " 'c0mmunity' 'authpass'";

foreach ([POLLER_ACTION_SCRIPT, POLLER_ACTION_SCRIPT_PHP] as $action) {
	foreach (['U', 'not a number', '42'] as $reply) {
		$GLOBALS['cmd_device_reply'] = $reply;

		// the script runs for real; the Script Server reply is canned
		$script = PHP_BINARY . ' -r ' . escapeshellarg('print "' . $reply . '\n";') . ' /x/ss_cov.php ss_cov';

		$item = [
			'local_data_id'        => 3,
			'host_id'              => 7,
			'action'               => $action,
			'snmp_community'       => 'c0mmunity',
			'snmp_password'        => 'authpass',
			'snmp_priv_passphrase' => '',
			// a Data Query passes the credentials of the device to its script
			'snmp_query_id'        => '2',
			'arg1'                 => $script . $args,
		];
		$error_ds = [];

		collect_device_data($item, $error_ds, 25);

		$log = ss_cov_log();
		ss_cov_check(!str_contains($log, 'c0mmunity') && !str_contains($log, 'authpass') && substr_count($log, '********') === ($reply === '42' ? 2 : 4), "data source log masked for action $action reply $reply");
	}
}

// cmd.php masks a password input field by its position
$GLOBALS['cmd_device_reply'] = '42';
$item                        = ['local_data_id' => 4, 'host_id' => 7, 'action' => POLLER_ACTION_SCRIPT_PHP, 'arg1' => "/usr/bin/php -q /x/scripts/in_cov.php 'host1' '6379' 'hidden' ok"];
$error_ds                    = [];
collect_device_data($item, $error_ds, 25);
ss_cov_check(str_contains(ss_cov_log(), '] SERVER: /usr/bin/php -q /x/scripts/in_cov.php host1 6379 ******** ok, output: 42'), 'data source input field masked');

// a line that the log level drops is not made
$GLOBALS['cmd_device_verbosity'] = POLLER_VERBOSITY_LOW;
collect_device_data($item, $error_ds, 25);
ss_cov_check(ss_cov_log() === '', 'data source line dropped');
unset($GLOBALS['cmd_device_verbosity']);

// a reply that repeats the password field and the device community
$GLOBALS['cmd_device_reply'] = 'error: no login for hidden as c0v-community';
$item['snmp_community']      = 'c0v-community';
collect_device_data($item, $error_ds, 25);
$log = ss_cov_log();
ss_cov_check(substr_count($log, 'ok, output: error: no login for ******** as ********') === 2 && !str_contains($log, 'hidden') && !str_contains($log, 'c0v-community'), 'data source reply masked');

$GLOBALS['cmd_device_reply'] = '42';
$script                      = PHP_BINARY . ' -r ' . escapeshellarg('print "42\n";') . ' /x/ss_q.php ss_q';

foreach ([POLLER_ACTION_SNMP, POLLER_ACTION_SCRIPT, POLLER_ACTION_SCRIPT_PHP, POLLER_ACTION_SNMP_COUNT, POLLER_ACTION_SCRIPT_COUNT, POLLER_ACTION_SCRIPT_PHP_COUNT] as $action) {
	$GLOBALS['cmd_device_reindex'][] = ['data_query_id' => $action, 'action' => $action, 'op' => '=', 'assert_value' => '42', 'arg1' => $script . $args];
}

$item = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => 'c0mmunity', 'snmp_password' => 'authpass', 'snmp_priv_passphrase' => ''];
ss_cov_check(ping_and_reindex_check($item, false, 25) === false, 'device reported up');

$lines = array_values(array_filter($GLOBALS['ss_cov_log'], function ($line) {
	return str_contains($line, 'ss_q.php');
}));
$log = implode("\n", $lines);
ss_cov_check(count($lines) === 6 && !str_contains($log, 'c0mmunity') && !str_contains($log, 'authpass') && substr_count($log, '********') === 12, 'recache logs masked');

// a recache reply that repeats the password field and the device community is
// masked before it is cut, and the stored reply is masked like the new one
$command = PHP_BINARY . ' -r ' . escapeshellarg('print "reply of 1: " . $argv[5] . " and c0mm" . "unity";') . " -- -q /x/scripts/in_cov.php 'host1' '6379' 'hidden' ok";

$GLOBALS['cmd_device_reply']   = 'reply of 1: hidden and c0mmunity';
$GLOBALS['cmd_device_reindex'] = [];

foreach ([[POLLER_ACTION_SCRIPT, '=', 'was hidden'], [POLLER_ACTION_SCRIPT_PHP, '<', 'was c0mmunity'], [POLLER_ACTION_SCRIPT, '>', 'a 42']] as $index => [$action, $op, $stored]) {
	$GLOBALS['cmd_device_reindex'][] = ['data_query_id' => 20 + $index, 'action' => $action, 'op' => $op, 'assert_value' => $stored, 'arg1' => $command];
}

ss_cov_log();
ping_and_reindex_check($item, false, 25);
$log = ss_cov_log();
ss_cov_check(substr_count($log, 'Partial Result: reply of 1: ********') === 3 && substr_count($log, "'hidden' ok") === 0 && substr_count($log, 'ok, output: reply of 1: ******** and ********') === 3, 'recache reply masked');
ss_cov_check(str_contains($log, "ASSERT FAILED 'was ********=reply of 1: ******** and ********") && str_contains($log, "ASSERT FAILED 'was ********<reply of 1: ********") && str_contains($log, "ASSERT FAILED 'a 42>reply of 1: ********") && !str_contains($log, 'hidden') && !str_contains($log, 'c0mmunity'), 'recache assert lines masked');

$GLOBALS['cmd_device_worker_healthy'] = false;
$GLOBALS['cmd_device_replacements']   = [];
$item                                 = ['local_data_id' => 3, 'host_id' => 7, 'action' => POLLER_ACTION_SCRIPT_PHP, 'arg1' => '/script.php sample'];
$error_ds                             = [];
collect_device_data($item, $error_ds, 25);
ss_cov_check($GLOBALS['cmd_device_replacements'] === [['cmd', 1, 'online', 25.0]], 'a broken collection worker is replaced with the same owner and timeout');

$GLOBALS['cmd_device_replacements'] = [];
$GLOBALS['cmd_device_reindex']      = [['data_query_id' => 2, 'action' => POLLER_ACTION_SCRIPT_PHP, 'op' => '=', 'assert_value' => '42', 'arg1' => '/script.php sample']];
$item                               = ['host_id' => 7, 'hostname' => 'host1', 'snmp_community' => '', 'snmp_password' => '', 'snmp_priv_passphrase' => ''];
ping_and_reindex_check($item, false, 25);
ss_cov_check($GLOBALS['cmd_device_replacements'] === [['cmd', 1, 'online', 25.0]], 'a broken reindex worker is replaced with the same owner and timeout');

print "PASS: Script Server replies stay framed, credentials stay masked, and failed workers are replaced\n";
