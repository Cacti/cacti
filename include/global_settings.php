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

// Symfony Validator is an optional composer dependency. global_settings.php is
// included by global.php before vendor/autoload.php is registered (line 625 vs
// 636). Guard the require so that the autoloader is available when the closures
// in the constraints arrays are eventually invoked by CactiSettings::validate().
if (file_exists(CACTI_PATH_INCLUDE . '/vendor/autoload.php')) {
	require_once(CACTI_PATH_INCLUDE . '/vendor/autoload.php');
}

use Symfony\Component\Validator\Constraints as Assert;

$dir = dir(CACTI_PATH_INCLUDE . '/themes/');

// Work around issue where phpstan is not detecting globals

include_once(__DIR__ . '/global_arrays.php');

global $attachment_sizes, $attach_types, $audit_retentions, $auth_methods, $automation_log_levels;
global $availability_options, $boost_max_memory, $boost_max_rows_per_select;
global $boost_max_runtime, $boost_refresh_interval, $config, $copyrights;
global $cron_intervals, $daily_timespans, $datechar, $dateformats;
global $dsstats_hourly_avg, $dsstats_max_memory, $dsstats_refresh_interval;
global $graph_color_alpha, $graphs_per_page, $graph_timeshifts, $graph_timespans;
global $graph_views, $graph_weekdays, $i18n_modes, $i18n_supported_languages;
global $image_types, $item_rows, $logfile_actions, $logfile_expansion;
global $logfile_options, $logfile_validation, $logfile_verbosity, $logrotate_frequency;
global $log_tail_lines, $monthly_timespans, $page_refresh_interval, $ping_methods;
global $poller_intervals, $poller_options, $poller_sync_intervals, $realtime_refresh;
global $realtime_window, $reindex_types, $rrdcheck_intervals, $rrdtool_versions;
global $snmp_auth_protocols, $snmp_priv_protocols, $snmp_security_levels;
global $snmp_versions, $themes, $timespans, $user_auth_realm_filenames;
global $weekly_timespans, $yearly_timespans;

// Workaround End

if ($dir !== false) {
	while (false !== ($entry = $dir->read())) {
		if ($entry != '.' && $entry != '..') {
			if (is_dir(CACTI_PATH_INCLUDE . '/themes/' . $entry)) {
				$themes[$entry] = __(ucwords($entry));
			}
		}
	}

	asort($themes);
	$dir->close();
}

// tab information
$tabs = [
	'general'        => __('General'),
	'path'           => __('Paths'),
	'logging'        => __('Logging'),
	'snmp'           => __('Device Defaults'),
	'poller'         => __('Poller'),
	'queue'          => __('Queue'),
	'scheduler'      => __('Scheduler'),
	'data'           => __('Data/Statistics'),
	'visual'         => __('Visual'),
	'authentication' => __('Authentication'),
	'boost'          => __('Boost'),
	'spikes'         => __('Spikes'),
	'mail'           => __('Mail/Reporting/DNS/Proxy'),
	'audit'          => __('Audit')
];

$tabs_graphs = [
	'general'   => __('General Settings'),
	'timespan'  => __('Time Spanning/Shifting'),
	'thumbnail' => __('Graph Thumbnail Settings'),
	'tree'      => __('Tree Settings'),
	'fonts'     => __('Graph Fonts')
];

if (db_table_exists('plugin_config')) {
	$logplugins = array_rekey(db_fetch_assoc('SELECT directory AS id, name
		FROM plugin_config
		WHERE status = 1
		ORDER BY name'), 'id', 'name');
} else {
	$logplugins = [];
}

// get the files for selective logging
if (is_array($user_auth_realm_filenames)) {
	$realm_files  = array_keys($user_auth_realm_filenames);

	foreach ($realm_files as $file) {
		$logfiles[$file] = $file;
	}
}

// we need this list of files for selective debug
$no_http_header_files = [
	'add_device.php',
	'add_graphs.php',
	'add_perms.php',
	'add_tree.php',
	'boost_rrdupdate.php',
	'cmd.php',
	'cmd_realtime.php',
	'copy_user.php',
	'host_update_template.php',
	'poller_automation.php',
	'poller_boost.php',
	'poller_commands.php',
	'poller_dsstats.php',
	'poller_export.php',
	'poller_graphs_reapply_names.php',
	'poller_maintenance.php',
	'poller_output_empty.php',
	'poller.php',
	'poller_realtime.php',
	'poller_recovery.php',
	'poller_reindex_hosts.php',
	'poller_reports.php',
	'poller_spikekill.php',
	'query_host_cpu.php',
	'query_host_partitions.php',
	'rebuild_poller_cache.php',
	'remote_agent.php',
	'repair_database.php',
	'script_server.php',
	'snmpagent_mibcachechild.php',
	'snmpagent_mibcache.php',
	'snmpagent_persist.php',
	'sql.php',
	'ss_host_cpu.php',
	'ss_host_disk.php',
	'ss_sql.php',
	'structure_rra_paths.php',
];

$logfiles['poller_realtime.php'] = 'poller_realtime.php';
$logfiles['cmd_realtime.php']    = 'cmd_realtime.php';

asort($logfiles);

$mail_methods = [
	CACTI_MAIL_PHP      => __('PHP Mail() Function'),
	CACTI_MAIL_SENDMAIL => __('Sendmail'),
	CACTI_MAIL_SMTP     => __('SMTP'),
	CACTI_MAIL_OAUTH2   => __('OAuth 2')
];

if (CACTI_SERVER_OS == 'win32') {
	unset($mail_methods[CACTI_MAIL_SENDMAIL]);
}

// cache the admin account
$admin_account = '0';

if (isset($_SESSION['admin_account']) && isset($_SESSION[SESS_USER_ID])) {
	$admin_account = $_SESSION['admin_account'];
} elseif (isset($_SESSION[SESS_USER_ID])) {
	$admin_account = db_fetch_cell('SELECT value FROM settings WHERE name="admin_user"');

	if (!empty($admin_account)) {
		$_SESSION['admin_account'] = db_qstr($admin_account) . ', ' . $_SESSION[SESS_USER_ID];
	} else {
		$_SESSION['admin_account'] = $_SESSION[SESS_USER_ID];
	}
}

$settings = [];

// setting information
$settings['path'] = [
	'dependent_header' => [
		'friendly_name' => __('Required Tool Paths'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'path_snmpwalk' => [
		'friendly_name' => __('snmpwalk Binary Path'),
		'description'   => __('The path to your snmpwalk binary.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'default'       => '',
		'max_length'    => '255',
		'constraints'   => [
			fn (): Assert\Length => new Assert\Length(min: 1, max: 255, minMessage: __('must not be empty.'), maxMessage: __('must be 255 characters or fewer.')),
		],
	],
	'path_snmpget' => [
		'friendly_name' => __('snmpget Binary Path'),
		'description'   => __('The path to your snmpget binary.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'default'       => '',
		'max_length'    => '255',
		'constraints'   => [
			fn (): Assert\Length => new Assert\Length(min: 1, max: 255, minMessage: __('must not be empty.'), maxMessage: __('must be 255 characters or fewer.')),
		],
	],
	'path_snmpbulkwalk' => [
		'friendly_name' => __('snmpbulkwalk Binary Path'),
		'description'   => __('The path to your snmpbulkwalk binary.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'max_length'    => '255'
	],
	'path_snmpgetnext' => [
		'friendly_name' => __('snmpgetnext Binary Path'),
		'description'   => __('The path to your snmpgetnext binary.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'default'       => '',
		'max_length'    => '255'
	],
	'path_snmptrap' => [
		'friendly_name' => __('snmptrap Binary Path'),
		'description'   => __('The path to your snmptrap binary.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'max_length'    => '255'
	],
	'path_rrdtool' => [
		'friendly_name' => __('RRDtool Binary Path'),
		'description'   => __('The path to the rrdtool binary.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'default'       => '',
		'max_length'    => '255',
		'constraints'   => [
			fn (): Assert\NotBlank => new Assert\NotBlank(message: __('must not be empty.')),
			fn (): Assert\Length => new Assert\Length(min: 1, max: 255, minMessage: __('must not be empty.'), maxMessage: __('must be 255 characters or fewer.')),
		],
	],
	'path_php_binary' => [
		'friendly_name' => __('PHP Binary Path'),
		'description'   => __('The path to your PHP binary file (may require a php recompile to get this file).'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'default'       => '',
		'max_length'    => '255',
		'constraints'   => [
			fn (): Assert\NotBlank => new Assert\NotBlank(message: __('must not be empty.')),
			fn (): Assert\Length => new Assert\Length(min: 1, max: 255, minMessage: __('must not be empty.'), maxMessage: __('must be 255 characters or fewer.')),
		],
	],
	'path_composer' => [
		'friendly_name' => __('Composer Binary Path'),
		'description'   => __('The path to the composer binary.  Composer is required when installing or upgrading a Cacti instance whose include/vendor directory is not pre-packaged, for example a Git checkout.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'max_length'    => '255'
	],
	'path_fping' => [
		'friendly_name' => __('FPing Binary Path'),
		'description'   => __('The path to the FPing binary file which provides for a more precise ping command.'),
		'method'        => 'filepath',
		'file_type'     => 'binary',
		'max_length'    => '255'
	],
	'logging_header' => [
		'friendly_name' => __('Logging'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'path_cactilog' => [
		'friendly_name' => __('Cacti Log Path'),
		'description'   => __('The path to your Cacti log file (if blank, defaults to &lt;path_cacti&gt;/log/cacti.log)'),
		'method'        => 'filepath',
		'file_type'     => 'ascii',
		'default'       => CACTI_PATH_LOG . '/cacti.log',
		'max_length'    => '255',
		'install_check' => 'writable',
		'install_blank' => true
	],
	'path_stderrlog' => [
		'friendly_name'    => __('Poller Standard Error Log Path'),
		'description'      => __('If you are having issues with Cacti\'s Data Collectors, set this file path and the Data Collectors standard error will be redirected to this file'),
		'method'           => 'filepath',
		'file_type'        => 'ascii',
		'default'          => CACTI_PATH_LOG . '/cacti_stderr.log',
		'max_length'       => '255',
		'install_check'    => 'writable',
		'install_optional' => true
	],
	'path_boost_log' => [
		'friendly_name' => __('Boost Debug Log'),
		'description'   => __('This is the Log file where Boost will write its information to.  It much be located in the same directory as the Cacti Log file.'),
		'method'        => 'filepath',
		'file_type'     => 'ascii',
		'default'       => CACTI_PATH_LOG . '/boost.log',
		'max_length'    => '255'
	],
	'pollerpaths_header' => [
		'friendly_name' => __('Alternate Poller Path'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'path_spine' => [
		'friendly_name'    => __('Spine Binary File Location'),
		'description'      => __('The path to Spine binary.'),
		'method'           => 'filepath',
		'file_type'        => 'binary',
		'default'          => '',
		'max_length'       => '255',
		'install_optional' => true,
	],
	'path_spine_config' => [
		'friendly_name'    => __('Spine Config File Path'),
		'description'      => __('The path to Spine configuration file.  By default, in the cwd of Spine, or /etc if not specified.'),
		'method'           => 'filepath',
		'file_type'        => 'ascii',
		'max_length'       => '255',
		'install_optional' => true,
	],
	'rrdclean_header' => [
		'friendly_name' => __('RRD Cleaner'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'rrd_autoclean' => [
		'friendly_name' => __('RRDfile Auto Clean'),
		'description'   => __('Automatically archive or delete RRDfiles when their corresponding Data Sources are removed from Cacti'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'rrd_autoclean_method' => [
		'friendly_name' => __('RRDfile Auto Clean Method'),
		'description'   => __('The method used to Clean RRDfiles from Cacti after their Data Sources are deleted.'),
		'method'        => 'drop_array',
		'array'         => [
			'1' => __('Delete'),
			'3' => __('Archive')
		],
		'default' => '1'
	],
	'rrd_archive' => [
		'friendly_name' => __('Archive directory'),
		'description'   => __('This is the directory where RRDfiles are <strong>moved</strong> for archiving'),
		'method'        => 'dirpath',
		'default'       => CACTI_PATH_RRA . '/archive/',
		'max_length'    => 255,
	]
];

$settings['logging'] = [
	'poller_specific_header' => [
		'friendly_name' => __('Log Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'log_destination' => [
		'friendly_name' => __('Log Destination'),
		'description'   => __('How will Cacti handle event logging.'),
		'method'        => 'drop_array',
		'default'       => 1,
		'array'         => $logfile_options
	],
	'log_action' => [
		'friendly_name' => __('Log Actions'),
		'description'   => __('What Log Actions do you wish to provide to the Cacti Administrator.  You can grant either purge, rotate, or both purge and rotate.  Base files can be both purged and rotated, and already rotated files can only be purged if you grant that permission.'),
		'method'        => 'drop_array',
		'default'       => LOG_ACTION_PURGE,
		'array'         => $logfile_actions
	],
	'log_verbosity' => [
		'friendly_name' => __('Generic Log Level'),
		'description'   => __('What level of detail do you want sent to the log file.  WARNING: Leaving in any other status than NONE or LOW can exhaust your disk space rapidly.'),
		'method'        => 'drop_array',
		'default'       => POLLER_VERBOSITY_LOW,
		'array'         => $logfile_verbosity
	],
	'log_expand' => [
		'friendly_name' => __('Expand log details'),
		'description'   => __('What level of expansion do you want on the log file? Increase expansion can slow search results'),
		'method'        => 'drop_array',
		'default'       => LOG_EXPAND_FULL,
		'array'         => $logfile_expansion
	],
	'log_validation' => [
		'friendly_name' => __('Log Input Validation Issues'),
		'description'   => __('Record when request fields are accessed without going through proper input validation'),
		'method'        => 'drop_array',
		'array'         => $logfile_validation,
		'default'       => ''
	],
	'data_source_trace' => [
		'friendly_name' => __('Data Source Tracing'),
		'description'   => __('A developer only option to trace the creation of Data Sources mainly around checks for uniqueness'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'log_ignored_errors' => [
		'friendly_name' => __('Log Ignored General Errors'),
		'description'   => __('Cacti will mask certain errors that are often times considered fatal and that would otherwise disable plugins and additionally confuse some users.  If you wish to see these errors instead, check the checkbox.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'selective_debug' => [
		'friendly_name'     => __('Selective File Debug'),
		'description'       => __('Select which files you wish to place in Debug mode regardless of the Generic Log Level setting.  Any files selected will be treated as they are in Debug mode.'),
		'method'            => 'drop_multi',
		'array'             => $logfiles,
		'select_all_text'   => __('Select File(s)'),
		'select_count_text' => __('Files Selected'),
		'default'           => ''
	],
	'selective_plugin_debug' => [
		'friendly_name'     => __('Selective Plugin Debug'),
		'description'       => __('Select which Plugins you wish to place in Debug mode regardless of the Generic Log Level setting.  Any files used by this plugin will be treated as they are in Debug mode.'),
		'method'            => 'drop_multi',
		'array'             => $logplugins,
		'select_all_text'   => __('Select Plugin(s)'),
		'select_count_text' => __('Plugins Selected'),
		'default'           => ''
	],
	'selective_device_debug' => [
		'friendly_name' => __('Selective Device Debug'),
		'description'   => __('A comma delimited list of Device ID\'s that you wish to be in Debug mode during data collection.  This Debug level is only in place during the Cacti polling process.'),
		'method'        => 'textbox',
		'size'          => '30',
		'max_length'    => 30,
		'default'       => ''
	],
	'poller_log' => [
		'friendly_name' => __('Syslog/Eventlog Item Selection'),
		'description'   => __('When using Syslog/Eventlog for logging, the Cacti log messages that will be forwarded to the Syslog/Eventlog.'),
		'method'        => 'checkbox_group',
		'tab'           => 'poller',
		'items'         => [
			'log_pstats' => [
				'friendly_name' => __('Statistics'),
				'default'       => ''
			],
			'log_pwarn' => [
				'friendly_name' => __('Warnings'),
				'default'       => ''
			],
			'log_perror' => [
				'friendly_name' => __('Errors'),
				'default'       => 'on'
			]
		]
	],
	'log_rotation' => [
		'friendly_name' => __('Log Rotation'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'logrotate_enabled' => [
		'friendly_name' => __('Rotate the Cacti Log'),
		'description'   => __('This option will rotate the Cacti Log periodically.'),
		'method'        => 'checkbox',
		'default'       => 'on',
	],
	'logrotate_frequency' => [
		'friendly_name' => __('Rotation Frequency'),
		'description'   => __('At what frequency would you like to rotate your logs?'),
		'method'        => 'drop_array',
		'default'       => '1',
		'array'         => $logrotate_frequency
	],
	'logrotate_retain' => [
		'friendly_name' => __('Log Retention'),
		'description'   => __('How many log files do you wish to retain?  Use 0 to never remove any logs. (0-365)'),
		'method'        => 'textbox',
		'default'       => '7',
		'max_length'    => 3,
		'size'          => 4
	],
];

$settings['general'] = [
	'i18n_header' => [
		'friendly_name' => __('Internationalization (i18n)'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'i18n_language_support' => [
		'friendly_name' => __('Language Support'),
		'description'   => __('Choose \'enabled\' to allow the localization of Cacti. The strict mode requires that the requested language will also be supported by all plugins being installed at your system. If that\'s not the fact everything will be displayed in English.'),
		'method'        => 'drop_array',
		'default'       => '1',
		'array'         => $i18n_modes
	],
	'i18n_default_language' => [
		'friendly_name' => __('Language'),
		'description'   => __('Default language for this system.'),
		'method'        => 'drop_language',
		'default'       => 'en-US',
		'array'         => get_installed_locales()
	],
	'i18n_auto_detection' => [
		'friendly_name' => __('Auto Language Detection'),
		'description'   => __('Allow to automatically determine the \'default\' language of the user and provide it at login time if that language is supported by Cacti. If disabled, the default language will be in force until the user elects another language.'),
		'method'        => 'drop_array',
		'default'       => '1',
		'array'         => [
			'0' => __('Disabled'),
			'1' => __('Enabled')
		]
	],
	'i18n_language_handler' => [
		'friendly_name' => __('Preferred Language Processor'),
		'description'   => __('Cacti includes support for multiple alternate Language Translation Processors.  If none is selected Cacti will attempt to use the first one found.'),
		'method'        => 'drop_array',
		'default'       => CACTI_LANGUAGE_HANDLER_DEFAULT,
		'array'         => $i18n_supported_languages
	],
	'client_timezone_support' => [
		'friendly_name' => __('Client TimeZone Support'),
		'description'   => __('How should Cacti support Client Dates based upon the Client browsers timezone.'),
		'method'        => 'drop_array',
		'array'         => [
			'0' => __('Disabled'),
			'1' => __('Enabled')
		],
		'default' => '0'
	],
	'default_date_format' => [
		'friendly_name' => __('Date Display Format'),
		'description'   => __('The System default date format to use in Cacti.'),
		'method'        => 'drop_array',
		'array'         => $dateformats,
		'default'       => GD_Y_MO_D
	],
	'default_datechar' => [
		'friendly_name' => __('Date Separator'),
		'description'   => __('The System default date separator to be used in Cacti.'),
		'method'        => 'drop_array',
		'array'         => $datechar,
		'default'       => GDC_HYPHEN
	],
	'other1_header' => [
		'friendly_name' => __('Other Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'site_location_filter' => [
		'friendly_name' => __('Show only site specific locations'),
		'description'   => __('Show only locations that are available at a devices selected site.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'default_has' => [
		'friendly_name' => __('Has Graphs/Data Sources Checked'),
		'description'   => __('Should the Has Graphs and Has Data Sources be Checked by Default.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'rrdtool_version' => [
		'friendly_name' => __('RRDtool Version'),
		'description'   => __('The version of RRDtool that you have installed.'),
		'method'        => 'drop_array',
		'default'       => '1.5.0',
		'array'         => $rrdtool_versions,
	],
	'enable_rrdtool_gradient_support' => [
		'friendly_name' => __('Enable Gradient Support'),
		'description'   => __('Enabled Gradient Support for AREA and STACK charts.'),
		'default'       => '',
		'method'        => 'checkbox',
	],
	'graph_auth_method' => [
		'friendly_name' => __('Graph Permission Method'),
		'description'   => __('There are four methods for determining a User\'s Graph Permissions.  The first is \'Permissive\'.  Under the \'Permissive\' setting, a User only needs access to either the Graph, Device or Graph Template to gain access to the Graphs that apply to them.  Under \'Restrictive\', the User must have access to the Graph itself, or to both the Device and the Graph Template, to gain access to the Graph.  These first two methods have scalability problems for very large installs.  So, two additional options are available.  They are \'Device Based\', which means if you have access to the Device, you get access to it\'s Graphs.  And lastly \'Graph Template Based\', which means if you have access to the \'Graph Template\' you get access to all Device Graphs of that Template.'),
		'method'        => 'drop_array',
		'default'       => '1',
		'array'         => [
			'1' => __('Permissive'),
			'2' => __('Restrictive'),
			'3' => __('Device Based'),
			'4' => __('Graph Template Based'),
		]
	],
	'grds_creation_method' => [
		'method'        => 'drop_array',
		'friendly_name' => __('Graph/Data Source Creation Method'),
		'description'   => __('If set to Simple, Graphs and Data Sources can only be created from New Graphs.  If Advanced, legacy Graph and Data Source creation is supported.'),
		'default'       => '0',
		'array'         => [
			'0' => __('Simple'),
			'1' => __('Advanced')
		]
	],
	'hide_form_description' => [
		'friendly_name' => __('Show Form/Setting Help Inline'),
		'description'   => __('When checked, Form and Setting Help will be show inline.  Otherwise it will be presented when hovering over the help button.'),
		'default'       => '',
		'method'        => 'checkbox',
	],
	'local_documentation' => [
		'friendly_name' => __('Local Page Help Only'),
		'description'   => __('By default Cacti page help is located at www.cacti.net/docs.  However, if your system does not have access to the Internet, you may download the documentation locally in HTML format and host it in the \'docs\' location of you Cacti server.  If you choose only to leverage the local location for page help documentation, check this checkbox.'),
		'default'       => '',
		'method'        => 'checkbox',
	],
	'deletion_verification' => [
		'friendly_name' => __('Deletion Verification'),
		'description'   => __('Prompt user before item deletion.'),
		'default'       => 'on',
		'method'        => 'checkbox',
	],
	'ds_preselected_delete' => [
		'friendly_name' => __('Data Source Preservation Preset'),
		'description'   => __('When enabled, Cacti will set Radio Button to Delete related Data Sources of a Graph when removing Graphs.  Note: Cacti will not allow the removal of Data Sources if they are used in other Graphs.'),
		'method'        => 'checkbox',
		'default'       => 'on'
	],
	'graphs_auto_unlock' => [
		'friendly_name' => __('Graphs Auto Unlock'),
		'description'   => __('When enabled, Cacti will not lock Graphs.  This allow a faster manual modification of Data Sources related to a Graph.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'hide_console' => [
		'friendly_name' => __('Hide Cacti Dashboard'),
		'description'   => __('For use with Cacti\'s External Link Support.  Using this setting, you can hide the Cacti Dashboard, so you can display just your own page.'),
		'default'       => '',
		'method'        => 'checkbox'
	],
	'drag_and_drop' => [
		'friendly_name' => __('Enable Drag-N-Drop'),
		'description'   => __('Some of Cacti\'s interfaces support Drag-N-Drop.  If checked this option will be enabled.  Note: For visually impaired user, this option may be disabled.'),
		'method'        => 'checkbox',
		'default'       => 'on',
	],
	'github_spacer' => [
		'friendly_name' => __('GitHub/GitLab API Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'github_repository' => [
		'friendly_name' => __('Base API Repository URL'),
		'description'   => __('If you wish to get the latest plguins versions directly from GitHub or GitLab enter the GitHub or GitLab API url here.  The default is https://api.github.com/.  Change this only if you have your own repository that you maintain for Cacti Plugins.'),
		'method'        => 'textbox',
		'default'       => 'https://api.github.com/',
		'size'          => '60',
		'max_length'    => '100',
	],
	'github_user' => [
		'friendly_name' => __('GitHub User Account'),
		'description'   => __('The User account that holds your GitHub/GitLab repositories.  Change this only if you have your own repository that you maintain for Cacti Plugins.'),
		'method'        => 'textbox',
		'default'       => 'cacti',
		'size'          => '20',
		'max_length'    => '20',
	],
	'github_access_token' => [
		'friendly_name' => __('Personal Access Token'),
		'description'   => __('If you wish to get the latest plguins versions directly from GitHub without overly restricted rate limiting, enter your Personal Access Token here.'),
		'method'        => 'textbox_password',
		'default'       => '',
		'noconfirm'     => true,
		'size'          => '100',
		'max_length'    => '255',
	],
	'github_allow_unsafe' => [
		'friendly_name' => __('Enable Unsafe Plugin Installs'),
		'description'   => __('If you would like to allow the installation of Cacti Plugins from their \'develop\' branch, check this checkbox.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'github_allow_http' => [
		'friendly_name' => __('Allow HTTP Plugin Repository'),
		'description'   => __('The Base API Repository URL must use HTTPS. Check this only for a lab mirror that cannot offer HTTPS; plugin archives are then fetched without transport encryption, and the Personal Access Token is not sent to it.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'packaging_spacer' => [
		'friendly_name' => __('Package Creation Defaults'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'packaging_author' => [
		'friendly_name' => __('Author Name'),
		'description'   => __('The name of the author that you wish published with the Device Template or Package.'),
		'method'        => 'textbox',
		'default'       => 'The Cacti Group',
		'size'          => '40',
		'max_length'    => '40',
	],
	'packaging_email' => [
		'friendly_name' => __('Author Email Address'),
		'description'   => __('The Email address of the author that you wish published with the Device Template or Package.'),
		'method'        => 'textbox',
		'default'       => 'developers@cacti.net',
		'size'          => '60',
		'max_length'    => '60',
	],
	'packaging_copyright' => [
		'friendly_name' => __('Template/Package Copyright'),
		'description'   => __('The default copyright that you would like to use for your packaged Device Templates and Packages.'),
		'method'        => 'drop_array',
		'default'       => 'GNU General Public License',
		'array'         => $copyrights,
	],
	'packaging_import_spacer' => [
		'friendly_name' => __('Package/Template Import Defaults'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'package_location' => [
		'friendly_name' => __('Package Location'),
		'description'   => __('Select the Location of the Packages that you wish to Import.'),
		'method'        => 'drop_array',
		'array'         => []
	],
	'remove_orphans' => [
		'friendly_name' => __('Remove Orphaned Graph Items'),
		'description'   => __('If checked, Cacti will delete any Graph Items from both the Graph Template and associated Graphs that are not included in the imported Graph Template.'),
		'method'        => 'checkbox',
		'default'       => 'on'
	],
	'replace_svalues' => [
		'friendly_name' => __('Replace Suggested Value Patterns'),
		'description'   => __('Replace Data Source and Graph Template Suggested Value Records.  Graphs and Data Sources will take on new names after either a Data Query Reindex or by using the forced Replace Suggested Values process.'),
		'method'        => 'checkbox',
		'default'       => 'on'
	],
	'security_header' => [
		'friendly_name' => __('Site Security'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'force_https' => [
		'friendly_name' => __('Force Connections over HTTPS'),
		'description'   => __('When checked, any attempts to access Cacti will be redirected to HTTPS to ensure high security.'),
		'default'       => '',
		'method'        => 'checkbox',
	],
	'content_security_policy_script' => [
		'method'        => 'drop_array',
		'friendly_name' => __('Inline JavaScript Protection'),
		'description'   => __('Controls how the Content-Security-Policy restricts inline JavaScript.  HTMX keeps the \'unsafe-inline\' policy that all current themes and plugins rely on and matches the behaviour of prior releases.  Nonce Migration emits a strict nonce policy in report-only mode so incompatible core and plugin scripts can be identified without breaking the UI.  Nonce Enforcement blocks scripts without the request nonce and requires CACTI_CSP_NONCE_ENFORCE to be true in include/config.php; without that explicit gate it safely remains in report-only mode.  None also permits unsafe eval() calls and is the least restrictive option.'),
		'default'       => '',
		'array'         => [
			''              => __('HTMX (Default)'),
			'nonce'         => __('Nonce Migration (Report Only)'),
			'nonce-enforce' => __('Nonce Enforcement (Advanced)'),
			'unsafe-eval'   => __('None')
		]
	],
	'content_security_report_uri' => [
		'friendly_name' => __('CSP Violation Report URI'),
		'description'   => __('Used in Nonce Migration and Nonce Enforcement modes.  URL where browsers post Content-Security-Policy violation reports.  Leave blank to use the bundled csp_report.php handler under the configured Cacti URL path.'),
		'method'        => 'textbox',
		'default'       => '',
		'size'          => '100',
		'max_length'    => '255',
	],
	'content_security_alternate_sources' => [
		'friendly_name' => __('Content-Security Alternate Sources'),
		'description'   => __('Space-delimited domain names that will be permitted to be accessed outside of the Web Server itself.  This is important for users choosing to use a CDN, or hosting site.  Sources can include wildcards for example: *.mydomain.com, or a protocol, for example: https://*.example.com.  These Alternate Sources include Image, CSS and JavaScript types only.'),
		'method'        => 'textbox',
		'default'       => '',
		'size'          => '100',
		'max_length'    => '255',
	],
	'htmx_enabled' => [
		'friendly_name' => __('Enable htmx for in-place filter updates'),
		'description'   => __('When enabled, the htmx loader is included so pages that opt in can refresh their filter results without a full page reload. Disable only if plugins misbehave.'),
		'method'        => 'drop_array',
		'default'       => 'on',
		'array'         => [
			'on'  => __('On (default)'),
			'off' => __('Off'),
		],
	],
	'remote_agent_header' => [
		'friendly_name' => __('Remote Agent'),
		'description'   => __('When using multiple Data Collectors, there are the Settings for Communicating between Data Collectors'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'remote_agent_port' => [
		'friendly_name' => __('TCP Port'),
		'description'   => __('The TCP Port used for communicating with the Remote Data Collectors.  The protocol will match the Central Cacti web server (either HTTP or HTTPS).  Leave blank to use the default ports.'),
		'method'        => 'textbox',
		'default'       => '',
		'size'          => '5',
		'max_length'    => '5',
	],
	'remote_agent_timeout' => [
		'friendly_name' => __('Timeout'),
		'description'   => __('The amount of time, in seconds, that the Central Cacti web server will wait for a response from the Remote Data Collector to obtain various Device information before abandoning the request.  On Devices that are associated with Data Collectors other than the Central Cacti Data Collector, the Remote Agent must be used to gather Device information.'),
		'method'        => 'drop_array',
		'default'       => '5',
		'array'         => [
			5  => __('%d Seconds', 5),
			10 => __('%d Seconds', 10),
			15 => __('%d Seconds', 15),
			20 => __('%d Seconds', 20),
			30 => __('%d Seconds', 30),
			60 => __('%d Seconds', 60)
		]
	],
	'remote_agent_verify_tls' => [
		'friendly_name' => __('Verify Remote Agent TLS Certificates'),
		'description'   => __('Require a trusted certificate whose name matches the Remote Data Collector hostname. Disable only while replacing legacy self-signed certificates.'),
		'method'        => 'drop_array',
		'default'       => 'on',
		'array'         => [
			'on'  => __('Yes'),
			'off' => __('No (Legacy Self-signed Certificate)')
		]
	],
	'remote_agent_ca_file' => [
		'friendly_name' => __('Remote Agent CA File'),
		'description'   => __('Optional absolute path to a PEM CA bundle used to verify Remote Data Collector certificates. Leave blank to use the PHP/OpenSSL system trust store.'),
		'method'        => 'filepath',
		'default'       => '',
		'max_length'    => 255
	],
	'automation_header' => [
		'friendly_name' => __('Automation'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'automation_log_level' => [
		'friendly_name' => __('Logging Level'),
		'description'   => __('The Logging level for Automation activities.  Levels are Low, Medium and High.'),
		'method'        => 'drop_array',
		'default'       => AUTOMATION_LOG_LOW,
		'array'         => $automation_log_levels
	],
	'automation_serial_scans' => [
		'method'        => 'checkbox',
		'friendly_name' => __('Force Serial Automation Scans'),
		'description'   => __('When enabled, Cacti Automation will scan one network at a time not in Parallel.  This setting can be useful when your Cacti Web Servers have limited cores for performing Automation checks.'),
		'default'       => '',
	],
	'automation_max_network_ips' => [
		'friendly_name' => __('Maximum Addresses per Network'),
		'description'   => __('The largest number of IP Addresses a single Automation Network may scan, summed over all of its Subnet Ranges.  Every address is held in a MEMORY table while the Network is scanned, so raising this value may also require raising the MySQL/MariaDB max_heap_table_size.'),
		'method'        => 'textbox',
		'default'       => '65536',
		'max_length'    => '10',
		'size'          => '10',
		'constraints'   => [
			fn (): Assert\Regex => new Assert\Regex(pattern: '/^\d+$/', message: __('must be a positive integer.')),
			fn (): Assert\Range => new Assert\Range(min: 1, max: 16777216, notInRangeMessage: __('must be between {{ min }} and {{ max }}.')),
		],
	],
	'automation_graphs_enabled' => [
		'method'        => 'checkbox',
		'friendly_name' => __('Enable Automatic Graph Creation'),
		'description'   => __('When disabled, Cacti Automation will not actively create any Graph.  This is useful when adjusting Device settings so as to avoid creating new Graphs each time you save an object.  Invoking Automation Rules manually will still be possible.'),
		'default'       => 'on',
	],
	'automation_tree_enabled' => [
		'method'        => 'checkbox',
		'friendly_name' => __('Enable Automatic Tree Item Creation'),
		'description'   => __('When disabled, Cacti Automation will not actively create any Tree Item.  This is useful when adjusting Device or Graph settings so as to avoid creating new Tree Entries each time you save an object.  Invoking Rules manually will still be possible.'),
		'default'       => 'on',
	],
	'automation_email' => [
		'friendly_name' => __('Automation Notification To Email'),
		'description'   => __('The Email Address to send Automation Notification Emails to if not specified at the Automation Network level.  If either this field, or the Automation Network value are left blank, Cacti will use the Primary Cacti Admins Email account.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '128',
	],
	'automation_fromname' => [
		'friendly_name' => __('Automation Notification From Name'),
		'description'   => __('The Email Name to use for Automation Notification Emails to if not specified at the Automation Network level.  If either this field, or the Automation Network value are left blank, Cacti will use the system default From Name.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '32',
		'size'          => '30'
	],
	'automation_fromemail' => [
		'friendly_name' => __('Automation Notification From Email'),
		'description'   => __('The Email Address to use for Automation Notification Emails to if not specified at the Automation Network level.  If either this field, or the Automation Network value are left blank, Cacti will use the system default From Email Address.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '100',
	],
	'other_header' => [
		'friendly_name' => __('Graph Template Defaults'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'default_test_source' => [
		'method'        => 'checkbox',
		'friendly_name' => __('Graph Template Test Data Source'),
		'description'   => __('Check this checkbox if you wish to test the Data Sources prior to their creation for new and newly imported Graph Templates.  With Test Data Sources enabled, if the Data Source does not return valid data, the Graph will not be created.  This setting is important if you wish to have a more generic Device Template that can include more Graph Templates that can be selectively applied depending on the characteristics of the Device itself.  Note: If you have a long running script as a Data Source, the time to create Graphs will be increased.'),
		'default'       => '',
	],
	'default_image_format' => [
		'friendly_name' => __('Graph Template Image Format'),
		'description'   => __('The default Image Format to be used for all new Graph Templates.'),
		'method'        => 'drop_array',
		'default'       => '3',
		'array'         => $image_types,
	],
	'default_graph_height' => [
		'friendly_name' => __('Graph Template Height'),
		'description'   => __('The default Graph Height to be used for all new Graph Templates.'),
		'method'        => 'textbox',
		'default'       => '200',
		'size'          => '5',
		'max_length'    => '5'
	],
	'default_graph_width' => [
		'friendly_name' => __('Graph Template Width'),
		'description'   => __('The default Graph Width to be used for all new Graph Templates.'),
		'method'        => 'textbox',
		'default'       => '700',
		'size'          => '5',
		'max_length'    => '5'
	]
];

$settings['snmp'] = [
	'general_header' => [
		'friendly_name' => __('General Defaults'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'default_template' => [
		'friendly_name' => __('Template'),
		'description'   => __('The default Device Template used on all new Devices.'),
		'method'        => 'drop_sql',
		'default'       => '',
		'none_value'    => __('None'),
		'sql'           => 'SELECT id, name FROM host_template ORDER BY name',
	],
	'default_site' => [
		'friendly_name' => __('Site'),
		'description'   => __('The default Site for all new Devices.'),
		'method'        => 'drop_sql',
		'default'       => '1',
		'none_value'    => __('None'),
		'sql'           => 'SELECT id, name FROM sites ORDER BY name',
	],
	'default_poller' => [
		'friendly_name' => __('Poller'),
		'description'   => __('The default Poller for all new Devices.'),
		'method'        => 'drop_sql',
		'default'       => '1',
		'none_value'    => __('None'),
		'sql'           => 'SELECT id, name FROM poller ORDER BY name',
	],
	'device_threads' => [
		'friendly_name' => __('Device Threads'),
		'description'   => __('The default number of Device Threads.  This is only applicable when using the Spine Data Collector.'),
		'method'        => 'drop_array',
		'default'       => '1',
		'array'         => [
			1  => __('%s Thread', 1),
			2  => __('%s Threads', 2),
			3  => __('%s Threads', 3),
			4  => __('%s Threads', 4),
			5  => __('%s Threads', 5),
			6  => __('%s Threads', 6),
			7  => __('%s Threads', 7),
			8  => __('%s Threads', 8),
			9  => __('%s Threads', 9),
			10 => __('%s Threads', 10)
		]
	],
	'reindex_method' => [
		'friendly_name' => __('Re-index Method for Data Queries'),
		'description'   => __('The default Re-index Method to use for all Data Queries.'),
		'method'        => 'drop_array',
		'default'       => '1',
		'array'         => $reindex_types,
	],
	'default_interface_speed' => [
		'friendly_name' => __('Default Interface Speed'),
		'description'   => __('If Cacti can not determine the interface speed due to either ifSpeed or ifHighSpeed not being set or being zero, what maximum value do you wish on the resulting RRDfiles.'),
		'method'        => 'drop_array',
		'default'       => '1000',
		'array'         => [
			'100'    => __('100 Mbps Ethernet'),
			'1000'   => __('1 Gbps Ethernet'),
			'10000'  => __('10 Gbps Ethernet'),
			'25000'  => __('25 Gbps Ethernet'),
			'40000'  => __('40 Gbps Ethernet'),
			'56000'  => __('56 Gbps Ethernet'),
			'100000' => __('100 Gbps Ethernet')
		]
	],
	'snmp_header' => [
		'friendly_name' => __('SNMP Defaults'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'snmp_version' => [
		'friendly_name' => __('Version'),
		'description'   => __('Default SNMP version for all new Devices.'),
		'method'        => 'drop_array',
		'default'       => '2',
		'array'         => $snmp_versions,
	],
	'snmp_community' => [
		'friendly_name' => __('Community'),
		'description'   => __('Default SNMP read community for all new Devices.'),
		'method'        => 'textbox',
		'type'          => 'masked',
		'default'       => 'public',
		'max_length'    => '100',
	],
	'snmp_security_level' => [
		'friendly_name' => __('Security Level'),
		'description'   => __('Default SNMP v3 Security Level for all new Devices.'),
		'method'        => 'drop_array',
		'default'       => 'authPriv',
		'array'         => $snmp_security_levels,
	],
	'snmp_auth_protocol' => [
		'method'        => 'drop_array',
		'friendly_name' => __('Auth Protocol (v3)'),
		'description'   => __('Default SNMPv3 Authorization Protocol for all new Devices.'),
		'default'       => 'SHA',
		'array'         => $snmp_auth_protocols,
	],
	'snmp_username' => [
		'friendly_name' => __('Auth User (v3)'),
		'description'   => __('Default SNMP v3 Authorization User for all new Devices.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '50',
		'size'          => '40'
	],
	'snmp_password' => [
		'friendly_name' => __('Auth Passphrase (v3)'),
		'description'   => __('Default SNMP v3 Authorization Passphrase for all new Devices.'),
		'method'        => 'textbox_password',
		'default'       => '',
		'max_length'    => '50',
		'size'          => '40'
	],
	'snmp_priv_protocol' => [
		'method'        => 'drop_array',
		'friendly_name' => __('Privacy Protocol (v3)'),
		'description'   => __('Default SNMPv3 Privacy Protocol for all new Devices.'),
		'default'       => 'AES',
		'array'         => $snmp_priv_protocols,
	],
	'snmp_priv_passphrase' => [
		'method'        => 'textbox_password',
		'friendly_name' => __('Privacy Passphrase (v3)'),
		'description'   => __('Default SNMPv3 Privacy Passphrase for all new Devices.'),
		'default'       => '',
		'max_length'    => '200',
		'size'          => '80'
	],
	'snmp_context' => [
		'method'        => 'textbox',
		'friendly_name' => __('SNMP Context (v3)'),
		'description'   => __('Enter the SNMP v3 Context for all new Devices.'),
		'value'         => '|arg1:snmp_context|',
		'default'       => '',
		'max_length'    => '64',
		'size'          => '40'
	],
	'snmp_engine_id' => [
		'method'        => 'textbox',
		'friendly_name' => __('SNMP Engine ID (v3)'),
		'description'   => __('Default SNMP v3 Engine Id for all new Devices. Leave this field empty to use the SNMP Engine ID being defined per SNMPv3 Notification receiver.'),
		'value'         => '|arg1:snmp_engine_id|',
		'default'       => '',
		'max_length'    => '64',
		'size'          => '40'
	],
	'snmp_port' => [
		'friendly_name' => __('Port Number'),
		'description'   => __('Default UDP Port for all new Devices.  Typically 161.'),
		'method'        => 'textbox',
		'default'       => '161',
		'max_length'    => '10',
		'size'          => '5'
	],
	'snmp_timeout' => [
		'friendly_name' => __('Timeout'),
		'description'   => __('Default SNMP timeout in milli-seconds for all new Devices.'),
		'method'        => 'textbox',
		'default'       => '500',
		'max_length'    => '10',
		'size'          => '5',
		'constraints'   => [
			fn (): Assert\Regex => new Assert\Regex(pattern: '/^\d+$/', message: __('must be a positive integer (milliseconds).')),
			fn (): Assert\Range => new Assert\Range(min: 1, max: 600000, notInRangeMessage: __('must be between {{ min }} and {{ max }}.')),
		],
	],
	'snmp_retries' => [
		'friendly_name' => __('Retries'),
		'description'   => __('Default SNMP retries for all new Devices.'),
		'method'        => 'textbox',
		'default'       => '3',
		'max_length'    => '10',
		'size'          => '5',
		'constraints'   => [
			fn (): Assert\Regex => new Assert\Regex(pattern: '/^\d+$/', message: __('must be a non-negative integer.')),
			fn (): Assert\Range => new Assert\Range(min: 0, max: 100, notInRangeMessage: __('must be between {{ min }} and {{ max }}.')),
		],
	],
	'snmp_behavior_header' => [
		'friendly_name' => __('SNMP Behavior'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'enable_snmp_agent' => [
		'friendly_name' => __('SNMP Agent Support Enabled'),
		'description'   => __('If this option is checked, Cacti will populate SNMP Agent tables with Cacti device and system information.  It does not enable the SNMP Agent itself.'),
		'method'        => 'checkbox',
		'default'       => 'on'
	],
	'snmp_md5_des_enabled' => [
		'friendly_name' => __('Enable MD5 and DES for SNMPv3'),
		'description'   => __('The MD5 authentication and DES privacy algorithms are legacy, weak, and unavailable on hardened (FIPS) PHP and Net-SNMP builds.  When disabled, MD5 and DES are removed from the SNMPv3 Authentication and Privacy Protocol dropdowns shown when editing a Device and in the Automation SNMP Options, leaving only the stronger SHA and AES algorithms.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'snmp_credential_cache' => [
		'friendly_name' => __('Enable Credential Cache'),
		'description'   => __('Pre-harden and cache SNMPv3 credential arguments once per credential change so each poller process reuses them instead of rebuilding them on every request.  This yields a marginal savings when collecting with SNMPv3 credentials through the Net-SNMP binaries.  The php-snmp extension handles most SNMPv3 gets in-process and bypasses this cache, but the Net-SNMP binaries (and therefore this cache) are still used for SNMP walks, hex output, requests that set a context or engine id, and protocol combinations that the running PHP version does not support.  Enable this if you collect any of those workloads with SNMPv3 credentials.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'max_get_size' => [
		'friendly_name' => __('Max OID Limit'),
		'description'   => __('The default maximum number of SNMP Get OIDs to issue per snmpget request.  For Devices, this setting is controlled at the Device level.  You should only use this setting when using Cacti\'s SNMP API natively in your scripts or plugins.'),
		'method'        => 'textbox',
		'default'       => '10',
		'max_length'    => '10',
		'size'          => '5'
	],
	'snmp_bulk_walk_size' => [
		'friendly_name' => __('Bulkwalk Fetch Size'),
		'description'   => __('How many OID\'s should be returned per snmpbulkwalk request?  For Devices with large SNMP trees, increasing this size will increase re-index performance over a WAN.'),
		'method'        => 'drop_array',
		'default'       => '10',
		'array'         => [
			'10'  => '10',
			'20'  => '20',
			'30'  => '30',
			'40'  => '40',
			'50'  => '50',
			'60'  => '60',
			'70'  => '70',
			'80'  => '80',
			'90'  => '90',
			'100' => '100',
			'150' => '150',
			'200' => '200'
		]
	],
	'oid_increasing_check_disable' => [
		'friendly_name' => __('Disable increasing OID Check'),
		'description'   => __('Controls disabling check for increasing OID while walking OID tree.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'availability_header' => [
		'friendly_name' => __('Availability/Reachability'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'availability_method' => [
		'friendly_name' => __('Downed Device Detection'),
		'description'   => __('Default Availability/Reachability for all new Devices.  The method Cacti will use to determine if a Device is available for polling.  <br><i>NOTE: It is recommended that, at a minimum, SNMP always be selected.</i>'),
		'method'        => 'drop_array',
		'default'       => AVAIL_SNMP,
		'array'         => $availability_options,
	],
	'snmp_options' => [
		'friendly_name' => __('Downed Device SNMP Recovery Options Set'),
		'description'   => __('If a Device goes down, use this SNMP Option Set to attempt to re-establish communication with the device and update the devices settings based upon the first matching SNMP Options Set.'),
		'method'        => 'drop_sql',
		'default'       => '0',
		'sql'           => 'SELECT id, name FROM automation_snmp ORDER BY name',
		'none_value'    => __('Disabled')
	],
	'snmp_options_retry_interval' => [
		'friendly_name' => __('Downed Device SNMP Recovery Options Retry Frequency'),
		'description'   => __('When a Device is Down, and has an SNMP Recovery Options Set established, how often do you wish to try to retry the Device using the SNMP Options Set specified?'),
		'method'        => 'drop_array',
		'default'       => 3600,
		'array'         => $poller_sync_intervals,
	],
	'ping_method' => [
		'friendly_name' => __('Ping Type'),
		'description'   => __('Default Ping type for all new Devices.</i>'),
		'method'        => 'drop_array',
		'default'       => PING_UDP,
		'array'         => $ping_methods,
	],
	'ping_port' => [
		'friendly_name' => __('Ping Port'),
		'description'   => __('Default Ping Port for all new Devices.  With TCP, Cacti will attempt to Syn the port.  With UDP, Cacti requires either a successful connection, or a \'port not reachable\' error to determine if the Device is up or not.'),
		'method'        => 'textbox',
		'default'       => '23',
		'max_length'    => '10',
		'size'          => '5'
	],
	'ping_timeout' => [
		'friendly_name' => __('Ping Timeout Value'),
		'description'   => __('Default Ping Timeout value in milli-seconds for all new Devices.  The timeout values to use for Device SNMP, ICMP, UDP and TCP pinging.  ICMP Pings will be rounded up to the nearest second.  TCP and UDP connection timeouts on Windows are controlled by the operating system, and are therefore not recommended on Windows.'),
		'method'        => 'textbox',
		'default'       => '400',
		'max_length'    => '10',
		'size'          => '5'
	],
	'ping_retries' => [
		'friendly_name' => __('Ping Retry Count'),
		'description'   => __('The number of times Cacti will attempt to ping a Device before marking it as down.'),
		'method'        => 'textbox',
		'default'       => '1',
		'max_length'    => '10',
		'size'          => '5'
	],
	'ping_rtt_exclude_lost' => [
		'friendly_name' => __('Exclude Lost Probes from Advanced Ping Times'),
		'description'   => __('If checked, a probe that times out or fails in the Advanced Ping script only counts toward packet loss, and the minimum, average, maximum and deviation describe answered probes alone.  If unchecked, a failed probe also adds its elapsed time to those values, which is the historic behavior.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'updown_header' => [
		'friendly_name' => __('Up/Down Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'ping_failure_count' => [
		'friendly_name' => __('Failure Count'),
		'description'   => __('The number of polling intervals a Device must be down before logging an error and reporting Device as down.'),
		'method'        => 'textbox',
		'default'       => '2',
		'max_length'    => '10',
		'size'          => '5'
	],
	'ping_recovery_count' => [
		'friendly_name' => __('Recovery Count'),
		'description'   => __('The number of polling intervals a Device must remain up before returning Device to an up status and issuing a notice.'),
		'method'        => 'textbox',
		'default'       => '3',
		'max_length'    => '10',
		'size'          => '5'
	]
];

$settings['visual'] = [
	'themes_header' => [
		'friendly_name' => __('Theme Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'selected_theme' => [
		'friendly_name' => __('Theme'),
		'description'   => __('Please select one of the available Themes to skin your Cacti with.'),
		'method'        => 'drop_array',
		'default'       => 'modern',
		'array'         => $themes
	],
	'ugraph_header' => [
		'friendly_name' => __('Graping of Unknown Data'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'graph_unknown_data' => [
		'friendly_name' => __('Show Unknown Data on Graphs'),
		'description'   => __('If you check this checkbox, Cacti will display Unknown Data with the background color selected below..'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'graph_unknown_color' => [
		'friendly_name' => __('Unknown Data Area Fill Color'),
		'description'   => __('Select the color to use as a custom background color to highlight Unknown Data.'),
		'method'        => 'drop_color',
		'default'       => ''
	],
	'graph_unknown_opacity' => [
		'friendly_name' => __('Unknown Data Area Fill Opacity'),
		'method'        => 'drop_array',
		'default'       => 'FF',
		'array'         => $graph_color_alpha,
		'description'   => __('The Opacity of the Unknown Data Color.  The lower the value, the more transparent to area fill.')
	],
	'business_hours_header' => [
		'friendly_name' => __('Business Hour Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'business_hours_enable' => [
		'friendly_name' => __('Show Business Hours on Graphs'),
		'description'   => __('Display business hours on rrd graphs.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'business_hours_color' => [
		'friendly_name' => __('Business Hours Color'),
		'description'   => __('The color to be shown for business hours'),
		'method'        => 'drop_color',
		'default'       => '457',
	],
	'business_hours_opacity' => [
		'friendly_name' => __('Business Hours Color Opacity'),
		'description'   => __('The Opacity of the business hours color.  The lower the value, the more transparent to area fill.'),
		'method'        => 'drop_array',
		'default'       => '7F',
		'array'         => $graph_color_alpha,
	],
	'business_hours_start' => [
		'friendly_name' => __('Start of Business Day'),
		'description'   => __('The time your business hours start. Format: hh:mm'),
		'method'        => 'textbox',
		'default'       => '08:00',
		'max_length'    => '6',
		'size'          => '6'
	],
	'business_hours_end' => [
		'friendly_name' => __('End of Business Day'),
		'description'   => __('The time your business hours end. Format: hh:mm'),
		'method'        => 'textbox',
		'default'       => '18:00',
		'max_length'    => '6',
		'size'          => '6'
	],
	'business_hours_hide_weekends' => [
		'friendly_name' => __('Hide Weekends'),
		'description'   => __('Only show business hours during weekdays.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'business_hours_max_days' => [
		'friendly_name' => __('Maximum number of days to show Business Hours'),
		'description'   => __('After this number of days, the business hours will not be added to the graph. <br/>Recommended: 62 days'),
		'method'        => 'textbox',
		'default'       => '62',
		'max_length'    => '3',
		'size'          => '3'
	],
	'table_header' => [
		'friendly_name' => __('Table Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'num_rows_table' => [
		'friendly_name' => __('Rows Per Page'),
		'description'   => __('The default number of rows to display on for a table.') . ' ' . __('.  This is limited by the php setting \'max_input_vars\', currently:') . ' ' . ini_get('max_input_vars'),
		'method'        => 'drop_array',
		'default'       => '30',
		'array'         => $item_rows
	],
	'select2_search_rows' => [
		'friendly_name' => __('Select Search Minimum Rows'),
		'description'   => __('The minimum number of options a dropdown must have before Cacti shows a search box inside it.  Choose \'Always\' to show the search box regardless of the number of options.'),
		'method'        => 'drop_array',
		'default'       => '10',
		'array'         => [
			'0'  => __('Always'),
			'5'  => '5',
			'10' => '10',
			'15' => '15',
			'20' => '20',
			'25' => '25'
		]
	],
	'autocomplete_rows' => [
		'friendly_name' => __('Autocomplete Rows'),
		'description'   => __('The default number of rows to return from an autocomplete based select pattern match.') . ' ' . __('.  This is limited by the php setting \'max_input_vars\', currently:') . ' ' . ini_get('max_input_vars'),
		'method'        => 'drop_array',
		'default'       => '30',
		'array'         => $item_rows
	],
	'autocomplete_delay' => [
		'friendly_name' => __('Autocomplete Delay'),
		'description'   => __('The number of milliseconds to wait before initiating a call to the server for autocomplete. Any value less than 500 will assume 500ms'),
		'method'        => 'textboxx',
		'default'       => '500',
		'max_length'    => '5',
		'size'          => '7',
	],
	'tree_header' => [
		'friendly_name' => __('Tree Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'min_tree_width' => [
		'friendly_name' => __('Minimum Tree Width'),
		'description'   => __('The Minimum width of the Tree to contract to.'),
		'method'        => 'textbox',
		'default'       => '170',
		'max_length'    => '5',
		'size'          => '7'
	],
	'max_tree_width' => [
		'friendly_name' => __('Maximum Tree Width'),
		'description'   => __('The Maximum width of the Tree to expand to, after which time, Tree branches will scroll on the page.'),
		'method'        => 'textbox',
		'default'       => '300',
		'max_length'    => '5',
		'size'          => '7'
	],
	'filter_header' => [
		'friendly_name' => __('Filter Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'strip_domain' => [
		'friendly_name' => __('Strip Domains from Device Dropdowns'),
		'description'   => __('When viewing Device name filter dropdowns, checking this option will strip to domain from the hostname.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'object_creation_header' => [
		'friendly_name' => __('Graph/Data Source/Data Query Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'max_title_length' => [
		'friendly_name' => __('Maximum Title Length'),
		'description'   => __('The maximum allowable Graph or Data Source titles.'),
		'method'        => 'textbox',
		'default'       => '110',
		'max_length'    => '10',
		'size'          => '5'
	],
	'max_data_query_field_length' => [
		'friendly_name' => __('Data Source Field Length'),
		'description'   => __('The maximum Data Query field length.'),
		'method'        => 'textbox',
		'default'       => '40',
		'max_length'    => '10',
		'size'          => '5'
	],
	'graphs_new_header' => [
		'friendly_name' => __('Graph Creation'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'default_graphs_new_dropdown' => [
		'friendly_name' => __('Default Graph Type'),
		'description'   => __('When creating graphs, what Graph Type would you like preselected?'),
		'method'        => 'drop_array',
		'default'       => '-2',
		'array'         => [
			'-2' => __('All Types'),
			'-1' => __('By Template/Data Query')
		]
	],
	'logmgmt_header' => [
		'friendly_name' => __('Log Management'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'num_rows_log' => [
		'friendly_name' => __('Default Log Tail Lines'),
		'description'   => __('Default number of lines of the Cacti log file to tail.'),
		'method'        => 'drop_array',
		'default'       => 500,
		'array'         => $log_tail_lines,
	],
	'max_display_rows' => [
		'friendly_name' => __('Maximum number of rows per page'),
		'description'   => __('User defined number of lines for the CLOG to tail when selecting \'All lines\'.'),
		'method'        => 'textbox',
		'max_length'    => 5,
		'size'          => 5,
		'default'       => 1000
	],
	'log_refresh_interval' => [
		'friendly_name' => __('Log Tail Refresh'),
		'description'   => __('How often do you want the Cacti log display to update.'),
		'method'        => 'drop_array',
		'default'       => 60,
		'array'         => $page_refresh_interval,
	],
	'clog_header' => [
		'friendly_name' => __('Log Viewer Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'clog_exclude' => [
		'friendly_name' => __('Exclusion Regex'),
		'description'   => __('Any strings that match this regex will be excluded from the user display.  <strong>For example, if you want to exclude all log lines that include the words \'Admin\' or \'Login\' you would type \'(Admin || Login)\'</strong>'),
		'method'        => 'textarea',
		'textarea_rows' => '4',
		'textarea_cols' => '80',
		'max_length'    => 512
	],
	'realtime_header' => [
		'friendly_name' => __('Real-time Graphs'),
		'method'        => 'spacer',
		'collapsible'   => 'true',
	],
	'realtime_enabled' => [
		'friendly_name' => __('Enable Real-time Graphing'),
		'description'   => __('When an option is checked, users will be able to put Cacti into Real-time mode.'),
		'method'        => 'checkbox',
		'default'       => 'on'
	],
	'realtime_gwindow' => [
		'friendly_name' => __('Graph Timespan'),
		'description'   => __('This timespan you wish to see on the default graph.'),
		'method'        => 'drop_array',
		'default'       => 60,
		'array'         => $realtime_window,
	],
	'realtime_interval' => [
		'friendly_name' => __('Minimum Refresh Interval'),
		'description'   => __('This is the minimal supported time between Graph updates.  This value is also used to set certain RRDfile attributes.  If you have a Device that caches data and does not provide realtime updates, you may have to increase the default Minimum Refresh Interval to prevent creating Graphs with gaps.'),
		'method'        => 'drop_array',
		'default'       => 10,
		'array'         => $realtime_refresh,
	],
	'realtime_cache_path' => [
		'friendly_name' => __('Cache Directory'),
		'description'   => __('This is the location, on the web server where the RRDfiles and PNG files will be cached.  This cache will be managed by the poller.  Make sure you have the correct read and write permissions on this folder'),
		'method'        => 'dirpath',
		'default'       => CACTI_PATH_CACHE . '/realtime/',
		'max_length'    => 255,
		'size'          => 40,
		'constraints'   => [
			fn (): Assert\NotBlank => new Assert\NotBlank(message: __('must not be empty.')),
			fn (): Assert\Regex => new Assert\Regex(pattern: '#^([A-Za-z]:\\\\|/)#', message: __('must be an absolute path.')),
			fn (): Assert\Length => new Assert\Length(max: 255, maxMessage: __('must be 255 characters or fewer.')),
		],
	],
	'rrdtool_header' => [
		'friendly_name' => __('RRDtool Graph Options'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'graph_watermark' => [
		'friendly_name' => __('Custom Watermark'),
		'description'   => __('Text placed at the bottom center of every Graph.'),
		'method'        => 'textbox',
		'default'       => 'Generated by Cacti®',
		'max_length'    => '80',
		'size'          => '60'
	],
	'graph_dateformat' => [
		'friendly_name' => __('Custom Date Format'),
		'description'   => __('To be used when formatting |date_time| on a graph'),
		'method'        => 'textbox',
		'default'       => 'D d M H:i:s T Y',
		'max_length'    => '80',
		'size'          => '60'
	],
	'rrdtool_watermark' => [
		'friendly_name' => __('Disable RRDtool Watermark'),
		'description'   => __('Provided your RRDtool version supports it, you may disable RRDtool advertisement on your Graphs by checking this option.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'font_method' => [
		'friendly_name' => __('Font Selection Method'),
		'description'   => __('How do you wish fonts to be handled by default?'),
		'method'        => 'drop_array',
		'default'       => 1,
		'array'         => [
			0 => __('System'),
			1 => __('Theme')
		]
	],
	'path_rrdtool_default_font' => [
		'friendly_name' => __('Default Font'),
		'description'   => __('When not using Theme based font control, the Pangon font-config font name to use for all Graphs. Optionally, you may leave blank and control font settings on a per object basis.'),
		'method'        => 'font',
		'placeholder'   => __('Enter Valid Font Config Value'),
		'max_length'    => '255'
	],
	'title_size' => [
		'friendly_name' => __('Title Font Size'),
		'description'   => __('The size of the font used for Graph Titles'),
		'method'        => 'textbox',
		'default'       => '10',
		'max_length'    => '10',
		'size'          => '5'
	],
	'title_font' => [
		'friendly_name' => __('Title Font Setting'),
		'description'   => __('The font to use for Graph Titles.  Enter either a valid True Type Font file or valid Pango font-config value.'),
		'method'        => 'font',
		'placeholder'   => __('Enter Valid Font Config Value'),
		'max_length'    => '100'
	],
	'legend_size' => [
		'friendly_name' => __('Legend Font Size'),
		'description'   => __('The size of the font used for Graph Legend items'),
		'method'        => 'textbox',
		'default'       => '8',
		'max_length'    => '10',
		'size'          => '5'
	],
	'legend_font' => [
		'friendly_name' => __('Legend Font Setting'),
		'description'   => __('The font to use for Graph Legends.  Enter either a valid True Type Font file or valid Pango font-config value.'),
		'method'        => 'font',
		'placeholder'   => __('Enter Valid Font Config Value'),
		'max_length'    => '100'
	],
	'axis_size' => [
		'friendly_name' => __('Axis Font Size'),
		'description'   => __('The size of the font used for Graph Axis'),
		'method'        => 'textbox',
		'default'       => '7',
		'max_length'    => '10',
		'size'          => '5'
	],
	'axis_font' => [
		'friendly_name' => __('Axis Font Setting'),
		'description'   => __('The font to use for Graph Axis items.  Enter either a valid True Type Font file or valid Pango font-config value.'),
		'method'        => 'font',
		'placeholder'   => __('Enter Valid Font Config Value'),
		'max_length'    => '100'
	],
	'unit_size' => [
		'friendly_name' => __('Unit Font Size'),
		'description'   => __('The size of the font used for Graph Units'),
		'method'        => 'textbox',
		'default'       => '7',
		'max_length'    => '10',
		'size'          => '5'
	],
	'unit_font' => [
		'friendly_name' => __('Unit Font Setting'),
		'description'   => __('The font to use for Graph Unit items.  Enter either a valid True Type Font file or valid Pango font-config value.'),
		'method'        => 'font',
		'placeholder'   => __('Enter Valid Font Config Value'),
		'max_length'    => '100'
	],
];

$settings['poller'] = [
	'poller_header' => [
		'friendly_name' => __('General'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'poller_enabled' => [
		'friendly_name' => __('Data Collection Enabled'),
		'description'   => __('If you wish to stop the polling process completely, uncheck this box.'),
		'method'        => 'checkbox',
		'default'       => 'on',
		'tab'           => 'poller'
	],
	'poller_type' => [
		'friendly_name' => __('Poller Type'),
		'description'   => __('The poller type to use.  This setting will take affect at next polling interval.'),
		'method'        => 'drop_array',
		'default'       => 1,
		'array'         => $poller_options,
	],
	'poller_interval' => [
		'friendly_name' => __('Poller Interval'),
		'description'   => __('The polling interval in use.  This setting will affect how often RRDfiles are checked and updated.  <strong><u>NOTE: If you change this value, you must re-populate the poller cache.  Failure to do so, may result in lost data.</u></strong>'),
		'method'        => 'drop_array',
		'default'       => 300,
		'array'         => $poller_intervals,
		// Choices derive from $poller_intervals (keys are interval seconds).
		// Both string and int forms are accepted because $_POST values arrive
		// as strings while the canonical keys are int.
		'constraints'   => [
			fn (): Assert\Choice => new Assert\Choice(
				choices: array_merge(
					array_keys($GLOBALS['poller_intervals']),
					array_map(strval(...), array_keys($GLOBALS['poller_intervals']))
				),
				message: __('is not a valid choice.')
			),
		],
	],
	'cron_interval' => [
		'friendly_name' => __('Cron/Daemon Interval'),
		'description'   => __('The frequency that the Cacti data collector will be started.  You can use either crontab, a scheduled task (for windows), or the cactid systemd service to control launching the Cacti data collector.  For instructions on using the cactid daemon, review the README.md file in the service directory.'),
		'method'        => 'drop_array',
		'default'       => 300,
		'array'         => $cron_intervals,
		// Choices derive from $cron_intervals (keys are interval seconds).
		'constraints'   => [
			fn (): Assert\Choice => new Assert\Choice(
				choices: array_merge(
					array_keys($GLOBALS['cron_intervals']),
					array_map(strval(...), array_keys($GLOBALS['cron_intervals']))
				),
				message: __('is not a valid choice.')
			),
		],
	],
	'process_leveling' => [
		'friendly_name' => __('Balance Process Load'),
		'description'   => __('If you choose this option, Cacti will attempt to balance the load of each poller process by equally distributing poller items per process.'),
		'method'        => 'checkbox',
		'default'       => 'on'
	],
	'poller_debug' => [
		'friendly_name' => __('Debug Output Width'),
		'description'   => __('If you choose this option, Cacti will check for output that exceeds Cacti\'s ability to store it and issue a warning when it finds it.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'remote_agent_timeout' => [
		'friendly_name' => __('Remote Agent Timeout'),
		'description'   => __('The amount of time, in seconds, that the Central Cacti web server will wait for a response from the Remote Data Collector to obtain various Device information before abandoning the request.  On Devices that are associated with Data Collectors other than the Central Cacti Data Collector, the Remote Agent must be used to gather Device information.'),
		'method'        => 'drop_array',
		'default'       => '5',
		'array'         => [
			5  => __('%d Seconds', 5),
			10 => __('%d Seconds', 10),
			15 => __('%d Seconds', 15),
			20 => __('%d Seconds', 20),
			30 => __('%d Seconds', 30),
			60 => __('%d Seconds', 60)
		]
	],
	'poller_refresh_output_table' => [
		'friendly_name' => __('Refresh Poller Table Per Cycle'),
		'description'   => __('This setting is for a single poller systems only to rebuild the poller output table on each polling cycle to prevent the memory table from swapping on very large systems with large databases that could use swap.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'poller_replication_header' => [
		'friendly_name' => __('Data Collector Replication'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'poller_sync_interval' => [
		'friendly_name' => __('Poller Sync Interval'),
		'description'   => __('The default polling sync interval to use when creating a poller.  This setting will affect how often remote pollers are checked and updated.'),
		'method'        => 'drop_array',
		'default'       => 7200,
		'array'         => $poller_sync_intervals,
	],
	'disable_cache_replication' => [
		'friendly_name' => __('Disable Resource Cache Replication'),
		'description'   => __('By default, the main Cacti Data Collector will cache the entire web site and plugins into a Resource Cache.  Then, periodically the Remote Data Collectors will update themselves with any updates from the main Cacti Data Collector.  This Resource Cache essentially allows Remote Data Collectors to self upgrade.  If you do not wish to use this option, you can disable it using this setting.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'disable_full_sync_on_upgrade' => [
		'friendly_name' => __('Disable Automatic Full Sync on Upgrade'),
		'description'   => __('By default, upon upgrading the Main Cacti system, it will perform a Full Sync to all Data Collectors.  This process may be time consuming.  Therefore, to allow upgrades to be completed quicker, we provide this option.  Note that if this is disabled, the Cacti administrator must force this process from the Data Collectors interface after upgrade.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'data_collector1_header' => [
		'friendly_name' => __('Additional Data Collector Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'spine_log_level' => [
		'friendly_name' => __('Invalid Data Logging'),
		'description'   => __('How would you like the Data Collector output errors logged?  Options include: \'Detailed\' which details every error, \'Summary\' which provides the number of output errors per Device, and \'None\', which does not provide error counts.'),
		'method'        => 'drop_array',
		'default'       => '0',
		'array'         => [
			'0'  => __('None'),
			'1'  => __('Summary'),
			'2'  => __('Detailed')
		]
	],
	'php_servers' => [
		'friendly_name' => __('Number of PHP Script Servers'),
		'description'   => __('The number of concurrent script server processes to run per spine process.  Settings between 1 and 15 are accepted.  This parameter will help if you are running several threads and script server scripts and is only valid for the spine Data Collector.'),
		'method'        => 'textbox',
		'default'       => '1',
		'max_length'    => '10',
		'size'          => '5'
	],
	'script_timeout' => [
		'friendly_name' => __('Script and Script Server Timeout Value'),
		'description'   => __('The maximum time that spine will wait on a script to complete.  This timeout value is in seconds and valid for both cmd.php and spine Data Collectors.'),
		'method'        => 'textbox',
		'default'       => '25',
		'max_length'    => '10',
		'size'          => '5'
	],
	'http_poller_concurrency' => [
		'friendly_name' => __('HTTP Request Concurrency'),
		'description'   => __('The maximum number of HTTP requests cmd.php keeps in flight for one Device.  Data Sources that read the same endpoint on a Device share one request.  Settings between 1 and 64 are accepted.'),
		'method'        => 'textbox',
		'default'       => '8',
		'max_length'    => '3',
		'size'          => '5'
	],
	'reindex_header' => [
		'friendly_name' => __('Periodic All Device Re-Index'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'automatic_reindex' => [
		'friendly_name' => __('Re-Index All Device Schedule'),
		'description'   => __('At what frequency do you wish to Re-Index all Devices.  This Re-Index will occur at midnight at the frequency that you select.'),
		'default'       => '0',
		'method'        => 'drop_array',
		'array'         => [
			'0' => __('Disabled'),
			'1' => __('Daily'),
			'2' => __('Weekly on Sunday'),
			'3' => __('Monthly on Sunday')
		]
	],
	'runtime_variation_header' => [
		'friendly_name' => __('Runtime Variation/Deviance Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'poller_warning_1h_count' => [
		'friendly_name' => __('One Hour Count Warning Threshold'),
		'description'   => __('When the Poller Guarded Ratio (below) is reached breached more than this many times in an hour, a warning will be written to the Cacti log and an Email will be sent to the Primary Cact Administraror notifying them of the Poller runtime deviation.'),
		'method'        => 'drop_array',
		'default'       => '3',
		'array'         => [
			'0'  => __('Disabled'),
			'1'  => __('%d Poller Cycle', 1),
			'2'  => __('%d Poller Cycles', 2),
			'3'  => __('%d Poller Cycles', 3),
			'4'  => __('%d Poller Cycles', 4),
			'5'  => __('%d Poller Cycles', 5),
			'6'  => __('%d Poller Cycles', 6),
			'7'  => __('%d Poller Cycles', 7),
			'8'  => __('%d Poller Cycles', 8),
			'9'  => __('%d Poller Cycles', 9),
			'10' => __('%d Poller Cycles', 10),
		]
	],
	'poller_warning_1h_ratio' => [
		'friendly_name' => __('One Hour Guarded Poller Ratio average/max Runtime'),
		'description'   => __('Define a Guarded Poller Ratio average/max runtime (in percent).  Cacti will track breaches in these statistics and issue warnings to the Primary Cacti Administrator via Email when they happen.'),
		'method'        => 'drop_array',
		'default'       => '70',
		'array'         => [
			'0'  => __('Disabled'),
			'50' => __('%d Percent', '50'),
			'60' => __('%d Percent', '60'),
			'70' => __('%d Percent', '70'),
			'80' => __('%d Percent', '80'),
			'90' => __('%d Percent', '90')
		]
	],
	'poller_warning_24h_ratio' => [
		'friendly_name' => __('24 Hour Guarded Poller Ratio average/max Runtime'),
		'description'   => __('Define a Guarded Poller Ratio average/max runtime (in percent).  Cacti will track breaches in these statistics and issue warnings to the Primary Cacti Administrator via Email when they happen.'),
		'method'        => 'drop_array',
		'default'       => '60',
		'array'         => [
			'0'  => __('Disabled'),
			'50' => __('%d Percent', '50'),
			'60' => __('%d Percent', '60'),
			'70' => __('%d Percent', '70'),
			'80' => __('%d Percent', '80'),
			'90' => __('%d Percent', '90')
		],
	],
];

$settings['queue'] = [
	'queue_header' => [
		'friendly_name' => __('Asynchronous Queue'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'queue_default_transport' => [
		'friendly_name' => __('Default Queue Transport'),
		'description'   => __('The registered transport used when a queue has no explicit route.'),
		'method'        => 'textbox',
		'default'       => 'database',
		'max_length'    => '64',
		'size'          => '30'
	],
	'queue_transport_routes' => [
		'friendly_name' => __('Queue Transport Routes'),
		'description'   => __('A JSON object mapping queue names to registered transport names.'),
		'method'        => 'textarea',
		'default'       => '{}',
		'textarea_rows' => '5',
		'textarea_cols' => '60'
	],
	'queue_lease_seconds' => [
		'friendly_name' => __('Queue Visibility Lease'),
		'description'   => __('The default number of seconds a database message remains reserved.'),
		'method'        => 'drop_array',
		'default'       => '3600',
		'array'         => [
			30    => __('%d Seconds', 30),
			60    => __('%d Minute', 1),
			300   => __('%d Minutes', 5),
			900   => __('%d Minutes', 15),
			1800  => __('%d Minutes', 30),
			3600  => __('%d Hour', 1),
			7200  => __('%d Hours', 2),
			21600 => __('%d Hours', 6),
			43200 => __('%d Hours', 12),
			86400 => __('%d Day', 1)
		]
	],
	'queue_max_payload_bytes' => [
		'friendly_name' => __('Maximum Message Size'),
		'description'   => __('The largest encoded message body that producers may queue and workers will decode.'),
		'method'        => 'drop_array',
		'default'       => '262144',
		'array'         => [
			65536    => __('%d KBytes', 64),
			262144   => __('%d KBytes', 256),
			1048576  => __('%d MBytes', 1),
			4194304  => __('%d MBytes', 4),
			16777216 => __('%d MBytes', 16),
			67108864 => __('%d MBytes', 64)
		]
	],
	'queue_completed_retention_days' => [
		'friendly_name' => __('Completed Message Retention'),
		'description'   => __('The number of days completed database messages are retained.'),
		'method'        => 'drop_array',
		'default'       => '7',
		'array'         => [
			1   => __('%d Day', 1),
			7   => __('%d Days', 7),
			14  => __('%d Days', 14),
			30  => __('%d Days', 30),
			60  => __('%d Days', 60),
			90  => __('%d Days', 90),
			180 => __('%d Days', 180),
			365 => __('%d Days', 365)
		]
	],
	'queue_dead_retention_days' => [
		'friendly_name' => __('Dead Message Retention'),
		'description'   => __('The number of days dead-letter database messages are retained.'),
		'method'        => 'drop_array',
		'default'       => '90',
		'array'         => [
			1   => __('%d Day', 1),
			7   => __('%d Days', 7),
			14  => __('%d Days', 14),
			30  => __('%d Days', 30),
			60  => __('%d Days', 60),
			90  => __('%d Days', 90),
			180 => __('%d Days', 180),
			365 => __('%d Days', 365),
			730 => __('%d Days', 730)
		]
	]
];

$settings['scheduler'] = [
	'scheduler_header' => [
		'friendly_name' => __('General'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'scheduler_processes' => [
		'friendly_name' => __('Max Running Tasks'),
		'description'   => __('The maximum number of concurrent scheduled tasks allowed to run concurrently.'),
		'default'       => '2',
		'method'        => 'drop_array',
		'array'         => [
			1  => __('1 Scheduled Task'),
			2  => __('%d Scheduled Tasks', 2),
			3  => __('%d Scheduled Tasks', 3),
			4  => __('%d Scheduled Tasks', 4),
			5  => __('%d Scheduled Tasks', 5),
			6  => __('%d Scheduled Tasks', 6),
			7  => __('%d Scheduled Tasks', 7),
			8  => __('%d Scheduled Tasks', 8),
			9  => __('%d Scheduled Tasks', 9),
			10 => __('%d Scheduled Tasks', 10)
		]
	],
	'scheduler_timeout' => [
		'friendly_name' => __('Default Maximum Task Runtime'),
		'description'   => __('The maximum amount of time a Scheduled Task can run without generating a timeout error and being killed.'),
		'method'        => 'drop_array',
		'default'       => '300',
		'array'         => [
			'60'    => __('%s Minute', 1),
			'120'   => __('%s Minutes', 2),
			'300'   => __('%s Minutes', 5),
			'600'   => __('%s Minutes', 10),
			'900'   => __('%s Minutes', 15),
			'1200'  => __('%s Minutes', 20),
		]
	],
	'timeouts_header' => [
		'friendly_name' => __('Miscelanious Task Parallelism and Timeouts'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
		'description'   => __('For Tasks not managed by the Cacti Scheduler, there are their parallelism and timeout settings')
	],
	'dsstats_timeout' => [
		'friendly_name' => __('Data Source Statistics Timeout'),
		'description'   => __('The maximum amount of time Cacti\'s Data Source Statistics script can run without generating a timeout error and being killed.'),
		'method'        => 'drop_array',
		'default'       => '300',
		'array'         => [
			'60'   => __('%s Minute', 1),
			'120'  => __('%s Minutes', 2),
			'300'  => __('%s Minutes', 5),
			'600'  => __('%s Minutes', 10),
			'1200' => __('%s Minutes', 20),
			'1800' => __('%s Minutes', 30),
			'3600' => __('1 Hour')
		]
	],
	'rrdcheck_timeout' => [
		'friendly_name' => __('RRDChecker Timeout'),
		'description'   => __('The maximum amount of time Cacti\'s RRDfile Check script can run without generating a timeout error and being killed.'),
		'method'        => 'drop_array',
		'default'       => '3600',
		'array'         => [
			'300'   => __('%s Minutes', 5),
			'1800'  => __('%s Minutes', 30),
			'3600'  => __('%s Hour', 1),
			'7200'  => __('%s Hours', 2),
			'14400' => __('%s Hours', 4)
		]
	],
	'commands_timeout' => [
		'friendly_name' => __('Poller Commands Timeout'),
		'description'   => __('The maximum amount of time Cacti\'s Background Commands script can run without generating a timeout error and being killed.  This script will perform tasks such as re-indexing Devices and pruning devices from Remote Data Collectors.'),
		'method'        => 'drop_array',
		'default'       => '300',
		'array'         => [
			'60'   => __('%s Minute', 1),
			'120'  => __('%s Minutes', 2),
			'300'  => __('%s Minutes', 5),
			'600'  => __('%s Minutes', 10),
			'1200' => __('%s Minutes', 20)
		]
	],
	'commands_processes' => [
		'friendly_name' => __('Poller Command Concurrent Processes'),
		'description'   => __('The number of concurrent Poller Command processes.  The will be at most one concurrent command per host within the Poller Command pool.'),
		'default'       => '1',
		'method'        => 'drop_array',
		'array'         => [
			1  => __('1 Process'),
			2  => __('%d Processes', 2),
			3  => __('%d Processes', 3),
			4  => __('%d Processes', 4),
			5  => __('%d Processes', 5),
			6  => __('%d Processes', 6),
			7  => __('%d Processes', 7),
			8  => __('%d Processes', 8),
			9  => __('%d Processes', 9),
			10 => __('%d Processes', 10),
			11 => __('%d Processes', 11),
			12 => __('%d Processes', 12),
			13 => __('%d Processes', 13),
			14 => __('%d Processes', 14),
			15 => __('%d Processes', 15),
			16 => __('%d Processes', 16),
			17 => __('%d Processes', 17),
			18 => __('%d Processes', 18),
			19 => __('%d Processes', 19),
			20 => __('%d Processes', 20),
		]
	],
	'maintenance_timeout' => [
		'friendly_name' => __('Maintenance Background Generation Timeout'),
		'description'   => __('The maximum amount of time a Cacti\'s Maintenance script can run without generating a timeout error and being killed.'),
		'method'        => 'drop_array',
		'default'       => '300',
		'array'         => [
			'60'   => __('%s Minute', 1),
			'120'  => __('%s Minutes', 2),
			'300'  => __('%s Minutes', 5),
			'600'  => __('%s Minutes', 10),
			'1200' => __('%s Minutes', 20),
			'3600' => __('%s Hour', 1)
		]
	],
	'spikekill_timeout' => [
		'friendly_name' => __('Spikekill Background Generation Timeout'),
		'description'   => __('The maximum amount of time a Cacti\'s Spikekill script can run without generating a timeout error and being killed.'),
		'method'        => 'drop_array',
		'default'       => '3600',
		'array'         => [
			'60'    => __('%s Minute', 1),
			'120'   => __('%s Minutes', 2),
			'300'   => __('%s Minutes', 5),
			'600'   => __('%s Minutes', 10),
			'1200'  => __('%s Minutes', 20),
			'3600'  => __('%s Hour', 1),
			'7200'  => __('%s Hours', 2),
			'14400' => __('%s Hours', 4),
			'28800' => __('%s Hours', 8)
		]
	],
];

$settings['authentication'] = [
	'auth_header' => [
		'friendly_name' => __('General'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'auth_method' => [
		'friendly_name' => __('Authentication Method'),
		'description'   => __('<blockquote><i>Built-in Authentication</i> - Cacti handles user authentication, which allows you to create users and give them rights to different areas within Cacti.<br><br><i>Web Basic Authentication</i> - Authentication is handled by the web server. Users can be added or created automatically on first login if the Template User is defined, otherwise the defined guest permissions will be used.<br><br><i>LDAP Authentication</i> - Allows for authentication against a LDAP server. Users will be created automatically on first login if the Template User is defined, otherwise the defined guest permissions will be used.  If PHPs LDAP module is not enabled, LDAP Authentication will not appear as a selectable option.<br><br><i>Multiple LDAP/AD Domain Authentication</i> - Allows administrators to support multiple disparate groups from different LDAP/AD directories to access Cacti resources.  Just as LDAP Authentication, the PHP LDAP module is required to utilize this method.</blockquote>'),
		'method'        => 'drop_array',
		'default'       => AUTH_METHOD_CACTI,
		'array'         => $auth_methods
	],
	'auth_cache_enabled' => [
		'friendly_name' => __('Support Authentication Cookies'),
		'description'   => __('If a user authenticates and selects \'Keep me signed in\', an authentication cookie will be created on the user\'s computer allowing that user to stay logged in.  The authentication cookie expires after 90 days of non-use.  Note, the client must use HTTPS to leverage this feature.'),
		'default'       => 'on',
		'method'        => 'checkbox'
	],
	'user_log_retention' => [
		'friendly_name' => __('User Log Retention'),
		'description'   => __('How long to keep sign-in attempts in the User Log.  Older entries are removed once a day.'),
		'method'        => 'drop_array',
		'default'       => '365',
		'array'         => [
			'0'   => __('Keep All Entries'),
			'30'  => __('%d Days', 30),
			'90'  => __('%d Days', 90),
			'180' => __('%d Days', 180),
			'365' => __('%d Year', 1),
			'730' => __('%d Years', 2),
		]
	],
	'maintenance_header' => [
		'friendly_name' => __('Maintenance Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'auth_maint_lockout_type' => [
		'friendly_name' => __('Maintenance Lockout Type'),
		'description'   => __('When the Cacti system is locked out for maintenance, how do you want the maintenance enforced?'),
		'method'        => 'drop_array',
		'default'       => '0',
		'array'         => [
			'-1' => __('Disable Cacti Lockout Feature'),
			'0'  => __('Primary Admin (all logins)'),
			'1'  => __('Primary Admin (lockout session only)'),
		]
	],
	'special_users_header' => [
		'friendly_name' => __('Special Users'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'admin_user' => [
		'friendly_name' => __('Primary Admin'),
		'description'   => __('The name of the primary administrative account that will automatically receive Emails when the Cacti system experiences issues.  To receive these Emails, ensure that your mail settings are correct, and the administrative account has an Email address that is set.'),
		'method'        => 'drop_sql',
		'none_value'    => __('No User'),
		'sql'           => 'SELECT id AS id, username AS name FROM user_auth WHERE realm = 0 ORDER BY username',
		'default'       => '1'
	],
	'guest_user' => [
		'friendly_name' => __('Guest User'),
		'description'   => __('The name of the guest user for viewing graphs; is \'No User\' by default.'),
		'method'        => 'drop_sql',
		'none_value'    => __('No User'),
		'sql'           => 'SELECT id AS id, username AS name FROM user_auth WHERE realm = 0 AND id NOT IN (' . $admin_account . ') ORDER BY username',
		'default'       => '0'
	],
	'user_template' => [
		'friendly_name' => __('User Template'),
		'description'   => __('The name of the user that Cacti will use as a template for new Web Basic and LDAP users; is \'guest\' by default.  This user account will be disabled from logging in upon being selected.'),
		'method'        => 'drop_sql',
		'none_value'    => __('No User'),
		'sql'           => 'SELECT id AS id, username AS name FROM user_auth WHERE realm = 0 AND id NOT IN (' . $admin_account . ') ORDER BY username',
		'default'       => '0'
	],
	'secpass_lock_header' => [
		'friendly_name' => __('Account Locking'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'secpass_lockfailed' => [
		'friendly_name' => __('Lock Accounts'),
		'description'   => __('Lock an account after this many failed attempts in 1 hour.'),
		'method'        => 'drop_array',
		'default'       => '0',
		'array'         => [
			'0' => __('Disabled'),
			'1' => __('1 Attempt'),
			'2' => __('%d Attempts', 2),
			'3' => __('%d Attempts', 3),
			'4' => __('%d Attempts', 4),
			'5' => __('%d Attempts', 5),
			'6' => __('%d Attempts', 6)
		]
	],
	'secpass_unlocktime' => [
		'friendly_name' => __('Auto Unlock'),
		'description'   => __('An account will automatically be unlocked after this many minutes.  Even if the correct password is entered, the account will not unlock until this time limit has been met.  Max of 1440 minutes (1 Day)'),
		'method'        => 'drop_array',
		'default'       => '60',
		'array'         => [
			'0'    => __('Disabled'),
			'1'    => __('1 Minute'),
			'2'    => __('%d Minutes', 2),
			'5'    => __('%d Minutes', 5),
			'10'   => __('%d Minutes', 10),
			'20'   => __('%d Minutes', 20),
			'30'   => __('%d Minutes', 30),
			'60'   => __('1 Hour'),
			'120'  => __('%d Hours', 2),
			'240'  => __('%d Hours', 4),
			'480'  => __('%d Hours', 8),
			'960'  => __('%d Hours', 16),
			'1440' => __('1 Day'),
		],
	],
	'auth_throttle_header' => [
		'friendly_name' => __('Sign-in Throttling'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'auth_throttle_address_limit' => [
		'friendly_name' => __('Attempts per Client Address'),
		'description'   => __('The most sign-in, second factor and password reset attempts accepted from one client address, or one IPv6 /64 network, within the Throttling Interval. Each kind of attempt is counted separately. Further attempts receive the usual failure response without any credential check. Raise this when many users reach Cacti through one proxy or NAT address.'),
		'method'        => 'drop_array',
		'default'       => '200',
		'array'         => [
			'0'    => __('Disabled'),
			'50'   => '50',
			'100'  => '100',
			'200'  => '200',
			'500'  => '500',
			'1000' => '1000',
		],
	],
	'auth_throttle_account_limit' => [
		'friendly_name' => __('Attempts per Account and Client Address'),
		'description'   => __('The most attempts for one account name from one client address within the Throttling Interval. A successful sign-in clears this count. This works alongside Lock Accounts, which counts failures for an account from every address.'),
		'method'        => 'drop_array',
		'default'       => '10',
		'array'         => [
			'0'  => __('Disabled'),
			'5'  => '5',
			'10' => '10',
			'20' => '20',
			'50' => '50',
		],
	],
	'auth_throttle_2fa_limit' => [
		'friendly_name' => __('Second Factor Attempts per Account'),
		'description'   => __('The most second factor codes accepted for one account from all client addresses together within the Throttling Interval. Only a session that has already passed the password step can enter a code, so nobody else can use this count to lock the account out.'),
		'method'        => 'drop_array',
		'default'       => '20',
		'array'         => [
			'0'   => __('Disabled'),
			'10'  => '10',
			'20'  => '20',
			'50'  => '50',
			'100' => '100',
		],
	],
	'auth_throttle_interval' => [
		'friendly_name' => __('Throttling Interval'),
		'description'   => __('The period over which attempts are counted. Attempts older than this stop counting gradually over the following period.'),
		'method'        => 'drop_array',
		'default'       => '600',
		'array'         => [
			'300'  => __('%d Minutes', 5),
			'600'  => __('%d Minutes', 10),
			'900'  => __('%d Minutes', 15),
			'1800' => __('%d Minutes', 30),
			'3600' => __('1 Hour'),
		],
	],
	'secpass_pwned_header' => [
		'friendly_name' => __('Pwned Checks (Online)'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'secpass_pwnedcheck' => [
		'friendly_name' => __('Pwned Check'),
		'description'   => __('Check password against haveibeenpwned.com'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'secpass_pwnedcount' => [
		'friendly_name' => __('Pwned Threshold'),
		'description'   => __('Block use of a password once it reaches this reported usage level'),
		'method'        => 'textbox',
		'default'       => '8',
		'max_length'    => 2,
		'size'          => 4
	],
	'secpass_2fa_header' => [
		'friendly_name' => __('Localized 2FA'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'secpass_2fa_enabled' => [
		'friendly_name' => __('Enable Localized 2FA'),
		'description'   => __('Check this option if you wish users to locally enable Two Factor Authentication for their accounts.  Note that most Enterprise level MFA does not require intervention by the Cacti Administrator.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'secpass_2fatime' => [
		'friendly_name' => __('Token Lifetime'),
		'description'   => __('How long the Two Factor Auth Token lasts before being rechecked up to a max of 1 week.'),
		'method'        => 'drop_array',
		'default'       => '1440',
		'array'         => [
			'1440'  => __('%d Day', 1),
			'2880'  => __('%d Days', 2),
			'4320'  => __('%d Days', 3),
			'5760'  => __('%d Days', 4),
			'7200'  => __('%d Days', 5),
			'8640'  => __('%d Days', 6),
			'10080' => __('%d Week', 1),
		],
	],
	'basic_header' => [
		'friendly_name' => __('Basic Authentication Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'basic_auth_fail_message' => [
		'friendly_name' => __('Basic Auth Login Failure Message'),
		'description'   => __('When using basic authentication, if there are issues mapping the username to a valid Cacti account, the message included here will be displayed to users.  It can include both text and HTML.'),
		'method'        => 'textarea',
		'textarea_rows' => '4',
		'textarea_cols' => '80',
		'max_length'    => 512
	],
	'path_basic_mapfile' => [
		'friendly_name'    => __('Basic Auth Mapfile'),
		'description'      => __('When using basic authentication, if the basic account needs to be translated to a different login account, you can specify a CSV file here to map the basic account to the desired login account.'),
		'method'           => 'filepath',
		'file_type'        => 'ascii',
		'max_length'       => 255,
		'default'          => '',
		'install_optional' => true
	],
	'basic_auth_logout' => [
		'friendly_name' => __('Enable Basic Authentication Logout'),
		'description'   => __('When using basic authentication, show the Logout option in the user menu.  On Logout, the Cacti session is destroyed and the browser is redirected to the Single Logout (SLO) URL below.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'basic_auth_logout_url' => [
		'friendly_name' => __('Single Logout (SLO) URL'),
		'description'   => __('The absolute http or https URL of your identity provider\'s Single Logout (SLO) endpoint.  To show the Cacti logout message afterwards, configure the identity provider to return the browser to the Cacti page logout.php?action=slo.'),
		'method'        => 'textbox',
		'max_length'    => 2048,
		'size'          => 80,
		'default'       => '',
		'filter'        => FILTER_CALLBACK,
		'options'       => ['options' => 'auth_basic_logout_url_validate']
	],
	'secpass_header' => [
		'friendly_name' => __('Local Account Complexity Requirements'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'secpass_minlen' => [
		'friendly_name' => __('Minimum Length'),
		'description'   => __('This is minimal length of allowed passwords.'),
		'method'        => 'textbox',
		'default'       => '8',
		'max_length'    => 2,
		'size'          => 4
	],
	'secpass_reqmixcase' => [
		'friendly_name' => __('Require Mix Case'),
		'description'   => __('This will require new passwords to contains both lower and upper-case characters.'),
		'method'        => 'checkbox',
		'default'       => 'on',
	],
	'secpass_reqnum' => [
		'friendly_name' => __('Require Number'),
		'description'   => __('This will require new passwords to contain at least 1 numerical character.'),
		'method'        => 'checkbox',
		'default'       => 'on',
	],
	'secpass_reqspec' => [
		'friendly_name' => __('Require Special Character'),
		'description'   => __('This will require new passwords to contain at least 1 special character.'),
		'method'        => 'checkbox',
		'default'       => 'on',
	],
	'secpass_forceold' => [
		'friendly_name' => __('Force Complexity Upon Old Passwords'),
		'description'   => __('This will require all old passwords to also meet the new complexity requirements upon login.  If not met, it will force a password change.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'secpass_expireaccount' => [
		'friendly_name' => __('Expire Inactive Accounts'),
		'description'   => __('The number of days a local account may go without signing in before it is disabled, or 0 to never disable inactive accounts.  The Primary Admin, the Guest User, every user template account and the last enabled account with User Management rights are excluded from this policy.  An account that has never signed in starts its period at the next maintenance run.'),
		'method'        => 'textbox',
		'default'       => '0',
		'max_length'    => '4',
		'size'          => '5',
		'constraints'   => [
			fn (): Assert\Regex => new Assert\Regex(pattern: '/^\d+$/', message: __('must be a non-negative integer.')),
			fn (): Assert\Range => new Assert\Range(min: 0, max: 3650, notInRangeMessage: __('must be between {{ min }} and {{ max }}.')),
		],
	],
	'secpass_expirewarn' => [
		'friendly_name' => __('Warn Before Expiring Inactive Accounts'),
		'description'   => __('When a user signs in to an account that was within this number of days of being disabled for inactivity, warn them that unused accounts are disabled.  Use 0 to never warn.'),
		'method'        => 'textbox',
		'default'       => '0',
		'max_length'    => '4',
		'size'          => '5',
		'constraints'   => [
			fn (): Assert\Regex => new Assert\Regex(pattern: '/^\d+$/', message: __('must be a non-negative integer.')),
			fn (): Assert\Range => new Assert\Range(min: 0, max: 3650, notInRangeMessage: __('must be between {{ min }} and {{ max }}.')),
		],
	],
	'secpass_expirepass' => [
		'friendly_name' => __('Expire Password'),
		'description'   => __('This is maximum number of days before a password is set to expire.'),
		'method'        => 'drop_array',
		'default'       => '0',
		'array'         => [
			'0'   => __('Disabled'),
			'30'  => __('%d Days', 30),
			'60'  => __('%d Days', 60),
			'90'  => __('%d Days', 90),
			'120' => __('%d Days', 120)
		]
	],
	'secpass_history' => [
		'friendly_name' => __('Password History'),
		'description'   => __('Remember this number of old passwords and disallow reusing them.'),
		'method'        => 'drop_array',
		'default'       => '0',
		'array'         => [
			'0'  => __('Disabled'),
			'1'  => __('1 Change'),
			'2'  => __('%d Changes', 2),
			'3'  => __('%d Changes', 3),
			'4'  => __('%d Changes', 4),
			'5'  => __('%d Changes', 5),
			'6'  => __('%d Changes', 6),
			'7'  => __('%d Changes', 7),
			'8'  => __('%d Changes', 8),
			'9'  => __('%d Changes', 9),
			'10' => __('%d Changes', 10),
			'11' => __('%d Changes', 11),
			'12' => __('%d Changes', 12),
		],
	],
	'secnotify_header' => [
		'friendly_name' => __('Account Email Notification'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'secnotify_newuser' => [
		'friendly_name' => __('Send email to new user'),
		'description'   => __('When an admin creates a new account and an email address is entered, send an informational email to it.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'secnotify_newuser_subject' => [
		'friendly_name' => __('Subject of new account message'),
		'description'   => __('This is the Email subject that will be used for a new account message.'),
		'method'        => 'textbox',
		'default'       => 'New Cacti account created',
		'max_length'    => 80,
		'size'          => 80
	],
	'secnotify_newuser_message' => [
		'friendly_name' => __('Email body for new account message'),
		'description'   => __('This is the message that will be send to new user account. Max 1024 characters. HTML is allowed. There are several common replacement tags that may be used in include &#060CACTIURL&#062 &#060USERNAME&#062 &#060PASSWORD&#062'),
		'method'        => 'textarea',
		'textarea_rows' => '4',
		'textarea_cols' => '80',
		'max_length'    => 1024,
		'default'       => __('New Cacti account created. <br>Server: <a href="<CACTIURL>"><CACTIURL></a><br>Username: <USERNAME><br>To login and set a new password, click the <a href="<PWDRESETLINK>">password reset link</a><br><br>')
	],
	'secnotify_chpass' => [
		'friendly_name' => __('Send email when an admin changes an account password'),
		'description'   => __('When an admin changes the password of an account and the email address for that account is entered, an informational email will be sent to that address.'),
		'method'        => 'checkbox',
		'default'       => '',
	],
	'secnotify_chpass_subject' => [
		'friendly_name' => __('Subject of password reset message'),
		'description'   => __('This is the Email subject that will be used when an admin changes an account password or a user uses \'Forgot password\'.'),
		'method'        => 'textbox',
		'default'       => __('Cacti password reset'),
		'max_length'    => 80,
		'size'          => 80
	],
	'secnotify_chpass_message' => [
		'friendly_name' => __('Email body for password reset message'),
		'description'   => __('This is the message that will be sent when a user requests a password reset. Max 1024 characters. HTML is allowed. There are several common replacement tags that may be used in include &#060CACTIURL&#062 &#060USERNAME&#062 &#060PASSWORD&#062'),
		'method'        => 'textarea',
		'textarea_rows' => '4',
		'textarea_cols' => '80',
		'max_length'    => 1024,
		'default'       => __('Your account password has been reset. <br>Server: <a href="<CACTIURL>"><CACTIURL></a><br>Username: <USERNAME><br>To set a new password, click the <a href="<PWDRESETLINK>">password reset link</a><br><br>')
	],
	'secnotify_resetlink_timeout' => [
		'friendly_name' => __('Reset link validity'),
		'description'   => __('How long the password reset link is valid in minutes'),
		'method'        => 'drop_array',
		'default'       => '15',
		'array'         => [
			'5'     => __('%d Minutes', 5),
			'10'    => __('%d Minutes', 10),
			'15'    => __('%d Minutes', 15),
			'20'    => __('%d Minutes', 20),
		]
	],
];

$settings['mail'] = [
	'settings_web_url' => [
		'friendly_name' => __('URL Linking'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'base_url' => [
		'friendly_name' => __('Server Base URL'),
		'description'   => __('This is a the server location that will be used for links to the Cacti site. This should include the subdirectory if Cacti does not run from root folder.'),
		'method'        => 'textbox',
		'max_length'    => 255,
		'size'          => '60',
		'default'       => 'http://' . gethostname() . CACTI_PATH_URL
	],
	'settings_email_header' => [
		'friendly_name' => __('Emailing Options'),
		'method'        => 'spacer',
	],
	'notify_admin' => [
		'friendly_name' => __('Notify Primary Admin of Issues'),
		'description'   => __('In cases where the Cacti server is experiencing problems, should the Primary Administrator be notified by Email?  The Primary Administrator\'s Cacti user account is specified under the Authentication tab on Cacti\'s settings page. It defaults to the \'admin\' account.'),
		'default'       => '',
		'method'        => 'checkbox'
	],
	'settings_test_email' => [
		'friendly_name' => __('Test Email'),
		'description'   => __('This is a Email account used for sending a test message to ensure everything is working properly.'),
		'method'        => 'textbox',
		'max_length'    => 255,
	],
	'settings_how' => [
		'friendly_name' => __('Mail Services'),
		'description'   => __('Which mail service to use in order to send mail'),
		'method'        => 'drop_array',
		'default'       => 0,
		'array'         => $mail_methods,
	],
	'settings_ping_mail' => [
		'friendly_name' => __('Ping Mail Server'),
		'description'   => __('Ping the Mail Server before sending test Email?'),
		'method'        => 'drop_array',
		'default'       => 0,
		'array'         => [
			0 => __('Yes'),
			1 => __('No')
		]
	],
	'settings_from_email' => [
		'friendly_name' => __('From Email Address'),
		'description'   => __('This is the Email address that the Email will appear from.'),
		'method'        => 'textbox',
		'max_length'    => 255,
	],
	'settings_from_name' => [
		'friendly_name' => __('From Name'),
		'description'   => __('This is the actual name that the Email will appear from. Not used for OAuth2 method.'),
		'method'        => 'textbox',
		'max_length'    => 255,
	],
	'settings_wordwrap' => [
		'friendly_name' => __('Word Wrap'),
		'description'   => __('This is how many characters will be allowed before a line in the Email is automatically word wrapped. (0 = Disabled)'),
		'method'        => 'textbox',
		'default'       => 120,
		'max_length'    => 4,
		'size'          => 5
	],
	'settings_sendmail_header' => [
		'friendly_name' => __('Sendmail Options'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'settings_sendmail_path' => [
		'friendly_name'    => __('Sendmail Path'),
		'description'      => __('This is the path to sendmail on your server. (Only used if Sendmail is selected as the Mail Service)'),
		'method'           => 'filepath',
		'file_type'        => 'binary',
		'max_length'       => 255,
		'default'          => '',
		'install_optional' => true
	],
	'settings_smtp_header' => [
		'friendly_name' => __('SMTP Options'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'settings_smtp_host' => [
		'friendly_name' => __('SMTP Hostname'),
		'description'   => __('This is the hostname/IP of the SMTP Server you will send the Email to. For failover, separate your hosts using a semi-colon.'),
		'method'        => 'textbox',
		'default'       => 'localhost',
		'max_length'    => 255,
		// NotBlank is intentionally NOT applied: SMTP hostname is only
		// load-bearing when settings_how is CACTI_MAIL_SMTP. Sites using
		// PHP's mail() / sendmail can leave this empty without harm.
		// Length cap is still enforced to keep DB inserts well-formed.
		'constraints'   => [
			fn (): Assert\Length => new Assert\Length(max: 255, maxMessage: __('must be 255 characters or fewer.')),
		],
	],
	'settings_smtp_port' => [
		'friendly_name' => __('SMTP Port'),
		'description'   => __('The port on the SMTP Server to use.'),
		'method'        => 'textbox',
		'max_length'    => 255,
		'default'       => 25,
		'size'          => 5,
		'constraints'   => [
			fn (): Assert\Regex => new Assert\Regex(pattern: '/^\d+$/', message: __('must be a positive integer.')),
			fn (): Assert\Range => new Assert\Range(min: 1, max: 65535, notInRangeMessage: __('must be between {{ min }} and {{ max }}.')),
		],
	],
	'settings_smtp_username' => [
		'friendly_name' => __('SMTP Username'),
		'description'   => __('The username to authenticate with when sending via SMTP. (Leave blank if you do not require authentication.)'),
		'method'        => 'textbox',
		'max_length'    => 255,
	],
	'settings_smtp_password' => [
		'friendly_name' => __('SMTP Password'),
		'description'   => __('The password to authenticate with when sending via SMTP. (Leave blank if you do not require authentication.)'),
		'method'        => 'textbox_password',
		'max_length'    => 255,
	],
	'settings_smtp_secure' => [
		'friendly_name' => __('SMTP Security'),
		'description'   => __('The encryption method to use for the Email.'),
		'method'        => 'drop_array',
		'array'         => [
			'none' => __('None'),
			'ssl'  => __('SSL'),
			'tls'  => __('TLS')
		],
		'default' => 'none'
	],
	'settings_smtp_timeout' => [
		'friendly_name' => __('SMTP Timeout'),
		'description'   => __('Please enter the SMTP timeout in seconds.'),
		'method'        => 'textbox',
		'default'       => '10',
		'max_length'    => '10',
		'size'          => '5'
	],
	'settings_oauth2_header' => [
		'friendly_name' => __('OAuth 2 Options'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'settings_oauth2_provider' => [
		'friendly_name' => __('OAuth2 Provider'),
		'description'   => __('Choose your OAuth2 provider.'),
		'method'        => 'drop_array',
		'array'         => [
			'google'    => 'Google',
			'yahoo'     => 'Yahoo',
			'microsoft' => 'Microsoft',
			'azure'     => 'Azure',
		],
		'default' => 'google'
	],
	'settings_oauth2_from_email' => [
		'friendly_name' => __('Email Address'),
		'description'   => __('Email address connected with your oauth.'),
		'method'        => 'textbox',
		'max_length'    => 255,
	],
	'settings_oauth2_client_id' => [
		'friendly_name' => __('OAuth2 Client ID'),
		'description'   => __('Please enter OAuth Client'),
		'method'        => 'textbox',
		'max_length'    => 255,
	],
	'settings_oauth2_client_secret' => [
		'friendly_name' => __('OAuth2 Client Secret'),
		'description'   => __('Please enter OAuth secret'),
		'method'        => 'textbox_password',
		'noconfirm'     => true,
		'max_length'    => 255,
	],
	'settings_oauth2_tenant_id' => [
		'friendly_name' => __('Azure Tenant ID'),
		'description'   => __('Only relevant for Azure'),
		'method'        => 'textbox',
		'max_length'    => 255,
	],
	'settings_oauth2_redirect_uri' => [
		'friendly_name' => __('OAuth2 Redirect URI'),
		'description'   => __('Please check this URI. It could be accessible from internet.'),
		'method'        => 'textbox',
		'max_length'    => 255,
		'default'       => get_url_type() . '://' . gethostname() . CACTI_PATH_URL . 'oauth2.php'
	],
	'settings_oauth2_refresh_token' => [
		'friendly_name' => __('OAuth2 refresh token'),
		'description'   => __('You can insert here OAuth2 refresh token directly, if you know it. Second option is retrieved from oauth2 provider. In this case set correct OAuth2 setting, save setting and open new browser tab or window and go to OAuth2 Redirect URI'),
		'method'        => 'textbox_password',
		'noconfirm'     => true,
		'max_length'    => 255,
	],
	'settings_oauth2_host' => [
		'friendly_name' => __('SMTP Hostname'),
		'description'   => __('This is the hostname/IP of the SMTP Server you will send the Email to. For failover, separate your hosts using a semi-colon.'),
		'method'        => 'textbox',
		'default'       => 'localhost',
		'max_length'    => 255,
	],
	'settings_oauth2_port' => [
		'friendly_name' => __('SMTP Port'),
		'description'   => __('The port on the SMTP Server to use.'),
		'method'        => 'textbox',
		'max_length'    => 255,
		'default'       => 25,
		'size'          => 5
	],
	'settings_oauth2_secure' => [
		'friendly_name' => __('SMTP Security'),
		'description'   => __('The encryption method to use for the Email.'),
		'method'        => 'drop_array',
		'array'         => [
			'none' => __('None'),
			'ssl'  => __('SSL'),
			'tls'  => __('TLS')
		],
		'default' => 'none'
	],
	'settings_oauth2_timeout' => [
		'friendly_name' => __('SMTP Timeout'),
		'description'   => __('Please enter the SMTP timeout in seconds.'),
		'method'        => 'textbox',
		'default'       => '10',
		'max_length'    => '10',
		'size'          => '5'
	],
	'reports_header' => [
		'friendly_name' => __('Reporting Presets'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'reports_default_image_format' => [
		'friendly_name' => __('Default Graph Image Format'),
		'description'   => __('When creating a new report, what image type should be used for the inline graphs.'),
		'method'        => 'drop_array',
		'default'       => REPORTS_TYPE_INLINE_PNG,
		'array'         => $attach_types
	],
	'reports_max_attach' => [
		'friendly_name' => __('Maximum E-Mail Size'),
		'description'   => __('The maximum size of the E-Mail message including all attachments.'),
		'method'        => 'drop_array',
		'default'       => REPORTS_DEFAULT_MAX_SIZE,
		'array'         => $attachment_sizes
	],
	'reports_log_verbosity' => [
		'friendly_name' => __('Poller Logging Level for Cacti Reporting'),
		'description'   => __('What level of detail do you want sent to the log file. WARNING: Leaving in any other status than NONE or LOW can exhaust your disk space rapidly.'),
		'method'        => 'drop_array',
		'default'       => POLLER_VERBOSITY_LOW,
		'array'         => $logfile_verbosity,
	],
	'settings_dns_header' => [
		'friendly_name' => __('DNS Options'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'settings_dns_primary' => [
		'friendly_name' => __('Primary DNS IP Address'),
		'description'   => __('Enter the primary DNS IP Address to utilize for reverse lookups.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '30'
	],
	'settings_dns_secondary' => [
		'friendly_name' => __('Secondary DNS IP Address'),
		'description'   => __('Enter the secondary DNS IP Address to utilize for reverse lookups.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '30'
	],
	'settings_dns_timeout' => [
		'friendly_name' => __('DNS Timeout'),
		'description'   => __('Please enter the DNS timeout in milliseconds.  Cacti uses a PHP based DNS resolver.'),
		'method'        => 'textbox',
		'default'       => '500',
		'max_length'    => '10',
		'size'          => '5'
	],
	'settings_proxy_header' => [
		'friendly_name' => __('Internet Proxy Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'settings_proxy_server' => [
		'friendly_name' => __('Internet Proxy Address'),
		'description'   => __('For either core Cacti Services or Plugins that require internet access, enter the proxy server and port here in the following format IP:PORT.  For example 192.168.1.1:8080.  The proxy looks up the destination again itself, so Cacti cannot check or pin the address it connects to.  The proxy must enforce the address policy: it must refuse private, loopback and link-local addresses.  A Login Provider that may use a private address is contacted directly.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '255',
		'size'          => '30'
	],
	'settings_proxy_user' => [
		'friendly_name' => __('Internet Proxy User'),
		'description'   => __('If your Internet Proxy requires a username, enter it here.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '255',
		'size'          => '10'
	],
	'settings_proxy_password' => [
		'friendly_name' => __('Internet Proxy Password'),
		'description'   => __('If your Internet Proxy requires a password, enter it here.'),
		'method'        => 'textbox_password',
		'default'       => '',
		'max_length'    => '255',
		'size'          => '10'
	],
];

$settings['boost'] = [
	'boost_hq_header' => [
		'friendly_name' => __('On-demand RRD Update Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'boost_rrd_update_enable' => [
		'friendly_name' => __('Enable On-demand RRD Updating'),
		'description'   => __('Should Boost enable on demand RRD updating in Cacti?  If you disable, this change will not take affect until after the next polling cycle.  When you have Remote Data Collectors, this settings is required to be on.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'boost_rrd_update_system_enable' => [
		'friendly_name' => __('System Level RRD Updater'),
		'description'   => __('Before RRD On-demand Update Can be Cleared, a poller run must always pass'),
		'method'        => 'hidden',
		'default'       => ''
	],
	'boost_rrd_update_interval' => [
		'friendly_name' => __('How Often Should Boost Update All RRDs'),
		'description'   => __('When you enable boost, your RRD files are only updated when they are requested by a user, or when this time period elapses.'),
		'default'       => '60',
		'method'        => 'drop_array',
		'array'         => $boost_refresh_interval
	],
	'boost_parallel' => [
		'friendly_name' => __('Number of Boost Processes'),
		'description'   => __('The number of concurrent boost processes to use to use to process all of the RRDs in the boost table.'),
		'default'       => '1',
		'method'        => 'drop_array',
		'array'         => [
			1  => __('1 Process'),
			2  => __('%d Processes', 2),
			3  => __('%d Processes', 3),
			4  => __('%d Processes', 4),
			5  => __('%d Processes', 5),
			6  => __('%d Processes', 6),
			7  => __('%d Processes', 7),
			8  => __('%d Processes', 8),
			9  => __('%d Processes', 9),
			10 => __('%d Processes', 10),
			11 => __('%d Processes', 11),
			12 => __('%d Processes', 12),
			13 => __('%d Processes', 13),
			14 => __('%d Processes', 14),
			15 => __('%d Processes', 15),
			16 => __('%d Processes', 16),
			17 => __('%d Processes', 17),
			18 => __('%d Processes', 18),
			19 => __('%d Processes', 19),
			20 => __('%d Processes', 20),
		]
	],
	'boost_rrd_update_max_records' => [
		'friendly_name' => __('Maximum Records'),
		'description'   => __('If the boost output table exceeds this size, in records, an update will take place.'),
		'method'        => 'textbox',
		'default'       => '1000000',
		'max_length'    => '20',
		'size'          => '10'
	],
	'boost_rrd_update_max_records_per_select' => [
		'friendly_name' => __('Maximum Data Source Items Per Pass'),
		'description'   => __('To optimize performance, the boost RRD updater needs to know how many Data Source Items should be retrieved in one pass.  Please be careful not to set too high as graphing performance during major updates can be compromised.  If you encounter graphing or polling slowness during updates, lower this number.  The default value is 50000.'),
		'method'        => 'drop_array',
		'default'       => '50000',
		'array'         => $boost_max_rows_per_select
	],
	'boost_rrd_update_string_length' => [
		'friendly_name' => __('Maximum Argument Length'),
		'description'   => __('When boost sends update commands to RRDtool, it must not exceed the operating systems Maximum Argument Length.  This varies by operating system and kernel level.  For example: Windows 2000 <= 2048, FreeBSD <= 65535, Linux 2.6.22-- <= 131072, Linux 2.6.23++ unlimited'),
		'method'        => 'textbox',
		'default'       => '2000',
		'max_length'    => '20',
		'size'          => '10'
	],
	'boost_poller_mem_limit' => [
		'friendly_name' => __('Memory Limit for Boost and Poller'),
		'description'   => __('The maximum amount of memory for the Cacti Poller and Boosts Poller'),
		'method'        => 'drop_array',
		'default'       => '1024',
		'array'         => $boost_max_memory
	],
	'boost_rrd_update_max_runtime' => [
		'friendly_name' => __('Maximum RRD Update Script Run Time'),
		'description'   => __('If the boost poller exceeds this runtime, a warning will be placed in the cacti log,'),
		'method'        => 'drop_array',
		'default'       => '1200',
		'array'         => $boost_max_runtime
	],
	'boost_debug_enabled' => [
		'friendly_name' => __('Enable Boost Debugging'),
		'description'   => __('If set, Boost will log debug information directly to the Boost log file.  Please note, enabling can cause a high I/O rate on the local file system.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'boost_png_header' => [
		'friendly_name' => __('Image Caching'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'boost_png_cache_enable' => [
		'friendly_name' => __('Enable Image Caching'),
		'description'   => __('Should image caching be enabled?'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'boost_png_cache_directory' => [
		'friendly_name' => __('Location for Image Files'),
		'description'   => __('Specify the location where Boost should place your image files.  These files will be automatically purged by the poller when they expire.'),
		'method'        => 'dirpath',
		'max_length'    => '255',
		'default'       => CACTI_PATH_CACHE . '/boost/'
	]
];

$settings['data'] = [
	'dsstats_hq_header' => [
		'friendly_name' => __('Data Sources Statistics'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'dsstats_enable' => [
		'friendly_name' => __('Enable Data Source Statistics Collection'),
		'description'   => __('Should Data Source Statistics be collected for this Cacti system?'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'dsstats_mode' => [
		'friendly_name' => __('Data Collection Method'),
		'description'   => __('Data Source Statistics can use a legacy method where it will determine peak and average values, or an advanced mode which will calculated several additional statistical values in addition to peak and average.  Using All Statistical Metrics can place additional CPU and IO load on the system.'),
		'default'       => '0',
		'method'        => 'drop_array',
		'array'         => [
			0  => __('Peak/Average Only'),
			1  => __('All Statistical Metrics')
		]
	],
	'dsstats_peak' => [
		'friendly_name' => __('Calculate Peaks Stats in Addition to Average Stats'),
		'description'   => __('This option will double the data collection time.  If will use the MAX consolidation function and calculate statistics from the max values in each of the respective time ranges.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'dsstats_parallel' => [
		'friendly_name' => __('Number of DSStats Processes'),
		'description'   => __('The number of concurrent DSStats processes to use to use to process all of the Data Sources.'),
		'default'       => '1',
		'method'        => 'drop_array',
		'array'         => [
			1  => __('1 Process'),
			2  => __('%d Processes', 2),
			3  => __('%d Processes', 3),
			4  => __('%d Processes', 4),
			5  => __('%d Processes', 5),
			6  => __('%d Processes', 6),
			7  => __('%d Processes', 7),
			8  => __('%d Processes', 8),
			9  => __('%d Processes', 9),
			10 => __('%d Processes', 10),
			11 => __('%d Processes', 11),
			12 => __('%d Processes', 12),
			13 => __('%d Processes', 13),
			14 => __('%d Processes', 14),
			15 => __('%d Processes', 15),
			16 => __('%d Processes', 16),
			17 => __('%d Processes', 17),
			18 => __('%d Processes', 18),
			19 => __('%d Processes', 19),
			20 => __('%d Processes', 20),
		]
	],
	'dsstats_daily_interval' => [
		'friendly_name' => __('Daily Update Frequency'),
		'description'   => __('How frequent should Daily Stats be updated?'),
		'default'       => '60',
		'method'        => 'drop_array',
		'array'         => $dsstats_refresh_interval
	],
	'dsstats_hourly_duration' => [
		'friendly_name' => __('Hourly Average Window'),
		'description'   => __('The number of consecutive hours that represent the hourly average.  Keep in mind that a setting too high can result in very large memory tables'),
		'default'       => '60',
		'method'        => 'drop_array',
		'array'         => $dsstats_hourly_avg
	],
	'dsstats_major_update_time' => [
		'friendly_name' => __('Maintenance Time'),
		'description'   => __('What time of day should Weekly, Monthly, and Yearly Data be updated?  Format is HH:MM [am/pm]'),
		'method'        => 'textbox',
		'default'       => '12:00am',
		'max_length'    => '20',
		'size'          => '10'
	],
	'dsstats_poller_mem_limit' => [
		'friendly_name' => __('Memory Limit for Data Source Statistics Data Collector'),
		'description'   => __('The maximum amount of memory for the Cacti Poller and Data Source Statistics Poller'),
		'method'        => 'drop_array',
		'default'       => '1024',
		'array'         => $dsstats_max_memory
	],
	'dsstats_dr_header' => [
		'friendly_name' => __('Data Source Retention Settings'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'dsstats_gdg_enable' => [
		'friendly_name' => __('Save Historical Data in Database Tables'),
		'description'   => __('Check this setting in order to keep a table for each day, week, month, and year data.  The times that these tables will be created will be based upon the following formula: Daily - One partition per day, Weekly - One Partition per Week, Monthly - One partition per Month, Yearly - One Partition per Year.  All tables will have the following suffixes by type Daily: YYYYDDD, Weekly: YYYYWW, Monthly: YYYYMM, and Yearly: YYYY suffixes.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'dsstats_daily_retention' => [
		'friendly_name' => __('Daily Partition Retention'),
		'description'   => __('The number of Days, Weeks, Months, or Years to keep daily statistics.'),
		'method'        => 'drop_array',
		'default'       => '2618784',
		'array'         => $daily_timespans
	],
	'dsstats_weekly_retention' => [
		'friendly_name' => __('Weekly Partition Retention'),
		'description'   => __('The number of Days, Weeks, Months, or Years to keep weekly statistics.'),
		'method'        => 'drop_array',
		'default'       => '10475136',
		'array'         => $weekly_timespans
	],
	'dsstats_monthly_retention' => [
		'friendly_name' => __('Monthly Partition Retention'),
		'description'   => __('The number of Days, Weeks, Months, or Years to keep monthly statistics.'),
		'method'        => 'drop_array',
		'default'       => '31536000',
		'array'         => $monthly_timespans
	],
	'dsstats_yearly_retention' => [
		'friendly_name' => __('Yearly Partition Retention'),
		'description'   => __('The number of Days, Weeks, Months, or Years to keep yearly statistics.'),
		'method'        => 'drop_array',
		'default'       => '157680000',
		'array'         => $yearly_timespans
	],
	'rrdcheck_hq_header' => [
		'friendly_name' => __('RRDfile Checking and Repair'),
		'collapsible'   => 'true',
		'method'        => 'spacer',
	],
	'rrd_add_missing_ds' => [
		'friendly_name' => __('Add Missing Data Sources'),
		'description'   => __('When an RRDfile update fails because the RRDfile does not contain a Data Source that its Data Template defines, add the missing Data Source to the RRDfile with \'rrdtool tune\' and retry the update.  Each Data Source added is logged as a WARNING.  When disabled, the update failure is logged and the RRDfile is left unchanged.  Requires RRDtool 1.5 or later.'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'rrdcheck_enable' => [
		'friendly_name' => __('Enable RRDfile Check'),
		'description'   => __('Should RRDfile Check be enabled for this Cacti system?'),
		'method'        => 'checkbox',
		'default'       => ''
	],
	'rrdcheck_parallel' => [
		'friendly_name' => __('Number of RRDfile Check Processes'),
		'description'   => __('The number of concurrent RRDfile Check processes to use to use to process all of rrd files.'),
		'default'       => '1',
		'method'        => 'drop_array',
		'array'         => [
			1  => __('1 Process'),
			2  => __('%d Processes', 2),
			3  => __('%d Processes', 3),
			4  => __('%d Processes', 4),
			5  => __('%d Processes', 5),
			6  => __('%d Processes', 6),
			7  => __('%d Processes', 7),
			8  => __('%d Processes', 8),
			9  => __('%d Processes', 9),
			10 => __('%d Processes', 10),
			11 => __('%d Processes', 11),
			12 => __('%d Processes', 12),
			13 => __('%d Processes', 13),
			14 => __('%d Processes', 14),
			15 => __('%d Processes', 15),
			16 => __('%d Processes', 16),
			17 => __('%d Processes', 17),
			18 => __('%d Processes', 18),
			19 => __('%d Processes', 19),
			20 => __('%d Processes', 20),
		]
	],
	'rrdcheck_interval' => [
		'friendly_name' => __('Check Frequency'),
		'description'   => __('How frequent should RRD be checked ?'),
		'default'       => '240',
		'method'        => 'drop_array',
		'array'         => $rrdcheck_intervals
	],
	'rrdcheck_retention' => [
		'friendly_name' => __('Result Retention'),
		'description'   => __('How long to keep RRDfile Check results.  Older results are removed once a day.'),
		'default'       => '7',
		'method'        => 'drop_array',
		'array'         => [
			'1'  => __('%d Day', 1),
			'3'  => __('%d Days', 3),
			'7'  => __('%d Week', 1),
			'14' => __('%d Weeks', 2),
			'30' => __('%d Days', 30),
		]
	],
	'storage_header' => [
		'friendly_name' => __('Data Storage Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'storage_location' => [
		'friendly_name' => __('Location'),
		'description'   => __('Choose if RRDs will be stored locally or being handled by an external RRDtool proxy server.'),
		'method'        => 'drop_array',
		'default'       => 0,
		'array'         => [
			__('Local'),
			__('RRDtool Proxy Server')
		]
	],
	'rrd_additional_paths' => [
		'friendly_name' => __('Additional RRDfile Folders'),
		'description'   => __('Cacti creates and updates RRDfiles only in its RRA folder.  If some of your RRDfiles are stored elsewhere, for example through a symbolic link to another disk, enter each of those folders here as an absolute path, one per line.'),
		'method'        => 'textarea',
		'default'       => '',
		'textarea_rows' => '4',
		'textarea_cols' => '80',
		'max_length'    => 2048
	],
	'extended_paths_header' => [
		'friendly_name' => __('Structure RRDfile Paths'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'extended_paths' => [
		'friendly_name' => __('Enable Structured Paths'),
		'description'   => __('Use a separate subfolder for each hosts RRD files.  The naming of the RRDfiles will be one of the following:<br><ul><li>&lt;path_cacti&gt;/rra/host_id/local_data_id.rrd,</li><li>&lt;path_cacti&gt;/rra/device_id/data_query_id/local_data_id.rrd,</li><li>&lt;path_cacti&gt;/rra/device_hash/device_id/local_data_id.rrd,</li><li>&lt;path_cacti&gt;/rra/device_hash/device_id/data_query_id/local_data_id.rrd.</li></ul><br>You can make this change after install by running the CLI script <b>structure_rra_paths.php</b> after you make the change.  NOTE: If you change Max Directories value to decrease the number of directories, or if you change the Directory Pattern, empty directories will not be pruned after you rerun the <b>structure_rra_paths.php</b> script.'),
		'method'        => 'checkbox'
	],
	'extended_paths_type' => [
		'friendly_name' => __('Directory Pattern'),
		'description'   => __('Which Directory Pattern do you wish to use for Structured RRD Paths.  \'Device ID\' is the default.  The setting \'Device ID/Data Query ID\' should be used when you have Devices with thousands of Graphs.  After Changing the Directory Pattern, you must run the Structured Path CLI script again to modify the RRDfile paths to the new Pattern.'),
		'method'        => 'drop_array',
		'default'       => 'device',
		'array'         => [
			'device'         => __('Device ID'),
			'device_dq'      => __('Device ID/Data Query ID'),
			'hash_device'    => __('Device Hash/Device ID'),
			'hash_device_dq' => __('Device Hash/Device ID/Data Query ID')
		]
	],
	'extended_paths_hashes' => [
		'friendly_name' => __('Max Device Hash Directories'),
		'description'   => __('The maximum number of Device Directories to be created based upon hashed Device ID\'s.'),
		'method'        => 'textbox',
		'max_length'    => '5',
		'size'          => '5',
		'default'       => '100'
	],
	'rrdp_header' => [
		'friendly_name' => __('RRDtool Proxy Server'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'rrdp_server' => [
		'friendly_name' => __('Proxy Server'),
		'description'   => __('The DNS hostname or IP address of the RRDtool proxy server.'),
		'method'        => 'textbox',
		'max_length'    => '255'
	],
	'rrdp_port' => [
		'friendly_name' => __('Proxy Port Number'),
		'description'   => __('TCP port for encrypted communication.'),
		'method'        => 'textbox',
		'max_length'    => '5',
		'default'       => '40301',
		'size'          => '5'
	],
	'rrdp_fingerprint' => [
		'friendly_name' => __('RSA Fingerprint'),
		'description'   => __('The fingerprint of the current public RSA key the proxy is using. This is required to establish a trusted connection.'),
		'method'        => 'textbox',
		'max_length'    => '47',
		'default'       => '',
		'size'          => '47'
	],
	'rrdp_header2' => [
		'friendly_name' => __('RRDtool Proxy Server - Backup'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'rrdp_load_balancing' => [
		'friendly_name' => __('Load Balancing'),
		'description'   => __('If both main and backup proxy are receivable this option allows to spread all requests against RRDtool.'),
		'method'        => 'checkbox'
	],
	'rrdp_server_backup' => [
		'friendly_name' => __('Proxy Server'),
		'description'   => __('The DNS hostname or IP address of the RRDtool backup proxy server if proxy is running in MSR mode.'),
		'method'        => 'textbox',
		'max_length'    => '255'
	],
	'rrdp_port_backup' => [
		'friendly_name' => __('Proxy Port Number'),
		'description'   => __('TCP port for encrypted communication with the backup proxy.'),
		'method'        => 'textbox',
		'max_length'    => '5',
		'default'       => '40301',
		'size'          => '5'
	],
	'rrdp_fingerprint_backup' => [
		'friendly_name' => __('RSA Fingerprint'),
		'description'   => __('The fingerprint of the current public RSA key the backup proxy is using. This required to establish a trusted connection.'),
		'method'        => 'textbox',
		'max_length'    => '47',
		'default'       => '',
		'size'          => '47'
	]
 ];

$settings['spikes'] = [
	'spikekill_header' => [
		'friendly_name' => __('Spike Kill Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'spikekill_method' => [
		'friendly_name' => __('Removal Method'),
		'description'   => __('There are two removal methods.  The first, Standard Deviation, will remove any sample that is X number of standard deviations away from the average of samples.'),
		'method'        => 'drop_array',
		'default'       => '1',
		'array'         => [
			1 => __('Standard Deviation'),
		]
	],
	'spikekill_avgnan' => [
		'friendly_name' => __('Replacement Method'),
		'description'   => __('There are three replacement methods.  The first method replaces the spike with the average of the data source in question.  The second method replaces the spike with a \'NaN\'.  The last replaces the spike with the last known good value found.'),
		'method'        => 'drop_array',
		'default'       => 'last',
		'array'         => [
			'avg'  => __('Average'),
			'nan'  => __('NaN\'s'),
			'last' => __('Last Known Good'),
		]
	],
	'spikekill_deviations' => [
		'friendly_name' => __('Number of Standard Deviations'),
		'description'   => __('Any value that is this many standard deviations above the average will be excluded.  A good number will be dependent on the type of data to be operated on.  We recommend a number no lower than 5 Standard Deviations.'),
		'method'        => 'drop_array',
		'default'       => '10',
		'array'         => [
			3   => __('%d Standard Deviations', 3),
			4   => __('%d Standard Deviations', 4),
			5   => __('%d Standard Deviations', 5),
			6   => __('%d Standard Deviations', 6),
			7   => __('%d Standard Deviations', 7),
			8   => __('%d Standard Deviations', 8),
			9   => __('%d Standard Deviations', 9),
			10  => __('%d Standard Deviations', 10),
			15  => __('%d Standard Deviations', 15),
			20  => __('%d Standard Deviations', 20),
			50  => __('%d Standard Deviations', 50),
			100 => __('%d Standard Deviations', 100),
			200 => __('%d Standard Deviations', 200),
		]
	],
	'spikekill_number' => [
		'friendly_name' => __('Max Kills Per RRA'),
		'description'   => __('This value represents the maximum number of spikes to remove from a Graph RRA.'),
		'method'        => 'drop_array',
		'default'       => '5',
		'array'         => [
			1   => __('%d Spikes', 1),
			2   => __('%d Spikes', 2),
			3   => __('%d Spikes', 3),
			4   => __('%d Spikes', 4),
			5   => __('%d Spikes', 5),
			6   => __('%d Spikes', 6),
			7   => __('%d Spikes', 7),
			8   => __('%d Spikes', 8),
			9   => __('%d Spikes', 9),
			10  => __('%d Spikes', 10),
			50  => __('%d Spikes', 50),
			100 => __('%d Spikes', 100),
		]
	],
	'spikekill_absmax' => [
		'friendly_name' => __('Absolute Maximum Value'),
		'description'   => __('This value represents the maximum raw value of any data point to remove from a Graph RRA.'),
		'method'        => 'drop_array',
		'default'       => '12500000000',
		'array'         => [
			1000         => __('1 Thousand'),
			10000        => __('10 Thousand'),
			100000       => __('100 Thousand'),
			1000000      => __('1 Million'),
			2500000      => __('2.5 Million (20 Megabits)'),
			7500000      => __('7.5 Million (60 Megabits)'),
			10000000     => __('10 Million'),
			12500000     => __('12.5 Million (100 Megabits)'),
			31250000     => __('31.3 Million (250 Megabits)'),
			75000000     => __('75 Million (600 Megabits)'),
			100000000    => __('100 Million'),
			125000000    => __('125 Million (1 Gigabit)'),
			1000000000   => __('1 Billion'),
			1250000000   => __('1.25 Billion (10 Gigabits)'),
			12500000000  => __('12.5 Billion (100 Gigabits)'),
		]
	],
	'spikekill_dsfilter' => [
		'friendly_name' => __('DS Filter'),
		'description'   => __('Specifies the DSes inside an RRD upon which Spikekill will operate. A string of comma-separated values that contains index numbers or names of desired DSes. If left blank, all DSes will match. An example is <i>"5,traffic_*"</i>, which would match DS index 5 as well as any DS whose name begins with <i>"traffic_"</i>. '),
		'method'        => 'textbox',
		'max_length'    => '100',
		'default'       => '',
		'size'          => '30'
	],
	'spikekill_backupdir' => [
		'friendly_name' => __('RRDfile Backup Directory'),
		'description'   => __('If this directory is not empty, then your original RRDfiles will be backed up to this location.'),
		'method'        => 'dirpath',
		'default'       => CACTI_PATH_CACHE . '/spikekill/',
		'max_length'    => '255',
		'size'          => '60'
	],
	'spikekill_batch_header' => [
		'friendly_name' => __('Batch Spike Kill Settings'),
		'method'        => 'spacer',
		'collapsible'   => 'true'
	],
	'spikekill_batch' => [
		'friendly_name' => __('Removal Schedule'),
		'description'   => __('Do you wish to periodically remove spikes from your graphs?  If so, select the frequency below.'),
		'method'        => 'drop_array',
		'default'       => '0',
		'array'         => [
			0  => __('Disabled'),
			6  => __('Every %d Hours', 6),
			12 => __('Every %d Hours', 12),
			24 => __('Once a Day'),
			48 => __('Every Other Day')
		]
	],
	'spikekill_basetime' => [
		'friendly_name' => __('Base Time'),
		'description'   => __('The Base Time for Spike removal to occur.  For example, if you use \'12:00am\' and you choose once per day, the batch removal would begin at approximately midnight every day.'),
		'method'        => 'textbox',
		'default'       => '12:00am',
		'max_length'    => '10',
		'size'          => '10'
	],
	'spikekill_templates' => [
		'friendly_name'     => __('Graph Templates to Spike Kill'),
		'method'            => 'drop_multi',
		'description'       => __('When performing batch spike removal, only the templates selected below will be acted on.'),
		'array'             => [],
		'select_all_text'   => __('Select Template(s)'),
		'select_count_text' => __('Templates Selected'),
	],
	'spikekill_purge' => [
		'friendly_name' => __('Backup Retention'),
		'description'   => __('When SpikeKill kills spikes in graphs, it makes a backup of the RRDfile.  How long should these backup files be retained?'),
		'method'        => 'drop_array',
		'default'       => '7856352',
		'none_value'    => __('Never'),
		'array'         => $timespans
	]
];

$audit_syslog_facilities = [];

foreach (audit_syslog_facilities() as $facility => $code) {
	$audit_syslog_facilities[$facility] = strtoupper($facility) . ' (' . $code . ')';
}

// Only an Audit Log Admin may change these; see audit_enforce_syslog_settings_request()
$settings['audit'] = [
	'audit_header' => [
		'friendly_name' => __('Audit Log Settings'),
		'method'        => 'spacer',
	],
	'audit_enabled' => [
		'friendly_name' => __('Enable Audit Log'),
		'description'   => __('Check this box, if you want the Audit Log to track GUI activities.'),
		'method'        => 'checkbox',
		'default'       => 'on'
	],
	'audit_retention' => [
		'friendly_name' => __('Audit Log Retention'),
		'description'   => __('How long do you wish Audit Log entries to be retained?'),
		'method'        => 'drop_array',
		'default'       => '90',
		'array'         => $audit_retentions
	],
	'audit_log_external' => [
		'friendly_name' => __('External Audit Log'),
		'description'   => __('Check this box, if you want the Audit Log to be written to an external file.'),
		'method'        => 'checkbox',
		'default'       => 'off'
	],
	'audit_log_external_format' => [
		'friendly_name' => __('External Audit Log Format'),
		'description'   => __('Select the output format for external audit log records.'),
		'method'        => 'drop_array',
		'default'       => 'json',
		'array'         => [
			'text' => __('Text'),
			'json' => __('JSON')
		]
	],
	'audit_log_external_path' => [
		'friendly_name' => __('External Audit Log File Path'),
		'description'   => __('Enter the absolute path to the external audit log file. It must end in .log, and when it is inside the Cacti directory it must be in the Cacti log directory.'),
		'method'        => 'filepath',
		'default'       => CACTI_PATH_LOG . '/audit.log',
		'max_length'    => '255'
	],
	'audit_auth_header' => [
		'friendly_name' => __('Authentication Auditing'),
		'method'        => 'spacer',
	],
	'audit_auth_log_enabled' => [
		'friendly_name' => __('Enable Authentication Auditing'),
		'description'   => __('Opt in to capture new login, logout, token, password-change, and authorization-denied events from this point forward.'),
		'method'        => 'checkbox',
		'default'       => 'off'
	],
	'audit_brute_force_enabled' => [
		'friendly_name' => __('Enable Failed-login Volume Detection'),
		'description'   => __('Emit a global anomaly event when installation-wide failed-login volume exceeds the configured threshold.'),
		'method'        => 'checkbox',
		'default'       => 'off'
	],
	'audit_brute_force_window_minutes' => [
		'friendly_name' => __('Failed-login Window (minutes)'),
		'description'   => __('Rolling window in minutes, from 1 through 1440, used to count failed logins.'),
		'method'        => 'textbox',
		'default'       => '5',
		'max_length'    => '4',
		'size'          => '8'
	],
	'audit_brute_force_threshold' => [
		'friendly_name' => __('Failed-login Volume Threshold'),
		'description'   => __('Installation-wide failed-login count, from 1 through 1000, that triggers a global anomaly event.'),
		'method'        => 'textbox',
		'default'       => '10',
		'max_length'    => '4',
		'size'          => '8'
	],
	'audit_user_log_batch_size' => [
		'friendly_name' => __('User Log Ingestion Batch Size'),
		'description'   => __('Maximum user_log rows ingested and expired markers reclaimed per poller cycle, from 1 through 5000. Marker state is retained for seven days, so larger batches increase both peak poller work and the bounded seven-day state-table size.'),
		'method'        => 'textbox',
		'default'       => '1000',
		'max_length'    => '4',
		'size'          => '8'
	],
	'audit_syslog_header' => [
		'friendly_name' => __('Remote Syslog'),
		'method'        => 'spacer'
	],
	'audit_syslog_enabled' => [
		'friendly_name' => __('Enable Remote Syslog'),
		'description'   => __('Queue finalized audit events for remote Syslog delivery. The existing external file output remains independent.'),
		'method'        => 'checkbox',
		'default'       => 'off'
	],
	'audit_syslog_receiver' => [
		'friendly_name' => __('Syslog Receiver'),
		'description'   => __('Enter a receiver hostname or IP address without a URI scheme, path, or credentials.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '253',
		'size'          => '60'
	],
	'audit_syslog_port' => [
		'friendly_name' => __('Syslog Port'),
		'description'   => __('Enter 1-65535, or leave blank to use 514 for UDP/TCP and 6514 for TLS.'),
		'method'        => 'textbox',
		'default'       => '',
		'max_length'    => '5',
		'size'          => '8'
	],
	'audit_syslog_transport' => [
		'friendly_name' => __('Syslog Transport'),
		'description'   => __('UDP sends one datagram without acknowledgement. TCP and TLS use RFC 6587 octet-count framing.'),
		'method'        => 'drop_array',
		'default'       => 'udp',
		'array'         => [
			'udp' => __('UDP'),
			'tcp' => __('TCP'),
			'tls' => __('TLS')
		]
	],
	'audit_syslog_format' => [
		'friendly_name' => __('Syslog Payload Format'),
		'description'   => __('All formats use an RFC 5424 header. Select RFC 5424 structured data, CEF, or compact JSON for the message.'),
		'method'        => 'drop_array',
		'default'       => 'json',
		'array'         => [
			'rfc5424' => __('RFC 5424'),
			'cef'     => __('CEF'),
			'json'    => __('JSON')
		]
	],
	'audit_syslog_facility' => [
		'friendly_name' => __('Syslog Facility'),
		'description'   => __('Select the facility used to calculate the RFC 5424 priority.'),
		'method'        => 'drop_array',
		'default'       => 'local0',
		'array'         => $audit_syslog_facilities
	],
	'audit_syslog_application' => [
		'friendly_name' => __('Syslog Application Name'),
		'description'   => __('RFC 5424 APP-NAME. Printable non-space ASCII, up to 48 characters.'),
		'method'        => 'textbox',
		'default'       => 'cacti-audit',
		'max_length'    => '48',
		'size'          => '30'
	],
	'audit_syslog_node_id' => [
		'friendly_name' => __('Audit Node Identity'),
		'description'   => __('Stable RFC 5424 hostname identity for this Cacti node. Do not use a value that changes on restart.'),
		'method'        => 'textbox',
		'default'       => php_uname('n'),
		'max_length'    => '255',
		'size'          => '60'
	],
	'audit_syslog_timeout' => [
		'friendly_name' => __('Connection and Write Timeout'),
		'description'   => __('Timeout in seconds, from 1 through 30.'),
		'method'        => 'textbox',
		'default'       => '5',
		'max_length'    => '2',
		'size'          => '8'
	],
	'audit_syslog_udp_max_size' => [
		'friendly_name' => __('Maximum UDP Record Size'),
		'description'   => __('Records larger than this byte limit are dead-lettered and are never truncated or split. TCP or TLS is recommended for large events.'),
		'method'        => 'textbox',
		'default'       => '8192',
		'max_length'    => '5',
		'size'          => '10'
	],
	'audit_syslog_tls_header' => [
		'friendly_name' => __('Syslog TLS'),
		'method'        => 'spacer'
	],
	'audit_syslog_tls_ca_file' => [
		'friendly_name' => __('TLS CA File'),
		'description'   => __('Optional PEM CA bundle. Peer and hostname verification are always enabled.'),
		'method'        => 'filepath',
		'default'       => '',
		'max_length'    => '255'
	],
	'audit_syslog_tls_client_cert' => [
		'friendly_name' => __('TLS Client Certificate'),
		'description'   => __('Optional PEM client certificate. A client key must also be configured.'),
		'method'        => 'filepath',
		'default'       => '',
		'max_length'    => '255'
	],
	'audit_syslog_tls_client_key' => [
		'friendly_name' => __('TLS Client Private Key'),
		'description'   => __('Optional readable PEM private-key path. The key contents are never stored in audit events.'),
		'method'        => 'filepath',
		'default'       => '',
		'max_length'    => '255'
	],
	'audit_syslog_delivery_header' => [
		'friendly_name' => __('Syslog Delivery Queue'),
		'method'        => 'spacer'
	],
	'audit_syslog_retry_base' => [
		'friendly_name' => __('Retry Base Delay'),
		'description'   => __('Initial retry delay in seconds, from 1 through 3600.'),
		'method'        => 'textbox',
		'default'       => '30',
		'max_length'    => '4',
		'size'          => '8'
	],
	'audit_syslog_retry_max' => [
		'friendly_name' => __('Maximum Retry Delay'),
		'description'   => __('Maximum retry delay in seconds, from the base delay through 86400.'),
		'method'        => 'textbox',
		'default'       => '3600',
		'max_length'    => '5',
		'size'          => '8'
	],
	'audit_syslog_max_attempts' => [
		'friendly_name' => __('Maximum Delivery Attempts'),
		'description'   => __('Move a record to dead-letter after this many attempts, from 1 through 100.'),
		'method'        => 'textbox',
		'default'       => '10',
		'max_length'    => '3',
		'size'          => '8'
	],
	'audit_syslog_batch_size' => [
		'friendly_name' => __('Poller Batch Size'),
		'description'   => __('Maximum due records processed per poller cycle, from 1 through 1000.'),
		'method'        => 'textbox',
		'default'       => '100',
		'max_length'    => '4',
		'size'          => '8'
	],
	'audit_syslog_pending_age_warning' => [
		'friendly_name' => __('Pending Age Warning'),
		'description'   => __('Show an unhealthy warning when the oldest queued record reaches this age in seconds.'),
		'method'        => 'textbox',
		'default'       => '900',
		'max_length'    => '6',
		'size'          => '10'
	],
	'audit_syslog_dead_letter_warning' => [
		'friendly_name' => __('Dead-letter Warning Count'),
		'description'   => __('Show an unhealthy warning when this many records are dead-lettered.'),
		'method'        => 'textbox',
		'default'       => '1',
		'max_length'    => '7',
		'size'          => '10'
	]
];

$settings_user = [
	'general' => [
		'selected_theme' => [
			'friendly_name' => __('Theme'),
			'description'   => __('Please select one of the available Themes to skin your Cacti with.'),
			'method'        => 'drop_array',
			'default'       => read_config_option('selected_theme'),
			'array'         => $themes
		],
		'graph_actions_display' => [
			'friendly_name' => __('Graph Actions'),
			'description'   => __('Show graph actions in a collapsed menu or as always-visible icons beside each graph.'),
			'method'        => 'drop_array',
			'default'       => 'menu',
			'array'         => [
				'menu'  => __('Collapsed Menu'),
				'icons' => __('Always-visible Icons')
			]
		],
		'default_view_mode' => [
			'friendly_name' => __('Default View Mode'),
			'description'   => __('Which Graph mode you want displayed by default when you first visit the Graphs page?'),
			'method'        => 'drop_array',
			'array'         => $graph_views,
			'default'       => '1'
		],
		'page_filter_format' => [
			'friendly_name' => __('Page Filter Format'),
			'description'   => __('How table filters are presented. Modern collapses the filter into a Layouts selector with an Edit dialog that holds the filter fields; Legacy shows only the classic inline filter. The Layouts selector is available in Modern only.'),
			'method'        => 'drop_array',
			'default'       => 'modern',
			'array'         => [
				'modern' => __('Modern'),
				'legacy' => __('Legacy')
			]
		],
		'client_timezone_support' => [
			'friendly_name' => __('TimeZone Support'),
			'description'   => __('How would you like Cacti to present dates?  This setting will also change the way that Cacti Graphs dates are represented.'),
			'method'        => 'drop_array',
			'array'         => [
				'0' => __('Cacti Server Timezone'),
				'1' => __('My Browsers Timezone')
			],
			'default' => '0'
		],
		'user_language' => [
			'friendly_name' => __('User Language'),
			'description'   => __('Defines the preferred GUI language.'),
			'method'        => 'drop_language',
			'default'       => get_new_user_default_language(),
			'array'         => get_installed_locales()
		],
		'show_graph_title' => [
			'friendly_name' => __('Show Graph Title'),
			'description'   => __('Display the graph title on the page so that it may be searched using the browser.'),
			'method'        => 'checkbox',
			'default'       => ''
		],
		'show_business_hours' => [
			'friendly_name' => __('Show Business Hours'),
			'description'   => __('Show business hours on the Graphs by default.'),
			'method'        => 'checkbox',
			'default'       => ''
		],
		'hide_disabled' => [
			'friendly_name' => __('Hide Disabled'),
			'description'   => __('Hides Disabled Devices and Graphs when viewing outside of Console tab.'),
			'method'        => 'checkbox',
			'default'       => 'on'
		],
		'show_aggregates' => [
			'friendly_name' => __('Show Device Aggregates'),
			'description'   => __('If a Device Data Source is included in an Aggregate Graph, show that Graph along with other Device Graphs'),
			'method'        => 'checkbox',
			'default'       => 'on'
		],
		'enable_hscroll' => [
			'friendly_name' => __('Enable Horizontal Scrolling'),
			'description'   => __('Enable Horizontal Scrolling of Tables, Disabling Responsive Column Visibility.'),
			'method'        => 'checkbox',
			'default'       => ''
		],
		'default_date_format' => [
			'friendly_name' => __('Date Display Format'),
			'description'   => __('The date format to use in Cacti.'),
			'method'        => 'drop_array',
			'array'         => $dateformats,
			'default'       => read_config_option('default_date_format')
		],
		'default_datechar' => [
			'friendly_name' => __('Date Separator'),
			'description'   => __('The date separator to be used in Cacti.'),
			'method'        => 'drop_array',
			'array'         => $datechar,
			'default'       => read_config_option('default_datechar')
		],
		'page_refresh' => [
			'friendly_name' => __('Page Refresh'),
			'description'   => __('The number of seconds between automatic page refreshes.'),
			'method'        => 'drop_array',
			'default'       => '300',
			'array'         => [
				'15'  => __('%d Seconds', 15),
				'20'  => __('%d Seconds', 20),
				'30'  => __('%d Seconds', 30),
				'60'  => __('1 Minute'),
				'300' => __('%d Minutes', 5)
			]
		],
		'preview_graphs_per_page' => [
			'friendly_name' => __('Preview Graphs Per Page'),
			'description'   => __('The number of graphs to display on one page in preview mode.'),
			'method'        => 'drop_array',
			'default'       => '20',
			'array'         => $graphs_per_page
		]
	],
	'timespan' => [
		'default_rra_id' => [
			'friendly_name' => __('Default Time Range'),
			'description'   => __('The default RRA to use in rare occasions.'),
			'method'        => 'drop_sql',
			'sql'           => 'SELECT id, name FROM data_source_profiles_rra ORDER BY steps',
			'default'       => '1',
			'constraints'   => [
				fn (): Assert\Regex => new Assert\Regex(pattern: '/^\d+$/', message: __('must be a positive integer id.')),
				fn (): Assert\Positive => new Assert\Positive(message: __('must be a positive number.')),
			],
		],
		'default_timespan' => [
			'friendly_name' => __('Default Timespan'),
			'description'   => __('The default Timespan displayed when viewing Graphs and other time specific data.'),
			'method'        => 'drop_array',
			'array'         => $graph_timespans,
			'default'       => GT_LAST_DAY
		],
		'default_timeshift' => [
			'friendly_name' => __('Default Timeshift'),
			'description'   => __('The default Timeshift displayed when viewing Graphs and other time specific data.'),
			'method'        => 'drop_array',
			'array'         => $graph_timeshifts,
			'default'       => GTS_1_DAY
		],
		'allow_graph_dates_in_future' => [
			'friendly_name' => __('Allow Graph to extend to Future'),
			'description'   => __('When displaying Graphs, allow Graph Dates to extend \'to future\''),
			'method'        => 'checkbox',
			'default'       => 'on'
		],
		'first_weekdayid' => [
			'friendly_name' => __('First Day of the Week'),
			'description'   => __('The first Day of the Week for weekly Graph Displays'),
			'method'        => 'drop_array',
			'array'         => $graph_weekdays,
			'default'       => WD_MONDAY
		],
		'day_shift_start' => [
			'friendly_name' => __('Start of Daily Shift'),
			'description'   => __('Start Time of the Daily Shift.'),
			'method'        => 'textbox',
			'value_type'    => 'time',
			'default'       => '07:00',
			'max_length'    => '5',
			'size'          => '7'
		],
		'day_shift_end' => [
			'friendly_name' => __('End of Daily Shift'),
			'description'   => __('End Time of the Daily Shift.'),
			'method'        => 'textbox',
			'value_type'    => 'time',
			'default'       => '18:00',
			'max_length'    => '5',
			'size'          => '7'
		]
	],
	'thumbnail' => [
		'thumbnail_sections' => [
			'friendly_name' => __('Thumbnail Sections'),
			'description'   => __('Which portions of Cacti display Thumbnails by default.'),
			'method'        => 'checkbox_group',
			'items'         => [
				'thumbnail_section_preview' => [
					'friendly_name' => __('Preview Mode'),
					'default'       => 'on'
				],
				'thumbnail_section_tree' => [
					'friendly_name' => __('Tree View'),
					'default'       => ''
				]
			]
		],
		'num_columns' => [
			'friendly_name' => __('Preview Thumbnail Columns'),
			'description'   => __('The number of columns to use when displaying Thumbnail graphs in Preview mode.'),
			'method'        => 'drop_array',
			'default'       => '2',
			'array'         => [
				'1' => __('1 Column'),
				'2' => __('%d Columns', 2),
				'3' => __('%d Columns', 3),
				'4' => __('%d Columns', 4),
				'5' => __('%d Columns', 5),
				'6' => __('%d Columns', 6)
			]
		],
		'num_columns_tree' => [
			'friendly_name' => __('Tree View Thumbnail Columns'),
			'description'   => __('The number of columns to use when displaying Thumbnail graphs in Tree mode.'),
			'method'        => 'drop_array',
			'default'       => '2',
			'array'         => [
				'1' => __('1 Column'),
				'2' => __('%d Columns', 2),
				'3' => __('%d Columns', 3),
				'4' => __('%d Columns', 4),
				'5' => __('%d Columns', 5),
				'6' => __('%d Columns', 6)
			]
		],
		'default_height' => [
			'friendly_name' => __('Thumbnail Height'),
			'description'   => __('The height of Thumbnail graphs in pixels.'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 10000,
			'default'       => '100',
			'max_length'    => '10',
			'size'          => '7'
		],
		'default_width' => [
			'friendly_name' => __('Thumbnail Width'),
			'description'   => __('The width of Thumbnail graphs in pixels.'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 10000,
			'default'       => '300',
			'max_length'    => '10',
			'size'          => '7'
		]
	],
	'tree' => [
		'default_tree_id' => [
			'friendly_name' => __('Default Tree'),
			'description'   => __('The default graph tree to use when displaying graphs in tree mode.'),
			'method'        => 'drop_sql',
			'sql'           => 'SELECT id,name FROM graph_tree ORDER BY name',
			'default'       => '0'
		],
		'treeview_graphs_per_page' => [
			'friendly_name' => __('Graphs Per Page'),
			'description'   => __('The number of graphs to display on one page in preview mode.'),
			'method'        => 'drop_array',
			'default'       => '10',
			'array'         => $graphs_per_page
		],
		'expand_hosts' => [
			'friendly_name' => __('Expand Devices'),
			'description'   => __('Choose whether to expand the Graph Templates and Data Queries used by a Device on Tree.'),
			'method'        => 'checkbox',
			'default'       => ''
		],
		'tree_history' => [
			'friendly_name' => __('Tree History'),
			'description'   => __('If enabled, Cacti will remember your Tree History between logins and when you return to the Graphs page.'),
			'method'        => 'checkbox',
			'default'       => 'on'
		],
		'min_tree_width' => [
			'friendly_name' => __('Minimum Tree Width'),
			'description'   => __('The Minimum width of the Tree to contract to.'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 10000,
			'default'       => read_config_option('min_tree_width'),
			'max_length'    => '5',
			'size'          => '7'
		],
		'max_tree_width' => [
			'friendly_name' => __('Maximum Tree Width'),
			'description'   => __('The Maximum width of the Tree to expand to, after which time, Tree branches will scroll on the page.'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 10000,
			'default'       => read_config_option('max_tree_width'),
			'max_length'    => '5',
			'size'          => '7'
		]
	],
	'fonts' => [
		'custom_fonts' => [
			'friendly_name' => __('Use Custom Fonts'),
			'description'   => __('Choose whether to use your own custom fonts and font sizes or utilize the system defaults.'),
			'method'        => 'checkbox',
			'on_change'     => 'graphSettings()',
			'default'       => ''
		],
		'title_size' => [
			'friendly_name' => __('Title Font Size'),
			'description'   => __('The size of the font used for Graph Titles'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 100,
			'default'       => '12',
			'max_length'    => '10'
		],
		'title_font' => [
			'friendly_name' => __('Title Font File'),
			'description'   => __('The font file to use for Graph Titles'),
			'method'        => 'font',
			'max_length'    => '100'
		],
		'legend_size' => [
			'friendly_name' => __('Legend Font Size'),
			'description'   => __('The size of the font used for Graph Legend items'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 100,
			'default'       => '10',
			'max_length'    => '10'
		],
		'legend_font' => [
			'friendly_name' => __('Legend Font File'),
			'description'   => __('The font file to be used for Graph Legend items'),
			'method'        => 'font',
			'max_length'    => '100'
		],
		'axis_size' => [
			'friendly_name' => __('Axis Font Size'),
			'description'   => __('The size of the font used for Graph Axis'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 100,
			'default'       => '8',
			'max_length'    => '10'
		],
		'axis_font' => [
			'friendly_name' => __('Axis Font File'),
			'description'   => __('The font file to be used for Graph Axis items'),
			'method'        => 'font',
			'max_length'    => '100'
		],
		'unit_size' => [
			'friendly_name' => __('Unit Font Size'),
			'description'   => __('The size of the font used for Graph Units'),
			'method'        => 'textbox',
			'value_type'    => 'positive_int',
			'min'           => 1,
			'max'           => 100,
			'default'       => '8',
			'max_length'    => '10'
		],
		'unit_font' => [
			'friendly_name' => __('Unit Font File'),
			'description'   => __('The font file to be used for Graph Unit items'),
			'method'        => 'font',
			'max_length'    => '100'
		]
	]
];

if (CACTI_SERVER_OS == 'win32') {
	unset($settings['mail']['settings_sendmail_header']);
	unset($settings['mail']['settings_sendmail_path']);
}

if (!$config['is_web'] || is_realm_allowed(25)) {
	$settings_user['general']['realtime_mode'] = [
		'friendly_name' => __('Realtime View Mode'),
		'description'   => __('How do you wish to view Realtime Graphs?'),
		'method'        => 'drop_array',
		'array'         => [
			'1' => __('Inline'),
			'2' => __('New Window')
		],
		'default' => '1'
	];
}

if (!$config['is_web'] || is_realm_allowed(8)) {
	if (read_config_option('auth_method') != 2 && !(read_config_option('auth_cache_enabled') == 'on' && isset($_SESSION['cacti_remembers']) && $_SESSION['cacti_remembers'] == true)) {
		if (ini_get('session.gc_maxlifetime') > '2147483') {
			$max_life = '2147483';
		} else {
			$max_life = ini_get('session.gc_maxlifetime');
		}

		$auto_array = [
			'-1'      => __('System Setting'),
			'900'     => __('%d Minutes', 15),
			'1200'    => __('%d Minutes', 20),
			'1800'    => __('%d Minutes', 30),
			'3600'    => __('1 Hour'),
			'21600'   => __('%d Hours', 6),
			'43200'   => __('%d Hours', 12),
			'86400'   => __('1 Day'),
			'604800'  => __('1 Week'),
			'1209600' => __('%d Weeks', 2),
			'1814400' => __('%d Weeks', 3),
			'2147483' => __('%d Weeks', 4)
		];

		foreach ($auto_array as $key => $value) {
			if ($key > $max_life) {
				unset($auto_array[$key]);
			}
		}

		$settings_user['general']['user_auto_logout_time'] = [
			'friendly_name' => __('Auto Log Out Time'),
			'description'   => __('For users with Console access only, how long this user can stay logged in before being automatically logged out.  Note that if you have not been active in more than an hour, you may have to refresh your browser.  Also note that this setting has no affect when Authentication Cookies are enabled.'),
			'method'        => 'drop_array',
			'default'       => $max_life,
			'array'         => $auto_array
		];
	}
}

api_plugin_hook('config_settings');
