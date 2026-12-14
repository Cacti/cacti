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

/**
 * Run cli/remove_broken_graphs.php on a small set of graphs. Graph 10 is
 * healthy, graph 11 has lost one of two data sources, and graphs 1001 to 1003
 * have lost their only one.
 *
 * With CACTI_TEST_MYSQL_DSN, the database cuts each GROUP_CONCAT() to eight
 * characters, so that "1001, 1002" becomes "1001, 10". SQLite does not cut.
 *
 * @param string $option The option for the script.
 *
 * @return array{output: string, removed: array<int, int>}
 */
function remove_broken_graphs_run($option) {
	$code = <<<'PHP'
		$dsn = getenv('CACTI_TEST_MYSQL_DSN') ?: 'sqlite::memory:';
		$db  = new PDO($dsn, getenv('CACTI_TEST_MYSQL_USER') ?: null, getenv('CACTI_TEST_MYSQL_PASS') ?: null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

		if (strpos($dsn, 'mysql:') === 0) {
			$db->exec('SET SESSION group_concat_max_len = 8');
		}

		$db->exec('CREATE TEMPORARY TABLE graph_templates (id INT, name VARCHAR(20))');
		$db->exec('CREATE TEMPORARY TABLE data_template_rrd (id INT, local_data_id INT)');
		$db->exec('CREATE TEMPORARY TABLE graph_templates_item (local_graph_id INT, graph_template_id INT, task_item_id INT)');
		$db->exec("INSERT INTO graph_templates VALUES (1, 'Load'), (2, 'Users')");
		$db->exec('INSERT INTO data_template_rrd VALUES (7, 1), (8, 0)');
		$db->exec('INSERT INTO graph_templates_item VALUES (10, 1, 7), (11, 2, 7), (11, 2, 9), (1001, 1, 9), (1001, 1, 9), (1002, 1, 8), (1003, 1, 9), (1004, 1, 0), (1005, 0, 9), (0, 1, 9)');

		$config  = array('cacti_server_os' => 'test', 'poller_id' => 1);
		$removed = array();

		define('COPYRIGHT_YEARS', '');

		function cacti_sizeof($value) {
			return is_array($value) ? count($value) : 0;
		}

		function get_cacti_cli_version() {
			return '';
		}

		function db_fetch_assoc($sql) {
			return $GLOBALS['db']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		}

		function get_graph_title_cache($local_graph_id) {
			return 'Title ' . $local_graph_id;
		}

		function api_delete_graphs(&$local_graph_ids, $delete_type) {
			$GLOBALS['removed'] = array_merge($GLOBALS['removed'], array_map('intval', array_values($local_graph_ids)));
		}

		ob_start();
		register_shutdown_function(function () {
			print json_encode(array('output' => ob_get_clean(), 'removed' => $GLOBALS['removed']));
		});

		// the functions above take the place of the files that the script loads
		eval('?>' . preg_replace('/^(#!.*\n|require.*$)/m', '', file_get_contents(getenv('CACTI_TEST_SCRIPT'))));
		PHP;

	$script  = dirname(__DIR__, 4) . '/cli/remove_broken_graphs.php';
	$process = proc_open(array(PHP_BINARY, '-r', $code, '--', $option), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, array_merge(getenv(), array('CACTI_TEST_SCRIPT' => $script)));
	$output  = stream_get_contents($pipes[1]);
	$error   = stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $output . $error);

	return json_decode($output, true);
}

test('each broken graph is removed, and no other graph', function () {
	$run = remove_broken_graphs_run('--remove');

	expect($run['removed'])->toBe(array(1001, 1002, 1003, 11));
	expect($run['output'])->toContain("Started removing '3' broken Graphs for Graph Template Load" . PHP_EOL, "Started removing '1' broken Graphs for Graph Template Users" . PHP_EOL);
});

test('the report names each broken graph', function () {
	$run = remove_broken_graphs_run('--report');

	expect($run['removed'])->toBe(array());
	expect($run['output'])->toContain('There are 2 Graph Templates with Broken Graphs.' . PHP_EOL, "Graph Template: Load, Contains '3' broken Graphs" . PHP_EOL, PHP_EOL . '1001, 1002, 1003' . PHP_EOL, PHP_EOL . '11' . PHP_EOL);
});

test('the help says that one lost data source is enough', function () {
	expect(remove_broken_graphs_run('--help')['output'])->toContain('has lost one or more of its Data Sources', 'Run the report first');
});
