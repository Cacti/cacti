<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace ScriptPathRejectionFixture;

$root = dirname(__DIR__, 4);
require_once $root . '/tests/Helpers/SourceSlice.php';

function db_fetch_row_prepared($sql, $params = array()) {
	return array_shift($GLOBALS['script_path_rejection']['rows']);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return $GLOBALS['script_path_rejection']['fields'];
}

function read_config_option($name) {
	return '/usr/bin/' . $name;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['script_path_rejection']['logs'][] = $message;
}

if (!function_exists(__NAMESPACE__ . '\\get_full_script_path')) {
	\cacti_fixture_source_function($root . '/lib/functions.php', 'log_unsupported_data_input', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/functions.php', 'get_full_script_path', __NAMESPACE__);
	\cacti_fixture_source_function($root . '/lib/functions.php', 'get_full_test_script_path', __NAMESPACE__);
}

const SCRIPT_PATH_REJECTION_REASON = 'The input string uses shell syntax that is not supported together with input fields, such as backticks, $((...)) with variables or a variable as the command name.  Use $(...) for backticks.  Put double quotes around $(...) and variables in [ ] and test.  For anything else, put the command in a wrapper script and call that script from the input string.';

beforeEach(function () {
	$GLOBALS['script_path_rejection_config'] = $GLOBALS['config'];
	$GLOBALS['config']['cacti_server_os']    = 'unix';
	$GLOBALS['config']['base_path']          = '/var/www/cacti';
	$GLOBALS['script_path_rejection']        = array(
		'rows'   => array(),
		'fields' => array(array('data_name' => 'field', 'value' => 'v')),
		'logs'   => array(),
	);
});

afterEach(function () {
	$GLOBALS['config'] = $GLOBALS['script_path_rejection_config'];
});

function script_path_rejection_poller($input_string, $data_input_id = 3) {
	$GLOBALS['script_path_rejection']['rows'] = array(
		array('id' => 7, 'data_input_id' => $data_input_id, 'data_input_name' => 'Load', 'type_id' => 1, 'input_string' => $input_string),
	);

	return get_full_script_path(42);
}

function script_path_rejection_test($input_string, $data_input_id = 3) {
	$GLOBALS['script_path_rejection']['rows'] = array(
		array('id' => 7, 'data_input_id' => $data_input_id, 'data_input_name' => 'Load', 'type_id' => 1, 'input_string' => $input_string),
		array('id' => 5, 'hostname' => 'host'),
	);

	return get_full_test_script_path(9, 5);
}

test('rejected input strings are logged and return false instead of an empty command', function (string $template) {
	static $id = 100;

	expect(script_path_rejection_poller($template, ++$id))->toBeFalse()
		->and($GLOBALS['script_path_rejection']['logs'])->toHaveCount(1)
		->and($GLOBALS['script_path_rejection']['logs'][0])->toBe("WARNING: Data Input Method[$id] 'Load' cannot run, first seen for Data Source[42].  " . SCRIPT_PATH_REJECTION_REASON);

	$GLOBALS['script_path_rejection']['logs'] = array();

	expect(script_path_rejection_test($template, ++$id))->toBeFalse()
		->and($GLOBALS['script_path_rejection']['logs'])->toHaveCount(1)
		->and($GLOBALS['script_path_rejection']['logs'][0])->toBe("WARNING: Data Input Method[$id] 'Load' cannot run, first seen for Data Template[9] and Device[5].  " . SCRIPT_PATH_REJECTION_REASON);
})->with(array(
	'comment in a substitution'     => array('<path_php_binary> $(cmd # ) <field>)'),
	'${...} operator'               => array('cmd ${FOO:-<field>}'),
	'arithmetic expansion'          => array('cmd $((1+<field>))'),
	'field inside backticks'        => array('`printf %s <field>`'),
));

test('a method is logged once per process until its input string changes', function () {
	$logs = &$GLOBALS['script_path_rejection']['logs'];

	foreach (['cmd `printf %s <field>`', 'cmd `printf %s <field>`', 'cmd $((<field>))', 'cmd $((<field>))'] as $template) {
		expect(script_path_rejection_poller($template, 90))->toBeFalse();
	}

	expect($logs)->toHaveCount(2);

	script_path_rejection_poller('cmd `printf %s <field>`', 91);

	expect($logs)->toHaveCount(3)->and(implode('', $logs))->not->toContain("'v'");
});

test('an input string without a command is reported as empty', function () {
	expect(script_path_rejection_poller('', 92))->toBeFalse()
		->and(script_path_rejection_poller('<gone>', 93))->toBeFalse()
		->and($GLOBALS['script_path_rejection']['logs'])->toBe([
			"WARNING: Data Input Method[92] 'Load' cannot run, first seen for Data Source[42].  The input string gives an empty command.",
			"WARNING: Data Input Method[93] 'Load' cannot run, first seen for Data Source[42].  The input string gives an empty command.",
		]);
});

test('accepted input strings are substituted without logging', function () {
	expect(script_path_rejection_poller('<path_php_binary> -q <path_cacti>/scripts/ss.php "$(printf x)<field>" <unset>'))
		->toBe("/usr/bin/path_php_binary -q /var/www/cacti/scripts/ss.php \"\$(printf x)\"'v'\"\" ")
		->and(script_path_rejection_test('perl <path_cacti>/scripts/x.pl <field>'))
		->toBe("perl /var/www/cacti/scripts/x.pl 'v'")
		->and($GLOBALS['script_path_rejection']['logs'])->toBe(array());
});

test('both callers pass an empty field as an empty argument', function () {
	$GLOBALS['script_path_rejection']['fields'] = array(
		array('data_name' => 'first', 'value' => ''),
		array('data_name' => 'second', 'value' => null),
		array('data_name' => 'field', 'value' => 'v'),
	);

	expect(script_path_rejection_poller('perl x.pl <first> <second> <field>'))->toBe("perl x.pl '' '' 'v'")
		->and(script_path_rejection_test('perl x.pl <first> <second> <field>'))->toBe("perl x.pl '' '' 'v'");
});

test('both callers pass a field value that looks like a placeholder unchanged', function () {
	$GLOBALS['script_path_rejection']['fields'][0]['value'] = 'a<b>c';

	expect(script_path_rejection_poller('perl x.pl <field>'))->toBe("perl x.pl 'a<b>c'")
		->and(script_path_rejection_test('perl x.pl <field>'))->toBe("perl x.pl 'a<b>c'");
});

test('both callers return false when the data input row is missing', function () {
	$GLOBALS['script_path_rejection']['rows'] = array(array(), array());

	expect(get_full_script_path(42))->toBeFalse()
		->and(get_full_test_script_path(9, 5))->toBeFalse()
		->and($GLOBALS['script_path_rejection']['logs'])->toBe(array());
});

test('callers skip a script data source whose command could not be built', function () use ($root) {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, $root . '/tests/fixtures/Core/ScriptCommandRejection.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = stream_get_contents($pipes[1]);
	$errors  = stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0)
		->and($errors)->toBe('')
		->and($output)->toContain('script-command-rejection');
});
