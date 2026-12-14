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

/* setup constants */
define('SPIKE_METHOD_STDDEV',   1);
define('SPIKE_METHOD_VARIANCE', 2);
define('SPIKE_METHOD_FILL',     4);
define('SPIKE_METHOD_FLOAT',    3);

class spikekill {
	/* setup defaults */
	private $std_kills = false;
	private $var_kills = false;
	private $out_kills = false;
	private $username  = '';
	private $user      = '';
	private $user_info = array();

	// Required variables
	var $rrdfile   = '';

	var $method    = '';
	var $avgnan    = '';
	var $stddev    = '';

	var $out_start = 0;
	var $out_end   = 0;
	var $outliers  = '';
	var $percent   = '';
	var $numspike  = '';

	// Overridable
	var $html      = true;
	var $backup    = false;
	var $debug     = false;
	var $dryrun    = false;

	// Defaults from cacti settings
	private $dmethod   = 1;
	private $dnumspike = 10;
	private $dstddev   = 10;
	private $dpercent  = 500;
	private $doutliers = 5;
	private $davgnan   = 'last';

	// Internal globals
	private $tempdir     = '';
	private $seed        = '';
	private $strout      = '';
	private $ds_min      = '';
	private $ds_max      = '';
	private $total_kills = 0;

	private $rra_cf      = array();
	private $ds_name     = array();
	private $rra_pdp     = array();
	private $step        = 0;

	// For error handling
	private $errors = array();

	/**
	 * Handles the construct. Used as part of Cacti's lib functionality.
	 *
	 * @param string $rrdfile The rrdfile.
	 * @param string $method The method.
	 * @param string $avgnan The avgnan.
	 * @param string $stddev The stddev.
	 * @param string $out_start The out start.
	 * @param string $out_end The out end.
	 * @param string $outliers The outliers.
	 * @param string $percent The percent.
	 * @param string $numspike The numspike.
	 *
	 * @return void No value is returned.
	 */
	public function __construct($rrdfile = '', $method = '', $avgnan = '', $stddev = '',
		$out_start = '', $out_end = '', $outliers = '', $percent = '', $numspike = '') {

		$this->username  = 'OsUser:' . get_current_user();
		$this->user_info = array();

		if (isset($_SESSION['sess_user_id'])) {
			$this->user = $_SESSION['sess_user_id'];

			/* confirm the user id is accurate */
			$this->user_info = db_fetch_row_prepared('SELECT id, username
				FROM user_auth
				WHERE id = ?',
				array($this->user));

			if (cacti_sizeof($this->user_info)) {
				$this->username = 'CactiUser:' . $this->user_info['username'];
			}
		}

		if ($rrdfile != '') {
			$this->rrdfile = $rrdfile;
		}

		if ($method != '') {
			$this->method = $method;
		}

		if ($avgnan != '') {
			$this->avgnan = $avgnan;
		}

		if ($stddev != '') {
			$this->stddev = $stddev;
		}

		if ($out_start != '') {
			if (!is_numeric($out_start)) {
				$this->out_start = strtotime($out_start);
			} else {
				$this->out_start = $out_start;
			}
		}

		if ($out_end != '') {
			if (!is_numeric($out_end)) {
				$this->out_end = strtotime($out_end);
			} else {
				$this->out_end = $out_end;
			}
		}

		if ($outliers != '') {
			$this->outliers = $outliers;
		}

		if ($percent != '') {
			$this->percent = $percent;
		}

		if ($numspike != '') {
			$this->numspike = $numspike;
		}

		$this->dmethod   = read_config_option('spikekill_method', true);
		$this->dnumspike = read_config_option('spikekill_number', true);
		$this->dstddev   = read_config_option('spikekill_deviations', true);
		$this->dpercent  = read_config_option('spikekill_percent', true);
		$this->doutliers = read_config_option('spikekill_outliers', true);
		$this->davgnan   = read_config_option('spikekill_avgnan', true);
	}

	/**
	 * Handles the destruct. Used as part of Cacti's lib functionality.
	 *
	 * @return void No value is returned.
	 */
	public function __destruct() {
	}

	/**
	 * Sets the error. Used as part of Cacti's lib functionality.
	 *
	 * @param string $string The string.
	 *
	 * @return void No value is returned.
	 */
	private function set_error($string) {
		$this->errors[] = $string;
	}

	/**
	 * Determines whether error set. Used as part of Cacti's lib functionality.
	 *
	 * @return mixed The result of the operation, or false on failure.
	 */
	private function is_error_set() {
		return cacti_sizeof($this->errors);
	}

	/**
	 * Retrieves the errors. Used as part of Cacti's lib functionality.
	 *
	 * @return string The resulting string.
	 */
	public function get_errors() {
		$output = '';

		if (cacti_sizeof($this->errors)) {
			foreach($this->errors as $error) {
				$output .= ($output != '' ? ($this->html ? '<br>':"\n"):'') . $error;
			}
		}

		return $output;
	}

	/**
	 * Retrieves the output. Used as part of Cacti's lib functionality.
	 *
	 * @param bool $html The HTML.
	 *
	 * @return string The resulting string.
	 */
	public function get_output($html = true) {
		return $this->strout;
	}

	/**
	 * Handles the initialize spikekill. Used as part of Cacti's lib functionality.
	 *
	 * @return bool True on success, false otherwise.
	 */
	private function initialize_spikekill() {
		global $config;

		/* additional error check */
		if ($this->rrdfile == '') {
			$this->set_error(__("FATAL: You must specify an RRDfile!"));
		} elseif ($this->rrdfile[0] === '-' || strpos($this->rrdfile, "\0") !== false || preg_match('/[\r\n]/', $this->rrdfile)) {
			$this->set_error(__esc("FATAL: File '%s' is not a valid RRDfile path.", $this->rrdfile));
		} elseif (!empty($config['rra_path']) && function_exists('data_source_path_within_rra') &&
			(!data_source_path_within_rra($this->rrdfile) || strtolower(substr($this->rrdfile, -4)) !== '.rrd')) {
			$this->set_error(__esc("FATAL: File '%s' is outside the RRA directory.", $this->rrdfile));
		}

		if (!file_exists($this->rrdfile)) {
			$this->set_error(__esc("FATAL: File '%s' does not exist.", $this->rrdfile));
		} elseif (!is_writable($this->rrdfile)) {
			$this->set_error(__esc("FATAL: File '%s' is not writable by '%s'.", $this->rrdfile, get_execution_user()));
		}

		$umethod   = read_user_setting('spikekill_method', $this->dmethod, true);
		$unumspike = read_user_setting('spikekill_number', $this->dnumspike, true);
		$ustddev   = read_user_setting('spikekill_deviations', $this->dstddev, true);
		$upercent  = read_user_setting('spikekill_percent', $this->dpercent, true);
		$uoutliers = read_user_setting('spikekill_outliers', $this->doutliers, true);
		$uavgnan   = read_user_setting('spikekill_avgnan', $this->davgnan, true);

		/* set the correct value */
		if ($this->avgnan == '') {
			if (!empty($uavgnan)) {
				$this->avgnan = $uavgnan;
			} else {
				$this->avgnan = $this->davgnan;
			}
		}

		if ($this->method == '') {
			if (!empty($umethod)) {
				$this->method = $umethod;
			} else {
				$this->method = $this->dmethod;
			}
		}

		if ($this->numspike == '') {
			if (!empty($unumspike)) {
				$this->numspike = $unumspike;
			} else {
				$this->numspike = $this->dnumspike;
			}
		}

		if ($this->stddev == '') {
			if (!empty($ustddev)) {
				$this->stddev = $ustddev;
			} else {
				$this->stddev = $this->dstddev;
			}
		}

		if ($this->percent == '') {
			if (!empty($upercent)) {
				$this->percent = $upercent;
			} else {
				$this->percent = $this->dpercent;
			}
		}

		if ($this->outliers == '') {
			if (!empty($uoutliers)) {
				$this->outliers = $uoutliers;
			} else {
				$this->outliers = $this->doutliers;
			}
		}

		if (!is_numeric($this->stddev) || ($this->stddev < 1)) {
			$this->set_error(__("FATAL: Standard Deviation must be a positive integer."));
		}

		switch($this->method) {
			/* the order of the following case statements reflects the order in the spikekill menu in the GUI. */
			case 'stddev':
				$this->method = SPIKE_METHOD_STDDEV;

				$dispmethod = __('StdDev');

				break;
			case 'variance':
				$this->method = SPIKE_METHOD_VARIANCE;

				$dispmethod = __('Variance');

				break;
			case 'fill':
				$this->method = SPIKE_METHOD_FILL;

				$dispmethod = __('Gap Fill');

				break;
			case 'float':
				$this->method = SPIKE_METHOD_FLOAT;

				$dispmethod = __('Float Range');

				break;
			default:
				$dispmethod = __('Unknown');

				$this->set_error(__("FATAL: You must specify either 'stddev', 'variance', 'float', or 'fill' as methods."));

				break;
		}

		if ($this->method == SPIKE_METHOD_FLOAT || $this->method == SPIKE_METHOD_FILL) {
			if ($this->out_start != '' && !is_numeric($this->out_start)) {
				$this->out_start = strtotime($this->out_start);
			}

			if ($this->out_end != '' && !is_numeric($this->out_end)) {
				$this->out_end = strtotime($this->out_end);
			}

			if ($this->out_start === false || $this->out_end === false) {
				$this->set_error(__("FATAL: The outlier-start and outlier-end arguments must be in the format of YYYY-MM-DD HH:MM or a unix timestamp."));
			}

			if (!is_numeric($this->outliers) || ($this->outliers < 1)) {
				$this->set_error(__("FATAL: The number of outliers to exclude must be a positive integer."));
			}
		}

		if ($this->percent != '') {
			if (is_numeric($this->percent) && $this->percent > 0) {
				$this->percent = $this->percent/100;
			} else {
				$this->set_error(__("FATAL: Percent deviation must be a positive floating point number."));
			}
		}

		if ($this->numspike != '') {
			if (!is_numeric($this->numspike) || ($this->numspike < 1)) {
				$this->set_error(__("FATAL: Number of spikes to remove must be a positive integer"));
			}
		}

		if ((!empty($this->out_start) && empty($this->out_end)) || (!empty($this->out_end) && empty($this->out_start))) {
			$this->set_error(__("FATAL: Outlier time range requires outlier-start and outlier-end to be specified."));
		}

		// Check a bad range of the window start and end
		if (!empty($this->out_start)) {
			if ($this->out_start >= $this->out_end) {
				$this->set_error(__("FATAL: Outlier time range requires outlier-start to be less than outlier-end."));
			}
		}

		if ($this->method == SPIKE_METHOD_FLOAT && empty($this->out_start)) {
			$this->set_error(__("FATAL: The 'float' removal method requires the specification of a start and end date."));
		}

		if ($this->method == SPIKE_METHOD_FILL && empty($this->out_start)) {
			$this->set_error(__("FATAL: The 'gapfill' removal method requires the specification of a start and end date."));
		}

		switch($this->avgnan) {
			case 'avg':
			case 'last':
			case 'nan':
				break;
			default:
				$this->set_error(__("FATAL: You must specify either 'last', 'avg' or 'nan' as a replacement method."));
		}

		$this->strout .= ($this->html ? "<h3 class='spikekillNote'>":'') . __('Spike Kill Settings Used for Analysis/Correction') . ($this->html ? '</h3><hr>': PHP_EOL);

		if (!$this->html) {
			$this->strout .= '------------------------------------------------' . PHP_EOL;
		}

		$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Method:        %s', $dispmethod) . ($this->html ? '</p>': PHP_EOL);
		$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('RRDfile:       %s', $this->rrdfile) . ($this->html ? '</p>': PHP_EOL);
		$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Repair Type:   %s', ucfirst($this->avgnan)) . ($this->html ? '</p>': PHP_EOL);

		if ($this->method == SPIKE_METHOD_STDDEV || $this->method == SPIKE_METHOD_VARIANCE) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Num Outliers:  %s', $this->outliers) . ($this->html ? '</p>': PHP_EOL);
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Max Kills:     %s', $this->numspike) . ($this->html ? '</p>': PHP_EOL);
		} else {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __('Max Kills:     Unlimited') . ($this->html ? '</p>': PHP_EOL);
		}

		if ($this->method == SPIKE_METHOD_STDDEV) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Standard Devs: %s', $this->stddev) . ($this->html ? '</p>': PHP_EOL);
		} elseif ($this->method == SPIKE_METHOD_VARIANCE) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Variance %%:    %s %%', number_format_i18n($this->percent * 100, 2)) . ($this->html ? '</p>': PHP_EOL);
		}

		if ($this->out_start > 0) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Window Start:  %s (%s)' . PHP_EOL, $this->out_start, date('Y-m-d H:i', $this->out_start)) . ($this->html ? '</p>': PHP_EOL);
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __esc('Window End:    %s (%s)', $this->out_end, date('Y-m-d H:i', $this->out_end)) . ($this->html ? '</p>': PHP_EOL . PHP_EOL);
		} else {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . __('Window Range:  All') .  ($this->html ? '</p>': PHP_EOL . PHP_EOL);
		}

		if ($this->html) {
			$this->strout .= '<hr>';
		}

		return false;
	}

	/**
	 * Removes the spikes. Used as part of Cacti's lib functionality.
	 *
	 * @return bool True on success, false otherwise.
	 */
	public function remove_spikes() {
		global $config;

		$this->strout = '';

		$this->initialize_spikekill();

		if ($this->is_error_set()) {
			return false;
		}

		/* determine the temporary file name; the suffix comes from the system
		 * random source so the dump and backup paths can not be guessed */
		try {
			$this->seed = bin2hex(random_bytes(8));
		} catch (Exception $e) {
			$this->set_error(__('FATAL: Unable to generate a random temporary file name.  Check the system entropy source!'));

			return false;
		}

		if ($config['cacti_server_os'] == 'win32') {
			$this->tempdir  = read_config_option('spikekill_backupdir');
			$xmlfile = $this->tempdir . '/' . str_replace('.rrd', '', basename($this->rrdfile)) . '.dump.' . $this->seed;
			$bakfile = $this->tempdir . '/' . str_replace('.rrd', '', basename($this->rrdfile)) . '.backup.' . $this->seed . '.rrd';
		} else {
			$this->tempdir = read_config_option('spikekill_backupdir');
			$xmlfile = $this->tempdir . '/' . str_replace('.rrd', '', basename($this->rrdfile)) . '.dump.' . $this->seed;
			$bakfile = $this->tempdir . '/' . str_replace('.rrd', '', basename($this->rrdfile)) . '.backup.' . $this->seed . '.rrd';
		}

		/* the dump goes to the same folder first, and its failure would be blamed on the RRDtool path */
		if ($this->backup && !$this->dryrun && (!is_dir($this->tempdir) || !is_writable($this->tempdir))) {
			$this->set_error(__esc("FATAL: RRDfile Backup of '%s' to '%s' FAILED!", $this->rrdfile, $bakfile));
			$this->set_error(__esc("FATAL: File '%s' is not writable by '%s'.", $this->tempdir, get_execution_user()));
			return false;
		}

		if (!empty($this->out_start) && !$this->dryrun) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . "NOTE: Removing Outliers in Range and Replacing with Last" . ($this->html ? "</p>\n":"\n");
		}

		if ($this->method == SPIKE_METHOD_VARIANCE) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>" : '') . sprintf("NOTE: Variance Calculation removes top and bottom %s samples due to Outliers setting", $this->outliers) . ($this->html ? "</p>\n" : "\n");
		}

		/* execute the dump command */
		$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . "NOTE: Creating XML file '$xmlfile' from '$this->rrdfile'" . ($this->html ? "</p>\n":"\n");

		if (!$this->dryrun) {
			switch ($this->method) {
			case SPIKE_METHOD_STDDEV:
				$mm  = 'StdDev';
				$mes = "$this->username, File:" . basename($this->rrdfile) . ", Method:$mm, StdDevs:$this->stddev, AvgNan:$this->avgnan, Kills:$this->numspike, Outliers:$this->outliers";
				break;
			case SPIKE_METHOD_VARIANCE:
				$mm  = 'Variance';
				$mes = "$this->username, File:" . basename($this->rrdfile) . ", Method:$mm, AvgNan:$this->avgnan, Kills:$this->numspike, Outliers:$this->outliers, Percent:" . round($this->percent*100,2) . "%";
				break;
			case SPIKE_METHOD_FLOAT:
				$mm  = 'RangeFloat';
				$mes = "$this->username, File:" . basename($this->rrdfile) . ", Method:$mm, OutStart:$this->out_start, OutEnd:$this->out_end, AvgNan:$this->avgnan";
				break;
			case SPIKE_METHOD_FILL:
				$mm  = 'GapFill';
				$mes = "$this->username, File:" . basename($this->rrdfile) . ", Method:$mm, OutStart:$this->out_start, OutEnd:$this->out_end, AvgNan:$this->avgnan";
				break;
			default:
				$mm  = 'Undefined';
				$mes = "$this->username, File:" . basename($this->rrdfile) . ", Method:$mm";
			}

			cacti_log($mes, false, 'SPIKEKILL');
		}

		if ($this->rrdfile === '' || $this->rrdfile[0] === '-' || $xmlfile === '' || $xmlfile[0] === '-' ||
			(isset($config['cacti_server_os']) && $config['cacti_server_os'] == 'win32' &&
			(preg_match('/["&|^<>()%]/', $this->rrdfile) || preg_match('/["&|^<>()%]/', $xmlfile)))) {
			$this->set_error(__('FATAL: Invalid RRDfile or temporary XML path.'));
			return false;
		}

		$dump_output = [];
		$dump_status = 0;
		exec(cacti_escapeshellcmd(read_config_option('path_rrdtool')) . ' dump ' . cacti_escapeshellarg($this->rrdfile) . ' 2>&1 > ' . cacti_escapeshellarg($xmlfile), $dump_output, $dump_status);

		/* read the xml file into an array*/
		if ($dump_status === 0 && is_file($xmlfile) && filesize($xmlfile) > 0) {
			$output = file($xmlfile);

			/* remove the temp file */
			unlink($xmlfile);
		} else {
			if (is_file($xmlfile)) {
				unlink($xmlfile);
			}
			$this->set_error(__("FATAL: RRDtool Command Failed.  Please verify that the RRDtool path is valid in Settings->Paths!"));
			return false;
		}

		/* backup the rrdfile if requested */
		if ($this->backup && !$this->dryrun) {
			if ($this->copyRRDFile($this->rrdfile, $bakfile)) {
				$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') . "NOTE: RRDfile '$this->rrdfile' backed up to '$bakfile'" . ($this->html ? "</p>\n":"\n");
			} else {
				/* only a partial copy is disposable, a requested backup must survive cleanup */
				if (file_exists($bakfile)) {
					unlink($bakfile);
				}

				$this->set_error(__esc("FATAL: RRDfile Backup of '%s' to '%s' FAILED!", $this->rrdfile, $bakfile));
				return false;
			}
		}

		if ($this->is_error_set()) {
			return false;
		}

		/* process the xml file and remove all comments */
		$output = $this->removeComments($output);

		/**
		 * Read all the rra's ds values and obtain the following pieces of information from each
		 *  rra archive.
		 *
		 *  - numsamples   - The number of 'valid' non-nan samples
		 *  - sumofsamples - The sum of all 'valid' samples.
		 *  - average      - The average of all samples
		 *  - stddev       - The standard deviation of all samples
		 *  - max_value    - The maximum value of all samples
		 *  - min_value    - The minimum value of all samples
		 *  - max_cutoff   - Any value above this value will be set to the average.
		 *  - min_cutoff   - Any value lower than this value will be set to the average.
		 *
		 * This will end up being a n-dimensional array as follows:
		 *
		 * rra[x][ds#]['totalsamples'];
		 * rra[x][ds#]['numsamples'];
		 * rra[x][ds#]['sumofsamples'];
		 * rra[x][ds#]['average'];
		 * rra[x][ds#]['stddev'];
		 * rra[x][ds#]['max_value'];
		 * rra[x][ds#]['min_value'];
		 * rra[x][ds#]['max_cutoff'];
		 * rra[x][ds#]['min_cutoff'];
		 *
		 * There will also be a secondary array created with the actual samples.  This
		 * array will be used to calculate the standard deviation of the sample set.
		 * samples[rra_num][ds_num][timestamp];
		 *
		 * Also track the min and max value for each ds and store it into the two
		 * arrays: ds_min[ds#], ds_max[ds#].
		 *
		 * The we don't need to know the type of rra, only it's number for this analysis
		 * the same applies for the ds' as well.
		 */
		$rra     = array();
		$this->rra_cf  = array();
		$this->rra_pdp = array();

		$rra_num = 0;
		$ds_num  = 0;

		$this->total_kills = 0;

		$in_rra  = false;
		$in_db   = false;

		$this->ds_min  = array();
		$this->ds_max  = array();

		$this->ds_name = array();

		/**
		 * perform a first pass on the array and do the following:
		 *
		 * 1) Get the number of good samples per ds
		 * 2) Get the sum of the samples per ds
		 * 3) Get the max and min values for all samples
		 * 4) Build both the rra and sample arrays
		 * 5) Get each ds' min and max values
		 *
		 */
		if (cacti_sizeof($output)) {
			foreach($output as $line) {
				if (substr_count($line, '<v>')) {
					$linearray = explode('<v>', $line);

					/* get the timestamp */
					$timestamp_part = $linearray[0];
					if (strpos($timestamp_part, '<timestamp>') !== false) {
						$timestamp_part = str_replace('<row><timestamp>', '', $timestamp_part);
						$timestamp_part = str_replace('</timestamp>', '', $timestamp_part);
						$timestamp      = intval(trim($timestamp_part));
					} else {
						$timestamp = 0;
					}

					/* discard the first piece of the exploded line */
					array_shift($linearray);
					$ds_num = 0;

					foreach($linearray as $dsvalue) {
						/* peel off garbage */
						$dsvalue = trim(str_replace('</row>', '', str_replace('</v>', '', $dsvalue)));

						/* check for outlier territory */
						if ($timestamp > 0) {
							if ($this->method == SPIKE_METHOD_FILL || $this->method == SPIKE_METHOD_FLOAT) {
								if ($timestamp < $this->out_start) {
									if (is_numeric($dsvalue)) {
										$rra[$rra_num][$ds_num]['last'] = $dsvalue;
									}

									$process = true;
								} elseif ($timestamp >= $this->out_start && $timestamp <= $this->out_end) {
									if ($this->method == SPIKE_METHOD_FILL) {
										if (!is_numeric($dsvalue)) {
											$this->debug(sprintf('Fill Found, RRA:%s, DSNum:%s, Date:%s, CurVal:%s', $rra_num, $ds_num, date('Y-m-d H:i:s', $timestamp), $dsvalue));
										}
									} else {
										if ($this->debug) {
											$this->debug(sprintf('Float Found, RRA:%s, DSNum:%s, Date:%s, CurVal:%s', $rra_num, $ds_num, date('Y-m-d H:i:s', $timestamp), $dsvalue));
										}
									}

									$process = false;
								} else {
									$process = true;
								}
							} else {
								$process = true;
							}
						} else {
							$this->debug('WARNING: Illegal Timestamp Found');

							$process = true;
						}

						if (is_numeric($dsvalue) && $process) {
							if (!isset($rra[$rra_num][$ds_num]['numsamples'])) {
								$rra[$rra_num][$ds_num]['numsamples'] = 1;
							} else {
								$rra[$rra_num][$ds_num]['numsamples']++;
							}

							if (!isset($rra[$rra_num][$ds_num]['sumofsamples'])) {
								$rra[$rra_num][$ds_num]['sumofsamples'] = $dsvalue;
							} elseif (is_numeric($dsvalue)) {
								$rra[$rra_num][$ds_num]['sumofsamples'] += $dsvalue;
							}

							if (!isset($rra[$rra_num][$ds_num]['max_value'])) {
								$rra[$rra_num][$ds_num]['max_value'] = $dsvalue;
							} elseif ($dsvalue > $rra[$rra_num][$ds_num]['max_value']) {
								$rra[$rra_num][$ds_num]['max_value'] = $dsvalue;
							}

							if (!isset($rra[$rra_num][$ds_num]['min_value'])) {
								$rra[$rra_num][$ds_num]['min_value'] = $dsvalue;
							} elseif ($dsvalue < $rra[$rra_num][$ds_num]['min_value']) {
								$rra[$rra_num][$ds_num]['min_value'] = $dsvalue;
							}
						}

						/* store the sample for standard deviation calculation */
						if ($timestamp == 0) {
							$samples[$rra_num][$ds_num][] = $dsvalue;
						} else {
							$samples[$rra_num][$ds_num][$timestamp] = $dsvalue;
						}

						if (!isset($rra[$rra_num][$ds_num]['totalsamples'])) {
							$rra[$rra_num][$ds_num]['totalsamples'] = 1;
						} else {
							$rra[$rra_num][$ds_num]['totalsamples']++;
						}

						$ds_num++;
					}
				} elseif (substr_count($line, '<rra>')) {
					$in_rra = true;
				} elseif (substr_count($line, '<min>')) {
					$this->ds_min[] = trim(str_replace('<min>', '', str_replace('</min>', '', trim($line))));
				} elseif (substr_count($line, '<max>')) {
					$this->ds_max[] = trim(str_replace('<max>', '', str_replace('</max>', '', trim($line))));
				} elseif (substr_count($line, '<name>')) {
					$this->ds_name[] = trim(str_replace('<name>', '', str_replace('</name>', '', trim($line))));
				} elseif (substr_count($line, '<cf>')) {
					$this->rra_cf[] = trim(str_replace('<cf>', '', str_replace('</cf>', '', trim($line))));
				} elseif (substr_count($line, '<pdp_per_row>')) {
					$this->rra_pdp[] = trim(str_replace('<pdp_per_row>', '', str_replace('</pdp_per_row>', '', trim($line))));
				} elseif (substr_count($line, '</rra>')) {
					$in_rra = false;
					$rra_num++;
				} elseif (substr_count($line, '<step>')) {
					$this->step = trim(str_replace('<step>', '', str_replace('</step>', '', trim($line))));
				}
			}
		}

		cacti_log("DEBUG: number of RRAs: {$rra_num}", false, 'SPIKE', POLLER_VERBOSITY_DEBUG);
		cacti_log("DEBUG: number of DSes: {$ds_num}", false, 'SPIKE', POLLER_VERBOSITY_DEBUG);

		/* For all the samples determine the average with the outliers removed */
		$this->calculateVarianceAverages($rra, $samples);

		/**
		 * Now scan the rra array and the samples array and calculate the following
		 *
		 * 1) The standard deviation of all samples
		 * 2) The average of all samples per ds
		 * 3) The max and min cutoffs of all samples
		 * 4) The number of kills in each ds based upon the thresholds
		 *
		 */
		if (empty($this->out_start)) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
				__esc("NOTE: Searching for Spikes in XML file '%s'", $xmlfile) . ($this->html ? "</p>\n":"\n");
		} else {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
				__esc("NOTE: Limited to Time Window: %s through %s", date('M j, Y H:i:s',$this->out_start), date('M j, Y H:i:s',$this->out_end)) . ($this->html ? "</p>\n":"\n");

			cacti_log("DEBUG: Limited to Time Window: " . date('M j, Y H:i:s',$this->out_start) . " thru " . date('M j, Y H:i:s',$this->out_end), false, 'SPIKE', POLLER_VERBOSITY_DEBUG);
		}

		if ($this->dryrun) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
				__("NOTE: Dryrun requested.  No updates performed") . ($this->html ? "</p><br>\n":"\n");
		}

		$this->calculateOverallStatistics($rra, $samples);

		/* debugging and/or status report */
		if ($this->debug || $this->dryrun) {
			if ($this->html) {
				$this->strout .= "<div style='overflow-x:auto;'><table style='width:100%' class='spikekillData' id='spikekillData'>";
			}

			$this->outputStatistics($rra);

			if ($this->html) {
				$this->strout .= '</table></div><br>';
			}
		}

		$new_output = '';
		$continue   = false;

		/* create an output array */
		if ($this->std_kills || $this->out_kills || $this->var_kills) {
			$this->debug('Either std_kills or out_kills found');

			if (!$this->dryrun) {
				$new_output = $this->updateXML($output, $rra);
				$output   = true;
				$continue = $this->total_kills > 0;
			} else {
				$new_output = $this->updateXML($output, $rra);
				$output     = false;
				$continue   = false;
			}
		} elseif ($this->out_start > 0) {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
				__esc("NOTE: No Window Spikes found in '%s'", $this->rrdfile) . ($this->html ? "</p>\n":"\n");
		} else {
			$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
				__esc("NOTE: No Spikes found in '%s'", $this->rrdfile) . ($this->html ? "</p>\n":"\n");
		}

		/* finally update the file XML file and Reprocess the RRDfile */
		if (!$this->dryrun) {
			if ($continue) {
				if ($output == true && $new_output != '') {
					if ($this->writeXMLFile($new_output, $xmlfile)) {
						if ($this->backup || $this->backupRRDFile($this->rrdfile)) {
							if ($this->createRRDFileFromXML($xmlfile, $this->rrdfile)) {
							$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
								__('NOTE: Spikes Found and Remediated.  Total Spikes %s', $this->total_kills) . ($this->html ? "</p>\n":"\n");
							}
						} else {
							$this->set_error(__esc("FATAL: Unable to backup '%s'", $this->rrdfile));
						}
					} else {
						$this->set_error(__esc("FATAL: Unable to write XML file '%s'", $xmlfile));
					}
				} else {
					$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
						__("NOTE: No Spikes Found.") . ($this->html ? "</p>\n":"\n");
				}
			}
		}

		$this->strout .= ($this->html ? "</table>":'');

		if (!$this->dryrun && !$this->is_error_set() && $this->total_kills > 0) {
			cacti_log("WARNING: Removed '$this->total_kills' Spikes from '$this->rrdfile', Method:'$this->method'", false, 'WEBUI');
		} elseif($this->debug) {
			cacti_log("NOTE: Removed '$this->total_kills' Spikes from '$this->rrdfile', Method:'$this->method'", false, 'WEBUI');
		}

		if (file_exists($xmlfile)) {
			unlink($xmlfile);
		}

		// The normal output is not shown after an error, so name the copy that can replace the file.
		if ($this->backup && $this->is_error_set() && file_exists($bakfile)) {
			$this->set_error(__esc("NOTE: RRDfile '%s' backed up to '%s'", $this->rrdfile, $bakfile));
		}

		return !$this->is_error_set();
	}

	/**
	 * All Functions. Used as part of Cacti's lib functionality.
	 *
	 * @param string $xmlfile The xmlfile.
	 * @param string $rrdfile The rrdfile.
	 *
	 * @return bool True when RRDtool restored the file successfully.
	 */
	private function createRRDFileFromXML($xmlfile, $rrdfile) {
		global $config;

		if ($xmlfile === '' || $xmlfile[0] === '-' || $rrdfile === '' || $rrdfile[0] === '-' ||
			(isset($config['cacti_server_os']) && $config['cacti_server_os'] == 'win32' &&
			(preg_match('/["&|^<>()%]/', $xmlfile) || preg_match('/["&|^<>()%]/', $rrdfile)))) {
			$this->set_error(__('FATAL: Invalid XML or RRDfile path.'));
			return false;
		}

		/* execute the dump command */
		$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
			__esc("NOTE: Re-Importing '%s' to '%s'", $xmlfile, $rrdfile) . ($this->html ? "</p>\n":"\n");

		$response = [];
		$status = 0;
		exec(cacti_escapeshellcmd(read_config_option('path_rrdtool')) . ' restore -f -r ' . cacti_escapeshellarg($xmlfile) . ' ' . cacti_escapeshellarg($rrdfile) . ' 2>&1', $response, $status);

		if ($status !== 0) {
			$this->set_error(__('FATAL: RRDtool Command Failed.  Please verify that the RRDtool path is valid in Settings->Paths!'));
			if ($response) {
				$message = implode("\n", $response);
				$this->set_error($this->html ? htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $message);
			}
			return false;
		}
		return true;
	}

	/**
	 * Handles the writexmlfile. Used as part of Cacti's lib functionality.
	 *
	 * @param string $output The output.
	 * @param string $xmlfile The xmlfile.
	 *
	 * @return mixed The result of the operation, or false on failure.
	 */
	private function writeXMLFile($output, $xmlfile) {
		return @file_put_contents($xmlfile, $output);
	}

	/**
	 * Handles the backuprrdfile. Used as part of Cacti's lib functionality.
	 *
	 * @param string $rrdfile The rrdfile.
	 *
	 * @return bool True on success, false otherwise.
	 */
	private function backupRRDFile($rrdfile) {
		$backupdir = read_config_option('spikekill_backupdir');

		if ($backupdir == '') {
			$backupdir = $this->tempdir;
		}

		if (file_exists($backupdir . '/' . basename($rrdfile))) {
			$newfile = basename($rrdfile) . '.' . $this->seed;
		} else {
			$newfile = basename($rrdfile);
		}

		$this->strout .= ($this->html ? "<p class='spikekillNote'>":'') .
			__esc("NOTE: Backing Up '%s' to '%s/%s'", $rrdfile, $backupdir, $newfile) . ($this->html ? "</p>\n":"\n");

		return $this->copyRRDFile($rrdfile, $backupdir . '/' . $newfile);
	}

	/**
	 * Copies an RRDfile and gives the copy the mode of the original, so that the
	 * copy has no more readers than the original.
	 *
	 * @param string $rrdfile The RRDfile.
	 * @param string $newfile The path of the copy.
	 *
	 * @return bool True when the copy was made.
	 */
	private function copyRRDFile($rrdfile, $newfile) {
		$mode = @fileperms($rrdfile);

		/* close the copy to other users before it holds any data */
		if ($mode === false || !@touch($newfile)) {
			return false;
		}

		@chmod($newfile, 0600);

		if (!@copy($rrdfile, $newfile)) {
			@unlink($newfile);

			return false;
		}

		@chmod($newfile, $mode & 0777);

		return true;
	}

	/**
	 * Handles the calculatevarianceaverages. Used as part of Cacti's lib functionality.
	 *
	 * @param mixed &$rra The RRA.
	 * @param mixed &$samples The samples.
	 *
	 * @return void No value is returned.
	 */
	private function calculateVarianceAverages(&$rra, &$samples) {
		if (cacti_sizeof($samples)) {
			foreach($samples as $rra_num => $dses) {
				if (cacti_sizeof($dses)) {
					foreach($dses as $ds_num => $ds) {
						if (cacti_sizeof($ds) < $this->outliers * 3) {
							$rra[$rra_num][$ds_num]['variance_avg'] = 'NAN';
						} else {
							$myds = $ds;

							/* remove NaN entries from the data set */
							if (cacti_sizeof($myds)) {
								foreach($myds as $timestamp => $value) {
									if (!is_numeric($value)) {
										unset($myds[$timestamp]);
									}
								}
							}

							/* remove high outliers */
							rsort($myds, SORT_NUMERIC);
							$myds = array_slice($myds, $this->outliers);

							/* remove low outliers */
							sort($myds, SORT_NUMERIC);
							$myds = array_slice($myds, $this->outliers);

							if (cacti_sizeof($myds)) {
								$rra[$rra_num][$ds_num]['variance_avg'] = array_sum($myds) / cacti_sizeof($myds);
							} else {
								$rra[$rra_num][$ds_num]['variance_avg'] = 'NAN';
							}
						}
					}
				}
			}
		}
	}

	/**
	 * Fills in statistics that are missing or not numeric, which happens when an RRA
	 * holds only NaN samples, so they print as N/A instead of failing in round().
	 *
	 * @param array $ds The statistics for one RRA data source.
	 *
	 * @return array The statistics with every printed field set.
	 */
	private function normalizeStatistics($ds) {
		foreach (array('average', 'stddev', 'variance_avg', 'max_value', 'min_value', 'max_cutoff', 'min_cutoff', 'stddev_killed', 'variance_killed', 'outwind_samples', 'outwind_killed') as $key) {
			if (!isset($ds[$key]) || !is_numeric($ds[$key])) {
				$ds[$key] = 'N/A';
			}
		}

		foreach (array('totalsamples', 'numsamples') as $key) {
			if (!isset($ds[$key]) || !is_numeric($ds[$key])) {
				$ds[$key] = 0;
			}
		}

		return $ds;
	}

	/**
	 * Picks the scientific notation format only for large numeric values.
	 *
	 * @param mixed  $value The statistic value.
	 * @param string $plain The format for regular values.
	 * @param string $sci   The format for large values.
	 *
	 * @return string The format to use.
	 */
	private function statFormat($value, $plain, $sci) {
		return (is_numeric($value) && $value >= 1E6) ? $sci : $plain;
	}

	/**
	 * Handles the calculateoverallstatistics. Used as part of Cacti's lib functionality.
	 *
	 * @param mixed &$rra The RRA.
	 * @param mixed &$samples The samples.
	 *
	 * @return void No value is returned.
	 */
	private function calculateOverallStatistics(&$rra, &$samples) {
		$rra_num = 0;

		if (cacti_sizeof($rra)) {
			foreach($rra as $dses) {
				$ds_num = 0;

				if (cacti_sizeof($dses)) {
					foreach($dses as $ds) {
						if (isset($samples[$rra_num][$ds_num])) {
							$rra[$rra_num][$ds_num]['stddev'] = $this->processStandardDeviationCalculation($samples[$rra_num][$ds_num]);
							if ($rra[$rra_num][$ds_num]['stddev'] == 'NAN') {
								$rra[$rra_num][$ds_num]['stddev'] = 0;
							}

							if (isset($rra[$rra_num][$ds_num]['sumofsamples']) && isset($rra[$rra_num][$ds_num]['numsamples'])) {
								if ($rra[$rra_num][$ds_num]['numsamples'] > 0) {
									$rra[$rra_num][$ds_num]['average'] = $rra[$rra_num][$ds_num]['sumofsamples'] / $rra[$rra_num][$ds_num]['numsamples'];
								} else {
									$rra[$rra_num][$ds_num]['average'] = 0;
								}
							} else {
								$rra[$rra_num][$ds_num]['average'] = 0;
							}

							// Windowed deviation and its mean must use the same reference samples.
							if ($this->method == SPIKE_METHOD_STDDEV && $this->out_start > 0) {
								$reference = [];
								foreach ($samples[$rra_num][$ds_num] as $timestamp => $value) {
									if (($timestamp < $this->out_start || $timestamp > $this->out_end) && is_numeric($value)) {
										$reference[] = $value;
									}
								}
								if (count($reference) > 0) {
									$rra[$rra_num][$ds_num]['average'] = array_sum($reference) / count($reference);
								}
							}

							$rra[$rra_num][$ds_num]['min_cutoff'] = $rra[$rra_num][$ds_num]['average'] - ($this->stddev * $rra[$rra_num][$ds_num]['stddev']);
							if (is_numeric($this->ds_min[$ds_num]) && $rra[$rra_num][$ds_num]['min_cutoff'] < $this->ds_min[$ds_num]) {
								$rra[$rra_num][$ds_num]['min_cutoff'] = $this->ds_min[$ds_num];
							}

							$rra[$rra_num][$ds_num]['max_cutoff'] = $rra[$rra_num][$ds_num]['average'] + ($this->stddev * $rra[$rra_num][$ds_num]['stddev']);
							if (is_numeric($this->ds_max[$ds_num]) && $rra[$rra_num][$ds_num]['max_cutoff'] > $this->ds_max[$ds_num]) {
								$rra[$rra_num][$ds_num]['max_cutoff'] = $this->ds_max[$ds_num];
							}

							$rra[$rra_num][$ds_num]['numnksamples'] = 0;
							$rra[$rra_num][$ds_num]['sumnksamples'] = 0;
							$rra[$rra_num][$ds_num]['avgnksamples'] = 0;

							/* go through values and find cutoffs */
							$rra[$rra_num][$ds_num]['stddev_killed']   = 0;
							$rra[$rra_num][$ds_num]['variance_killed'] = 0;
							$rra[$rra_num][$ds_num]['outwind_samples'] = 0;
							$rra[$rra_num][$ds_num]['outwind_killed']  = 0;

							/* count the number of kills required */
							if (cacti_sizeof($samples[$rra_num][$ds_num])) {
								foreach($samples[$rra_num][$ds_num] as $timestamp => $sample) {
									if ($this->method == SPIKE_METHOD_FLOAT || $this->method == SPIKE_METHOD_FILL) {
										if ($timestamp >= $this->out_start && $timestamp <= $this->out_end) {
											$rra[$rra_num][$ds_num]['outwind_samples']++;

											if ($this->method == SPIKE_METHOD_FLOAT) {
												if ($this->debug) {
													$this->debug(sprintf("Window Float Found, Date:%s, Value:%s", date('Y-m-d H:i', $timestamp), $sample));
												}

												$rra[$rra_num][$ds_num]['outwind_killed']++;

												$this->out_kills = true;
											} elseif ($this->method == SPIKE_METHOD_FILL) {
												if (!is_numeric($sample) || $sample == 0) {
													$this->debug(sprintf("Window GapFill Found, Date:%s, Value:%s", date('Y-m-d H:i', $timestamp), $sample));

													$rra[$rra_num][$ds_num]['outwind_killed']++;

													$this->out_kills = true;
												}
											}
										}
									} elseif ($this->method == SPIKE_METHOD_STDDEV) {
										if ($this->out_start == 0 || ($timestamp >= $this->out_start && $timestamp <= $this->out_end)) {
											if ($this->out_start > 0) {
												$rra[$rra_num][$ds_num]['outwind_samples']++;
											}

											if (is_numeric($sample) && (($sample > $rra[$rra_num][$ds_num]['max_cutoff']) || ($sample < $rra[$rra_num][$ds_num]['min_cutoff']))) {
												$this->debug(sprintf("StdDev Found, Date:%s, Value:%.2e, StandardDev:%.2e, StdDevLimit:%.2e", date('Y-m-d H:i', $timestamp), $sample, $rra[$rra_num][$ds_num]['stddev'], ($rra[$rra_num][$ds_num]['max_cutoff'] * (1+$this->percent))));

												$rra[$rra_num][$ds_num]['stddev_killed']++;

												if ($this->out_start > 0) {
													$rra[$rra_num][$ds_num]['outwind_killed']++;
												}

												$this->std_kills = true;
											} elseif (is_numeric($sample)) {
												$rra[$rra_num][$ds_num]['numnksamples']++;
												$rra[$rra_num][$ds_num]['sumnksamples'] += $sample;
											}
										} elseif (is_numeric($sample)) {
											$rra[$rra_num][$ds_num]['numnksamples']++;
											$rra[$rra_num][$ds_num]['sumnksamples'] += $sample;
										}
									} elseif ($this->method == SPIKE_METHOD_VARIANCE) {
										if ($this->out_start == 0 || ($timestamp >= $this->out_start && $timestamp <= $this->out_end)) {
											if ($this->out_start > 0) {
												$rra[$rra_num][$ds_num]['outwind_samples']++;
											}

											if (is_numeric($sample) && is_numeric($rra[$rra_num][$ds_num]['variance_avg']) && $sample > ($rra[$rra_num][$ds_num]['variance_avg'] * (1+$this->percent))) {
												$this->debug(sprintf("Variance Found, Date:%s, Value:%.2e, VarianceDev:%.2e, VarianceLimit:%.2e", date('Y-m-d H:i', $timestamp), $sample, $rra[$rra_num][$ds_num]['variance_avg'], ($rra[$rra_num][$ds_num]['variance_avg'] * (1 + $this->percent))));

												$rra[$rra_num][$ds_num]['variance_killed']++;

												if ($this->out_start > 0) {
													$rra[$rra_num][$ds_num]['outwind_killed']++;
												}

												$this->var_kills = true;
											} elseif (is_numeric($sample)) {
												$rra[$rra_num][$ds_num]['numnksamples']++;
												$rra[$rra_num][$ds_num]['sumnksamples'] += $sample;
											}
										} elseif (is_numeric($sample)) {
											$rra[$rra_num][$ds_num]['numnksamples']++;
											$rra[$rra_num][$ds_num]['sumnksamples'] += $sample;
										}
									} elseif (is_numeric($sample)) {
										$rra[$rra_num][$ds_num]['numnksamples']++;
										$rra[$rra_num][$ds_num]['sumnksamples'] += $sample;
									}
								}
							}

							if ($rra[$rra_num][$ds_num]['numnksamples'] > 0) {
								$rra[$rra_num][$ds_num]['avgnksamples'] = $rra[$rra_num][$ds_num]['sumnksamples'] / $rra[$rra_num][$ds_num]['numnksamples'];
							}
						} else {
							$rra[$rra_num][$ds_num]['stddev']          = 'N/A';
							$rra[$rra_num][$ds_num]['average']         = 'N/A';
							$rra[$rra_num][$ds_num]['min_value']       = 'N/A';
							$rra[$rra_num][$ds_num]['max_value']       = 'N/A';
							$rra[$rra_num][$ds_num]['min_cutoff']      = 'N/A';
							$rra[$rra_num][$ds_num]['max_cutoff']      = 'N/A';
							$rra[$rra_num][$ds_num]['numnksamples']    = 'N/A';
							$rra[$rra_num][$ds_num]['sumnksamples']    = 'N/A';
							$rra[$rra_num][$ds_num]['avgnksamples']    = 'N/A';
							$rra[$rra_num][$ds_num]['stddev_killed']   = 'N/A';
							$rra[$rra_num][$ds_num]['variance_killed'] = 'N/A';
							$rra[$rra_num][$ds_num]['outwind_samples'] = 'N/A';
							$rra[$rra_num][$ds_num]['outwind_killed']  = 'N/A';
						}

						$ds_num++;
					}
				}

				$rra_num++;
			}
		}
	}

	/**
	 * Handles the outputstatistics. Used as part of Cacti's lib functionality.
	 *
	 * @param array $rra The RRA.
	 *
	 * @return void No value is returned.
	 */
	private function outputStatistics($rra) {
		if (cacti_sizeof($rra)) {
			if (!$this->html) {
				$this->strout .= "\n";

				$this->strout .= sprintf("%10s %16s %10s %7s %7s %10s %10s %10s %10s %10s %10s %10s %10s %10s %12s %10s\n",
					'Size', 'DataSource', 'CF', 'Samples', 'NonNan', 'Avg', 'StdDev', 'Variance',
					'MaxValue', 'MinValue', 'MaxStdDev', 'MinStdDev', 'StdKilled', 'VarKilled', 'WindSamples', 'WindKilled');

				$this->strout .= sprintf("%10s %16s %10s %7s %7s %10s %10s %10s %10s %10s %10s %10s %10s %10s %12s %10s\n",
					'----------', '---------------', '----------', '-------', '-------', '----------', '----------', '----------',
					'----------', '----------', '----------', '----------', '----------', '----------', '------------',
					'----------');

				foreach($rra as $rra_key => $dses) {
					if (cacti_sizeof($dses)) {
						foreach($dses as $dskey => $ds) {
							$ds = $this->normalizeStatistics($ds);

							$this->strout .= sprintf('%10s %16s %10s %7s %7s ' .
								$this->statFormat($ds['average'], '%10s ', ' %10.2e ') .
								$this->statFormat($ds['stddev'], '%10s ', ' %10.2e ') .
								$this->statFormat($ds['max_value'], '%10s ', ' %10.2e ') .
								$this->statFormat($ds['min_value'], '%10s ', ' %10.2e ') .
								$this->statFormat($ds['max_cutoff'], '%10s ', ' %10.2e ') .
								$this->statFormat($ds['min_cutoff'], '%10s ', ' %10.2e ') .
								'%10s %10s %10s %12s %10s' . PHP_EOL,
								$this->displayTime($this->rra_pdp[$rra_key]),
								$this->ds_name[$dskey],
								$this->rra_cf[$rra_key],
								number_format_i18n($ds['totalsamples']),
								(isset($ds['numsamples']) ? number_format_i18n($ds['numsamples']) : '0'),
								($ds['average']         != 'N/A' ? round($ds['average'], 2)       : 'N/A'),
								($ds['stddev']          != 'N/A' ? round($ds['stddev'], 2)        : 'N/A'),
								($ds['variance_avg']    != 'N/A' ? round($ds['variance_avg'], 2)  : 'N/A'),
								($ds['max_value']       != 'N/A' ? round($ds['max_value'], 2)     : 'N/A'),
								($ds['min_value']       != 'N/A' ? round($ds['min_value'], 2)     : 'N/A'),
								($ds['max_cutoff']      != 'N/A' ? round($ds['max_cutoff'], 2)    : 'N/A'),
								($ds['min_cutoff']      != 'N/A' ? round($ds['min_cutoff'], 2)    : 'N/A'),
								($ds['stddev_killed']   != 'N/A' ? number_format_i18n($ds['stddev_killed'])   : 'N/A'),
								($ds['variance_killed'] != 'N/A' ? number_format_i18n($ds['variance_killed']) : 'N/A'),
								number_format_i18n($ds['outwind_samples']),
								number_format_i18n($ds['outwind_killed']));
						}
					}
				}

				$this->strout .= "\n";
			} else {
				$this->strout .= sprintf("<tr class='tableHeader'><th class='nowrap' style='width:10%%;'>%s</th><th>%s</th><th>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th><th class='right'>%s</th></tr>\n",
					__('Size'), __('DS'), __('CF'), __('Samples'), __('NonNan'), __('Avg'), __('StdDev'), __('Variance'),
					__('MaxValue'), __('MinValue'), __('MaxStdDev'), __('MinStdDev'), __('StdKilled'), __('VarKilled'), __('WindSamples'), __('WindKilled'));

				foreach($rra as $rra_key => $dses) {
					if (cacti_sizeof($dses)) {
						foreach($dses as $dskey => $ds) {
							$ds = $this->normalizeStatistics($ds);

							$this->strout .= sprintf('<tr>' .
								'<td class="nowrap">%s</td>' .
								'<td>%s</td>' .
								'<td class="right">%s</td>' .
								'<td class="right">%s</td>' .
								'<td class="right">%s</td>' .
								$this->statFormat($ds['average'], '<td class="right">%s</td>', '<td class="right">%.2e</td>') .
								$this->statFormat($ds['stddev'], '<td class="right">%s</td>', '<td class="right">%.2e</td>') .
								$this->statFormat($ds['variance_avg'], '<td class="right">%s</td>', '<td class="right">%.2e</td>') .
								$this->statFormat($ds['max_value'], '<td class="right">%s</td>', '<td class="right">%.2e</td>') .
								$this->statFormat($ds['min_value'], '<td class="right">%s</td>', '<td class="right">%.2e</td>') .
								$this->statFormat($ds['max_cutoff'], '<td class="right">%s</td>', '<td class="right">%.2e</td>') .
								$this->statFormat($ds['min_cutoff'], '<td class="right">%s</td>', '<td class="right">%.2e</td>') .
								'<td class="right">%s</td>' .
								'<td class="right">%s</td>' .
								'<td class="right">%s</td>' .
								'<td class="right">%s</td>' .
								"</tr>\n\n",
								$this->displayTime($this->rra_pdp[$rra_key]),
								$this->ds_name[$dskey],
								$this->rra_cf[$rra_key],
								($ds['totalsamples']    != 'N/A' ? number_format_i18n($ds['totalsamples']) : '0'),
								($ds['numsamples']      != 'N/A' ? number_format_i18n($ds['numsamples'])   : '0'),
								($ds['average']         != 'N/A' ? round($ds['average'], 2)       : __('N/A')),
								($ds['stddev']          != 'N/A' ? round($ds['stddev'], 2)        : __('N/A')),
								($ds['variance_avg']    != 'N/A' ? round($ds['variance_avg'], 2)  : __('N/A')),
								($ds['max_value']       != 'N/A' ? round($ds['max_value'], 2)     : __('N/A')),
								($ds['min_value']       != 'N/A' ? round($ds['min_value'], 2)     : __('N/A')),
								($ds['max_cutoff']      != 'N/A' ? round($ds['max_cutoff'], 2)    : __('N/A')),
								($ds['min_cutoff']      != 'N/A' ? round($ds['min_cutoff'], 2)    : __('N/A')),
								($ds['stddev_killed']   != 'N/A' ? number_format_i18n($ds['stddev_killed'])   : __('N/A')),
								($ds['variance_killed'] != 'N/A' ? number_format_i18n($ds['variance_killed']) : __('N/A')),
								($ds['outwind_samples'] != 'N/A' ? number_format_i18n($ds['outwind_samples']) : __('N/A')),
								($ds['outwind_killed']  != 'N/A' ? number_format_i18n($ds['outwind_killed'])  : __('N/A')));
						}
					}
				}
			}
		}
	}

	/**
	 * Handles the updatexml. Used as part of Cacti's lib functionality.
	 *
	 * @param mixed &$output The output.
	 * @param mixed &$rra The RRA.
	 *
	 * @return array An array of results.
	 */
	private function updateXML(&$output, &$rra) {
		$rra_num   = 0;
		$ds_num    = 0;
		$last_num  = array();
		$new_array = array();
		$kills = 0;

		if (cacti_sizeof($output)) {
			foreach($output as $line) {
				if (substr_count($line, '<v>')) {
					$linearray = explode('<v>', $line);

					/* get the timestamp */
					$timestamp_part = $linearray[0];
					if (strpos($timestamp_part, '<timestamp>') !== false) {
						$timestamp_part = str_replace('<row><timestamp>', '', $timestamp_part);
						$timestamp_part = str_replace('</timestamp>', '', $timestamp_part);
						$timestamp = trim($timestamp_part);
					} else {
						$timestamp = 0;
					}

					/* discard the first piece of the exploded line */
					array_shift($linearray);

					/* initialize variables */
					$ds_num         = 0;
					$out_row        = '<row>';


					foreach($linearray as $dsvalue) {
						/* peel off garbage */
						$dsvalue = trim(str_replace('</row>', '', str_replace('</v>', '', $dsvalue)));

						switch($this->method) {
							case SPIKE_METHOD_FLOAT:
								if ($timestamp >= $this->out_start && $timestamp <= $this->out_end) {
									if ($this->avgnan == 'avg') {
										$message = sprintf('Replacing dsvalue %s with average %s', $dsvalue, $rra[$rra_num][$ds_num]['variance_avg']);

										if ($this->debug) {
											cacti_log("DEBUG: $message", false, 'SPIKEKILL');
										}

										$this->debug($message);

										$dsvalue = sprintf('%1.10e', $rra[$rra_num][$ds_num]['variance_avg']);
										$kills++;
										$this->total_kills++;
									} elseif ($this->avgnan == 'last' && isset($rra[$rra_num][$ds_num]['last'])) {
										$message = sprintf('Replacing dsvalue %s with last value %s', $dsvalue, $rra[$rra_num][$ds_num]['last']);

										if ($this->debug) {
											cacti_log("DEBUG: $message", false, 'SPIKEKILL');
										}

										$this->debug($message);

										$dsvalue = $rra[$rra_num][$ds_num]['last'];
										$kills++;
										$this->total_kills++;
									}
								} elseif ($this->debug) {
									cacti_log("DEBUG: ignoring dsvalue {$dsvalue} as we are outside of the time range!", false, 'SPIKEKILL');
								}

								break;
							case SPIKE_METHOD_FILL:
								if ($timestamp >= $this->out_start && $timestamp <= $this->out_end) {
									if ($this->avgnan == 'avg') {
										if (!is_numeric($dsvalue) || $dsvalue == 0) {
											$message = sprintf('Replacing dsvalue %s with average %s', $dsvalue, $rra[$rra_num][$ds_num]['variance_avg']);

											if ($this->debug) {
												cacti_log("DEBUG: $message", false, 'SPIKEKILL');
											}

											$this->debug($message);

											$dsvalue = sprintf('%1.10e', $rra[$rra_num][$ds_num]['variance_avg']);
											$kills++;
											$this->total_kills++;
										}
									} elseif ($this->avgnan == 'last' && isset($rra[$rra_num][$ds_num]['last'])) {
										if (!is_numeric($dsvalue) || $dsvalue == 0) {
											$message = sprintf('Replacing dsvalue %s with last value %s', $dsvalue, $rra[$rra_num][$ds_num]['last']);

											if ($this->debug) {
												cacti_log("DEBUG: $message", false, 'SPIKEKILL');
											}

											$this->debug($message);

											$dsvalue = $rra[$rra_num][$ds_num]['last'];
											$kills++;
											$this->total_kills++;
										}
									}
								} elseif ($this->debug) {
									cacti_log("DEBUG: ignoring dsvalue {$dsvalue} as we are outside of the time range!", false, 'SPIKEKILL');
								}

								break;
							case SPIKE_METHOD_VARIANCE:
								if ($this->out_start == 0 || ($timestamp >= $this->out_start && $timestamp <= $this->out_end)) {
									if (is_numeric($dsvalue) && is_numeric($rra[$rra_num][$ds_num]['variance_avg']) && $dsvalue > (1 + $this->percent) * (float) $rra[$rra_num][$ds_num]['variance_avg']) {
										if ($kills < $this->numspike) {
											if ($this->avgnan == 'avg') {
												if ($this->debug) {
													cacti_log("DEBUG: replacing dsvalue {$dsvalue} with average {$rra[$rra_num][$ds_num]['variance_avg']}", false, 'SPIKEKILL');
												}

												$dsvalue = sprintf('%1.10e', $rra[$rra_num][$ds_num]['variance_avg']);
												$this->total_kills++;
												$kills++;
											} elseif ($this->avgnan == 'last' && isset($last_num[$ds_num])) {
												if ($this->debug) {
													cacti_log("DEBUG: replacing dsvalue {$dsvalue} with last value {$last_num[$ds_num]}", false, 'SPIKEKILL');
												}

												$dsvalue = $last_num[$ds_num];
												$this->total_kills++;
												$kills++;
											} elseif ($this->avgnan == 'nan') {
												if ($this->debug) {
													cacti_log("DEBUG: replacing dsvalue {$dsvalue} with NaN", false, 'SPIKEKILL');
												}

												$dsvalue = 'NaN';
												$this->total_kills++;
												$kills++;
											}
										}
									} elseif (is_numeric($dsvalue)) {
										$last_num[$ds_num] = $dsvalue;
									}
								} elseif (is_numeric($dsvalue)) {
									$last_num[$ds_num] = $dsvalue;
								}

								break;
							case SPIKE_METHOD_STDDEV:
								if ($this->out_start == 0 || ($timestamp >= $this->out_start && $timestamp <= $this->out_end)) {
									if (is_numeric($dsvalue) && (($dsvalue > $rra[$rra_num][$ds_num]['max_cutoff']) ||
										($dsvalue < $rra[$rra_num][$ds_num]['min_cutoff']))) {
										if ($kills < $this->numspike) {
											$rra[$rra_num][$ds_num]['outwind_killed']++;

											if ($this->avgnan == 'avg') {
												if ($this->debug) {
													cacti_log("DEBUG: replacing dsvalue {$dsvalue} with average {$rra[$rra_num][$ds_num]['average']}", false, 'SPIKEKILL');
												}

												$dsvalue = sprintf('%1.10e', $rra[$rra_num][$ds_num]['average']);

												$this->total_kills++;
												$kills++;
											} elseif ($this->avgnan == 'last' && isset($last_num[$ds_num])) {
												if ($this->debug) {
													cacti_log("DEBUG: replacing dsvalue {$dsvalue} with last value {$last_num[$ds_num]}", false, 'SPIKEKILL');
												}

												$dsvalue = $last_num[$ds_num];
												$this->total_kills++;
												$kills++;
											} elseif ($this->avgnan == 'nan') {
												if ($this->debug) {
													cacti_log("DEBUG: replacing dsvalue {$dsvalue} with NaN", false, 'SPIKEKILL');
												}

												$dsvalue = 'NaN';
												$this->total_kills++;
												$kills++;
											}
										}
									} elseif (is_numeric($dsvalue)) {
										$last_num[$ds_num] = $dsvalue;
									}
								} elseif (is_numeric($dsvalue)) {
									$last_num[$ds_num] = $dsvalue;
								}

								break;
						}

						$out_row .= '<v> ' . $dsvalue . '</v>';
						$ds_num++;
					}

					$out_row .= "</row>\n";

					$new_array[] = $out_row;
				} else {
					if (substr_count($line, '</rra>')) {
						$ds_minmax = array();
						$rra_num++;

						$kills    = 0;
						$last_num = array();
					} elseif (substr_count($line, '</database>')) {
						$ds_num++;

						$kills    = 0;
						$last_num = array();
					}

					$new_array[] = $line;
				}
			}
		}

		return $new_array;
	}

	/**
	 * Handles the removecomments. Used as part of Cacti's lib functionality.
	 *
	 * @param mixed &$output The output.
	 *
	 * @return array An array of results.
	 */
	private function removeComments(&$output) {
		$new_array = [];

		if (cacti_sizeof($output)) {
			foreach($output as $line) {
				$line = trim($line);
				if ($line == '') {
					continue;
				} else {
					/* is there a comment, remove it */
					$oline = $line;

					$comment_start = strpos($line, '<!--');
					if ($comment_start === false) {
						/* do nothing no line */
					} else {
						$comment_end = strpos($line, '-->');
						if ($comment_start == 0) {
							$line = trim(substr($line, $comment_end+3));
						} else {
							$line = trim(substr($line,0,$comment_start-1) . substr($line,$comment_end+3));
						}

						if (strpos($line, '<row>') !== false) {
							/* capture the timestamp */
							$stamp     = trim(substr($oline, $comment_start+4, $comment_end-4));
							$stamp     = explode('/', $stamp);
							$timestamp = trim($stamp[1]);
							$line = str_replace('<row><v>', "<row><timestamp> $timestamp </timestamp><v>", $line);
						}
					}

					if ($line != '') {
						$new_array[] = $line;
					}
				}
			}

			/* transfer the new array back to the original array */
			return $new_array;
		}
	}

	/**
	 * Handles the displaytime. Used as part of Cacti's lib functionality.
	 *
	 * @param mixed $pdp The pdp.
	 *
	 * @return string The resulting string.
	 */
	private function displayTime($pdp) {
		$total_time = $pdp * $this->step; // seconds

		if ($total_time < 60) {
			return $total_time . ' secs';
		} else {
			$total_time = $total_time / 60;

			if ($total_time < 60) {
				return $total_time . ' mins';
			} else {
				$total_time = $total_time / 60;

				if ($total_time < 24) {
					return $total_time . ' hours';
				} else {
					$total_time = $total_time / 24;

					return $total_time . ' days';
				}
			}
		}
	}

	/**
	 * Debug. Used as part of Cacti's lib functionality.
	 *
	 * @param string $string The string.
	 *
	 * @return void No value is returned.
	 */
	private function debug($string) {
		if ($this->debug) {
			print 'DEBUG: ' . $string . "\n";
		}
	}

	/**
	 * Handles the processstandarddeviationcalculation. Used as part of Cacti's lib functionality.
	 *
	 * @param array $samples The samples.
	 *
	 * @return mixed The result of the operation, or false on failure.
	 */
	private function processStandardDeviationCalculation($samples) {
		$my_samples = $samples;

		if ($this->out_start > 0) {
			$my_samples = [];

			foreach($samples as $timestamp => $value) {
				if (($timestamp < $this->out_start || $timestamp > $this->out_end) && is_numeric($value)) {
					$my_samples[] = $value;
				}
			}
		}

		return $this->calculateStandardDeviation($my_samples);
	}

	/**
	 * Handles the calculatestandarddeviation. Used as part of Cacti's lib functionality.
	 *
	 * @param array $items The items.
	 *
	 * @return mixed The result of the operation, or false on failure.
	 */
	private function calculateStandardDeviation($items) {
		$sum         = 0;
		$total_items = 0;

		/* remove NaN entries from the data set */
		if (cacti_sizeof($items)) {
			foreach($items as $key => $value) {
				if (is_numeric($value)) {
					$total_items++;

					$sum += $value;
				} else {
					unset($items[$key]);
				}
			}
		}

		if ($total_items < 2) {
			return false;
		}

		$mean  = $sum / $total_items;
		$carry = 0.0;

		foreach ($items as $val) {
			$d = ((float) $val) - $mean;
			$carry += $d * $d;
		}

		return sqrt($carry / $total_items);
	}
}
