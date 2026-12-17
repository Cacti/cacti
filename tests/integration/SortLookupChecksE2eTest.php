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

declare(strict_types = 1);

/*
 * Live HTTP + file-backed SQLite end-to-end suite for sort column allowlist
 * enforcement and graph tree node access checks.
 *
 * Each test spawns an isolated `php -S` instance serving
 * tests/fixtures/integration/sort_lookup_checks_server.php backed by its own
 * temporary SQLite database and session directory, sends live HTTP GET requests
 * with a cookie jar, and verifies HTTP status/Location headers, safe SQL
 * execution, and rendered HTML DOM output end-to-end.
 */

function sort_lookup_e2e_free_port() : int {
	$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($sock === false) {
		throw new RuntimeException('Could not allocate free port: ' . $errstr);
	}

	$name = (string) stream_socket_get_name($sock, false);
	fclose($sock);

	$parts = explode(':', $name);

	return (int) end($parts);
}

function sort_lookup_e2e_seed_db(string $db_path) : void {
	$pdo = new PDO('sqlite:' . $db_path);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$pdo->exec("INSERT INTO settings (name, value) VALUES
		('log_destination', '0'),
		('selective_debug', ''),
		('selective_plugin_debug', ''),
		('num_rows_table', '30'),
		('auth_method', '1'),
		('default_has', '')");

	$pdo->exec('CREATE TABLE settings_user (user_id INTEGER NOT NULL, name TEXT NOT NULL, value TEXT, PRIMARY KEY (user_id, name))');
	$pdo->exec("INSERT INTO settings_user (user_id, name, value) VALUES
		(2, 'default_tree_id', '0'),
		(3, 'default_tree_id', '6')");

	$pdo->exec('CREATE TABLE version (cacti TEXT)');
	$pdo->exec("INSERT INTO version (cacti) VALUES ('1.3.0')");

	$pdo->exec('CREATE TABLE cdef (
		id INTEGER PRIMARY KEY,
		name TEXT NOT NULL,
		graphs INTEGER NOT NULL,
		templates INTEGER NOT NULL,
		hash TEXT NOT NULL
	)');
	$pdo->exec("INSERT INTO cdef (id, name, graphs, templates, hash) VALUES
		(1, 'Alpha CDEF', 2, 10, 'zzz_hash_1'),
		(2, 'Bravo CDEF', 9, 3, 'aaa_hash_2'),
		(3, 'Charlie CDEF', 5, 7, 'mmm_hash_3')");

	$pdo->exec('CREATE TABLE poller (
		id INTEGER PRIMARY KEY,
		name TEXT NOT NULL,
		hostname TEXT NOT NULL,
		status INTEGER NOT NULL,
		dbpass TEXT NOT NULL,
		dbsslkey TEXT NOT NULL
	)');
	$pdo->exec("INSERT INTO poller (id, name, hostname, status, dbpass, dbsslkey) VALUES
		(1, 'Alpha Poller', 'host-c.local', 2, 'z-secret', 'z-key'),
		(2, 'Bravo Poller', 'host-a.local', 1, 'a-secret', 'a-key'),
		(3, 'Charlie Poller', 'host-b.local', 3, 'm-secret', 'm-key')");

	$pdo->exec('CREATE TABLE user_auth (
		id INTEGER PRIMARY KEY,
		username TEXT NOT NULL,
		enabled TEXT NOT NULL,
		policy_graphs INTEGER NOT NULL,
		policy_trees INTEGER NOT NULL,
		policy_hosts INTEGER NOT NULL,
		policy_graph_templates INTEGER NOT NULL,
		graph_settings TEXT NOT NULL,
		show_tree TEXT NOT NULL DEFAULT "on"
	)');
	$pdo->exec("INSERT INTO user_auth (id, username, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates, graph_settings) VALUES
		(2, 'viewer', 'on', 1, 2, 1, 1, 'on'),
		(3, 'viewer_default_denied', 'on', 1, 2, 1, 1, 'on')");

	$pdo->exec('CREATE TABLE user_auth_perms (
		user_id INTEGER NOT NULL,
		item_id INTEGER NOT NULL,
		type INTEGER NOT NULL
	)');
	// User 2 and User 3 may view tree 5 only (type 2 = tree). Tree 6 is denied.
	$pdo->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (2, 5, 2), (3, 5, 2)');

	$pdo->exec('CREATE TABLE user_auth_group (
		id INTEGER PRIMARY KEY,
		name TEXT NOT NULL,
		description TEXT NOT NULL,
		policy_graphs INTEGER NOT NULL,
		policy_hosts INTEGER NOT NULL,
		policy_graph_templates INTEGER NOT NULL,
		policy_trees INTEGER NOT NULL,
		enabled TEXT NOT NULL,
		show_tree TEXT NOT NULL DEFAULT "on"
	)');
	// Distinct id vs name ordering so clamping unlisted 'id' to 'name' produces an observable row order difference.
	$pdo->exec("INSERT INTO user_auth_group (id, name, description, policy_graphs, policy_hosts, policy_graph_templates, policy_trees, enabled) VALUES
		(30, 'Alpha Group', 'Zebra description', 1, 1, 1, 2, 'on'),
		(10, 'Bravo Group', 'Middle description', 2, 1, 1, 2, ''),
		(20, 'Charlie Group', 'Aardvark description', 1, 2, 1, 2, 'on')");

	$pdo->exec('CREATE TABLE user_auth_group_members (
		group_id INTEGER NOT NULL,
		user_id INTEGER NOT NULL
	)');
	// Alpha (30) has 1 member, Bravo (10) has 3 members, Charlie (20) has 2 members.
	// Deliberately exclude users 2 and 3 so their tree permissions come solely from user_auth_perms.
	$pdo->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES
		(30, 101),
		(10, 101), (10, 102), (10, 103),
		(20, 101), (20, 102)');

	$pdo->exec('CREATE TABLE user_auth_group_perms (
		group_id INTEGER NOT NULL,
		item_id INTEGER NOT NULL,
		type INTEGER NOT NULL
	)');

	$pdo->exec('CREATE TABLE user_auth_realm (
		realm_id INTEGER NOT NULL,
		user_id INTEGER NOT NULL
	)');
	$pdo->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (1, 2), (28, 2)');

	$pdo->exec('CREATE TABLE user_auth_group_realm (
		group_id INTEGER NOT NULL,
		realm_id INTEGER NOT NULL
	)');

	$pdo->exec('CREATE TABLE user_auth_row_cache (
		user_id INTEGER NOT NULL,
		class TEXT NOT NULL,
		hash TEXT NOT NULL,
		total_rows INTEGER NOT NULL,
		time TEXT NOT NULL,
		PRIMARY KEY (user_id, class, hash)
	)');

	$pdo->exec('CREATE TABLE graph_tree (
		id INTEGER PRIMARY KEY,
		enabled TEXT NOT NULL,
		locked INTEGER NOT NULL DEFAULT 0,
		locked_date TEXT NOT NULL DEFAULT "",
		name TEXT NOT NULL,
		sort_type INTEGER NOT NULL DEFAULT 1,
		sequence INTEGER NOT NULL DEFAULT 1
	)');
	$pdo->exec("INSERT INTO graph_tree (id, enabled, name, sequence) VALUES
		(5, 'on', 'Allowed Tree', 1),
		(6, 'on', 'Restricted Secret Tree', 2)");

	$pdo->exec('CREATE TABLE graph_tree_items (
		id INTEGER PRIMARY KEY,
		parent INTEGER NOT NULL,
		position INTEGER NOT NULL,
		graph_tree_id INTEGER NOT NULL,
		local_graph_id INTEGER NOT NULL,
		title TEXT NOT NULL,
		host_id INTEGER NOT NULL,
		host_grouping_type INTEGER NOT NULL,
		sort_children_type INTEGER NOT NULL,
		site_id INTEGER NOT NULL
	)');
	// Tree 5 has branch 70 (and child branch 72 with graph 1003) so both root and branch are non-empty.
	// Tree 6 has branch 77 with graph 1002 and must never be exposed to users 2 or 3.
	$pdo->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, local_graph_id, title, host_id, host_grouping_type, sort_children_type, site_id) VALUES
		(70, 0, 1, 5, 0, 'Allowed Branch', 0, 1, 1, 0),
		(71, 70, 1, 5, 1001, '', 0, 1, 1, 0),
		(72, 70, 2, 5, 0, 'Allowed Sub-Branch', 0, 1, 1, 0),
		(73, 72, 1, 5, 1003, '', 0, 1, 1, 0),
		(77, 0, 1, 6, 0, 'Secret Branch', 0, 1, 1, 0),
		(78, 77, 1, 6, 1002, '', 0, 1, 1, 0)");

	$pdo->exec('CREATE TABLE host (
		id INTEGER PRIMARY KEY,
		description TEXT NOT NULL,
		hostname TEXT NOT NULL,
		disabled TEXT NOT NULL DEFAULT "",
		status INTEGER NOT NULL DEFAULT 3,
		site_id INTEGER NOT NULL DEFAULT 0
	)');

	$pdo->exec('CREATE TABLE sites (
		id INTEGER PRIMARY KEY,
		name TEXT NOT NULL
	)');
}

/**
 * @return array{proc: resource, port: int, pipes: array<int, resource>, tmpdir: string, cookie_jar: string}
 */
function sort_lookup_e2e_start_server() : array {
	$tmpdir      = sys_get_temp_dir() . '/cacti-sort-e2e-' . bin2hex(random_bytes(8));
	$session_dir = $tmpdir . '/sessions';
	$db_path     = $tmpdir . '/cacti.sqlite';
	$cookie_jar  = $tmpdir . '/cookies.txt';

	if (!mkdir($session_dir, 0700, true)) {
		throw new RuntimeException('Could not create temporary test directory');
	}

	sort_lookup_e2e_seed_db($db_path);

	$port    = sort_lookup_e2e_free_port();
	$docroot = realpath(dirname(__DIR__) . '/fixtures/integration');
	$router  = $docroot . '/sort_lookup_checks_server.php';
	$php_bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
	$null    = defined('PHP_OS_FAMILY') && PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

	$cmd = [$php_bin, '-S', '127.0.0.1:' . $port, '-t', (string) $docroot, $router];

	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['file', $null, 'a'],
		2 => ['file', $null, 'a'],
	];

	$env                                = $_ENV;
	$env['CACTI_TEST_BOOTSTRAP']        = '1';
	$env['SORT_LOOKUP_E2E_DB']          = $db_path;
	$env['SORT_LOOKUP_E2E_SESSION_DIR'] = $session_dir;

	$proc = proc_open($cmd, $descriptors, $pipes, (string) $docroot, $env);

	if (!is_resource($proc)) {
		throw new RuntimeException('proc_open failed for php -S');
	}

	$deadline = microtime(true) + 3.0;
	$ready    = false;

	set_error_handler(static function () : bool {
		return true;
	});

	try {
		while (microtime(true) < $deadline) {
			$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);

			if ($probe !== false) {
				fclose($probe);
				$ready = true;

				break;
			}
			usleep(50000);
		}
	} finally {
		restore_error_handler();
	}

	if (!$ready) {
		proc_terminate($proc, 9);
		proc_close($proc);

		throw new RuntimeException('php -S failed to start on port ' . $port);
	}

	return [
		'proc'       => $proc,
		'port'       => $port,
		'pipes'      => $pipes,
		'tmpdir'     => $tmpdir,
		'cookie_jar' => $cookie_jar,
	];
}

/**
 * @param array{proc: resource, port: int, pipes: array<int, resource>, tmpdir: string, cookie_jar: string} $server
 */
function sort_lookup_e2e_stop_server(array $server) : void {
	if (is_resource($server['proc'])) {
		proc_terminate($server['proc'], 15);

		foreach ($server['pipes'] as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}

		proc_close($server['proc']);
	}

	$tmpdir = $server['tmpdir'];

	if (is_dir($tmpdir)) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($tmpdir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($iterator as $item) {
			if ($item->isDir()) {
				@rmdir($item->getPathname());
			} else {
				@unlink($item->getPathname());
			}
		}

		@rmdir($tmpdir);
	}
}

/**
 * @param array{proc: resource, port: int, pipes: array<int, resource>, tmpdir: string, cookie_jar: string} $server
 *
 * @return array{status: int, headers: array<string, array<int, string>>, body: string}
 */
function sort_lookup_e2e_get(array $server, string $path_and_query) : array {
	$url = 'http://127.0.0.1:' . $server['port'] . $path_and_query;
	$ch  = curl_init($url);

	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	curl_setopt($ch, CURLOPT_TIMEOUT, 5);
	curl_setopt($ch, CURLOPT_COOKIEJAR, $server['cookie_jar']);
	curl_setopt($ch, CURLOPT_COOKIEFILE, $server['cookie_jar']);

	$raw = curl_exec($ch);

	if ($raw === false) {
		throw new RuntimeException('HTTP GET failed for ' . $url . ': ' . curl_error($ch));
	}

	$status      = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$header_size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

	$body    = substr($raw, $header_size);
	$headers = [];

	foreach (preg_split('/\r?\n/', trim(substr($raw, 0, $header_size))) as $line) {
		if ($line === '' || str_starts_with($line, 'HTTP/')) {
			continue;
		}

		$pos = strpos($line, ':');

		if ($pos === false) {
			continue;
		}

		$name             = strtolower(trim(substr($line, 0, $pos)));
		$headers[$name][] = trim(substr($line, $pos + 1));
	}

	return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

/**
 * @return array<int, string>
 */
function sort_lookup_e2e_dom_texts(string $html, string $xpath_query) : array {
	$dom = new DOMDocument();
	libxml_use_internal_errors(true);
	$dom->loadHTML($html);
	libxml_clear_errors();

	$xpath  = new DOMXPath($dom);
	$nodes  = $xpath->query($xpath_query);
	$values = [];

	if ($nodes !== false) {
		foreach ($nodes as $node) {
			$values[] = trim($node->textContent);
		}
	}

	return $values;
}

test('live HTTP CDEF table sorts on listed columns and rejects unlisted, unsortable, and SQLi parameters across requests', function () : void {
	$server = sort_lookup_e2e_start_server();

	try {
		// 1. First view: no registered columns yet, falls back to default name ASC and registers sortable header columns.
		$first = sort_lookup_e2e_get($server, '/cdef.php');
		expect($first['status'])->toBe(200)
			->and($first['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `name` ASC')
			->and(sort_lookup_e2e_dom_texts($first['body'], "//tr[@class='cdef-row']/td[@class='col-name']"))
			->toBe(['Alpha CDEF', 'Bravo CDEF', 'Charlie CDEF'])
			->and(sort_lookup_e2e_dom_texts($first['body'], "//div[@class='sortinfo']/@sort-column"))
			->toBe(['name', 'graphs', 'templates']);

		// 2. Valid listed column with add=reset sorts rows by graphs DESC in SQLite.
		$by_graphs = sort_lookup_e2e_get($server, '/cdef.php?sort_column=graphs&sort_direction=DESC&add=reset');
		expect($by_graphs['status'])->toBe(200)
			->and($by_graphs['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `graphs` DESC')
			->and(sort_lookup_e2e_dom_texts($by_graphs['body'], "//tr[@class='cdef-row']/td[@class='col-name']"))
			->toBe(['Bravo CDEF', 'Charlie CDEF', 'Alpha CDEF']);

		// 3. Valid multi-column sort adds templates DESC after graphs DESC.
		$multi = sort_lookup_e2e_get($server, '/cdef.php?sort_column=templates&sort_direction=DESC');
		expect($multi['status'])->toBe(200)
			->and($multi['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `graphs` DESC, `templates` DESC');

		// 4. Removing primary sort column keeps the remaining valid column via update_order_string(true).
		$removed = sort_lookup_e2e_get($server, '/cdef.php?remove_col=graphs');
		expect($removed['status'])->toBe(200)
			->and($removed['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY templates DESC')
			->and(sort_lookup_e2e_dom_texts($removed['body'], "//tr[@class='cdef-row']/td[@class='col-name']"))
			->toBe(['Alpha CDEF', 'Charlie CDEF', 'Bravo CDEF']);

		// 5. Unlisted real database column (hash) is refused and falls back to default name ASC.
		$unlisted = sort_lookup_e2e_get($server, '/cdef.php?sort_column=hash&sort_direction=ASC&add=reset');
		expect($unlisted['status'])->toBe(200)
			->and($unlisted['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `name` ASC')
			->and(sort_lookup_e2e_dom_texts($unlisted['body'], "//tr[@class='cdef-row']/td[@class='col-name']"))
			->toBe(['Alpha CDEF', 'Bravo CDEF', 'Charlie CDEF']);

		// 6. Unsortable header column (nosort) is refused and falls back to default name ASC.
		$nosort = sort_lookup_e2e_get($server, '/cdef.php?sort_column=nosort&sort_direction=DESC&add=reset');
		expect($nosort['status'])->toBe(200)
			->and($nosort['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `name` ASC');

		// 7. Malicious SQL injection payload in sort_column and sort_direction executes safely with default order.
		$sqli = sort_lookup_e2e_get($server, '/cdef.php?sort_column=' . rawurlencode('name; DROP TABLE cdef--') . '&sort_direction=' . rawurlencode('DESC; SELECT 1') . '&add=reset');
		expect($sqli['status'])->toBe(200)
			->and($sqli['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `name` ASC')
			->and(sort_lookup_e2e_dom_texts($sqli['body'], "//tr[@class='cdef-row']/td[@class='col-name']"))
			->toBe(['Alpha CDEF', 'Bravo CDEF', 'Charlie CDEF']);

		// 8. Legacy pre-fix stale session sort containing unlisted 'hash' is stripped by update_order_string().
		$seed_stale = sort_lookup_e2e_get($server, '/session_seed.php?mode=stale_cdef');
		expect($seed_stale['status'])->toBe(200);

		$after_stale = sort_lookup_e2e_get($server, '/cdef.php');
		expect($after_stale['status'])->toBe(200)
			->and($after_stale['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `templates` DESC, `name` ASC')
			->and(sort_lookup_e2e_dom_texts($after_stale['body'], "//tr[@class='cdef-row']/td[@class='col-name']"))
			->toBe(['Alpha CDEF', 'Charlie CDEF', 'Bravo CDEF']);

		// 9. get_order_string() also drops a tainted stored sort on read even without validate_store_request_vars().
		expect(sort_lookup_e2e_get($server, '/session_seed.php?mode=stale_cdef')['status'])->toBe(200);

		$direct_read = sort_lookup_e2e_get($server, '/cdef.php?skip_validate=1&sort_column=graphs&sort_direction=DESC');
		expect($direct_read['status'])->toBe(200)
			->and($direct_read['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `graphs` DESC')
			->and(sort_lookup_e2e_dom_texts($direct_read['body'], "//tr[@class='cdef-row']/td[@class='col-name']"))
			->toBe(['Bravo CDEF', 'Charlie CDEF', 'Alpha CDEF']);
		// 10. Orphan stored sort_string without sort_data is dropped and produces no ORDER BY when no allowlist exists.
		expect(sort_lookup_e2e_get($server, '/session_seed.php?mode=orphan_cdef')['status'])->toBe(200);

		$orphan_read = sort_lookup_e2e_get($server, '/cdef.php?skip_validate=1&sort_column=hash&sort_direction=DESC');
		expect($orphan_read['status'])->toBe(200)
			->and($orphan_read['headers']['x-cacti-order-by'][0] ?? '')->toBe('');
	} finally {
		sort_lookup_e2e_stop_server($server);
	}
});

test('live HTTP pollers table using html_header_sort blocks credential-named columns and cross-script allowlists', function () : void {
	$server = sort_lookup_e2e_start_server();

	try {
		// Columns registered for /cdef.php must not allow sorting on /pollers.php.
		expect(sort_lookup_e2e_get($server, '/session_seed.php?mode=cross_script_cdef')['status'])->toBe(200);

		$initial = sort_lookup_e2e_get($server, '/pollers.php?sort_column=dbpass&include_credential_header=1');
		expect($initial['status'])->toBe(200)
			->and($initial['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `name` ASC')
			->and(sort_lookup_e2e_dom_texts($initial['body'], "//tr[@class='poller-row']/td[@class='col-name']"))
			->toBe(['Alpha Poller', 'Bravo Poller', 'Charlie Poller']);

		// Even after the header listed dbpass, validate_sort_column() refuses credential-named columns.
		$credential = sort_lookup_e2e_get($server, '/pollers.php?sort_column=dbpass&sort_direction=ASC&add=reset');
		expect($credential['status'])->toBe(200)
			->and($credential['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `name` ASC')
			->and(sort_lookup_e2e_dom_texts($credential['body'], "//tr[@class='poller-row']/td[@class='col-name']"))
			->toBe(['Alpha Poller', 'Bravo Poller', 'Charlie Poller']);

		$sslkey = sort_lookup_e2e_get($server, '/pollers.php?sort_column=dbsslkey&sort_direction=ASC&add=reset');
		expect($sslkey['status'])->toBe(200)
			->and($sslkey['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `name` ASC');

		// Valid listed hostname column sorts the live SQLite rows by hostname ASC.
		$by_host = sort_lookup_e2e_get($server, '/pollers.php?sort_column=hostname&sort_direction=ASC&add=reset');
		expect($by_host['status'])->toBe(200)
			->and($by_host['headers']['x-cacti-order-by'][0] ?? '')->toBe('ORDER BY `hostname` ASC')
			->and(sort_lookup_e2e_dom_texts($by_host['body'], "//tr[@class='poller-row']/td[@class='col-name']"))
			->toBe(['Bravo Poller', 'Charlie Poller', 'Alpha Poller']);
	} finally {
		sort_lookup_e2e_stop_server($server);
	}
});

test('live HTTP user_group_admin enforces displayed-column allowlist via cacti_validate_sort_column and renders SQLite rows', function () : void {
	$server = sort_lookup_e2e_start_server();

	try {
		// Default initial render sorts by name ASC and draws the 7 sortable columns.
		$default = sort_lookup_e2e_get($server, '/user_group_admin.php');
		expect($default['status'])->toBe(200)
			->and(sort_lookup_e2e_dom_texts($default['body'], "//tr[starts-with(@id, 'line')]/td[1]"))
			->toBe(['Alpha Group', 'Bravo Group', 'Charlie Group'])
			->and(sort_lookup_e2e_dom_texts($default['body'], "//div[@class='sortinfo']/@sort-column"))
			->toBe(['name', 'members', 'description', 'policy_graphs', 'policy_hosts', 'policy_graph_templates', 'enabled']);

		// Sorting by members DESC orders Bravo (3), Charlie (2), Alpha (1).
		$by_members = sort_lookup_e2e_get($server, '/user_group_admin.php?sort_column=members&sort_direction=DESC');
		expect($by_members['status'])->toBe(200)
			->and(sort_lookup_e2e_dom_texts($by_members['body'], "//tr[starts-with(@id, 'line')]/td[1]"))
			->toBe(['Bravo Group', 'Charlie Group', 'Alpha Group']);

		// Sorting by description ASC orders Charlie (Aardvark), Bravo (Middle), Alpha (Zebra).
		$by_desc = sort_lookup_e2e_get($server, '/user_group_admin.php?sort_column=description&sort_direction=ASC');
		expect($by_desc['status'])->toBe(200)
			->and(sort_lookup_e2e_dom_texts($by_desc['body'], "//tr[starts-with(@id, 'line')]/td[1]"))
			->toBe(['Charlie Group', 'Bravo Group', 'Alpha Group']);

		// Even if 'id' appears in the script session allowlist, user_group() clamps to displayed columns via cacti_validate_sort_column().
		expect(sort_lookup_e2e_get($server, '/session_seed.php?mode=user_group_extra_column')['status'])->toBe(200);

		$by_id = sort_lookup_e2e_get($server, '/user_group_admin.php?sort_column=id&sort_direction=DESC');
		expect($by_id['status'])->toBe(200)
			->and(sort_lookup_e2e_dom_texts($by_id['body'], "//tr[starts-with(@id, 'line')]/td[1]"))
			->toBe(['Charlie Group', 'Bravo Group', 'Alpha Group']);

		// Malicious SQL injection payload in sort_column falls back safely to name ASC and preserves the SQLite table.
		$sqli = sort_lookup_e2e_get($server, '/user_group_admin.php?sort_column=' . rawurlencode('(SELECT 1); DROP TABLE user_auth_group--') . '&sort_direction=DESC');
		expect($sqli['status'])->toBe(200)
			->and(sort_lookup_e2e_dom_texts($sqli['body'], "//tr[starts-with(@id, 'line')]/td[1]"))
			->toBe(['Alpha Group', 'Bravo Group', 'Charlie Group']);
	} finally {
		sort_lookup_e2e_stop_server($server);
	}
});

test('live HTTP graph_view tree node requests allow permitted trees and redirect denied tree lookups before rendering', function () : void {
	$server = sort_lookup_e2e_start_server();

	try {
		// Allowed tree root returns 200 with Allowed Tree DOM and no redirect.
		$root_allowed = sort_lookup_e2e_get($server, '/graph_view.php?tree_id=0&id=tree_anchor-5');
		expect($root_allowed['status'])->toBe(200)
			->and($root_allowed['headers'])->not->toHaveKey('location')
			->and($root_allowed['body'])->toContain('Allowed Tree')
			->and($root_allowed['body'])->toContain('Allowed Branch')
			->and($root_allowed['body'])->not->toContain('Restricted Secret Tree');

		// Allowed branch under tree 5 returns 200 and renders its child sub-branch from SQLite.
		$branch_allowed = sort_lookup_e2e_get($server, '/graph_view.php?tree_id=5&id=tbranch-70');
		expect($branch_allowed['status'])->toBe(200)
			->and($branch_allowed['headers'])->not->toHaveKey('location')
			->and($branch_allowed['body'])->toContain('Allowed Sub-Branch')
			->and($branch_allowed['body'])->not->toContain('Secret Branch');

		// Denied tree root redirects to permission_denied.php without leaking the tree name.
		$root_denied = sort_lookup_e2e_get($server, '/graph_view.php?tree_id=0&id=tree_anchor-6');
		expect($root_denied['status'])->toBe(302)
			->and($root_denied['headers']['location'][0] ?? '')->toBe('permission_denied.php')
			->and($root_denied['body'])->toBe('');

		// Spoofed tree_id=5 with branch tbranch-77 (owned by tree 6 in SQLite) resolves tree 6 and redirects.
		$branch_spoofed = sort_lookup_e2e_get($server, '/graph_view.php?tree_id=5&id=tbranch-77');
		expect($branch_spoofed['status'])->toBe(302)
			->and($branch_spoofed['headers']['location'][0] ?? '')->toBe('permission_denied.php')
			->and($branch_spoofed['body'])->toBe('');

		// Lookup without tree_id for denied branch tbranch-77 redirects.
		$branch_lookup_denied = sort_lookup_e2e_get($server, '/graph_view.php?tree_id=0&id=tbranch-77');
		expect($branch_lookup_denied['status'])->toBe(302)
			->and($branch_lookup_denied['headers']['location'][0] ?? '')->toBe('permission_denied.php')
			->and($branch_lookup_denied['body'])->toBe('');

		// User 3 has default_tree_id=6 (denied) in settings_user; root '#' request redirects.
		$default_denied = sort_lookup_e2e_get($server, '/graph_view.php?id=' . rawurlencode('#') . '&as_user=3');
		expect($default_denied['status'])->toBe(302)
			->and($default_denied['headers']['location'][0] ?? '')->toBe('permission_denied.php')
			->and($default_denied['body'])->toBe('');

		// User 2 has default_tree_id=0; tree list returns only Allowed Tree and never Restricted Secret Tree.
		$tree_list = sort_lookup_e2e_get($server, '/graph_view.php?id=' . rawurlencode('#') . '&as_user=2');
		expect($tree_list['status'])->toBe(200)
			->and($tree_list['headers'])->not->toHaveKey('location')
			->and($tree_list['body'])->toContain('Allowed Tree')
			->and($tree_list['body'])->not->toContain('Restricted Secret Tree');
	} finally {
		sort_lookup_e2e_stop_server($server);
	}
});
