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
*/

/*
 * The REST API pages as a browser uses them: sign in, open each tab, submit
 * its forms with their own token and read what the next page says.
 */

/**
 * A signed in browser.
 */
final class RestApiBrowser {
	private CurlHandle $curl;

	private string $token = '';

	/**
	 * Sign in through Cacti's own form.
	 *
	 * @param string $base     Address of Cacti, with a slash at the end.
	 * @param string $username Account.
	 * @param string $password Password.
	 */
	public function __construct(private readonly string $base, string $username, string $password) {
		$this->curl = curl_init();

		curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 60]);

		$this->get('index.php');
		$this->post('index.php', ['action' => 'login', 'login_username' => $username, 'login_password' => $password]);
	}

	/**
	 * Open a page.
	 *
	 * @param string $path Path and query.
	 *
	 * @return array{status:int,body:string,page:DOMXPath}
	 */
	public function get(string $path) : array {
		curl_setopt($this->curl, CURLOPT_HTTPGET, true);

		return $this->send($path);
	}

	/**
	 * Submit a form.
	 *
	 * @param string              $path   Path and query.
	 * @param array<string,mixed> $fields Fields.
	 * @param bool                $signed Whether to send the token of the last page.
	 *
	 * @return array{status:int,body:string,page:DOMXPath}
	 */
	public function post(string $path, array $fields, bool $signed = true) : array {
		curl_setopt($this->curl, CURLOPT_POSTFIELDS, http_build_query($fields + ($signed ? ['__csrf_magic' => $this->token] : [])));

		return $this->send($path);
	}

	/**
	 * Submit an action and read the page Cacti shows next.
	 *
	 * @param string              $action Action.
	 * @param array<string,mixed> $fields Its other fields.
	 *
	 * @return string
	 */
	public function submit(string $action, array $fields = []) : string {
		$this->get('rest_api.php?tab=mykeys');

		$answer = $this->post('rest_api.php', ['action' => $action] + $fields);

		expect($answer['status'])->toBe(302);

		return $this->get(ltrim((string) parse_url($this->location(), PHP_URL_PATH), '/') === '' ? 'rest_api.php' : 'rest_api.php?' . parse_url($this->location(), PHP_URL_QUERY))['body'];
	}

	/**
	 * Where the last answer sent the browser.
	 *
	 * @return string
	 */
	public function location() : string {
		return (string) curl_getinfo($this->curl, CURLINFO_REDIRECT_URL);
	}

	/**
	 * Send the prepared request.
	 *
	 * @param string $path Path and query.
	 *
	 * @return array{status:int,body:string,page:DOMXPath}
	 */
	private function send(string $path) : array {
		curl_setopt($this->curl, CURLOPT_URL, $this->base . $path);

		$body = curl_exec($this->curl);

		if (!is_string($body)) {
			throw new RuntimeException(curl_error($this->curl));
		}

		$dom = new DOMDocument();
		@$dom->loadHTML('<?xml encoding="UTF-8">' . ($body === '' ? '<p></p>' : $body));

		$page  = new DOMXPath($dom);
		$token = (string) $page->evaluate('string(//input[@name="__csrf_magic"]/@value)');

		if ($token !== '') {
			$this->token = $token;
		}

		return ['status' => (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), 'body' => $body, 'page' => $page];
	}
}

/**
 * Make an account for these tests.
 *
 * @param string         $name     Name after the common prefix.
 * @param array<int,int> $realms   Permissions.
 * @param string         $password Password.
 *
 * @return int
 */
function rest_api_page_user(string $name, array $realms, string $password) : int {
	db_execute_prepared("INSERT INTO user_auth
		(username, password, realm, full_name, must_change_password, password_change, enabled)
		VALUES (?, ?, 0, 'REST API pages', '', '', 'on')",
		['e2e-page-' . $name, password_hash($password, PASSWORD_DEFAULT)]);

	$user_id = rest_api_int(db_fetch_insert_id());

	foreach ($realms as $realm) {
		db_execute_prepared('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (?, ?)', [$realm, $user_id]);
	}

	return $user_id;
}

/**
 * Remove the accounts of these tests with everything they own and the plugin, by name, so
 * that what an interrupted run left goes as well.
 *
 * @return void
 */
function rest_api_page_leftovers_remove() : void {
	foreach (rest_api_rows(db_fetch_assoc("SELECT id FROM user_auth WHERE username IN ('e2e-page-admin', 'e2e-page-user')")) as $row) {
		foreach (['rest_api_keys', 'rest_api_usage', 'rest_api_user_limits', 'user_auth_realm', 'settings_user'] as $table) {
			db_execute_prepared("DELETE FROM $table WHERE user_id = ?", [$row['id']]);
		}

		db_execute_prepared('DELETE FROM user_auth WHERE id = ?', [$row['id']]);
	}

	db_execute("DELETE FROM plugin_config WHERE name = 'e2e-page-audit'");
}

beforeAll(function () : void {
	if (getenv('REST_API_E2E_BASE') === false) {
		return;
	}

	rest_api_page_leftovers_remove();

	$password = bin2hex(random_bytes(12));
	$base     = (string) preg_replace('#api/public/index\.php/v1$#', '', (string) getenv('REST_API_E2E_BASE'));

	// Console, graphs, data sources, devices, plugins and the three permissions of the API; the other account reads and has a profile
	$GLOBALS['rest_api_pages'] = [
		'admin_id' => rest_api_page_user('admin', [8, 3, 5, 7, 10, 14, 15, 101, 30, 31, 32], $password),
		'user_id'  => rest_api_page_user('user', [7, 20, 30], $password),
		'hidden'   => read_config_option('rest_api_builtin_hidden', true),
		'sizes'    => [read_config_option('rest_api_page_size_default', true), read_config_option('rest_api_page_size_max', true)],
	];

	$GLOBALS['rest_api_pages'] += [
		'admin' => new RestApiBrowser($base, 'e2e-page-admin', $password),
		'user'  => new RestApiBrowser($base, 'e2e-page-user', $password),
	];

	// a plugin whose table is missing, for the list of plugin resources
	if (empty(db_fetch_cell("SELECT COUNT(*) FROM plugin_config WHERE directory = 'audit'"))) {
		db_execute("INSERT INTO plugin_config (directory, name, status, version) VALUES ('audit', 'e2e-page-audit', 1, '1.0')");
	}

	// for the lists of keys and limits
	rest_api_key_create($GLOBALS['rest_api_pages']['admin_id'], 'e2e listed key', 30, 'devices', '', $GLOBALS['rest_api_pages']['admin_id']);
	db_execute_prepared("INSERT INTO rest_api_user_limits (user_id, rpm, burst, notes) VALUES (?, 5000, 100, 'e2e listed limit')", [$GLOBALS['rest_api_pages']['admin_id']]);

	// something for the lists: requests of both users, refused ones and one from an address
	foreach (['admin_id' => [40, 3, 2], 'user_id' => [900, 0, 30]] as $who => [$requests, $throttled, $errors]) {
		foreach ([0, 3, 40] as $minutes) {
			db_execute_prepared("REPLACE INTO rest_api_usage
				(ts_minute, key_id, user_id, resource, ip, requests, throttled, errors, bytes)
				VALUES (DATE_FORMAT(NOW() - INTERVAL ? MINUTE, '%Y-%m-%d %H:%i:00'), 999999, ?, 'devices', '192.0.2.9', ?, ?, ?, 123456)",
				[$minutes, $GLOBALS['rest_api_pages'][$who], $requests, $throttled, $errors]);
		}
	}
});

afterAll(function () : void {
	$pages = $GLOBALS['rest_api_pages'] ?? null;

	if ($pages === null) {
		return;
	}

	rest_api_page_leftovers_remove();
	set_config_option('rest_api_builtin_hidden', (string) $pages['hidden']);
	set_config_option('rest_api_page_size_default', (string) $pages['sizes'][0]);
	set_config_option('rest_api_page_size_max', (string) $pages['sizes'][1]);
});

describe('REST API pages', function () {
	beforeEach(function () : void {
		if (getenv('REST_API_E2E_BASE') === false) {
			$this->markTestSkipped('REST_API_E2E_BASE is not set');
		}

		foreach (['admin', 'user', 'admin_id', 'user_id'] as $name) {
			$this->$name = $GLOBALS['rest_api_pages'][$name];
		}
	});

	it('shows an administrator every tab', function (string $query, string $text, string $absent = '') {
		$answer = $this->admin->get('rest_api.php?' . str_replace('USER', (string) $this->user_id, $query));

		expect($answer['status'])->toBe(200);
		expect($answer['page']->query('//li[contains(@class, "subTab")]/a')->length)->toBeGreaterThanOrEqual(9);
		expect($answer['body'])->toContain($text);

		if ($absent !== '') {
			expect($answer['body'])->not->toContain($absent);
		}

		expect($answer['body'])->not->toMatch('/\b(Warning|Notice|Deprecated|Fatal error)<?\/?b?>?: /');
	})->with([
		'status'            => ['tab=status', 'Maintenance'],
		'usage'             => ['tab=usage&window=60', 'e2e-page-user'],
		'usage of one user' => ['tab=usage&window=1440&user_id=USER', '192.0.2.9'],
		'usage, bad window' => ['tab=usage&window=17', "<option value='15' selected>"],
		'limits'            => ['tab=limits', 'e2e listed limit'],
		'limit of one user' => ['tab=limits&user_id=USER', 'e2e-page-user'],
		'blocked users'     => ['tab=limits&blocked=on', "name='blocked'", 'e2e listed limit'],
		'keys'              => ['tab=keys&status=all&filter=', 'e2e listed key'],
		'keys, active'      => ['tab=keys&status=active&filter=e2e', 'e2e listed key'],
		'keys, revoked'     => ['tab=keys&status=revoked', "name='filter'", 'e2e listed key'],
		'resources'         => ['tab=resources', 'audit'],
		'hidden resources'  => ['tab=resources&publisher=api&status=unavailable&plugin=audit', 'audit'],
		'endpoints'         => ['tab=docs', '/devices'],
		'one group'         => ['tab=docs&tag=Devices', '/devices/{id}'],
		'graph export'      => ['tab=export', "name='template_id'"],
		'my keys'           => ['tab=mykeys', 'e2e listed key'],
		'columns'           => ['tab=columns&resource=/devices', "<option value='/devices' selected>"],
		'unknown tab'       => ['tab=nothing', 'Maintenance'],
	]);

	it('shows other users only their own keys and the documentation', function () {
		$answer = $this->user->get('rest_api.php?tab=keys');
		$tabs   = array_map(fn (DOMNode $a) : string => trim($a->textContent), iterator_to_array($answer['page']->query('//li[contains(@class, "subTab")]/a')));

		expect($tabs)->toBe(['Endpoints', 'Graph Export', 'My API Keys', 'Column Reference']);
		expect($answer['body'])->not->toContain('e2e-page-admin');

		foreach (['docs', 'export', 'mykeys', 'columns'] as $tab) {
			expect($this->user->get('rest_api.php?tab=' . $tab)['status'])->toBe(200);
		}

		foreach (['revoke_key', 'save_limit', 'card', 'ajax_users', 'run_maintenance'] as $action) {
			expect($this->user->post('rest_api.php', ['action' => $action, 'user_id' => $this->user_id])['status'])->toBe(403);
		}
	});

	it('answers the dashboards one card at a time', function () {
		foreach (['status' => ['config', 'keys', 'traffic', 'limits', 'resources', 'maintenance'], 'usage' => ['summary', 'peak', 'average', 'tokens', 'health', 'trend', 'users'], 'usage_user' => ['summary', 'trend']] as $dash => $cards) {
			foreach ($cards as $card) {
				$answer = $this->admin->get('rest_api.php?action=card&dash=' . $dash . '&card=' . $card . '&window=60' . ($dash === 'usage_user' ? '&user_id=' . $this->user_id : ''));

				expect($answer['status'])->toBe(200);
				expect(json_decode($answer['body'], true)['html'])->toContain('<');
			}
		}

		expect($this->admin->get('rest_api.php?action=card&dash=status&card=nothing')['status'])->toBe(404);
	});

	it('keeps the layout and refresh of a dashboard for the user', function () {
		$this->admin->get('rest_api.php?tab=mykeys');

		$post = fn (array $fields, bool $signed = true) : int => $this->admin->post('rest_api.php', $fields, $signed)['status'];

		expect($post(['action' => 'cards_refresh', 'dash' => 'usage', 'refresh' => '60']))->toBe(200);
		expect($post(['action' => 'cards_refresh', 'dash' => 'usage', 'refresh' => 'often']))->toBe(400);
		expect($post(['action' => 'cards_layout', 'dash' => 'other', 'layout' => json_encode(['order' => ['peak', 'summary']])]))->toBe(200);
		expect($post(['action' => 'cards_layout', 'dash' => 'usage', 'layout' => 'no JSON']))->toBe(400);

		// Cacti itself turns a request without the form token away
		expect($post(['action' => 'cards_refresh', 'dash' => 'usage', 'refresh' => '300'], false))->not->toBe(200);

		$saved = array_column(rest_api_rows(db_fetch_assoc_prepared("SELECT name, value FROM settings_user WHERE user_id = ? AND name LIKE 'rest_api%'", [$this->admin_id])), 'value', 'name');

		expect($saved)->toContain('60')->not->toContain('300');
		expect(implode('', $saved))->toContain('"order":["peak","summary"');
	});

	it('refuses a change without the form token or with GET', function () {
		$form = ['name' => 'e2e unsigned', 'days' => 30, 'scopes' => ['devices']];

		foreach (['create' => $form, 'save_limit' => ['user_id' => $this->user_id, 'rpm' => 1, 'burst' => 1]] as $action => $fields) {
			expect($this->admin->get('rest_api.php?' . http_build_query(['action' => $action] + $fields))['status'])->toBe(405);

			$this->admin->post('rest_api.php', ['action' => $action] + $fields, false);
		}

		expect(db_fetch_cell("SELECT COUNT(*) FROM rest_api_keys WHERE name = 'e2e unsigned'"))->toEqual(0);
		expect(db_fetch_cell_prepared('SELECT COUNT(*) FROM rest_api_user_limits WHERE user_id = ?', [$this->user_id]))->toEqual(0);
	});

	it('makes, shows once, renews and revokes a key', function () {
		$form = ['name' => 'e2e page key', 'days' => 30, 'scopes' => ['devices'], 'cidrs' => '192.0.2.0/24'];
		$own  = fn () : array => rest_api_rows(db_fetch_assoc_prepared('SELECT id, revoked, scopes, allowed_cidrs FROM rest_api_keys WHERE user_id = ? ORDER BY id', [$this->user_id]));

		// every refusal says why, and makes nothing
		foreach ([[['name' => ''], 'Give the key a name'], [['days' => 12345], 'Choose a valid lifetime'], [['scopes' => ['nothing']], 'Select the resources'], [['cidrs' => 'here'], 'Allowed Networks must be']] as [$with, $why]) {
			expect($this->user->submit('create', $with + $form))->toContain($why);
		}

		expect($own())->toBe([]);

		$page = $this->user->submit('create', $form);

		expect($page)->toMatch('/cacti_[0-9a-f]{8}_[\w-]{43}/');
		expect($this->user->get('rest_api.php?tab=mykeys')['body'])->not->toMatch('/cacti_[0-9a-f]{8}_[\w-]{43}/');
		expect($own())->toHaveCount(1);
		expect($own()[0])->toMatchArray(['revoked' => '', 'scopes' => 'devices', 'allowed_cidrs' => '192.0.2.0/24']);

		$id = $own()[0]['id'];

		// another user's key is not there
		expect($this->admin->submit('renew', ['id' => $id]))->toContain('That key does not exist');

		expect($this->user->submit('renew', ['id' => $id]))->toContain('A replacement key was issued');
		expect($this->user->submit('renew', ['id' => $id]))->toContain('could not be renewed');
		expect($own())->toHaveCount(2);
		expect($this->user->get('auth_profile.php?tab=rest_api')['body'])->toContain('e2e page key');

		expect($this->user->submit('revoke', ['id' => $own()[1]['id']]))->toContain('The key was revoked');
		expect($this->user->submit('revoke', ['id' => $own()[1]['id']]))->toContain('could not be revoked');
		expect($this->admin->submit('revoke_key', ['id' => $id]))->toContain('The key was revoked');
		expect(array_column($own(), 'revoked'))->toBe(['on', 'on']);
	});

	it('saves and removes the limits of a user', function () {
		$row  = fn () : array => rest_api_row(db_fetch_row_prepared('SELECT rpm, burst, blocked, notes FROM rest_api_user_limits WHERE user_id = ?', [$this->user_id]));
		$save = fn (array $with) : string => $this->admin->submit('save_limit', $with + ['user_id' => $this->user_id, 'rpm' => 33, 'burst' => 44, 'notes' => 'e2e <b>note</b>']);

		expect($save(['user_id' => 999999]))->toContain('Choose a user');
		expect($row())->toBe([]);

		$page = $save(['blocked' => 'on']);

		expect($page)->toContain('Limit saved')->toContain('e2e &lt;b&gt;note&lt;/b&gt;')->not->toContain('e2e <b>');
		expect(array_map('strval', $row()))->toBe(['rpm' => '33', 'burst' => '44', 'blocked' => 'on', 'notes' => 'e2e <b>note</b>']);

		expect($this->admin->submit('delete_limit', ['user_id' => $this->user_id]))->toContain('default limits');
		expect($row())->toBe([]);

		expect($this->admin->submit('save_page_size', ['page_size_default' => '900', 'page_size_max' => '100']))->toContain('Page sizes must be');
		expect($this->admin->submit('save_page_size', ['page_size_default' => '40', 'page_size_max' => '400']))->toContain('Row limits saved');
		expect(db_fetch_cell("SELECT value FROM settings WHERE name = 'rest_api_page_size_default'"))->toBe('40');
	});

	it('hides and publishes built-in plugin resources and runs the maintenance', function () {
		$path   = 'plugins/audit/' . array_key_first(rest_api_builtin_descriptor('audit')['resources']);
		$hidden = fn () : array => array_filter(explode(',', (string) db_fetch_cell("SELECT value FROM settings WHERE name = 'rest_api_builtin_hidden'")));

		expect($this->admin->submit('builtin_hide', ['path' => $path]))->toContain('Resource hidden from the API');
		expect($hidden())->toContain($path);
		expect($this->admin->submit('builtin_show', ['path' => $path]))->toContain('Resource published');
		expect($hidden())->not->toContain($path);

		$this->admin->submit('builtin_hide', ['path' => 'nothing']);

		expect($hidden())->not->toContain('nothing');
		expect($this->admin->submit('approve', ['plugin' => 'nothing', 'resource' => 'nothing', 'fingerprint' => 'x']))->toContain('Nothing was changed');
		expect($this->admin->submit('run_maintenance'))->toContain('Maintenance completed');
	});

	it('finds users by name and gives a user the document of their own API', function () {
		$found = json_decode($this->admin->get('rest_api.php?action=ajax_users&term=e2e-page-u')['body'], true);

		expect(json_encode($found))->toContain('e2e-page-user')->not->toContain('e2e-page-admin');

		$paths = fn (RestApiBrowser $who) : array => array_keys(json_decode($who->get('rest_api.php?action=spec')['body'], true)['paths']);

		expect($paths($this->admin))->toContain('/devices', '/keys');
		expect(count($paths($this->user)))->toBeLessThan(count($paths($this->admin)));
	});
});
