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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * End-to-end HTTP test for data_debug.php rendering, dsdebug_poller_bottom()
 * completion transitions, and user_group_admin.php Graph Perms queries on
 * disabled and enabled groups against a real SQLite database over loopback HTTP.
 */

$passed = 0;

function e2e_check(bool $condition, string $label) : void {
	global $passed;

	if (!$condition) {
		throw new RuntimeException('E2E assertion failed: ' . $label);
	}

	$passed++;
}

function e2e_http_request(string $url, string $method = 'GET') : array {
	$context = stream_context_create(array(
		'http' => array(
			'method'        => $method,
			'ignore_errors' => true,
			'timeout'       => 10
		)
	));

	$stream = fopen($url, 'rb', false, $context);

	if ($stream === false) {
		throw new RuntimeException('HTTP request failed: ' . $method . ' ' . $url);
	}

	$meta = stream_get_meta_data($stream);
	$body = stream_get_contents($stream);
	fclose($stream);

	$headers = isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : array();
	$status = 0;

	if (isset($headers[0]) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $headers[0], $matches)) {
		$status = (int) $matches[1];
	}

	return array('status' => $status, 'body' => (string) $body);
}

$tmpDir = sys_get_temp_dir() . '/cacti-e2e-dsdebug-' . getmypid() . '-' . bin2hex(random_bytes(4));
$rraDir = $tmpDir . '/rra';
$dbPath = $tmpDir . '/cacti.sqlite';
$rrdFile = $rraDir . '/router_traffic_in_14.rrd';

mkdir($rraDir, 0700, true);
file_put_contents($rrdFile, 'rrd');

$server = null;

try {
	$db = new PDO('sqlite:' . $dbPath);
	$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$db->exec('CREATE TABLE data_debug (id INTEGER PRIMARY KEY, started INTEGER, done INTEGER, user INTEGER, datasource INTEGER, info TEXT, issue TEXT)');
	$db->exec('CREATE TABLE data_template_data (local_data_id INTEGER PRIMARY KEY, name_cache TEXT, data_source_path TEXT, active TEXT, rrd_step INTEGER)');
	$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
	$db->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER, graph_template_id INTEGER, title_cache TEXT, width INTEGER, height INTEGER)');
	$db->exec('CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER, snmp_index TEXT, snmp_query_id INTEGER)');
	$db->exec('CREATE TABLE graph_templates (id INTEGER, name TEXT)');
	$db->exec('CREATE TABLE host (id INTEGER, description TEXT, disabled TEXT, deleted TEXT)');
	$db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');

	$stmtDtd = $db->prepare('INSERT INTO data_template_data (local_data_id, name_cache, data_source_path, active, rrd_step) VALUES (?, ?, ?, ?, ?)');
	$stmtDtd->execute(array(12, 'Router <b>&amp; Traffic', '<path_rra>/router_traffic_in_12.rrd', 'on', 300));
	$stmtDtd->execute(array(13, 'Router - Long', '<path_rra>/router_traffic_in_13.rrd', 'on', 300));
	$stmtDtd->execute(array(14, 'Router - Live Transition', '<path_rra>/router_traffic_in_14.rrd', 'on', 300));

	$stmtDbg = $db->prepare('INSERT INTO data_debug (id, started, done, user, datasource, info, issue) VALUES (?, ?, ?, ?, ?, ?, ?)');
	$stmtDbg->execute(array(
		12,
		time(),
		1,
		1,
		12,
		serialize(array(
			'last_result' => array('traffic_in' => '10', 'traffic_out' => '<b>&20'),
			'rrd_exists'  => '1',
			'active'      => 'on',
			'rrd_match'   => 1
		)),
		''
	));
	$stmtDbg->execute(array(
		13,
		time(),
		0,
		1,
		13,
		serialize(array(
			'last_result' => array('in' => str_repeat('a', 94) . '&bc')
		)),
		null
	));
	$stmtDbg->execute(array(
		14,
		time(),
		0,
		1,
		14,
		serialize(array(
			'rrd_folder_writable' => '',
			'rrd_writable'        => '',
			'rrd_exists'          => '',
			'active'              => '',
			'owner'               => '',
			'runas_website'       => 'www-data',
			'runas_poller'        => '',
			'last_result'         => array('traffic_in' => '42', 'traffic_out' => '84'),
			'valid_data'          => '',
			'rra_timestamp'       => 1000,
			'rra_timestamp2'      => '',
			'convert_name'        => '',
			'rrd_match'           => ''
		)),
		null
	));

	$db->exec("INSERT INTO user_auth_group VALUES (3, 'Operators', 'on', 2, 2, 2), (4, 'Disabled Ops', '', 2, 2, 2)");
	$db->exec("INSERT INTO host VALUES (1, 'router', '', '')");
	$db->exec("INSERT INTO graph_templates VALUES (5, 'Traffic')");
	$db->exec("INSERT INTO graph_local VALUES (10, 1, 5, '', 0), (11, 1, 5, '', 0)");
	$db->exec("INSERT INTO graph_templates_graph VALUES (10, 5, 'router - eth0', 500, 120), (11, 5, 'router - eth1', 500, 120)");
	$db->exec('INSERT INTO user_auth_group_perms VALUES (3, 10, 1), (4, 10, 1)');
	$db = null;

	$probe = stream_socket_server('tcp://127.0.0.1:0');

	if ($probe === false) {
		throw new RuntimeException('Unable to bind loopback port');
	}

	$address = (string) stream_socket_get_name($probe, false);
	fclose($probe);

	$router = dirname(__DIR__) . '/fixtures/Core/DataDebugGroupPermsHttpRouter.php';
	$env = array_merge($_ENV, array(
		'CACTI_E2E_SQLITE_DB' => $dbPath,
		'CACTI_E2E_RRA_PATH'  => $rraDir
	));

	$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
	$pipes = array();
	$server = proc_open(
		array(PHP_BINARY, '-d', 'display_errors=0', '-S', $address, $router),
		array(0 => array('file', $null, 'r'), 1 => array('file', $null, 'w'), 2 => array('file', $null, 'w')),
		$pipes,
		null,
		$env
	);

	if (!is_resource($server)) {
		throw new RuntimeException('Failed to start built-in PHP HTTP server');
	}

	$ready = false;

	for ($i = 0; $i < 100; $i++) {
		$socket = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);

		if ($socket !== false) {
			fclose($socket);
			$ready = true;

			break;
		}

		usleep(50000);
	}

	if (!$ready) {
		throw new RuntimeException('Built-in PHP HTTP server did not start in time');
	}

	$origin = 'http://' . $address;

	/* 1. Finished data_debug.php view over HTTP. */
	$res = e2e_http_request($origin . '/data_debug.php?action=view&id=12');
	e2e_check($res['status'] === 200, 'GET /data_debug.php?action=view&id=12 returns 200');
	e2e_check(strpos($res['body'], "traffic_in = 10<br>\ntraffic_out = &lt;b&gt;&amp;20") !== false, 'HTTP view renders poller output one per line with single escaping');
	e2e_check(strpos($res['body'], '&lt;br&gt;') === false, 'HTTP view does not emit escaped <br> tags');
	e2e_check(strpos($res['body'], '&amp;amp;') === false, 'HTTP view does not double-escape entities');
	e2e_check(strpos($res['body'], 'Router &lt;b&gt;&amp; Traffic') !== false, 'HTTP view escapes data source title once');
	e2e_check(strpos($res['body'], '&lt;not set&gt;') !== false, 'HTTP view escapes <not set> placeholder');
	e2e_check(strpos($res['body'], 'No Repair Recommendations') !== false, 'HTTP view shows final repair status for completed check');
	e2e_check(strpos($res['body'], 'Waiting on Data Source Check to Complete') === false, 'HTTP view does not stay waiting on completed check');

	/* 2. Long value truncation before escaping on a running check. */
	$res = e2e_http_request($origin . '/data_debug.php?action=view&id=13');
	e2e_check($res['status'] === 200, 'GET /data_debug.php?action=view&id=13 returns 200');
	e2e_check(strpos($res['body'], '>in = ' . str_repeat('a', 94) . '&amp;</span>') !== false, 'HTTP view shortens long value before escaping');
	e2e_check(strpos($res['body'], "title='in = " . str_repeat('a', 94) . "&amp;bc'") !== false, 'HTTP view preserves full escaped tooltip');
	e2e_check(strpos($res['body'], 'Waiting on Data Source Check to Complete') !== false, 'HTTP view still waits while check is running');

	/* 3. Live transition from running check -> dsdebug_poller_bottom() -> completed check over HTTP. */
	$before = e2e_http_request($origin . '/data_debug.php?action=view&id=14');
	e2e_check($before['status'] === 200 && strpos($before['body'], 'Waiting on Data Source Check to Complete') !== false, 'running check waits before poller bottom');

	$pollerRes = e2e_http_request($origin . '/dsdebug_poller_bottom', 'POST');
	e2e_check($pollerRes['status'] === 200 && strpos($pollerRes['body'], '"ok":true') !== false, 'POST /dsdebug_poller_bottom completes cleanly');

	$after = e2e_http_request($origin . '/data_debug.php?action=view&id=14');
	e2e_check($after['status'] === 200, 'GET /data_debug.php?action=view&id=14 returns 200 after poller bottom');
	e2e_check(strpos($after['body'], 'No Repair Recommendations') !== false, 'check transitions to No Repair Recommendations after poller bottom');
	e2e_check(strpos($after['body'], 'Waiting on Data Source Check to Complete') === false, 'waiting text disappears after poller bottom');
	e2e_check(strpos($after['body'], "traffic_in = 42<br>\ntraffic_out = 84") !== false, 'poller results render one per line after poller bottom');

	/* 4. Disabled group Graph Perms tab over HTTP: listing all graphs (associated=true) and granted-only (associated=false) across all 4 auth methods. */
	$disabledAll = e2e_http_request($origin . '/user_group_admin.php?action=edit&tab=permsg&id=4&associated=true&graph_auth_method=1');
	e2e_check($disabledAll['status'] === 200, 'disabled group Graph Perms listing returns 200');
	e2e_check(strpos($disabledAll['body'], 'router - eth0') !== false && strpos($disabledAll['body'], 'router - eth1') !== false, 'disabled group lists every graph when associated=true');
	e2e_check(strpos($disabledAll['body'], '<td>Unknown</td>') !== false, 'disabled group renders Unknown permission label without SQL error');

	foreach (array(1, 2, 3, 4) as $method) {
		$disabledGranted = e2e_http_request($origin . '/user_group_admin.php?action=edit&tab=permsg&id=4&associated=false&graph_auth_method=' . $method);
		e2e_check($disabledGranted['status'] === 200, 'disabled group associated=false returns 200 for method ' . $method);
		e2e_check(strpos($disabledGranted['body'], 'data-graph-id=') === false, 'disabled group grants zero graphs for method ' . $method);
	}

	/* 5. Enabled group Graph Perms tab over HTTP: associated=false shows only granted graph with accessGranted. */
	$enabledGranted = e2e_http_request($origin . '/user_group_admin.php?action=edit&tab=permsg&id=3&associated=false&graph_auth_method=1');
	e2e_check($enabledGranted['status'] === 200, 'enabled group associated=false returns 200');
	e2e_check(strpos($enabledGranted['body'], 'router - eth0') !== false && strpos($enabledGranted['body'], 'router - eth1') === false, 'enabled group shows only granted graph');
	e2e_check(strpos($enabledGranted['body'], "class='accessGranted'") !== false, 'enabled group renders Granted badge');
} finally {
	if (is_resource($server)) {
		proc_terminate($server);
		proc_close($server);
	}

	if (file_exists($rrdFile)) {
		unlink($rrdFile);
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

print json_encode(array('passed' => $passed), JSON_THROW_ON_ERROR) . "\n";
