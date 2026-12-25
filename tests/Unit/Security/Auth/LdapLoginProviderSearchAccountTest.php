<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * LdapLoginProvider only counts an invalid user password toward lockout. A DN
 * search failure never does, and a rejected or missing search account, or a
 * directory that could not be searched, is reported to the administrator. The
 * directory is replaced with a canned Ldap subclass, and the alert helpers are
 * wrapped in the
 * Cacti\Auth namespace (the same fallback OpenIdLoginProviderTest uses) so the
 * test can see the call without sending email.
 */

namespace Cacti\Auth {
	function auth_ldap_search_account_rejected(string $source, string $error_text): string {
		if (!isset($GLOBALS['__ldap_search_alerts'])) {
			return \auth_ldap_search_account_rejected($source, $error_text);
		}

		$GLOBALS['__ldap_search_alerts'][] = [$source, $error_text];

		return 'contact support';
	}

	function auth_ldap_directory_error(string $source, string $error_text): string {
		if (!isset($GLOBALS['__ldap_search_alerts'])) {
			return \auth_ldap_directory_error($source, $error_text);
		}

		$GLOBALS['__ldap_search_alerts'][] = ['directory', $source, $error_text];

		return 'directory contact support';
	}
}

namespace {
	use Cacti\Auth\LdapLoginProvider;

	final class LdapSearchAccountFakeLdap extends Ldap {
		public function __construct(private array $searchResponse, private array $authResponse) {
		}

		public function Search(): array {
			return $this->searchResponse;
		}

		public function Authenticate(): array {
			return $this->authResponse;
		}
	}

	final class LdapSearchAccountTestProvider extends LdapLoginProvider {
		public function __construct(private array $searchResponse, private array $authResponse) {
			parent::__construct([
				'id'         => 7,
				'name'       => 'Corporate LDAP',
				'type'       => PROVIDER_TYPE_LDAP,
				'enabled'    => 'on',
				'parameters' => json_encode(['server' => 'ldap.example.com', 'mode' => 2]),
			]);
		}

		protected function buildLdap(string $server): Ldap {
			return new LdapSearchAccountFakeLdap($this->searchResponse, $this->authResponse);
		}
	}

	function ldap_search_account_authenticate(array $search, array $auth = ['error_num' => 0]): array {
		$GLOBALS['__ldap_search_alerts'] = [];

		try {
			$result = (new LdapSearchAccountTestProvider($search, $auth))->authenticate('alice', 'secret');

			return [$result, $GLOBALS['__ldap_search_alerts']];
		} finally {
			unset($GLOBALS['__ldap_search_alerts']);
		}
	}

	test('a rejected or missing search account alerts the administrator and does not count toward lockout', function () {
		foreach ([1, 16] as $error_num) {
			[$result, $alerts] = ldap_search_account_authenticate(['error_num' => $error_num, 'error_text' => 'Invalid credentials']);

			expect($result->success)->toBeFalse()
				->and($result->isCredentialFailure)->toBeFalse()
				->and($result->error)->toBe('contact support')
				->and($alerts)->toBe([['Corporate LDAP', 'Invalid credentials']]);
		}
	});

	test('a username the search cannot find does not count toward lockout or alert', function () {
		foreach ([2, 13, 14, 15] as $error_num) {
			[$result, $alerts] = ldap_search_account_authenticate(['error_num' => $error_num, 'error_text' => 'not found']);

			expect($result->success)->toBeFalse()
				->and($result->isCredentialFailure)->toBeFalse()
				->and($result->error)->toBe('Access Denied!  Login Failed.')
				->and($alerts)->toBe([]);
		}
	});

	test('a directory server or configuration error alerts the administrator and does not count toward lockout', function () {
		foreach ([3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 18, 99] as $error_num) {
			[$result, $alerts] = ldap_search_account_authenticate(['error_num' => $error_num, 'error_text' => 'Unable to Connect']);

			expect($result->success)->toBeFalse()
				->and($result->isCredentialFailure)->toBeFalse()
				->and($result->error)->toBe('directory contact support')
				->and($alerts)->toBe([['directory', 'Corporate LDAP', 'Unable to Connect']]);
		}
	});

	test('only an invalid user password after a successful search counts toward lockout', function () {
		[$bad_password] = ldap_search_account_authenticate(['error_num' => 0, 'dn' => 'uid=alice,dc=example,dc=com'], ['error_num' => 1]);
		[$no_group]     = ldap_search_account_authenticate(['error_num' => 0, 'dn' => 'uid=alice,dc=example,dc=com'], ['error_num' => 8]);

		expect($bad_password->isCredentialFailure)->toBeTrue()
			->and($no_group->isCredentialFailure)->toBeFalse();
	});

	final class LdapFailoverTestProvider extends LdapLoginProvider {
		/** @param array<string, array> $responses The Authenticate() response of each server, in the configured order. */
		public function __construct(private array $responses) {
			parent::__construct([
				'id'         => 7,
				'name'       => 'Corporate LDAP',
				'type'       => PROVIDER_TYPE_LDAP,
				'enabled'    => 'on',
				'parameters' => json_encode(['server' => implode(' ', array_keys($responses)), 'mode' => 2]),
			]);
		}

		protected function buildLdap(string $server): Ldap {
			return new LdapSearchAccountFakeLdap(['error_num' => 0, 'dn' => 'uid=alice,dc=example,dc=com'], $this->responses[$server]);
		}
	}

	test('a password refused by any of several servers counts toward lockout', function (array $error_nums, bool $counts) {
		$responses = [];

		foreach ($error_nums as $i => $error_num) {
			$responses["ldap$i.example.com"] = ['error_num' => $error_num];
		}

		$result = (new LdapFailoverTestProvider($responses))->authenticate('alice', 'secret');

		expect($result->success)->toBeFalse()
			->and($result->isCredentialFailure)->toBe($counts);
	})->with([
		'refused, then unavailable'           => [[LdapError::Failure, LdapError::ConnectionUnavailable], true],
		'refused, then a timeout'             => [[LdapError::Failure, LdapError::ConnectionTimeout], true],
		'unavailable, then refused'           => [[LdapError::ConnectionUnavailable, LdapError::Failure], true],
		'refused between two other failures'  => [[LdapError::ConnectionTimeout, LdapError::Failure, LdapError::ProtocolErrorTls], true],
		'every server unavailable'            => [[LdapError::ConnectionUnavailable, LdapError::ConnectionTimeout], false],
		'required group missing, then down'   => [[LdapError::InsufficientAccess, LdapError::ConnectionUnavailable], false],
	]);

	test('a later server that accepts the password signs the user in', function () {
		$result = (new LdapFailoverTestProvider([
			'ldap0.example.com' => ['error_num' => LdapError::Failure],
			'ldap1.example.com' => ['error_num' => LdapError::Success],
		]))->authenticate('alice', 'secret');

		expect($result->success)->toBeTrue()
			->and($result->isCredentialFailure)->toBeFalse();
	});
}
