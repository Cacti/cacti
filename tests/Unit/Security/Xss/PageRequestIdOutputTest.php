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

/*
 * Request ids that get_filter_request_var() validated earlier are printed into
 * hidden inputs, links and inline scripts. Each print site casts the id to an
 * integer, so a missing id prints 0 rather than an empty script value and every
 * output is safe on its own.
 *
 * The page scripts need a session, a database and the page shell to render, so
 * this checks the checked-in sources for the cast at each site. The edit forms
 * of the user and user group permission tabs, whose ids and tabs are validated
 * before use, are left as they were.
 */

$sites = [
	'automation_snmp.php' => ['item_id: <?php print (int) get_request_var(\'item_id\');?>', 'id: <?php print (int) get_request_var(\'id\');?>', 'header=false&id=<?php print (int) get_request_var(\'id\');?>'],
	'data_input.php' => ['data_input_id: <?php print (int) get_request_var(\'data_input_id\');?>', 'id: <?php print (int) get_request_var(\'id\');?>', 'header=false&id=<?php print (int) get_request_var(\'data_input_id\');?>'],
	'data_queries.php' => ['id=\'snmp_query_graph_id\' value=\'<?php print (int) get_request_var(\'id\');?>\''],
	'data_source_profiles.php' => ['id=\'rra_id\' value=\'<?php print (int) get_request_var(\'id\');?>\'', 'var profile_id=<?php print (int) get_request_var(\'profile_id\');?>;', 'var profile_id=<?php print (int) get_request_var(\'id\');?>;'],
	'data_sources.php' => ['== (int) get_request_var(\'view_rrd\')', 'action=ds_edit&id=\' . (int) get_request_var(\'id\') . \'&view_rrd=\'', '&local_data_id=\' . (int) get_request_var(\'id\')'],
	'data_templates.php' => ['== (int) get_request_var(\'view_rrd\')', 'action=template_edit&id=\' . (int) get_request_var(\'id\') . \'&view_rrd=\'', '&data_template_id=\' . (int) get_request_var(\'id\')'],
	'graph_realtime.php' => ['name=\'local_graph_id\' value=\'<?php echo (int) get_request_var(\'local_graph_id\'); ?>\''],
	'graph_templates.php' => ['\'&graph_template_id=\' . (int) get_request_var(\'id\'));?>\'><?php print html_escape($item[\'name\'])'],
	'host_templates.php' => ['host_template_id: <?php print (int) get_request_var(\'host_template_id\');?>', 'id: <?php print (int) get_request_var(\'id\');?>', 'item_remove_gt_confirm&id=\' . $item[\'id\'] . \'&host_template_id=\' . (int) get_request_var(\'id\')', 'item_remove_dq_confirm&id=\' . $item[\'id\'] . \'&host_template_id=\' . (int) get_request_var(\'id\')'],
	'managers.php' => ['\'managers.php?action=edit&id=\' . (int) get_request_var(\'id\')', 'name=\'id\' value=\'<?php print (int) get_filter_request_var(\'id\'); ?>\''],
	'tree.php' => ['\'key\': \'tree_<?php print (int) get_request_var(\'id\');?>\''],
	'user_admin.php' => ['name=\'id\' value=\'<?php print (int) get_request_var(\'id\');?>\'', '\'user_admin.php?action=user_edit&id=\' . (int) get_request_var(\'id\')'],
	'user_group_admin.php' => ['name=\'id\' value=\'<?php print (int) get_request_var(\'id\');?>\'', '\'user_group_admin.php?action=edit&id=\' . (int) get_request_var(\'id\')'],
];

test('request ids printed by page scripts are cast to int', function (string $page, array $needles) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/' . $page);

	foreach ($needles as $needle) {
		expect($source)->toContain($needle);
	}
})->with(array_map(null, array_keys($sites), array_values($sites)));
