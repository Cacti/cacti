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

require_once dirname(__DIR__, 3) . '/Helpers/ScratchScriptCoverage.php';

// The messages must name the requested id rather than print the variable's name.
test('add_graphs.php names the Device it was given', function (array $arguments, string $message) {
	$root = sys_get_temp_dir() . '/cacti-add-graphs-' . bin2hex(random_bytes(6));

	mkdir("$root/cli", 0700, true);
	mkdir("$root/include");
	mkdir("$root/lib");

	foreach (['api_automation_tools', 'api_automation', 'api_data_source', 'api_graph', 'api_device', 'api_tree', 'data_query', 'poller', 'snmp', 'sort', 'template', 'utility'] as $library) {
		touch("$root/lib/$library.php");
	}

	file_put_contents("$root/include/cli_check.php", <<<'PHP'
		<?php
		define('CACTI_PATH_LIBRARY', dirname(__DIR__) . '/lib');
		define('POLLER_ID', 1);
		define('DATA_QUERY_AUTOINDEX_BACKWARDS_UPTIME', 1);
		function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
		function getHosts() { return [1 => []]; }
		function getGraphTemplates() { return []; }
		function getSNMPQueries() { return [3 => 'Interfaces']; }
		function getSNMPFields() { return []; }
		function getSNMPQueryTypes() { return [4 => 'In/Out']; }
		function db_fetch_cell_prepared() { return 1; }
		PHP);
	copy(dirname(__DIR__, 4) . '/cli/add_graphs.php', "$root/cli/add_graphs.php");
	credit_scratch_script("$root/include/cli_check.php", "$root/cli/add_graphs.php", dirname(__DIR__, 4) . '/cli/add_graphs.php');

	try {
		$process = proc_open([PHP_BINARY, "$root/cli/add_graphs.php", '--graph-template-id=2', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$output  = (string) stream_get_contents($pipes[1]);
		$errors  = (string) stream_get_contents($pipes[2]);

		expect(proc_close($process))->toBe(1, $output . $errors)
			->and($output)->toBe($message);
	} finally {
		foreach (glob("$root/*/*") as $file) {
			unlink($file);
		}

		foreach (glob("$root/*") as $directory) {
			rmdir($directory);
		}

		rmdir($root);
	}
})->with([
	'an unknown Device'                => [['--graph-type=cg', '--host-id=99'], 'ERROR: Unknown Host ID (99)' . PHP_EOL . 'Try --list-hosts' . PHP_EOL],
	'an unknown field of a Data Query' => [['--graph-type=dq', '--host-id=1', '--snmp-query-id=3', '--snmp-query-type-id=4', '--snmp-field=ifName', '--snmp-value=eth0'],
		'ERROR: Unknown snmp-field ifName for host 1' . PHP_EOL . 'Try --list-snmp-fields' . PHP_EOL],
]);
