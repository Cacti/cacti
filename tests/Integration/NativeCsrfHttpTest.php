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
 * The native CSRF guard against an installed Cacti behind Apache and PHP-FPM
 * with file sessions.  Every request goes through the real pages: the
 * login form, color.php's edit form, and its save handler.
 *
 * CACTI_CSRF_IT_URL      base URL of the stack under test, e.g. http://web/cacti
 * CACTI_CSRF_IT_OLD_URL  optional; the same database and sessions served by the
 *                        implementation this one replaced, for the upgrade case
 * CACTI_CSRF_IT_USER/PASS an administrator, admin/admin by default
 *
 * tests/e2e/native_csrf_docker.sh starts such a stack and runs this file.
 */

final class NativeCsrfClient {
	public string $cookie = '';

	public function __construct(public string $base) {
	}

	/**
	 * @param array<string, string>|null $post
	 * @param array<int, string>         $headers
	 *
	 * @return array{status: int, location: string, body: string}
	 */
	public function request(string $path, ?array $post = null, array $headers = []) : array {
		$handle = curl_init($this->base . '/' . $path);

		curl_setopt_array($handle, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_HTTPHEADER     => array_merge($headers, $this->cookie === '' ? [] : ['Cookie: Cacti=' . $this->cookie]),
		]);

		if ($post !== null) {
			curl_setopt($handle, CURLOPT_POST, true);
			curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post));
		}

		$response = (string) curl_exec($handle);
		$status   = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		$split    = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);

		curl_close($handle);

		$head = substr($response, 0, $split);

		// The guard regenerates the session id on a refused POST; follow it.
		if (preg_match_all('/^Set-Cookie: Cacti=([^;]+)/mi', $head, $cookies)) {
			$value = end($cookies[1]);

			if ($value !== 'deleted') {
				$this->cookie = $value;
			}
		}

		preg_match('/^Location: (\S+)/mi', $head, $location);

		return ['status' => $status, 'location' => $location[1] ?? '', 'body' => substr($response, $split)];
	}

	public function formToken(string $path) : string {
		$page = $this->request($path)['body'];

		if (!preg_match('/name=\'__csrf_magic\' value="([^"]+)"/', $page, $match)) {
			throw new RuntimeException('No CSRF field on ' . $path);
		}

		return html_entity_decode($match[1], ENT_QUOTES);
	}

	public function login() : void {
		$token = $this->formToken('index.php');

		$this->request('index.php', [
			'__csrf_magic'   => $token,
			'action'         => 'login',
			'realm'          => 'local',
			'login_username' => getenv('CACTI_CSRF_IT_USER') ?: 'admin',
			'login_password' => getenv('CACTI_CSRF_IT_PASS') ?: 'admin',
		]);

		if (str_contains($this->request('index.php')['body'], 'login_username')) {
			throw new RuntimeException('Login failed at ' . $this->base);
		}
	}

	/**
	 * Submit color.php's edit form and report whether the color was stored.
	 *
	 * @param array<int, string> $headers
	 */
	public function saveColor(string $hex, ?string $token, array $headers = []) : bool {
		$post = ['action' => 'save', 'save_component_color' => '1', 'id' => '0', 'name' => 'csrf ' . $hex, 'hex' => $hex];

		if ($token !== null) {
			$post = ['__csrf_magic' => $token] + $post;
		}

		$this->request('color.php', $post, $headers);

		// The filter box echoes the hex back; only a stored row shows the name.
		return str_contains($this->request('color.php?filter=' . $hex . '&rows=-1')['body'], 'csrf ' . $hex);
	}
}

function native_csrf_base() : string {
	return rtrim((string) getenv('CACTI_CSRF_IT_URL'), '/');
}

function native_csrf_hex() : string {
	return strtoupper(bin2hex(random_bytes(3)));
}

// Every test talks to the stack, and the skip reaches only the tests declared after it.
beforeEach()
	->skip(fn () => (string) getenv('CACTI_CSRF_IT_URL') === '', 'CACTI_CSRF_IT_URL is not set; run tests/e2e/native_csrf_docker.sh');

test('a real form page carries a fresh native token in each place it renders one', function () {
	$client = new NativeCsrfClient(native_csrf_base());
	$client->login();

	$page = $client->request('color.php?action=edit')['body'];

	preg_match_all('/ct1\.[A-Za-z0-9_-]{107}/', $page, $tokens);

	expect($page)->toContain("name='__csrf_magic'")
		->and($page)->toContain('var csrfMagicName = "__csrf_magic";')
		->and(count($tokens[0]))->toBeGreaterThanOrEqual(3)
		->and(array_unique($tokens[0]))->toHaveCount(count($tokens[0]));
});

test('a form posted with the token from its page is saved', function () {
	$client = new NativeCsrfClient(native_csrf_base());
	$client->login();

	$hex = native_csrf_hex();

	expect($client->saveColor($hex, $client->formToken('color.php?action=edit')))->toBeTrue();
});

test('a form posted without a token is refused and the session id changes', function () {
	$client = new NativeCsrfClient(native_csrf_base());
	$client->login();

	$before = $client->cookie;
	$hex    = native_csrf_hex();

	$response = $client->request('color.php', ['action' => 'save', 'save_component_color' => '1', 'id' => '0', 'name' => 'csrf ' . $hex, 'hex' => $hex]);

	expect($response['status'])->toBe(302)
		->and($response['location'])->toContain('color.php')
		->and($client->cookie)->not->toBe($before)
		->and($client->saveColor(native_csrf_hex(), null))->toBeFalse()
		->and(str_contains($client->request('color.php?filter=' . $hex . '&rows=-1')['body'], 'csrf ' . $hex))->toBeFalse();
});

test('a form posted with a made-up token is refused', function () {
	$client = new NativeCsrfClient(native_csrf_base());
	$client->login();

	$forged = 'ct1.' . rtrim(strtr(base64_encode(random_bytes(80)), '+/', '-_'), '=');

	expect($client->saveColor(native_csrf_hex(), $forged))->toBeFalse()
		->and($client->saveColor(native_csrf_hex(), 'not-a-token'))->toBeFalse();
});

test('a token from another signed-in session is refused', function () {
	$first = new NativeCsrfClient(native_csrf_base());
	$first->login();

	$second = new NativeCsrfClient(native_csrf_base());
	$second->login();

	expect($second->saveColor(native_csrf_hex(), $first->formToken('color.php?action=edit')))->toBeFalse()
		->and($first->saveColor(native_csrf_hex(), $first->formToken('color.php?action=edit')))->toBeTrue();
});

test('the login page token stops working once the session signs in', function () {
	$client = new NativeCsrfClient(native_csrf_base());
	$token  = $client->formToken('index.php');

	$client->request('index.php', [
		'__csrf_magic'   => $token,
		'action'         => 'login',
		'realm'          => 'local',
		'login_username' => getenv('CACTI_CSRF_IT_USER') ?: 'admin',
		'login_password' => getenv('CACTI_CSRF_IT_PASS') ?: 'admin',
	]);

	expect($client->saveColor(native_csrf_hex(), $token))->toBeFalse();
});

test('an AJAX post built the way csrf.js builds it is accepted, and refused without the token', function () {
	$client = new NativeCsrfClient(native_csrf_base());
	$client->login();

	$page = $client->request('color.php?action=edit')['body'];

	preg_match('/var csrfMagicToken = "([^"]+)";/', $page, $global);

	$ajax = ['X-Requested-With: XMLHttpRequest'];

	expect($global)->toHaveCount(2)
		->and($client->saveColor(native_csrf_hex(), $global[1], $ajax))->toBeTrue()
		->and($client->saveColor(native_csrf_hex(), null, $ajax))->toBeFalse();
});

test('a form from a page opened before the upgrade is still accepted after it', function () {
	$old = (string) getenv('CACTI_CSRF_IT_OLD_URL');

	// The page is opened while the previous implementation serves the site.
	$before = new NativeCsrfClient(rtrim($old, '/'));
	$before->login();

	$token = $before->formToken('color.php?action=edit');

	expect($token)->not->toStartWith('ct1.');

	// The same browser session submits it after the upgrade.
	$after         = new NativeCsrfClient(native_csrf_base());
	$after->cookie = $before->cookie;

	expect($after->saveColor(native_csrf_hex(), $token))->toBeTrue()
		->and($after->saveColor(native_csrf_hex(), $token . 'x'))->toBeFalse();
})->skip(fn () => (string) getenv('CACTI_CSRF_IT_OLD_URL') === '', 'CACTI_CSRF_IT_OLD_URL is not set');
