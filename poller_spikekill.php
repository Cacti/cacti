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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require(__DIR__ . '/include/cli_check.php');

ini_set('memory_limit', '-1');

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

global $debug, $start, $seed, $forcerun;

$debug     = false;
$forcerun  = false;
$templates = false;
$kills     = 0;

if (cacti_sizeof($parms)) {
	foreach($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter, 2);
		} else {
			$arg = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-d':
			case '--debug':
				$debug = true;
				break;
			case '--templates':
				$templates = $value;
				break;
			case '-f':
			case '--force':
				$forcerun = true;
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

/* silently end if the registered process is still running, or process table missing */
if (!register_process_start('spikekill', 'master', 0, read_config_option('spikekill_timeout'))) {
	exit(0);
}

print "NOTE: SpikeKill Running\n";

if (!$templates) {
	$templates = db_fetch_cell("SELECT value FROM settings WHERE name='spikekill_templates'");
	if ($templates != '') {
		$templates = explode(',', $templates);
	}
} else {
	$templates = explode(',', $templates);
}

/* templates only need to be valid when a run is due */
$run = timeToRun();

if ($run && !cacti_sizeof($templates)) {
	print "ERROR: No valid Graph Templates selected\n\n";
	unregister_process('spikekill', 'master', 0);
	exit(1);
} elseif ($run) {
	foreach($templates as $template) {
		if (!is_numeric($template)) {
			print "ERROR: Graph Template '" . $template . "' Invalid\n\n";
			unregister_process('spikekill', 'master', 0);
			exit(1);
		}
	}
}

if ($run) {
	/* record the run only once the configuration is known to be valid */
	db_execute_prepared('REPLACE INTO settings (name,value) VALUES ("spikekill_lastrun", ?)', array(time()));

	debug('Starting Spikekill Process');

	$start   = microtime(true);

	$graphs = kill_spikes($templates, $kills);

	$purges = 0;
	if (read_config_option('spikekill_purge') > 0) {
		$purges = purge_spike_backups();
	}

	$end  = microtime(true);

    $cacti_stats = sprintf(
        'Time:%01.4f ' .
        'Graphs:%s ' .
        'Purges:%s ' .
		'Kills:%s',
        round($end-$start,2),
        $graphs,
        $purges,
		$kills);

    /* log to the database */
    db_execute_prepared('REPLACE INTO settings (name,value) VALUES ("stats_spikekill", ?)', array($cacti_stats));

    /* log to the logfile */
    cacti_log('SPIKEKILL STATS: ' . $cacti_stats , true, 'SYSTEM');
}

print "NOTE: SpikeKill Finished\n";

unregister_process('spikekill', 'master', 0);

exit(0);

/**
 * Handles the timetorun. Used as part of Cacti's poller spikekill functionality.
 *
 * @return bool True on success, false otherwise.
 */
function timeToRun() {
	global $forcerun;

	$lastrun   = read_config_option('spikekill_lastrun');
	$frequency = read_config_option('spikekill_batch') * 3600;
	$basetime  = strtotime(read_config_option('spikekill_basetime'));
	$baseupper = $basetime + 300;
	$baselower = $basetime - 300;
	$now       = time();

	debug("LastRun:'$lastrun', Frequency:'$frequency', BaseTime:'" . date('Y-m-d H:i:s', $basetime) . "', BaseUpper:'$baseupper', BaseLower:'$baselower', Now:'" . date('Y-m-d H:i:s', $now) . "'");

	if ($frequency > 0 && ($now - $lastrun > $frequency)) {
		debug("Frequency is '$frequency' Seconds");

		if (empty($lastrun) && ($now < $baseupper) && ($now > $baselower)) {
			debug('Time to Run');
			return true;
		} elseif (($now - $lastrun > $frequency) && ($now < $baseupper) && ($now > $baselower)) {
			debug('Time to Run');
			return true;
		} else {
			debug('Not Time to Run');
			return false;
		}
	} elseif ($forcerun) {
		debug('Force to Run');
		return true;
	} else {
		debug('Not time to Run');
		return false;
	}
}

/**
 * Debug. Used as part of Cacti's poller spikekill functionality.
 *
 * @param mixed $message The message.
 *
 * @return void No value is returned.
 */
function debug($message) {
	global $debug;

	if ($debug) {
		print 'DEBUG: ' . trim($message) . "\n";
	}
}


/**
 * Lists the RRDfiles that Data Sources use, with one query for the whole run.
 *
 * Every spelling of a path counts, and a link leads to the file behind it. When
 * get_data_source_path() refuses a stored path, the Data Source uses a generated
 * path, whose file name ends with the id of the Data Source.
 *
 * @return array|false False when the query failed, or these lists, held in the keys:
 *                     files     - the real paths of the files, in lower case
 *                     names     - the file names of all paths, in lower case
 *                     copied    - the file names of the paths that get_data_source_path() accepts
 *                     generated - the ids of the Data Sources that use a generated path
 */
function get_used_rrdfiles() {
	global $config;

	/* the cast lets the tables have different collations; the first row is always present, so no rows mean that the query failed */
	$rows = db_fetch_assoc('SELECT "" AS path, 0 AS local_data_id
		UNION ALL
		SELECT CAST(data_source_path AS BINARY), local_data_id
		FROM data_template_data
		WHERE local_data_id > 0
		UNION ALL
		SELECT CAST(rrd_path AS BINARY), local_data_id
		FROM poller_item
		WHERE rrd_path != ""');

	if (!is_array($rows) || !cacti_sizeof($rows)) {
		return false;
	}

	$used     = array('files' => array(), 'names' => array(), 'copied' => array(), 'generated' => array());
	$accepted = array();

	foreach ($rows as $row) {
		$stored = (string) $row['path'];

		if (!isset($accepted[$stored])) {
			$path = strpos($stored, '/') === false ? '<path_rra>/' . $stored : $stored;
			$path = str_replace('<path_rra>/', $config['rra_path'] . '/', $path);

			$accepted[$stored] = $stored !== '' && data_source_path_within_rra($path);

			if ($accepted[$stored]) {
				$used['copied'][basename($path)] = true;
			}

			$path = str_replace(array('<path_rra>', '<path_cacti>'), array($config['rra_path'], $config['base_path']), trim($stored));

			/* a backslash separates folders on Windows and can be part of a name elsewhere */
			foreach ($path === '' ? array() : array_unique(array($path, str_replace('\\', '/', $path))) as $file) {
				if (!preg_match('~^(?:[/\\\\]|[a-z]:)~i', $file)) {
					$file = $config['rra_path'] . '/' . $file;
				}

				$used['names'][strtolower(basename($file))] = true;

				$file = realpath($file);

				if ($file !== false) {
					$used['files'][strtolower($file)] = true;
				}
			}
		}

		if (!$accepted[$stored]) {
			$used['generated'][(int) $row['local_data_id']] = true;
		}
	}

	return $used;
}

/**
 * Checks whether the backup folder is the RRA folder, lies in it or holds it.
 *
 * @param string $directory The backup folder.
 *
 * @return bool True when it does, or when one of the folders cannot be found.
 */
function spike_folder_holds_rrdfiles($directory) {
	global $config;

	$folders = array();

	foreach (array($directory, $config['rra_path']) as $folder) {
		$folder = realpath($folder);

		if ($folder === false) {
			return true;
		}

		$folders[] = rtrim(strtolower(str_replace('\\', '/', $folder)), '/') . '/';
	}

	return strpos($folders[0], $folders[1]) === 0 || strpos($folders[1], $folders[0]) === 0;
}

/**
 * Checks whether the number in the name of a file is one that Spikekill gives.
 *
 * Until 1.2.31 it was a decimal random number. Only numbers of nine or ten digits are
 * accepted, which nearly all were, and none that reads as a date or is close to the time
 * of the file, because an administrator can name a copy like that.
 *
 * @param string $seed  The number.
 * @param int    $mtime The modification time of the file.
 *
 * @return bool True when Spikekill can have given the number.
 */
function is_spike_seed($seed, $mtime) {
	if (preg_match('/^[0-9a-f]{16}$/D', $seed)) {
		return true;
	}

	return preg_match('/^[1-9][0-9]{8,9}$/D', $seed) && (int) $seed <= 2147483647 && abs((int) $seed - $mtime) > 86400 &&
		!preg_match('/^20[0-9]{2}(0[1-9]|1[0-2])(0[1-9]|[12][0-9]|3[01])([01][0-9]|2[0-3])$/D', $seed);
}

/**
 * Checks whether a file in the backup folder is one that Spikekill made. The
 * folder is a setting, so it can also hold other files, or be the RRA folder.
 * In case of doubt the file stays: an old backup does less harm than a lost RRDfile.
 *
 * @param string     $filepath The path of the file.
 * @param int        $mtime    The modification time of the file.
 * @param bool       $shared   The result of spike_folder_holds_rrdfiles() for the folder.
 * @param array|null $used     The result of get_used_rrdfiles(), read when a file needs it.
 *
 * @return bool True when Spikekill made the file.
 */
function is_spike_backup($filepath, $mtime, $shared, &$used) {
	$file = basename($filepath);

	if (preg_match('/^(.+)\.(dump|backup|rrd)\.([0-9a-f]+)(\.rrd)?$/D', $file, $matches) && isset($matches[4]) == ($matches[2] == 'backup')) {
		$original = $matches[1] . '.rrd';
		$made     = is_spike_seed($matches[3], $mtime);

		if ($made && $matches[2] == 'dump' && strlen($matches[3]) != 16) {
			$made = strpos((string) @file_get_contents($filepath, false, null, 0, 1024), '<!DOCTYPE rrd') !== false;
		}
	} else {
		/* the first copy has the name of the RRDfile, so among RRDfiles nothing tells it from one */
		$original = '';
		$made     = !$shared && substr($file, -4) == '.rrd';
	}

	if (!$made) {
		return false;
	}

	if ($used === null) {
		$used = get_used_rrdfiles();
	}

	$real = realpath($filepath);

	/* whatever its name is, a file that a Data Source uses is not a copy */
	if ($used === false || $real === false || isset($used['files'][strtolower($real)])) {
		return false;
	}

	if ($original !== '') {
		/* next to RRDfiles, also ask for the RRDfile it was made from, in case the list is not complete */
		return !isset($used['names'][strtolower($file)]) && (!$shared || isset($used['names'][strtolower($original)]));
	}

	if (preg_match('/(?:^|_)([0-9]+)\.rrd$/D', $file, $matches) && isset($used['generated'][(int) $matches[1]])) {
		return false;
	}

	return isset($used['copied'][$file]);
}

/**
 * Handles the purge spike backups. Used as part of Cacti's poller spikekill functionality.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function purge_spike_backups() {
	$directory = read_config_option('spikekill_backupdir');
	$retention = read_config_option('spikekill_purge');

	$purges = 0;
	$used   = null;

	if (empty($retention)) {
		return false;
	}

	$earlytime = time() - $retention;

	if ($directory != '' && is_dir($directory) && is_writable($directory)) {
		$files = array_diff(scandir($directory), array('.', '..'));

		if (cacti_sizeof($files)) {
			$shared = spike_folder_holds_rrdfiles($directory);

			foreach($files as $file) {
				$filepath = $directory . '/' . $file;

				if (is_file($filepath) && !is_link($filepath)) {
					$mtime = filemtime($filepath);

					if ($mtime !== false && $mtime < $earlytime && is_spike_backup($filepath, $mtime, $shared, $used)) {
						if (is_writable($filepath)) {
							unlink($filepath);
							$purges++;
						} else {
							cacti_log('Unable to remove ' . $filepath . ' due to write permissions', 'SPIKES');
						}
					}
				}
			}
		}
	}

	return $purges;
}

/**
 * Handles the kill spikes. Used as part of Cacti's poller spikekill functionality.
 *
 * @param array $templates The templates.
 * @param mixed &$found The found.
 *
 * @return int The resulting integer value.
 */
function kill_spikes($templates, &$found) {
	global $debug, $config;

	$rrdfiles = array_rekey(db_fetch_assoc_prepared('SELECT DISTINCT rrd_path
		FROM graph_templates AS gt
		INNER JOIN graph_templates_item AS gti
		ON gt.id=gti.graph_template_id
		INNER JOIN data_template_rrd AS dtr
		ON gti.task_item_id=dtr.id
		INNER JOIN poller_item AS pi ON pi.local_data_id=dtr.local_data_id
		WHERE gt.id IN (' . implode(',', array_fill(0, cacti_sizeof($templates), '?')) . ')',
		array_values($templates)), 'rrd_path', 'rrd_path');

	if (cacti_sizeof($rrdfiles)) {
		foreach($rrdfiles as $f) {
			debug("Removing Spikes from '$f'");

			$response = exec(cacti_escapeshellcmd(read_config_option('path_php_binary')) . ' -q ' .
				cacti_escapeshellarg($config['base_path'] . '/cli/removespikes.php') . ' --rrdfile=' . cacti_escapeshellarg($f) . ($debug ? ' --debug' : ''));

			if (substr_count($response, 'Spikes Found and Remediated')) {
				$found++;
			}

			debug(str_replace('NOTE: ', '', $response));
		}
	}

	return cacti_sizeof($rrdfiles);
}

/**
 * Displays version information. Used as part of Cacti's poller spikekill functionality.
 *
 * @return void No value is returned.
 */
function display_version() {
	$version = get_cacti_version();
	print "Cacti SpikeKiller Batch Poller, Version $version, " . COPYRIGHT_YEARS . "\n";
}

/**
 * Displays the usage of the function. Used as part of Cacti's poller spikekill functionality.
 *
 * @return void No value is returned.
 */
function display_help() {
	display_version();

	print "\nusage: poller_spikekill.php [--templates=N,N,...] [--force] [--debug]\n\n";
	print "Cacti's SpikeKill batch removal poller.  This poller will remove spikes\n";
	print "in Cacti's RRDfiles based upon the settings maintained in Cacti's database.\n\n";
	print "Optional:\n";
	print "    --templates=N,N,... - Only despike the templates provided.\n";
	print "    --force             - Force running the despiking immediately.\n";
	print "    --debug             - Display verbose output during execution.\n";
}
