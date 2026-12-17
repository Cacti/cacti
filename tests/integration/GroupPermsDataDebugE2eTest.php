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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/lib/auth.php';
require_once dirname(__DIR__, 2) . '/lib/dsdebug.php';

/*
 * SQLite integration and live HTTP E2E coverage for #8943:
 * - User group Graph Perms SQL across all 4 graph auth methods
 *   (get_policy_join_select, get_policy_where, get_permission_string in lib/auth.php)
 * - Data Source Troubleshooter rendering (debug_view in data_debug.php)
 * - Data Source Troubleshooter completion transition (dsdebug_poller_bottom,
 *   dsdebug_format_value, dsdebug_repair_status in lib/dsdebug.php)
 */

if (!class_exists('GroupPermsDataDebugFilePDO')) {
	final class GroupPermsDataDebugFilePDO extends FakeMySQLPDO {
		public function __construct(string $dsn) {
			PDO::__construct($dsn);
			$this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
			$this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		}
	}
}

function group_perms_data_debug_seed_sqlite(PDO $pdo) : void {
	$pdo->exec('CREATE TABLE IF NOT EXISTS data_debug (id INTEGER PRIMARY KEY, started INTEGER, done INTEGER, user INTEGER, datasource INTEGER, info TEXT, issue TEXT)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS data_template_data (local_data_id INTEGER PRIMARY KEY, name_cache TEXT, data_source_path TEXT, active TEXT, rrd_step INTEGER)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS graph_templates_graph (local_graph_id INTEGER, graph_template_id INTEGER, title_cache TEXT, width INTEGER, height INTEGER)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER, snmp_index TEXT, snmp_query_id INTEGER)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS graph_templates (id INTEGER, name TEXT)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS host (id INTEGER, description TEXT, disabled TEXT, deleted TEXT)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$pdo->exec('CREATE TABLE IF NOT EXISTS user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');

	// Enabled group 3 (default deny across graph/device/template) and disabled group 4.
	$pdo->exec("INSERT INTO user_auth_group VALUES (3, 'Operators', 'on', 2, 2, 2), (4, 'Disabled Ops', '', 2, 2, 2)");
	$pdo->exec("INSERT INTO host VALUES (1, 'router-a', '', ''), (2, 'router-b', '', '')");
	$pdo->exec("INSERT INTO graph_templates VALUES (5, 'Traffic'), (6, 'CPU')");

	// Five graphs exercising every combination of graph, host, and template grants:
	// 10: direct graph perm only (host 2, template 6)
	// 11: host perm only (host 1, template 6)
	// 12: template perm only (host 2, template 5)
	// 13: host + template perm (host 1, template 5)
	// 14: no perm (host 2, template 6)
	$pdo->exec("INSERT INTO graph_local VALUES
		(10, 2, 6, '', 0),
		(11, 1, 6, '', 0),
		(12, 2, 5, '', 0),
		(13, 1, 5, '', 0),
		(14, 2, 6, '', 0)");
	$pdo->exec("INSERT INTO graph_templates_graph VALUES
		(10, 6, 'graph-10-direct', 500, 120),
		(11, 6, 'graph-11-host', 500, 120),
		(12, 5, 'graph-12-template', 500, 120),
		(13, 5, 'graph-13-both', 500, 120),
		(14, 6, 'graph-14-none', 500, 120)");

	// Group 3 permits graph 10 (type 1), host 1 (type 3), template 5 (type 4).
	// Disabled group 4 has a stale graph 10 row that must never grant access.
	$pdo->exec('INSERT INTO user_auth_group_perms VALUES (3, 10, 1), (3, 1, 3), (3, 5, 4), (4, 10, 1)');
	$pdo->exec('INSERT INTO user_auth_perms VALUES (7, 14, 1)');

	$stmtDtd = $pdo->prepare('INSERT INTO data_template_data (local_data_id, name_cache, data_source_path, active, rrd_step) VALUES (?, ?, ?, ?, ?)');
	$stmtDtd->execute([12, 'Router <b>&amp; Traffic', '<path_rra>/router_traffic_in_12.rrd', 'on', 300]);
	$stmtDtd->execute([13, 'Router - Long', '<path_rra>/router_traffic_in_13.rrd', 'on', 300]);
	$stmtDtd->execute([14, 'Router - Live Transition', '<path_rra>/router_traffic_in_14.rrd', 'on', 300]);

	$stmtDbg = $pdo->prepare('INSERT INTO data_debug (id, started, done, user, datasource, info, issue) VALUES (?, ?, ?, ?, ?, ?, ?)');
	$stmtDbg->execute([
		12,
		time(),
		1,
		1,
		12,
		serialize([
			'last_result' => ['traffic_in' => '10', 'traffic_out' => '<b>&20'],
			'rrd_exists'  => '1',
			'active'      => 'on',
			'rrd_match'   => 1,
		]),
		'',
	]);
	$stmtDbg->execute([
		13,
		time(),
		0,
		1,
		13,
		serialize([
			'last_result' => ['in' => str_repeat('a', 94) . '&bc'],
		]),
		null,
	]);
	// Newly created / re-run check: data_debug.php initializes rrd_match to '' while done = 0.
	$stmtDbg->execute([
		14,
		time(),
		0,
		1,
		14,
		serialize([
			'rrd_folder_writable' => '',
			'rrd_writable'        => '',
			'rrd_exists'          => '',
			'active'              => '',
			'owner'               => '',
			'runas_website'       => 'www-data',
			'runas_poller'        => '',
			'last_result'         => ['traffic_in' => '42', 'traffic_out' => '84'],
			'valid_data'          => '',
			'rra_timestamp'       => 1000,
			'rra_timestamp2'      => '',
			'convert_name'        => '',
			'rrd_match'           => '',
		]),
		null,
	]);
}

function group_perms_data_debug_start_server(string $dbPath, string $rraDir) : array {
	$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

	if ($sock === false) {
		throw new RuntimeException('Could not allocate loopback port: ' . $errstr);
	}

	$address = (string) stream_socket_get_name($sock, false);
	fclose($sock);

	$router = dirname(__DIR__) . '/fixtures/integration/data_debug_group_perms_router.php';
	$phpBin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
	$null   = defined('PHP_OS_FAMILY') && PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

	$env                        = $_ENV;
	$env['CACTI_E2E_SQLITE_DB'] = $dbPath;
	$env['CACTI_E2E_RRA_PATH']  = $rraDir;

	$pipes = [];
	$proc  = proc_open(
		[$phpBin, '-d', 'display_errors=0', '-S', $address, $router],
		[
			0 => ['file', $null, 'r'],
			1 => ['file', $null, 'w'],
			2 => ['file', $null, 'w'],
		],
		$pipes,
		dirname($router),
		$env
	);

	if (!is_resource($proc)) {
		throw new RuntimeException('Failed to start built-in PHP HTTP server');
	}

	$deadline = microtime(true) + 5.0;
	$ready    = false;

	set_error_handler(static function () {
		return true;
	});

	try {
		while (microtime(true) < $deadline) {
			$probe = stream_socket_client('tcp://' . $address, $errno, $errstr, 0.2);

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

		throw new RuntimeException('Built-in PHP HTTP server did not become ready on ' . $address);
	}

	return ['proc' => $proc, 'address' => $address];
}

function group_perms_data_debug_stop_server(?array $server) : void {
	if (!is_array($server) || empty($server['proc']) || !is_resource($server['proc'])) {
		return;
	}

	proc_terminate($server['proc'], 15);
	proc_close($server['proc']);
}

function group_perms_data_debug_http_request(string $address, string $target, string $method = 'GET') : array {
	$socket = stream_socket_client('tcp://' . $address, $errno, $errstr, 10);

	if ($socket === false) {
		throw new RuntimeException('Loopback HTTP request failed: ' . $errstr . ' (' . $errno . ')');
	}

	$request = $method . ' ' . $target . " HTTP/1.1\r\n"
		. "Host: 127.0.0.1\r\n"
		. "Content-Length: 0\r\n"
		. "Connection: close\r\n\r\n";

	fwrite($socket, $request);
	$raw = (string) stream_get_contents($socket);
	fclose($socket);

	$parts       = explode("\r\n\r\n", $raw, 2);
	$headerBlock = $parts[0];
	$body        = $parts[1] ?? '';
	$status      = 0;

	if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerBlock, $matches)) {
		$status = (int) $matches[1];
	}

	return ['status' => $status, 'body' => $body];
}

function group_perms_data_debug_extract_graph_ids(string $html) : array {
	preg_match_all("/data-graph-id='(\d+)'/", $html, $matches);

	return array_map('intval', $matches[1]);
}

beforeEach(function () {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	$this->priorDbGlobals = [
		'database_hostname' => $database_hostname ?? null,
		'database_port'     => $database_port ?? null,
		'database_default'  => $database_default ?? null,
		'database_sessions' => $database_sessions ?? [],
	];
});

afterEach(function () {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	$prior             = $this->priorDbGlobals;
	$database_hostname = $prior['database_hostname'];
	$database_port     = $prior['database_port'];
	$database_default  = $prior['database_default'];
	$database_sessions = $prior['database_sessions'];
});

test('SQLite integration exercises lib/auth.php group policy SQL across all 4 auth methods and lib/dsdebug.php formatting', function () {
	global $database_hostname, $database_port, $database_default, $database_sessions;

	$pdo = new FakeMySQLPDO();
	group_perms_data_debug_seed_sqlite($pdo);

	$database_hostname = 'group-perms-sqlite-host';
	$database_port     = 3306;
	$database_default  = 'group_perms_sqlite_db';

	$database_sessions["$database_hostname:$database_port:$database_default"] = $pdo;

	$disabledPolicies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates
		FROM user_auth_group AS uag
		WHERE uag.enabled = 'on'
		AND uag.id = ?",
		[4]);

	expect($disabledPolicies)->toBe([]);

	$disabledDetails = get_policy_join_select($disabledPolicies);
	expect($disabledDetails['sql_select'])->toBe('NULL AS graph1')
		->and($disabledDetails['sql_join'])->toBe('');

	$allRows = db_fetch_assoc("SELECT gtg.local_graph_id, h.description,
		h.disabled, h.deleted, gt.name AS template_name,
		gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, {$disabledDetails['sql_select']}
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl ON gl.id = gtg.local_graph_id
		LEFT JOIN graph_templates AS gt ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h ON h.id = gl.host_id
		{$disabledDetails['sql_join']}
		WHERE (gtg.local_graph_id > 0)
		ORDER BY gtg.title_cache");

	expect(array_map('intval', array_column($allRows, 'local_graph_id')))->toBe([10, 11, 12, 13, 14])
		->and($allRows[0]['graph1'])->toBeNull();

	$enabledPolicies = db_fetch_assoc_prepared("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates
		FROM user_auth_group AS uag
		WHERE uag.enabled = 'on'
		AND uag.id = ?",
		[3]);

	$expectedByMethod = [
		1 => [10, 11, 12, 13],
		2 => [10, 13],
		3 => [10, 11, 13],
		4 => [10, 12, 13],
	];

	foreach ($expectedByMethod as $method => $expectedIds) {
		$disabledWhere = get_policy_where($method, $disabledPolicies, 'WHERE (gtg.local_graph_id > 0)');
		$disabledRows  = db_fetch_assoc("SELECT gtg.local_graph_id, {$disabledDetails['sql_select']}
			FROM graph_templates_graph AS gtg
			INNER JOIN graph_local AS gl ON gl.id = gtg.local_graph_id
			LEFT JOIN host AS h ON h.id = gl.host_id
			{$disabledDetails['sql_join']}
			$disabledWhere
			ORDER BY gtg.title_cache");

		expect($disabledRows)->toBe([]);

		$enabledDetails = get_policy_join_select($enabledPolicies);
		$enabledWhere   = get_policy_where($method, $enabledPolicies, 'WHERE (gtg.local_graph_id > 0)');
		$enabledRows    = db_fetch_assoc("SELECT gtg.local_graph_id, {$enabledDetails['sql_select']}
			FROM graph_templates_graph AS gtg
			INNER JOIN graph_local AS gl ON gl.id = gtg.local_graph_id
			LEFT JOIN host AS h ON h.id = gl.host_id
			{$enabledDetails['sql_join']}
			$enabledWhere
			ORDER BY gtg.title_cache");

		expect(array_map('intval', array_column($enabledRows, 'local_graph_id')))->toBe($expectedIds);
	}

	// Verify stored data_debug rows read from SQLite through dsdebug_format_value() and dsdebug_repair_status().
	$finishedRow         = db_fetch_row_prepared('SELECT * FROM data_debug WHERE datasource = ?', [12]);
	$finishedRow['info'] = unserialize($finishedRow['info'], ['allowed_classes' => false]);

	$runningRow         = db_fetch_row_prepared('SELECT * FROM data_debug WHERE datasource = ?', [14]);
	$runningRow['info'] = unserialize($runningRow['info'], ['allowed_classes' => false]);

	$lines = [];

	foreach ($finishedRow['info']['last_result'] as $metric => $val) {
		$lines[] = $metric . ' = ' . $val;
	}

	[$cellHtml, $cellTitle] = dsdebug_format_value(implode("\n", $lines));

	expect($cellHtml)->toBe("traffic_in = 10<br>\ntraffic_out = &lt;b&gt;&amp;20")
		->and($cellTitle)->toBe($cellHtml)
		->and(dsdebug_repair_status($finishedRow))->toBe('No Repair Recommendations')
		->and(dsdebug_repair_status($runningRow))->toBe('Waiting on Data Source Check to Complete');
});

test('live HTTP E2E verifies debug_view, dsdebug_poller_bottom transitions, and group Graph Perms over loopback HTTP', function () {
	$tmpDir    = sys_get_temp_dir() . '/cacti-e2e-pr8943-' . getmypid() . '-' . bin2hex(random_bytes(4));
	$rraDir    = $tmpDir . '/rra';
	$dbPath    = $tmpDir . '/cacti.sqlite';
	$rrdFile13 = $rraDir . '/router_traffic_in_13.rrd';
	$rrdFile14 = $rraDir . '/router_traffic_in_14.rrd';

	mkdir($rraDir, 0700, true);
	file_put_contents($rrdFile13, 'rrd');
	file_put_contents($rrdFile14, 'rrd');

	$server = null;

	try {
		$seedDb = new GroupPermsDataDebugFilePDO('sqlite:' . $dbPath);
		group_perms_data_debug_seed_sqlite($seedDb);
		$seedDb = null;

		$server  = group_perms_data_debug_start_server($dbPath, $rraDir);
		$address = $server['address'];

		// 1. Finished data_debug.php view over HTTP.
		$finished = group_perms_data_debug_http_request($address, '/data_debug.php?action=view&id=12');
		expect($finished['status'])->toBe(200)
			->and($finished['body'])->toContain("traffic_in = 10<br>\ntraffic_out = &lt;b&gt;&amp;20")
			->and($finished['body'])->not->toContain('&lt;br&gt;')
			->and($finished['body'])->not->toContain('&amp;amp;')
			->and($finished['body'])->toContain('Router &lt;b&gt;&amp; Traffic')
			->and($finished['body'])->toContain('&lt;not set&gt;')
			->and($finished['body'])->toContain($rraDir . '/router_traffic_in_12.rrd')
			->and($finished['body'])->toContain('No Repair Recommendations')
			->and($finished['body'])->not->toContain('Waiting on Data Source Check to Complete')
			->and($finished['body'])->toContain('Data Source Troubleshooter [ Analysis Complete!');

		// 2. Long value shortened before escaping on a running check.
		$long = group_perms_data_debug_http_request($address, '/data_debug.php?action=view&id=13');
		expect($long['status'])->toBe(200)
			->and($long['body'])->toContain('>in = ' . str_repeat('a', 94) . '&amp;</span>')
			->and($long['body'])->toContain("title='in = " . str_repeat('a', 94) . "&amp;bc'")
			->and($long['body'])->toContain('Waiting on Data Source Check to Complete');

		// 3. Live transition: newly initialized check (rrd_match => '') waits until dsdebug_poller_bottom() completes it.
		$before = group_perms_data_debug_http_request($address, '/data_debug.php?action=view&id=14');
		expect($before['status'])->toBe(200)
			->and($before['body'])->toContain('Waiting on Data Source Check to Complete')
			->and($before['body'])->not->toContain('No Repair Recommendations');

		$pollerRes = group_perms_data_debug_http_request($address, '/dsdebug_poller_bottom', 'POST');
		expect($pollerRes['status'])->toBe(200)
			->and(json_decode($pollerRes['body'], true, 512, JSON_THROW_ON_ERROR))->toBe(['ok' => true]);

		$verifyDb = new GroupPermsDataDebugFilePDO('sqlite:' . $dbPath);
		$stmt     = $verifyDb->prepare('SELECT done, issue FROM data_debug WHERE datasource = ?');
		$stmt->execute([14]);
		$updatedRow = $stmt->fetch(PDO::FETCH_ASSOC);
		$verifyDb   = null;

		expect((int) $updatedRow['done'])->toBe(1)
			->and($updatedRow['issue'])->toBe('');

		$after = group_perms_data_debug_http_request($address, '/data_debug.php?action=view&id=14');
		expect($after['status'])->toBe(200)
			->and($after['body'])->toContain('No Repair Recommendations')
			->and($after['body'])->not->toContain('Waiting on Data Source Check to Complete')
			->and($after['body'])->toContain("traffic_in = 42<br>\ntraffic_out = 84");

		// 4. Disabled group Graph Perms over HTTP: associated=true lists all graphs, associated=false returns zero across all 4 auth methods.
		$disabledAll = group_perms_data_debug_http_request($address, '/user_group_admin.php?action=edit&tab=permsg&id=4&associated=true&graph_auth_method=1');
		expect($disabledAll['status'])->toBe(200)
			->and(group_perms_data_debug_extract_graph_ids($disabledAll['body']))->toBe([10, 11, 12, 13, 14])
			->and($disabledAll['body'])->toContain('<td>Unknown</td>');

		foreach ([1, 2, 3, 4] as $method) {
			$disabledGranted = group_perms_data_debug_http_request($address, '/user_group_admin.php?action=edit&tab=permsg&id=4&associated=false&graph_auth_method=' . $method);
			expect($disabledGranted['status'])->toBe(200)
				->and(group_perms_data_debug_extract_graph_ids($disabledGranted['body']))->toBe([]);
		}

		// 5. Enabled group Graph Perms over HTTP across all 4 auth methods.
		$expectedByMethod = [
			1 => [10, 11, 12, 13],
			2 => [10, 13],
			3 => [10, 11, 13],
			4 => [10, 12, 13],
		];

		foreach ($expectedByMethod as $method => $expectedIds) {
			$enabledGranted = group_perms_data_debug_http_request($address, '/user_group_admin.php?action=edit&tab=permsg&id=3&associated=false&graph_auth_method=' . $method);
			expect($enabledGranted['status'])->toBe(200)
				->and(group_perms_data_debug_extract_graph_ids($enabledGranted['body']))->toBe($expectedIds)
				->and($enabledGranted['body'])->toContain("class='accessGranted'");
		}

		$enabledAll = group_perms_data_debug_http_request($address, '/user_group_admin.php?action=edit&tab=permsg&id=3&associated=true&graph_auth_method=1');
		expect($enabledAll['status'])->toBe(200)
			->and(group_perms_data_debug_extract_graph_ids($enabledAll['body']))->toBe([10, 11, 12, 13, 14])
			->and($enabledAll['body'])->toContain("class='accessGranted'")
			->and($enabledAll['body'])->toContain("class='accessRestricted'");
	} finally {
		group_perms_data_debug_stop_server($server);

		foreach ([$rrdFile13, $rrdFile14] as $rrdFile) {
			if (file_exists($rrdFile)) {
				unlink($rrdFile);
			}
		}

		if (is_dir($rraDir)) {
			rmdir($rraDir);
		}

		if (file_exists($dbPath)) {
			unlink($dbPath);
		}

		if (is_dir($tmpDir)) {
			rmdir($tmpDir);
		}
	}
});
