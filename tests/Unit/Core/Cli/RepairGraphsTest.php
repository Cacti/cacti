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
 * Run cli/repair_graphs.php for graph template 1 and data template 5.
 *
 * Device 7 has graphs of data query 50 with the indexes 1, 2, 3 and 9, and one
 * of data query 51 with index 1. Graph 603 shows the data source of index 1,
 * and index 9 has no data source. The other devices have graphs without a data
 * query: graph 610 is wrong, 611 is right, 612 has two data sources that fit,
 * and 613 has none.
 *
 * @param array<int, string> $options The options for the script.
 *
 * @return array{output: string, items: array<int, int>} The data source item of each graph.
 */
function repair_graphs_run($options) {
	$code = <<<'PHP'
		$dsn = getenv('CACTI_TEST_MYSQL_DSN') ?: 'sqlite::memory:';
		$db  = new PDO($dsn, getenv('CACTI_TEST_MYSQL_USER') ?: null, getenv('CACTI_TEST_MYSQL_PASS') ?: null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

		if (strpos($dsn, 'mysql:') === 0) {
			$name = 'cacti_repair_graphs_' . bin2hex(random_bytes(6));
			$db->exec("CREATE DATABASE $name");
			$db->exec("USE $name");
		}

		$db->exec('CREATE TABLE graph_local (id INT, graph_template_id INT, host_id INT, snmp_query_id INT, snmp_index VARCHAR(20))');
		$db->exec('CREATE TABLE data_local (id INT, data_template_id INT, host_id INT, snmp_query_id INT, snmp_index VARCHAR(20))');
		$db->exec('CREATE TABLE data_template_rrd (id INT, local_data_template_rrd_id INT, local_data_id INT, data_template_id INT)');
		$db->exec('CREATE TABLE graph_templates_item (id INT, local_graph_template_item_id INT, local_graph_id INT, graph_template_id INT, task_item_id INT)');

		$db->exec("INSERT INTO graph_local VALUES (601, 1, 7, 50, '1'), (602, 1, 7, 50, '2'), (603, 1, 7, 50, '3'), (604, 1, 7, 50, '9'), (605, 1, 7, 51, '1'), (610, 1, 8, 0, ''), (611, 1, 9, 0, ''), (612, 1, 10, 0, ''), (613, 1, 11, 0, '')");
		$db->exec("INSERT INTO data_local VALUES (701, 5, 7, 50, '1'), (702, 5, 7, 50, '2'), (703, 5, 7, 50, '3'), (705, 5, 7, 51, '1'), (710, 5, 8, 0, ''), (711, 5, 9, 0, ''), (712, 5, 10, 0, ''), (722, 5, 10, 0, '')");

		// an item has the number of its data source and 8000 more, as graph 601 has data source 701
		$db->exec('INSERT INTO data_template_rrd VALUES (8000, 0, 0, 5)');
		$db->exec('INSERT INTO data_template_rrd SELECT id + 8000, 8000, id, 5 FROM data_local');
		$db->exec('INSERT INTO graph_templates_item VALUES (1, 0, 0, 1, 8000)');
		$db->exec('INSERT INTO graph_templates_item SELECT id, 1, id, 1, id + 8100 FROM graph_local');
		$db->exec('UPDATE graph_templates_item SET task_item_id = 8701 WHERE id IN (603, 610)');

		// graph 630 of graph template 2 shows both items of data template 6, which are swapped
		$db->exec("INSERT INTO graph_local VALUES (630, 2, 12, 0, '')");
		$db->exec("INSERT INTO data_local VALUES (730, 6, 12, 0, '')");
		$db->exec('INSERT INTO data_template_rrd VALUES (9000, 0, 0, 6), (9001, 0, 0, 6), (9730, 9000, 730, 6), (9731, 9001, 730, 6)');
		$db->exec('INSERT INTO graph_templates_item VALUES (2, 0, 0, 2, 9000), (3, 0, 0, 2, 9001), (6301, 2, 630, 2, 9731), (6302, 3, 630, 2, 9730)');

		$config = array('base_path' => '', 'poller_id' => 1);

		define('COPYRIGHT_YEARS', '');

		function cacti_sizeof($value) {
			return is_array($value) ? count($value) : 0;
		}

		function get_cacti_cli_version() {
			return '';
		}

		function db_fetch_assoc_prepared($sql, $params) {
			$query = $GLOBALS['db']->prepare($sql);
			$query->execute($params);

			return $query->fetchAll(PDO::FETCH_ASSOC);
		}

		function db_execute($sql) {
			$GLOBALS['db']->exec($sql);
		}

		ob_start();
		register_shutdown_function(function () {
			global $db, $name;

			$items = $db->query('SELECT id, task_item_id FROM graph_templates_item WHERE local_graph_id > 0')->fetchAll(PDO::FETCH_KEY_PAIR);

			if (isset($name)) {
				$db->exec("DROP DATABASE $name");
			}

			print json_encode(array('output' => ob_get_clean(), 'items' => array_map('intval', $items)));
		});

		// the functions above take the place of the files that the script loads
		eval('?>' . preg_replace('/^(#!.*\n|require.*$)/m', '', file_get_contents(getenv('CACTI_TEST_SCRIPT'))));
		PHP;

	$script  = dirname(__DIR__, 4) . '/cli/repair_graphs.php';
	$options = array_merge(array('--graph-template-id=1', '--data-template-id=5'), $options);
	$process = proc_open(array_merge(array(PHP_BINARY, '-r', $code, '--'), $options), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, array_merge(getenv(), array('CACTI_TEST_SCRIPT' => $script)));
	$output  = stream_get_contents($pipes[1]);
	$error   = stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $output . $error);

	return json_decode($output, true);
}

/** The data source item of each graph item before a repair; the items of graphs 601 to 613 have the number of their graph. */
const REPAIR_GRAPHS_ITEMS = array(601 => 8701, 602 => 8702, 603 => 8701, 604 => 8704, 605 => 8705, 610 => 8701, 611 => 8711, 612 => 8712, 613 => 8713, 6301 => 9731, 6302 => 9730);

test('only the wrong graphs get another data source', function () {
	$run = repair_graphs_run(array('--execute'));

	expect($run['items'])->toBe(array_replace(REPAIR_GRAPHS_ITEMS, array(603 => 8703, 610 => 8710)));
	expect($run['output'])->toBe(implode(PHP_EOL, array(
		'NOTE: Repairing Graphs',
		'',
		'Corrupted graphs:',
		'Host 7, graph 603, graph item 603, task_item_id 8701->8703',
		'Host 7, graph 604 was not checked: 0 data sources fit',
		'Host 8, graph 610, graph item 610, task_item_id 8701->8710',
		'Host 10, graph 612 was not checked: 2 data sources fit',
		'',
	)));
});

test('one device can be repaired', function () {
	expect(repair_graphs_run(array('--execute', '--host-id=8'))['items'])->toBe(array_replace(REPAIR_GRAPHS_ITEMS, array(610 => 8710)));
});

test('the report names the wrong graphs and changes nothing', function () {
	$run = repair_graphs_run(array('--show-sql'));

	expect($run['items'])->toBe(REPAIR_GRAPHS_ITEMS);
	expect($run['output'])->toContain('graph 603, graph item 603, task_item_id 8701->8703', 'graph 610, graph item 610, task_item_id 8701->8710');
	expect($run['output'])->not->toContain('graph 602', 'graph 605', 'graph 611');
});

test('each item of a data template with several items gets its own item of the data source', function () {
	$run = repair_graphs_run(array('--execute', '--show-sql', '--graph-template-id=2', '--data-template-id=6'));

	expect($run['items'])->toBe(array_replace(REPAIR_GRAPHS_ITEMS, array(6301 => 9730, 6302 => 9731)));
	expect($run['output'])->toContain('Host 12, graph 630, graph item 6301,6302, task_item_id 9731,9730->9730,9731')
		->toContain('UPDATE graph_templates_item SET task_item_id=9731 WHERE id=6302 AND local_graph_id=630;');
});
