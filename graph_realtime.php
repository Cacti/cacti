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

$guest_account = true;

include('./include/auth.php');
include_once('./lib/rrd.php');
include_once('./lib/user_setting_validation.php');

$config['force_storage_location_local'] = true;

/* ================= input validation ================= */
get_filter_request_var('graph_start');
get_filter_request_var('graph_end');
get_filter_request_var('graph_height');
get_filter_request_var('graph_width');
get_filter_request_var('graph_nolegend', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^(true|false)$/')));
get_filter_request_var('local_graph_id');
get_filter_request_var('size');
get_filter_request_var('ds_step');
get_filter_request_var('count');
get_filter_request_var('top');
get_filter_request_var('left');
get_filter_request_var('image_format', FILTER_DEFAULT);
/* ==================================================== */

if (read_config_option('realtime_enabled') != 'on') {
	http_response_code(403);
	print "<html lang='" . html_escape(CACTI_LOCALE) . "' dir='" . get_locale_direction() . "'>\n";
	print "<body>\n";
	print "	<p><strong>" . __('Real-time has been disabled by your administrator.') . "</strong></p>\n";
	print "</body>\n";
	print "</html>\n";
	exit;
}

if (!isset($_SESSION['sess_realtime_hash']) || !cacti_validate_realtime_hash($_SESSION['sess_realtime_hash'])) {
	$_SESSION['sess_realtime_hash'] = generate_hash();
}

$hash = $_SESSION['sess_realtime_hash'];

set_default_action();

switch (get_request_var('action')) {
case 'init':
case 'timespan':
case 'interval':
case 'countdown':
	ob_start();

	$guest_account = true;

	switch (get_request_var('action')) {
	case 'init':
		load_current_session_value('ds_step',        'sess_realtime_ds_step',     read_user_setting('realtime_interval', 10));
		load_current_session_value('graph_start',    'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
		load_current_session_value('size',           'sess_realtime_size',        read_user_setting('realtime_size', $realtime_default_size));
		load_current_session_value('graph_nolegend', 'sess_realtime_nolegend',    read_user_setting('realtime_nolegend', 'false'));

		break;
	case 'timespan':
		load_current_session_value('graph_start',    'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));

		break;
	case 'interval':
		load_current_session_value('ds_step',        'sess_realtime_ds_step',     read_user_setting('realtime_interval', 10));
		load_current_session_value('graph_start',    'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
		load_current_session_value('size',           'sess_realtime_size',        read_user_setting('realtime_size', $realtime_default_size));
		load_current_session_value('graph_nolegend', 'sess_realtime_nolegend',    read_user_setting('realtime_nolegend', 'false'));

		break;
	case 'countdown':
		load_current_session_value('ds_step',        'sess_realtime_ds_step',     read_user_setting('realtime_interval', 10));
		load_current_session_value('graph_start',    'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
		load_current_session_value('size',           'sess_realtime_size',        read_user_setting('realtime_size', $realtime_default_size));
		load_current_session_value('graph_nolegend', 'sess_realtime_nolegend',    read_user_setting('realtime_nolegend', 'false'));

		break;
	default:
		load_current_session_value('ds_step',        'sess_realtime_ds_step',     read_user_setting('realtime_interval', 10));
		load_current_session_value('graph_start',    'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
		load_current_session_value('size',           'sess_realtime_size',        read_user_setting('realtime_size', $realtime_default_size));
		load_current_session_value('graph_nolegend', 'sess_realtime_nolegend',    read_user_setting('realtime_nolegend', 'false'));

		break;
	}

	$graph_data_array = array();

	/* ds */
	$graph_data_array['ds_step'] = read_user_setting('realtime_interval', 10);
	if (!isempty_request_var('ds_step')) {
		$graph_data_array['ds_step']      = get_request_var('ds_step');
		$_SESSION['sess_realtime_dsstep'] = get_request_var('ds_step');
	}

	/* override: graph height (in pixels) */
	if (!isempty_request_var('graph_height') && get_request_var('graph_height') < 3000) {
		$graph_data_array['graph_height'] = get_request_var('graph_height');
	} else {
		$graph_data_array['graph_height'] = 125;
	}

	/* override: graph width (in pixels) */
	if (!isempty_request_var('graph_width') && get_request_var('graph_width') < 3000) {
		$graph_data_array['graph_width'] = get_request_var('graph_width');
	} else {
		$graph_data_array['graph_width'] = 425;
	}

	/* override: skip drawing the legend? */
	if (get_request_var('graph_nolegend') == 'true') {
		$graph_data_array['graph_nolegend'] = 'true';
	}

	$size = (int)get_request_var('size');

	if (!array_key_exists($size, $realtime_sizes)) {
		$size = $realtime_default_size;
	}

	set_request_var('size', $size);
	$_SESSION['sess_realtime_size'] = $size;

	if (isset_request_var('local_graph_id')) {
		$graph_data = db_fetch_row_prepared('SELECT width, height
			FROM graph_templates_graph
			WHERE local_graph_id = ?',
			array(get_request_var('local_graph_id')));

		if (cacti_sizeof($graph_data)) {
			$graph_data_array['graph_height'] = $graph_data['height'];
			$graph_data_array['graph_width']  = $graph_data['width'];
		}
	}

	if ($size < 100) {
		$graph_data_array['graph_height'] = $graph_data_array['graph_height'] * $size / 100;
		$graph_data_array['graph_width']  = $graph_data_array['graph_width']  * $size / 100;
	}

	/* override: graph start */
	if (!isempty_request_var('graph_start')) {
		$graph_data_array['graph_start']  = get_request_var('graph_start');
		if ($graph_data_array['graph_start'] < 0) {
			$graph_data_array['graph_start'] = time() + $graph_data_array['graph_start'];
		}
		$_SESSION['sess_realtime_window'] = abs(get_request_var('graph_start'));
	}

	/* override: graph end */
	if (!isempty_request_var('graph_end')) {
		$graph_data_array['graph_end'] = get_request_var('graph_end');
	} else {
		$graph_data_array['graph_end'] = time();
	}

	/* print RRDtool graph source? */
	if (!isempty_request_var('show_source') && is_realm_allowed(27)) {
		$graph_data_array['print_source'] = get_request_var('show_source');
	}

	/* check ds */
	if ($graph_data_array['ds_step'] < 1) {
		$graph_data_array['ds_step'] = read_user_setting('realtime_interval', 10);
	}

	// Determine the graph type of the output
	if (!isset_request_var('image_format')) {
		$type   = db_fetch_cell_prepared('SELECT image_format_id
			FROM graph_templates_graph
			WHERE local_graph_id = ?',
			array(get_request_var('local_graph_id')));

		switch($type) {
		case '1':
			$gtype = 'png';
			break;
		case '3':
			$gtype = 'svg+xml';
			break;
		default:
			$gtype = 'png';
			break;
		}
	} else {
		switch(strtolower(get_nfilter_request_var('image_format'))) {
		case 'png':
			$gtype = 'png';
			break;
		case 'svg':
			$gtype = 'svg+xml';
			break;
		default:
			$gtype = 'png';
			break;
		}
	}

	$graph_data_array['image_format'] = $gtype;

	/* call poller */
	$local_graph_id = get_filter_request_var('local_graph_id');

	if ($local_graph_id <= 0 || !is_graph_allowed($local_graph_id)) {
		ob_end_clean();
		http_response_code(403);
		print json_encode(array('error' => __('GRAPH ACCESS DENIED')));
		exit;
	}

	$ds_step = cacti_sanitize_realtime_interval($graph_data_array['ds_step'], $realtime_refresh ?? array(), 10);
	$graph_data_array['ds_step'] = $ds_step;

	$graph_rrd      = read_config_option('realtime_cache_path') . '/user_' . $hash . '_lgi_' . $local_graph_id . '.png';
	$php_binary     = cacti_escapeshellcmd(read_config_option('path_php_binary'));
	$script_path    = cacti_escapeshellarg($config['base_path'] . '/poller_realtime.php');
	$args           = '--graph=' . $local_graph_id . ' --interval=' . $ds_step . ' --poller_id=' . cacti_escapeshellarg($hash);

	shell_exec($php_binary . ' -q ' . $script_path . ' ' . $args);

	/* construct the image name  */
	$graph_data_array['export_realtime'] = $graph_rrd;
	$graph_data_array['output_flag']     = RRDTOOL_OUTPUT_GRAPH_DATA;
	$null_param = array();

	$output = rrdtool_function_graph($local_graph_id, '', $graph_data_array, '', $null_param, $_SESSION['sess_user_id']);

	$error = '';
	if (file_exists($graph_rrd)) {
		$graph_contents = file_get_contents($graph_rrd);
		if (preg_match('/^ERROR/',$graph_contents)) {
			$error = $graph_contents;
			$output = '';
		}
	}

	if (empty($output) && empty($error)) {
		$graph_data_array['get_error'] = true;
		$null_param = array();
		rrdtool_function_graph($local_graph_id, '', $graph_data_array, '', $null_param, $_SESSION['sess_user_id']);

		$error = ob_get_contents();

		if (read_config_option('stats_poller') == '') {
			$error = __('The Cacti Poller has not run yet.');
		}
	}

	if (!empty($error)) {
		$graph_data_array['get_error'] = true;
		if (isset($graph_data_array['graph_width']) && isset($graph_data_array['graph_height'])) {
			$graph_contents = rrdtool_create_error_image($error, $graph_data_array['graph_width'], $graph_data_array['graph_height']);
		} else {
			$graph_contents = rrdtool_create_error_image($error);
		}

		ob_end_clean();

		if ($graph_contents === false) {
			$graph_contents = file_get_contents(__DIR__ . '/images/cacti_error_image.png');
		}
	}

	if (isset($graph_contents)) {
		$data = base64_encode($graph_contents);
	} else {
		$data = '';
	}

	/* save user preferences */
	$realtime_is_guest = cacti_user_is_guest_account($_SESSION['sess_user_id'] ?? 0, get_guest_account());
	$safe_nolegend     = (get_request_var('graph_nolegend') == 'true') ? 'true' : 'false';
	$safe_gwindow      = cacti_sanitize_positive_int_setting(abs((int) get_request_var('graph_start')), 60, 1, 86400);

	if (!$realtime_is_guest) {
		set_user_setting('realtime_interval', $ds_step);
		set_user_setting('realtime_gwindow', $safe_gwindow);
		set_user_setting('realtime_size', $size);
		set_user_setting('realtime_nolegend', $safe_nolegend);
	}

	$_SESSION['sess_realtime_ds_step']     = $ds_step;
	$_SESSION['sess_realtime_graph_start'] = get_request_var('graph_start');
	$_SESSION['sess_realtime_size']        = $size;
	$_SESSION['sess_realtime_nolegend']    = $safe_nolegend;

	/* send text information back to browser as well as image information */
	$return_array = array(
		'local_graph_id' => $local_graph_id,
		'top'            => get_request_var('top'),
		'left'           => get_request_var('left'),
		'ds_step'        => html_escape(isset($_SESSION['sess_realtime_ds_step']) ? $_SESSION['sess_realtime_ds_step']:$graph_data_array['ds_step']),
		'graph_start'    => html_escape(isset($_SESSION['sess_realtime_graph_start']) ? $_SESSION['sess_realtime_graph_start']:$graph_data_array['graph_start']),
		'size'           => html_escape(isset($_SESSION['sess_realtime_size']) ? $_SESSION['sess_realtime_size']:read_user_setting('realtime_size', $realtime_default_size)),
		'thumbnails'     => html_escape(isset($_SESSION['sess_realtime_nolegend']) ? $_SESSION['sess_realtime_nolegend']:'false'),
		'data'           => (isset($data) ? $data:''),
		'image_format'   => $graph_data_array['image_format']
	);

	print json_encode($return_array);

	exit;
	break;
case 'view':
	$local_graph_id = get_filter_request_var('local_graph_id');

	if ($local_graph_id <= 0 || !is_graph_allowed($local_graph_id)) {
		http_response_code(403);
		exit;
	}

	$graph_rrd = read_config_option('realtime_cache_path') . '/user_' . $hash . '_lgi_' . $local_graph_id . '.png';

	if (file_exists($graph_rrd)) {
		print base64_encode(file_get_contents($graph_rrd));
	}

	exit;
	break;
default:
	load_current_session_value('ds_step',        'sess_realtime_ds_step',     read_user_setting('realtime_interval', 10));
	load_current_session_value('graph_start',    'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
	load_current_session_value('size',           'sess_realtime_size',        read_user_setting('realtime_size', $realtime_default_size));
	load_current_session_value('graph_nolegend', 'sess_realtime_nolegend',    read_user_setting('realtime_nolegend', 'false'));

	$size = (int)get_request_var('size');

	if (!array_key_exists($size, $realtime_sizes)) {
		$size = $realtime_default_size;
	}

	set_request_var('size', $size);
	$_SESSION['sess_realtime_size'] = $size;

	break;
}

/* ================= input validation ================= */
get_filter_request_var('ds_step');
get_filter_request_var('local_graph_id');
get_filter_request_var('graph_start');
get_filter_request_var('size');
/* ==================================================== */

$init = '';

if (!isset($_SESSION['sess_realtime_ds_step'])) {
	load_current_session_value('ds_step', 'sess_realtime_ds_step', read_user_setting('realtime_interval', 10));
} else {
	set_request_var('ds_step', $_SESSION['sess_realtime_ds_step']);
}

if (!isset($_SESSION['sess_realtime_graph_start'])) {
	load_current_session_value('graph_start', 'sess_realtime_graph_start', read_user_setting('realtime_gwindow', 60));
} else {
	set_request_var('graph_start', $_SESSION['sess_realtime_graph_start']);
}

/* save user preferences */
if (!cacti_user_is_guest_account($_SESSION['sess_user_id'] ?? 0, get_guest_account())) {
	set_user_setting('realtime_interval', cacti_sanitize_realtime_interval(get_request_var('ds_step'), $realtime_refresh ?? array(), 10));
	set_user_setting('realtime_gwindow', cacti_sanitize_positive_int_setting(abs((int) get_request_var('graph_start')), 60, 1, 86400));
	set_user_setting('realtime_size', cacti_sanitize_positive_int_setting(get_request_var('size'), 100, 10, 100));
	set_user_setting('realtime_nolegend', (get_request_var('graph_nolegend') == 'true') ? 'true' : 'false');
}

if (!is_dir(read_config_option('realtime_cache_path'))) {
	print "<html lang='" . html_escape(CACTI_LOCALE) . "' dir='" . get_locale_direction() . "'>\n";
	print "<body>\n";
	print "	<p><strong>" . __('The Image Cache Directory does not exist.  Please first create it and set permissions and then attempt to open another Real-time graph.') . "</strong></p>\n";
	print "</body>\n";
	print "</html>\n";
	exit;
} elseif (!is_writable(read_config_option('realtime_cache_path'))) {
	print "<html lang='" . html_escape(CACTI_LOCALE) . "' dir='" . get_locale_direction() . "'>\n";
	print "<body>\n";
	print "	<p><strong>" . __('The Image Cache Directory is not writable.  Please set permissions and then attempt to open another Real-time graph.') . "</strong></p>\n";
	print "</body>\n";
	print "</html>\n";
	exit;
}

$selectedTheme = get_selected_theme();

?>
<!DOCTYPE html>
<html lang='<?php print CACTI_LOCALE;?>' dir='<?php print get_locale_direction();?>'>
<head>
	<?php html_common_header(__('Cacti Real-time Graphing'));?>
    <?php include($config['base_path'] . '/include/global_session.php'); ?>
</head>
<body style='font-size:12px;'>
	<form method='post' action='graph_realtime.php' id='gform'>
		<div id='rtfilter' class='cactiTable center'>
			<div class='filterTable even'>
				<label for='graph_start'><?php print __('Presets');?></label>
				<select id='graph_start' onChange='imageOptionsChanged("timespan")'>
					<?php
					foreach ($realtime_window as $interval => $text) {
						printf('<option value="%d"%s>%s</option>',
							$interval, $interval == abs((int) get_request_var('graph_start')) ? ' selected="selected"' : '', $text
						);
					}
					?>
				</select>
				<label for='ds_step'><?php print __('Refresh Interval');?></label>
				<select id='ds_step' onChange='imageOptionsChanged("interval")'>
					<?php
					$min_refresh = read_config_option('realtime_interval');
					foreach ($realtime_refresh as $interval => $text) {
						if ($interval >= $min_refresh) {
							printf('<option value="%d"%s>%s</option>',
								$interval, $interval == get_request_var('ds_step') ? ' selected="selected"' : '', $text
							);
						}
					}
				?>
				</select>
				<label for='size'><?php print __('Size');?></label>
				<select id='size' onChange='imageOptionsChanged("interval")'>
					<?php
					foreach ($realtime_sizes as $key => $value) {
						printf('<option value="%d"%s>%s</option>',
							$key, $key == get_request_var('size') ? ' selected="selected"' : '', $value
						);
					}
					?>
				</select>
				<input type='checkbox' id='thumbnails' onChange='imageOptionsChanged("interval")' <?php print get_request_var('graph_nolegend') == 'true' ? 'checked':'';?>>
				<label for='thumbnails'><?php print __('Thumbnails');?></label>
			</div>
		</div>
		<div class='cactiTable center'>
			<span id='countdown'><?php print __('%d seconds left.',  get_request_var('ds_step')); ?></span>
		</div>
		<div id='image' class='center' style='padding:2px;'></div>
		<input type='hidden' id='url_path' name='url_path' value='<?php echo $config['url_path'];?>'/>
		<input type='hidden' id='local_graph_id' name='local_graph_id' value='<?php echo get_filter_request_var('local_graph_id'); ?>'/>
		<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

		var url;
		var ds_step = 0;
		var sizeset = false;
		var count   = 0;
		var realtimePopout = true;
		var refreshIsLogout= false;
		var refreshPage=urlPath+'/graph_realtime.php?action=countdown&size='+$('#size').val();
		var refreshMSeconds=999999999;
		var myCountdown = {};
		var secondsLeft = <?php print json_encode(__(' seconds left.'));?>;

		function countdown_update() {
			ds_step--;

			if (ds_step < 0) {
				ds_step = $('#ds_step').val();
				imageOptionsChanged('countdown');
				sizeset = false;
			}

			setRealtimeWindowSize();

			$('#countdown').empty().html(ds_step + secondsLeft);

			count++;

			destroy(myCountdown);

			myCountdown = setTimeout(function() {
				countdown_update();
			}, 1000);
		}

		$(function() {
			imageOptionsChanged('init');
			myCountdown = setTimeout(function() {
				countdown_update();
			}, 1000);
		});

		</script>
	</form>
</body>
</html>
