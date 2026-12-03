<?php
// Statement contracts for tests/Unit/Database/BindSqlValuesStatementTest.php.
// file: source file; needles: where each statement starts (text, occurrence);
// locals: the variables it reads; sql: the text it sends; params: the values it binds.
return [
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'$task_items = array_rekey(db_fetch_assoc_prepared(\'SELECT DISTINCT task_item_id',
			],
		],
		'locals' => [
			'local_graph_ids' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT task_item_id FROM graph_templates_item WHERE local_graph_id IN(?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'$graph_templates = db_fetch_assoc_prepared(\'SELECT DISTINCT graph_template_id',
			],
		],
		'locals' => [
			'task_items' => [
				201,
				202,
				203,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT graph_template_id FROM graph_templates_item WHERE task_item_id IN (?,?,?) AND graph_template_id>0',
		'params' => [
			201,
			202,
			203,
		],
	],
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'$graph_list = db_fetch_assoc_prepared("SELECT',
			],
		],
		'locals' => [
			'sql_where' => '',
			'sql_order' => '',
			'sql_limit' => '',
			'aggregate_id' => 301,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gtg.id, gtg.local_graph_id, gtg.height, gtg.width, gtg.title_cache, agi.local_graph_id AS agg_graph_id FROM graph_templates_graph AS gtg INNER JOIN graph_local AS gl ON gtg.local_graph_id=gl.id LEFT JOIN ( SELECT DISTINCT local_graph_id FROM aggregate_graphs_items WHERE aggregate_graph_id = ?) AS agi ON gtg.local_graph_id=agi.local_graph_id',
		'params' => [
			301,
		],
	],
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graphs_items',
			],
		],
		'locals' => [
			'old_graphs' => [
				401,
				402,
				403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graphs_items WHERE local_graph_id IN (?,?,?)',
		'params' => [
			401,
			402,
			403,
		],
	],
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_item',
			],
		],
		'locals' => [
			'old_aggregates' => [
				501,
				502,
				503,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE local_graph_id IN (?,?,?)',
		'params' => [
			501,
			502,
			503,
		],
	],
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_graph',
			],
		],
		'locals' => [
			'old_aggregates' => [
				601,
				602,
				603,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_graph WHERE local_graph_id IN (?,?,?)',
		'params' => [
			601,
			602,
			603,
		],
	],
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graphs',
				1,
			],
		],
		'locals' => [
			'old_aggregates' => [
				701,
				702,
				703,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graphs WHERE local_graph_id IN (?,?,?)',
		'params' => [
			701,
			702,
			703,
		],
	],
	[
		'file' => 'aggregate_graphs.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graphs_items',
				1,
			],
		],
		'locals' => [
			'old_agg_ids' => [
				801,
				802,
				803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graphs_items WHERE aggregate_graph_id IN (?,?,?)',
		'params' => [
			801,
			802,
			803,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graph_templates WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				901,
				902,
				903,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graph_templates WHERE id IN (?,?,?)',
		'params' => [
			901,
			902,
			903,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graph_templates_item WHERE aggregate_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1001,
				1002,
				1003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graph_templates_item WHERE aggregate_template_id IN (?,?,?)',
		'params' => [
			1001,
			1002,
			1003,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1101,
				1102,
				1103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id IN (?,?,?)',
		'params' => [
			1101,
			1102,
			1103,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared("UPDATE aggregate_graphs SET aggregate_template_id=0, template_propogation=\'\' WHERE aggregate_template_id IN (" . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1201,
				1202,
				1203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE aggregate_graphs SET aggregate_template_id=0, template_propogation=\'\' WHERE aggregate_template_id IN (?,?,?)',
		'params' => [
			1201,
			1202,
			1203,
		],
	],
	[
		'file' => 'automation_devices.php',
		'needles' => [
			[
				'$devices = db_fetch_assoc_prepared(\'SELECT id, sysName, sysDescr FROM automation_devices WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($device_array), \'?\')) . \')\', $device_array);',
			],
		],
		'locals' => [
			'device_array' => [
				1301,
				1302,
				1303,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id, sysName, sysDescr FROM automation_devices WHERE id IN (?,?,?)',
		'params' => [
			1301,
			1302,
			1303,
		],
	],
	[
		'file' => 'automation_graph_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_graph_rules WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1401,
				1402,
				1403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_graph_rules WHERE id IN (?,?,?)',
		'params' => [
			1401,
			1402,
			1403,
		],
	],
	[
		'file' => 'automation_graph_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_graph_rule_items WHERE rule_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1501,
				1502,
				1503,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_graph_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			1501,
			1502,
			1503,
		],
	],
	[
		'file' => 'automation_graph_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_match_rule_items WHERE rule_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1601,
				1602,
				1603,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_match_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			1601,
			1602,
			1603,
		],
	],
	[
		'file' => 'automation_snmp.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_snmp WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1701,
				1702,
				1703,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_snmp WHERE id IN (?,?,?)',
		'params' => [
			1701,
			1702,
			1703,
		],
	],
	[
		'file' => 'automation_snmp.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_snmp_items WHERE snmp_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1801,
				1802,
				1803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_snmp_items WHERE snmp_id IN (?,?,?)',
		'params' => [
			1801,
			1802,
			1803,
		],
	],
	[
		'file' => 'automation_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_templates WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				1901,
				1902,
				1903,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_templates WHERE id IN (?,?,?)',
		'params' => [
			1901,
			1902,
			1903,
		],
	],
	[
		'file' => 'automation_tree_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_tree_rules WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				2001,
				2002,
				2003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_tree_rules WHERE id IN (?,?,?)',
		'params' => [
			2001,
			2002,
			2003,
		],
	],
	[
		'file' => 'automation_tree_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_tree_rule_items WHERE rule_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				2101,
				2102,
				2103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_tree_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			2101,
			2102,
			2103,
		],
	],
	[
		'file' => 'automation_tree_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_match_rule_items WHERE rule_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				2201,
				2202,
				2203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_match_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			2201,
			2202,
			2203,
		],
	],
	[
		'file' => 'cli/add_data_query.php',
		'needles' => [
			[
				'$host_name = db_fetch_cell_prepared(\'SELECT hostname FROM host WHERE id = ?\', array($host_id));',
			],
		],
		'locals' => [
			'host_id' => 2301,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT hostname FROM host WHERE id = ?',
		'params' => [
			2301,
		],
	],
	[
		'file' => 'cli/add_data_query.php',
		'needles' => [
			[
				'$data_query_name = db_fetch_cell_prepared(\'SELECT name FROM snmp_query WHERE id = ?\', array($data_query_id));',
			],
		],
		'locals' => [
			'data_query_id' => 2401,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM snmp_query WHERE id = ?',
		'params' => [
			2401,
		],
	],
	[
		'file' => 'cli/add_data_query.php',
		'needles' => [
			[
				'$exists_already = db_fetch_cell_prepared(\'SELECT host_id FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ? AND reindex_method = ?\', array($host_id, $data_query_id, $reindex_method));',
			],
		],
		'locals' => [
			'host_id' => 2501,
			'data_query_id' => 2502,
			'reindex_method' => 2503,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT host_id FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ? AND reindex_method = ?',
		'params' => [
			2501,
			2502,
			2503,
		],
	],
	[
		'file' => 'cli/add_data_query.php',
		'needles' => [
			[
				'db_execute_prepared(\'REPLACE INTO host_snmp_query',
			],
		],
		'locals' => [
			'host_id' => 2601,
			'data_query_id' => 2602,
			'reindex_method' => 2603,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'REPLACE INTO host_snmp_query (host_id,snmp_query_id,reindex_method) VALUES (?, ?, ?)',
		'params' => [
			2601,
			2602,
			2603,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'$host_name = db_fetch_cell_prepared(\'SELECT hostname FROM host WHERE id = ?\', array($host_id));',
			],
		],
		'locals' => [
			'host_id' => 2701,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT hostname FROM host WHERE id = ?',
		'params' => [
			2701,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'$graph_template_name = db_fetch_cell_prepared(\'SELECT name FROM graph_templates WHERE id = ?\', array($graph_template_id));',
			],
		],
		'locals' => [
			'graph_template_id' => 2801,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM graph_templates WHERE id = ?',
		'params' => [
			2801,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'$exists_already = db_fetch_cell_prepared(\'SELECT host_id FROM host_graph WHERE graph_template_id = ? AND host_id = ?\', array($graph_template_id, $host_id));',
			],
		],
		'locals' => [
			'graph_template_id' => 2901,
			'host_id' => 2902,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT host_id FROM host_graph WHERE graph_template_id = ? AND host_id = ?',
		'params' => [
			2901,
			2902,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'db_execute_prepared(\'REPLACE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)\', array($host_id, $graph_template_id));',
			],
		],
		'locals' => [
			'host_id' => 3001,
			'graph_template_id' => 3002,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'REPLACE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)',
		'params' => [
			3001,
			3002,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM host WHERE id = ?\', array($hostId)))) {',
			],
		],
		'locals' => [
			'hostId' => 3101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM host WHERE id = ?',
		'params' => [
			3101,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM user_auth WHERE id = ?\', array($userId)) ) {',
			],
		],
		'locals' => [
			'userId' => 'o\'userId',
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM user_auth WHERE id = ?',
		'params' => [
			'o\'userId',
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT local_graph_id FROM graph_templates_graph WHERE local_graph_id = ?\', array($itemId)) ) {',
			],
		],
		'locals' => [
			'itemId' => 3301,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT local_graph_id FROM graph_templates_graph WHERE local_graph_id = ?',
		'params' => [
			3301,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM graph_tree WHERE id = ?\', array($itemId)) ) {',
			],
		],
		'locals' => [
			'itemId' => 3401,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM graph_tree WHERE id = ?',
		'params' => [
			3401,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM host WHERE id = ?\', array($itemId)) ) {',
			],
		],
		'locals' => [
			'itemId' => 3501,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM host WHERE id = ?',
		'params' => [
			3501,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM graph_templates WHERE id = ?\', array($itemId)) ) {',
			],
		],
		'locals' => [
			'itemId' => 3601,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM graph_templates WHERE id = ?',
		'params' => [
			3601,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_execute_prepared(\'REPLACE INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, ?)\', array($id, $itemId, $itemType));',
			],
		],
		'locals' => [
			'id' => 3701,
			'itemId' => 3702,
			'itemType' => 3703,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'REPLACE INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, ?)',
		'params' => [
			3701,
			3702,
			3703,
		],
	],
	[
		'file' => 'cli/add_tree.php',
		'needles' => [
			[
				'$existsAlready = db_fetch_cell_prepared(\'SELECT id FROM graph_tree WHERE name = ?\', array($name));',
			],
		],
		'locals' => [
			'name' => 'o\'name',
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM graph_tree WHERE name = ?',
		'params' => [
			'o\'name',
		],
	],
	[
		'file' => 'cli/add_tree.php',
		'needles' => [
			[
				'$parentNodeExists = db_fetch_cell_prepared(\'SELECT id',
			],
		],
		'locals' => [
			'treeId' => 3901,
			'parentNode' => 3902,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND id = ?',
		'params' => [
			3901,
			3902,
		],
	],
	[
		'file' => 'cli/add_tree.php',
		'needles' => [
			[
				'$graphs = db_fetch_assoc_prepared(\'SELECT id',
			],
		],
		'locals' => [
			'graphId' => 4001,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM graph_local WHERE graph_local.id = ?',
		'params' => [
			4001,
		],
	],
	[
		'file' => 'cli/copy_user.php',
		'needles' => [
			[
				'$user_auth = db_fetch_row_prepared(\'SELECT * FROM user_auth WHERE username = ? AND realm = 0\', array($template_user));',
			],
		],
		'locals' => [
			'template_user' => 'o\'template_user',
		],
		'function' => 'db_fetch_row_prepared',
		'sql' => 'SELECT * FROM user_auth WHERE username = ? AND realm = 0',
		'params' => [
			'o\'template_user',
		],
	],
	[
		'file' => 'cli/copy_user.php',
		'needles' => [
			[
				'$user_auth = db_fetch_row_prepared(\'SELECT * FROM user_auth WHERE username = ? AND realm = 0\', array($new_user));',
			],
		],
		'locals' => [
			'new_user' => 'o\'new_user',
		],
		'function' => 'db_fetch_row_prepared',
		'sql' => 'SELECT * FROM user_auth WHERE username = ? AND realm = 0',
		'params' => [
			'o\'new_user',
		],
	],
	[
		'file' => 'cli/remove_device.php',
		'needles' => [
			[
				'$hosts = db_fetch_assoc_prepared(\'SELECT id, hostname, description',
			],
		],
		'locals' => [
			'ids' => [
				4301,
				4302,
				4303,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id, hostname, description FROM host WHERE id IN (?,?,?) ORDER BY description',
		'params' => [
			4301,
			4302,
			4303,
		],
	],
	[
		'file' => 'cli/repair_graphs.php',
		'needles' => [
			[
				'$graph = db_fetch_assoc_prepared(\'SELECT *',
			],
		],
		'locals' => [
			'host_id' => 4401,
			'graph_template_id' => 4402,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM graph_local WHERE host_id = ? AND graph_template_id = ?',
		'params' => [
			4401,
			4402,
		],
	],
	[
		'file' => 'cli/repair_graphs.php',
		'needles' => [
			[
				'$ds = db_fetch_assoc_prepared(\'SELECT * FROM data_local WHERE host_id = ? AND data_template_id = ?\', array($g[\'host_id\'], $data_template_id));',
			],
		],
		'locals' => [
			'g' => [
				'host_id' => 4501,
			],
			'data_template_id' => 4502,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM data_local WHERE host_id = ? AND data_template_id = ?',
		'params' => [
			4501,
			4502,
		],
	],
	[
		'file' => 'cli/repair_graphs.php',
		'needles' => [
			[
				'$rrd_data = db_fetch_assoc_prepared(\'SELECT * FROM data_template_rrd WHERE local_data_id = ?\', array($ds[\'id\']));',
			],
		],
		'locals' => [
			'ds' => [
				'id' => 4601,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM data_template_rrd WHERE local_data_id = ?',
		'params' => [
			4601,
		],
	],
	[
		'file' => 'cli/repair_graphs.php',
		'needles' => [
			[
				'$graph_templates_items_wrong = db_fetch_assoc_prepared(\'select id, task_item_id from graph_templates_item WHERE task_item_id != ? and graph_template_id = ? and local_graph_id = ? and local_graph_template_item_id in (select id from graph_templates_item where local_graph_template_item_id=0 and local_graph_id=0 and task_item_id=(select id from data_template_rrd where local_data_template_rrd_id=0 and local_data_id=0 and data_template_id = ?))\', array($rrd_data[0][\'id\'], $graph_template_id, $g[\'id\'], $data_template_id));',
			],
		],
		'locals' => [
			'rrd_data' => [
				[
					'id' => 4701,
				],
			],
			'graph_template_id' => 4702,
			'g' => [
				'id' => 4703,
			],
			'data_template_id' => 4704,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'select id, task_item_id from graph_templates_item WHERE task_item_id != ? and graph_template_id = ? and local_graph_id = ? and local_graph_template_item_id in (select id from graph_templates_item where local_graph_template_item_id=0 and local_graph_id=0 and task_item_id=(select id from data_template_rrd where local_data_template_rrd_id=0 and local_data_id=0 and data_template_id = ?))',
		'params' => [
			4701,
			4702,
			4703,
			4704,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'$template_name = db_fetch_cell_prepared(\'SELECT name FROM data_template WHERE id = ?\', array($id[\'data_template_id\']));',
			],
		],
		'locals' => [
			'id' => [
				'data_template_id' => 4801,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM data_template WHERE id = ?',
		'params' => [
			4801,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE data_template_rrd SET hash = ? WHERE id = ?\', array($hash, $template[\'id\']));',
			],
		],
		'locals' => [
			'hash' => 'o\'hash',
			'template' => [
				'id' => 4901,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_template_rrd SET hash = ? WHERE id = ?',
		'params' => [
			'o\'hash',
			4901,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'$template_name = db_fetch_cell_prepared(\'SELECT name FROM graph_templates WHERE id = ?\', array($id[\'graph_template_id\']));',
			],
		],
		'locals' => [
			'id' => [
				'graph_template_id' => 5001,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM graph_templates WHERE id = ?',
		'params' => [
			5001,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE graph_template_input SET hash = ? WHERE id = ?\', array($hash, $template[\'id\']));',
			],
		],
		'locals' => [
			'hash' => 'o\'hash',
			'template' => [
				'id' => 5101,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_template_input SET hash = ? WHERE id = ?',
		'params' => [
			'o\'hash',
			5101,
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT GET_LOCK(?, 1)\', array(\'boost.single_ds.\' . $local_data_id))) {',
			],
		],
		'locals' => [
			'local_data_id' => 5201,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GET_LOCK(?, 1)',
		'params' => [
			'boost.single_ds.5201',
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT RELEASE_LOCK(?)\', array(\'boost.single_ds.\' . $local_data_id));',
			],
		],
		'locals' => [
			'local_data_id' => 5301,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.5301',
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT RELEASE_LOCK(?)\', array(\'boost.single_ds.\' . $local_data_id));',
				1,
			],
		],
		'locals' => [
			'local_data_id' => 5401,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.5401',
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT RELEASE_LOCK(?)\', array(\'boost.single_ds.\' . $local_data_id));',
				2,
			],
		],
		'locals' => [
			'local_data_id' => 5501,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.5501',
		],
	],
	[
		'file' => 'cmd_realtime.php',
		'needles' => [
			[
				'$polling_items = db_fetch_assoc_prepared(\'SELECT *',
			],
		],
		'locals' => [
			'ids' => [
				5601,
				5602,
				5603,
			],
			'hosts' => [
				5604,
				5605,
				5606,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM poller_item WHERE local_data_id IN (?,?,?) AND host_id IN (?,?,?) ORDER BY host_id',
		'params' => [
			5601,
			5602,
			5603,
			5604,
			5605,
			5606,
		],
	],
	[
		'file' => 'cmd_realtime.php',
		'needles' => [
			[
				'$script_server_calls = db_fetch_cell_prepared(\'SELECT count(*)',
			],
		],
		'locals' => [
			'hosts' => [
				5701,
				5702,
				5703,
			],
			'ids' => [
				5704,
				5705,
				5706,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT count(*) FROM poller_item WHERE action=2 AND host_id IN (?,?,?) AND local_data_id IN (?,?,?)',
		'params' => [
			5701,
			5702,
			5703,
			5704,
			5705,
			5706,
		],
	],
	[
		'file' => 'color.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM colors',
			],
		],
		'locals' => [
			'selected_items' => [
				5801,
				5802,
				5803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM colors WHERE id IN (?,?,?) AND COALESCE(read_only, \'\') != \'on\' AND NOT EXISTS (SELECT 1 FROM graph_templates_item AS gti WHERE gti.color_id = colors.id) AND NOT EXISTS (SELECT 1 FROM color_template_items AS cti WHERE cti.color_id = colors.id)',
		'params' => [
			5801,
			5802,
			5803,
		],
	],
	[
		'file' => 'color_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM color_templates',
			],
		],
		'locals' => [
			'selected_items' => [
				5901,
				5902,
				5903,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM color_templates WHERE color_template_id IN (?,?,?) AND NOT EXISTS (SELECT 1 FROM aggregate_graph_templates_item AS agti WHERE agti.color_template = color_templates.color_template_id) AND NOT EXISTS (SELECT 1 FROM aggregate_graphs_graph_item AS agi WHERE agi.color_template = color_templates.color_template_id)',
		'params' => [
			5901,
			5902,
			5903,
		],
	],
	[
		'file' => 'color_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM color_template_items',
			],
		],
		'locals' => [
			'selected_items' => [
				6001,
				6002,
				6003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM color_template_items WHERE color_template_id IN (?,?,?) AND color_template_id NOT IN (SELECT color_template_id FROM color_templates)',
		'params' => [
			6001,
			6002,
			6003,
		],
	],
	[
		'file' => 'data_source_profiles.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_source_profiles WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				6101,
				6102,
				6103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_source_profiles WHERE id IN (?,?,?)',
		'params' => [
			6101,
			6102,
			6103,
		],
	],
	[
		'file' => 'data_source_profiles.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_source_profiles_rra WHERE data_source_profile_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				6201,
				6202,
				6203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_source_profiles_rra WHERE data_source_profile_id IN (?,?,?)',
		'params' => [
			6201,
			6202,
			6203,
		],
	],
	[
		'file' => 'data_source_profiles.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_source_profiles_cf WHERE data_source_profile_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				6301,
				6302,
				6303,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_source_profiles_cf WHERE data_source_profile_id IN (?,?,?)',
		'params' => [
			6301,
			6302,
			6303,
		],
	],
	[
		'file' => 'data_sources.php',
		'needles' => [
			[
				'$data_template_rrds = array_rekey(db_fetch_assoc_prepared(\'SELECT id',
			],
		],
		'locals' => [
			'selected_items' => [
				6401,
				6402,
				6403,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM data_template_rrd WHERE local_data_id IN (?,?,?)',
		'params' => [
			6401,
			6402,
			6403,
		],
	],
	[
		'file' => 'data_sources.php',
		'needles' => [
			[
				'$poller_ids = db_fetch_assoc_prepared(\'SELECT DISTINCT poller_id',
			],
		],
		'locals' => [
			'selected_items' => [
				6501,
				6502,
				6503,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h INNER JOIN data_local AS dl ON dl.host_id=h.id WHERE poller_id > 1 AND id IN (?,?,?)',
		'params' => [
			6501,
			6502,
			6503,
		],
	],
	[
		'file' => 'data_sources.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_item',
			],
		],
		'locals' => [
			'data_template_rrds' => [
				6601,
				6602,
				6603,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE task_item_id IN (?,?,?) AND local_graph_id > 0',
		'params' => [
			6601,
			6602,
			6603,
		],
	],
	[
		'file' => 'data_sources.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_item',
				1,
			],
		],
		'locals' => [
			'data_template_rrds' => [
				6701,
				6702,
				6703,
			],
			'rcnn_id' => 6704,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE task_item_id IN (?,?,?) AND local_graph_id > 0',
		'params' => [
			6701,
			6702,
			6703,
		],
	],
	[
		'file' => 'data_sources.php',
		'needles' => [
			[
				'$graphs = array_rekey(db_fetch_assoc_prepared(\'SELECT',
			],
		],
		'locals' => [
			'selected_items' => [
				6801,
				6802,
				6803,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT graph_templates_graph.local_graph_id FROM (data_template_rrd,graph_templates_item,graph_templates_graph) WHERE graph_templates_item.task_item_id=data_template_rrd.id AND graph_templates_item.local_graph_id=graph_templates_graph.local_graph_id AND data_template_rrd.local_data_id IN (?,?,?) AND graph_templates_graph.local_graph_id > 0 GROUP BY graph_templates_graph.local_graph_id',
		'params' => [
			6801,
			6802,
			6803,
		],
	],
	[
		'file' => 'data_sources.php',
		'needles' => [
			[
				'$graphs = db_fetch_assoc_prepared(\'SELECT',
			],
		],
		'locals' => [
			'ds_array' => [
				6901,
				6902,
				6903,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT graph_templates_graph.local_graph_id, graph_templates_graph.title_cache FROM (data_template_rrd,graph_templates_item,graph_templates_graph) WHERE graph_templates_item.task_item_id=data_template_rrd.id AND graph_templates_item.local_graph_id=graph_templates_graph.local_graph_id AND data_template_rrd.local_data_id IN (?,?,?) AND graph_templates_graph.local_graph_id > 0 GROUP BY graph_templates_graph.local_graph_id ORDER BY graph_templates_graph.title_cache',
		'params' => [
			6901,
			6902,
			6903,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'$data_template_data_ids = db_fetch_cell_prepared(\'SELECT GROUP_CONCAT(id)',
			],
		],
		'locals' => [
			'selected_items' => [
				7001,
				7002,
				7003,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GROUP_CONCAT(id) FROM data_template_data WHERE data_template_id IN (?,?,?) AND local_data_id=0',
		'params' => [
			7001,
			7002,
			7003,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_template_data WHERE data_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \') AND local_data_id=0\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				7101,
				7102,
				7103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_template_data WHERE data_template_id IN (?,?,?) AND local_data_id=0',
		'params' => [
			7101,
			7102,
			7103,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_template_rrd WHERE data_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \') AND local_data_id=0\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				7201,
				7202,
				7203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_template_rrd WHERE data_template_id IN (?,?,?) AND local_data_id=0',
		'params' => [
			7201,
			7202,
			7203,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph_rrd WHERE data_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				7301,
				7302,
				7303,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd WHERE data_template_id IN (?,?,?)',
		'params' => [
			7301,
			7302,
			7303,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph_rrd_sv WHERE data_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				7401,
				7402,
				7403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd_sv WHERE data_template_id IN (?,?,?)',
		'params' => [
			7401,
			7402,
			7403,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_template WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				7501,
				7502,
				7503,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_template WHERE id IN (?,?,?)',
		'params' => [
			7501,
			7502,
			7503,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE data_template_data',
				1,
			],
		],
		'locals' => [
			'selected_items' => [
				7601,
				7602,
				7603,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_template_data SET local_data_template_data_id = 0, data_template_id = 0 WHERE data_template_id IN (?,?,?)',
		'params' => [
			7601,
			7602,
			7603,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE data_template_rrd',
				1,
			],
		],
		'locals' => [
			'selected_items' => [
				7701,
				7702,
				7703,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_template_rrd SET local_data_template_rrd_id = 0, data_template_id = 0 WHERE data_template_id IN (?,?,?)',
		'params' => [
			7701,
			7702,
			7703,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE data_local',
			],
		],
		'locals' => [
			'selected_items' => [
				7801,
				7802,
				7803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_local SET data_template_id = 0 WHERE data_template_id IN (?,?,?)',
		'params' => [
			7801,
			7802,
			7803,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_input_data WHERE data_template_data_id IN(\' . implode(\',\', array_fill(0, cacti_sizeof($data_template_data_ids), \'?\')) . \')\', $data_template_data_ids);',
			],
		],
		'locals' => [
			'data_template_data_ids' => [
				7901,
				7902,
				7903,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_input_data WHERE data_template_data_id IN(?,?,?)',
		'params' => [
			7901,
			7902,
			7903,
		],
	],
	[
		'file' => 'gprint_presets.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_gprint WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				8001,
				8002,
				8003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_gprint WHERE id IN (?,?,?)',
		'params' => [
			8001,
			8002,
			8003,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates',
			],
		],
		'locals' => [
			'selected_items' => [
				8101,
				8102,
				8103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates WHERE id IN (?,?,?)',
		'params' => [
			8101,
			8102,
			8103,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_fetch_assoc_prepared(\'SELECT id',
			],
		],
		'locals' => [
			'selected_items' => [
				8201,
				8202,
				8203,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM snmp_query_graph WHERE graph_template_id IN (?,?,?)',
		'params' => [
			8201,
			8202,
			8203,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph',
			],
		],
		'locals' => [
			'selected_items' => [
				8301,
				8302,
				8303,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph WHERE graph_template_id IN (?,?,?)',
		'params' => [
			8301,
			8302,
			8303,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph_rrd',
			],
		],
		'locals' => [
			'snmp_graph_ids' => [
				8401,
				8402,
				8403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd WHERE snmp_query_graph_id IN (?,?,?)',
		'params' => [
			8401,
			8402,
			8403,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph_rrd_sv',
			],
		],
		'locals' => [
			'snmp_graph_ids' => [
				8501,
				8502,
				8503,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id IN (?,?,?)',
		'params' => [
			8501,
			8502,
			8503,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph_sv',
			],
		],
		'locals' => [
			'snmp_graph_ids' => [
				8601,
				8602,
				8603,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_sv WHERE snmp_query_graph_id IN (?,?,?)',
		'params' => [
			8601,
			8602,
			8603,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'$graph_template_input = db_fetch_assoc_prepared(\'SELECT id',
			],
		],
		'locals' => [
			'selected_items' => [
				8701,
				8702,
				8703,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM graph_template_input WHERE graph_template_id IN (?,?,?)',
		'params' => [
			8701,
			8702,
			8703,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_template_input',
				1,
			],
		],
		'locals' => [
			'selected_items' => [
				8801,
				8802,
				8803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_template_input WHERE graph_template_id IN (?,?,?)',
		'params' => [
			8801,
			8802,
			8803,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_graph',
			],
		],
		'locals' => [
			'selected_items' => [
				8901,
				8902,
				8903,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_graph WHERE graph_template_id IN (?,?,?) AND local_graph_id=0',
		'params' => [
			8901,
			8902,
			8903,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_item',
			],
		],
		'locals' => [
			'selected_items' => [
				9001,
				9002,
				9003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE graph_template_id IN (?,?,?) AND local_graph_id=0',
		'params' => [
			9001,
			9002,
			9003,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM host_template_graph',
			],
		],
		'locals' => [
			'selected_items' => [
				9101,
				9102,
				9103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template_graph WHERE graph_template_id IN (?,?,?)',
		'params' => [
			9101,
			9102,
			9103,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE graph_templates_graph',
			],
		],
		'locals' => [
			'selected_items' => [
				9201,
				9202,
				9203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_templates_graph SET local_graph_template_graph_id=0, graph_template_id=0 WHERE graph_template_id IN (?,?,?)',
		'params' => [
			9201,
			9202,
			9203,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE graph_templates_item',
			],
		],
		'locals' => [
			'selected_items' => [
				9301,
				9302,
				9303,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_templates_item SET local_graph_template_item_id=0, graph_template_id=0 WHERE graph_template_id IN (?,?,?)',
		'params' => [
			9301,
			9302,
			9303,
		],
	],
	[
		'file' => 'graph_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE graph_local',
			],
		],
		'locals' => [
			'selected_items' => [
				9401,
				9402,
				9403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_local SET graph_template_id=0 WHERE graph_template_id IN (?,?,?)',
		'params' => [
			9401,
			9402,
			9403,
		],
	],
	[
		'file' => 'graphs.php',
		'needles' => [
			[
				'$local_data_id = db_fetch_cell_prepared(\'SELECT DISTINCT local_data_id',
			],
		],
		'locals' => [
			'task_items' => [
				9501,
				9502,
				9503,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT DISTINCT local_data_id FROM data_template_rrd WHERE id IN(?,?,?)',
		'params' => [
			9501,
			9502,
			9503,
		],
	],
	[
		'file' => 'graphs.php',
		'needles' => [
			[
				'db_fetch_assoc_prepared(\'SELECT DISTINCT dtd.local_data_id, dtd.name_cache',
			],
		],
		'locals' => [
			'graph_array' => [
				9601,
				9602,
				9603,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT dtd.local_data_id, dtd.name_cache FROM data_template_data AS dtd INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id=dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id=gti.task_item_id WHERE gti.local_graph_id IN (?,?,?) AND dtd.local_data_id > 0',
		'params' => [
			9601,
			9602,
			9603,
		],
	],
	[
		'file' => 'graphs.php',
		'needles' => [
			[
				'db_fetch_assoc_prepared(\'SELECT DISTINCT dtd.local_data_id',
				1,
			],
		],
		'locals' => [
			'graph_array' => [
				9701,
				9702,
				9703,
			],
			'data_array' => [
				9704,
				9705,
				9706,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT dtd.local_data_id FROM data_template_data AS dtd INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id=dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id=gti.task_item_id WHERE gti.local_graph_id NOT IN(?,?,?) AND gti.local_graph_id NOT IN(SELECT local_graph_id FROM aggregate_graphs) AND dtr.local_data_id IN(?,?,?) AND dtd.local_data_id > 0',
		'params' => [
			9701,
			9702,
			9703,
			9704,
			9705,
			9706,
		],
	],
	[
		'file' => 'graphs.php',
		'needles' => [
			[
				'db_fetch_assoc_prepared(\'SELECT DISTINCT dtd.local_data_id, dtd.name_cache',
				1,
			],
		],
		'locals' => [
			'graph_array' => [
				9801,
				9802,
				9803,
			],
			'not_deletable' => [
				9804,
				9805,
				9806,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT dtd.local_data_id, dtd.name_cache FROM data_template_data AS dtd INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id=dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id=gti.task_item_id WHERE gti.local_graph_id IN (?,?,?) AND gti.local_graph_id NOT IN(SELECT local_graph_id FROM aggregate_graphs) AND dtr.local_data_id NOT IN (?,?,?) AND dtd.local_data_id > 0',
		'params' => [
			9801,
			9802,
			9803,
			9804,
			9805,
			9806,
		],
	],
	[
		'file' => 'host_templates.php',
		'needles' => [
			[
				'$in_use_rows = db_fetch_assoc_prepared(\'SELECT DISTINCT host_template_id',
			],
		],
		'locals' => [
			'selected_items' => [
				9901,
				9902,
				9903,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT host_template_id FROM host WHERE deleted = "" AND host_template_id IN (?,?,?)',
		'params' => [
			9901,
			9902,
			9903,
		],
	],
	[
		'file' => 'host_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM host_template WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($deletable_items), \'?\')) . \')\', $deletable_items);',
			],
		],
		'locals' => [
			'deletable_items' => [
				10001,
				10002,
				10003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template WHERE id IN (?,?,?)',
		'params' => [
			10001,
			10002,
			10003,
		],
	],
	[
		'file' => 'host_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM host_template_snmp_query WHERE host_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($deletable_items), \'?\')) . \')\', $deletable_items);',
			],
		],
		'locals' => [
			'deletable_items' => [
				10101,
				10102,
				10103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template_snmp_query WHERE host_template_id IN (?,?,?)',
		'params' => [
			10101,
			10102,
			10103,
		],
	],
	[
		'file' => 'host_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM host_template_graph WHERE host_template_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($deletable_items), \'?\')) . \')\', $deletable_items);',
			],
		],
		'locals' => [
			'deletable_items' => [
				10201,
				10202,
				10203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template_graph WHERE host_template_id IN (?,?,?)',
		'params' => [
			10201,
			10202,
			10203,
		],
	],
	[
		'file' => 'install/functions.php',
		'needles' => [
			[
				'$id = db_fetch_cell_prepared(\'SELECT hex FROM colors WHERE hex = ?\', array($hex));',
			],
		],
		'locals' => [
			'hex' => 'o\'hex',
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT hex FROM colors WHERE hex = ?',
		'params' => [
			'o\'hex',
		],
	],
	[
		'file' => 'install/functions.php',
		'needles' => [
			[
				'db_execute_prepared("UPDATE colors SET name = ?, read_only=\'on\' WHERE hex = ?", array($name, $hex));',
			],
		],
		'locals' => [
			'name' => 'o\'name',
			'hex' => 'o\'hex',
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE colors SET name = ?, read_only=\'on\' WHERE hex = ?',
		'params' => [
			'o\'name',
			'o\'hex',
		],
	],
	[
		'file' => 'install/functions.php',
		'needles' => [
			[
				'db_execute_prepared("INSERT IGNORE INTO colors (name, hex, read_only) VALUES (?, ?, \'on\')", array($name, $hex));',
			],
		],
		'locals' => [
			'name' => 'o\'name',
			'hex' => 'o\'hex',
		],
		'function' => 'db_execute_prepared',
		'sql' => 'INSERT IGNORE INTO colors (name, hex, read_only) VALUES (?, ?, \'on\')',
		'params' => [
			'o\'name',
			'o\'hex',
		],
	],
	[
		'file' => 'lib/api_automation.php',
		'needles' => [
			[
				'$leaf_type = db_fetch_cell_prepared(\'SELECT leaf_type FROM automation_tree_rules WHERE id = ?\', array($rule_id));',
			],
		],
		'locals' => [
			'rule_id' => 10601,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT leaf_type FROM automation_tree_rules WHERE id = ?',
		'params' => [
			10601,
		],
	],
	[
		'file' => 'lib/api_automation_tools.php',
		'needles' => [
			[
				'$tmpArray   = db_fetch_assoc_prepared("SELECT DISTINCT field_name',
			],
		],
		'locals' => [
			'sql_where' => '',
			'hostId' => 10701,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT field_name FROM host_snmp_cache WHERE host_id = ? ORDER BY field_name',
		'params' => [
			10701,
		],
	],
	[
		'file' => 'lib/api_automation_tools.php',
		'needles' => [
			[
				'$tmpArray = db_fetch_assoc_prepared("SELECT field_value',
			],
		],
		'locals' => [
			'sql_where' => '',
			'hostId' => 10801,
			'field' => 'o\'field',
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT field_value FROM host_snmp_cache WHERE host_id = ? AND field_name = ? ORDER BY field_value',
		'params' => [
			10801,
			'o\'field',
		],
	],
	[
		'file' => 'lib/auth.php',
		'needles' => [
			[
				'$hierarchy = db_fetch_assoc_prepared("SELECT gt.id AS tree_id, \'0\' AS id, gt.name AS title, \'0\' AS host_id, \'0\' AS site_id,',
			],
		],
		'locals' => [
			'trees' => [
				10910 => 'v1',
				10920 => 'v2',
				10930 => 'v3',
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gt.id AS tree_id, \'0\' AS id, gt.name AS title, \'0\' AS host_id, \'0\' AS site_id, \'0\' AS local_graph_id, \'1\' AS host_grouping_type, \'\' AS hostname, \'\' AS sitename FROM graph_tree AS gt WHERE enabled=\'on\' AND gt.id IN (?, ?, ?) ORDER BY gt.sequence',
		'params' => [
			10910,
			10920,
			10930,
		],
	],
	[
		'file' => 'lib/boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\', array(\'boost.single_ds.\' . $local_data_id));',
			],
		],
		'locals' => [
			'local_data_id' => 11001,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.11001',
		],
	],
	[
		'file' => 'lib/data_query.php',
		'needles' => [
			[
				'$data_inputs = db_fetch_assoc_prepared(\'SELECT DISTINCT data_input_id',
			],
		],
		'locals' => [
			'data_templates' => [
				11110 => 'v1',
				11120 => 'v2',
				11130 => 'v3',
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT data_input_id FROM data_template_data WHERE data_template_id IN (?, ?, ?)',
		'params' => [
			11110,
			11120,
			11130,
		],
	],
	[
		'file' => 'lib/html_reports.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM reports WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				11201,
				11202,
				11203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM reports WHERE id IN (?,?,?)',
		'params' => [
			11201,
			11202,
			11203,
		],
	],
	[
		'file' => 'lib/html_reports.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM reports_items WHERE report_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				11301,
				11302,
				11303,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM reports_items WHERE report_id IN (?,?,?)',
		'params' => [
			11301,
			11302,
			11303,
		],
	],
	[
		'file' => 'lib/poller.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM poller_output WHERE local_data_id IN(\' . implode(\',\', array_fill(0, cacti_sizeof($ids), \'?\')) . \')\', $ids);',
			],
		],
		'locals' => [
			'ids' => [
				11401,
				11402,
				11403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM poller_output WHERE local_data_id IN(?,?,?)',
		'params' => [
			11401,
			11402,
			11403,
		],
	],
	[
		'file' => 'lib/poller.php',
		'needles' => [
			[
				'db_fetch_assoc_prepared(\'SELECT DISTINCT poller_id',
			],
		],
		'locals' => [
			'ids' => [
				11501,
				11502,
				11503,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h INNER JOIN graph_local AS gl ON h.id = gl.host_id WHERE poller_id != 1 AND gl.id IN (?, ?, ?)',
		'params' => [
			11501,
			11502,
			11503,
		],
	],
	[
		'file' => 'lib/poller.php',
		'needles' => [
			[
				'db_fetch_assoc_prepared(\'SELECT DISTINCT poller_id',
				1,
			],
		],
		'locals' => [
			'ids' => [
				11601,
				11602,
				11603,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h INNER JOIN data_local AS dl ON h.id = dl.host_id WHERE poller_id != 1 AND dl.id IN (?, ?, ?)',
		'params' => [
			11601,
			11602,
			11603,
		],
	],
	[
		'file' => 'lib/poller.php',
		'needles' => [
			[
				'db_fetch_assoc_prepared(\'SELECT DISTINCT poller_id',
				2,
			],
		],
		'locals' => [
			'ids' => [
				11701,
				11702,
				11703,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h WHERE poller_id != 1 AND id IN (?, ?, ?)',
		'params' => [
			11701,
			11702,
			11703,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graphs = array_rekey(db_fetch_assoc_prepared("SELECT gl.id',
			],
		],
		'locals' => [
			'sql_swhere' => '',
			'device_id' => 11801,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gl.id FROM graph_local AS gl INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id WHERE gl.host_id = ?',
		'params' => [
			11801,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graphs = array_rekey(db_fetch_assoc_prepared("SELECT gl.id',
				1,
			],
		],
		'locals' => [
			'sql_where' => '',
			'sql_swhere' => '',
			'tree_id' => 11901,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gl.id FROM graph_local AS gl INNER JOIN graph_tree_items AS gti ON gti.local_graph_id=gl.id INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gti.local_graph_id WHERE gti.local_graph_id>0 AND graph_tree_id = ?',
		'params' => [
			11901,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graphs = array_merge($graphs, array_rekey(db_fetch_assoc_prepared("SELECT gl.id',
			],
		],
		'locals' => [
			'graphs' => [],
			'tree_id' => 9000,
			'sql_where' => '',
			'sql_swhere' => '',
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gl.id FROM graph_local AS gl INNER JOIN graph_tree_items AS gti ON gl.host_id=gti.host_id INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id WHERE gti.graph_tree_id = ? AND gti.host_id>0',
		'params' => [
			9000,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graphs = db_fetch_assoc_prepared("SELECT DISTINCT',
			],
		],
		'locals' => [
			'sql_where' => '',
			'tree_id' => 12101,
			'parent' => 12102,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT gti.local_graph_id, gtg.title_cache FROM graph_tree_items AS gti INNER JOIN graph_local AS gl ON gl.id=gti.local_graph_id INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id WHERE gti.graph_tree_id = ? AND gti.parent = ? AND gti.local_graph_id>0 ORDER BY gti.position',
		'params' => [
			12101,
			12102,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graph = db_fetch_row_prepared(\'SELECT local_graph_id, title_cache',
			],
		],
		'locals' => [
			'gr_where' => '',
			'leaf' => [
				'local_graph_id' => 12201,
			],
		],
		'function' => 'db_fetch_row_prepared',
		'sql' => 'SELECT local_graph_id, title_cache FROM graph_templates_graph WHERE local_graph_id = ?',
		'params' => [
			12201,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graph = db_fetch_cell_prepared(\'SELECT count(*)',
			],
		],
		'locals' => [
			'gr_where' => '',
			'leaf' => [
				'local_graph_id' => 12301,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT count(*) FROM graph_templates_graph WHERE local_graph_id = ?',
		'params' => [
			12301,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graphs = db_fetch_assoc_prepared("SELECT',
				3,
			],
		],
		'locals' => [
			'sql_where' => '',
			'data_query' => [
				'id' => 12401,
			],
			'leaf' => [
				'host_id' => 12402,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gtg.title_cache, gtg.local_graph_id, gl.snmp_index FROM graph_local AS gl INNER JOIN graph_templates_graph AS gtg ON gl.id=gtg.local_graph_id WHERE gl.snmp_query_id = ? AND gl.host_id = ? ORDER BY gtg.title_cache',
		'params' => [
			12401,
			12402,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graphs = db_fetch_assoc_prepared("SELECT',
				4,
			],
		],
		'locals' => [
			'sql_where' => '',
			'leaf' => [
				'host_id' => 12501,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gtg.local_graph_id, gtg.title_cache FROM graph_local AS gl INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id WHERE gl.host_id = ? ORDER BY gtg.title_cache',
		'params' => [
			12501,
		],
	],
	[
		'file' => 'lib/variables.php',
		'needles' => [
			[
				'$data_template_data_id = db_fetch_cell_prepared(\'SELECT \' . SQL_NO_CACHE . \' id',
			],
		],
		'locals' => [
			'local_data_ids' => [
				12601,
				12602,
				12603,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM data_template_data WHERE local_data_id IN (?,?,?)',
		'params' => [
			12601,
			12602,
			12603,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\'));',
			],
			[
				'db_execute_prepared(\'DELETE FROM snmpagent_managers WHERE id IN (\' . $ids . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				12701,
				12702,
				12703,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmpagent_managers WHERE id IN (?,?,?)',
		'params' => [
			12701,
			12702,
			12703,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\'));',
			],
			[
				'db_execute_prepared(\'DELETE FROM snmpagent_managers_notifications WHERE manager_id IN (\' . $ids . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				12801,
				12802,
				12803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmpagent_managers_notifications WHERE manager_id IN (?,?,?)',
		'params' => [
			12801,
			12802,
			12803,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\'));',
			],
			[
				'db_execute_prepared(\'DELETE FROM snmpagent_notifications_log WHERE manager_id IN (\' . $ids . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				12901,
				12902,
				12903,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmpagent_notifications_log WHERE manager_id IN (?,?,?)',
		'params' => [
			12901,
			12902,
			12903,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\'));',
			],
			[
				'db_execute_prepared("UPDATE snmpagent_managers SET disabled = \'\' WHERE id IN (" . $ids . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				13001,
				13002,
				13003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE snmpagent_managers SET disabled = \'\' WHERE id IN (?,?,?)',
		'params' => [
			13001,
			13002,
			13003,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\'));',
			],
			[
				'db_execute_prepared("UPDATE snmpagent_managers SET disabled = \'on\' WHERE id IN (" . $ids . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				13101,
				13102,
				13103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE snmpagent_managers SET disabled = \'on\' WHERE id IN (?,?,?)',
		'params' => [
			13101,
			13102,
			13103,
		],
	],
	[
		'file' => 'plugins.php',
		'needles' => [
			[
				'$required_for_others = db_fetch_cell_prepared("SELECT GROUP_CONCAT(directory)',
			],
		],
		'locals' => [
			'table' => 'plugin_list',
			'plugin' => [
				'directory' => 13201,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GROUP_CONCAT(directory) FROM plugin_list WHERE requires LIKE ? AND status IN (1,4)',
		'params' => [
			'%13201%',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\', array(\'boost.single_ds.\' . $current_lock));',
			],
		],
		'locals' => [
			'current_lock' => 13301,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.13301',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\', array(\'boost.single_ds.\' . $current_lock));',
				1,
			],
		],
		'locals' => [
			'current_lock' => 13401,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.13401',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT GET_LOCK(?, 1)\', array(\'boost.single_ds.\' . $item[\'local_data_id\']))) {',
			],
		],
		'locals' => [
			'item' => [
				'local_data_id' => 13501,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GET_LOCK(?, 1)',
		'params' => [
			'boost.single_ds.13501',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\', array(\'boost.single_ds.\' . $current_lock));',
				2,
			],
		],
		'locals' => [
			'current_lock' => 13601,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.13601',
		],
	],
	[
		'file' => 'poller_maintenance.php',
		'needles' => [
			[
				'$lgis = db_fetch_assoc_prepared(\'SELECT DISTINCT gl.id',
				1,
			],
		],
		'locals' => [
			'remove_ldis' => [
				13701,
				13702,
				13703,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT gl.id FROM graph_local AS gl INNER JOIN graph_templates_item AS gti ON gl.id=gti.local_graph_id INNER JOIN data_template_rrd AS dtr ON dtr.id=gti.task_item_id INNER JOIN data_local AS dl ON dtr.local_data_id=dl.id WHERE (local_data_id IN (?,?,?))',
		'params' => [
			13701,
			13702,
			13703,
		],
	],
	[
		'file' => 'poller_spikekill.php',
		'needles' => [
			[
				'$rrdfiles = array_rekey(db_fetch_assoc_prepared(\'SELECT DISTINCT rrd_path',
			],
		],
		'locals' => [
			'templates' => [
				13801,
				13802,
				13803,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT rrd_path FROM graph_templates AS gt INNER JOIN graph_templates_item AS gti ON gt.id=gti.graph_template_id INNER JOIN data_template_rrd AS dtr ON gti.task_item_id=dtr.id INNER JOIN poller_item AS pi ON pi.local_data_id=dtr.local_data_id WHERE gt.id IN (?,?,?)',
		'params' => [
			13801,
			13802,
			13803,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM poller WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				13901,
				13902,
				13903,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM poller WHERE id IN (?,?,?)',
		'params' => [
			13901,
			13902,
			13903,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE host SET poller_id=1 WHERE deleted="" AND poller_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14001,
				14002,
				14003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE host SET poller_id=1 WHERE deleted="" AND poller_id IN (?,?,?)',
		'params' => [
			14001,
			14002,
			14003,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE automation_networks SET poller_id=1 WHERE poller_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14101,
				14102,
				14103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE automation_networks SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			14101,
			14102,
			14103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE automation_processes SET poller_id=1 WHERE poller_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14201,
				14202,
				14203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE automation_processes SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			14201,
			14202,
			14203,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_command SET poller_id=1 WHERE poller_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14301,
				14302,
				14303,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_command SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			14301,
			14302,
			14303,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_item SET poller_id=1 WHERE poller_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14401,
				14402,
				14403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_item SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			14401,
			14402,
			14403,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_output_realtime SET poller_id=1 WHERE poller_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14501,
				14502,
				14503,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_output_realtime SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			14501,
			14502,
			14503,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_time SET poller_id=1 WHERE poller_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14601,
				14602,
				14603,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_time SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			14601,
			14602,
			14603,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller SET disabled="on" WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14701,
				14702,
				14703,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller SET disabled="on" WHERE id IN (?,?,?)',
		'params' => [
			14701,
			14702,
			14703,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller SET disabled="" WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14801,
				14802,
				14803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller SET disabled="" WHERE id IN (?,?,?)',
		'params' => [
			14801,
			14802,
			14803,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'$devices = db_fetch_assoc_prepared(\'SELECT id FROM host WHERE deleted = "" AND site_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				14901,
				14902,
				14903,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM host WHERE deleted = "" AND site_id IN (?,?,?)',
		'params' => [
			14901,
			14902,
			14903,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'$branches = db_fetch_assoc_prepared(\'SELECT id, graph_tree_id, site_id FROM graph_tree_items WHERE site_id > 0 AND site_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				15001,
				15002,
				15003,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id, graph_tree_id, site_id FROM graph_tree_items WHERE site_id > 0 AND site_id IN (?,?,?)',
		'params' => [
			15001,
			15002,
			15003,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM sites WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items)) {',
			],
		],
		'locals' => [
			'selected_items' => [
				15101,
				15102,
				15103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM sites WHERE id IN (?,?,?)',
		'params' => [
			15101,
			15102,
			15103,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE host SET site_id=0 WHERE site_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				15201,
				15202,
				15203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE host SET site_id=0 WHERE site_id IN (?,?,?)',
		'params' => [
			15201,
			15202,
			15203,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE automation_networks SET site_id=0 WHERE site_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				15301,
				15302,
				15303,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE automation_networks SET site_id=0 WHERE site_id IN (?,?,?)',
		'params' => [
			15301,
			15302,
			15303,
		],
	],
	[
		'file' => 'tree.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_tree WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				15401,
				15402,
				15403,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_tree WHERE id IN (?,?,?)',
		'params' => [
			15401,
			15402,
			15403,
		],
	],
	[
		'file' => 'tree.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_tree_items WHERE graph_tree_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($selected_items), \'?\')) . \')\', $selected_items);',
			],
		],
		'locals' => [
			'selected_items' => [
				15501,
				15502,
				15503,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_tree_items WHERE graph_tree_id IN (?,?,?)',
		'params' => [
			15501,
			15502,
			15503,
		],
	],
	[
		'file' => 'tree.php',
		'needles' => [
			[
				'db_execute_prepared("UPDATE graph_tree',
			],
		],
		'locals' => [
			'selected_items' => [
				15601,
				15602,
				15603,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_tree SET enabled=\'on\', last_modified=NOW(), modified_by = ? WHERE id IN (?,?,?)',
		'params' => [
			7,
			15601,
			15602,
			15603,
		],
		'session' => [
			'sess_user_id' => 7,
		],
	],
	[
		'file' => 'tree.php',
		'needles' => [
			[
				'db_execute_prepared("UPDATE graph_tree',
				1,
			],
		],
		'locals' => [
			'selected_items' => [
				15701,
				15702,
				15703,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_tree SET enabled=\'off\', last_modified=NOW(), modified_by = ? WHERE id IN (?,?,?)',
		'params' => [
			7,
			15701,
			15702,
			15703,
		],
		'session' => [
			'sess_user_id' => 7,
		],
	],
	[
		'file' => 'tree.php',
		'needles' => [
			[
				'db_execute_prepared("UPDATE graph_tree',
				2,
			],
		],
		'locals' => [
			'selected_items' => [
				15801,
				15802,
				15803,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_tree SET locked=0, last_modified=NOW(), modified_by = ? WHERE id IN (?,?,?)',
		'params' => [
			7,
			15801,
			15802,
			15803,
		],
		'session' => [
			'sess_user_id' => 7,
		],
	],
	[
		'file' => 'utilities.php',
		'needles' => [
			[
				'$total_dc_threads = db_fetch_cell_prepared("SELECT',
			],
		],
		'locals' => [
			'script_servers' => 15901,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT SUM((processes * threads) + (processes * ?)) AS threads FROM poller WHERE disabled = \'\'',
		'params' => [
			15901,
		],
	],
	[
		'file' => 'vdef.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM vdef WHERE id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($vdef_ids), \'?\')) . \')\', $vdef_ids);',
			],
		],
		'locals' => [
			'vdef_ids' => [
				16001,
				16002,
				16003,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM vdef WHERE id IN (?,?,?)',
		'params' => [
			16001,
			16002,
			16003,
		],
	],
	[
		'file' => 'vdef.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM vdef_items WHERE vdef_id IN (\' . implode(\',\', array_fill(0, cacti_sizeof($vdef_ids), \'?\')) . \')\', $vdef_ids);',
			],
		],
		'locals' => [
			'vdef_ids' => [
				16101,
				16102,
				16103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM vdef_items WHERE vdef_id IN (?,?,?)',
		'params' => [
			16101,
			16102,
			16103,
		],
	],
];
