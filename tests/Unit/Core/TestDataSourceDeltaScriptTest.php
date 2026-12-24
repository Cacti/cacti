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
 * A script reporting the change since its previous run has nothing to report on
 * its first run. tests/fixtures/Core/TestDataSourceDeltaProbe.php runs the unchanged
 * test_data_source() with the script outputs of each run.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function test_data_source_delta(string $type, array ...$runs) : array {
	return test_data_source_delta_probe(array('type' => $type, 'runs' => $runs));
}

function test_data_source_delta_probe(array $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/TestDataSourceDeltaProbe.php', array(json_encode($scenario)));
}

test('a script without a sample on its first run is run once more', function ($type, $first, $command) {
	[$run] = test_data_source_delta($type, array($first, 'reads:0 writes:12'));

	expect($run['result'])->toBeTrue()
		->and($run['commands'])->toBe(array($command, $command));
})->with(array(
	'script server' => array('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', 'reads:U writes:U', '/usr/bin/php -q /cacti/scripts/ss_delta.php 1'),
	'silent script server' => array('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', '', '/usr/bin/php -q /cacti/scripts/ss_delta.php 1'),
	'script'        => array('DATA_INPUT_TYPE_SCRIPT', 'U', '/cacti/scripts/ss_delta.php ss_delta 1'),
	'script with a newline' => array('DATA_INPUT_TYPE_SCRIPT', "U\n", '/cacti/scripts/ss_delta.php ss_delta 1'),
));

test('a valid first sample is not taken twice, and a second U still fails', function () {
	[$valid, $unknown] = test_data_source_delta('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER',
		array('reads:3 writes:4'),
		array('reads:U writes:U', 'reads:U writes:U', 'reads:1 writes:1'));

	expect($valid['result'])->toBeTrue()
		->and($valid['commands'])->toHaveCount(1)
		->and($unknown['result'])->toBeFalse()
		->and($unknown['commands'])->toHaveCount(2);
});

test('a script server value of zero is a valid sample', function ($output) {
	[$run] = test_data_source_delta('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', array($output, 'U'));

	expect($run['result'])->toBeTrue()
		->and($run['commands'])->toHaveCount(1);
})->with(array('zero' => array('0'), 'zero with a newline' => array("0\n")));

test('a script server script that does not exist is not run again', function () {
	[$run] = test_data_source_delta_probe(array('type' => 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', 'missing' => true, 'runs' => array(array('reads:0 writes:12'))));

	expect($run)->toBe(array('result' => false, 'commands' => array()));
});

function test_data_source_trace(array $calls) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/DsvLogRedactionProbe.php', array(json_encode($calls)));
}

test('the Data Source trace masks the SNMP credentials of a device and its fields', function () {
	$lines = test_data_source_trace(array(
		array('host', array('id' => 81, 'hostname' => 'router', 'snmp_community' => 'r7Community', 'snmp_username' => 'r7user',
			'snmp_password' => 'r7AuthPass', 'snmp_priv_passphrase' => 'r7PrivPass')),
		array('SNMP data_template_data', array(array('id' => 4, 'type_code' => 'snmp_password', 'value' => 'r7FieldPass'),
			array('id' => 1, 'type_code' => 'hostname', 'value' => 'router'))),
		array('SNMP value snmp_priv_passphrase', 'r7Pr'),
		array('SNMP value replace template snmp_community', 'abc'),
		array('script', '/usr/share/cacti/scripts/ss_query.php router r7Community 161'),
		array('output', 'value:12'),
	));

	$trace = implode("\n", $lines);

	expect($trace)->not->toContain('r7Community')
		->and($trace)->not->toContain('r7AuthPass')
		->and($trace)->not->toContain('r7PrivPass')
		->and($trace)->not->toContain('r7FieldPass')
		->and($trace)->not->toContain('r7Pr"')
		->and($lines[3])->toBe('DSTRACE SNMP value replace template snmp_community = ********')
		->and($lines[4])->toBe('DSTRACE script = /usr/share/cacti/scripts/ss_query.php router ******** 161')
		->and($lines[5])->toBe('DSTRACE output = value:12')
		->and($trace)->toContain('"snmp_username":"r7user"')
		->and($trace)->toContain('"type_code":"hostname","value":"router"');
});

test('the Data Source trace keeps empty credentials and other values as they are', function () {
	$lines = test_data_source_trace(array(
		array('host', array('snmp_community' => '', 'snmp_password' => '', 'description' => 'edge')),
		array('SNMP value snmp_community', ''),
		array('num_output_fields', 1),
		array('script_path', null),
	));

	expect($lines)->toBe(array(
		'DSTRACE host = {"snmp_community":"","snmp_password":"","description":"edge"}',
		'DSTRACE SNMP value snmp_community = ',
		'DSTRACE num_output_fields = 1',
		'DSTRACE script_path = NULL',
	));
});

test('the Data Source trace masks the whole New Graphs custom data', function () {
	$custom = array('custom_data' => array(5 => array(41 => 'r7Cu', 42 => 'eth0')), 'graph_template' => array('title' => 'Traffic'));
	$lines  = test_data_source_trace(array(
		array('test_data_source', array('data_template_id' => 5, 'suggested_vals' => $custom)),
		array('test_data_source', array('dt' => 5, 'values' => $custom)),
	));

	expect($lines)->toBe(array(
		'DSTRACE test_data_source = {"data_template_id":5,"suggested_vals":{"custom_data":"********","graph_template":{"title":"Traffic"}}}',
		'DSTRACE test_data_source = {"dt":5,"values":{"custom_data":"********","graph_template":{"title":"Traffic"}}}',
	));
});

test('the Data Source trace names the script it runs without its command line', function ($type) {
	[$run] = test_data_source_delta_probe(array('type' => $type, 'trace' => true,
		'path' => "/cacti/scripts/ss_query.php ss_query 'router' 'r7C' 161", 'runs' => array(array('value:12'))));

	$trace = implode("\n", $run['trace']);

	expect($run['result'])->toBeTrue()
		->and($run['commands'][0])->toContain("'r7C'")
		->and($trace)->not->toContain('r7C')
		->and($trace)->not->toContain('router')
		->and($trace)->toContain('script = {"data_input_id":7,"data_input":"fixture","resolved":true}')
		->and($trace)->toContain('script attempt = 1');
})->with(array('script server' => array('DATA_INPUT_TYPE_PHP_SCRIPT_SERVER'), 'script' => array('DATA_INPUT_TYPE_SCRIPT')));

test('the Data Source trace records the length and validity of script output, not the output', function (array $outputs, bool $valid, int $length) {
	[$run] = test_data_source_delta_probe(array('type' => 'DATA_INPUT_TYPE_SCRIPT', 'trace' => true, 'runs' => array($outputs)));

	expect($run['result'])->toBe($valid)
		->and(implode("\n", $run['trace']))->not->toContain('r7C')
		->and($run['trace'])->toContain('output = {"length":' . $length . ',"valid":' . ($valid ? 'true' : 'false') . '}');
})->with(array(
	'unparsable output' => array(array('in:r7C'), false, 6),
	'diagnostic output' => array(array('error: community r7C refused', 'error: community r7C refused'), false, 28),
	'valid sample'      => array(array('in:12 out:7'), true, 11),
));

test('the Data Source trace masks credentials in string values only, keeping keys and typed values', function () {
	$lines = test_data_source_trace(array(
		array('host', array('snmp_community' => 'false', 'description' => 'edge')),
		array('output', array('length' => 28, 'valid' => false, 'empty' => null)),
		array('script', array('false' => 1, 'command' => 'ss_query router false 161', 'nested' => array('arg' => 'false'))),
		array('output', 'reply from false'),
		array('num_output_fields', 1),
	));

	expect(array_slice($lines, 1))->toBe(array(
		'DSTRACE output = {"length":28,"valid":false,"empty":null}',
		'DSTRACE script = {"false":1,"command":"ss_query router ******** 161","nested":{"arg":"********"}}',
		'DSTRACE output = reply from ********',
		'DSTRACE num_output_fields = 1',
	));
});

/* Device - Uptime reads the uptime the poller stored, so a device not polled yet is asked directly */
function test_data_source_uptime(array $scenario) : array {
	$host = array('hostname' => 'r7host', 'snmp_community' => 'public', 'snmp_version' => 2, 'snmp_username' => '', 'snmp_password' => '',
		'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_engine_id' => '',
		'snmp_port' => 161, 'snmp_timeout' => 500, 'ping_retries' => 1, 'max_oids' => 10);

	[$run] = test_data_source_delta_probe($scenario + array('type' => 'DATA_INPUT_TYPE_PHP_SCRIPT_SERVER', 'host' => $host,
		'input' => '<path_cacti>/scripts/ss_hstats.php ss_hstats <host_id> uptime', 'runs' => array(array('U'))));

	return $run;
}

test('the Device - Uptime data source is accepted when the device answers its sysUpTimeInstance', function () {
	expect(test_data_source_uptime(array('uptime' => '4211')))->toBe(array(
		'result'   => true,
		'commands' => array(),
		'snmp'     => array('session r7host v2', 'get .1.3.6.1.2.1.1.3.0'),
	));
});

test('the Device - Uptime data source is refused when the device does not answer', function (array $scenario, array $snmp) {
	$run = test_data_source_uptime($scenario);

	expect($run['result'])->toBeFalse()
		->and($run['commands'])->toBe(array())
		->and($run['snmp'])->toBe($snmp);
})->with(array(
	'no answer'          => array(array('uptime' => 'U'), array('session r7host v2', 'get .1.3.6.1.2.1.1.3.0', 'get .1.3.6.1.6.3.10.2.1.3.0')),
	'no usable engine time' => array(array('uptime' => 'U', 'engine' => '0'), array('session r7host v2', 'get .1.3.6.1.2.1.1.3.0', 'get .1.3.6.1.6.3.10.2.1.3.0')),
	'no session'         => array(array(), array('session r7host v2')),
	'a device with no SNMP' => array(array('uptime' => '4211', 'host' => array('snmp_version' => 0)), array()),
));

test('the Device - Uptime data source is accepted from the snmpEngineTime of a device without sysUpTimeInstance', function () {
	expect(test_data_source_uptime(array('uptime' => 'U', 'engine' => '86400')))->toBe(array(
		'result'   => true,
		'commands' => array(),
		'snmp'     => array('session r7host v2', 'get .1.3.6.1.2.1.1.3.0', 'get .1.3.6.1.6.3.10.2.1.3.0'),
	));
});

test('another ss_hstats statistic still runs its script', function () {
	$run = test_data_source_uptime(array('uptime' => '4211', 'input' => '<path_cacti>/scripts/ss_hstats.php ss_hstats <host_id> polling_time',
		'runs' => array(array('0.42'))));

	expect($run)->toBe(array('result' => true, 'commands' => array('/usr/bin/php -q /cacti/scripts/ss_delta.php 1'), 'snmp' => array()));
});