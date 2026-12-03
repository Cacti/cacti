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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT graph_template_id FROM graph_templates_item WHERE task_item_id IN (?,?,?) AND graph_template_id>0',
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
				'$graph_list = db_fetch_assoc_prepared("SELECT',
			],
		],
		'locals' => [
			'sql_where' => '',
			'sql_order' => '',
			'sql_limit' => '',
			'aggregate_id' => 101,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gtg.id, gtg.local_graph_id, gtg.height, gtg.width, gtg.title_cache, agi.local_graph_id AS agg_graph_id FROM graph_templates_graph AS gtg INNER JOIN graph_local AS gl ON gtg.local_graph_id=gl.id LEFT JOIN ( SELECT DISTINCT local_graph_id FROM aggregate_graphs_items WHERE aggregate_graph_id = ?) AS agi ON gtg.local_graph_id=agi.local_graph_id',
		'params' => [
			101,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graphs_items WHERE local_graph_id IN (?,?,?)',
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
				'db_execute_prepared(\'DELETE FROM graph_templates_item',
			],
		],
		'locals' => [
			'old_aggregates' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE local_graph_id IN (?,?,?)',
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
				'db_execute_prepared(\'DELETE FROM graph_templates_graph',
			],
		],
		'locals' => [
			'old_aggregates' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_graph WHERE local_graph_id IN (?,?,?)',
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
				'db_execute_prepared(\'DELETE FROM aggregate_graphs',
				1,
			],
		],
		'locals' => [
			'old_aggregates' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graphs WHERE local_graph_id IN (?,?,?)',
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
				'db_execute_prepared(\'DELETE FROM aggregate_graphs_items',
				1,
			],
		],
		'locals' => [
			'old_agg_ids' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graphs_items WHERE aggregate_graph_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graph_templates WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graph_templates WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graph_templates_item WHERE aggregate_template_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graph_templates_item WHERE aggregate_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'aggregate_templates.php',
		'needles' => [
			[
				'db_execute_prepared("UPDATE aggregate_graphs SET aggregate_template_id=0, template_propogation=\'\' WHERE aggregate_template_id IN ("',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE aggregate_graphs SET aggregate_template_id=0, template_propogation=\'\' WHERE aggregate_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_devices.php',
		'needles' => [
			[
				'$devices = db_fetch_assoc_prepared(\'SELECT id, sysName, sysDescr FROM automation_devices WHERE id IN (\'',
			],
		],
		'locals' => [
			'device_array' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id, sysName, sysDescr FROM automation_devices WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_graph_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_graph_rules WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_graph_rules WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_graph_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_graph_rule_items WHERE rule_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_graph_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_graph_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_match_rule_items WHERE rule_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_match_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_snmp.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_snmp WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_snmp WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_snmp.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_snmp_items WHERE snmp_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_snmp_items WHERE snmp_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_templates WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_templates WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_tree_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_tree_rules WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_tree_rules WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_tree_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_tree_rule_items WHERE rule_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_tree_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'automation_tree_rules.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM automation_match_rule_items WHERE rule_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM automation_match_rule_items WHERE rule_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'cli/add_data_query.php',
		'needles' => [
			[
				'$host_name = db_fetch_cell_prepared(\'SELECT hostname FROM host WHERE id = ?\',',
			],
		],
		'locals' => [
			'host_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT hostname FROM host WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_data_query.php',
		'needles' => [
			[
				'$data_query_name = db_fetch_cell_prepared(\'SELECT name FROM snmp_query WHERE id = ?\',',
			],
		],
		'locals' => [
			'data_query_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM snmp_query WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_data_query.php',
		'needles' => [
			[
				'$exists_already = db_fetch_cell_prepared(\'SELECT host_id FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ? AND reindex_method = ?\',',
			],
		],
		'locals' => [
			'host_id' => 101,
			'data_query_id' => 102,
			'reindex_method' => 103,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT host_id FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ? AND reindex_method = ?',
		'params' => [
			101,
			102,
			103,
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
			'host_id' => 101,
			'data_query_id' => 102,
			'reindex_method' => 103,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'REPLACE INTO host_snmp_query (host_id,snmp_query_id,reindex_method) VALUES (?, ?, ?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'$host_name = db_fetch_cell_prepared(\'SELECT hostname FROM host WHERE id = ?\',',
			],
		],
		'locals' => [
			'host_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT hostname FROM host WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'$graph_template_name = db_fetch_cell_prepared(\'SELECT name FROM graph_templates WHERE id = ?\',',
			],
		],
		'locals' => [
			'graph_template_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM graph_templates WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'$exists_already = db_fetch_cell_prepared(\'SELECT host_id FROM host_graph WHERE graph_template_id = ? AND host_id = ?\',',
			],
		],
		'locals' => [
			'graph_template_id' => 101,
			'host_id' => 102,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT host_id FROM host_graph WHERE graph_template_id = ? AND host_id = ?',
		'params' => [
			101,
			102,
		],
	],
	[
		'file' => 'cli/add_graph_template.php',
		'needles' => [
			[
				'db_execute_prepared(\'REPLACE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)\',',
			],
		],
		'locals' => [
			'host_id' => 101,
			'graph_template_id' => 102,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'REPLACE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)',
		'params' => [
			101,
			102,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM host WHERE id = ?\',',
			],
		],
		'locals' => [
			'hostId' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM host WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM user_auth WHERE id = ?\',',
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
				'db_fetch_cell_prepared(\'SELECT local_graph_id FROM graph_templates_graph WHERE local_graph_id = ?\',',
			],
		],
		'locals' => [
			'itemId' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT local_graph_id FROM graph_templates_graph WHERE local_graph_id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM graph_tree WHERE id = ?\',',
			],
		],
		'locals' => [
			'itemId' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM graph_tree WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM host WHERE id = ?\',',
				1,
			],
		],
		'locals' => [
			'itemId' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM host WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT id FROM graph_templates WHERE id = ?\',',
			],
		],
		'locals' => [
			'itemId' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM graph_templates WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/add_perms.php',
		'needles' => [
			[
				'db_execute_prepared(\'REPLACE INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, ?)\',',
			],
		],
		'locals' => [
			'id' => 101,
			'itemId' => 102,
			'itemType' => 103,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'REPLACE INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, ?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'cli/add_tree.php',
		'needles' => [
			[
				'$existsAlready = db_fetch_cell_prepared(\'SELECT id FROM graph_tree WHERE name = ?\',',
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
			'treeId' => 101,
			'parentNode' => 102,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND id = ?',
		'params' => [
			101,
			102,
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
			'graphId' => 101,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM graph_local WHERE graph_local.id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/copy_user.php',
		'needles' => [
			[
				'$user_auth = db_fetch_row_prepared(\'SELECT * FROM user_auth WHERE username = ? AND realm = 0\',',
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
				'$user_auth = db_fetch_row_prepared(\'SELECT * FROM user_auth WHERE username = ? AND realm = 0\',',
				1,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id, hostname, description FROM host WHERE id IN (?,?,?) ORDER BY description',
		'params' => [
			101,
			102,
			103,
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
			'host_id' => 101,
			'graph_template_id' => 102,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM graph_local WHERE host_id = ? AND graph_template_id = ?',
		'params' => [
			101,
			102,
		],
	],
	[
		'file' => 'cli/repair_graphs.php',
		'needles' => [
			[
				'$ds = db_fetch_assoc_prepared(\'SELECT * FROM data_local WHERE host_id = ? AND data_template_id = ?\',',
			],
		],
		'locals' => [
			'g' => [
				'host_id' => 101,
			],
			'data_template_id' => 102,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM data_local WHERE host_id = ? AND data_template_id = ?',
		'params' => [
			101,
			102,
		],
	],
	[
		'file' => 'cli/repair_graphs.php',
		'needles' => [
			[
				'$rrd_data = db_fetch_assoc_prepared(\'SELECT * FROM data_template_rrd WHERE local_data_id = ?\',',
			],
		],
		'locals' => [
			'ds' => [
				'id' => 101,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM data_template_rrd WHERE local_data_id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/repair_graphs.php',
		'needles' => [
			[
				'$graph_templates_items_wrong = db_fetch_assoc_prepared(\'select id, task_item_id from graph_templates_item WHERE task_item_id != ? and graph_template_id = ? and local_graph_id = ? and local_graph_template_item_id in (select id from graph_templates_item where local_graph_template_item_id=0 and local_graph_id=0 and task_item_id=(select id from data_template_rrd where local_data_template_rrd_id=0 and local_data_id=0 and data_template_id = ?))\',',
			],
		],
		'locals' => [
			'rrd_data' => [
				[
					'id' => 101,
				],
			],
			'graph_template_id' => 102,
			'g' => [
				'id' => 103,
			],
			'data_template_id' => 104,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'select id, task_item_id from graph_templates_item WHERE task_item_id != ? and graph_template_id = ? and local_graph_id = ? and local_graph_template_item_id in (select id from graph_templates_item where local_graph_template_item_id=0 and local_graph_id=0 and task_item_id=(select id from data_template_rrd where local_data_template_rrd_id=0 and local_data_id=0 and data_template_id = ?))',
		'params' => [
			101,
			102,
			103,
			104,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'$template_name = db_fetch_cell_prepared(\'SELECT name FROM data_template WHERE id = ?\',',
			],
		],
		'locals' => [
			'id' => [
				'data_template_id' => 101,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM data_template WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE data_template_rrd SET hash = ? WHERE id = ?\',',
			],
		],
		'locals' => [
			'hash' => 'o\'hash',
			'template' => [
				'id' => 101,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_template_rrd SET hash = ? WHERE id = ?',
		'params' => [
			'o\'hash',
			101,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'$template_name = db_fetch_cell_prepared(\'SELECT name FROM graph_templates WHERE id = ?\',',
			],
		],
		'locals' => [
			'id' => [
				'graph_template_id' => 101,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT name FROM graph_templates WHERE id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'cli/repair_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE graph_template_input SET hash = ? WHERE id = ?\',',
			],
		],
		'locals' => [
			'hash' => 'o\'hash',
			'template' => [
				'id' => 101,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_template_input SET hash = ? WHERE id = ?',
		'params' => [
			'o\'hash',
			101,
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT GET_LOCK(?, 1)\',',
			],
		],
		'locals' => [
			'local_data_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GET_LOCK(?, 1)',
		'params' => [
			'boost.single_ds.101',
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT RELEASE_LOCK(?)\',',
			],
		],
		'locals' => [
			'local_data_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.101',
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT RELEASE_LOCK(?)\',',
				1,
			],
		],
		'locals' => [
			'local_data_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.101',
		],
	],
	[
		'file' => 'cli/structure_rra_paths.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT RELEASE_LOCK(?)\',',
				2,
			],
		],
		'locals' => [
			'local_data_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.101',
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
				101,
				102,
				103,
			],
			'hosts' => [
				104,
				105,
				106,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT * FROM poller_item WHERE local_data_id IN (?,?,?) AND host_id IN (?,?,?) ORDER BY host_id',
		'params' => [
			101,
			102,
			103,
			104,
			105,
			106,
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
				101,
				102,
				103,
			],
			'ids' => [
				104,
				105,
				106,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT count(*) FROM poller_item WHERE action=2 AND host_id IN (?,?,?) AND local_data_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
			104,
			105,
			106,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM colors WHERE id IN (?,?,?) AND COALESCE(read_only, \'\') != \'on\' AND NOT EXISTS (SELECT 1 FROM graph_templates_item AS gti WHERE gti.color_id = colors.id) AND NOT EXISTS (SELECT 1 FROM color_template_items AS cti WHERE cti.color_id = colors.id)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM color_templates WHERE color_template_id IN (?,?,?) AND NOT EXISTS (SELECT 1 FROM aggregate_graph_templates_item AS agti WHERE agti.color_template = color_templates.color_template_id) AND NOT EXISTS (SELECT 1 FROM aggregate_graphs_graph_item AS agi WHERE agi.color_template = color_templates.color_template_id)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM color_template_items WHERE color_template_id IN (?,?,?) AND color_template_id NOT IN (SELECT color_template_id FROM color_templates)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_source_profiles.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_source_profiles WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_source_profiles WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_source_profiles.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_source_profiles_rra WHERE data_source_profile_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_source_profiles_rra WHERE data_source_profile_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_source_profiles.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_source_profiles_cf WHERE data_source_profile_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_source_profiles_cf WHERE data_source_profile_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM data_template_rrd WHERE local_data_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h INNER JOIN data_local AS dl ON dl.host_id=h.id WHERE poller_id > 1 AND id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE task_item_id IN (?,?,?) AND local_graph_id > 0',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
			'rcnn_id' => 104,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE task_item_id IN (?,?,?) AND local_graph_id > 0',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT graph_templates_graph.local_graph_id FROM (data_template_rrd,graph_templates_item,graph_templates_graph) WHERE graph_templates_item.task_item_id=data_template_rrd.id AND graph_templates_item.local_graph_id=graph_templates_graph.local_graph_id AND data_template_rrd.local_data_id IN (?,?,?) AND graph_templates_graph.local_graph_id > 0 GROUP BY graph_templates_graph.local_graph_id',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT graph_templates_graph.local_graph_id, graph_templates_graph.title_cache FROM (data_template_rrd,graph_templates_item,graph_templates_graph) WHERE graph_templates_item.task_item_id=data_template_rrd.id AND graph_templates_item.local_graph_id=graph_templates_graph.local_graph_id AND data_template_rrd.local_data_id IN (?,?,?) AND graph_templates_graph.local_graph_id > 0 GROUP BY graph_templates_graph.local_graph_id ORDER BY graph_templates_graph.title_cache',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GROUP_CONCAT(id) FROM data_template_data WHERE data_template_id IN (?,?,?) AND local_data_id=0',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_template_data WHERE data_template_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_template_data WHERE data_template_id IN (?,?,?) AND local_data_id=0',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_template_rrd WHERE data_template_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_template_rrd WHERE data_template_id IN (?,?,?) AND local_data_id=0',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph_rrd WHERE data_template_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd WHERE data_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM snmp_query_graph_rrd_sv WHERE data_template_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd_sv WHERE data_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_template WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_template WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_template_data SET local_data_template_data_id = 0, data_template_id = 0 WHERE data_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_template_rrd SET local_data_template_rrd_id = 0, data_template_id = 0 WHERE data_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE data_local SET data_template_id = 0 WHERE data_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'data_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM data_input_data WHERE data_template_data_id IN(\'',
			],
		],
		'locals' => [
			'data_template_data_ids' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM data_input_data WHERE data_template_data_id IN(?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'gprint_presets.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_templates_gprint WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_gprint WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM snmp_query_graph WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd WHERE snmp_query_graph_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmp_query_graph_sv WHERE snmp_query_graph_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM graph_template_input WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_template_input WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_graph WHERE graph_template_id IN (?,?,?) AND local_graph_id=0',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_templates_item WHERE graph_template_id IN (?,?,?) AND local_graph_id=0',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template_graph WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_templates_graph SET local_graph_template_graph_id=0, graph_template_id=0 WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_templates_item SET local_graph_template_item_id=0, graph_template_id=0 WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_local SET graph_template_id=0 WHERE graph_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT DISTINCT local_data_id FROM data_template_rrd WHERE id IN(?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT dtd.local_data_id, dtd.name_cache FROM data_template_data AS dtd INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id=dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id=gti.task_item_id WHERE gti.local_graph_id IN (?,?,?) AND dtd.local_data_id > 0',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
			'data_array' => [
				104,
				105,
				106,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT dtd.local_data_id FROM data_template_data AS dtd INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id=dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id=gti.task_item_id WHERE gti.local_graph_id NOT IN(?,?,?) AND gti.local_graph_id NOT IN(SELECT local_graph_id FROM aggregate_graphs) AND dtr.local_data_id IN(?,?,?) AND dtd.local_data_id > 0',
		'params' => [
			101,
			102,
			103,
			104,
			105,
			106,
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
				101,
				102,
				103,
			],
			'not_deletable' => [
				104,
				105,
				106,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT dtd.local_data_id, dtd.name_cache FROM data_template_data AS dtd INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id=dtd.local_data_id INNER JOIN graph_templates_item AS gti ON dtr.id=gti.task_item_id WHERE gti.local_graph_id IN (?,?,?) AND gti.local_graph_id NOT IN(SELECT local_graph_id FROM aggregate_graphs) AND dtr.local_data_id NOT IN (?,?,?) AND dtd.local_data_id > 0',
		'params' => [
			101,
			102,
			103,
			104,
			105,
			106,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT host_template_id FROM host WHERE deleted = "" AND host_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'host_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM host_template WHERE id IN (\'',
			],
		],
		'locals' => [
			'deletable_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'host_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM host_template_snmp_query WHERE host_template_id IN (\'',
			],
		],
		'locals' => [
			'deletable_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template_snmp_query WHERE host_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'host_templates.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM host_template_graph WHERE host_template_id IN (\'',
			],
		],
		'locals' => [
			'deletable_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM host_template_graph WHERE host_template_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'install/functions.php',
		'needles' => [
			[
				'$id = db_fetch_cell_prepared(\'SELECT hex FROM colors WHERE hex = ?\',',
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
				'db_execute_prepared("UPDATE colors SET name = ?, read_only=\'on\' WHERE hex = ?",',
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
				'db_execute_prepared("INSERT IGNORE INTO colors (name, hex, read_only) VALUES (?, ?, \'on\')",',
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
				'$leaf_type = db_fetch_cell_prepared(\'SELECT leaf_type FROM automation_tree_rules WHERE id = ?\',',
			],
		],
		'locals' => [
			'rule_id' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT leaf_type FROM automation_tree_rules WHERE id = ?',
		'params' => [
			101,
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
			'hostId' => 101,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT field_name FROM host_snmp_cache WHERE host_id = ? ORDER BY field_name',
		'params' => [
			101,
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
			'hostId' => 101,
			'field' => 'o\'field',
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT field_value FROM host_snmp_cache WHERE host_id = ? AND field_name = ? ORDER BY field_value',
		'params' => [
			101,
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
				110 => 'v1',
				120 => 'v2',
				130 => 'v3',
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gt.id AS tree_id, \'0\' AS id, gt.name AS title, \'0\' AS host_id, \'0\' AS site_id, \'0\' AS local_graph_id, \'1\' AS host_grouping_type, \'\' AS hostname, \'\' AS sitename FROM graph_tree AS gt WHERE enabled=\'on\' AND gt.id IN (?, ?, ?) ORDER BY gt.sequence',
		'params' => [
			110,
			120,
			130,
		],
	],
	[
		'file' => 'lib/boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\',',
			],
		],
		'locals' => [
			'local_data_id' => 101,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.101',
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
				110 => 'v1',
				120 => 'v2',
				130 => 'v3',
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT data_input_id FROM data_template_data WHERE data_template_id IN (?, ?, ?)',
		'params' => [
			110,
			120,
			130,
		],
	],
	[
		'file' => 'lib/html_reports.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM reports WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM reports WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'lib/html_reports.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM reports_items WHERE report_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM reports_items WHERE report_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'lib/poller.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM poller_output WHERE local_data_id IN(\'',
			],
		],
		'locals' => [
			'ids' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM poller_output WHERE local_data_id IN(?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h INNER JOIN graph_local AS gl ON h.id = gl.host_id WHERE poller_id != 1 AND gl.id IN (?, ?, ?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h INNER JOIN data_local AS dl ON h.id = dl.host_id WHERE poller_id != 1 AND dl.id IN (?, ?, ?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT poller_id FROM host AS h WHERE poller_id != 1 AND id IN (?, ?, ?)',
		'params' => [
			101,
			102,
			103,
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
			'device_id' => 101,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gl.id FROM graph_local AS gl INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id WHERE gl.host_id = ?',
		'params' => [
			101,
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
			'tree_id' => 101,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gl.id FROM graph_local AS gl INNER JOIN graph_tree_items AS gti ON gti.local_graph_id=gl.id INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gti.local_graph_id WHERE gti.local_graph_id>0 AND graph_tree_id = ?',
		'params' => [
			101,
		],
	],
	[
		'file' => 'lib/reports.php',
		'needles' => [
			[
				'$graphs = array_merge($graphs,',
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
			'tree_id' => 101,
			'parent' => 102,
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT gti.local_graph_id, gtg.title_cache FROM graph_tree_items AS gti INNER JOIN graph_local AS gl ON gl.id=gti.local_graph_id INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id WHERE gti.graph_tree_id = ? AND gti.parent = ? AND gti.local_graph_id>0 ORDER BY gti.position',
		'params' => [
			101,
			102,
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
				'local_graph_id' => 101,
			],
		],
		'function' => 'db_fetch_row_prepared',
		'sql' => 'SELECT local_graph_id, title_cache FROM graph_templates_graph WHERE local_graph_id = ?',
		'params' => [
			101,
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
				'local_graph_id' => 101,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT count(*) FROM graph_templates_graph WHERE local_graph_id = ?',
		'params' => [
			101,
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
				'id' => 101,
			],
			'leaf' => [
				'host_id' => 102,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gtg.title_cache, gtg.local_graph_id, gl.snmp_index FROM graph_local AS gl INNER JOIN graph_templates_graph AS gtg ON gl.id=gtg.local_graph_id WHERE gl.snmp_query_id = ? AND gl.host_id = ? ORDER BY gtg.title_cache',
		'params' => [
			101,
			102,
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
				'host_id' => 101,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT gtg.local_graph_id, gtg.title_cache FROM graph_local AS gl INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id WHERE gl.host_id = ? ORDER BY gtg.title_cache',
		'params' => [
			101,
		],
	],
	[
		'file' => 'lib/variables.php',
		'needles' => [
			[
				'$data_template_data_id = db_fetch_cell_prepared(\'SELECT \'',
			],
		],
		'locals' => [
			'local_data_ids' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT SQL_NO_CACHE id FROM data_template_data WHERE local_data_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\',',
			],
			[
				'db_execute_prepared(\'DELETE FROM snmpagent_managers WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				201,
				202,
				203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmpagent_managers WHERE id IN (?,?,?)',
		'params' => [
			201,
			202,
			203,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\',',
			],
			[
				'db_execute_prepared(\'DELETE FROM snmpagent_managers_notifications WHERE manager_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				201,
				202,
				203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmpagent_managers_notifications WHERE manager_id IN (?,?,?)',
		'params' => [
			201,
			202,
			203,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\',',
			],
			[
				'db_execute_prepared(\'DELETE FROM snmpagent_notifications_log WHERE manager_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				201,
				202,
				203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM snmpagent_notifications_log WHERE manager_id IN (?,?,?)',
		'params' => [
			201,
			202,
			203,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\',',
			],
			[
				'db_execute_prepared("UPDATE snmpagent_managers SET disabled = \'\' WHERE id IN ("',
			],
		],
		'locals' => [
			'selected_items' => [
				201,
				202,
				203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE snmpagent_managers SET disabled = \'\' WHERE id IN (?,?,?)',
		'params' => [
			201,
			202,
			203,
		],
	],
	[
		'file' => 'managers.php',
		'needles' => [
			[
				'$ids = implode(\',\',',
			],
			[
				'db_execute_prepared("UPDATE snmpagent_managers SET disabled = \'on\' WHERE id IN ("',
			],
		],
		'locals' => [
			'selected_items' => [
				201,
				202,
				203,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE snmpagent_managers SET disabled = \'on\' WHERE id IN (?,?,?)',
		'params' => [
			201,
			202,
			203,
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
				'directory' => 101,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GROUP_CONCAT(directory) FROM plugin_list WHERE requires LIKE ? AND status IN (1,4)',
		'params' => [
			'%101%',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\',',
			],
		],
		'locals' => [
			'current_lock' => 101,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.101',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\',',
				1,
			],
		],
		'locals' => [
			'current_lock' => 101,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.101',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_fetch_cell_prepared(\'SELECT GET_LOCK(?, 1)\',',
			],
		],
		'locals' => [
			'item' => [
				'local_data_id' => 101,
			],
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT GET_LOCK(?, 1)',
		'params' => [
			'boost.single_ds.101',
		],
	],
	[
		'file' => 'poller_boost.php',
		'needles' => [
			[
				'db_execute_prepared(\'SELECT RELEASE_LOCK(?)\',',
				2,
			],
		],
		'locals' => [
			'current_lock' => 101,
		],
		'function' => 'db_execute_prepared',
		'sql' => 'SELECT RELEASE_LOCK(?)',
		'params' => [
			'boost.single_ds.101',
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT gl.id FROM graph_local AS gl INNER JOIN graph_templates_item AS gti ON gl.id=gti.local_graph_id INNER JOIN data_template_rrd AS dtr ON dtr.id=gti.task_item_id INNER JOIN data_local AS dl ON dtr.local_data_id=dl.id WHERE (local_data_id IN (?,?,?))',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT DISTINCT rrd_path FROM graph_templates AS gt INNER JOIN graph_templates_item AS gti ON gt.id=gti.graph_template_id INNER JOIN data_template_rrd AS dtr ON gti.task_item_id=dtr.id INNER JOIN poller_item AS pi ON pi.local_data_id=dtr.local_data_id WHERE gt.id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM poller WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM poller WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE host SET poller_id=1 WHERE deleted="" AND poller_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE host SET poller_id=1 WHERE deleted="" AND poller_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE automation_networks SET poller_id=1 WHERE poller_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE automation_networks SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE automation_processes SET poller_id=1 WHERE poller_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE automation_processes SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_command SET poller_id=1 WHERE poller_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_command SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_item SET poller_id=1 WHERE poller_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_item SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_output_realtime SET poller_id=1 WHERE poller_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_output_realtime SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller_time SET poller_id=1 WHERE poller_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller_time SET poller_id=1 WHERE poller_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller SET disabled="on" WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller SET disabled="on" WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'pollers.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE poller SET disabled="" WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE poller SET disabled="" WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'$devices = db_fetch_assoc_prepared(\'SELECT id FROM host WHERE deleted = "" AND site_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id FROM host WHERE deleted = "" AND site_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'$branches = db_fetch_assoc_prepared(\'SELECT id, graph_tree_id, site_id FROM graph_tree_items WHERE site_id > 0 AND site_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_fetch_assoc_prepared',
		'sql' => 'SELECT id, graph_tree_id, site_id FROM graph_tree_items WHERE site_id > 0 AND site_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM sites WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM sites WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE host SET site_id=0 WHERE site_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE host SET site_id=0 WHERE site_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'sites.php',
		'needles' => [
			[
				'db_execute_prepared(\'UPDATE automation_networks SET site_id=0 WHERE site_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE automation_networks SET site_id=0 WHERE site_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'tree.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_tree WHERE id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_tree WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'tree.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM graph_tree_items WHERE graph_tree_id IN (\'',
			],
		],
		'locals' => [
			'selected_items' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM graph_tree_items WHERE graph_tree_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_tree SET enabled=\'on\', last_modified=NOW(), modified_by = ? WHERE id IN (?,?,?)',
		'params' => [
			7,
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_tree SET enabled=\'off\', last_modified=NOW(), modified_by = ? WHERE id IN (?,?,?)',
		'params' => [
			7,
			101,
			102,
			103,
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
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'UPDATE graph_tree SET locked=0, last_modified=NOW(), modified_by = ? WHERE id IN (?,?,?)',
		'params' => [
			7,
			101,
			102,
			103,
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
			'script_servers' => 101,
		],
		'function' => 'db_fetch_cell_prepared',
		'sql' => 'SELECT SUM((processes * threads) + (processes * ?)) AS threads FROM poller WHERE disabled = \'\'',
		'params' => [
			101,
		],
	],
	[
		'file' => 'vdef.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM vdef WHERE id IN (\'',
			],
		],
		'locals' => [
			'vdef_ids' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM vdef WHERE id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
	[
		'file' => 'vdef.php',
		'needles' => [
			[
				'db_execute_prepared(\'DELETE FROM vdef_items WHERE vdef_id IN (\'',
			],
		],
		'locals' => [
			'vdef_ids' => [
				101,
				102,
				103,
			],
		],
		'function' => 'db_execute_prepared',
		'sql' => 'DELETE FROM vdef_items WHERE vdef_id IN (?,?,?)',
		'params' => [
			101,
			102,
			103,
		],
	],
];
