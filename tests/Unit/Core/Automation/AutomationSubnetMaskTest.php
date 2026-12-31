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

declare(strict_types = 1);

require_once dirname(__DIR__, 4) . '/lib/api_automation.php';

describe('automation_get_valid_mask', function () : void {
	it('turns a prefix length into its dotted mask and host count', function (string $prefix, string $subnet, int $count) : void {
		$mask = automation_get_valid_mask($prefix);

		expect($mask['cidr'])->toEqual((int) $prefix)
			->and($mask['subnet'])->toBe($subnet)
			->and($mask['count'])->toBe($count);
	})->with([
		'/1'  => ['1', '128.0.0.0', 2147483647],
		'/8'  => ['8', '255.0.0.0', 16777215],
		'/16' => ['16', '255.255.0.0', 65535],
		'/24' => ['24', '255.255.255.0', 255],
		'/30' => ['30', '255.255.255.252', 3],
		'/31' => ['31', '255.255.255.254', 1],
		'/32' => ['32', '255.255.255.255', 1],
	]);

	it('reads a dotted mask back into a prefix length', function (string $dotted, int $cidr, int $count) : void {
		$mask = automation_get_valid_mask($dotted);

		expect($mask['cidr'])->toBe($cidr)
			->and($mask['subnet'])->toBe($dotted)
			->and($mask['count'])->toBe($count);
	})->with([
		'class A'    => ['255.0.0.0', 8, 16777215],
		'class C'    => ['255.255.255.0', 24, 255],
		'small'      => ['255.255.255.248', 29, 7],
		'host route' => ['255.255.255.255', 32, 1],
	]);

	it('rejects what is not a usable mask', function (string $input) : void {
		expect(automation_get_valid_mask($input))->toBeFalse();
	})->with([
		'prefix zero'         => '0',
		'prefix too long'     => '33',
		'negative'            => '-8',
		'blank'               => '',
		'text'                => 'slash24',
		'trailing space'      => '24 ',
		'all zero mask'       => '0.0.0.0',
		'gap in the mask'     => '255.0.255.0',
		'inverted mask'       => '0.0.0.255',
		'too few octets'      => '255.255.255',
		'octet out of range'  => '255.255.255.256',
	]);
});

describe('automation_get_valid_subnet_cidr', function () : void {
	it('counts the leading one bits of a contiguous mask', function (string $mask, int $cidr) : void {
		expect(automation_get_valid_subnet_cidr($mask))->toBe(['cidr' => $cidr, 'subnet' => $mask]);
	})->with([
		'/1'  => ['128.0.0.0', 1],
		'/9'  => ['255.128.0.0', 9],
		'/25' => ['255.255.255.128', 25],
		'/32' => ['255.255.255.255', 32],
	]);

	it('refuses a mask whose ones are not contiguous', function (string $mask) : void {
		expect(automation_get_valid_subnet_cidr($mask))->toBeFalse();
	})->with([
		'hole'       => '255.0.255.0',
		'low bit'    => '255.255.255.1',
		'zero'       => '0.0.0.0',
		'not an ip'  => 'mask',
	]);
});

describe('automation_get_valid_ip', function () : void {
	it('returns a dotted quad unchanged', function () : void {
		expect(automation_get_valid_ip('10.20.30.40'))->toBe('10.20.30.40');
	});

	it('refuses anything that is not a complete IPv4 address', function (string $input) : void {
		expect(automation_get_valid_ip($input))->toBeFalse();
	})->with([
		'octet too big'   => '256.1.1.1',
		'three octets'    => '1.2.3',
		'leading zero'    => '010.0.0.1',
		'trailing space'  => '1.2.3.4 ',
		'hostname'        => 'router.example.com',
		'ipv6'            => '::1',
		'empty'           => '',
	]);
});

describe('automation_masktocidr', function () : void {
	it('converts a contiguous mask to its prefix length', function (string $mask, int $cidr) : void {
		expect(automation_masktocidr($mask))->toEqual($cidr);
	})->with([
		'/0'  => ['0.0.0.0', 0],
		'/1'  => ['128.0.0.0', 1],
		'/8'  => ['255.0.0.0', 8],
		'/24' => ['255.255.255.0', 24],
		'/32' => ['255.255.255.255', 32],
	]);

	it('returns false for text that is not an address', function (string $input) : void {
		expect(automation_masktocidr($input))->toBeFalse();
	})->with([
		'text'  => 'x',
		'empty' => '',
	]);
});
