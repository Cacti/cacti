<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

if (!function_exists('read_config_option')) {
	function read_config_option(string $name, bool $force = false) : mixed {
		return '';
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof(mixed $item) : int {
		return is_array($item) || $item instanceof Countable ? count($item) : 0;
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log(string $string, bool $output = false, string $environ = 'AUTH', int $level = 0) : void {
	}
}

if (!function_exists('__')) {
	function __(string $text) : string {
		return $text;
	}
}

require_once dirname(__DIR__, 2) . '/lib/ldap.php';

test('cacti_ldap_server_uri() turns a Server(s) entry into the ldap_connect() target', function (string $host, int $encryption, string $expected): void {
	Assert::assertSame($expected, cacti_ldap_server_uri($host, 389, 636, $encryption));
})->with(array(
	'bare host, None'              => array('ldap.example.com', 0, 'ldap://ldap.example.com:389'), // NOSONAR plain ldap:// is the expected None transport
	'bare host, StartTLS'          => array('ldap.example.com', 2, 'ldap://ldap.example.com:389'), // NOSONAR StartTLS upgrades a plain ldap:// connection
	'trimmed host, SSL'            => array(' ldap.example.com ', 1, 'ldaps://ldap.example.com:636'),
	'bare IPv6 address'            => array('2001:db8::1', 0, 'ldap://[2001:db8::1]:389'), // NOSONAR plain ldap:// is the expected None transport
	'bracketed IPv6 address, SSL'  => array('[::1]', 1, 'ldaps://[::1]:636'),
	'IPv4 address'                 => array('192.0.2.10', 0, 'ldap://192.0.2.10:389'), // NOSONAR plain ldap:// is the expected None transport
	'ldap URI without a port'      => array('ldap://dc.example.com', 0, 'ldap://dc.example.com'), // NOSONAR a configured URI is passed through unchanged
	'ldap URI with its own port'   => array('ldap://dc.example.com:3389', 2, 'ldap://dc.example.com:3389'), // NOSONAR a configured URI is passed through unchanged
	'trimmed ldaps URI, None'      => array(' ldaps://dc1.example.com:3269 ', 0, 'ldaps://dc1.example.com:3269'),
	'ldaps URI, SSL'               => array('ldaps://dc1.example.com:3269', 1, 'ldaps://dc1.example.com:3269'),
	'ldapi URI'                    => array('ldapi://%2Fvar%2Frun%2Fslapd%2Fldapi', 0, 'ldapi://%2Fvar%2Frun%2Fslapd%2Fldapi'),
));
