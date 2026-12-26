<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Guards cacti_snmp_session_from_host()'s mapping from a $host row to the
 * positional cacti_snmp_session() arguments, with no DB and no SNMP: a drift in
 * the field order or a dropped default would silently change SNMPv3 sessions.
 */

use Cacti\Tests\Helpers\PhpSource;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__, 4) . '/lib/snmp.php';

/*
 * Load the shipped cacti_snmp_session_from_host() into its own namespace next to
 * a cacti_snmp_session() that returns the arguments it was given, so the test
 * sees exactly what the real helper passes on without opening an SNMP session.
 */
if (!function_exists('CactiTest\SnmpFromHost\cacti_snmp_session_from_host')) {
	$definition = PhpSource::functionDefinition((string) file_get_contents(dirname(__DIR__, 4) . '/lib/snmp.php'), 'cacti_snmp_session_from_host');

	eval('namespace CactiTest\SnmpFromHost; function cacti_snmp_session(mixed ...$args) : array { return $args; } ' . $definition['code']);
}

test('maps the host columns in cacti_snmp_session parameter order', function () {
	$order = [
		'hostname', 'snmp_community', 'snmp_version', 'snmp_username', 'snmp_password',
		'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol',
		'snmp_context', 'snmp_engine_id', 'snmp_port', 'snmp_timeout',
		'ping_retries', 'max_oids',
	];

	// give every column a value naming itself, so any swap shows up
	$host = array_combine($order, $order);

	expect(\CactiTest\SnmpFromHost\cacti_snmp_session_from_host($host, 25))->toBe([...$order, 25]);
});

test('falls back to the cacti_snmp_session defaults for optional columns', function () {
	$args = \CactiTest\SnmpFromHost\cacti_snmp_session_from_host([]);

	// the default numbers must match cacti_snmp_session()'s own defaults
	$defaults = array_slice((new ReflectionFunction('cacti_snmp_session'))->getParameters(), 10);

	expect(array_slice($args, 10))->toBe([161, 500, 0, 10, 10])
		->and(array_map(static fn (ReflectionParameter $parameter) : mixed => $parameter->getDefaultValue(), $defaults))->toBe([161, 500, 0, 10, 10])
		->and(array_slice($args, 0, 10))->toBe(array_fill(0, 10, ''));
});

test('delegates to cacti_snmp_session rather than reimplementing it', function () {
	// the stand-in's return value comes back unchanged, so the helper returns the session it was given
	expect(\CactiTest\SnmpFromHost\cacti_snmp_session_from_host(['hostname' => 'h']))->toBeArray()
		->and(\CactiTest\SnmpFromHost\cacti_snmp_session_from_host(['hostname' => 'h'])[0])->toBe('h');
});
