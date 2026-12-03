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
*/

test('xml_to_data_query reports added, renamed, remapped graph templates and RRD field mapping differences in preview (#5461)', function () : void {
	$importFile = var_export(dirname(__DIR__, 3) . '/lib/import.php', true);
	$runner     = sys_get_temp_dir() . '/cacti-import-dq-diff-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';

	file_put_contents($runner, <<<PHP
<?php
\$config = array('base_path' => dirname($importFile, 2));
\$fields_data_query_edit = array(
	'name'        => array(),
	'description' => array(),
	'xml_path'    => array(),
);
\$fields_data_query_item_edit = array(
	'name'              => array(),
	'graph_template_id' => array(),
);
\$hash_type_codes = array(
	'graph_template'     => '00',
	'data_template'      => '01',
	'data_query'         => '04',
	'data_template_item' => '08',
	'data_query_graph'   => '11',
);
\$cacti_version_codes = array('1.2.31' => '0103');
define('CACTI_VERSION', '1.2.31');
define('POLLER_VERBOSITY_LOW', 1);
define('POLLER_VERBOSITY_HIGH', 3);
\$preview_only       = true;
\$replace_svalues    = false;
\$import_debug_info  = array();
\$files              = array();

function __(\$t, ...\$a) { return \$t; }
function html_escape(\$s) { return htmlspecialchars((string) \$s, ENT_QUOTES, 'UTF-8'); }
function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
function cacti_version_compare(\$a, \$b, \$op) { return version_compare(\$a, \$b, \$op); }
\$GLOBALS['logs'] = array();
function cacti_log(\$m, \$o = false, \$f = '', \$l = 0) { \$GLOBALS['logs'][] = \$m; }
function update_replication_crc(\$i, \$k) {}

function db_get_table_column_types(\$table) {
	return array(
		'id'                => array('type' => 'int'),
		'hash'              => array('type' => 'varchar'),
		'snmp_query_id'     => array('type' => 'int'),
		'graph_template_id' => array('type' => 'int'),
		'name'              => array('type' => 'varchar'),
		'description'       => array('type' => 'varchar'),
		'xml_path'          => array('type' => 'varchar'),
	);
}

\$GLOBALS['existing_dq'] = array(
	'id'          => 10,
	'hash'        => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
	'name'        => 'SNMP - Interface Statistics',
	'description' => 'Interface stats',
	'xml_path'    => '<path_cacti>/resource/snmp_queries/interface.xml',
);
\$GLOBALS['existing_dq_graphs'] = array(
	'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => array(
		'id'                => 20,
		'hash'              => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
		'snmp_query_id'     => 10,
		'graph_template_id' => 100,
		'name'              => 'In/Out Bits',
	),
);
\$GLOBALS['graph_templates'] = array(
	100 => array('id' => 100, 'hash' => 'cccccccccccccccccccccccccccccccc', 'name' => 'Interface - Traffic (bits/sec)'),
	200 => array('id' => 200, 'hash' => 'dddddddddddddddddddddddddddddddd', 'name' => 'Interface - Traffic 64-bit'),
);
\$GLOBALS['existing_rrd'] = array(
	'20:300:400' => array('snmp_field_name' => 'ifInOctets'),
);

function db_fetch_cell_prepared(\$sql, \$params = array(), \$col = '', \$log = true) {
	if (strpos(\$sql, 'FROM snmp_query ') !== false || strpos(\$sql, "FROM snmp_query\n") !== false) {
		return \$params[0] === \$GLOBALS['existing_dq']['hash'] ? 10 : false;
	}
	if (strpos(\$sql, 'FROM snmp_query_graph') !== false) {
		\$h = \$params[0];
		return isset(\$GLOBALS['existing_dq_graphs'][\$h]) ? \$GLOBALS['existing_dq_graphs'][\$h]['id'] : false;
	}
	if (strpos(\$sql, 'FROM graph_templates') !== false) {
		foreach (\$GLOBALS['graph_templates'] as \$gt) {
			if (\$gt['hash'] === \$params[0]) {
				return strpos(\$sql, 'SELECT name') !== false ? \$gt['name'] : \$gt['id'];
			}
		}
		return false;
	}
	if (strpos(\$sql, 'FROM data_template_rrd') !== false) {
		return 400;
	}
	if (strpos(\$sql, 'FROM data_template') !== false) {
		return 300;
	}
	return false;
}

function db_fetch_row_prepared(\$sql, \$params = array(), \$log = true) {
	if (strpos(\$sql, 'FROM snmp_query ') !== false || strpos(\$sql, "FROM snmp_query\n") !== false) {
		return \$GLOBALS['existing_dq'];
	}
	if (strpos(\$sql, 'FROM snmp_query_graph_rrd') !== false) {
		\$key = \$params[0] . ':' . \$params[1] . ':' . \$params[2];
		return \$GLOBALS['existing_rrd'][\$key] ?? array();
	}
	if (strpos(\$sql, 'FROM snmp_query_graph') !== false) {
		foreach (\$GLOBALS['existing_dq_graphs'] as \$row) {
			if (\$row['id'] == \$params[0]) {
				return \$row;
			}
		}
		return array();
	}
	if (strpos(\$sql, 'FROM graph_templates') !== false) {
		return \$GLOBALS['graph_templates'][\$params[0]] ?? array();
	}
	return array();
}

require_once $importFile;

function run_dq_preview(array \$graphs) : array {
	global \$import_debug_info, \$preview_only;
	\$preview_only      = true;
	\$import_debug_info = array();
	\$hDt   = str_repeat('1', 32);
	\$hDtr  = str_repeat('2', 32);
	\$hash_cache        = array(
		'graph_template'     => array(
			'cccccccccccccccccccccccccccccccc' => 100,
			'dddddddddddddddddddddddddddddddd' => 200,
		),
		'data_template'      => array(\$hDt  => 300),
		'data_template_item' => array(\$hDtr => 400),
	);
	\$xml = array(
		'name'        => 'SNMP - Interface Statistics',
		'description' => 'Interface stats',
		'xml_path'    => '<path_cacti>/resource/snmp_queries/interface.xml',
		'graphs'      => \$graphs,
	);
	\$files = array();
	xml_to_data_query('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', \$xml, \$hash_cache, \$files);
	return \$import_debug_info;
}

\$baseGraph = array(
	'name'              => 'In/Out Bits',
	'graph_template_id' => 'hash_000103cccccccccccccccccccccccccccccccc',
	'rrd'               => array(
		'item_0' => array(
			'data_template_id'     => 'hash_010103' . str_repeat('1', 32),
			'data_template_rrd_id' => 'hash_080103' . str_repeat('2', 32),
			'snmp_field_name'      => 'ifInOctets',
		),
	),
	'sv_graph'       => '',
	'sv_data_source' => '',
);

\$unchanged = run_dq_preview(array('hash_110103bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => \$baseGraph));

\$renamedGraph         = \$baseGraph;
\$renamedGraph['name'] = 'In/Out Bits (64-bit Counters)';
\$renamed              = run_dq_preview(array('hash_110103bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => \$renamedGraph));

\$added = run_dq_preview(array(
	'hash_110103bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => \$baseGraph,
	'hash_110103eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' => array(
		'name'              => 'In/Out Unicast Packets',
		'graph_template_id' => 'hash_000103dddddddddddddddddddddddddddddddd',
		'rrd'               => '',
		'sv_graph'          => '',
		'sv_data_source'    => '',
	),
));

\$remappedGraph                      = \$baseGraph;
\$remappedGraph['graph_template_id'] = 'hash_000103dddddddddddddddddddddddddddddddd';
\$remapped                           = run_dq_preview(array('hash_110103bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => \$remappedGraph));

\$rrdChangedGraph                                        = \$baseGraph;
\$rrdChangedGraph['rrd']['item_0']['snmp_field_name']    = 'ifHCInOctets';
\$rrdChanged                                             = run_dq_preview(array('hash_110103bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => \$rrdChangedGraph));

/* a new query graph whose data templates are not in the database yet must not log or flag unmet dependencies */
\$newWithRrd = run_dq_preview(array(
	'hash_110103bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => \$baseGraph,
	'hash_110103eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' => array(
		'name'              => 'In/Out Unicast Packets',
		'graph_template_id' => 'hash_000103dddddddddddddddddddddddddddddddd',
		'rrd'               => array(
			'item_0' => array(
				'data_template_id'     => 'hash_010103' . str_repeat('9', 32),
				'data_template_rrd_id' => 'hash_080103' . str_repeat('8', 32),
				'snmp_field_name'      => 'ifInUcastPkts',
			),
		),
		'sv_graph'          => '',
		'sv_data_source'    => '',
	),
));

print json_encode(array(
	'logs'        => \$GLOBALS['logs'],
	'newWithRrd'  => \$newWithRrd,
	'unchanged'  => \$unchanged,
	'renamed'    => \$renamed,
	'added'      => \$added,
	'remapped'   => \$remapped,
	'rrdChanged' => \$rrdChanged,
));
PHP);

	$output   = array();
	$exitCode = 0;
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $exitCode);
	@unlink($runner);

	$raw = implode("\n", $output);
	expect($exitCode)->toBe(0, $raw);

	$data = json_decode($raw, true);
	expect($data['logs'])->toBe(array())
		->and($data['newWithRrd']['dep'] ?? array())->not->toContain('unmet')
		->and(implode("\n", $data['newWithRrd']['differences']))->toContain('Table: snmp_query_graph, Column: name, New Value: In/Out Unicast Packets, Old Value: New')
		->and($data['unchanged']['type'])->toBe('unchanged')
		->and($data['unchanged']['differences'] ?? array())->toBe(array())
		->and($data['renamed']['type'])->toBe('updated')
		->and(implode("\n", $data['renamed']['differences']))->toContain('Table: snmp_query_graph, Column: name, New Value: In/Out Bits (64-bit Counters), Old Value: In/Out Bits')
		->and($data['added']['type'])->toBe('updated')
		->and(implode("\n", $data['added']['differences']))->toContain('Table: snmp_query_graph, Column: name, New Value: In/Out Unicast Packets, Old Value: New')
		->and($data['remapped']['type'])->toBe('updated')
		->and(implode("\n", $data['remapped']['differences']))->toContain('Table: snmp_query_graph, Column: graph_template_id, New Value: Interface - Traffic 64-bit, Old Value: Interface - Traffic (bits/sec)')
		->and($data['rrdChanged']['type'])->toBe('updated')
		->and(implode("\n", $data['rrdChanged']['differences']))->toContain('Table: snmp_query_graph_rrd, Column: snmp_field_name, New Value: ifHCInOctets, Old Value: ifInOctets');
});
