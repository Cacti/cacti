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

$repoRoot = dirname(__DIR__, 3);

function automation_reports_function_body(string $source, string $needle) : string {
	$start = strpos($source, $needle);
	expect($start)->not->toBeFalse("Missing expected symbol: $needle");

	$end = strpos($source, "\nfunction ", $start + strlen($needle));

	return substr($source, $start, $end !== false ? $end - $start : strlen($source) - $start);
}

/**
 * Execute a self-contained PHP snippet in an isolated child process so the
 * target checkout's library files are exercised directly without function
 * redeclaration conflicts against any test bootstrap.
 */
function automation_reports_run_isolated(string $phpBody) : array {
	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	];

	$proc = proc_open([PHP_BINARY], $descriptors, $pipes);
	expect($proc)->not->toBeFalse('Failed to spawn isolated PHP process');

	fwrite($pipes[0], "<?php\n" . $phpBody);
	fclose($pipes[0]);

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	$exit = proc_close($proc);
	expect($exit)->toBe(0, "Isolated PHP failed (exit $exit): $stderr $stdout");

	$decoded = json_decode($stdout, true);
	expect($decoded)->toBeArray("Expected JSON output, got: $stdout (stderr: $stderr)");

	return $decoded;
}

describe('automation sensitive host column filtering', function () use ($repoRoot) {
	$apiSource = file_get_contents($repoRoot . '/lib/api_automation.php');

	it('blocks all eight sensitive SNMP columns in api_automation_column_exists(), get_query_fields(), and build_rule_item_filter()', function () use ($repoRoot) {
		$apiPath = var_export($repoRoot . '/lib/api_automation.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			define('AUTOMATION_OPER_NULL', 0);
			define('AUTOMATION_OPER_RIGHT_BRACKET', 4);
			define('AUTOMATION_OP_BEGINS_WITH', 1);
			define('AUTOMATION_OP_LT', 10);
			define('AUTOMATION_OP_GE', 14);
			define('POLLER_VERBOSITY_HIGH', 4);
			\$automation_oper = [0 => ''];
			\$automation_op_array = [
				'op'     => [1 => 'LIKE'],
				'binary' => [1 => true],
				'pre'    => [1 => ''],
				'post'   => [1 => '%'],
			];
			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function cacti_log(\$m, \$o = false, \$e = '', \$l = 0) {}
			function db_column_exists(\$table, \$col) { return \$table === 'host'; }
			function db_fetch_assoc(\$sql) {
				return [
					['Field' => 'id', 'Type' => 'int'],
					['Field' => 'hostname', 'Type' => 'varchar(100)'],
					['Field' => 'description', 'Type' => 'varchar(150)'],
					['Field' => 'snmp_community', 'Type' => 'varchar(100)'],
					['Field' => 'snmp_username', 'Type' => 'varchar(50)'],
					['Field' => 'snmp_password', 'Type' => 'varchar(50)'],
					['Field' => 'snmp_auth_protocol', 'Type' => 'char(6)'],
					['Field' => 'snmp_priv_passphrase', 'Type' => 'varchar(200)'],
					['Field' => 'snmp_priv_protocol', 'Type' => 'char(6)'],
					['Field' => 'snmp_context', 'Type' => 'varchar(64)'],
					['Field' => 'snmp_engine_id', 'Type' => 'varchar(64)'],
				];
			}
			function array_rekey(\$arr, \$k, \$v) {
				\$out = [];
				foreach (\$arr as \$row) { \$out[\$row[\$k]] = \$row[\$v]; }
				return \$out;
			}
			function sanitize_sql_column(\$c) { return preg_replace('/[^a-zA-Z0-9_.]/', '', (string) \$c); }
			function db_qstr(\$s) { return "'" . addslashes((string) \$s) . "'"; }
			require_once {$apiPath};

			\$tables    = ['host', 'host_template'];
			\$sensitive = api_automation_sensitive_host_columns();
			\$blockedAll = true;
			foreach (\$sensitive as \$col) {
				if (api_automation_column_exists(\$col, \$tables)
					|| api_automation_column_exists('h.' . \$col, \$tables)
					|| api_automation_column_exists('h.' . strtoupper(\$col), \$tables)) {
					\$blockedAll = false;
				}
			}

			print json_encode([
				'sensitive_count' => count(\$sensitive),
				'blocked_all'     => \$blockedAll,
				'valid_allowed'   => api_automation_column_exists('h.description', \$tables),
				'wildcard_deny'   => api_automation_column_exists('%', \$tables),
				'sqli_deny'       => api_automation_column_exists('h.hostname; DROP TABLE host', \$tables),
				'query_fields'    => array_keys(get_query_fields('host', ['id'])),
				'filter_secret'   => trim(build_rule_item_filter([[
					'operation' => AUTOMATION_OPER_NULL,
					'field'     => 'h.snmp_password',
					'operator'  => AUTOMATION_OP_BEGINS_WITH,
					'pattern'   => 'secret',
				]])),
				'filter_safe'     => trim(build_rule_item_filter([[
					'operation' => AUTOMATION_OPER_NULL,
					'field'     => 'h.hostname',
					'operator'  => AUTOMATION_OP_BEGINS_WITH,
					'pattern'   => 'core',
				]])),
			]);
		PHP);

		expect($result['sensitive_count'])->toBe(8)
			->and($result['blocked_all'])->toBeTrue()
			->and($result['valid_allowed'])->toBeTrue()
			->and($result['wildcard_deny'])->toBeFalse()
			->and($result['sqli_deny'])->toBeFalse()
			->and($result['query_fields'])->toBe(['h.hostname', 'h.description'])
			->and($result['filter_secret'])->toBe('(1 != 1)')
			->and($result['filter_safe'])->toContain('`h`.`hostname`');
	});

	it('validates column allowlist in create_all_header_nodes()', function () use ($apiSource) {
		$body = automation_reports_function_body($apiSource, 'function create_all_header_nodes(');
		expect($body)->toContain('api_automation_column_exists(');
	});

	it('hardens second-order SQLi in build_graph_object_sql_having(), build_data_query_sql(), and create_dq_graphs(), and escapes tree replacements', function () use ($repoRoot, $apiSource) {
		$apiPath = var_export($repoRoot . '/lib/api_automation.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			define('AUTOMATION_RULE_TYPE_GRAPH_MATCH', 1);
			define('POLLER_VERBOSITY_HIGH', 4);
			\$GLOBALS['mock_fields'] = [];
			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function cacti_log(\$m, \$o = false, \$e = '', \$l = 0) {}
			function sanitize_sql_column(\$c) { return preg_replace('/[^a-zA-Z0-9_.]/', '', (string) \$c); }
			function db_qstr(\$s) { return "'" . str_replace(["\\\\", "'"], ["\\\\\\\\", "\\\\'"], (string) \$s) . "'"; }
			function db_fetch_assoc_prepared(\$sql, \$params = []) {
				if (str_contains(\$sql, 'FROM host_snmp_cache')) {
					return \$GLOBALS['mock_fields'];
				}
				return [];
			}
			require_once {$apiPath};

			\$GLOBALS['mock_fields'] = [
				['field_name' => 'ifDescr'],
				['field_name' => 'bad` OR 1=1 -- '],
				['field_name' => 'a..b'],
				['field_name' => '.leading'],
				['field_name' => 'h.ifName'],
			];
			\$havingMixed = build_graph_object_sql_having(['snmp_query_id' => 1], 'eth0');

			\$GLOBALS['mock_fields'] = [
				['field_name' => 'bad` OR 1=1 -- '],
				['field_name' => ''],
			];
			\$havingOnlyBad = build_graph_object_sql_having(['snmp_query_id' => 1], 'eth0');

			\$GLOBALS['mock_fields'] = [
				['field_name' => "ifDescr' UNION SELECT 1-- "],
			];
			\$dqSql = build_data_query_sql(['id' => 5, 'snmp_query_id' => '9 OR 1=1']);

			print json_encode([
				'having_mixed'    => \$havingMixed,
				'having_only_bad' => \$havingOnlyBad,
				'dq_sql'          => \$dqSql,
			]);
		PHP);

		expect($result['having_mixed'])->toContain('`ifDescr` LIKE')
			->and($result['having_mixed'])->toContain('`h`.`ifName` LIKE')
			->and($result['having_mixed'])->not->toContain('OR 1=1')
			->and($result['having_mixed'])->not->toContain('a..b')
			->and($result['having_mixed'])->not->toContain('leading')
			->and($result['having_only_bad'])->toBe(' HAVING (1 = 0)')
			->and($result['dq_sql'])->toContain("field_name = 'ifDescr\\' UNION SELECT 1-- '")
			->and($result['dq_sql'])->toContain("AS 'ifDescr\\' UNION SELECT 1-- '")
			->and($result['dq_sql'])->toContain('WHERE snmp_query_id=9')
			->and($result['dq_sql'])->not->toContain('WHERE snmp_query_id=9 OR 1=1');

		$createDqBody = automation_reports_function_body($apiSource, 'function create_dq_graphs(');
		expect($createDqBody)->toContain('MAX(CASE WHEN field_name = \' . db_qstr($column) . \' THEN field_value ELSE NULL END) AS \' . db_qstr($column)')
			->and($createDqBody)->toContain('WHERE snmp_query_id=\' . (int) $snmp_query_id')
			->and($createDqBody)->toContain('AND host_id=\' . (int) $host_id');

		$treesBody = automation_reports_function_body($apiSource, 'function display_matching_trees (');
		expect($treesBody)->toContain('html_escape((string) array_shift($replacement))');
	});
});

describe('automation DNS PTR packet parsing and timeout handling', function () use ($repoRoot) {
	$apiSource = file_get_contents($repoRoot . '/lib/api_automation.php');

	it('parses uncompressed and compressed DNS names and stops on cyclic or truncated packets', function () use ($repoRoot) {
		$apiPath = var_export($repoRoot . '/lib/api_automation.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			require_once {$apiPath};

			\$cases = [
				'plain'      => ["\\x03www\\x07example\\x03com\\x00", 0],
				'compressed' => ["\\x07example\\x03com\\x00\\x04host\\xC0\\x00", 13],
				'self_loop'  => ["\\xC0\\x00", 0],
				'two_cycle'  => ["\\xC0\\x02\\xC0\\x00", 0],
				'label_loop' => ["\\x01a\\xC0\\x00", 0],
				'truncated'  => ["\\x0Ashort", 0],
				'short_ptr'  => ["\\xC0", 0],
				'bad_flags'  => ["\\x40bad", 0],
				'empty_name' => ["\\x00", 0],
			];

			\$out = [];
			foreach (\$cases as \$name => [\$pkt, \$pos]) {
				\$out[\$name] = automation_parse_dns_name(\$pkt, \$pos);
			}

			print json_encode(\$out);
		PHP);

		expect($result)->toBe([
			'plain'      => 'WWW.EXAMPLE.COM',
			'compressed' => 'HOST.EXAMPLE.COM',
			'self_loop'  => false,
			'two_cycle'  => false,
			'label_loop' => false,
			'truncated'  => false,
			'short_ptr'  => false,
			'bad_flags'  => false,
			'empty_name' => false,
		]);
	});

	it('checks !empty($info[\'timed_out\']) and decodes unsigned length bytes in DNS helpers', function () use ($apiSource) {
		$dnsBody = automation_reports_function_body($apiSource, 'function automation_get_dns_from_ip(');
		expect($dnsBody)->toContain("!empty(\$info['timed_out'])")
			->and($dnsBody)->not->toContain("isset(\$info['timed_out'])")
			->and($dnsBody)->toContain('automation_parse_dns_name(');

		$parseBody = automation_reports_function_body($apiSource, 'function automation_parse_dns_name(');
		expect($parseBody)->toContain('ord($response[$position])')
			->and($parseBody)->not->toContain("unpack('c'");
	});
});

describe('automation scheduling, templates, and query counting', function () use ($repoRoot) {
	$apiSource = file_get_contents($repoRoot . '/lib/api_automation.php');

	it('handles recur_every <= 0, invalid day_of_week, and stale weekly schedules in api_automation_is_time_to_start()', function () use ($repoRoot) {
		$apiPath = var_export($repoRoot . '/lib/api_automation.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			\$GLOBALS['mock_net'] = [];
			\$GLOBALS['updates']  = [];
			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function db_fetch_row_prepared(\$sql, \$params) { return \$GLOBALS['mock_net']; }
			function db_execute_prepared(\$sql, \$params) { \$GLOBALS['updates'][] = \$params; }
			require_once {$apiPath};

			\$now        = time();
			\$pastDaily  = date('Y-m-d H:i:s', \$now - 86400 * 10);
			\$pastWeekly = date('Y-m-d H:i:s', \$now - 86400 * 45);

			\$GLOBALS['mock_net'] = ['sched_type' => '2', 'recur_every' => 0, 'start_at' => \$pastDaily, 'next_start' => \$pastDaily];
			\$dailyZeroRecur = api_automation_is_time_to_start(1);
			\$dailyNext      = strtotime(\$GLOBALS['updates'][0][0]);

			\$GLOBALS['updates']  = [];
			\$GLOBALS['mock_net'] = ['sched_type' => '3', 'recur_every' => 0, 'start_at' => \$pastDaily, 'next_start' => \$pastDaily, 'day_of_week' => '0,8,invalid'];
			\$weeklyInvalidDays = api_automation_is_time_to_start(2);

			\$GLOBALS['updates']  = [];
			\$GLOBALS['mock_net'] = ['sched_type' => '3', 'recur_every' => 2, 'start_at' => \$pastWeekly, 'next_start' => \$pastWeekly, 'day_of_week' => '2,4'];
			\$weeklyStale = api_automation_is_time_to_start(3);
			\$weeklyNext  = strtotime(\$GLOBALS['updates'][0][0]);

			print json_encode([
				'daily_zero_recur'      => \$dailyZeroRecur,
				'daily_next_in_future'  => \$dailyNext > \$now,
				'weekly_invalid_days'   => \$weeklyInvalidDays,
				'weekly_stale'          => \$weeklyStale,
				'weekly_next_in_future' => \$weeklyNext > \$now,
			]);
		PHP);

		expect($result)->toBe([
			'daily_zero_recur'      => true,
			'daily_next_in_future'  => true,
			'weekly_invalid_days'   => false,
			'weekly_stale'          => true,
			'weekly_next_in_future' => true,
		]);
	});

	it('passes populated $suggested_values in automation_execute_graph_template()', function () use ($apiSource) {
		$body = automation_reports_function_body($apiSource, 'function automation_execute_graph_template(');

		expect($body)->not->toContain('$suggested_vals')
			->and($body)->toContain("\$suggested_values[\$graph_template_id]['custom_data']")
			->and($body)->toContain('create_complete_graph_from_template($graph_template_id, $host_id, array(), $suggested_values)');
	});

	it('scopes automation_match_rule_items cleanup by rule_type in automation_change_tree_rule_leaf_type()', function () use ($apiSource) {
		$body = automation_reports_function_body($apiSource, 'function automation_change_tree_rule_leaf_type(');

		expect($body)->toContain('AND rule_type = ?')
			->and($body)->toContain('AUTOMATION_RULE_TYPE_TREE_MATCH');
	});

	it('does not wrap MySQL REGEXP patterns in literal slashes in automation_find_os()', function () use ($apiSource) {
		$body = automation_reports_function_body($apiSource, 'function automation_find_os(');

		foreach (['sysDescr', 'sysOid', 'sysName'] as $col) {
			expect($body)->not->toContain("CONCAT('/', $col, '/')")
				->and($body)->toContain("$col != '' AND ? REGEXP $col");
		}
	});

	it('uses SQL COUNT(*) instead of full-table PHP fetches and removes the dead host fetch', function () use ($apiSource) {
		$hostsBody = automation_reports_function_body($apiSource, 'function display_matching_hosts(');
		expect($hostsBody)->not->toContain('cacti_sizeof(db_fetch_assoc($rows_query')
			->and($hostsBody)->not->toContain("db_fetch_assoc(\$sql_query . 'WHERE h.deleted = \"\"')")
			->and($hostsBody)->toContain('SELECT COUNT(*)');

		$objectsBody = automation_reports_function_body($apiSource, 'function display_new_graphs(');
		expect($objectsBody)->not->toContain('cacti_sizeof(db_fetch_assoc($rows_query')
			->and($objectsBody)->not->toContain("get_request_var('rows')*(get_request_var('page')-1)")
			->and($objectsBody)->toContain('SELECT COUNT(*) FROM ($rows_query) AS b');

		$treesBody = automation_reports_function_body($apiSource, 'function display_matching_trees (');
		expect($treesBody)->not->toContain('cacti_sizeof(db_fetch_assoc($rows_query')
			->and($treesBody)->toContain('SELECT COUNT(*)');
	});
});

describe('poller_automation discovery, notifications, and task cleanup', function () use ($repoRoot) {
	$pollerSource = file_get_contents($repoRoot . '/poller_automation.php');

	it('uses db_fetch_row_prepared() when loading primary admin details for notifications', function () use ($pollerSource) {
		$body = automation_reports_function_body($pollerSource, 'function reportNetworkStatus(');

		expect($body)->toContain("db_fetch_row_prepared('SELECT email_address AS notification_email, full_name")
			->and($body)->not->toContain("db_fetch_cell_prepared('SELECT email_address AS notification_email, full_name");
	});

	it('scopes clearTask() automation_ips deletion by both pid and network_id', function () use ($pollerSource) {
		$body = automation_reports_function_body($pollerSource, 'function clearTask(');

		expect($body)->toContain('FROM automation_ips')
			->and($body)->toContain('WHERE pid = ?')
			->and($body)->toContain('AND network_id = ?')
			->and($body)->toContain('[$pid, $network_id]');
	});

	it('removes off-by-one dot truncation and preserves NetBIOS hostname in discoverDevices()', function () use ($pollerSource) {
		$body = automation_reports_function_body($pollerSource, 'function discoverDevices(');

		expect($body)->not->toContain("strpos(\$hostname, '.') - 1")
			->and($body)->toContain("strstr(\$hostname, '.', true)")
			->and($body)->toContain('AND (hostname = ? OR hostname = ? OR hostname LIKE ?)')
			->and($body)->toContain("[\$netbios, \$device['ip_address']]")
			->and($body)->toContain("\$device['hostname']      = \$netbios;");
	});
});

describe('reports authorization, scheduling, and tree expansion', function () use ($repoRoot) {
	$reportsSource = file_get_contents($repoRoot . '/lib/reports.php');

	it('blocks unauthorized graphs in reports_add_graphs() before querying graph_local or inserting', function () use ($repoRoot) {
		$reportsPath = var_export($repoRoot . '/lib/reports.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			\$_SESSION['sess_user_id'] = 7;
			\$GLOBALS['messages'] = [];
			\$GLOBALS['queries']  = [];
			\$GLOBALS['allowed']  = [101 => true, 202 => false];

			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function cacti_authorize_resource(\$u, \$id, \$type) { return true; }
			function is_graph_allowed(\$gid, \$uid = 0) { return !empty(\$GLOBALS['allowed'][\$gid]); }
			function raise_message(\$m) { \$GLOBALS['messages'][] = \$m; }
			function db_fetch_cell_prepared(\$sql, \$params) {
				\$GLOBALS['queries'][] = \$sql;
				if (str_contains(\$sql, 'MAX(sequence)')) { return 3; }
				if (str_contains(\$sql, 'host_template_id')) { return 5; }
				return 0;
			}
			function db_fetch_row_prepared(\$sql, \$params) {
				\$GLOBALS['queries'][] = \$sql;
				return ['id' => \$params[0], 'host_id' => 11, 'graph_template_id' => 9];
			}
			function db_execute_prepared(\$sql, \$params) {
				\$GLOBALS['queries'][] = \$sql;
			}
			require_once {$reportsPath};

			\$denied = reports_add_graphs(1, 202, 7, 1);
			\$queriesAfterDenied = count(\$GLOBALS['queries']);
			\$allowed = reports_add_graphs(1, 101, 7, 1);
			\$queriesAfterAllowed = count(\$GLOBALS['queries']);

			print json_encode([
				'denied'                => \$denied,
				'queries_after_denied'  => \$queriesAfterDenied,
				'allowed'               => \$allowed,
				'queries_after_allowed' => \$queriesAfterAllowed,
				'messages'              => \$GLOBALS['messages'],
			]);
		PHP);

		expect($result['denied'])->toBeFalse()
			->and($result['queries_after_denied'])->toBe(0)
			->and($result['allowed'])->toBeTrue()
			->and($result['queries_after_allowed'])->toBeGreaterThan(0)
			->and($result['messages'])->toContain('reports_graph_not_found');
	});

	it('checks is_device_allowed() instead of is_tree_allowed() for REPORTS_ITEM_HOST', function () use ($reportsSource) {
		$body = automation_reports_function_body($reportsSource, 'function reports_generate_html(');

		expect($body)->toContain("is_device_allowed(\$item['host_id'], \$report['user_id'])")
			->and($body)->not->toContain("is_tree_allowed(\$item['host_id']");
	});

	it('parses arbitrary-length <GRAPH:id:timespan> tags and computes monthly-weekday and stale intervals accurately', function () use ($repoRoot) {
		$reportsPath = var_export($repoRoot . '/lib/reports.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			define('POLLER_VERBOSITY_NONE', 1);
			define('POLLER_VERBOSITY_MEDIUM', 3);
			define('REPORTS_DEBUG', 0);
			define('REPORTS_SCHED_INTVL_MINUTE', 10);
			define('REPORTS_SCHED_INTVL_HOUR', 11);
			define('REPORTS_SCHED_INTVL_DAY', 1);
			define('REPORTS_SCHED_INTVL_WEEK', 2);
			define('REPORTS_SCHED_INTVL_MONTH_DAY', 3);
			define('REPORTS_SCHED_INTVL_MONTH_WEEKDAY', 4);
			define('REPORTS_SCHED_INTVL_YEAR', 5);
			date_default_timezone_set('UTC');
			require_once {$reportsPath};

			\$jan31    = mktime(9, 0, 0, 1, 31, 2030);
			\$nowJan   = mktime(8, 0, 0, 1, 1, 2030);
			\$febNext  = reports_interval_start((string) REPORTS_SCHED_INTVL_MONTH_WEEKDAY, 1, 120, \$jan31, \$nowJan);

			\$stale     = mktime(8, 30, 0, 1, 1, 2030);
			\$nowStale  = mktime(14, 15, 0, 1, 5, 2030);
			\$staleNext = reports_interval_start(REPORTS_SCHED_INTVL_DAY, 1, 0, \$stale, \$nowStale);

			print json_encode([
				'parsed'     => reports_parse_graph_tags('<GRAPH:1234567890:15> text <GRAPH:7:1> <GRAPH:9999999:24> <GRAPH:broken'),
				'feb_next'   => date('Y-m-d H:i:s', \$febNext),
				'stale_next' => date('Y-m-d H:i:s', \$staleNext),
				'stale_gt'   => \$staleNext > \$nowStale,
				'unknown'    => reports_interval_start(999, 1, 0, \$stale, \$nowStale),
			]);
		PHP);

		expect($result['parsed'])->toBe([
			'1234567890:15' => '1234567890',
			'7:1'           => '7',
			'9999999:24'    => '9999999',
		])
			->and($result['feb_next'])->toBe('2030-02-28 09:02:00')
			->and($result['stale_next'])->toBe('2030-01-06 08:30:00')
			->and($result['stale_gt'])->toBeTrue()
			->and($result['unknown'])->toBe(0);
	});

	it('fixes $graph_templates[0], hoisted $sql_where, $snmp_index_to_graph reset, and double-rendering', function () use ($reportsSource) {
		$deviceBody = automation_reports_function_body($reportsSource, 'function reports_expand_device(');
		expect($deviceBody)->toContain("\$graph_templates[0] = __('(No Graph Template)')")
			->and($deviceBody)->not->toContain('array_push($graph_templates')
			->and($deviceBody)->not->toContain("\$sql_where .= ' AND title_cache '");

		$treeBody = automation_reports_function_body($reportsSource, 'function reports_expand_tree(');
		$key0Pos  = strpos($treeBody, "\$graph_templates[0] = __('(No Graph Template)')");
		$permPos  = strpos($treeBody, 'is_graph_template_allowed($id, $user)');

		expect($key0Pos)->not->toBeFalse()
			->and($permPos)->not->toBeFalse()
			->and($key0Pos < $permPos)->toBeTrue()
			->and($treeBody)->not->toContain('array_push($graph_templates')
			->and($treeBody)->toContain('$snmp_index_to_graph = [];')
			->and($treeBody)->toContain('$nested_graphs = [];')
			->and($treeBody)->toContain('reports_graph_area($nested_graphs,');
	});

	it('converts PNG streams to JPEG and GIF in memory without /tmp scratch files and avoids double-escaping raise_message() arguments', function () use ($repoRoot, $reportsSource) {
		$reportsPath = var_export($repoRoot . '/lib/reports.php', true);

		expect($reportsSource)->not->toContain("'/tmp/' . time()")
			->and($reportsSource)->not->toContain('imagedestroy(');

		$addDevBody = automation_reports_function_body($reportsSource, 'function reports_add_devices(');
		expect($addDevBody)->toContain("__('Device \\'%s\\' successfully added to Report.', \$description)")
			->and($addDevBody)->toContain("__('Device \\'%s\\' not added to Report as it already exists on report.', \$description)")
			->and($addDevBody)->not->toContain('__esc(');

		$result = automation_reports_run_isolated(<<<PHP
			require_once {$reportsPath};

			if (!function_exists('imagecreate') || !function_exists('imagepng')) {
				print json_encode(['gd' => false]);
				exit(0);
			}

			\$before = glob('/tmp/*.png') ?: [];

			\$src = imagecreate(16, 16);
			imagecolorallocate(\$src, 20, 40, 60);
			ob_start();
			imagepng(\$src);
			\$validPng = (string) ob_get_clean();
			unset(\$src);

			\$jpegValid   = png2jpeg(\$validPng);
			\$gifValid    = png2gif(\$validPng);
			\$jpegInvalid = png2jpeg('not a png payload');
			\$gifInvalid  = png2gif(\$jpegValid);
			\$jpegEmpty   = png2jpeg('');
			\$gifEmpty    = png2gif('');

			\$after = glob('/tmp/*.png') ?: [];

			print json_encode([
				'gd'            => true,
				'no_tmp_files'  => \$before === \$after,
				'jpeg_magic'    => substr(\$jpegValid, 0, 3) === "\\xFF\\xD8\\xFF",
				'gif_magic'     => str_starts_with(\$gifValid, 'GIF8'),
				'invalid_jpeg'  => substr(\$jpegInvalid, 0, 3) === "\\xFF\\xD8\\xFF",
				'non_png_gif'   => str_starts_with(\$gifInvalid, 'GIF8'),
				'empty_jpeg'    => \$jpegEmpty,
				'empty_gif'     => \$gifEmpty,
			]);
		PHP);

		if ($result['gd']) {
			expect($result['no_tmp_files'])->toBeTrue()
				->and($result['jpeg_magic'])->toBeTrue()
				->and($result['gif_magic'])->toBeTrue()
				->and($result['invalid_jpeg'])->toBeTrue()
				->and($result['non_png_gif'])->toBeTrue()
				->and($result['empty_jpeg'])->toBe('')
				->and($result['empty_gif'])->toBe('');
		}
	});
});

describe('html_reports validation, permissions, and pagination', function () use ($repoRoot) {
	$htmlReportsSource = file_get_contents($repoRoot . '/lib/html_reports.php');

	it('filters graph_local by host_id instead of id when validating graph_template_id', function () use ($htmlReportsSource) {
		expect($htmlReportsSource)->toContain("WHERE graph_template_id = ?\n\t\t\t\t\t\t\tAND host_id = ?");
	});

	it('includes ? query delimiter and encodes query parameters in html_nav_bar() pagination URL', function () use ($htmlReportsSource) {
		expect($htmlReportsSource)->toContain("html_nav_bar(get_reports_page() . '?filter=' . rawurlencode((string) get_request_var('filter')) . '&host_id=' . (int) get_request_var('host_id')")
			->and($htmlReportsSource)->not->toContain("html_nav_bar(get_reports_page() . 'filter='");
	});

	it('allows realm 21 reports administrators in reports_send()', function () use ($htmlReportsSource) {
		$body = automation_reports_function_body($htmlReportsSource, 'function reports_send(');

		expect($body)->toContain('is_realm_allowed(21)');
	});
});

describe('reports standalone graph permissions', function () use ($repoRoot) {
	it('keeps an allowed graph without a template when the report owner can see no graph templates', function () use ($repoRoot) {
		$child = <<<'PHP'
			$source = file_get_contents(__REPORTS__);
			$dir    = sys_get_temp_dir() . '/cacti-report-standalone-' . getmypid();
			@mkdir($dir);
			foreach (['global_arrays.php', 'data_query.php', 'html_tree.php', 'html_utility.php'] as $file) {
				file_put_contents("$dir/$file", "<?php\n");
			}

			define('CACTI_PATH_INCLUDE', $dir);
			define('CACTI_PATH_LIBRARY', $dir);
			define('REPORTS_OUTPUT_STDOUT', 1);
			define('HOST_GROUPING_GRAPH_TEMPLATE', 1);
			define('HOST_GROUPING_DATA_QUERY_INDEX', 2);
			$config    = ['include_path' => $dir, 'library_path' => $dir];
			$alignment = [1 => 'left'];

			function __($text, ...$args) { return $text; }
			function html_escape($text) { return htmlspecialchars((string) $text); }
			function read_user_setting($name, $default = false) { return 0; }
			function get_timespan(&$span, $time, $timespan, $first) { $span = ['begin_now' => 0, 'end_now' => 0]; }
			function db_qstr_rlike($regex) { return "RLIKE ''"; }
			function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
			function array_rekey($rows, $key, $value) {
				$out = [];
				foreach ($rows as $row) {
					$out[$row[$key]] = $row[$value];
				}
				return $out;
			}
			function necturally_sort_graphs($a, $b) { return strnatcasecmp($a['title_cache'], $b['title_cache']); }
			function reports_graph_area($graphs, ...$rest) { return 'GRAPHS[' . implode(',', array_column($graphs, 'local_graph_id')) . ']'; }
			function is_device_allowed($id, $user = 0) { return true; }
			function is_graph_allowed($id, $user = 0) { return (int) $id === 101; }

			/* mirrors get_allowed_graph_templates(): ID 0 asks whether any real template is visible */
			function is_graph_template_allowed($id, $user = 0) {
				return $id > 0 ? in_array((int) $id, $GLOBALS['visible_templates'], true) : count($GLOBALS['visible_templates']) > 0;
			}

			function db_fetch_cell_prepared($sql, $params = []) {
				if (str_contains($sql, 'SELECT host_id')) { return 5; }
				if (str_contains($sql, 'h.description')) { return 'router'; }
				return '';
			}
			function db_fetch_assoc_prepared($sql, $params = []) {
				if (str_contains($sql, 'graph_templates AS gt')) { return []; }
				if (str_contains($sql, 'FROM graph_tree_items')) {
					return [['id' => 10, 'local_graph_id' => 0, 'host_id' => 5, 'host_grouping_type' => HOST_GROUPING_GRAPH_TEMPLATE, 'title' => '']];
				}
				if (str_contains($sql, 'gl.graph_template_id = ?') && (int) $params[0] === 0) {
					return [['local_graph_id' => 101, 'title_cache' => 'Allowed'], ['local_graph_id' => 102, 'title_cache' => 'Denied']];
				}
				return [];
			}
			function db_fetch_assoc($sql) { return []; }
			function db_fetch_row($sql) { return []; }
			function db_fetch_cell($sql) { return ''; }

			foreach (['reports_expand_device', 'reports_expand_tree'] as $function) {
				preg_match('/^function ' . $function . ' ?\(.*?^\}$/ms', $source, $match);
				eval($match[0]);
			}

			$GLOBALS['visible_templates'] = [];
			$report = ['user_id' => 7];
			$item   = ['graph_template_id' => -1, 'graph_name_regexp' => '', 'timespan' => 0, 'align' => 1, 'font_size' => 10, 'tree_id' => 1, 'branch_id' => 10, 'tree_cascade' => 'on'];

			$result = [
				'device' => reports_expand_device($report, $item, 5, REPORTS_OUTPUT_STDOUT, true, 'classic'),
				'tree'   => reports_expand_tree($report, $item, 10, REPORTS_OUTPUT_STDOUT, true, 'classic', false),
			];

			array_map('unlink', glob("$dir/*.php"));
			rmdir($dir);

			echo json_encode($result);
			PHP;

		$result = automation_reports_run_isolated(str_replace('__REPORTS__', var_export($repoRoot . '/lib/reports.php', true), $child));

		expect($result['device'])->toContain('GRAPHS[101]')
			->and($result['device'])->not->toContain('102')
			->and($result['tree'])->toContain('GRAPHS[101]')
			->and($result['tree'])->not->toContain('102');
	});
});
