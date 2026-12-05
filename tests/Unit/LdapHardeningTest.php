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
	'ldap URI, SSL'                => array('ldap://dc.example.com', 1, 'ldaps://dc.example.com'),
	'ldap URI with its port, SSL'  => array('ldap://dc.example.com:3269', 1, 'ldaps://dc.example.com:3269'),
	'upper-case LDAP URI, SSL'     => array('LDAP://dc.example.com', 1, 'ldaps://dc.example.com'),
	'host with its own port'       => array('dc.example.com:3389', 0, 'ldap://dc.example.com:3389'), // NOSONAR plain ldap:// is the expected None transport
	'host with its own port, SSL'  => array('dc.example.com:3269', 1, 'ldaps://dc.example.com:3269'),
	'bracketed IPv6 with its port' => array('[2001:db8::1]:3389', 0, 'ldap://[2001:db8::1]:3389'), // NOSONAR plain ldap:// is the expected None transport
	'list of ldap URIs, SSL'       => array('ldap://dc1.example.com ldap://dc2.example.com:3269', 1, 'ldaps://dc1.example.com ldaps://dc2.example.com:3269'),
	'mixed list, SSL'              => array(" ldap://dc1.example.com\tdc2.example.com:3269  2001:db8::1 ldaps://dc3.example.com ", 1, 'ldaps://dc1.example.com ldaps://dc2.example.com:3269 ldaps://[2001:db8::1]:636 ldaps://dc3.example.com'),
	'mixed list, None'             => array('dc1.example.com dc2.example.com:3389 ldaps://dc3.example.com', 0, 'ldap://dc1.example.com:389 ldap://dc2.example.com:3389 ldaps://dc3.example.com'), // NOSONAR plain ldap:// is the expected None transport
));

test('cacti_ldap_server_uri() leaves out a port setting that is not positive', function (int $port, int $port_ssl, int $encryption, string $expected): void {
	Assert::assertSame($expected, cacti_ldap_server_uri('dc.example.com', $port, $port_ssl, $encryption));
})->with(array(
	'empty LDAP port, None'   => array(0, 636, 0, 'ldap://dc.example.com'), // NOSONAR plain ldap:// is the expected None transport
	'empty LDAPS port, SSL'   => array(389, 0, 1, 'ldaps://dc.example.com'),
	'negative LDAP port, TLS' => array(-1, 636, 2, 'ldap://dc.example.com'), // NOSONAR StartTLS upgrades a plain ldap:// connection
	'LDAP port 1, None'       => array(1, 636, 0, 'ldap://dc.example.com:1'), // NOSONAR plain ldap:// is the expected None transport
));
