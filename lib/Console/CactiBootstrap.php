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

declare(strict_types = 1);

namespace Cacti\Console;

/**
 * Loads include/cli_check.php from inside a Command::handle() method while
 * keeping Cacti's configuration and database connection variables in global scope.
 */
final class CactiBootstrap {
	public static function bootCli(string $root): void {
		if (defined('CACTI_PATH_LIBRARY')) {
			return;
		}

		global $database_type, $database_default, $database_hostname, $database_username,
		$database_password, $database_port, $database_retries, $database_ssl,
		$database_ssl_key, $database_ssl_cert, $database_ssl_ca, $database_ssl_capath,
		$database_ssl_verify_server_cert, $database_persist,
		$rdatabase_type, $rdatabase_default, $rdatabase_hostname, $rdatabase_username,
		$rdatabase_password, $rdatabase_port, $rdatabase_retries, $rdatabase_ssl,
		$rdatabase_ssl_key, $rdatabase_ssl_cert, $rdatabase_ssl_ca, $rdatabase_ssl_capath,
		$rdatabase_ssl_verify_server_cert, $rdatabase_persist,
		$poller_id, $url_path, $cacti_session_name, $cacti_db_session,
		$config, $cnn_id, $local_db_cnn_id, $remote_db_cnn_id, $cacti_version;

		// cli_check.php normally runs at file scope. Bind the lookup tables here
		// before global_settings.php and global_form.php read them as globals.
		global $settings, $settings_user, $heartbeats, $device_classes, $reindex_types, $snmp_auth_protocols,
		$snmp_priv_protocols, $snmp_security_levels, $snmp_versions, $ping_methods,
		$availability_options, $device_threads, $data_source_types, $graph_item_types,
		$cacti_version_codes, $database_statuses, $plugins_integrated, $rrdtool_versions,
		$fields_snmp_item_with_retry, $fields_host_edit, $fields_host_template_edit,
		$hash_type_codes, $hash_type_names, $struct_graph, $struct_graph_item,
		$struct_data_source, $struct_data_source_item, $fields_graph_template_input_edit,
		$fields_data_query_edit, $fields_data_query_item_edit, $fields_grprint_presets_edit,
		$fields_profile_edit, $fields_profile_rra_edit, $fields_cdef_edit,
		$fields_data_input_edit, $fields_data_input_field_edit, $fields_data_input_field_edit_1;

		// Tables that global_settings.php and global_form.php re-declare with `global`; without
		// them here that statement rebinds the value global_arrays.php just set to null.
		global $agg_graph_types, $agg_order_types, $agg_totals, $agg_totals_type, $aggregation_levels,
		$attach_types, $attachment_sizes, $auth_methods, $auth_realms, $automation_log_levels,
		$automation_oper, $automation_tree_item_types, $boost_max_memory, $boost_max_rows_per_select,
		$boost_max_runtime, $boost_refresh_interval, $consolidation_functions, $copyrights, $cron_intervals,
		$daily_timespans, $datechar, $dateformats, $dsstats_hourly_avg, $dsstats_max_memory,
		$dsstats_refresh_interval, $graph_color_alpha, $graph_template_classes, $graph_timeshifts,
		$graph_timespans, $graph_views, $graph_weekdays, $graphs_per_page, $host_group_types, $i18n_modes,
		$i18n_supported_languages, $image_types, $input_types_script, $item_rows, $log_tail_lines,
		$logfile_actions, $logfile_expansion, $logfile_options, $logfile_validation, $logfile_verbosity,
		$logrotate_frequency, $monthly_timespans, $page_refresh_interval, $poller_intervals, $poller_options,
		$poller_sync_intervals, $realtime_refresh, $realtime_window, $rrd_axis_formatters,
		$rrd_legend_direction, $rrd_legend_position, $rrd_textalign, $rrdcheck_intervals,
		$sampling_intervals, $themes, $timespans, $tree_sort_types, $user_auth_realm_filenames,
		$weekly_timespans, $yearly_timespans;

		// Everything else the includes assign at file scope. A function they call while loading,
		// such as a plugin's config_arrays hook, writes the real global; an unbound name here
		// would be a separate local, and the two halves would never meet.
		global $action, $admin_account, $alignment, $allowed_proxy_headers, $alternates,
		$auth_basic_allow_php_auth_user, $auto_array, $automation_frequencies, $automation_op_array,
		$automation_tree_header_types, $bad, $bad_actions, $banned_snmp_strings, $boost_records,
		$boost_utilities_interval, $cacti_cookie_domain, $cacti_country, $cacti_locale, $cacti_textdomains,
		$cacti_version_file, $catalogue, $cdef_functions, $cdef_item_types, $cdef_operators, $colors, $consoles,
		$constant_name, $custom_data_source_types, $custom_vdef_data_source_types, $days_from_time_settings,
		$db_missing_vars, $db_var_default, $db_var_defaults, $db_var_full, $db_var_name, $db_var_prefix,
		$db_var_prefixes, $def_profile, $default_limit, $default_time, $dejavu_paths, $device_change_fields, $dir,
		$disable_log_rotation, $domain, $e, $entry, $execution_time, $export_types,
		$fields_automation_graph_rule_item_edit, $fields_automation_graph_rules_edit1,
		$fields_automation_graph_rules_edit2, $fields_automation_graph_rules_edit3,
		$fields_automation_match_rule_item_edit, $fields_automation_tree_rule_item_edit,
		$fields_automation_tree_rules_edit1, $fields_automation_tree_rules_edit2,
		$fields_automation_tree_rules_edit3, $fields_color_edit, $fields_color_template_template_edit,
		$fields_data_input_field_edit_2, $fields_data_template_template_edit,
		$fields_graph_template_template_edit, $fields_manager_edit, $fields_snmp_item,
		$fields_snmp_item_with_oids, $fields_template_import, $fields_tree_edit, $fields_user_edit, $file,
		$filename, $graph_sources, $graph_timeshifts_vals, $hash_system_data_inputs, $host_struc, $https_host,
		$i18n, $i18n_force_language, $i18n_handler, $i18n_languages, $i18n_log, $i18n_months, $i18n_months_short,
		$i18n_provider, $i18n_text_log, $i18n_themes, $i18n_weekdays, $i18n_weekdays_short, $il, $index, $input,
		$input_types, $input_whitelist, $is_request_ajax, $is_test_bootstrap, $item_types, $key, $lang2locale,
		$lang_names, $lang_parts, $ldap_encryption, $ldap_modes, $ldap_tls_cert_req, $ldap_versions, $level, $li,
		$location, $log_filename, $logfiles, $logplugins, $lu, $mail_methods, $max_life, $max_size, $memory_limit,
		$menu, $menu_glyphs, $menuname, $message, $messages, $navigation, $no_http_header_files, $no_http_headers,
		$no_session_write, $not_unset, $options, $package_keys_path, $page, $path2calendar, $path2catalogue,
		$path2colorpicker, $path2ms, $path2msfilter, $path2timepicker, $path_csrf_secret, $path_name, $paths,
		$php_path, $php_snmp_support, $phperrors, $plugin, $plugin_hooks, $plugins, $poller_log_level,
		$previous_mode, $providerFile, $providerFull, $providerPath, $provider_types, $proxy_headers, $ps,
		$realm_files, $realtime_default_size, $realtime_sizes, $registered_cacti_names, $reindex_types_tips,
		$reload, $remote_agent_whitelist, $report_script_src, $report_uri, $reports_actions, $reports_interval,
		$resource_path, $row, $rra_path, $rrd_font_render_modes, $rrd_graph_render_modes, $sched_types,
		$script_src, $scripts_path, $snmp_query_field_actions, $snmpagent_event_severity, $sp, $string,
		$struct_aggregate, $struct_aggregate_graph, $struct_aggregate_template, $struct_color_template,
		$struct_color_template_item, $tabs, $tabs_graphs, $timezone, $tree_item_types, $trusted_proxies, $ul,
		$user_auth_realms, $user_auth_roles, $user_locale, $val, $valid_host_fields, $value, $var,
		$vdef_functions, $vdef_item_types, $vendor_autoload;

		require $root . '/include/cli_check.php';
	}
}
