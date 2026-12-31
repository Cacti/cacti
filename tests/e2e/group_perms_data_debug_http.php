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

require_once dirname(__DIR__) . '/Helpers/DataDebugSqliteRuntime.php';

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

function e2e_http_request(string $address, string $requestTarget, string $method = 'GET') : array {
	$socket = stream_socket_client('tcp://' . $address, $errno, $errstr, 10);

	if ($socket === false) {
		throw new RuntimeException('Loopback connection failed: ' . $errstr . ' (' . $errno . ')');
	}

	$request = $method . ' ' . $requestTarget . " HTTP/1.1\r\n"
		. "Host: 127.0.0.1\r\n"
		. "Content-Length: 0\r\n"
		. "Connection: close\r\n\r\n";

	fwrite($socket, $request);
	$raw = stream_get_contents($socket);
	fclose($socket);

	$parts = explode("\r\n\r\n", (string) $raw, 2);
	$headerBlock = $parts[0];
	$body = isset($parts[1]) ? $parts[1] : '';
	$status = 0;

	if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerBlock, $matches)) {
		$status = (int) $matches[1];
	}

	return array('status' => $status, 'body' => $body);
}

$tmpDir  = sys_get_temp_dir() . '/cacti-e2e-dsdebug-' . getmypid() . '-' . bin2hex(random_bytes(4));
$rraDir  = $tmpDir . '/rra';
$dbPath  = $tmpDir . '/cacti.sqlite';
$rrdFile = $rraDir . '/router_traffic_in_14.rrd';

mkdir($rraDir, 0700, true);
file_put_contents($rrdFile, 'rrd');

$server = null;

try {
	$db = DataDebugSqliteRuntime::open('sqlite:' . $dbPath);
	DataDebugSqliteRuntime::createDataDebugSchema($db);
	DataDebugSqliteRuntime::createGroupPermsSchema($db);
	DataDebugSqliteRuntime::seedDefaultGroupPermsData($db);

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

	/* 1. Finished data_debug.php view over HTTP. */
	$res = e2e_http_request($address, '/data_debug.php?action=view&id=12');
	e2e_check($res['status'] === 200, 'GET /data_debug.php?action=view&id=12 returns 200');
	e2e_check(strpos($res['body'], "traffic_in = 10<br>\ntraffic_out = &lt;b&gt;&amp;20") !== false, 'HTTP view renders poller output one per line with single escaping');
	/* the tooltip attribute holds the line break escaped, the browser decodes it; the cell must not */
	e2e_check(substr_count($res['body'], '&lt;br&gt;') === 1 && strpos($res['body'], "title='traffic_in = 10&lt;br&gt;\ntraffic_out = &lt;b&gt;&amp;20'") !== false, 'HTTP view escapes the <br> tag in the tooltip only');
	e2e_check(strpos($res['body'], '&amp;amp;') === false, 'HTTP view does not double-escape entities');
	e2e_check(strpos($res['body'], 'Router &lt;b&gt;&amp; Traffic') !== false, 'HTTP view escapes data source title once');
	e2e_check(strpos($res['body'], '&lt;not set&gt;') !== false, 'HTTP view escapes <not set> placeholder');
	e2e_check(strpos($res['body'], 'No Repair Recommendations') !== false, 'HTTP view shows final repair status for completed check');
	e2e_check(strpos($res['body'], 'Waiting on Data Source Check to Complete') === false, 'HTTP view does not stay waiting on completed check');

	/* 2. Long value truncation before escaping on a running check. */
	$res = e2e_http_request($address, '/data_debug.php?action=view&id=13');
	e2e_check($res['status'] === 200, 'GET /data_debug.php?action=view&id=13 returns 200');
	e2e_check(strpos($res['body'], '>in = ' . str_repeat('a', 94) . '&amp;</span>') !== false, 'HTTP view shortens long value before escaping');
	e2e_check(strpos($res['body'], "title='in = " . str_repeat('a', 94) . "&amp;bc'") !== false, 'HTTP view preserves full escaped tooltip');
	e2e_check(strpos($res['body'], 'Waiting on Data Source Check to Complete') !== false, 'HTTP view still waits while check is running');

	/* 3. Live transition from running check -> dsdebug_poller_bottom() -> completed check over HTTP. */
	$before = e2e_http_request($address, '/data_debug.php?action=view&id=14');
	e2e_check($before['status'] === 200 && strpos($before['body'], 'Waiting on Data Source Check to Complete') !== false, 'running check waits before poller bottom');

	$pollerRes = e2e_http_request($address, '/dsdebug_poller_bottom', 'POST');
	e2e_check($pollerRes['status'] === 200 && strpos($pollerRes['body'], '"ok":true') !== false, 'POST /dsdebug_poller_bottom completes cleanly');

	$after = e2e_http_request($address, '/data_debug.php?action=view&id=14');
	e2e_check($after['status'] === 200, 'GET /data_debug.php?action=view&id=14 returns 200 after poller bottom');
	e2e_check(strpos($after['body'], 'No Repair Recommendations') !== false, 'check transitions to No Repair Recommendations after poller bottom');
	e2e_check(strpos($after['body'], 'Waiting on Data Source Check to Complete') === false, 'waiting text disappears after poller bottom');
	e2e_check(strpos($after['body'], "traffic_in = 42<br>\ntraffic_out = 84") !== false, 'poller results render one per line after poller bottom');

	/* 4. Disabled group Graph Perms tab over HTTP: listing all graphs (associated=true) and granted-only (associated=false) across all 4 auth methods. */
	$disabledAll = e2e_http_request($address, '/user_group_admin.php?action=edit&tab=permsg&id=4&associated=true&graph_auth_method=1');
	e2e_check($disabledAll['status'] === 200, 'disabled group Graph Perms listing returns 200');
	e2e_check(strpos($disabledAll['body'], 'router - eth0') !== false && strpos($disabledAll['body'], 'router - eth1') !== false, 'disabled group lists every graph when associated=true');
	e2e_check(strpos($disabledAll['body'], '<td>Unknown</td>') !== false, 'disabled group renders Unknown permission label without SQL error');

	foreach (array(1, 2, 3, 4) as $method) {
		$disabledGranted = e2e_http_request($address, '/user_group_admin.php?action=edit&tab=permsg&id=4&associated=false&graph_auth_method=' . $method);
		e2e_check($disabledGranted['status'] === 200, 'disabled group associated=false returns 200 for method ' . $method);
		e2e_check(strpos($disabledGranted['body'], 'data-graph-id=') === false, 'disabled group grants zero graphs for method ' . $method);
	}

	/* 5. Enabled group Graph Perms tab over HTTP: associated=false shows only granted graph with accessGranted. */
	$enabledGranted = e2e_http_request($address, '/user_group_admin.php?action=edit&tab=permsg&id=3&associated=false&graph_auth_method=1');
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
