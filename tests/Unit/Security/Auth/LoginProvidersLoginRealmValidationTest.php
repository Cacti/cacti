<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * login_providers_login_process() reads the realm straight from the request. Every
 * arm that can authenticate is gated on a login_providers realm, so a realm the
 * dropdown never offered used to fall past all of them and return an empty user
 * with $error left false. auth_login.php reads that combination as "authenticated,
 * no account yet" and provisions the account from the user template, which turns
 * any username plus any password into a working login.
 *
 * These tests run the shipped function body in a child process with
 * Cacti\Auth\LoginProviderFactory and the database calls stubbed, so the branch
 * decisions exercised are the real ones from lib/auth.php.
 */

$root = dirname(__DIR__, 4);

// Pull the function verbatim out of lib/auth.php so the harness runs shipped code.
$extract = static function (string $source, string $name): string {
	$start = strpos($source, 'function ' . $name . '(');

	if ($start === false) {
		throw new RuntimeException($name . '() not found');
	}

	$depth = 0;
	$len   = strlen($source);

	for ($i = strpos($source, '{', $start); $i < $len; $i++) {
		if ($source[$i] === '{') {
			$depth++;
		} elseif ($source[$i] === '}') {
			$depth--;

			if ($depth === 0) {
				return substr($source, $start, $i - $start + 1);
			}
		}
	}

	throw new RuntimeException($name . '() is unbalanced');
};

// Runs login_providers_login_process() against the given request and provider state.
$login = static function (array $scenario) use ($root, $extract): array {
	$body = $extract(file_get_contents($root . '/lib/auth.php'), 'login_providers_login_process');

	$harness = <<<'PHP'
<?php
$scenario = json_decode(file_get_contents($argv[1]), true);

$GLOBALS['req']           = $scenario['request'];
$GLOBALS['domains']       = $scenario['domains'];
$GLOBALS['auth_success']  = $scenario['auth_success'];
$GLOBALS['provider_found']= $scenario['provider_found'];
$GLOBALS['user_row']      = $scenario['user_row'];
$GLOBALS['after_copy_row']= $scenario['after_copy_row'];
$GLOBALS['template_user'] = $scenario['template_user'];
$GLOBALS['template_row']  = $scenario['template_row'];
$GLOBALS['lockout']       = $scenario['lockout'];
$GLOBALS['claims']        = $scenario['claims'];
$GLOBALS['copied']        = false;
$GLOBALS['provider_calls']= 0;
$GLOBALS['lockout_calls'] = 0;
$GLOBALS['copy_calls']    = 0;

$realm     = 0;
$error     = false;
$error_msg = '';

function gnrv($name, $default = '') {
	return $GLOBALS['req'][$name] ?? $default;
}

function gfrv($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return $GLOBALS['req'][$name] ?? ($options['default'] ?? '');
}

function __(...$args) {
	return vsprintf((string) $args[0], array_slice($args, 1));
}

function get_client_addr() {
	return '203.0.113.9';
}

function cacti_log(...$args) {
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

// mirrors get_auth_realms(true) under AUTH_METHOD_PROVIDERS: local plus enabled providers
function get_auth_realms($login = false) {
	$realms = ['0' => ['name' => 'Local', 'selected' => false]];

	foreach ($GLOBALS['domains'] as $provider_id) {
		$realms[1000 + $provider_id] = ['name' => 'Provider ' . $provider_id, 'selected' => false];
	}

	return $realms;
}

function auth_checkclear_lockout($username, $realm) {
}

function auth_process_lockout_check($username, $realm) {
	return !empty($GLOBALS['lockout']);
}

function auth_process_lockout($username, $realm) {
	$GLOBALS['lockout_calls']++;
}

// Stand-ins for the Cacti\Auth\* classes; login_providers_login_process() only
// ever touches them through the CredentialLoginProviderInterface contract.
interface CredentialLoginProviderInterface {
	public function authenticate($username, $password);
}

final class LoginResult {
	public function __construct(
		public $success,
		public $user = null,
		public $error = '',
		public $username = '',
		public $claims = [],
		public $rememberMe = false,
		public $isCredentialFailure = false
	) {
	}
}

class StubCredentialProvider implements CredentialLoginProviderInterface {
	public function authenticate($username, $password) {
		$GLOBALS['provider_calls']++;

		if (empty($GLOBALS['auth_success'])) {
			return new LoginResult(false, null, 'Access Denied!  Login Failed.', '', [], false, true);
		}

		return new LoginResult(true, null, '', $username, $GLOBALS['claims']);
	}

	public function getName() {
		return 'ExampleProvider';
	}

	public function getTemplateUserId() {
		return (int) $GLOBALS['template_user'];
	}
}

final class LoginProviderFactory {
	public static function fromRealm($realm) {
		if (empty($GLOBALS['provider_found'])) {
			return null;
		}

		return new StubCredentialProvider();
	}
}

function user_copy(...$args) {
	$GLOBALS['copy_calls']++;
	$GLOBALS['copied'] = true;

	return true;
}

function db_fetch_row_prepared($sql, $params = []) {
	if (strpos($sql, 'WHERE username = ?') !== false) {
		if (!empty($GLOBALS['copied']) && is_array($GLOBALS['after_copy_row'])) {
			return $GLOBALS['after_copy_row'];
		}

		return $GLOBALS['user_row'];
	}

	if (strpos($sql, 'WHERE id = ?') !== false) {
		return $GLOBALS['template_row'];
	}

	return [];
}

PHP;

	$footer = <<<'PHP'

$username = $GLOBALS['req']['username'] ?? '';
$user     = login_providers_login_process($username);

echo json_encode([
	'error'         => $error,
	'error_msg'     => $error_msg,
	'user'          => $user,
	'provider_calls'=> $GLOBALS['provider_calls'],
	'lockout_calls' => $GLOBALS['lockout_calls'],
	'copy_calls'    => $GLOBALS['copy_calls'],
]);
PHP;

	$file = tempnam(sys_get_temp_dir(), 'cacti_login_providers_');
	file_put_contents($file, $harness . "\n" . $body . "\n" . $footer);

	$scenario += [
		'request'        => [],
		'domains'        => [],
		'auth_success'   => false,
		'provider_found' => true,
		'user_row'       => [],
		'after_copy_row' => [],
		'template_user'  => 0,
		'template_row'   => [],
		'lockout'        => false,
		'claims'         => ['full_name' => '', 'email' => ''],
	];

	$scenario['request']['username'] = $scenario['username'] ?? '';

	$scenarioFile = tempnam(sys_get_temp_dir(), 'cacti_login_providers_scenario_');
	file_put_contents($scenarioFile, json_encode($scenario));

	$output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($scenarioFile) . ' 2>&1');

	unlink($file);
	unlink($scenarioFile);

	$result = json_decode((string) $output, true);

	if (!is_array($result)) {
		throw new RuntimeException('harness failed: ' . $output);
	}

	return $result;
};

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('after_copy_row', 'auth_success', 'claims', 'copied', 'copy_calls', 'domains', 'lockout', 'lockout_calls', 'provider_calls', 'provider_found', 'req', 'template_row', 'template_user', 'user_row');
});

test('a realm the dropdown never offered is rejected instead of falling through', function () use ($login) {
	// GHSA candidate: realm=2 with any non-empty password used to match neither the
	// provider arm nor the empty-password arm, so the caller saw no error and no user.
	$result = $login([
		'request' => ['realm' => '2', 'login_password' => 'anything']
	]);

	expect($result['error'])->toBeTrue()
		->and($result['user'])->toBe([])
		->and($result['provider_calls'])->toBe(0);
});

test('a missing or non-numeric realm is rejected', function (array $realm) use ($login) {
	$result = $login([
		'request' => $realm + ['login_password' => 'anything']
	]);

	expect($result['error'])->toBeTrue()
		->and($result['user'])->toBe([])
		->and($result['provider_calls'])->toBe(0);
})->with([
	'missing'      => [[]],
	'empty'        => [['realm' => '']],
	'a name'       => [['realm' => 'ldap']],
	'negative'     => [['realm' => '-1']],
	'out of range' => [['realm' => '1500']],
]);

test('a realm belonging to a disabled provider is rejected before any authenticate call', function () use ($login) {
	// get_auth_realms() only lists enabled providers, so 1002 is not on offer here
	$result = $login([
		'request' => ['realm' => '1002', 'login_password' => 'anything'],
		'domains' => [1]
	]);

	expect($result['error'])->toBeTrue()
		->and($result['provider_calls'])->toBe(0);
});

test('a provider that cannot be resolved for the realm fails closed', function () use ($login) {
	$result = $login([
		'username'       => 'alice',
		'request'        => ['realm' => '1001', 'login_password' => 'x'],
		'domains'        => [1],
		'provider_found' => false,
	]);

	expect($result['error'])->toBeTrue()
		->and($result['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($result['provider_calls'])->toBe(0);
});

test('a valid provider login still authenticates and returns the account', function () use ($login) {
	$result = $login([
		'username'     => 'alice',
		'request'      => ['realm' => '1001', 'login_password' => 'correct-horse'],
		'domains'      => [1],
		'auth_success' => true,
		'user_row'     => ['id' => 7, 'username' => 'alice', 'realm' => 1001]
	]);

	expect($result['error'])->toBeFalse()
		->and($result['user']['id'])->toBe(7)
		->and($result['provider_calls'])->toBe(1);
});

test('a valid provider with a bad password still fails with an error and locks out', function () use ($login) {
	$result = $login([
		'username' => 'alice',
		'request'  => ['realm' => '1001', 'login_password' => 'wrong'],
		'domains'  => [1],
	]);

	expect($result['error'])->toBeTrue()
		->and($result['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($result['lockout_calls'])->toBe(1)
		->and($result['user'])->toBe([]);
});

test('authentication success with no account and no provider template is rejected', function () use ($login) {
	$result = $login([
		'username'      => 'alice',
		'request'       => ['realm' => '1001', 'login_password' => 'x'],
		'domains'       => [1],
		'auth_success'  => true,
		'user_row'      => [],
		'template_user' => 0,
	]);

	expect($result['error'])->toBeTrue()
		->and($result['error_msg'])->toContain('Provider template is not configured')
		->and($result['copy_calls'])->toBe(0);
});

test('successful auth copies the provider template when the account is new', function () use ($login) {
	$result = $login([
		'username'       => 'bob',
		'request'        => ['realm' => '1001', 'login_password' => 'x'],
		'domains'        => [1],
		'auth_success'   => true,
		'user_row'       => [],
		'template_user'  => 4,
		'template_row'   => ['id' => 4, 'username' => 'template'],
		'after_copy_row' => ['id' => 22, 'username' => 'bob', 'realm' => 1001],
	]);

	expect($result['error'])->toBeFalse()
		->and($result['copy_calls'])->toBe(1)
		->and($result['user']['id'])->toBe(22);
});

test('a configured template id that does not exist is rejected without copying', function () use ($login) {
	$result = $login([
		'username'      => 'bob',
		'request'       => ['realm' => '1001', 'login_password' => 'x'],
		'domains'       => [1],
		'auth_success'  => true,
		'user_row'      => [],
		'template_user' => 4,
		'template_row'  => [],
	]);

	expect($result['error'])->toBeTrue()
		->and($result['error_msg'])->toContain('Template user id')
		->and($result['copy_calls'])->toBe(0);
});

test('the local realm with a password is not treated as a provider realm', function () use ($login) {
	$result = $login([
		'username' => 'alice',
		'request'  => ['realm' => '0', 'login_password' => 'anything'],
	]);

	expect($result['error'])->toBeTrue()
		->and($result['provider_calls'])->toBe(0);
});

test('an empty password on a valid provider realm keeps its own error path', function () use ($login) {
	$result = $login([
		'username' => 'alice',
		'request'  => ['realm' => '1001', 'login_password' => ''],
		'domains'  => [1]
	]);

	expect($result['error'])->toBeTrue()
		->and($result['error_msg'])->toContain('No password provided')
		->and($result['provider_calls'])->toBe(0);
});

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

test('built-in sign-in uses the account realm of the selected method', function (int $method, int $selection, int $expected_method, int $expected_realm) use ($root) {
	$dispatch = \cacti_fixture_source_block(
		$root . '/auth_login.php',
		'LoginTemplateRealmFixture',
		'~\n\t(if \(\$auth_method > AUTH_METHOD_BASIC .*?)\n\tcacti_log\("DEBUG: User~s',
		['auth_method' => (string) $method, 'frv_realm' => $selection, 'realm' => 0]
	);

	expect((int) $dispatch['auth_method'])->toBe($expected_method)
		->and((int) $dispatch['realm'])->toBe($expected_realm);
})->with([
	'local sign-in'                    => [AUTH_METHOD_CACTI, 0, AUTH_METHOD_CACTI, 0],
	'provider menu, local selected'    => [AUTH_METHOD_PROVIDERS, 0, AUTH_METHOD_CACTI, 0],
	'provider menu, legacy local ID'   => [AUTH_METHOD_PROVIDERS, 1, AUTH_METHOD_CACTI, 0],
	'Web Basic, no selection'          => [AUTH_METHOD_BASIC, 0, AUTH_METHOD_BASIC, AUTH_METHOD_BASIC],
	'Web Basic, Web Basic selected'    => [AUTH_METHOD_BASIC, AUTH_METHOD_BASIC, AUTH_METHOD_BASIC, AUTH_METHOD_BASIC],
]);

afterEach(function () : void {
	$this->restoreGlobals();
});
