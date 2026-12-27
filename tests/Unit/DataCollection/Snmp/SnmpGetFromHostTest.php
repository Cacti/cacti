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
 */

/*
 * cacti_snmp_get_from_host() passes each setting of a device row to the argument
 * of cacti_snmp_get() that it belongs to.
 */

namespace Cacti\Test\SnmpGetFromHost;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/snmp.php';

/** Records the arguments by the names the real function gives them. */
function cacti_snmp_get(mixed ...$args) : string {
	$names = array_map(static fn (\ReflectionParameter $parameter) : string => $parameter->getName(), (new \ReflectionFunction('cacti_snmp_get'))->getParameters());

	$GLOBALS['snmp_get_from_host'] = array_combine(array_slice($names, 0, count($args)), $args);

	return '1';
}

/** Records the session arguments by name, as cacti_snmp_get() above does. */
function cacti_snmp_session(mixed ...$args) : object {
	$names = array_map(static fn (\ReflectionParameter $parameter) : string => $parameter->getName(), (new \ReflectionFunction('cacti_snmp_session'))->getParameters());

	$GLOBALS['snmp_session_from_host'] = array_combine(array_slice($names, 0, count($args)), $args);

	return new \stdClass();
}

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/snmp.php', 'cacti_snmp_get_from_host', __NAMESPACE__);
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/snmp.php', 'cacti_snmp_session_from_host', __NAMESPACE__);

afterEach(function () : void {
	unset($GLOBALS['snmp_get_from_host'], $GLOBALS['snmp_session_from_host']);
});

test('each column reaches its own argument', function () : void {
	$host = [
		'hostname'             => 'device.example',
		'snmp_community'       => 'community',
		'snmp_version'         => '3',
		'snmp_username'        => 'user',
		'snmp_password'        => 'auth',
		'snmp_auth_protocol'   => 'SHA',
		'snmp_priv_passphrase' => 'priv',
		'snmp_priv_protocol'   => 'AES',
		'snmp_context'         => 'context',
		'snmp_port'            => '1161',
		'snmp_timeout'         => '700',
		'snmp_retries'         => '4',
		'ping_retries'         => '9',
		'snmp_engine_id'       => '8000',
	];

	expect(cacti_snmp_get_from_host($host, '.1.3', SNMP_STRING_OUTPUT_HEX))->toBe('1')
		->and($GLOBALS['snmp_get_from_host'])->toBe([
			'hostname'            => 'device.example',
			'community'           => 'community',
			'oid'                 => '.1.3',
			'version'             => '3',
			'auth_user'           => 'user',
			'auth_pass'           => 'auth',
			'auth_proto'          => 'SHA',
			'priv_pass'           => 'priv',
			'priv_proto'          => 'AES',
			'context'             => 'context',
			'port'                => '1161',
			'timeout_ms'          => '700',
			'retries'             => '4',
			'environ'             => SNMP_POLLER,
			'engineid'            => '8000',
			'value_output_format' => SNMP_STRING_OUTPUT_HEX,
		]);
});

test('a missing column falls back to the default of cacti_snmp_get()', function () : void {
	cacti_snmp_get_from_host(['hostname' => 'device.example'], '.1.3', environ: 'SNMP');

	foreach ((new \ReflectionFunction('cacti_snmp_get'))->getParameters() as $parameter) {
		if ($parameter->isOptional() && $parameter->getName() !== 'native_get') {
			expect($GLOBALS['snmp_get_from_host'][$parameter->getName()])->toBe($parameter->getDefaultValue(), $parameter->getName());
		}
	}
});

test('a session uses the SNMP retries of the Device, as a single get does', function (array $host, int $retries) : void {
	cacti_snmp_session_from_host(['hostname' => 'device.example'] + $host);
	cacti_snmp_get_from_host(['hostname' => 'device.example'] + $host, '.1.3');

	expect($GLOBALS['snmp_session_from_host']['retries'])->toBe($retries)
		->and($GLOBALS['snmp_get_from_host']['retries'])->toBe($retries === 9 ? 0 : $retries);
})->with([
	'both columns'            => [['snmp_retries' => 4, 'ping_retries' => 9], 4],
	'a row without either'    => [[], 0],
	// A row read before snmp_retries was selected keeps the retries it had.
	'only the ping retries'   => [['ping_retries' => 9], 9],
]);
