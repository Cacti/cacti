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

/*
 * Drives OpenIdLoginProvider through a real authorization code + PKCE flow
 * against a containerised OpenID Connect provider: discovery, the authorize
 * redirect, the code exchange, JWKS signature verification and UserInfo.
 *
 * Requests go through the real cacti_http(). The IdP is a container on a
 * private Docker network, so the provider reaches it only with its Private
 * Network setting on; the run checks that it is refused with the setting off.
 * The driver trusts the IdP's certificate through curl.cainfo.
 *
 * Usage: php oidc_flow.php ISSUER_URL
 */

namespace Cacti\Auth {
	/**
	 * Capture the authorization redirect instead of sending it.
	 *
	 * @param string $header The header line.
	 */
	function header(string $header) : void {
		if (str_starts_with($header, 'Location: ')) {
			throw new \DomainException(substr($header, 10));
		}
	}
}

namespace {
	use Cacti\Auth\OpenIdLoginProvider;

	$root = dirname(__DIR__, 3);
	require $root . '/tests/bootstrap-unit.php';
	require $root . '/tests/Helpers/FakeMySQLPDO.php';

	$issuer   = $argv[1] ?? '';
	$database = new FakeMySQLPDO();
	$database->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$database->exec("INSERT INTO settings VALUES ('base_url', 'https://cacti.example.test/cacti')");
	$database->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER)');
	$database->exec('CREATE TABLE user_auth_identity (provider_id INTEGER, issuer TEXT, subject TEXT, user_id INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (provider_id, issuer, subject), UNIQUE (provider_id, issuer, user_id))');
	$database_sessions["$database_hostname:$database_port:$database_default"] = $database;

	/**
	 * Build the provider under test.
	 *
	 * @param string $issuer         The IdP issuer URL.
	 * @param string $clientId       The client ID Cacti presents.
	 * @param string $privateNetwork The Private Network setting, 'on' or ''.
	 *
	 * @return OpenIdLoginProvider The provider.
	 */
	function e2e_provider(string $issuer, string $clientId = 'cacti-client', string $privateNetwork = 'on') : OpenIdLoginProvider {
		return new OpenIdLoginProvider([
			'id'         => 1,
			'name'       => 'e2e',
			'type'       => PROVIDER_TYPE_OPENID,
			'enabled'    => 'on',
			'parameters' => json_encode([
				'client_id'       => $clientId,
				'client_secret'   => 'e2e-secret',
				'discovery_url'   => $issuer,
				'group_claim'     => 'groups',
				'group_name'      => 'cacti-users',
				'private_network' => $privateNetwork,
			]),
		]);
	}

	/**
	 * Start a sign-in, let the IdP authorize it, and load its callback into the request.
	 *
	 * @param OpenIdLoginProvider $provider The provider.
	 *
	 * @return array The authorization request parameters Cacti sent.
	 */
	function e2e_authorize(OpenIdLoginProvider $provider) : array {
		try {
			$provider->initiate();
		} catch (DomainException $redirect) {
			$authorize = $redirect->getMessage();
		}

		parse_str((string) parse_url($authorize ?? '', PHP_URL_QUERY), $sent);

		$ch = curl_init($authorize ?? '');
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => false, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
		$response = (string) curl_exec($ch);

		if (!preg_match('/^location:\s*(\S+)/mi', $response, $match)) {
			throw new RuntimeException('The IdP did not redirect back to Cacti.');
		}

		parse_str((string) parse_url($match[1], PHP_URL_QUERY), $callback);
		$_REQUEST = $callback;

		return $sent;
	}

	/**
	 * Fail the run unless a condition holds.
	 *
	 * @param bool   $condition The expectation.
	 * @param string $message   What was expected.
	 */
	function e2e_expect(bool $condition, string $message) : void {
		if (!$condition) {
			fwrite(STDERR, 'FAIL: ' . $message . "\n");

			exit(1);
		}

		print 'ok - ' . $message . "\n";
	}

	$discoveryUrl = $issuer . OpenIdLoginProvider::WELL_KNOWN_PATH;

	e2e_expect(cacti_http('GET', $discoveryUrl)['error'] === 'Target host resolves to a disallowed address', 'cacti_http() refuses the IdP on a private network by default');
	e2e_expect(cacti_http('GET', $discoveryUrl, ['private_network_origins' => [cacti_http_origin($issuer)]])['success'], 'cacti_http() reaches the IdP when its origin is allowed');

	try {
		e2e_provider($issuer, 'cacti-client', '')->initiate();
	} catch (RuntimeException $refused) {
	}

	e2e_expect(isset($refused) && $refused->getMessage() === 'Unable to fetch OpenID discovery document', 'a provider with Private Network off cannot reach the IdP');

	$provider = e2e_provider($issuer);
	$sent     = e2e_authorize($provider);

	e2e_expect(($sent['code_challenge_method'] ?? '') === 'S256' && strlen($sent['code_challenge'] ?? '') === 43, 'the authorization request carries an S256 PKCE challenge');
	e2e_expect(($sent['state'] ?? '') !== '' && ($sent['nonce'] ?? '') !== '' && $_REQUEST['state'] === $sent['state'], 'the IdP returns the state Cacti sent');

	$callback = $_REQUEST;
	$result   = $provider->complete();

	e2e_expect($result->success, 'a real code exchange and ID token verification succeed');
	e2e_expect($result->username === 'e2e-alice' && $result->claims['issuer'] === $issuer && $result->claims['subject'] === 'e2e-subject', 'the account is named by preferred_username and identified by issuer and subject');
	e2e_expect($result->claims['groups'] === ['cacti-users'] && $result->claims['email'] === 'alice@example.test', 'group and email claims are read');

	$database->exec("INSERT INTO user_auth VALUES (21, 'e2e-alice', 1001)");
	e2e_expect($provider->linkIdentity(21, $result->claims), 'the account is linked to the IdP identity');

	$_REQUEST = $callback;
	e2e_expect(!$provider->complete()->success, 'a replayed callback is refused');

	e2e_authorize($provider);
	$_REQUEST['state'] = 'forged-state';
	e2e_expect(!$provider->complete()->success, 'a callback with a forged state is refused');

	e2e_authorize($provider);
	$_SESSION['sess_oidc_1']['nonce'] = 'another-nonce';
	e2e_expect(!$provider->complete()->success, 'an ID token for another nonce is refused');

	$other = e2e_provider($issuer, 'another-client');
	e2e_authorize($other);
	e2e_expect(!$other->complete()->success, 'an ID token for another audience is refused');

	$second = e2e_provider($issuer);
	e2e_authorize($second);
	$relinked = $second->complete();
	e2e_expect($relinked->success && $relinked->username === 'e2e-alice', 'a second sign-in resolves the linked account');
}
