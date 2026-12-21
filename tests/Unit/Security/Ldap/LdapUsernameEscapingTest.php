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

/*
 * The Ldap class splices the login username into the configured DN template and
 * search filter. A DN and a filter have separate grammars (RFC 4514 and RFC 4515),
 * so the name is escaped for the context it lands in: a name that carries DN
 * punctuation must stay inside one RDN value, and a name that carries filter
 * punctuation, escapes included, must stay inside one assertion value.
 *
 * Authenticate(), Search(), Getcn() and the group lookups run here as production
 * code. The ldap_*() calls are answered by doubles in the file namespace, which
 * record the DN and the filters the directory server would have been sent.
 */

namespace Cacti\Tests\LdapUsernameEscaping;

require_once dirname(__DIR__, 3) . '/Fixtures/Core/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/ldap.php';

// The production code tests results with instanceof LDAP\Result, which resolves
// to this class inside the file namespace. PHP names are not case sensitive, so
// this class also stands for Ldap: it stops the slice loader importing the real
// class, and answers Ldap::RecordError(), which the production methods call on
// an instance that is not an Ldap (PHP refuses that for the real method).
final class LDAP {
	public static function RecordError(array $output, string $section = 'LDAP') : void {
	}
}

final class Result {
	public function __construct(public int $count) {
	}
}

class_alias(Result::class, __NAMESPACE__ . '\\LDAP\\Result');

function cacti_log(string $string, bool $output = false, string $environ = 'CMDPHP', ?int $level = null) : void {
}

function ldap_close(mixed $connection) : bool {
	return true;
}

function ldap_bind(mixed $connection, ?string $dn = null, ?string $password = null) : bool {
	$GLOBALS['lue_binds'][] = $dn;

	return true;
}

function ldap_errno(mixed $connection) : int {
	return $GLOBALS['lue_errno'];
}

function ldap_search(mixed $connection, string $base, string $filter, array $attributes = []) : mixed {
	$GLOBALS['lue_searches'][] = [$base, $filter];

	return $GLOBALS['lue_search_result'];
}

function ldap_read(mixed $connection, string $base, string $filter, array $attributes = []) : mixed {
	$GLOBALS['lue_reads'][] = [$base, $filter];

	return array_shift($GLOBALS['lue_read_results']) ?? false;
}

function ldap_count_entries(mixed $connection, mixed $result) : int {
	return $result->count;
}

function ldap_get_entries(mixed $connection, mixed $result) : array|false {
	return array_shift($GLOBALS['lue_entries']) ?? ['count' => 0];
}

function ldap_exop_whoami(mixed $connection) : string|false {
	return false;
}

$lue_stubs = <<<'PHP'
	public function SetLdapHandler() : void {
	}
	public function RestoreCactiHandler() : void {
	}
	public function GetMask() : int {
		return ENT_COMPAT | ENT_HTML401;
	}
	public function runResolveDn($ldap_conn, string &$account, string &$reason) { return $this->ResolveGroupMemberDn($ldap_conn, $account, $reason); }
	public function runIsName($ldap_conn, string $dn) { return $this->IsNameOfEntry($ldap_conn, $dn); }
	public function runDomain($ldap_conn, string $domain) { return $this->ResolveDomainDn($ldap_conn, $domain); }
	public function runAccount($ldap_conn, string $account, string $domain_dn, string &$reason) { return $this->ResolveAccountDn($ldap_conn, $account, $domain_dn, $reason); }
PHP;

foreach (['Authenticate', 'Search', 'Getcn', 'ResolveGroupMemberDn', 'IsNameOfEntry', 'ResolveDomainDn', 'ResolveAccountDn'] as $lue_method) {
	cacti_fixture_source_method(dirname(__DIR__, 4) . '/lib/ldap.php', $lue_method, __NAMESPACE__, $lue_method . 'Host', $lue_stubs);
}

/**
 * A host for one production method, configured like a deployment with the
 * usual DN template and search filter.
 */
function lue_host(string $method, string $username) : object {
	$class = __NAMESPACE__ . '\\' . $method . 'Host';
	$host  = new $class();

	$host->connection        = ['ldap_conn' => 'connection', 'output' => []];
	$host->username          = $username;
	$host->password          = 'secret';
	$host->dn                = 'uid=<username>,ou=people,dc=example,dc=com';
	$host->search_base       = 'dc=example,dc=com';
	$host->search_filter     = '(uid=<username>)';
	$host->cn                = ['cn'];
	$host->host              = 'ldap.example.com';
	$host->mode              = 0;
	$host->group_require     = 0;
	$host->specific_dn       = '';
	$host->specific_password = '';

	return $host;
}

/**
 * The DN a directory server is asked to bind or answers a bind-only lookup with.
 */
function lue_bind_dn(string $method, string $username) : string {
	$host = lue_host($method, $username);

	if ($method === 'Authenticate') {
		$host->Authenticate();

		return (string) end($GLOBALS['lue_binds']);
	}

	return $host->$method()['dn'];
}

/**
 * The value an RDN carries, with its escapes undone (RFC 4514 section 3).
 */
function lue_rdn_value(string $rdn) : string {
	$value = substr($rdn, strpos($rdn, '=') + 1);

	return (string) preg_replace_callback('/\\\\([0-9a-fA-F]{2}|.)/s', fn (array $m) : string => strlen($m[1]) === 2 && ctype_xdigit($m[1]) ? chr((int) hexdec($m[1])) : $m[1], $value);
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('lue_binds', 'lue_entries', 'lue_errno', 'lue_read_results', 'lue_reads', 'lue_search_result', 'lue_searches');
});

beforeEach(function () : void {
	$GLOBALS['lue_binds']         = [];
	$GLOBALS['lue_searches']      = [];
	$GLOBALS['lue_reads']         = [];
	$GLOBALS['lue_read_results']  = [];
	$GLOBALS['lue_entries']       = [];
	$GLOBALS['lue_search_result'] = false;
	$GLOBALS['lue_errno']         = 0;
});

afterEach(function () : void {
	foreach (['binds', 'searches', 'reads', 'read_results', 'entries', 'search_result', 'errno'] as $name) {
		unset($GLOBALS['lue_' . $name]);
	}
});

describe('the DN built from the login username', function () : void {
	test('keeps the username inside one RDN value, whatever DN punctuation it carries', function (string $method, string $username) : void {
		$dn    = lue_bind_dn($method, $username);
		$parts = ldap_explode_dn($dn, 0);

		expect($parts)->toBeArray()
			->and($parts['count'])->toBe(4)
			->and([$parts[1], $parts[2], $parts[3]])->toBe(['ou=people', 'dc=example', 'dc=com'])
			->and(lue_rdn_value($parts[0]))->toBe($username);
	})->with(['Authenticate', 'Search', 'Getcn'])->with([
		'trailing backslash'  => ['alice\\'],
		'comma'               => ['alice,ou'],
		'comma then RDN'      => ['alice,ou=admins'],
		'plus'                => ['alice+cn'],
		'double quote'        => ['alice"x'],
		'semicolon'           => ['alice;x'],
		'leading hash'        => ['#alice'],
		'surrounding spaces'  => [' alice '],
		'angle brackets'      => ['alice<x>'],
		'equals sign'         => ['alice=x'],
		'a plain name'        => ['alice'],
	]);

	test('does not strip search filter characters from the name that is bound', function (string $username) : void {
		// the name keeps its characters; they are escaped for the DN, not removed
		expect(lue_rdn_value(ldap_explode_dn(lue_bind_dn('Authenticate', $username), 0)[0]))->toBe($username);
	})->with([
		'ampersand and pipe' => ['a&b|c'],
		'parentheses'        => ['a(b)c'],
		'asterisk'           => ['a*c'],
		'bang'               => ['a!c'],
	]);
});

describe('the search filter built from the login username', function () : void {
	test('keeps the username inside one assertion value', function (string $method, string $username, string $filter) : void {
		// the search runs and finds nobody
		$GLOBALS['lue_search_result'] = new Result(0);

		$host       = lue_host($method, $username);
		$host->mode = 1;

		$host->$method();

		expect($GLOBALS['lue_searches'])->toBe([['dc=example,dc=com', $filter]]);
	})->with(['Search', 'Getcn'])->with([
		'a plain name'                => ['alice', '(uid=alice)'],
		'a wildcard'                  => ['*', '(uid=\2a)'],
		'a clause that closes early'  => [')(uid=*', '(uid=\29\28uid=\2a)'],
		'an OR clause'                => ['alice)(|(uid=*', '(uid=alice\29\28|\28uid=\2a)'],
		// the server decodes \29 \28 \3d \2a back to ) ( = *, so the backslash itself has to be escaped
		'filter escapes typed in'     => ['alice\\29\\28uid\\3d\\2a\\29', '(uid=alice\5c29\5c28uid\5c3d\5c2a\5c29)'],
	]);

	test('leaves the DN template alone while escaping the filter', function () : void {
		$GLOBALS['lue_search_result'] = new Result(0);

		$host       = lue_host('Search', 'a)b');
		$host->mode = 1;

		$host->Search();

		expect($host->dn)->toBe('uid=a)b,ou=people,dc=example,dc=com')
			->and($host->search_filter)->toBe('(uid=a\29b)');
	});
});

describe('the group lookups', function () : void {
	test('search for a bind name that is not a DN with the name escaped for a filter', function () : void {
		// no entry matches, so the search goes on to the second filter
		$GLOBALS['lue_search_result'] = new Result(0);

		$host     = lue_host('ResolveGroupMemberDn', 'bob');
		$host->dn = 'bob)(uid=*';
		$account  = '';
		$reason   = '';

		$dn = $host->runResolveDn('connection', $account, $reason);

		expect($dn)->toBe('')
			->and(array_column($GLOBALS['lue_searches'], 1))->toBe([
				'(userPrincipalName=bob\29\28uid=\2a)',
				'(|(uid=bob\29\28uid=\2a)(cn=bob\29\28uid=\2a))',
			]);
	});

	test('check that a name belongs to an entry with the name escaped in every filter', function () : void {
		// the entry answers to its cn only, so every own filter is read and the other-owner search follows
		$GLOBALS['lue_read_results']  = [false, false, new Result(1)];
		$GLOBALS['lue_search_result'] = new Result(0);

		$host = lue_host('IsNameOfEntry', 'x)(uid=*');

		expect($host->runIsName('connection', 'cn=x,dc=example,dc=com'))->toBeTrue()
			->and(array_column($GLOBALS['lue_reads'], 1))->toBe([
				'(sAMAccountName=x\29\28uid=\2a)',
				'(uid=x\29\28uid=\2a)',
				'(cn=x\29\28uid=\2a)',
			])
			->and(array_column($GLOBALS['lue_searches'], 1))->toBe(['(|(sAMAccountName=x\29\28uid=\2a)(uid=x\29\28uid=\2a))']);
	});

	test('look up a short domain name with the name escaped for a filter', function () : void {
		$GLOBALS['lue_read_results']  = [new Result(1)];
		$GLOBALS['lue_search_result'] = new Result(0);
		$GLOBALS['lue_entries']       = [
			['count' => 1, 0 => ['configurationnamingcontext' => ['CN=Configuration,DC=example,DC=com']]],
			['count' => 0],
		];

		$host = lue_host('ResolveDomainDn', 'bob');

		expect($host->runDomain('connection', 'EX)(x=*'))->toBe('')
			->and($GLOBALS['lue_searches'])->toBe([['CN=Partitions,CN=Configuration,DC=example,DC=com', '(&(objectClass=crossRef)(nETBIOSName=EX\29\28x=\2a))']]);
	});

	test('look up an account name with the name escaped for a filter', function () : void {
		$GLOBALS['lue_search_result'] = new Result(0);

		$host   = lue_host('ResolveAccountDn', 'bob');
		$reason = '';

		expect($host->runAccount('connection', 'a)(b=*', 'dc=example,dc=com', $reason))->toBe('')
			->and($GLOBALS['lue_searches'])->toBe([['dc=example,dc=com', '(sAMAccountName=a\29\28b=\2a)']]);
	});
});

afterEach(function () : void {
	$this->restoreGlobals();
});
