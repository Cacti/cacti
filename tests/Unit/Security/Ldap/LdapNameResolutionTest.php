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
*/declare(strict_types = 1);

/*
 * LDAP sign-in with a required group has to decide whether the account that
 * bound is the account named in the group. Ldap::CompareGroupMember(),
 * IsNameOfEntry(), GetDomainPart() and GetMask() run here as production code.
 * The ldap_*() calls are answered by scripted doubles in the file namespace,
 * so no directory is needed.
 */

namespace Cacti\Tests\LdapNameResolution;

use ReflectionMethod;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/ldap.php';

// The production code tests results with instanceof LDAP\Result, which
// resolves to this class inside the file namespace. PHP names are not case
// sensitive, so a class called LDAP stops the slice loader from importing
// the real Ldap class under that name.
final class LDAP {
}

final class Result {
	public function __construct(public int $count) {
	}
}

class_alias(Result::class, __NAMESPACE__ . '\\LDAP\\Result');

function cacti_log(string $string, bool $output = false, string $environ = 'CMDPHP', int $level = 0) : void {
	$GLOBALS['lnr_log'][] = $string;
}

function ldap_read(mixed $connection, string $base, string $filter, array $attributes = []) : mixed {
	$GLOBALS['lnr_reads'][] = [$base, $filter];

	return isset($GLOBALS['lnr_read_counts'][$filter]) ? new LDAP\Result($GLOBALS['lnr_read_counts'][$filter]) : false;
}

function ldap_search(mixed $connection, string $base, string $filter, array $attributes = []) : mixed {
	$GLOBALS['lnr_searches'][] = [$base, $filter];

	return isset($GLOBALS['lnr_search_counts'][$filter]) ? new LDAP\Result($GLOBALS['lnr_search_counts'][$filter]) : false;
}

function ldap_count_entries(mixed $connection, mixed $result) : int {
	return $result->count;
}

function ldap_errno(mixed $connection) : int {
	return $GLOBALS['lnr_errno'];
}

function ldap_compare(mixed $connection, string $dn, string $attribute, string $value) : bool|int {
	$GLOBALS['lnr_compares'][] = [$dn, $attribute, $value];

	return $GLOBALS['lnr_compare_results'][$value] ?? false;
}

// The lookups CompareGroupMember() relies on are scripted, so its own
// decisions are what the tests see.
$lnr_stubs = <<<'PHP'
	public function runCompare() { return $this->CompareGroupMember(null); }
	public function runIsName(string $dn) { return $this->IsNameOfEntry(null, $dn); }
	protected function ResolveGroupMemberDn($ldap_conn, string &$account, string &$reason) : string {
		$account = $GLOBALS['lnr_resolved']['account'];
		$reason  = $GLOBALS['lnr_resolved']['reason'];

		return $GLOBALS['lnr_resolved']['dn'];
	}
	protected function IsNameOfEntry($ldap_conn, string $entry_dn) : bool {
		$GLOBALS['lnr_name_checks'][] = $entry_dn;

		return $GLOBALS['lnr_is_name'];
	}
PHP;

cacti_fixture_source_method(dirname(__DIR__, 4) . '/lib/ldap.php', 'CompareGroupMember', __NAMESPACE__, 'CompareHost', $lnr_stubs);
cacti_fixture_source_method(dirname(__DIR__, 4) . '/lib/ldap.php', 'IsNameOfEntry', __NAMESPACE__, 'NameHost', $lnr_stubs);

function lnr_host(string $class, string $username, string $dn) : object {
	$host               = new ($class)();
	$host->username     = $username;
	$host->dn           = $dn;
	$host->host         = 'ldap.example.com';
	$host->search_base  = 'dc=example,dc=com';
	$host->group_dn     = 'cn=cacti,ou=groups,dc=example,dc=com';
	$host->group_attrib = 'member';

	return $host;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('lnr_compare_results', 'lnr_compares', 'lnr_errno', 'lnr_is_name', 'lnr_log', 'lnr_name_checks', 'lnr_read_counts', 'lnr_reads', 'lnr_resolved', 'lnr_search_counts', 'lnr_searches');
});

beforeEach(function () : void {
	$GLOBALS['lnr_log']             = [];
	$GLOBALS['lnr_reads']           = [];
	$GLOBALS['lnr_searches']        = [];
	$GLOBALS['lnr_compares']        = [];
	$GLOBALS['lnr_name_checks']     = [];
	$GLOBALS['lnr_read_counts']     = [];
	$GLOBALS['lnr_search_counts']   = [];
	$GLOBALS['lnr_compare_results'] = [];
	$GLOBALS['lnr_errno']           = 0;
	$GLOBALS['lnr_is_name']         = false;
	$GLOBALS['lnr_resolved']        = ['dn' => '', 'account' => '', 'reason' => ''];
});

afterEach(function () : void {
	foreach (['log', 'reads', 'searches', 'compares', 'name_checks', 'read_counts', 'search_counts', 'compare_results', 'errno', 'is_name', 'resolved'] as $name) {
		unset($GLOBALS['lnr_' . $name]);
	}
});

describe('CompareGroupMember', function () : void {
	test('a member whose entry is known is looked up by its DN', function () : void {
		$GLOBALS['lnr_resolved']        = ['dn' => 'cn=bob,dc=example,dc=com', 'account' => '', 'reason' => ''];
		$GLOBALS['lnr_compare_results'] = ['cn=bob,dc=example,dc=com' => true];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'cn=bob,dc=example,dc=com')->runCompare())->toBeTrue()
			->and($GLOBALS['lnr_compares'])->toBe([['cn=cacti,ou=groups,dc=example,dc=com', 'member', 'cn=bob,dc=example,dc=com']]);
	});

	test('a group that lists user names is checked with the name when the DN is not a member', function () : void {
		$GLOBALS['lnr_resolved']        = ['dn' => 'cn=bob,dc=example,dc=com', 'account' => '', 'reason' => ''];
		$GLOBALS['lnr_compare_results'] = ['bob' => true];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'cn=bob,dc=example,dc=com')->runCompare())->toBeTrue()
			->and(array_column($GLOBALS['lnr_compares'], 2))->toBe(['cn=bob,dc=example,dc=com', 'bob']);
	});

	test('a directory error is passed on and not turned into a name lookup', function () : void {
		$GLOBALS['lnr_resolved']        = ['dn' => 'cn=bob,dc=example,dc=com', 'account' => '', 'reason' => ''];
		$GLOBALS['lnr_compare_results'] = ['cn=bob,dc=example,dc=com' => -1];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'cn=bob,dc=example,dc=com')->runCompare())->toBe(-1)
			->and($GLOBALS['lnr_compares'])->toHaveCount(1);
	});

	test('a name the entry does not carry is never tried against a group that lists user names', function () : void {
		// the entry is known, but the server could not tell whose account it is
		$GLOBALS['lnr_resolved']        = ['dn' => 'cn=bob,dc=example,dc=com', 'account' => '', 'reason' => 'no account name'];
		$GLOBALS['lnr_compare_results'] = ['bob' => true];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'cn=bob,dc=example,dc=com')->runCompare())->toBeFalse()
			->and(array_column($GLOBALS['lnr_compares'], 2))->toBe(['cn=bob,dc=example,dc=com']);
	});

	test('a user that is no member is refused', function () : void {
		$GLOBALS['lnr_resolved'] = ['dn' => 'cn=bob,dc=example,dc=com', 'account' => '', 'reason' => ''];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'cn=bob,dc=example,dc=com')->runCompare())->toBeFalse();
	});

	test('a bind name that is not a name of the signed-in entry cannot claim the group', function () : void {
		// the server accepted a bare name such as a display name, and reports another account
		$GLOBALS['lnr_resolved']        = ['dn' => 'cn=alice,dc=example,dc=com', 'account' => 'alice', 'reason' => ''];
		$GLOBALS['lnr_compare_results'] = ['bob' => true, 'cn=alice,dc=example,dc=com' => true];
		$GLOBALS['lnr_is_name']         = false;

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'bob')->runCompare())->toBeFalse()
			->and($GLOBALS['lnr_name_checks'])->toBe(['cn=alice,dc=example,dc=com'])
			->and($GLOBALS['lnr_compares'])->toBe([])
			->and($GLOBALS['lnr_log'][0])->toContain("WARNING: LDAP group membership of user 'bob' was refused")
			->and($GLOBALS['lnr_log'][0])->toContain('the user name is not a name of the entry that signed in');
	});

	test('when the entry does carry the user name its DN is compared', function () : void {
		$GLOBALS['lnr_resolved']        = ['dn' => 'cn=alice,dc=example,dc=com', 'account' => 'alice', 'reason' => ''];
		$GLOBALS['lnr_compare_results'] = ['cn=alice,dc=example,dc=com' => true];
		$GLOBALS['lnr_is_name']         = true;

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'alice', 'alice')->runCompare())->toBeTrue()
			->and($GLOBALS['lnr_compares'][0][2])->toBe('cn=alice,dc=example,dc=com');
	});

	test('a user principal name is accepted as the name of the account without a directory check', function () : void {
		$GLOBALS['lnr_resolved']        = ['dn' => 'cn=bob,dc=example,dc=com', 'account' => 'bsmith', 'reason' => ''];
		$GLOBALS['lnr_compare_results'] = ['cn=bob,dc=example,dc=com' => true];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob@example.com', 'bob@example.com')->runCompare())->toBeTrue()
			->and($GLOBALS['lnr_name_checks'])->toBe([]);
	});

	test('without a resolved entry the plain user name is compared when the server named the account', function () : void {
		$GLOBALS['lnr_compare_results'] = ['bob' => true];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'bob')->runCompare())->toBeTrue()
			->and($GLOBALS['lnr_compares'])->toBe([['cn=cacti,ou=groups,dc=example,dc=com', 'member', 'bob']])
			->and($GLOBALS['lnr_log'])->toBe([]);
	});

	test('without a resolved entry and with a reason the user is refused and the reason logged', function () : void {
		$GLOBALS['lnr_resolved']        = ['dn' => '', 'account' => '', 'reason' => 'more than one directory entry matches'];
		$GLOBALS['lnr_compare_results'] = ['bob' => true];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'bob')->runCompare())->toBeFalse()
			->and($GLOBALS['lnr_compares'])->toBe([])
			->and($GLOBALS['lnr_log'][0])->toContain('more than one directory entry matches');
	});

	test('a plain name that is no member is refused and logged', function () : void {
		expect(lnr_host('Cacti\Tests\LdapNameResolution\CompareHost', 'bob', 'bob')->runCompare())->toBeFalse()
			->and($GLOBALS['lnr_log'])->toHaveCount(1);
	});
});

describe('IsNameOfEntry', function () : void {
	test('an account name found on the entry is enough', function () : void {
		$GLOBALS['lnr_read_counts'] = ['(sAMAccountName=bob)' => 1];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\NameHost', 'bob', 'bob')->runIsName('cn=bob,dc=example,dc=com'))->toBeTrue()
			->and($GLOBALS['lnr_searches'])->toBe([]);
	});

	test('a uid counts only when no other entry has the name as account name', function (int $others, int $errno, bool $expected) : void {
		$GLOBALS['lnr_read_counts']   = ['(uid=bob)' => 1];
		$GLOBALS['lnr_search_counts'] = ['(sAMAccountName=bob)' => $others];
		$GLOBALS['lnr_errno']         = $errno;

		expect(lnr_host('Cacti\Tests\LdapNameResolution\NameHost', 'bob', 'bob')->runIsName('cn=x,dc=example,dc=com'))->toBe($expected);
	})->with([
		'nobody else'           => [0, 0, true],
		'another entry owns it' => [1, 0, false],
		'search failed'         => [0, 4, false],
	]);

	test('a cn counts only when no other entry has the name as account name or uid', function (int $others, bool $expected) : void {
		$GLOBALS['lnr_read_counts']   = ['(cn=bob)' => 1];
		$GLOBALS['lnr_search_counts'] = ['(|(sAMAccountName=bob)(uid=bob))' => $others];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\NameHost', 'bob', 'bob')->runIsName('cn=x,dc=example,dc=com'))->toBe($expected);
	})->with([
		'nobody else'           => [0, true],
		'another entry owns it' => [2, false],
	]);

	test('a failed search for the other owner is not read as nobody owns it', function () : void {
		$GLOBALS['lnr_read_counts'] = ['(cn=bob)' => 1];

		expect(lnr_host('Cacti\Tests\LdapNameResolution\NameHost', 'bob', 'bob')->runIsName('cn=x,dc=example,dc=com'))->toBeFalse();
	});

	test('an entry that carries none of the names, or two matches, is not the user', function (array $reads) : void {
		$GLOBALS['lnr_read_counts'] = $reads;

		expect(lnr_host('Cacti\Tests\LdapNameResolution\NameHost', 'bob', 'bob')->runIsName('cn=x,dc=example,dc=com'))->toBeFalse();
	})->with([
		'no read finds it'  => [[]],
		'zero entries'      => [['(sAMAccountName=bob)' => 0, '(uid=bob)' => 0, '(cn=bob)' => 0]],
		'ambiguous entry'   => [['(sAMAccountName=bob)' => 2]],
	]);

	test('the user name is escaped before it is put into a filter', function () : void {
		lnr_host('Cacti\Tests\LdapNameResolution\NameHost', 'bob)(uid=*', 'bob')->runIsName('cn=x,dc=example,dc=com');

		foreach ($GLOBALS['lnr_reads'] as [, $filter]) {
			expect($filter)->not->toContain(')(uid=*)')
				->and($filter)->toContain('\29\28uid=\2a');
		}

		expect($GLOBALS['lnr_reads'])->not->toBe([]);
	});

	test('every read is made on the entry itself', function () : void {
		lnr_host('Cacti\Tests\LdapNameResolution\NameHost', 'bob', 'bob')->runIsName('cn=x,dc=example,dc=com');

		expect(array_unique(array_column($GLOBALS['lnr_reads'], 0)))->toBe(['cn=x,dc=example,dc=com']);
	});
});

describe('GetDomainPart', function () : void {
	test('the trailing domain components are returned in lower case', function (string $dn, string $expected) : void {
		$method = new ReflectionMethod(\Ldap::class, 'GetDomainPart');
		$method->setAccessible(true);

		expect($method->invoke((new \ReflectionClass(\Ldap::class))->newInstanceWithoutConstructor(), $dn))->toBe($expected);
	})->with([
		'user in a domain'     => ['CN=Bob,OU=Users,DC=Example,DC=COM', 'dc=example,dc=com'],
		'domain root'          => ['DC=example,DC=com', 'dc=example,dc=com'],
		'escaped comma'        => ['CN=Doe\, Jane,DC=example,DC=com', 'dc=example,dc=com'],
		'single component'     => ['CN=Bob,DC=corp', 'dc=corp'],
		'no domain component'  => ['CN=Bob,OU=Users', ''],
		'component not last'   => ['CN=Bob,DC=example,OU=Users', ''],
		'not a DN'             => ['bob', ''],
		'empty'                => ['', ''],
	]);
});

test('GetMask gives the quote mask for the HTML 4.01 escape', function () : void {
	$ldap = (new \ReflectionClass(\Ldap::class))->newInstanceWithoutConstructor();

	expect($ldap->GetMask())->toBe(ENT_COMPAT | ENT_HTML401);
});

afterEach(function () : void {
	$this->restoreGlobals();
});
