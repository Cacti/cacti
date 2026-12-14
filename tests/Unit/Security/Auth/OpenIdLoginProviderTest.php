<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * OpenIdLoginProvider is the credential-bearing boundary for OIDC logins:
 * verifyIdToken() is the only thing standing between an attacker-controlled
 * ID token and a provisioned Cacti account, and complete() is the only thing
 * standing between a forged callback and a completed login. These tests
 * exercise both against a locally-generated RSA keypair/JWKS - no real IdP
 * or network access is used or required.
 *
 * cacti_http() is stubbed in the Cacti\Auth namespace: PHP resolves an
 * unqualified call from within that namespace to a same-namespace function
 * before falling back to the real global one, so verifyIdToken()/discover()/
 * complete() transparently hit the canned responses set up per test instead
 * of making a real network call.
 */

namespace Cacti\Auth {
	/**
	 * Record a log line from the Cacti\Auth classes, then log it as usual.
	 *
	 * @param mixed ...$args The cacti_log() arguments.
	 */
	function cacti_log(mixed ...$args): void {
		$GLOBALS['__oidc_test_log'][] = (string) ($args[0] ?? '');

		\cacti_log(...$args);
	}

	function cacti_http(string $method, string $url, array $options = []): array {
		$responses = $GLOBALS['__oidc_test_http_responses'] ?? [];

		if (isset($responses[$url])) {
			return $responses[$url];
		}

		return ['success' => false, 'status' => 0, 'body' => '', 'error' => 'no stub response for ' . $url];
	}
}

namespace {
	use Cacti\Auth\OpenIdLoginProvider;
	use Firebase\JWT\JWT;

	require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';

	/**
	 * A statement that fails on execute() when its SQL contains a marker.
	 */
	final class OidcFailingStatement extends PDOStatement {
		protected function __construct(private string $marker) {
		}

		public function execute(?array $params = null): bool {
			if (str_contains($this->queryString, $this->marker)) {
				throw new PDOException('Lock wait timeout exceeded');
			}

			return parent::execute($params);
		}
	}

	function oidc_test_keypair(): array {
		$resource = openssl_pkey_new([
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		]);

		openssl_pkey_export($resource, $privateKeyPem);
		$details = openssl_pkey_get_details($resource);

		return [$privateKeyPem, $details['rsa']];
	}

	function oidc_base64url(string $data): string {
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	function oidc_test_jwks(array $rsaDetails, string $kid): array {
		return [
			'keys' => [
				[
					'kty' => 'RSA',
					'kid' => $kid,
					'use' => 'sig',
					'alg' => 'RS256',
					'n'   => oidc_base64url($rsaDetails['n']),
					'e'   => oidc_base64url($rsaDetails['e']),
				],
			],
		];
	}

	function oidc_test_provider(array $parameters = []): OpenIdLoginProvider {
		$row = [
			'id'                  => 1,
			'name'                => 'Test OIDC',
			'type'                => PROVIDER_TYPE_OPENID,
			'enabled'             => 'on',
			'allow_auth_cookies'  => 'on',
			'user_id'             => 0,
			'button_label'        => '',
			'debug'               => '',
			'parameters'          => json_encode($parameters + [
				'client_id'     => 'test-client',
				'client_secret' => 'test-secret',
				'discovery_url' => 'https://idp.example.test/.well-known/openid-configuration',
			]),
		];

		return new OpenIdLoginProvider($row);
	}

	function oidc_verify_id_token(OpenIdLoginProvider $provider, string $idToken, array $discovery, string $nonce): ?array {
		$method = new ReflectionMethod($provider, 'verifyIdToken');
		$method->setAccessible(true);

		return $method->invoke($provider, $idToken, $discovery, $nonce);
	}

	function oidc_test_discovery(string $jwksUri, string $issuer, ?string $userinfoEndpoint = null): array {
		$discovery = [
			'authorization_endpoint' => 'https://idp.example.test/authorize',
			'token_endpoint'         => 'https://idp.example.test/token',
			'jwks_uri'               => $jwksUri,
			'issuer'                 => $issuer,
		];

		if ($userinfoEndpoint !== null) {
			$discovery['userinfo_endpoint'] = $userinfoEndpoint;
		}

		return $discovery;
	}

	/**
	 * Sign an ID token whose claims default to a valid token for oidc_test_provider().
	 *
	 * @param array       $claims     Claims to add or replace; a null value removes the claim.
	 * @param mixed       $privateKey The signing key.
	 * @param string      $algorithm  The JWS algorithm.
	 * @param string|null $kid        The key identifier, or null for a header without one.
	 *
	 * @return string The compact-serialized token.
	 */
	function oidc_signed_token(array $claims, mixed $privateKey, string $algorithm = 'RS256', ?string $kid = 'kid-1'): string {
		$payload = array_filter($claims + [
			'iss'   => 'https://idp.example.test',
			'aud'   => 'test-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], fn ($value) => $value !== null);

		return JWT::encode($payload, $privateKey, $algorithm, $kid);
	}

	/**
	 * Build an unsigned token from a literal header and payload.
	 *
	 * @param array $header  The JOSE header.
	 * @param array $payload The claims.
	 *
	 * @return string The token with an empty signature segment.
	 */
	function oidc_unsigned_token(array $header, array $payload): string {
		return oidc_base64url(json_encode($header)) . '.' . oidc_base64url(json_encode($payload)) . '.';
	}

	/**
	 * Serve a JWKS document from the stubbed jwks_uri.
	 *
	 * @param array $keys The JWK entries.
	 */
	function oidc_publish_jwks(array $keys): void {
		$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/jwks'] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(['keys' => $keys]),
			'error'   => '',
		];
	}

	/**
	 * Verify a token against the default discovery document and nonce.
	 *
	 * @param string              $idToken  The compact-serialized token.
	 * @param OpenIdLoginProvider $provider The provider, or null for oidc_test_provider().
	 *
	 * @return array|null The verified claims, or null when rejected.
	 */
	function oidc_verify(string $idToken, ?OpenIdLoginProvider $provider = null): ?array {
		return oidc_verify_id_token($provider ?? oidc_test_provider(), $idToken,
			oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test'), 'expected-nonce');
	}

	/**
	 * Generate an EC key pair and its public JWK.
	 *
	 * @param string $curve The OpenSSL curve name.
	 * @param string $crv   The JWK crv value.
	 * @param string $kid   The key identifier.
	 *
	 * @return array{0: string, 1: array} The private key PEM and the JWK.
	 */
	function oidc_test_ec_key(string $curve, string $crv, string $kid): array {
		$resource = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
		openssl_pkey_export($resource, $privateKeyPem);
		$ec = openssl_pkey_get_details($resource)['ec'];

		return [$privateKeyPem, ['kty' => 'EC', 'crv' => $crv, 'kid' => $kid, 'use' => 'sig', 'x' => oidc_base64url($ec['x']), 'y' => oidc_base64url($ec['y'])]];
	}

	/**
	 * Stage a complete callback: saved session, request, discovery, token response and JWKS.
	 *
	 * @param string     $idToken  The ID token the token endpoint returns, or '' for none.
	 * @param array      $jwk      The single JWK the IdP publishes.
	 * @param array|null $userinfo The UserInfo response body, or null for no UserInfo endpoint.
	 */
	function oidc_stage_callback(string $idToken, array $jwk, ?array $userinfo = null): void {
		$_SESSION['sess_oidc_1'] = ['state' => 'expected-state', 'nonce' => 'expected-nonce', 'verifier' => 'verifier-value', 'remember' => false];
		$_REQUEST                = ['state' => 'expected-state', 'code' => 'auth-code'];

		$discovery = [
			'authorization_endpoint' => 'https://idp.example.test/authorize',
			'token_endpoint'         => 'https://idp.example.test/token',
			'jwks_uri'               => 'https://idp.example.test/jwks',
			'issuer'                 => 'https://idp.example.test',
		];

		if ($userinfo !== null) {
			$discovery['userinfo_endpoint']                                             = 'https://idp.example.test/userinfo';
			$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/userinfo'] = ['success' => true, 'status' => 200, 'body' => json_encode($userinfo), 'error' => ''];
		}

		$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/.well-known/openid-configuration'] = ['success' => true, 'status' => 200, 'body' => json_encode($discovery), 'error' => ''];
		$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/token']                            = ['success' => true, 'status' => 200, 'body' => json_encode($idToken !== '' ? ['id_token' => $idToken, 'access_token' => 'opaque'] : ['access_token' => 'opaque']), 'error' => ''];
		oidc_publish_jwks([$jwk]);
	}

	beforeEach(function () {
		$GLOBALS['__oidc_test_http_responses'] = [];
		$_SESSION                              = [];
		$_REQUEST                              = [];

		// complete() and linkIdentity() read and write the identity links; give
		// them an in-memory database and put the real handles back afterwards.
		$this->oidcGlobals = [];

		foreach (['database_sessions', 'database_hostname', 'database_port', 'database_default'] as $name) {
			$this->oidcGlobals[$name] = $GLOBALS[$name] ?? null;
		}

		$GLOBALS['database_hostname'] ??= 'localhost';
		$GLOBALS['database_port'] ??= '3306';
		$GLOBALS['database_default'] ??= 'cacti';

		$this->oidcDb = new FakeMySQLPDO();
		$this->oidcDb->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
		$this->oidcDb->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER)');
		$this->oidcDb->exec('CREATE TABLE user_auth_identity (provider_id INTEGER, issuer TEXT, subject TEXT, user_id INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (provider_id, issuer, subject), UNIQUE (provider_id, issuer, user_id))');

		$GLOBALS['database_sessions'] = [$GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default'] => $this->oidcDb];
	});

	afterEach(function () {
		foreach ($this->oidcGlobals as $name => $value) {
			$GLOBALS[$name] = $value;
		}
	});

	// -----------------------------------------------------------------------
	// verifyIdToken(): signature, issuer, audience, azp, nonce
	// -----------------------------------------------------------------------

	test('a validly signed token with matching issuer, audience and nonce is accepted', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discovery                 = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://idp.example.test',
			'aud'   => 'test-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
			'error'   => '',
		];

		$claims = oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce');

		expect($claims)->not->toBeNull()
			->and($claims['sub'])->toBe('user-1');
	});

	test('a token signed by a different key than the published JWKS is rejected', function () {
		[$privateKey]           = oidc_test_keypair();
		[, $otherRsaDetails]    = oidc_test_keypair();
		$provider               = oidc_test_provider();
		$discovery              = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://idp.example.test',
			'aud'   => 'test-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		// JWKS published here has a different public key than the one that signed the token above.
		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($otherRsaDetails, 'kid-1')),
			'error'   => '',
		];

		expect(oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce'))->toBeNull();
	});

	test('a token with the wrong issuer is rejected', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discovery                 = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://attacker.example.test',
			'aud'   => 'test-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
			'error'   => '',
		];

		expect(oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce'))->toBeNull();
	});

	test('a token with a different audience is rejected', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discovery                 = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://idp.example.test',
			'aud'   => 'someone-elses-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
			'error'   => '',
		];

		expect(oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce'))->toBeNull();
	});

	test('a multi-audience token with no azp is rejected', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discovery                 = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://idp.example.test',
			'aud'   => ['test-client', 'another-client'],
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
			'error'   => '',
		];

		expect(oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce'))->toBeNull();
	});

	test('a multi-audience token with a matching azp is accepted', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discovery                 = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://idp.example.test',
			'aud'   => ['test-client', 'another-client'],
			'azp'   => 'test-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
			'error'   => '',
		];

		expect(oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce'))->not->toBeNull();
	});

	test('a token with an azp that does not match this client is rejected even for a single audience', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discovery                 = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://idp.example.test',
			'aud'   => 'test-client',
			'azp'   => 'someone-elses-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
			'error'   => '',
		];

		expect(oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce'))->toBeNull();
	});

	test('a token with the wrong nonce is rejected', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discovery                 = oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test');

		$idToken = JWT::encode([
			'iss'   => 'https://idp.example.test',
			'aud'   => 'test-client',
			'sub'   => 'user-1',
			'nonce' => 'replayed-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'][$discovery['jwks_uri']] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
			'error'   => '',
		];

		expect(oidc_verify_id_token($provider, $idToken, $discovery, 'expected-nonce'))->toBeNull();
	});

	// -----------------------------------------------------------------------
	// discover(): HTTPS enforcement
	// -----------------------------------------------------------------------

	test('a non-HTTPS discovery URL is rejected before any network call', function () {
		$provider = oidc_test_provider(['discovery_url' => 'http://idp.example.test/.well-known/openid-configuration']);

		$method = new ReflectionMethod($provider, 'discover');
		$method->setAccessible(true);

		expect(fn () => $method->invoke($provider))->toThrow(\RuntimeException::class);
	});

	test('a discovery document advertising a non-HTTPS endpoint is rejected', function () {
		$provider     = oidc_test_provider();
		$discoveryUrl = 'https://idp.example.test/.well-known/openid-configuration';

		$GLOBALS['__oidc_test_http_responses'][$discoveryUrl] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode([
				'authorization_endpoint' => 'https://idp.example.test/authorize',
				'token_endpoint'         => 'http://idp.example.test/token',
				'jwks_uri'               => 'https://idp.example.test/jwks',
				'issuer'                 => 'https://idp.example.test',
			]),
			'error'   => '',
		];

		$method = new ReflectionMethod($provider, 'discover');
		$method->setAccessible(true);

		expect(fn () => $method->invoke($provider))->toThrow(\RuntimeException::class);
	});

	// -----------------------------------------------------------------------
	// complete(): callback state and UserInfo subject matching
	// -----------------------------------------------------------------------

	test('a callback with a state that does not match the saved session is rejected', function () {
		$provider = oidc_test_provider();

		$_SESSION['sess_oidc_' . $provider->getId()] = [
			'state'    => 'expected-state',
			'nonce'    => 'expected-nonce',
			'verifier' => 'verifier-value',
			'remember' => false,
		];

		$_REQUEST['state'] = 'forged-state';
		$_REQUEST['code']  = 'auth-code';

		$result = $provider->complete();

		expect($result->success)->toBeFalse();
	});

	test('a callback with no saved session state is rejected', function () {
		$provider = oidc_test_provider();

		$_REQUEST['state'] = 'anything';
		$_REQUEST['code']  = 'auth-code';

		$result = $provider->complete();

		expect($result->success)->toBeFalse();
	});

	test('a full callback authenticates and ignores UserInfo with a mismatched subject', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$provider                  = oidc_test_provider();
		$discoveryUrl              = 'https://idp.example.test/.well-known/openid-configuration';

		$_SESSION['sess_oidc_' . $provider->getId()] = [
			'state'     => 'expected-state',
			'nonce'     => 'expected-nonce',
			'verifier'  => 'verifier-value',
			'remember'  => true,
			'challenge' => 'fixture-reauth',
		];

		$_REQUEST['state'] = 'expected-state';
		$_REQUEST['code']  = 'auth-code';

		$idToken = JWT::encode([
			'iss'       => 'https://idp.example.test',
			'aud'       => 'test-client',
			'sub'       => 'user-1',
			'auth_time' => 1700000000,
			'nonce'     => 'expected-nonce',
			'exp'       => time() + 300,
			'iat'       => time(),
		], $privateKey, 'RS256', 'kid-1');

		$GLOBALS['__oidc_test_http_responses'] = [
			$discoveryUrl => [
				'success' => true,
				'status'  => 200,
				'body'    => json_encode([
					'authorization_endpoint' => 'https://idp.example.test/authorize',
					'token_endpoint'         => 'https://idp.example.test/token',
					'jwks_uri'               => 'https://idp.example.test/jwks',
					'issuer'                 => 'https://idp.example.test',
					'userinfo_endpoint'      => 'https://idp.example.test/userinfo',
				]),
				'error'   => '',
			],
			'https://idp.example.test/token' => [
				'success' => true,
				'status'  => 200,
				'body'    => json_encode([
					'id_token'     => $idToken,
					'access_token' => 'opaque-access-token',
				]),
				'error'   => '',
			],
			'https://idp.example.test/jwks' => [
				'success' => true,
				'status'  => 200,
				'body'    => json_encode(oidc_test_jwks($rsaDetails, 'kid-1')),
				'error'   => '',
			],
			// UserInfo claims a DIFFERENT subject than the verified ID token -
			// must be ignored rather than merged/trusted.
			'https://idp.example.test/userinfo' => [
				'success' => true,
				'status'  => 200,
				'body'    => json_encode([
					'sub'  => 'attacker-controlled-subject',
					'name' => 'Attacker Name',
				]),
				'error'   => '',
			],
		];

		$result = $provider->complete();

		expect($result->success)->toBeTrue()
			->and($result->username)->toBe('user-1')
			->and($result->claims['full_name'])->toBe('')
			->and($result->rememberMe)->toBeTrue()
			->and($result->authenticatedAt)->toBe(1700000000)
			->and($result->mfaChallenge)->toBe('fixture-reauth');
	});

	// -----------------------------------------------------------------------
	// verifyIdToken(): algorithms, keys and rotation
	// -----------------------------------------------------------------------

	test('an unsigned alg=none token is rejected', function () {
		[, $rsaDetails] = oidc_test_keypair();
		oidc_publish_jwks(oidc_test_jwks($rsaDetails, 'kid-1')['keys']);

		$token = oidc_unsigned_token(['alg' => 'none', 'typ' => 'JWT'], [
			'iss'   => 'https://idp.example.test',
			'aud'   => 'test-client',
			'sub'   => 'user-1',
			'nonce' => 'expected-nonce',
			'exp'   => time() + 300,
			'iat'   => time(),
		]);

		expect(oidc_verify($token))->toBeNull();
	});

	test('an HS256 token keyed with the IdP public key is rejected', function () {
		$resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$details  = openssl_pkey_get_details($resource);
		oidc_publish_jwks(oidc_test_jwks($details['rsa'], 'kid-1')['keys']);

		// The classic key-confusion forgery: HMAC "signed" with the public PEM.
		expect(oidc_verify(oidc_signed_token([], $details['key'], 'HS256')))->toBeNull();
	});

	test('an HS256 token is rejected even when the JWKS publishes a matching symmetric key', function () {
		oidc_publish_jwks([['kty' => 'oct', 'kid' => 'kid-1', 'use' => 'sig', 'alg' => 'HS256', 'k' => oidc_base64url('shared-secret-shared-secret-1234')]]);

		expect(oidc_verify(oidc_signed_token([], 'shared-secret-shared-secret-1234', 'HS256')))->toBeNull();
	});

	test('a token whose header is not JSON is rejected', function () {
		expect(oidc_verify('not-a-token'))->toBeNull()
			->and(oidc_verify(oidc_base64url('{"alg":') . '.e30.'))->toBeNull();
	});

	test('a token signed with a rotated-in key is accepted while the old key is still published', function () {
		[, $oldDetails]             = oidc_test_keypair();
		[$newPrivate, $newDetails]  = oidc_test_keypair();
		oidc_publish_jwks([oidc_test_jwks($oldDetails, 'kid-old')['keys'][0], oidc_test_jwks($newDetails, 'kid-new')['keys'][0]]);

		expect(oidc_verify(oidc_signed_token([], $newPrivate, 'RS256', 'kid-new')))->not->toBeNull();
	});

	test('a token naming a key the IdP has withdrawn from its JWKS is rejected', function () {
		[$retiredPrivate]   = oidc_test_keypair();
		[, $currentDetails] = oidc_test_keypair();
		oidc_publish_jwks(oidc_test_jwks($currentDetails, 'kid-current')['keys']);

		expect(oidc_verify(oidc_signed_token([], $retiredPrivate, 'RS256', 'kid-retired')))->toBeNull();
	});

	test('a token without a kid is verified by a sole published key', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$jwk                       = oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0];
		unset($jwk['kid'], $jwk['alg']);
		oidc_publish_jwks([$jwk]);

		expect(oidc_verify(oidc_signed_token([], $privateKey, 'RS256', null)))->not->toBeNull();
	});

	test('a token without a kid is rejected when several keys could verify it', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		[, $otherDetails]          = oidc_test_keypair();
		oidc_publish_jwks([oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0], oidc_test_jwks($otherDetails, 'kid-2')['keys'][0]]);

		expect(oidc_verify(oidc_signed_token([], $privateKey, 'RS256', null)))->toBeNull();
	});

	test('an encryption key or a key bound to another algorithm cannot verify a token', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$jwk                       = oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0];

		oidc_publish_jwks([['use' => 'enc'] + $jwk]);
		$encryptionOnly = oidc_verify(oidc_signed_token([], $privateKey));

		oidc_publish_jwks([['alg' => 'RS512'] + $jwk]);
		$otherAlgorithm = oidc_verify(oidc_signed_token([], $privateKey));

		expect($encryptionOnly)->toBeNull()->and($otherAlgorithm)->toBeNull();
	});

	test('an ES256 token is verified by a P-256 key and not by a key on another curve', function () {
		[$privateKey, $jwk] = oidc_test_ec_key('prime256v1', 'P-256', 'kid-1');
		oidc_publish_jwks([$jwk]);
		$accepted = oidc_verify(oidc_signed_token([], $privateKey, 'ES256'));

		oidc_publish_jwks([['crv' => 'P-384'] + $jwk]);
		$wrongCurve = oidc_verify(oidc_signed_token([], $privateKey, 'ES256'));

		expect($accepted)->not->toBeNull()->and($wrongCurve)->toBeNull();
	});

	test('a JWKS that cannot be fetched or has no keys array rejects every token', function () {
		[$privateKey] = oidc_test_keypair();
		$token        = oidc_signed_token([], $privateKey);
		$unreachable  = oidc_verify($token);

		$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/jwks'] = ['success' => true, 'status' => 200, 'body' => '{"keys":"none"}', 'error' => ''];

		expect($unreachable)->toBeNull()->and(oidc_verify($token))->toBeNull();
	});

	// -----------------------------------------------------------------------
	// verifyIdToken(): time, nonce, subject and audience claims
	// -----------------------------------------------------------------------

	test('time claims are enforced with a small clock skew', function (array $offsets, bool $accepted) {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_publish_jwks(oidc_test_jwks($rsaDetails, 'kid-1')['keys']);

		// Offsets are applied here, not in the dataset: datasets are built when
		// the suite loads, which can be minutes before this test runs.
		$claims = array_map(fn (?int $offset) => $offset === null ? null : time() + $offset, $offsets);

		expect(oidc_verify(oidc_signed_token($claims, $privateKey)) !== null)->toBe($accepted);
	})->with([
		'expired within the skew'   => [['exp' => -30], true],
		'expired beyond the skew'   => [['exp' => -120], false],
		'no exp'                    => [['exp' => null], false],
		'no iat'                    => [['iat' => null], false],
		'iat beyond the skew ahead' => [['iat' => 120], false],
		'nbf beyond the skew ahead' => [['nbf' => 120], false],
		'nbf within the skew ahead' => [['nbf' => 30], true],
	]);

	test('a token without the expected nonce is rejected', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_publish_jwks(oidc_test_jwks($rsaDetails, 'kid-1')['keys']);
		$noNonce = oidc_verify(oidc_signed_token(['nonce' => null], $privateKey));

		$noExpected = oidc_verify_id_token(oidc_test_provider(), oidc_signed_token([], $privateKey),
			oidc_test_discovery('https://idp.example.test/jwks', 'https://idp.example.test'), '');

		expect($noNonce)->toBeNull()->and($noExpected)->toBeNull();
	});

	test('a token without a usable subject is rejected', function (array $claims) {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_publish_jwks(oidc_test_jwks($rsaDetails, 'kid-1')['keys']);

		expect(oidc_verify(oidc_signed_token($claims, $privateKey)))->toBeNull();
	})->with([
		'missing'  => [['sub' => null]],
		'empty'    => [['sub' => '']],
		'numeric'  => [['sub' => 42]],
		'too long' => [['sub' => str_repeat('s', 256)]],
	]);

	test('a provider without a client id accepts no audience', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_publish_jwks(oidc_test_jwks($rsaDetails, 'kid-1')['keys']);

		expect(oidc_verify(oidc_signed_token(['aud' => ''], $privateKey), oidc_test_provider(['client_id' => ''])))->toBeNull();
	});

	// -----------------------------------------------------------------------
	// discover(): issuer URL handling
	// -----------------------------------------------------------------------

	test('an issuer URL is expanded to its discovery document and must match the advertised issuer', function (string $configured, string $advertised, bool $accepted) {
		$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/realms/cacti/.well-known/openid-configuration'] = [
			'success' => true,
			'status'  => 200,
			'body'    => json_encode([
				'issuer'                 => $advertised,
				'authorization_endpoint' => 'https://idp.example.test/auth',
				'token_endpoint'         => 'https://idp.example.test/token',
				'jwks_uri'               => 'https://idp.example.test/jwks',
			]),
			'error'   => '',
		];

		$method = new ReflectionMethod(oidc_test_provider(['discovery_url' => $configured]), 'discover');
		$call   = fn () => $method->invoke(oidc_test_provider(['discovery_url' => $configured]));

		if ($accepted) {
			expect($call()['issuer'])->toBe($advertised);
		} else {
			expect($call)->toThrow(\RuntimeException::class);
		}
	})->with([
		'issuer URL'                  => ['https://idp.example.test/realms/cacti', 'https://idp.example.test/realms/cacti', true],
		'issuer URL with a slash'     => ['https://idp.example.test/realms/cacti/', 'https://idp.example.test/realms/cacti', true],
		'full discovery URL'          => ['https://idp.example.test/realms/cacti/.well-known/openid-configuration', 'https://idp.example.test/realms/cacti', true],
		'document names another host' => ['https://idp.example.test/realms/cacti', 'https://attacker.example.test/realms/cacti', false],
		'document names no issuer'    => ['https://idp.example.test/realms/cacti', '', false],
	]);

	test('an unreachable or incomplete discovery document is rejected', function () {
		$provider = oidc_test_provider();
		$method   = new ReflectionMethod($provider, 'discover');
		$failure  = fn () => $method->invoke($provider);

		expect($failure)->toThrow(\RuntimeException::class);

		$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/.well-known/openid-configuration'] = ['success' => true, 'status' => 200, 'body' => '{"issuer":"https://idp.example.test"}', 'error' => ''];

		expect($failure)->toThrow(\RuntimeException::class);
	});

	// -----------------------------------------------------------------------
	// Username resolution for a person with no linked account
	// -----------------------------------------------------------------------

	test('the username claim falls back to a verified email and then the subject', function (array $parameters, array $claims, string $expected) {
		$provider = oidc_test_provider($parameters);
		$method   = new ReflectionMethod($provider, 'resolveUsername');

		expect($method->invoke($provider, $claims + ['sub' => 'subject-1']))->toBe($expected);
	})->with([
		'preferred_username'           => [[], ['preferred_username' => 'alice', 'email' => 'a@example.test', 'email_verified' => true], 'alice'],
		'verified email'               => [[], ['email' => 'a@example.test', 'email_verified' => true], 'a@example.test'],
		'verified email as a string'   => [[], ['email' => 'a@example.test', 'email_verified' => 'true'], 'a@example.test'],
		'unverified email'             => [[], ['email' => 'a@example.test', 'email_verified' => false], 'subject-1'],
		'email with no verification'   => [[], ['email' => 'a@example.test'], 'subject-1'],
		'non-scalar username claim'    => [[], ['preferred_username' => ['alice']], 'subject-1'],
		'custom claim'                 => [['claim_username' => 'upn'], ['upn' => 'alice@corp.test'], 'alice@corp.test'],
		'blank setting uses default'   => [['claim_username' => ' '], ['preferred_username' => 'alice'], 'alice'],
		'email claim, unverified'      => [['claim_username' => 'email'], ['email' => 'a@example.test', 'email_verified' => false], ''],
		'email claim, verified'        => [['claim_username' => 'email'], ['email' => 'a@example.test', 'email_verified' => true], 'a@example.test'],
		'email claim, no verification' => [['claim_username' => 'email'], ['email' => 'a@example.test'], ''],
	]);

	// -----------------------------------------------------------------------
	// complete(): callback failures and account linking
	// -----------------------------------------------------------------------

	test('a callback fails closed on a missing session value, code, token or ID token', function (string $case) {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_stage_callback($case === 'no id_token' ? '' : oidc_signed_token(['nonce' => $case === 'bad id_token' ? 'other' : 'expected-nonce'], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		if ($case === 'no nonce') {
			$_SESSION['sess_oidc_1']['nonce'] = '';
		} elseif ($case === 'no verifier') {
			$_SESSION['sess_oidc_1']['verifier'] = null;
		} elseif ($case === 'no state') {
			unset($_REQUEST['state']);
		} elseif ($case === 'no code') {
			$_REQUEST['code'] = '';
		} elseif ($case === 'token failure') {
			$GLOBALS['__oidc_test_http_responses']['https://idp.example.test/token']['success'] = false;
		}

		$result = oidc_test_provider()->complete();

		expect($result->success)->toBeFalse()
			->and($_SESSION)->not->toHaveKey('sess_oidc_1');
	})->with(['no nonce', 'no verifier', 'no state', 'no code', 'token failure', 'no id_token', 'bad id_token']);

	test('a linked identity signs in to its account whatever the username claim says', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$this->oidcDb->exec("INSERT INTO user_auth VALUES (5, 'renamed', 1001), (6, 'mallory', 1001)");
		$this->oidcDb->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'user-1', 5)");
		oidc_stage_callback(oidc_signed_token(['preferred_username' => 'mallory'], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		$result = oidc_test_provider()->complete();

		expect($result->success)->toBeTrue()
			->and($result->username)->toBe('renamed')
			->and($result->claims['issuer'])->toBe('https://idp.example.test')
			->and($result->claims['subject'])->toBe('user-1');
	});

	test('a username claim naming an account linked to another subject is refused', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$this->oidcDb->exec("INSERT INTO user_auth VALUES (5, 'alice', 1001)");
		$this->oidcDb->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'alice-subject', 5)");
		oidc_stage_callback(oidc_signed_token(['sub' => 'attacker-subject', 'preferred_username' => 'alice'], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		expect(oidc_test_provider(['link_existing' => 'on'])->complete()->success)->toBeFalse();
	});

	test('an existing unlinked account is adopted only when Link Existing Accounts is on', function (string $linkExisting, bool $accepted) {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$this->oidcDb->exec("INSERT INTO user_auth VALUES (5, 'alice', 1001), (7, 'alice', 0)");
		oidc_stage_callback(oidc_signed_token(['preferred_username' => 'alice'], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		$result = oidc_test_provider(['link_existing' => $linkExisting])->complete();

		expect($result->success)->toBe($accepted);
	})->with([
		'off' => ['', false],
		'on'  => ['on', true],
	]);

	test('an account lookup that fails is refused like an existing unlinked account', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$this->oidcDb->exec("INSERT INTO user_auth VALUES (5, 'alice', 1001)");
		// The query fails when it runs, as a lock wait timeout would, so the
		// database helper returns false instead of a count.
		$this->oidcDb->setAttribute(PDO::ATTR_STATEMENT_CLASS, [OidcFailingStatement::class, ['uai.user_id IS NULL']]);
		oidc_stage_callback(oidc_signed_token(['preferred_username' => 'alice'], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		expect(oidc_test_provider()->complete()->success)->toBeFalse();
	});

	test('a person with no account resolves to the claimed username for provisioning', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		// A same-named local account outside this provider's realm is not adopted or blocking.
		$this->oidcDb->exec("INSERT INTO user_auth VALUES (7, 'alice', 0)");
		oidc_stage_callback(oidc_signed_token(['preferred_username' => 'alice'], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		$result = oidc_test_provider()->complete();

		expect($result->success)->toBeTrue()->and($result->username)->toBe('alice');
	});

	test('a username claim that user_auth cannot store exactly is refused', function (string $claimed) {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_stage_callback(oidc_signed_token(['preferred_username' => $claimed], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		expect(oidc_test_provider()->complete()->success)->toBeFalse();
	})->with([
		'longer than 50 characters' => [str_repeat('a', 51)],
		'trailing padding'          => ['alice' . str_repeat(' ', 45) . 'x'],
		'surrounding whitespace'    => [' alice'],
		'control character'         => ["ali\nce"],
	]);

	test('a token whose issuer cannot be stored is rejected', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_publish_jwks(oidc_test_jwks($rsaDetails, 'kid-1')['keys']);
		$issuer = 'https://idp.example.test/' . str_repeat('i', 240);

		expect(oidc_verify_id_token(oidc_test_provider(), oidc_signed_token(['iss' => $issuer], $privateKey),
			oidc_test_discovery('https://idp.example.test/jwks', $issuer), 'expected-nonce'))->toBeNull();
	});

	test('a required group is enforced and only scalar group names are reported', function (array $groups, bool $accepted) {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_stage_callback(oidc_signed_token(['groups' => $groups], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		$result = oidc_test_provider(['group_claim' => 'groups', 'group_name' => 'cacti-users'])->complete();

		expect($result->success)->toBe($accepted);

		if ($accepted) {
			expect($result->claims['groups'])->toBe(['cacti-users', '7']);
		}
	})->with([
		'member'     => [['cacti-users', ['nested'], 7], true],
		'not member' => [['other'], false],
	]);

	test('UserInfo with the same subject adds profile claims but cannot change the identity', function () {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		oidc_stage_callback(oidc_signed_token(['preferred_username' => 'alice'], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0],
			['sub' => 'user-1', 'iss' => 'https://attacker.example.test', 'name' => 'Alice Example', 'email' => 'alice@example.test']);

		$result = oidc_test_provider()->complete();

		expect($result->success)->toBeTrue()
			->and($result->claims['full_name'])->toBe('Alice Example')
			->and($result->claims['email'])->toBe('alice@example.test')
			->and($result->claims['issuer'])->toBe('https://idp.example.test');
	});

	// -----------------------------------------------------------------------
	// linkIdentity()
	// -----------------------------------------------------------------------

	test('the callback links an account, refuses an identity it cannot link, and deleting the provider drops its links', function (string $mode, int $passed) {
		// The fixture writes to its own in-memory database in a separate process:
		// other files in this suite stub db_execute_prepared() in Cacti\Auth.
		$pipes   = [];
		$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/Auth/OidcIdentityLink.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$output  = stream_get_contents($pipes[1]);
		$errors  = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		expect(proc_close($process))->toBe(0)
			->and($errors)->toBe('')
			->and(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['passed'])->toBe($passed);
	})->with([
		'link and linkIdentity()'         => ['all', 10],
		'subject linked to another user'  => ['conflict', 1],
		'identity that cannot be stored'  => ['unlinkable', 1],
	]);

	test('refusals are logged when provider debugging is on', function (string $claimed, string $logged) {
		[$privateKey, $rsaDetails] = oidc_test_keypair();
		$this->oidcDb->exec("INSERT INTO user_auth VALUES (5, 'alice', 1001), (6, 'bob', 1001)");
		$this->oidcDb->exec("INSERT INTO user_auth_identity (provider_id, issuer, subject, user_id) VALUES (1, 'https://idp.example.test', 'alice-subject', 5)");
		oidc_stage_callback(oidc_signed_token(['preferred_username' => $claimed], $privateKey), oidc_test_jwks($rsaDetails, 'kid-1')['keys'][0]);

		$provider = new class(['id' => 1, 'name' => 'Test OIDC', 'type' => PROVIDER_TYPE_OPENID, 'enabled' => 'on', 'debug' => 'on', 'parameters' => json_encode(['client_id' => 'test-client', 'discovery_url' => 'https://idp.example.test'])]) extends OpenIdLoginProvider {
		};

		$GLOBALS['__oidc_test_log'] = [];

		expect($provider->complete()->success)->toBeFalse()
			->and(implode("\n", $GLOBALS['__oidc_test_log']))->toContain($logged);
	})->with([
		'claim names a linked account'    => ['alice', 'linked to a different subject'],
		'claim names an unlinked account' => ['bob', 'Link Existing Accounts is off'],
	]);

	test('linkIdentity() refuses values that cannot be stored exactly', function (int $userId, array $claims) {
		expect(oidc_test_provider()->linkIdentity($userId, $claims))->toBeFalse();
	})->with([
		'no account'      => [0, ['issuer' => 'https://idp.example.test', 'subject' => 's']],
		'no issuer'       => [5, ['subject' => 's']],
		'no subject'      => [5, ['issuer' => 'https://idp.example.test']],
		'long subject'    => [5, ['issuer' => 'https://idp.example.test', 'subject' => str_repeat('s', 256)]],
		'long issuer'     => [5, ['issuer' => 'https://idp.example.test/' . str_repeat('i', 240), 'subject' => 's']],
	]);

	test('collectParameters() stores Link Existing Accounts as on or blank', function (array $request, string $expected) {
		$_REQUEST = $request;

		expect(OpenIdLoginProvider::collectParameters()['link_existing'])->toBe($expected);
	})->with([
		'checked'   => [['oidc_link_existing' => 'on'], 'on'],
		'unchecked' => [[], ''],
	]);
}
