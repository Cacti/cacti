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

beforeEach(function (): void {
	rest_api_test_reset();
});

describe('API keys', function () {
	it('generates tokens that parse back into prefix and secret', function () {
		$key = rest_api_key_generate();

		expect($key['token'])->toMatch(REST_API_KEY_REGEX);
		expect(rest_api_key_parse($key['token']))->toBe([$key['prefix'], $key['secret']]);
	});

	it('rejects malformed tokens', function (string $token) {
		expect(rest_api_key_parse($token))->toBeFalse();
	})->with([
		'empty'          => [''],
		'no prefix'      => ['cacti__' . str_repeat('A', 43)],
		'short secret'   => ['cacti_0123abcd_' . str_repeat('A', 42)],
		'upper prefix'   => ['cacti_0123ABCD_' . str_repeat('A', 43)],
		'trailing junk'  => ['cacti_0123abcd_' . str_repeat('A', 43) . 'x'],
	]);

	it('hashes with the secret key of the installation so a database copy alone cannot verify keys', function () {
		$a = rest_api_key_hash('secret');

		expect($a)->toHaveLength(64)->not->toBe(hash('sha256', 'secret'));
		expect(rest_api_key_hash('secret'))->toBe($a);

		$GLOBALS['rest_api_test_secret_key'] = str_repeat('b', 32);

		expect(rest_api_key_hash('secret'))->not->toBe($a);
	});

	it('reads the clock of the database, which can be in another time zone', function () {
		// asked once per request, so in a process of its own
		$code = 'function db_fetch_cell(string $sql) { return date("Y-m-d H:i:s", time() + 7200); } function rest_api_str(mixed $v): string { return (string) $v; }'
			. substr($source = (string) file_get_contents((string) (new ReflectionFunction('rest_api_db_time'))->getFileName()), $start = (int) strpos($source, 'function rest_api_db_time'), (int) strpos($source, "\n}\n", $start) + 3 - $start)
			. 'print rest_api_db_time() - time();';

		expect((int) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)))->toBeGreaterThanOrEqual(7199)->toBeLessThanOrEqual(7201);
	});

	it('takes only scopes the user may pick from the create form, and never all of them unasked', function (mixed $requested, string|false $scopes) {
		expect(rest_api_requested_scopes($requested, ['devices' => 'Devices', 'graphs' => 'Graphs']))->toBe($scopes);
	})->with([
		'one'              => [['devices'], 'devices'],
		'all'              => [['devices', '*'], '*'],
		'not a choice'     => [['devices', 'keys'], 'devices'],
		'no valid choice'  => [['keys'], false],
		'nothing'          => [[], false],
		'field left out'   => [null, false],
		'not a list'       => ['*', false],
		'nested value'     => [[['*']], false],
	]);

	it('derives status from revocation, grace and expiry', function (array $key, string $status) {
		expect(rest_api_key_status($key, strtotime('2026-06-01 12:00:00')))->toBe($status);
	})->with([
		'revoked'      => [['revoked' => 'on', 'expires' => '2027-01-01 00:00:00'], 'revoked'],
		'grace'        => [['revoked' => '', 'grace_until' => '2026-06-03 00:00:00', 'expires' => '2026-09-01 00:00:00'], 'grace'],
		'grace ended'  => [['revoked' => '', 'grace_until' => '2026-05-30 00:00:00', 'expires' => '2026-09-01 00:00:00'], 'expired'],
		'expired'      => [['revoked' => '', 'expires' => '2026-05-31 00:00:00'], 'expired'],
		'expiring'     => [['revoked' => '', 'expires' => '2026-06-10 00:00:00'], 'expiring'],
		'active'       => [['revoked' => '', 'expires' => '2026-09-01 00:00:00'], 'active'],
	]);
});

describe('scopes', function () {
	it('normalises scope lists and keeps the wildcard exclusive', function () {
		expect(rest_api_scopes_normalize(['graphs', 'trees', 'graphs']))->toBe('graphs,trees');
		expect(rest_api_scopes_normalize(['graphs', '*']))->toBe('*');
		expect(rest_api_scopes_normalize('graphs, plugin:apcupsd'))->toBe('graphs,plugin:apcupsd');
		expect(rest_api_scopes_normalize(['dataSources', 'graphTemplates']))->toBe('dataSources,graphTemplates');
	});

	it('refuses a list it cannot read instead of granting more than was asked for', function (array|string $scopes) {
		expect(rest_api_scopes_normalize($scopes))->toBeFalse();
	})->with([
		'nothing'         => [''],
		'no entries'      => [[]],
		'wrong separator' => ['graphs;trees'],
		'one bad entry'   => [['plugin:apcupsd', 'bad scope!']],
	]);

	it('grants only listed scopes', function () {
		expect(rest_api_scope_allows('*', 'devices'))->toBeTrue();
		expect(rest_api_scope_allows('graphs,trees', 'trees'))->toBeTrue();
		expect(rest_api_scope_allows('graphs,trees', 'devices'))->toBeFalse();
		expect(rest_api_scope_allows('graphs', 'plugin:graphs'))->toBeFalse();
	});

	it('grants the items of a tree or data source with the parent scope', function () {
		expect(rest_api_scope_allows('graphs,trees', 'treeItems'))->toBeTrue();
		expect(rest_api_scope_allows('data-sources', 'dataSourceItems'))->toBeTrue();
		expect(rest_api_scope_allows('treeItems', 'trees'))->toBeFalse();
		expect(rest_api_scope_allows('graphs', 'treeItems'))->toBeFalse();
	});

	it('still honours keys scoped before collection ids became camelCase', function () {
		expect(rest_api_scope_allows('graphs,data-sources', 'dataSources'))->toBeTrue();
		expect(rest_api_scope_allows('graphs,data-sources', 'dataTemplates'))->toBeFalse();
	});
});

describe('network allowlists', function () {
	it('normalises addresses and ranges', function () {
		expect(rest_api_cidrs_normalize("10.0.0.0/8, 192.168.1.20\n2001:db8::/32"))->toBe('10.0.0.0/8,192.168.1.20/32,2001:db8::/32');
		expect(rest_api_cidrs_normalize(''))->toBe('');
	});

	it('rejects invalid entries', function (string $input) {
		expect(rest_api_cidrs_normalize($input))->toBeFalse();
	})->with(['10.0.0.0/33', 'not-an-ip', '10.0.0.0/x', '2001:db8::/129']);

	it('matches addresses against ranges', function (string $ip, string $cidrs, bool $allowed) {
		expect(rest_api_ip_allowed($ip, $cidrs))->toBe($allowed);
	})->with([
		'empty list allows'     => ['203.0.113.9', '', true],
		'inside /8'             => ['10.20.30.40', '10.0.0.0/8', true],
		'outside /8'            => ['11.0.0.1', '10.0.0.0/8', false],
		'partial byte /20 in'   => ['172.16.15.255', '172.16.0.0/20', true],
		'partial byte /20 out'  => ['172.16.16.0', '172.16.0.0/20', false],
		'exact host'            => ['192.168.1.20', '192.168.1.20/32', true],
		'ipv6 in'               => ['2001:db8:1::5', '2001:db8::/32', true],
		'ipv4 vs ipv6 list'     => ['10.0.0.1', '2001:db8::/32', false],
		'garbage address'       => ['nope', '10.0.0.0/8', false],
	]);

	it('tells whether every network of a list lies inside another list', function (string $cidrs, string $outer, bool $within) {
		expect(rest_api_cidrs_within($cidrs, $outer))->toBe($within);
	})->with([
		'any outer'            => ['0.0.0.0/0', '', true],
		'any inner'            => ['', '10.0.0.0/8', false],
		'narrower inside'      => ['10.1.0.0/16,10.2.3.4/32', '10.0.0.0/8', true],
		'same range'           => ['10.0.0.0/8', '10.0.0.0/8', true],
		'wider than outer'     => ['10.0.0.0/7', '10.0.0.0/8', false],
		'everything'           => ['0.0.0.0/0', '10.0.0.0/8', false],
		'one of two outside'   => ['10.1.0.0/16,192.168.0.0/24', '10.0.0.0/8', false],
		'second outer range'   => ['192.168.1.0/24', '10.0.0.0/8,192.168.0.0/16', true],
		'ipv6 inside'          => ['2001:db8:1::/48', '2001:db8::/32', true],
		'ipv4 in ipv6 outer'   => ['10.0.0.0/8', '2001:db8::/32', false],
	]);
});

describe('key download', function () {
	it('names the file after the key, safely', function () {
		expect(rest_api_key_filename('Grafana Prod #2'))->toBe('cacti-api-key-grafana-prod-2.env');
		expect(rest_api_key_filename('../../etc/passwd'))->toBe('cacti-api-key-etc-passwd.env');
		expect(rest_api_key_filename('***'))->toBe('cacti-api-key.env');
		expect(strlen(rest_api_key_filename(str_repeat('a', 100))))->toBe(strlen('cacti-api-key-.env') + 40);
	});

	it('writes the URL and key as environment variables with storage advice', function () {
		$file = rest_api_key_file("ci\nINJECTED=1", 'cacti_1a2b3c4d_' . str_repeat('x', 43), 'https://cacti.example.com/cacti/api/v1');

		expect($file)->toStartWith('# Cacti REST API key "ci INJECTED=1", created ')
			->toContain("CACTI_API_URL=https://cacti.example.com/cacti/api/v1\n")
			->toContain('CACTI_API_KEY=cacti_1a2b3c4d_' . str_repeat('x', 43) . "\n")
			->toContain('password manager')
			->toContain('never in version control');
		expect(preg_match_all('/^[A-Z_]+=/m', $file))->toBe(2);
	});
});
