<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The pages whose bulk-action dialogs offer a Duplicate name or title format,
 * the handler that builds those dialogs, and the table whose name column
 * receives the duplicate.
 */

return [
	'automation_graph_rules' => ['file' => 'automation_graph_rules.php', 'handler' => 'automation_graph_rules_form_actions', 'table' => 'automation_graph_rules'],
	'automation_snmp'        => ['file' => 'automation_snmp.php', 'handler' => 'form_actions', 'table' => 'automation_snmp'],
	'automation_tree_rules'  => ['file' => 'automation_tree_rules.php', 'handler' => 'automation_tree_rules_form_actions', 'table' => 'automation_tree_rules'],
	'cdef'                   => ['file' => 'cdef.php', 'handler' => 'form_actions', 'table' => 'cdef'],
	'color_templates'        => ['file' => 'color_templates.php', 'handler' => 'form_actions', 'table' => 'color_templates'],
	'data_input'             => ['file' => 'data_input.php', 'handler' => 'form_actions', 'table' => 'data_input'],
	'data_queries'           => ['file' => 'data_queries.php', 'handler' => 'form_actions', 'table' => 'snmp_query'],
	'data_source_profiles'   => ['file' => 'data_source_profiles.php', 'handler' => 'form_actions', 'table' => 'data_source_profiles'],
	'data_templates'         => ['file' => 'data_templates.php', 'handler' => 'form_actions', 'table' => 'data_template'],
	'graph_templates'        => ['file' => 'graph_templates.php', 'handler' => 'form_actions', 'table' => 'graph_templates'],
	'host_templates'         => ['file' => 'host_templates.php', 'handler' => 'form_actions', 'table' => 'host_template'],
	'reports'                => ['file' => 'lib/html_reports.php', 'handler' => 'reports_form_actions', 'table' => 'reports'],
	'sites'                  => ['file' => 'sites.php', 'handler' => 'form_actions', 'table' => 'sites'],
	'vdef'                   => ['file' => 'vdef.php', 'handler' => 'vdef_form_actions', 'table' => 'vdef'],
];
