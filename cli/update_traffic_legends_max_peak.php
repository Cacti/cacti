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

require(__DIR__ . '/../include/cli_check.php');

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

$traffic_apply      = false;
$traffic_preview    = false;
$traffic_batch_size = 100;

if (cacti_sizeof($parms)) {
	foreach($parms as $parameter) {
		[$arg, $value] = cacti_cli_parse_argument($parameter);

		switch ($arg) {
			case '--apply':
			case '--dry-run':
				/* never let a value such as --apply=false enable or disable writes */
				if ($arg !== $parameter) {
					print 'ERROR: ' . $arg . " does not take a value\n\n";
					display_help();
					exit(1);
				}

				if ($arg === '--apply') {
					$traffic_apply = true;
				} else {
					$traffic_preview = true;
				}

				break;
			case '--batch-size':
				if (!preg_match('/^[1-9][0-9]{0,3}$/D', $value) || (int) $value > 1000) {
					print "ERROR: Invalid Batch Size '$value'.  It must be between 1 and 1000\n\n";
					display_help();
					exit(1);
				}

				$traffic_batch_size = (int) $value;
				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit(0);
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit(0);
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
				exit(1);
		}
	}
}

if ($traffic_apply && $traffic_preview) {
	print "ERROR: Choose --apply or --dry-run, not both\n\n";
	display_help();
	exit(1);
}

if ($traffic_apply) {
	print "WARNING: --apply changes matching traffic templates and existing graphs in the Cacti database.\n";
	print "WARNING: Back up the database first. Do not edit graphs or import templates during this run.\n";
	print "NOTE: Each change commits separately. RRD files are untouched.\n";
} else {
	print "NOTE: Preview only. No changes will be saved.\n";
	print "WARNING: Back up the Cacti database and check this list before running with --apply.\n";
}

if ($config['poller_id'] > 1) {
	if (!is_object($remote_db_cnn_id ?? null) || !db_switch_remote_to_main()) {
		fwrite(STDERR, "Cannot reach the main Cacti database. Run on the main collector.\n");
		exit(1);
	}
}

if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', array('cacti_traffic_legends')) !== 1) {
	fwrite(STDERR, "Could not lock the traffic legend update. Check for another running instance.\n");
	exit(1);
}

$traffic_status = 0;

try {
	$traffic_counts = update_interface_traffic_legends($traffic_apply, $traffic_batch_size, static function ($tid, $gid, $changed) use ($traffic_apply) {
		$action = $changed ? ($traffic_apply ? 'Updated' : 'Would update') : 'Skipped (already updated or unsupported layout)';
		$target = $gid ? "graph $gid (template $tid)" : "template $tid";

		print "$action: $target\n";
	});

	$action = $traffic_apply ? 'Updated' : 'Would update';
	print "$action: {$traffic_counts['templates']} templates, {$traffic_counts['graphs']} graphs. Skipped: {$traffic_counts['skipped']}.\n";
} catch (Throwable $error) {
	fwrite(STDERR, $error->getMessage() . PHP_EOL);

	if ($traffic_apply) {
		fwrite(STDERR, "Stopped. Earlier changes remain committed. Rerun to resume.\n");
	}

	$traffic_status = 1;
} finally {
	db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array('cacti_traffic_legends'));
}

exit($traffic_status);

/**
 * Clarify the standard interface traffic legends without changing RRD data.
 * Template hashes identify stock templates independently of installation IDs.
 */
function traffic_legend_plan($rows, $template_peaks = array()) {
	$ordered = array();
	$used = array();
	$tasks = array();

	// MAX and AVERAGE must refer directly to the same traffic source.
	foreach ($rows as $row) {
		if (!empty($row['vdef_id'])) {
			return false;
		}
	}

	$source_ids = array_keys($template_peaks);
	foreach (array('Inbound', 'Outbound') as $index => $direction) {
		$average = null;
		foreach ($rows as $row) {
			if ($row['text_format'] === $direction) {
				if ($average || $row['consolidation_function_id'] != 1 || !in_array($row['graph_type_id'], array(4, 7))) {
					return false;
				}

				$average = $row;
			}
		}
		if (!$average) {
			return false;
		}
		$task = $average['task_item_id'];

		if (!$task || isset($tasks[$task])) {
			return false;
		}

		$tasks[$task] = true;
		$block = array($average);
		$maximum = null;
		$peak = null;
		$total = null;
		foreach (array('Current:' => 4, 'Average:' => 1, 'Maximum:' => 3) as $label => $cf) {
			$matches = array();
			foreach ($rows as $row) {
				if ($row['task_item_id'] == $task && $row['graph_type_id'] == 9 && $row['text_format'] == $label) {
					$matches[] = $row;
				}
			}
			if (count($matches) != 1 || $matches[0]['consolidation_function_id'] != $cf || $matches[0]['cdef_id'] != $average['cdef_id']) {
				return false;
			}
			$block[] = $matches[0];
			if ($label == 'Maximum:') {
				$maximum = $matches[0];
			}
		}
		foreach ($rows as $row) {
			if ($row['task_item_id'] != $task) {
				continue;
			}
			if ($row['graph_type_id'] == 4 && $row['consolidation_function_id'] == 3 && $row['text_format'] == '') {
				if ($peak) {
					return false;
				}
				$peak = $row;
			}
			if ($row['graph_type_id'] == 1 && strpos($row['text_format'] ?? '', 'Total ') === 0) {
				if ($total || strpos($row['text_format'], $direction === 'Inbound' ? 'Total In:' : 'Total Out:') !== 0) {
					return false;
				}

				$total = $row;
			}
		}
		if (!$peak || $peak['cdef_id'] != $maximum['cdef_id']) {
			return false;
		}

		// In bandwidth graphs the total ends the first legend line.
		$last = $total ?: $maximum;
		if (empty($last['hard_return']) || ($total && !empty($maximum['hard_return']))) {
			return false;
		}

		if ($maximum['local_graph_id'] == 0) {
			if (traffic_legend_peak_hash($maximum['hash']) === null) {
				return false;
			}
		} elseif (!isset($source_ids[$index]) || $source_ids[$index] != $maximum['local_graph_template_item_id']) {
			// An existing graph must still link to the same direction in the template.
			return false;
		}

		if ($total) {
			$block[] = $total;
		}
		$block[] = $peak;
		foreach ($block as $row) {
			$used[$row['id']] = true;
			$ordered[] = array('existing' => $row);
		}
		$entry = array('peak' => $maximum);
		// Package reimports restore stock labels but may retain migrated peaks.
		foreach ($rows as $row) {
			$matches_peak = $maximum['local_graph_id'] == 0
				? $row['hash'] == traffic_legend_peak_hash($maximum['hash'])
				: isset($template_peaks[$maximum['local_graph_template_item_id']]) &&
					$row['local_graph_template_item_id'] == $template_peaks[$maximum['local_graph_template_item_id']];
			if (!$matches_peak) {
				continue;
			}
			if (isset($entry['reuse']) || $row['graph_type_id'] != 9 ||
				$row['task_item_id'] != $task || trim($row['text_format'] ?? '') != 'Max peak:' ||
				$row['consolidation_function_id'] != 3 || $row['cdef_id'] != $maximum['cdef_id']) {
				return false;
			}
			$entry['reuse'] = $row['id'];
			$used[$row['id']] = true;
		}
		$ordered[] = $entry;
	}
	foreach ($rows as $row) {
		if (!isset($used[$row['id']])) {
			// Keep the stock overlay lines and percentile annotation. An extra
			// GPRINT could inherit a different RRD series if moved.
			$text = $row['text_format'] ?? '';
			$overlay = $row['graph_type_id'] == 4 && $row['consolidation_function_id'] == 1 && $text === '';
			$percentile = ($row['graph_type_id'] == 2 && $text === '95th Percentile') ||
				($row['graph_type_id'] == 1 && ($text === '' || strpos($text, '(|95:') === 0));
			if (!$overlay && !$percentile) {
				return false;
			}
			$ordered[] = array('existing' => $row);
		}
	}
	return $ordered;
}

/** Stable Cacti object identifiers; these are not cryptographic hashes. */
function traffic_legend_peak_hash($source) {
	$hashes = array(
		'55acbcc33f46ee6d754e8e81d1b54808' => '7a26e592ed4f91dca3456ee2eb7f6878',
		'671e989be7cbf12c623b4e79d91c7bed' => 'c5891bc8b6ec4e19ccac789fcd284e7d',
		'ccbd86e03ccf07483b4d29e63612fb18' => 'e95aeb21587c73b504241d0290d52976',
		'2302f80c2c70b897d12182a1fc11ecd6' => '4143a9a2eb69dce3751bcf22901ec342',
		'88d3094d5dc2164cbf2f974aeb92f051' => '1eb7bf611fecb2603a98f5c96698799c',
		'0e715933830112c23c15f7e3463f77b6' => 'f7b6fdcf25dc5794cb784136456d4fe8',
		'175c0a68689bebc38aad2fbc271047b3' => 'f64b4cf916e0f343f2ef29832a6fff9c',
		'6bcedd61e3ccf7518ca431940c93c439' => '7061d48f6ab1fb14f2121e30562bd256',
		'de265acbbfa99eb4b3e9f7e90c7feeda' => '444550ad167de0dfa27831656146c6fb',
		'fdaec5b9227522c758ad55882c483a83' => '56d594656005dd3fd6c49e7d2e06fedd',
	);

	return $hashes[$source] ?? null;
}

/** Update one template or graph. Transactions never span multiple graphs. */
function traffic_legend_update_graph($tid, $gid, &$template_peaks, $apply) {
	$started = false;
	try {
		if ($apply) {
			if (!db_execute('START TRANSACTION')) {
				throw new RuntimeException('Unable to start traffic legend transaction');
			}
			$started = true;
		}
		$rows = db_fetch_assoc_prepared('SELECT * FROM graph_templates_item WHERE graph_template_id = ? AND local_graph_id = ? ORDER BY sequence, id' . ($apply ? ' FOR UPDATE' : ''), array($tid, $gid));
		if (!is_array($rows)) {
			throw new RuntimeException("Failed to read template $tid, graph $gid");
		}

		// A previous run may have committed the template before its graphs.
		// Recheck its entire layout before reusing either direction's link.
		$updated_labels = 0;
		if (!$gid) {
			foreach ($rows as $key => $item) {
				if ($item['text_format'] === 'Max average:') {
					$rows[$key]['text_format'] = 'Maximum:';
					$updated_labels++;
				}
			}
		}

		$plan = traffic_legend_plan($rows, $template_peaks);
		if ($plan === false || $updated_labels) {
			if ($updated_labels === 2 && $plan !== false) {
				foreach ($plan as $entry) {
					if (isset($entry['reuse'])) {
						$template_peaks[$entry['peak']['id']] = $entry['reuse'];
					}
				}
			}
			if ($started) {
				db_execute('ROLLBACK');
			}
			return false;
		}
		$sequence = 1;
		foreach ($plan as $entry) {
			if (isset($entry['existing'])) {
				$row = $entry['existing'];
				$text = $row['text_format'] == 'Maximum:' ? 'Max average:' : $row['text_format'];
				if ($apply && !db_execute_prepared('UPDATE graph_templates_item SET sequence = ?, text_format = ? WHERE id = ?', array($sequence, $text, $row['id']))) {
					throw new RuntimeException('Unable to update traffic legend');
				}
				$sequence++;
				continue;
			}
			$row = $entry['peak'];
			$source_id = $gid == 0 ? $row['id'] : $row['local_graph_template_item_id'];
			unset($row['id']);
			if (isset($entry['reuse'])) {
				$row['id'] = $entry['reuse'];
			}
			$row['sequence'] = $sequence++;
			$row['hash'] = $gid == 0 ? traffic_legend_peak_hash($row['hash']) : '';
			$row['local_graph_template_item_id'] = $gid == 0 ? 0 : $template_peaks[$source_id];
			$row['text_format'] = str_repeat(' ', 53) . 'Max peak:   ';
			$row['hard_return'] = 'on';
			$id = $apply ? sql_save($row, 'graph_templates_item') : ($entry['reuse'] ?? -$source_id);
			if (!$id) {
				throw new RuntimeException('Unable to add traffic peak');
			}
			if ($gid == 0) {
				$template_peaks[$source_id] = $id;
				$inputs = db_fetch_assoc_prepared('SELECT graph_template_input_id FROM graph_template_input_defs WHERE graph_template_item_id = ?', array($source_id));
				if (!is_array($inputs)) {
					throw new RuntimeException("Unable to read the graph input for template $tid, item $source_id");
				}

				/* leave this template as it is and let the caller go on to the next one */
				if (!$inputs) {
					if ($started) {
						db_execute('ROLLBACK');
					}
					$template_peaks = array();
					print "NOTE: Item $source_id of template $tid has no graph input. The template is left unchanged.\n";

					return false;
				}

				if ($apply) {
					foreach ($inputs as $input) {
						if (!db_execute_prepared('REPLACE INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (?, ?)', array($input['graph_template_input_id'], $id))) {
							throw new RuntimeException('Unable to link traffic peak input');
						}
					}
				}
			}
		}
		if ($started && !db_execute('COMMIT')) {
			throw new RuntimeException('Unable to commit traffic legend');
		}
		return true;
	} catch (Throwable $e) {
		if ($started) {
			db_execute('ROLLBACK');
		}
		throw $e;
	}
}

/** Explicit CLI operation: bounded ID batches and one graph's items at a time. */
function update_interface_traffic_legends($apply = false, $batch_size = 100, $report = null) {
	$hashes = array(
		'5deb0d66c81262843dce5f3861be9966',
		'1742b2066384637022d178cc5072905a',
		'13b47e10b2d5db45707d61851f69c52b',
		'df244b337547b434b486662c3c5c7472',
		'8ad6790c22b693680e041f21d62537ac'
	);
	$batch_size = max(1, min(1000, (int) $batch_size));
	$counts = array('templates' => 0, 'graphs' => 0, 'skipped' => 0);
	foreach ($hashes as $hash) {
		$tid = db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash = ?', array($hash));
		if (!$tid) {
			continue;
		}
		$template_peaks = array();
		$changed = traffic_legend_update_graph($tid, 0, $template_peaks, $apply);
		$counts[$changed ? 'templates' : 'skipped']++;
		if ($report) {
			$report($tid, 0, $changed);
		}
		$after = 0;
		do {
			$graphs = db_fetch_assoc_prepared('SELECT id FROM graph_local WHERE graph_template_id = ? AND id > ? ORDER BY id LIMIT ' . $batch_size, array($tid, $after));
			if (!is_array($graphs)) {
				throw new RuntimeException("Failed to read graphs for template $tid");
			}

			foreach ($graphs as $graph) {
				$after = (int) $graph['id'];
				// A customized template cannot safely supply links to new items.
				$changed = count($template_peaks) === 2 && traffic_legend_update_graph($tid, $after, $template_peaks, $apply);
				$counts[$changed ? 'graphs' : 'skipped']++;
				if ($report) {
					$report($tid, $after, $changed);
				}
			}
		} while (count($graphs) === $batch_size);
	}
	return $counts;
}

/**
 * Displays version information. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_cli_version();
	print "Cacti Traffic Legend Max Peak Update Utility, Version $version, " . COPYRIGHT_YEARS . "\n";
}

/**
 * Displays the usage of the function. Used as part of Cacti's CLI functionality.
 *
 * @return void No value is returned.
 */
function display_help() {
	display_version();

	print "\nusage: update_traffic_legends_max_peak.php [--dry-run | --apply] [--batch-size=N]\n\n";
	print "A utility to show Max average and Max peak on the stock interface traffic Graphs.\n\n";
	print "A short burst can disappear into a longer average.  Max average shows the\n";
	print "highest average (formerly Maximum).  Max peak shows the highest value on the\n";
	print "MAX line for the same period.  Both can match at the polling interval or if\n";
	print "Cacti falls back to AVERAGE because the RRD has no MAX archive.  The polling\n";
	print "interval limits how much detail the Graph can show.\n\n";
	print "Optional:\n";
	print "    --dry-run      - List changes without saving them (default)\n";
	print "    --apply        - Update matching Graph Templates and their existing Graphs\n";
	print "    --batch-size=N - Read 1 to 1000 Graph IDs at a time (default 100)\n\n";
	print "Covers the standard bits/sec, bits/sec (95th), bits/sec (BW), bytes/sec and\n";
	print "bytes/sec (BW) Graph Templates.  New Graphs inherit the updated Graph Template.\n";
	print "Unknown layouts are skipped.  RRD history, Data Sources and polling are unchanged.\n";
	print "This command updates the installed definitions only.  Reimporting a stock\n";
	print "package may restore its original labels.  Preview again after an import.\n\n";
	print "WARNING: Back up the Cacti database and check the preview before using --apply.\n";
	print "Do not edit Graphs or import Graph Templates during the update.  Each Graph\n";
	print "Template and Graph commits separately.  If interrupted, rerun the command to resume.\n\n";
}
