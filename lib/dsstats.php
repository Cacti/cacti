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
 * This routine returns all of the RRDfiles know to Cacti so as to be processed when performing
 * the Daily, Weekly, Monthly and Yearly average and peak calculations. Used as part of Cacti's
 * lib functionality.
 *
 * @param int $thread_id (int) The thread to process.
 * @param int $max_threads (int) The maximum number of threads.
 *
 * @return array (mixed) The RRDfile names.
 */
function get_rrdfile_names($thread_id = 1, $max_threads = 1) {
	static $newrows = array();

	/* Stream data sources are written by a receiver and never have poller items */
	$sql_polled = '(pi.local_data_id IS NOT NULL OR di.type_id IN (' . DATA_INPUT_TYPE_STREAM . ', ' . DATA_INPUT_TYPE_STREAM_QUERY . '))';

	/* a Data Source has one poller item for each of its OIDs, but one RRDfile; every worker needs the same order to take its own part */
	$sql = 'SELECT dtd.local_data_id, data_source_path, MAX(rrd_num) AS dsses
		FROM data_template_data AS dtd
		LEFT JOIN poller_item AS pi
		ON pi.local_data_id = dtd.local_data_id
		LEFT JOIN data_input AS di
		ON di.id = dtd.data_input_id
		WHERE ' . $sql_polled . '
		AND data_source_path != ""
		AND dtd.local_data_id != 0
		GROUP BY dtd.local_data_id, data_source_path
		ORDER BY dtd.local_data_id, data_source_path';

	if ($max_threads == 1) {
		return db_fetch_assoc($sql);
	} elseif (cacti_sizeof($newrows)) {
		return isset($newrows[$thread_id]) ? $newrows[$thread_id] : array();
	} else {
		$rows = db_fetch_assoc($sql);

		if (!cacti_sizeof($rows)) {
			return array();
		}

		$dsses_total = array_sum(array_column($rows, 'dsses'));

		$split_size = ceil($dsses_total / $max_threads);

		$thread  = 1;
		$dsses   = 0;
		$newrows = array();

		foreach($rows as $row) {
			$dsses += $row['dsses'];

			if ($dsses > $split_size && $thread < $max_threads) {
				$thread++;
				$dsses = 0;
			}

			$newrows[$thread][] = $row;
		}

		if (isset($newrows[$thread_id])) {
			return $newrows[$thread_id];
		} else {
			return array();
		}
	}
}

/**
 * This simple routine prints a standard message to the console when running in debug mode. Used
 * as part of Cacti's lib functionality.
 *
 * @param string $message (string) The message to display.
 *
 * @return void NULL.
 */
function dsstats_debug($message) {
	global $debug;

	if ($debug) {
		print 'DSSTATS: ' . $message . PHP_EOL;
	}
}

/**
 * This routine is a generic routine that takes an time interval as an input parameter and then,
 * though additional function calls, reads the RRDfiles for the correct information and stores
 * that information into the various database tables. Used as part of Cacti's lib functionality.
 *
 * @param string $interval (string) either 'daily', 'weekly', 'monthly', or 'yearly'.
 * @param string $type (string) the statistics type to store.
 * @param int $thread_id (int) the dsstats parallel thread id.
 *
 * @return void NULL.
 */
function dsstats_get_and_store_ds_avgpeak_values($interval, $type, $thread_id = 1) {
	global $config;

	global $total_user, $total_system, $total_real, $total_dsses;
	global $user_time, $system_time, $real_time, $rrd_files;

	$user_time   = 0;
	$system_time = 0;
	$real_time   = 0;
	$dsses       = 0;

	dsstats_debug(sprintf('Processing %s for Thread %s', $interval, $thread_id));

	$max_threads = read_config_option('dsstats_parallel');
	if (empty($max_threads)) {
		$max_threads = 1;
		set_config_option('dsstats_parallel', '1');
	}

	$rrdfiles   = get_rrdfile_names($thread_id, $max_threads);
	$stats      = array();
	$rrd_files += cacti_sizeof($rrdfiles);

	$use_proxy  = (read_config_option('storage_location') ? true : false);

	/* open a pipe to rrdtool for writing and reading */
	if ($use_proxy) {
		$rrdtool_pipe = rrd_init(false);
	} else {
		$process_pipes = dsstats_rrdtool_init();
		$process = $process_pipes[0];
		$pipes   = $process_pipes[1];
	}

	if (cacti_sizeof($rrdfiles)) {
		foreach ($rrdfiles as $file) {
			$dsses += $file['dsses'];

			$local_data_id = $file['local_data_id'];

			if ($file['data_source_path'] != '') {
				/* resolve through get_data_source_path() so the RRA containment check applies here too */
				$rrdfile = get_data_source_path($local_data_id, true);

				$stats[$file['local_data_id']] = dsstats_obtain_data_source_avgpeak_values($local_data_id, $rrdfile, $interval, $pipes);
			} else {
				$data_source_name = db_fetch_cell_prepared('SELECT name_cache
					FROM data_template_data
					WHERE local_data_id = ?',
					array($file['local_data_id']));

				cacti_log("WARNING: Data Source '$data_source_name' is damaged and contains no path.  Please delete and re-create both the Graph and Data Source.", false, 'DSSTATS');
			}
		}
	}

	if ($use_proxy) {
		rrd_close($rrdtool_pipe);
	} else {
		dsstats_rrdtool_close($process);
	}

	dsstats_write_buffer($stats, $interval);

	if (!empty($type)) {
		$total_user   += $user_time;
		$total_system += $system_time;
		$total_real   += $real_time;
		$total_dsses  += $dsses;

		set_config_option('dsstats_rrd_system_'  . $type . '_' . $thread_id, $total_system);
		set_config_option('dsstats_rrd_user_'    . $type . '_' . $thread_id, $total_user);
		set_config_option('dsstats_rrd_real_'    . $type . '_' . $thread_id, $total_real);
		set_config_option('dsstats_total_rrds_'  . $type . '_' . $thread_id, $rrd_files);
		set_config_option('dsstats_total_dsses_' . $type . '_' . $thread_id, $total_dsses);
	}
}

/**
 * This routine provide bulk database insert services to the various tables that store the average
 * and peak information for Data Sources. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$stats_array (mixed) A multi dimensional array keyed by the local_data_id that
 *   contains both the average and max values for each internal RRDfile Data Source.
 * @param string $interval (string) 'daily', 'weekly', 'monthly', and 'yearly'. Used for
 *   determining the table to update during the dumping of the buffer.
 *
 * @return void NULL.
 */
/**
 * Validates and formats a numeric metric value for SQL bulk inserts.
 *
 * @param mixed $value Raw metric value.
 *
 * @return string Safe SQL literal (numeric string or NULL).
 */
function dsstats_format_sql_numeric($value) {
	if ($value === null || $value === '' || $value === '-') {
		return 'NULL';
	}

	if (is_int($value) || is_float($value)) {
		return is_finite((float) $value) ? (string) $value : 'NULL';
	}

	if (!is_string($value)) {
		return 'NULL';
	}

	$trimmed = trim($value);
	if ($trimmed === '' || $trimmed === '-' || strcasecmp($trimmed, 'U') === 0 || strcasecmp($trimmed, 'NaN') === 0 || strcasecmp($trimmed, '-nan') === 0 || strcasecmp($trimmed, 'NULL') === 0) {
		return 'NULL';
	}

	if (is_numeric($trimmed)) {
		$float_val = (float) $trimmed;
		return is_finite($float_val) ? $trimmed : 'NULL';
	}

	return 'NULL';
}

function dsstats_write_buffer(&$stats_array, $interval) {
	if (!in_array($interval, array('daily', 'weekly', 'monthly', 'yearly'), true)) {
		return;
	}

	/* initialize some variables */
	$sql_prefix = "INSERT INTO data_source_stats_$interval (local_data_id, rrd_name, average, peak) VALUES";
	$sql_suffix = ' ON DUPLICATE KEY UPDATE average=VALUES(average), peak=VALUES(peak)';
	$overhead   = strlen($sql_prefix) + strlen($sql_suffix);
	$outbuf     = '';
	$out_length = 0;
	$i          = 1;
	$max_packet = '264000';

	/* don't attempt to process an empty array */
	if (cacti_sizeof($stats_array)) {
		foreach($stats_array as $local_data_id => $stats) {
			/* some additional sanity checking */
			if (is_array($stats) && cacti_sizeof($stats)) {
				foreach($stats as $rrd_name => $avgpeak_stats) {
					$avg = dsstats_format_sql_numeric(isset($avgpeak_stats['AVG']) ? $avgpeak_stats['AVG'] : null);
					$max = dsstats_format_sql_numeric(isset($avgpeak_stats['MAX']) ? $avgpeak_stats['MAX'] : null);
					$row = ($i == 1 ? ' ':', ') . '(' . (int) $local_data_id . ',' .
						db_qstr((string) $rrd_name) . ',' .
						$avg . ',' .
						$max . ')';

					/* count only the row just appended to the batch */
					$outbuf     .= $row;
					$out_length += strlen($row);

					if (($out_length + $overhead) > $max_packet) {
						db_execute($sql_prefix . $outbuf . $sql_suffix);

						$outbuf     = '';
						$out_length = 0;
						$i          = 1;
					} else {
						$i++;
					}
				}
			}
		}
	}

	/* flush the buffer if it still has elements in it */
	if ($out_length > 0) {
		db_execute($sql_prefix . $outbuf . $sql_suffix);
	}
}

/**
 * This routine, given the rrdfile name, interval and RRDtool process pipes, will obtain the
 * average a peak values from the RRDfile. It does this in two steps: 1) It first reads the
 * RRDfile's information header to obtain all of the internal data source names, poller interval
 * and consolidation functions. 2) Based upon the available consolidation functions, it then grabs
 * either AVERAGE, and MAX, or just AVERAGE in the case where the MAX consolidation function is
 * not included in the RRDfile, and then proceeds to gather data from the RRDfile for the time
 * period in question. It allows RRDtool to select the RRA to use by simply limiting the number of
 * rows to be returned to the default. Once it has all of the information from the RRDfile. It
 * then decomposes the resulting XML file to its components and then calculates the AVERAGE and
 * MAX values from that data and returns an array to the calling function for storage into the
 * respective database table. Used as part of Cacti's lib functionality.
 *
 * @param int $local_data_id (string) The rrdfile to process.
 * @param string $rrdfile (string) The rrdfile to process.
 * @param string $interval (string) The interval type to process.
 * @param mixed &$pipes (resource) Pipes to the background RRDtool process.
 *
 * @return array (mixed) An array of AVERAGE, and MAX values in an RRDfile by Data Source name.
 */
function dsstats_obtain_data_source_avgpeak_values($local_data_id, $rrdfile, $interval, &$pipes) {
	global $config, $user_time, $system_time, $real_time;

	$use_proxy = (read_config_option('storage_location') ? true : false);

	if (!cacti_rrdtool_valid_path($rrdfile)) {
		cacti_log("ERROR: Invalid RRD file path for DSStats local_data_id: $local_data_id, path: " . cacti_log_safe_value($rrdfile) . '.', false, 'DSSTATS');

		return [];
	}

	if ($use_proxy) {
		$file_exists = rrdtool_execute_path_command('file_exists', $rrdfile, '', true, RRDTOOL_OUTPUT_BOOLEAN, false, 'DSSTATS');
	} else {
		clearstatcache();
		$file_exists = file_exists($rrdfile);
	}

	/* don't attempt to get information if the file does not exist */
	if ($file_exists) {
		/* high speed or snail speed */
		if ($use_proxy) {
			$info = rrdtool_execute_path_command('info', $rrdfile, '', false, RRDTOOL_OUTPUT_STDOUT, false, 'DSSTATS');
		} else {
			$cmd_line = rrdtool_build_path_command('info', $rrdfile);

			if ($cmd_line === false) {
				return [];
			}

			$info = dsstats_rrdtool_execute($cmd_line, $pipes);
		}

		/* don't do anything if RRDfile did not return data */
		if ($info != '') {
			$info_array = explode("\n", $info);

			$average = false;
			$max     = false;
			$dsnames = array();

			/* figure out what is in this RRDfile.  Assume CF Uniformity as Cacti does not allow async rrdfiles.
			 * also verify the consolidation functions in the RRDfile for average and max calculations.
			 */
			if (cacti_sizeof($info_array)) {
				foreach ($info_array as $line) {
					if (substr_count($line, 'ds[')) {
						$parts  = explode(']', $line);
						$parts2 = explode('[', $parts[0]);

						$dsnames[trim($parts2[1])] = 1;
					} elseif (substr_count($line, '.cf')) {
						$parts = explode('=', $line);

						if (substr_count($parts[1], 'AVERAGE')) {
							$average = true;
						} elseif (substr_count($parts[1], 'MAX')) {
							$max = true;
						}
					} elseif (substr_count($line, 'step')) {
						$parts = explode('=', $line);

						$poller_interval = trim($parts[1]);
					}
				}
			}

			/* create the command syntax to get data */
			/* assume that an RRDfile has not more than 62 data sources */
			$defs     = 'abcdefghijklmnopqrstuvwxyz012345789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
			$i        = 0;
			$j        = 0;
			$def      = '';
			$command  = '';
			$dsvalues = array();

			/* escape the file name if on Windows */
			if ($config['cacti_server_os'] != 'unix') {
				$rrdfile = str_replace(':', '\\:', $rrdfile);
			}

			/* setup the graph command by parsing through the internal data source names */
			if (cacti_sizeof($dsnames)) {
				foreach ($dsnames as $dsname => $present) {
					if (!cacti_rrdtool_valid_ds_name($dsname)) {
						cacti_log("ERROR: Invalid RRD data source name for DSStats local_data_id: $local_data_id, name: " . cacti_log_safe_value($dsname) . '.', false, 'DSSTATS');

						return [];
					}

					if ($average) {
						$def .= 'DEF:' . $defs[$j] . $defs[$i] . '="' . $rrdfile . '":' . $dsname . ':AVERAGE ';
						$command .= ' VDEF:' . $defs[$j] . $defs[$i] . '_out=' . $defs[$j] . $defs[$i] . ',AVERAGE PRINT:' . $defs[$j] . $defs[$i] . '_out:%lf';
						$i++;
					}

					if ($max) {
						$def .= 'DEF:' . $defs[$j] . $defs[$i] . '="' . $rrdfile . '":' . $dsname . ':MAX ';
						$command .= ' VDEF:' . $defs[$j] . $defs[$i] . '_out=' . $defs[$j] . $defs[$i] . ',MAXIMUM PRINT:' . $defs[$j] . $defs[$i] . '_out:%lf';
						$i++;
					}

					if ($i > 50) {
						$j++;
						$i = 0;
					}
				}
			}

			/* change the interval to something RRDtool understands, and note its longest length */
			$seconds = 86400;

			switch($interval) {
				case 'daily':
					$interval = 'day';
					break;
				case 'weekly':
					$interval = 'week';
					$seconds  = 7 * 86400;
					break;
				case 'monthly':
					$interval = 'month';
					$seconds  = 31 * 86400;
					break;
				case 'yearly':
					$interval = 'year';
					$seconds  = 366 * 86400;
					break;
			}

			/**
			 * RRDtool reads the RRA whose resolution best matches one pixel, and
			 * a graph is 400 pixels wide by default, about 1512 seconds a pixel
			 * for a week.  One pixel per step selects the finest RRA that still
			 * covers the whole range.  Nothing is drawn, so the width is free.
			 */
			$step = (isset($poller_interval) && intval($poller_interval) > 0 ? intval($poller_interval) : 300);
			$width = ceil($seconds / $step);

			/* now execute the graph command */
			$stats_cmd = 'graph x --start now-1' . $interval . ' --end now --width=' . $width . ' ' . trim($def) . ' ' . trim($command);

			//print $stats_cmd . PHP_EOL;

			if ($use_proxy) {
				$xport_data = rrdtool_execute($stats_cmd, false, RRDTOOL_OUTPUT_STDOUT, false, 'DSSTATS');
			} else {
				$xport_data = dsstats_rrdtool_execute($stats_cmd, $pipes);
			}

			$position = array();
			$position[] = array('RETURN' => 'RETURN');

			/* initialize the array of return values */
			foreach($dsnames as $dsname => $present) {
				$dsvalues[$dsname]['AVG'] = 0;
				$dsvalues[$dsname]['MAX'] = 0;

				if ($average) {
					$position[] = array($dsname => 'AVG');
				}

				if ($max) {
					$position[] = array($dsname => 'MAX');
				}
			}

			/* process the xport array and return average and peak values */
			if ($xport_data != '') {
				$xport_array = explode("\n", $xport_data);
				//print_r($xport_array);

				if (cacti_sizeof($xport_array)) {
					foreach($xport_array as $index => $line) {
						if ($line == '') {
							continue;
						}

						if ($index > 0) {
							// Catch the last line
							if (substr($line, 0, 2) == 'OK') {
								$line  = trim($line, ' OK');
								$parts = explode(' ', $line);
								//print $line . PHP_EOL;

								foreach($parts as $line) {
									$sparts = explode(':', $line);

									switch($sparts[0]) {
										case 'u':
											$user_time = $sparts[1];
											break;
										case 's':
											$system_time = $sparts[1];
											break;
										case 'r':
											$real_time = $sparts[1];
											break;
									}
								}

								break;
							} else {
								$trimmed_line = trim($line);
								if (stripos($trimmed_line, 'ERROR:') === 0) {
									continue;
								}

								if (is_numeric($trimmed_line) ||
									strcasecmp($trimmed_line, 'nan') === 0 ||
									strcasecmp($trimmed_line, '-nan') === 0 ||
									strcasecmp($trimmed_line, 'u') === 0) {
									if (isset($position[$index]) && cacti_sizeof($position[$index])) {
										foreach($position[$index] as $dsname => $stat) {
											$dsvalues[$dsname][$stat] = $trimmed_line;
										}
									}
								}
							}
						}
					}

					return $dsvalues;
				}
			}
		}
	} elseif (($interval == 'daily') || ($interval == 'day')) {
		// only alarm if performing the 'daily' averages
		cacti_log("WARNING: File does not exist!  DS[$local_data_id], FILE[" . $rrdfile . ']', false, 'DSSTATS');
	}
}

/**
 * Provides generic timing message to both the Cacti log and the settings table so that the
 * statistics can be graphed as well. Used as part of Cacti's lib functionality.
 *
 * @param string $type (string) the type of statistics to log, either 'HOURLY', 'DAILY', 'BOOST'
 *   or 'MAJOR'.
 *
 * @return void NULL.
 */
function dsstats_log_statistics($type) {
	global $start;

	dsstats_debug($type);

	if ($type == 'HOURLY') {
		$sub_type = '';
	} elseif ($type == 'MAJOR') {
		$sub_type = 'dchild';
	} elseif ($type == 'DAILY') {
		$sub_type = 'child';
	} elseif ($type == 'BOOST') {
		$sub_type = 'bchild';
	}

	/* take time and log performance data */
	$end = microtime(true);

	if ($sub_type != '') {
		$rrd_user = db_fetch_cell_prepared('SELECT SUM(value)
			FROM settings
			WHERE name LIKE ?',
			['dsstats_rrd_user_%' . $sub_type . '%']);

		$rrd_system = db_fetch_cell_prepared('SELECT SUM(value)
			FROM settings
			WHERE name LIKE ?',
			['dsstats_rrd_system_%' . $sub_type . '%']);

		$rrd_real = db_fetch_cell_prepared('SELECT SUM(value)
			FROM settings
			WHERE name LIKE ?',
			['dsstats_rrd_real_%' . $sub_type . '%']);

		$rrd_files = db_fetch_cell_prepared('SELECT SUM(value)
			FROM settings
			WHERE name LIKE ?',
			['dsstats_total_rrds_%' . $sub_type . '%']);

		$dsses = db_fetch_cell_prepared('SELECT SUM(value)
			FROM settings
			WHERE name LIKE ?',
			['dsstats_total_dsses_%' . $sub_type . '%']);

		$processes  = read_config_option('dsstats_parallel');

		$cacti_stats = sprintf('Time:%01.2f Type:%s Threads:%s RRDfiles:%s DSSes:%s RRDUser:%01.2f RRDSystem:%01.2f RRDReal:%01.2f', $end - $start, $type, $processes, $rrd_files, $dsses, $rrd_user, $rrd_system, $rrd_real);

		db_execute("DELETE FROM settings
			WHERE name LIKE 'dsstats_rrd_%$sub_type%'
			OR name LIKE 'dsstats_total_rrds%_$sub_type%'
			OR name LIKE 'dsstats_total_dsses%_$sub_type%'");
	} else {
		$cacti_stats = sprintf('Time:%01.2f Type:%s', $end-$start, $type);
	}

	/* take time and log performance data */
	$start = microtime(true);

	/* log to the database */
	set_config_option('stats_dsstats_' . $type, $cacti_stats);

	/* log to the logfile */
	cacti_log('DSSTATS STATS: ' . $cacti_stats , true, 'SYSTEM');
}

/**
 * Logs dsstats child process information. Used as part of Cacti's lib functionality.
 *
 * @param string $type (string) The type of child, MAJOR, DAILY, BOOST.
 * @param int $thread_id (int) The parallel thread id.
 * @param float $total_time (int) The total time to collect date.
 *
 * @return void NULL.
 */
function dsstats_log_child_stats($type, $thread_id, $total_time) {
	$rrd_user = db_fetch_cell_prepared('SELECT SUM(value)
		FROM settings
		WHERE name LIKE ?',
		['dsstats_rrd_user_%' . $type . '_' . $thread_id . '%']);

	$rrd_system = db_fetch_cell_prepared('SELECT SUM(value)
		FROM settings
		WHERE name LIKE ?',
		['dsstats_rrd_system_%' . $type . '_' . $thread_id . '%']);

	$rrd_real = db_fetch_cell_prepared('SELECT SUM(value)
		FROM settings
		WHERE name LIKE ?',
		['dsstats_rrd_real_%' . $type . '_' . $thread_id . '%']);

	$rrd_files = db_fetch_cell_prepared('SELECT SUM(value)
		FROM settings
		WHERE name LIKE ?',
		['dsstats_total_rrds_%' . $type . '_' . $thread_id . '%']);

	$dsses = db_fetch_cell_prepared('SELECT SUM(value)
		FROM settings
		WHERE name LIKE ?',
		['dsstats_total_dsses_%' . $type . '_' . $thread_id . '%']);

	$cacti_stats = sprintf('Time:%01.2f Type:%s ProcessNumber:%s RRDfiles:%s DSSes:%s RRDUser:%01.2f RRDSystem:%01.2f RRDReal:%01.2f', $total_time, strtoupper($type), $thread_id, $rrd_files, $dsses, $rrd_user, $rrd_system, $rrd_real);

	cacti_log('DSSTATS CHILD STATS: ' . $cacti_stats, true, 'SYSTEM');
}

/**
 * This routine logs all PHP error transactions to make sure they are properly logged. Used as
 * part of Cacti's lib functionality.
 *
 * @param int $errno (int) The errornum reported by the system.
 * @param string $errmsg (string) The error message provides by the error.
 * @param string $filename (string) The filename that encountered the error.
 * @param int $linenum (int) The line number where the error occurred.
 * @param array $vars (mixed) The current state of PHP variables.
 *
 * @return bool (bool) always returns true for some reason.
 */
function dsstats_error_handler($errno, $errmsg, $filename, $linenum, $vars = []) {
	if (read_config_option('log_verbosity') >= POLLER_VERBOSITY_DEBUG) {
		/* define all error types */
		$errortype = array(
			E_ERROR             => 'Error',
			E_WARNING           => 'Warning',
			E_PARSE             => 'Parsing Error',
			E_NOTICE            => 'Notice',
			E_CORE_ERROR        => 'Core Error',
			E_CORE_WARNING      => 'Core Warning',
			E_COMPILE_ERROR     => 'Compile Error',
			E_COMPILE_WARNING   => 'Compile Warning',
			E_USER_ERROR        => 'User Error',
			E_USER_WARNING      => 'User Warning',
			E_USER_NOTICE       => 'User Notice'
		);

		/* E_STRICT was deprecated in PHP 8.4 and is never emitted on 8.4+ */
		if (version_compare(PHP_VERSION, '8.4', '<')) {
			$errortype[E_STRICT] = 'Runtime Notice';
		}

		if (defined('E_RECOVERABLE_ERROR')) {
			$errortype[E_RECOVERABLE_ERROR] = 'Catchable Fatal Error';
		}

		/* create an error string for the log */
		$err = "ERRNO:'"  . $errno   . "' TYPE:'"    . $errortype[$errno] .
			"' MESSAGE:'" . $errmsg  . "' IN FILE:'" . $filename .
			"' LINE NO:'" . $linenum . "'";

		// let's ignore some lesser issues
		if (substr_count($errmsg, 'date_default_timezone')) {
			return;
		}

		if (substr_count($errmsg, 'Only variables')) {
			return;
		}

		// log the error to the Cacti log
		cacti_log('PROGERR: ' . $err, false, 'DSSTATS');
	}

	return;
}

/**
 * This routine runs in parallel with the cacti poller and populates the last and cache tables. On
 * larger systems, it should be noted that the memory overhead for the global arrays, $ds_types,
 * $ds_last, $ds_multi could be serval hundred megabytes. So, this should be kept in mind when
 * running the sizing your system. The routine basically loads those 4 structures into memory, and
 * then uses them to determine what should be stored in both the Cache and the Last tables. The 4
 * structures contain the following information: $ds_types - The type of data source, keyed by the
 * local_data_id and the rrd_name stored inside of the RRDfile. $ds_last - For the COUNTER, and
 * DERIVE DS types, the last measured and stored value. $ds_multi - For Multi Part responses,
 * stores the mapping of the Data Input Fields to the Internal RRDfile DS names. The routine loops
 * through all poller output items and makes decisions relative to the output that should be
 * stored into the two tables, and then bulk inserts that information once all poller items have
 * been processed. The purpose for loading then entire structures into memory at one time is to
 * reduce the latency related to multiple database calls. The author believed that PHP's array
 * hashing algorithms would be as fast, if not faster, than MySQL, when considering the
 * transaction overhead and therefore chose this method. Used as part of Cacti's lib
 * functionality.
 *
 * @param mixed &$rrd_update_array (mixed) The output from the poller output table to be processed by
 *   dsstats.
 *
 * @return void NULL.
 */
function dsstats_poller_output(&$rrd_update_array) {
	global $config;

	static $ds_multi = array();

	/* suppress warnings */
	if (defined('E_DEPRECATED')) {
		error_reporting(E_ALL ^ E_DEPRECATED);
	} else {
		error_reporting(E_ALL);
	}

	/* install the dsstats error handler */
	set_error_handler('dsstats_error_handler');

	/* do not make any calculations unless enabled */
	if (read_config_option('dsstats_enable') == 'on') {
		if (cacti_sizeof($rrd_update_array) > 0) {
			/* we will assume a smaller than the max packet size.  This would appear to be around the sweat spot. */
			$max_packet       = '264000';

			/* initialize some variables related to the DB inserts */
			$outbuf           = '';
			$sql_cache_prefix = 'INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, `value`) VALUES';
			$sql_last_prefix  = 'INSERT INTO data_source_stats_hourly_last (local_data_id, rrd_name, `value`, calculated) VALUES';
			$sql_suffix       = ' ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)';
			$sql_last_suffix  = ' ON DUPLICATE KEY UPDATE `value`=VALUES(`value`), `calculated`=VALUES(`calculated`)';
			$overhead         = strlen($sql_cache_prefix) + strlen($sql_suffix);
			$overhead_last    = strlen($sql_last_prefix) + strlen($sql_last_suffix);

			/**
			 * Two Data Sources can use the same name with a different type, step or
			 * maximum, so the properties and the last value belong to the pair of
			 * Data Source and name.
			 */
			$ds_types = array();
			$ds_lasts = array();

			$local_data_ids = array_unique(array_map('intval', array_column($rrd_update_array, 'local_data_id')));

			foreach (array_chunk($local_data_ids, 1000) as $chunk) {
				$rows = db_fetch_assoc('SELECT SQL_NO_CACHE dtr.local_data_id, dtr.data_source_name,
					dtr.data_source_type_id, dtd.rrd_step, dtr.rrd_maximum
					FROM data_template_rrd AS dtr
					INNER JOIN data_template_data AS dtd
					ON dtd.local_data_id = dtr.local_data_id
					WHERE dtr.local_data_id IN (' . implode(', ', $chunk) . ')');

				if (cacti_sizeof($rows)) {
					foreach ($rows as $row) {
						$ds_types[$row['local_data_id']][$row['data_source_name']] = $row;
					}
				}

				/* not joined by name, as the two name columns can have different collations */
				$rows = db_fetch_assoc('SELECT SQL_NO_CACHE local_data_id, rrd_name, `value`
					FROM data_source_stats_hourly_last
					WHERE local_data_id IN (' . implode(', ', $chunk) . ')');

				if (cacti_sizeof($rows)) {
					foreach ($rows as $row) {
						$ds_lasts[$row['local_data_id']][strtolower($row['rrd_name'])] = $row['value'];
					}
				}
			}

			/* make the association between the multi-part name value pairs and the RRDfile internal
			 * data source names.
			 */
			if (!cacti_sizeof($ds_multi)) {
				$ds_multi = array_rekey(
					db_fetch_assoc('SELECT DISTINCT data_name, data_source_name
						FROM graph_templates_item AS gti
						INNER JOIN data_template_rrd AS dtr
						ON gti.task_item_id = dtr.id
						INNER JOIN data_input_fields AS dif
						ON dif.id = dtr.data_input_field_id
						WHERE dtr.data_input_field_id != 0'),
					'data_name', 'data_source_name'
				);
			}

			/* required for updating tables */
			$cache_i      = 1;
			$last_i       = 1;
			$out_length   = 0;
			$last_length  = 0;
			$lastbuf      = '';
			$cachebuf     = '';

			/* process each array */
			$n = 1;
			foreach($rrd_update_array as $data_source) {
				if (isset($data_source['times'])) {
					foreach($data_source['times'] as $time => $sample) {
						foreach($sample as $ds => $value) {
							$result['local_data_id'] = $data_source['local_data_id'];
							$result['rrd_name']      = $ds;
							$result['time']          = date('Y-m-d H:i:s', $time);

							if (is_numeric($value)) {
								$result['output'] = $value;
							} elseif ($value == 'U' || strtolower($value) == 'nan') {
								$result['output'] = 'NULL';
							} else {
								$result['output'] = 'NULL';

								cacti_log('ERROR: Output from local_data_id ' .
									$data_source['local_data_id'] .
									", for RRDfile DS Name '$ds', is invalid.  " .
									"It outputs was : '" . $value . "'. " .
									'Please check your script or data input method for errors.');
							}

							$currentval = 'NULL';
							$lastval    = '';

							if (!isset($ds_types[$data_source['local_data_id']][$ds])) {
								/* not found by the exact name, so let the database compare it */
								$row = db_fetch_row_prepared('SELECT dtr.data_source_type_id, dtd.rrd_step, dtr.rrd_maximum
									FROM data_template_rrd AS dtr
									INNER JOIN data_template_data AS dtd
									ON dtd.local_data_id = dtr.local_data_id
									WHERE dtr.local_data_id = ?
									AND dtr.data_source_name = ?
									LIMIT 1',
									array($data_source['local_data_id'], $ds));

								if (!cacti_sizeof($row)) {
									$row = array('data_source_type_id' => '', 'rrd_step' => 0, 'rrd_maximum' => 'U');
								}

								$ds_types[$data_source['local_data_id']][$ds] = $row;
							}

							$ds_key = strtolower($ds);

							$polling_interval = $ds_types[$data_source['local_data_id']][$ds]['rrd_step'];
							$ds_type          = $ds_types[$data_source['local_data_id']][$ds]['data_source_type_id'];
							$max_value        = $ds_types[$data_source['local_data_id']][$ds]['rrd_maximum'];
							$ds_last          = isset($ds_lasts[$data_source['local_data_id']][$ds_key]) ? $ds_lasts[$data_source['local_data_id']][$ds_key] : '';

							switch ($ds_type) {
							case 2:	// COUNTER
							case 6:	// DCOUNTER
								if ($ds_last == '' || $ds_last == 'NULL') {
									$currentval = 'NULL';
								} elseif ($result['output'] == 'NULL') {
									$currentval = 'NULL';
								} elseif ($result['output'] >= $ds_last) {
									/* everything is normal */
									$currentval = $result['output'] - $ds_last;
								} else {
									/**
									 * Possible overflow, see if its 32bit or 64bit.  A counter
									 * wraps at 2^n, so the delta is 2^n - last + current.  2^64
									 * is a float, and subtracting the last value first keeps the
									 * small delta of a real wrap exact.  RRDtool's COUNTER type
									 * adds 2^32 - 1 (or 2^64 - 1) instead, so after a wrap this
									 * value is one count above the rate RRDtool stores.
									 */
									if ($ds_last > 4294967295) {
										$currentval = (pow(2, 64) - $ds_last) + $result['output'];
									} else {
										$currentval = (pow(2, 32) - $ds_last) + $result['output'];
									}

									if ($max_value != 'U' && $currentval > $max_value) {
										$currentval = 'NULL';
									}
								}

								/* a Data Source without a step has no rate */
								if ($polling_interval <= 0) {
									$currentval = 'NULL';
								}

								if ($currentval != 'NULL') {
									$currentval = $currentval / $polling_interval;

									if ($ds_type == 6) {
										$currentval = round($currentval, 0);
									}
								}

								$lastval = $result['output'];

								if ($ds_type == 6 && $lastval != 'NULL') {
									$lastval = round($lastval, 0);
								}

								/* the next sample in this batch starts from this one */
								$ds_lasts[$result['local_data_id']][$ds_key] = ($lastval == 'NULL' ? '' : $lastval);

								break;
							case 3:	// DERIVE
							case 7:	// DDERIVE
								if ($ds_last == '') {
									$currentval = 'NULL';
								} elseif ($result['output'] != 'NULL' && $polling_interval > 0) {
									$currentval = ($result['output'] - $ds_last) / $polling_interval;

									if ($ds_type == 7) {
										$currentval = round($currentval, 0);
									}
								} else {
									$currentval = 'NULL';
								}

								$lastval = $result['output'];

								if ($ds_type == 7 && $lastval != 'NULL') {
									$lastval = round($lastval, 0);
								}

								/* the next sample in this batch starts from this one */
								$ds_lasts[$result['local_data_id']][$ds_key] = ($lastval == 'NULL' ? '' : $lastval);

								break;
							case 4:	// ABSOLUTE
								if ($result['output'] != 'NULL' &&
									$result['output'] != 'U' &&
									strtolower($result['output']) != 'nan') {
									$currentval = abs($result['output']);
									$lastval    = $currentval;
								} else {
									$currentval = 'NULL';
									$lastval    = $currentval;
								}

								break;
							case 1:	// GAUGE
								if ($result['output'] != 'NULL' &&
									$result['output'] != 'U' &&
									strtolower($result['output']) != 'nan') {
									$currentval = $result['output'];
									$lastval    = $result['output'];
								} else {
									$currentval = 'NULL';
									$lastval    = $currentval;
								}

								break;
							default:
								cacti_log("WARNING: Unknown RRDtool Data Type '" . $ds_type . "', For '" . $result['rrd_name'] . "'", false, 'DSSTATS');

								break;
							}

							/* when doing bulk inserts, the second record is different */
							if ($cache_i == 1) {
								$cache_delim = ' ';
							} else {
								$cache_delim = ', ';
							}

							if ($last_i == 1) {
								$last_delim = ' ';
							} else {
								$last_delim = ', ';
							}

							$currentval = dsstats_format_sql_numeric($currentval);

							/* setup the output buffer for the cache first, counting only the row just appended */
							$row =
								$cache_delim . '(' .
								(int) $result['local_data_id'] . ', ' .
								db_qstr((string) $result['rrd_name']) . ', ' .
								db_qstr((string) $result['time']) . ', ' .
								$currentval . ')';

							$cachebuf   .= $row;
							$out_length += strlen($row);

							/* now do the last value, if applicable */
							if ($lastval != '') {
								$safe_lastval = dsstats_format_sql_numeric($lastval);
								$row =
									$last_delim . '(' .
									(int) $result['local_data_id'] . ', ' .
									db_qstr((string) $result['rrd_name']) . ', ' .
									$safe_lastval . ', ' .
									$currentval . ')';

								$lastbuf     .= $row;
								$last_length += strlen($row);
								$last_i++;
							}

							/* if we exceed our output buffer, it's time to write */
							if ((($out_length + $overhead) > $max_packet) ||
								(($last_length + $overhead_last) > $max_packet )) {
								db_execute($sql_cache_prefix . $cachebuf . $sql_suffix);

								if ($last_i > 1) {
									db_execute($sql_last_prefix . $lastbuf . $sql_last_suffix);
								}

								$cachebuf     = '';
								$lastbuf      = '';
								$out_length   = 0;
								$last_length  = 0;
								$cache_i      = 1;
								$last_i       = 1;
							} else {
								$cache_i++;
							}

							$n++;

							if (($n % 1000) == 0) {
								print '.';
							}
						}
					}
				}
			}

			if ($cache_i > 1) {
				db_execute($sql_cache_prefix . $cachebuf . $sql_suffix);
			}

			if ($last_i > 1) {
				db_execute($sql_last_prefix . $lastbuf . $sql_last_suffix);
			}
		}
	}

	/* restore original error handler */
	restore_error_handler();
}

/**
 * This routine accommodates mass updates after the boost process has completed. The use of boost
 * will require boost version 2.5 or above. The idea if that daily averages will be updated on the
 * boost cycle. Used as part of Cacti's lib functionality.
 *
 * @return void NULL.
 */
function dsstats_boost_bottom() {
	global $config;

	if (read_config_option('dsstats_enable') == 'on') {
		include_once($config['base_path'] . '/lib/rrd.php');

		/* run the daily stats. log to database to prevent secondary runs */
		set_config_option('dsstats_last_daily_run_time', date('Y-m-d G:i:s', time()));

		/* run the daily stats, one bchild per thread collects each slice */
		dsstats_launch_children('bmaster');

		/* Wait for all processes to continue */
		while ($running = dsstats_processes_running('bmaster')) {
			dsstats_debug(sprintf('%s Processes Running, Sleeping for 2 seconds.', $running));
			sleep(2);
		}

		dsstats_log_statistics('DAILY');
	}
}

/**
 * This routine increases/decreases the memory available for the script It is divided into two
 * functions as the main dsstats poller calls this function directly as opposed to the call during
 * the processing of poller output in the main cacti poller. Used as part of Cacti's lib
 * functionality.
 *
 * @return void NULL.
 */
function dsstats_memory_limit() {
	ini_set('memory_limit', read_config_option('dsstats_poller_mem_limit') . 'M');
}

/**
 * This routine launches the main dsstats poller so that it might calculate the Hourly, Daily,
 * Weekly, Monthly, and Yearly averages. It is forked independently to the Cacti poller after all
 * polling has finished. Used as part of Cacti's lib functionality.
 *
 * @return void NULL.
 */
function dsstats_poller_bottom () {
	global $config;

	if (read_config_option('dsstats_enable') == 'on') {
		include_once($config['library_path'] . '/poller.php');

		chdir($config['base_path']);

		$command_string = read_config_option('path_php_binary');
		if (read_config_option('path_dsstats_log') != '') {
			if ($config['cacti_server_os'] == 'unix') {
				$extra_args = '-q ' . $config['base_path'] . '/poller_dsstats.php >> ' . cacti_escapeshellarg(read_config_option('path_dsstats_log')) . ' 2>&1';
			} else {
				$extra_args = '-q ' . $config['base_path'] . '/poller_dsstats.php >> ' . cacti_escapeshellarg(read_config_option('path_dsstats_log'));
			}
		} else {
			$extra_args = '-q ' . $config['base_path'] . '/poller_dsstats.php';
		}

		exec_background($command_string, $extra_args);
	}
}

/**
 * This routine provides a bi-directional socket based connection to RRDtool. it provides a high
 * speed connection to rrdfile in the case where the traditional Cacti call does not when
 * performing fetch type calls. Used as part of Cacti's lib functionality.
 *
 * @return array (mixed) An array that includes both the process resource and the pipes to
 *   communicate with RRDtool.
 */
function dsstats_rrdtool_init() {
	global $config;

	if ($config['cacti_server_os'] == 'unix') {
		$fds = array(
			0 => array('pipe', 'r'), // stdin
			1 => array('pipe', 'w'), // stdout
			2 => array('file', '/dev/null', 'a')  // stderr
		);
	} else {
		$fds = array(
			0 => array('pipe', 'r'), // stdin
			1 => array('pipe', 'w'), // stdout
			2 => array('file', 'nul', 'a')  // stderr
		);
	}

	/* set the rrdtool default font */
	if (read_config_option('path_rrdtool_default_font')) {
		putenv('RRD_DEFAULT_FONT=' . read_config_option('path_rrdtool_default_font'));
	}

	$command = cacti_escapeshellarg(read_config_option('path_rrdtool')) . ' - ';

	$process = proc_open($command, $fds, $pipes);

	/* make stdin/stdout/stderr non-blocking */
	stream_set_blocking($pipes[0], 0);
	stream_set_blocking($pipes[1], 0);

	return array($process, $pipes);
}

/**
 * This routine passes commands to RRDtool and returns the information back to DSStats. It is
 * important to note here that RRDtool needs to provide an either 'OK' or 'ERROR' response across
 * the pipe as it does not provide EOF characters to key upon. This may not be the best method and
 * may be changed after I have a conversation with a few developers. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $command (string) The rrdtool command to execute.
 * @param mixed &$pipes (array) An array of stdin and stdout pipes to read and write data from.
 * @param int $timeout (int) Seconds to wait for more output before RRDtool is given up.
 *
 * @return string (string) The output from RRDtool.
 */
function dsstats_rrdtool_execute($command, &$pipes, $timeout = 60) {
	static $broken = false;

	$stdout = '';

	if ($command == '') {
		return;
	}

	$command .= "\r\n";
	$return_code = fwrite($pipes[0], $command);

	if (is_resource($pipes[1])) {
		/**
		 * Each response ends with a status line: 'OK u:...', or a bare 'OK'
		 * from an RRDtool built without getrusage(), or 'ERROR:'.  Output
		 * such as 'ds[LOOKUPS].index' also contains 'OK',
		 * so only a complete line may end the read.  Stopping early leaves
		 * the rest of the response for the next command to read.
		 */
		$line     = '';
		$deadline = microtime(true) + $timeout;

		while (!feof($pipes[1])) {
			$wait = $deadline - microtime(true);

			/**
			 * Stop reading from an RRDtool that has gone silent.  Its late answer
			 * would be read by the next command, so close its output, and the
			 * remaining files of this worker get no statistics.
			 */
			if ($wait <= 0) {
				cacti_log(sprintf('ERROR: RRDtool did not respond within %d seconds.  The remaining Data Sources of this DSStats process are skipped.', $timeout), false, 'DSSTATS');

				fclose($pipes[1]);

				$broken = true;

				return;
			}

			/* the pipe is non-blocking, so sleep until RRDtool writes */
			$read   = array($pipes[1]);
			$write  = null;
			$except = null;

			if (stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1) * 1000000)) === false) {
				break;
			}

			if (!count($read)) {
				continue;
			}

			$chunk = fgets($pipes[1], 4096);

			if ($chunk === false || $chunk === '') {
				continue;
			}

			$deadline = microtime(true) + $timeout;
			$stdout .= $chunk;
			$line .= $chunk;

			if (substr($line, -1) != "\n") {
				continue;
			}

			if (rtrim($line, "\r\n") === 'OK' || strpos($line, 'OK u:') === 0 || strpos($line, 'ERROR:') === 0) {
				break;
			}

			$line = '';
		}
	} elseif (!$broken) {
		cacti_log('ERROR: RRDtool was unable to fork.  Likely RRDtool can not be found or system out of resources.  Blocking subsequent messages.', false, 'POLLER');
		$broken = true;
	}

	if (strlen($stdout)) {
		return $stdout;
	}
}

/**
 * This routine closes the RRDtool process thus also closing the pipes. Used as part of Cacti's
 * lib functionality.
 *
 * @param mixed $process The process.
 *
 * @return void NULL.
 */
function dsstats_rrdtool_close($process) {
	/* an RRDtool that stopped answering would block proc_close() forever */
	proc_terminate($process);
	proc_close($process);
}

/**
 * This function will launch collector children based upon the maximum number of threads and the
 * process type. Used as part of Cacti's lib functionality.
 *
 * @param string $type (string) The process type.
 *
 * @return int NULL.
 */
function dsstats_launch_children($type) {
	global $config, $debug;

	$processes = read_config_option('dsstats_parallel');

	if (empty($processes)) {
		$processes = 1;
	}

	$php_binary = read_config_option('path_php_binary');

	dsstats_debug("About to launch $processes processes.");

	$sub_type = dsstats_get_subtype($type);

	for ($i = 1; $i <= $processes; $i++) {
		dsstats_debug(sprintf('Launching DSStats Process Number %s for Type %s', $i, $type));

		cacti_log(sprintf('NOTE: Launching DSStats Process Number %s for Type %s', $i, $type), false, 'BOOST', POLLER_VERBOSITY_MEDIUM);

		exec_background($php_binary, $config['base_path'] . "/poller_dsstats.php --type=$sub_type --child=$i" . ($debug ? ' --debug':''));
	}

	sleep(2);
}

/**
 * This function determine the applicable sub-type (child name) and return if based upon a type.
 * Used as part of Cacti's lib functionality.
 *
 * @param string $type (string) The process type.
 *
 * @return string (string) The sub type.
 */
function dsstats_get_subtype($type) {
	switch($type) {
		case 'master':
		case 'pmaster':
			return 'child';
			break;
		case 'bmaster':
			return 'bchild';
			break;
		case 'dmaster':
			return 'dchild';
			break;
	}
}

/**
 * This function is part of an interrupt handler to kill children processes when the parent is
 * killed. Used as part of Cacti's lib functionality.
 *
 * @return void NULL.
 */
function dsstats_kill_running_processes() {
	global $type;

	if ($type == 'bmaster') {
		$processes = db_fetch_assoc_prepared('SELECT *
			FROM processes
			WHERE tasktype = "dsstats"
			AND taskname = "bchild"
			AND pid != ?',
			array(getmypid()));
	} else {
		$processes = db_fetch_assoc_prepared('SELECT *
			FROM processes
			WHERE tasktype = "dsstats"
			AND taskname IN ("child", "dchild")
			AND pid != ?',
			array(getmypid()));
	}

	if (cacti_sizeof($processes)) {
		foreach($processes as $p) {
			if (cacti_process_still_running($p['pid'])) {
				cacti_log(sprintf('WARNING: Killing DSStats %s PID %d due to signal or overrun.', ucfirst($p['taskname']), $p['pid']), false, 'BOOST');
				cacti_process_kill($p['pid'], SIGTERM, 'BOOST');
			}

			unregister_process($p['tasktype'], $p['taskname'], $p['taskid'], $p['pid']);
		}
	}
}

/**
 * Given a type, determine the number of sub-type or children that are currently running. Used as
 * part of Cacti's lib functionality.
 *
 * @param string $type (string) The process type.
 *
 * @return int (int) The number of running processes.
 */
function dsstats_processes_running($type) {
	$sub_type = dsstats_get_subtype($type);

	$running = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM processes
		WHERE tasktype = "dsstats"
		AND taskname = ?',
		array($sub_type));

	if ($running == 0) {
		return 0;
	}

	return $running;
}
