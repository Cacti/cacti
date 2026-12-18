<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Bulk-action handlers that must refuse a GET or tokenless POST once
 * selected_items is present. Each entry names the handler, the action the
 * driver sends and the recorded change that proves the action ran.
 */

$item = serialize(['900']);

return [
	'aggregate_graphs'       => ['file' => 'aggregate_graphs.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'api_aggregate_remove_multi'],
	'aggregate_templates'    => ['file' => 'aggregate_templates.php', 'handler' => 'aggregate_form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'automation_devices'     => ['file' => 'automation_devices.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '2', 'selected_items' => $item], 'change' => 'db_execute_prepared'],
	'automation_graph_rules' => ['file' => 'automation_graph_rules.php', 'handler' => 'automation_graph_rules_form_actions', 'request' => ['drp_action' => '99', 'selected_items' => $item], 'change' => 'db_execute'],
	'automation_networks'    => ['file' => 'automation_networks.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'api_networks_remove'],
	'automation_snmp'        => ['file' => 'automation_snmp.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute_prepared'],
	'automation_templates'   => ['file' => 'automation_templates.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'automation_tree_rules'  => ['file' => 'automation_tree_rules.php', 'handler' => 'automation_tree_rules_form_actions', 'request' => ['drp_action' => '99', 'selected_items' => $item], 'change' => 'db_execute'],
	'cdef'                   => ['file' => 'cdef.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute_prepared'],
	'color'                  => ['file' => 'color.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'color_templates'        => ['file' => 'color_templates.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'data_input'             => ['file' => 'data_input.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'api_data_input_remove'],
	'data_queries'           => ['file' => 'data_queries.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'data_query_remove'],
	'data_source_profiles'   => ['file' => 'data_source_profiles.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'data_sources'           => ['file' => 'data_sources.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '3', 'selected_items' => $item], 'change' => 'api_data_source_enable'],
	'data_templates'         => ['file' => 'data_templates.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'gprint_presets'         => ['file' => 'gprint_presets.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'GprintPresetService::delete'],
	'graph_templates'        => ['file' => 'graph_templates.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'graphs'                 => ['file' => 'graphs.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'delete_type' => '1', 'selected_items' => $item], 'change' => 'api_delete_graphs'],
	'host'                   => ['file' => 'host.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '3', 'selected_items' => $item], 'change' => 'api_device_disable_devices'],
	'host_templates'         => ['file' => 'host_templates.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'action_type' => 'templates', 'selected_items' => $item], 'change' => 'db_execute'],
	'layouts'                => ['file' => 'layouts.php', 'handler' => 'layouts_form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'filter_layouts_delete', 'actions' => [1 => 'Delete']],
	'links'                  => ['file' => 'links.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '2', 'selected_items' => $item], 'change' => 'db_execute_prepared'],
	'login_providers'        => ['file' => 'login_providers.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '2', 'selected_items' => $item], 'change' => 'AbstractLoginProvider::disableById'],
	'managers'               => ['file' => 'managers.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '2', 'action_receivers' => '1', 'selected_items' => '1', 'selected_graphs_array' => $item], 'change' => 'db_execute_prepared'],
	'package_keys'           => ['file' => 'package_keys.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => '[900]'], 'change' => 'package_key_remove'],
	'package_repos'          => ['file' => 'package_repos.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '2', 'selected_items' => '[900]'], 'change' => 'repo_disable'],
	'pollers'                => ['file' => 'pollers.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
	'reports'                => ['file' => 'lib/html_reports.php', 'handler' => 'reports_form_actions', 'request' => ['drp_action' => '99', 'selected_items' => serialize(['reports_900'])], 'change' => 'db_execute_prepared'],
	'sites'                  => ['file' => 'sites.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'SiteService::delete'],
	'user_admin'             => ['file' => 'user_admin.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '4', 'selected_items' => $item], 'change' => 'user_disable'],
	'user_group_admin'       => ['file' => 'user_group_admin.php', 'handler' => 'form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'user_group_remove'],
	'vdef'                   => ['file' => 'vdef.php', 'handler' => 'vdef_form_actions', 'request' => ['drp_action' => '1', 'selected_items' => $item], 'change' => 'db_execute'],
];
