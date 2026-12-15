#!/usr/bin/env php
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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/* Original script is located here https://forums.cacti.net/viewtopic.php?t=35816, but this one was modified quite a lot */

require(__DIR__ . '/../include/cli_check.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/utility.php');
require_once($config['base_path'] . '/lib/template.php');

/* switch to main database for cli's */
if ($config['poller_id'] > 1) {
	db_switch_remote_to_main();
}

/* process calling arguments */
$parms = $_SERVER["argv"];
array_shift($parms);

$execute  = false;
$show_sql = false;

unset($host_id);
unset($graph_template_id);
unset($data_template_id);

foreach($parms as $parameter) {
	if (strpos($parameter, '=')) {
		[$arg, $value] = explode('=', $parameter, 2);
	} else {
		$arg = $parameter;
		$value = '';
	}

	switch ($arg) {
		case "--execute":
			$execute = true;
			break;
		case "--show-sql":
			$show_sql = true;
			break;
		case "--host-id":
			$host_id = trim($value);
			if (!is_numeric($host_id)) {
				print "ERROR: You must supply a valid host-id to run this script!\n";
				exit(1);
			}
			break;
		case "--graph-template-id":
			$graph_template_id = $value;
			if (!is_numeric($graph_template_id)) {
				print "ERROR: You must supply a numeric graph-template-id!\n";
				exit(1);
			}
			break;
		case "--data-template-id":
			$data_template_id = $value;
			if (!is_numeric($data_template_id)) {
				print "ERROR: You must supply a numeric data-template-id!\n";
				exit(1);
			}
			break;
		case "--version":
		case "-v":
		case "-V":
			display_version();
			exit(0);
		case "--help":
		case "-h":
		case "-H":
			display_help();
			exit(0);
		default:
			print "ERROR: Invalid Parameter " . $parameter . "\n\n";
			display_help();
			exit(1);
	}
}

if (!$show_sql && !$execute) {
	print "ERROR: You must specify either --show-sql or --execute\n\n";
	display_help();
	exit(1);
}

if (!isset($data_template_id)) {
	print "ERROR: You must supply a valid data-template-id!\n";
	exit(1);
}

if (!isset($graph_template_id)) {
	print "ERROR: You must supply a valid graph-template-id!\n";
	exit(1);
}

if ($execute) {
	print "NOTE: Repairing Graphs\n";
} else {
	print "NOTE: Performing Check of Graphs\n";
}

// Get all graphs for supplied graph template
$graph = db_fetch_assoc_prepared('SELECT *
	FROM graph_local
	WHERE ' . (!isset($host_id) ? '' : 'host_id = ? AND ') . 'graph_template_id = ?',
	(!isset($host_id) ? array($graph_template_id) : array($host_id, $graph_template_id)));

if (cacti_sizeof($graph)) {
	if (!$show_sql) {
		print "\nCorrupted graphs:\n";
	}

	foreach($graph as $g) {
		// Get datasource for supplied data template for current host
		$ds = db_fetch_assoc_prepared('SELECT * FROM data_local WHERE host_id = ? AND data_template_id = ?', array($g['host_id'], $data_template_id));
		if (!cacti_sizeof($ds)) {
			continue;
		}

		// A device has one data source for each index of a data query.
		$fit = array();

		foreach ($ds as $source) {
			if ($source['snmp_query_id'] == $g['snmp_query_id'] && (string) $source['snmp_index'] === (string) $g['snmp_index']) {
				$fit[] = $source;
			}
		}

		if (cacti_sizeof($fit) != 1) {
			print 'Host ' . $g['host_id'] . ', graph ' . $g['id'] . ' was not checked: ' . cacti_sizeof($fit) . ' data sources fit' . PHP_EOL;
			continue;
		}

		$ds = $fit[0];

		// Get rrd for found datasource
		$rrd_data = db_fetch_assoc_prepared('SELECT * FROM data_template_rrd WHERE local_data_id = ?', array($ds['id']));
		if (!cacti_sizeof($rrd_data)) {
			print "Could not get correct rrd id for datasource=" . $ds["id"] . "\n";
			continue;
		}

		/* each item of the graph template names an item of the data template, and the data source has its own copy of that item */
		$graph_templates_items_wrong = db_fetch_assoc_prepared('SELECT gti.id, gti.task_item_id, dtr.id AS correct_id
			FROM graph_templates_item AS gti
			INNER JOIN graph_templates_item AS tgi
			ON tgi.id = gti.local_graph_template_item_id
			AND tgi.local_graph_id = 0
			INNER JOIN data_template_rrd AS trrd
			ON trrd.id = tgi.task_item_id
			AND trrd.local_data_id = 0
			AND trrd.data_template_id = ?
			INNER JOIN data_template_rrd AS dtr
			ON dtr.local_data_template_rrd_id = trrd.id
			AND dtr.local_data_id = ?
			WHERE gti.local_graph_id = ?
			AND gti.graph_template_id = ?
			AND gti.task_item_id != dtr.id
			ORDER BY gti.id',
			array($data_template_id, $ds['id'], $g['id'], $graph_template_id));

		if (!cacti_sizeof($graph_templates_items_wrong)) {
			// Everything correct here.
			continue;
		}

		print 'Host ' . $g['host_id'] . ', graph ' . $g['id'] . ', graph item ' . implode(',', array_column($graph_templates_items_wrong, 'id')) . ', task_item_id ' . implode(',', array_column($graph_templates_items_wrong, 'task_item_id')) . '->' . implode(',', array_column($graph_templates_items_wrong, 'correct_id')) . "\n";

		foreach ($graph_templates_items_wrong as $item) {
			$query = 'UPDATE graph_templates_item SET task_item_id=' . (int) $item['correct_id'] . ' WHERE id=' . (int) $item['id'] . ' AND local_graph_id=' . (int) $g['id'];

			if ($show_sql) {
				print $query . ";\n";
			}

			if ($execute) {
				db_execute($query);
			}
		}
	}
}

/**
 * Display_version. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_cli_version();
	print "Cacti Graph Repair Tool, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Displays the usage of the function. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_help() {
	print "usage: repair_graphs.php [--host-id=ID] --data-template-id=[ID]\n";
	print "	--graph-template-id=[ID] [--show-sql] [--execute]\n\n";
	print "Cacti utility for repairing graph<->datasource relationship via a command line interface.\n\n";
	print "--execute - Perform the repair\n";
	print "--show-sql - Show SQL lines for the repair (optional)\n";
	print "--host-id=id - The host_id to repair or leave empty to process all hosts\n";
	print "--data-template-id=id - The numerical ID of the data template to be fixed\n";
	print "--graph-template-id=id - The numerical ID of the graph template to be fixed\n";
	print "\nA graph gets the data source with the same data query and index.  The script does not\n";
	print "change a graph when no data source, or more than one, fits.\n";
}

