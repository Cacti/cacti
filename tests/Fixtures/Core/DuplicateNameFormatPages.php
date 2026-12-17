<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The pages whose bulk-action dialogs offer a Duplicate name or title format,
 * and the handler that builds those dialogs.
 */

return [
	'automation_graph_rules' => ['file' => 'automation_graph_rules.php', 'handler' => 'automation_graph_rules_form_actions'],
	'automation_snmp'        => ['file' => 'automation_snmp.php', 'handler' => 'form_actions'],
	'automation_tree_rules'  => ['file' => 'automation_tree_rules.php', 'handler' => 'automation_tree_rules_form_actions'],
	'cdef'                   => ['file' => 'cdef.php', 'handler' => 'form_actions'],
	'color_templates'        => ['file' => 'color_templates.php', 'handler' => 'form_actions'],
	'data_input'             => ['file' => 'data_input.php', 'handler' => 'form_actions'],
	'data_queries'           => ['file' => 'data_queries.php', 'handler' => 'form_actions'],
	'data_source_profiles'   => ['file' => 'data_source_profiles.php', 'handler' => 'form_actions'],
	'data_templates'         => ['file' => 'data_templates.php', 'handler' => 'form_actions'],
	'graph_templates'        => ['file' => 'graph_templates.php', 'handler' => 'form_actions'],
	'host_templates'         => ['file' => 'host_templates.php', 'handler' => 'form_actions'],
	'reports'                => ['file' => 'lib/html_reports.php', 'handler' => 'reports_form_actions'],
	'sites'                  => ['file' => 'sites.php', 'handler' => 'form_actions'],
	'vdef'                   => ['file' => 'vdef.php', 'handler' => 'vdef_form_actions'],
];
