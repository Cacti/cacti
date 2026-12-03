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
 * Runs the unchanged plugin request helpers, one case per process, and prints
 * a JSON verdict. Only the boundaries are replaced: the database is an
 * in-memory SQLite copy of the plugin realm tables, and the user's realms,
 * the log and the Ajax denial are recorded.
 *
 *   exec <case>     cacti_exec_argv() from lib/poller.php
 *   realm <case>    api_plugin_require_realm() from lib/plugins.php
 *   post <method>   is_post_request() from lib/html_utility.php
 *   sort <case>     the sort column arguments in lib/html_utility.php
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = dirname(__DIR__, 3);
require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';

$config = array(
	'cacti_server_os' => 'unix',
	'url_path'        => '/cacti/',
	'base_path'       => $root
);

$GLOBALS['probe'] = array(
	'log'         => array(),
	'ajax'        => false,
	'ajax_denied' => false,
	'realms'      => array(),
	'returned'    => null,
	'done'        => false
);

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['probe']['log'][] = $message;
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : false;
}

function read_config_option($name, $force = false) {
	return '';
}

function get_current_page($basename = true) {
	return 'probe.php';
}

function kill_session_var($name) {
	unset($_SESSION[$name]);
}

function sanitize_search_string($string) {
	return preg_replace('/[^\w .-]/', '', (string) $string);
}

function check_changed($request, $session) {
	return 0;
}

function is_realm_allowed($realm, $check_user = false) {
	return in_array($realm, $GLOBALS['probe']['realms'], true);
}

/* core's version answers 401 and exits when the request is an Ajax one */
function raise_ajax_permission_denied() {
	if ($GLOBALS['probe']['ajax']) {
		$GLOBALS['probe']['ajax_denied'] = true;

		exit;
	}
}

function probe_db() {
	static $db = null;

	if ($db === null) {
		$db = new PDO('sqlite::memory:');
		$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$db->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
		$db->exec('CREATE TABLE plugin_config (directory TEXT PRIMARY KEY, status INTEGER)');
		$db->exec("INSERT INTO plugin_realms VALUES
			(1, 'probe', 'probe.php', 'View Probe'),
			(2, 'probe', 'probe_admin.php', 'Manage Probe'),
			(3, 'other', 'other.php', 'View Other'),
			(4, 'sleeper', 'sleeper.php', 'View Sleeper')");
		$db->exec("INSERT INTO plugin_config VALUES ('probe', 1), ('other', 1), ('sleeper', 4)");
	}

	return $db;
}

function db_fetch_cell_prepared($sql, $params = array(), $column = '', $log = true) {
	$statement = probe_db()->prepare($sql);
	$statement->execute($params);
	$value = $statement->fetchColumn();

	return $value === false ? false : $value;
}

function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function verdict(array $data) {
	$GLOBALS['probe']['done'] = true;

	print json_encode($data) . "\n";
}

/* a denial ends the request, so the verdict of a denied case is written here */
register_shutdown_function(function () {
	if ($GLOBALS['probe']['done']) {
		return;
	}

	print json_encode(array(
		'exited'      => true,
		'returned'    => $GLOBALS['probe']['returned'],
		'ajax_denied' => $GLOBALS['probe']['ajax_denied'],
		'headers'     => function_exists('xdebug_get_headers') ? xdebug_get_headers() : array(),
		'log'         => $GLOBALS['probe']['log']
	)) . "\n";
});

function process_alive($pid) {
	$stat = @file_get_contents('/proc/' . $pid . '/stat');

	if ($stat === false) {
		return false;
	}

	/* a killed process reparented to a container init that does not reap stays a zombie */
	return !preg_match('/^\d+ \(.*\) Z /', $stat);
}

function exec_case($case) {
	$work = sys_get_temp_dir() . '/cacti-exec-argv-' . getmypid();
	@mkdir($work);

	switch ($case) {
		case 'arguments':
			$marker = $work . '/marker';
			$args   = array('two words', "it's \"quoted\"", '; touch ' . $marker, '$HOME `id`', '', '-n');
			$result = cacti_exec_argv(array_merge(array(PHP_BINARY, '-r', 'print json_encode(array_slice($argv, 1));', '--'), $args));

			return array('result' => $result, 'args' => $args, 'marker' => file_exists($marker));
		case 'exit':
			return array('result' => cacti_exec_argv(array(PHP_BINARY, '-r', 'fwrite(STDERR, "bad input"); print "partial"; exit(3);')));
		case 'timeout':
			$pidfile = $work . '/pids';
			$start   = microtime(true);
			$result  = cacti_exec_argv(array('/bin/sh', '-c', 'sleep 30 & echo $! > "$1"; echo $$ >> "$1"; wait', 'sh', $pidfile), 1);
			$elapsed = microtime(true) - $start;
			usleep(200000);
			$pids  = array_map('intval', file($pidfile, FILE_IGNORE_NEW_LINES));
			$alive = array_values(array_filter($pids, 'process_alive'));

			return array('result' => $result, 'elapsed' => $elapsed, 'pids' => $pids, 'alive' => $alive);
		case 'quiet-timeout':
			$start  = microtime(true);
			$result = cacti_exec_argv(array('/bin/sh', '-c', 'exec >/dev/null 2>&1; sleep 30'), 1);

			return array('result' => $result, 'elapsed' => microtime(true) - $start);
		case 'signal':
			/* a signal handled while the output is awaited interrupts the wait */
			pcntl_async_signals(true);
			pcntl_signal(SIGALRM, function () {
				$GLOBALS['probe']['log'][] = 'alarm';
			});
			pcntl_alarm(1);

			$result = cacti_exec_argv(array(PHP_BINARY, '-r', 'sleep(2); print "done";'), 10);

			return array('result' => $result, 'log' => $GLOBALS['probe']['log']);
		case 'bound':
			$result = cacti_exec_argv(array(PHP_BINARY, '-r', 'print str_repeat("a", 3 * 1048576); fwrite(STDERR, str_repeat("e", 100)); exit(0);'), 30, null, 1048576);

			return array('result' => array_merge($result, array('stdout' => strlen($result['stdout']), 'stderr' => strlen($result['stderr']))));
		case 'cwd':
			return array('result' => cacti_exec_argv(array(PHP_BINARY, '-r', 'print getcwd();'), 10, $work), 'cwd' => realpath($work));
		case 'invalid':
			return array('results' => array(
				'empty'      => cacti_exec_argv(array()),
				'blank'      => cacti_exec_argv(array('')),
				'nul'        => cacti_exec_argv(array(PHP_BINARY, "a\0b")),
				'nested'     => cacti_exec_argv(array(PHP_BINARY, array('x'))),
				'cwd'        => cacti_exec_argv(array(PHP_BINARY, '-v'), 0, $work . '/missing'),
				'timeout'    => cacti_exec_argv(array(PHP_BINARY, '-v'), -1),
				'max_output' => cacti_exec_argv(array(PHP_BINARY, '-v'), 0, null, -1)
			), 'log' => $GLOBALS['probe']['log']);
		case 'background':
			/* exec_background() with an argument list, next to the string form it keeps */
			cacti_fixture_source_function($GLOBALS['root'] . '/lib/functions.php', 'cacti_escapeshellarg', '');

			$script = $work . '/args.php';
			$marker = $work . '/marker';
			$args   = array('two words', "it's \"quoted\"", '; touch ' . $marker, '$HOME `id`', '-n');
			$output = array('list' => $work . '/list.json', 'string' => $work . '/string.json');

			file_put_contents($script, '<?php file_put_contents($argv[1], json_encode(array_slice($argv, 2)));');

			exec_background(PHP_BINARY, array_merge(array($script, $output['list']), $args));
			exec_background(PHP_BINARY, $script . ' ' . $output['string'] . ' plain words;touch ' . $marker);

			$received = array();

			foreach ($output as $form => $file) {
				for ($attempt = 0; $attempt < 200 && !is_file($file); $attempt++) {
					usleep(25000);
				}

				usleep(50000);
				$received[$form] = json_decode((string) @file_get_contents($file), true);
			}

			return array('args' => $args, 'received' => $received, 'marker' => file_exists($marker));
		case 'no-start':
			/* proc_open() refuses to start: the production function is loaded where
			 * proc_open() resolves to a stand-in that fails. */
			$stand_in = tempnam(sys_get_temp_dir(), 'cacti-no-start-');
			file_put_contents($stand_in, '<?php namespace CactiPluginRequestHelpersNoStart; function proc_open($command, $spec, &$pipes, $cwd = null) { return false; }');
			require $stand_in;
			unlink($stand_in);

			cacti_fixture_source_function($GLOBALS['root'] . '/lib/poller.php', 'cacti_exec_argv', 'CactiPluginRequestHelpersNoStart');

			return array('result' => \CactiPluginRequestHelpersNoStart\cacti_exec_argv(array(PHP_BINARY, '-v')), 'log' => $GLOBALS['probe']['log']);
	}

	throw new RuntimeException('unknown exec case ' . $case);
}

function realm_case($case) {
	global $user_auth_realm_filenames;

	$user_auth_realm_filenames = array(
		'probe.php'       => 101,
		'probe_admin.php' => 102,
		'other.php'       => 103,
		'sleeper.php'     => 104
	);

	$cases = array(
		'file-allowed'   => array(array(101, 102), 'probe_admin.php', false),
		'path-allowed'   => array(array(102), '/plugins/probe/probe_admin.php', false),
		'id-allowed'     => array(array(102), 102, false),
		'file-denied'    => array(array(101), 'probe_admin.php', false),
		'id-denied'      => array(array(101), 102, false),
		'ajax-denied'    => array(array(101), 'probe_admin.php', true),
		'unregistered'   => array(array(101, 102), 'missing.php', false),
		'numeric-string' => array(array(101, 102), '102', false),
		'other-plugin'   => array(array(101, 102, 103), 103, false),
		'core-realm'     => array(array(1, 101, 102), 1, false),
		'disabled'       => array(array(104), 104, false)
	);

	check(isset($cases[$case]), 'unknown realm case ' . $case);

	list($GLOBALS['probe']['realms'], $realm, $GLOBALS['probe']['ajax']) = $cases[$case];

	$plugin = ($case === 'disabled' ? 'sleeper' : 'probe');

	$GLOBALS['probe']['returned'] = api_plugin_require_realm($realm, $plugin);

	return array('exited' => false, 'returned' => $GLOBALS['probe']['returned'], 'log' => $GLOBALS['probe']['log']);
}

function sort_case($case) {
	$_SESSION = array();
	$_REQUEST = array();

	$filters = array(
		'sort_column'    => array('filter' => FILTER_CALLBACK, 'default' => 'name', 'options' => array('options' => 'sanitize_search_string')),
		'sort_direction' => array('filter' => FILTER_CALLBACK, 'default' => 'ASC', 'options' => array('options' => 'sanitize_search_string'))
	);

	$display_text = array(
		'name'           => array('display' => 'Name', 'sort' => 'ASC'),
		'description'    => array('display' => 'Description', 'sort' => 'ASC'),
		'snmp_community' => array('display' => 'Community', 'sort' => 'ASC'),
		'nosort'         => array('display' => 'Actions')
	);

	$requests = array(
		'header'         => array(array('sort_column' => 'description', 'sort_direction' => 'DESC'), $display_text),
		'names'          => array(array('sort_column' => 'description', 'sort_direction' => 'DESC'), array('name', 'description')),
		'unlisted'       => array(array('sort_column' => 'status', 'sort_direction' => 'DESC'), $display_text),
		'credential'     => array(array('sort_column' => 'snmp_community', 'sort_direction' => 'DESC'), $display_text),
		'not-sortable'   => array(array('sort_column' => 'nosort', 'sort_direction' => 'DESC'), $display_text),
		'without'        => array(array('sort_column' => 'description', 'sort_direction' => 'DESC'), array()),
	);

	if ($case === 'order-only' || $case === 'order-only-without') {
		$_REQUEST = array('sort_column' => 'description', 'sort_direction' => 'DESC');

		$order = ($case === 'order-only' ? get_order_string(array('name', 'description')) : get_order_string());

		return array('order' => $order, 'listed' => $_SESSION['valid_sort_columns']['probe.php'] ?? array());
	}

	check(isset($requests[$case]), 'unknown sort case ' . $case);

	list($_REQUEST, $columns) = $requests[$case];

	if ($case === 'without') {
		validate_store_request_vars($filters, 'sess_probe');
	} else {
		validate_store_request_vars($filters, 'sess_probe', $columns);
	}

	return array(
		'sort_column'    => get_request_var('sort_column'),
		'sort_direction' => get_request_var('sort_direction'),
		'order'          => get_order_string(),
		'listed'         => $_SESSION['valid_sort_columns']['probe.php'] ?? array()
	);
}

$mode = $argv[1] ?? '';
$case = $argv[2] ?? '';

switch ($mode) {
	case 'exec':
		require $root . '/lib/poller.php';
		verdict(exec_case($case));

		break;
	case 'realm':
		require $root . '/lib/plugins.php';
		verdict(realm_case($case));

		break;
	case 'post':
		require $root . '/lib/html_utility.php';

		if ($case !== 'none') {
			$_SERVER['REQUEST_METHOD'] = $case;
		} else {
			unset($_SERVER['REQUEST_METHOD']);
		}

		verdict(array('post' => is_post_request()));

		break;
	case 'sort':
		require $root . '/lib/html_utility.php';
		require $root . '/lib/html.php';
		verdict(sort_case($case));

		break;
	default:
		throw new RuntimeException('usage: PluginRequestHelpers.php exec|realm|post|sort <case>');
}
