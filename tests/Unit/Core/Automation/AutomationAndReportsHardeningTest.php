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
 * Automation and reports hardening (port of #9021): credential columns are
 * refused in automation rules, DNS PTR names are parsed with bounded pointer
 * traversal, schedules can not loop forever or land in the past, automation
 * templates match their regular expressions again, and reports check graph
 * and device permissions.
 */

$repoRoot = dirname(__DIR__, 4);

function automation_reports_function_body(string $source, string $needle) : string {
	$start = strpos($source, $needle);
	expect($start)->not->toBeFalse("Missing expected symbol: $needle");

	$end = strpos($source, "\nfunction ", $start + strlen($needle));

	return substr($source, $start, $end !== false ? $end - $start : strlen($source) - $start);
}

/**
 * Execute a self-contained PHP snippet in an isolated child process so the
 * library files are exercised directly with stubbed database helpers and
 * without function redeclaration conflicts against the test bootstrap.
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

	$decoded = json_decode((string) $stdout, true);
	expect($decoded)->toBeArray("Expected JSON output, got: $stdout (stderr: $stderr)");

	return $decoded;
}

/**
 * Stubs shared by the isolated api_automation.php snippets.
 */
function automation_reports_automation_stubs(string $repoRoot) : string {
	$constants = var_export($repoRoot . '/include/global_constants.php', true);

	return <<<PHP
		require_once {$constants};
		\$automation_oper     = [0 => '', 1 => 'AND', 2 => 'OR', 3 => '(', 4 => ')'];
		\$automation_op_array = [
			'op'     => [AUTOMATION_OP_CONTAINS => 'LIKE'],
			'binary' => [AUTOMATION_OP_CONTAINS => true],
			'pre'    => [AUTOMATION_OP_CONTAINS => '%'],
			'post'   => [AUTOMATION_OP_CONTAINS => '%'],
		];
		\$GLOBALS['mock_fields']  = [];
		\$GLOBALS['mock_params']  = [];
		function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
		function cacti_log(\$m, \$o = false, \$e = '', \$l = 0) {}
		function cacti_strtoupper(string \$s) : string { return strtoupper(\$s); }
		function db_column_exists(\$table, \$col) { return \$table === 'host' && in_array(\$col, ['hostname', 'description', 'snmp_community', 'snmp_password'], true); }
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
		function db_fetch_assoc_prepared(\$sql, \$params = []) {
			\$GLOBALS['mock_params'][] = \$params;
			return str_contains(\$sql, 'FROM host_snmp_cache') ? \$GLOBALS['mock_fields'] : [];
		}
		function array_rekey(\$arr, \$k, \$v) {
			\$out = [];
			foreach (\$arr as \$row) { \$out[\$row[\$k]] = \$row[\$v]; }
			return \$out;
		}
		function sanitize_sql_column(string \$c, string \$default = 'id') : string {
			\$r = preg_replace('/[^a-zA-Z0-9_().]/', '', \$c) ?? '';
			return \$r === '' ? \$default : \$r;
		}
		function db_qstr(\$s) { return "'" . addslashes((string) \$s) . "'"; }
		function cacti_strtolower(string \$s) : string { return strtolower(\$s); }
		PHP;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('allowed', 'messages', 'mock_fields', 'mock_params', 'queries', 'updates', 'visible_templates');
});

describe('automation credential column filtering', function () use ($repoRoot): void {
	it('refuses all eight SNMP credential columns in api_automation_column_exists(), get_query_fields(), and build_rule_item_filter()', function () use ($repoRoot): void {
		$apiPath = var_export($repoRoot . '/lib/api_automation.php', true);
		$stubs   = automation_reports_automation_stubs($repoRoot);

		$result = automation_reports_run_isolated(<<<PHP
			{$stubs}
			require_once {$apiPath};

			\$tables     = ['host', 'host_template'];
			\$sensitive  = api_automation_sensitive_host_columns();
			\$blockedAll = true;

			foreach (\$sensitive as \$col) {
				if (api_automation_column_exists(\$col, \$tables)
					|| api_automation_column_exists('h.' . \$col, \$tables)
					|| api_automation_column_exists('h.' . strtoupper(\$col), \$tables)) {
					\$blockedAll = false;
				}
			}

			\$rule = function (string \$field, string \$pattern) {
				return trim(build_rule_item_filter([[
					'operation' => AUTOMATION_OPER_NULL,
					'field'     => \$field,
					'operator'  => AUTOMATION_OP_CONTAINS,
					'pattern'   => \$pattern,
				]]));
			};

			print json_encode([
				'sensitive_count' => count(\$sensitive),
				'blocked_all'     => \$blockedAll,
				'valid_allowed'   => api_automation_column_exists('h.description', \$tables),
				'alias_allowed'   => api_automation_column_exists('host_template_name', \$tables),
				'wildcard_deny'   => api_automation_column_exists('%', \$tables),
				'sqli_deny'       => api_automation_column_exists('h.hostname; DROP TABLE host', \$tables),
				'query_fields'    => array_keys(get_query_fields('host', ['id'])),
				'filter_secret'   => \$rule('h.snmp_password', 'secret'),
				'filter_upper'    => \$rule('h.SNMP_Community', 'public'),
				'filter_safe'     => \$rule('h.hostname', 'core'),
			]);
		PHP);

		expect($result['sensitive_count'])->toBe(8)
			->and($result['blocked_all'])->toBeTrue()
			->and($result['valid_allowed'])->toBeTrue()
			->and($result['alias_allowed'])->toBeTrue()
			->and($result['wildcard_deny'])->toBeFalse()
			->and($result['sqli_deny'])->toBeFalse()
			->and($result['query_fields'])->toBe(['h.hostname', 'h.description'])
			->and($result['filter_secret'])->toBe('1 = 0')
			->and($result['filter_upper'])->toBe('1 = 0')
			->and($result['filter_safe'])->toBe("`h`.`hostname` LIKE '%core%'");
	});

	it('casts the data query id in build_data_query_sql() and binds it in get_field_names()', function () use ($repoRoot): void {
		$apiPath = var_export($repoRoot . '/lib/api_automation.php', true);
		$stubs   = automation_reports_automation_stubs($repoRoot);

		$result = automation_reports_run_isolated(<<<PHP
			{$stubs}
			require_once {$apiPath};

			\$GLOBALS['mock_fields'] = [['field_name' => 'ifDescr']];
			\$sql = build_data_query_sql(['id' => 5, 'snmp_query_id' => '9 OR 1=1']);

			print json_encode([
				'sql'    => \$sql,
				'params' => \$GLOBALS['mock_params'][0],
			]);
		PHP);

		expect($result['sql'])->toContain('WHERE snmp_query_id = 9')
			->and($result['sql'])->not->toContain('OR 1=1')
			->and($result['params'])->toBe([9]);
	});
});

describe('automation DNS PTR packet parsing and timeout handling', function () use ($repoRoot): void {
	$apiSource = (string) file_get_contents($repoRoot . '/lib/api_automation.php');

	it('parses uncompressed and compressed DNS names and stops on cyclic or truncated packets', function () use ($repoRoot): void {
		$apiPath = var_export($repoRoot . '/lib/api_automation.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			function cacti_strtoupper(string \$s) : string { return strtoupper(\$s); }
			require_once {$apiPath};

			\$cases = [
				'plain'      => ["\\x03www\\x07example\\x03com\\x00", 0],
				'compressed' => ["\\x07example\\x03com\\x00\\x04host\\xC0\\x00", 13],
				'long_label' => ["\\x80" . str_repeat('a', 128) . "\\x00", 0],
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
			'long_label' => false,
			'self_loop'  => false,
			'two_cycle'  => false,
			'label_loop' => false,
			'truncated'  => false,
			'short_ptr'  => false,
			'bad_flags'  => false,
			'empty_name' => false,
		]);
	});

	it('treats only a real timeout as timed out and hands the answer to the bounded parser', function () use ($apiSource): void {
		$body = automation_reports_function_body($apiSource, 'function automation_get_dns_from_ip(');

		expect($body)->toContain("!empty(\$info['timed_out'])")
			->and($body)->toContain('automation_parse_dns_name(')
			->and($body)->not->toContain("unpack('c'");
	});
});

describe('scheduler recurrence guards', function () use ($repoRoot): void {
	it('handles recur_every <= 0, invalid day_of_week, and stale weekly schedules in api_scheduler_is_time_to_start()', function () use ($repoRoot): void {
		$constants = var_export($repoRoot . '/include/global_constants.php', true);
		$path      = var_export($repoRoot . '/lib/api_scheduler.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			require_once {$constants};
			\$GLOBALS['updates'] = [];
			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function db_execute_prepared(\$sql, \$params) { \$GLOBALS['updates'][] = \$params; return true; }
			require_once {$path};

			\$now        = time();
			\$pastDaily  = date('Y-m-d H:i:s', \$now - 86400 * 10);
			\$pastWeekly = date('Y-m-d H:i:s', \$now - 86400 * 45);

			\$hourlyZeroRecur = api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_HOURLY, 'recur_every' => 0, 'start_at' => \$pastDaily, 'next_start' => \$pastDaily]);
			\$hourlyNext      = strtotime(\$GLOBALS['updates'][0][0]);

			\$GLOBALS['updates'] = [];
			\$dailyZeroRecur     = api_scheduler_is_time_to_start(['id' => 1, 'sched_type' => SCHEDULE_DAILY, 'recur_every' => 0, 'start_at' => \$pastDaily, 'next_start' => \$pastDaily]);
			\$dailyNext          = strtotime(\$GLOBALS['updates'][0][0]);

			\$GLOBALS['updates'] = [];
			\$weeklyInvalidDays  = api_scheduler_is_time_to_start(['id' => 2, 'sched_type' => SCHEDULE_WEEKLY, 'recur_every' => 0, 'start_at' => \$pastDaily, 'next_start' => \$pastDaily, 'day_of_week' => '0,8,invalid']);
			\$weeklyInvalidWrite = count(\$GLOBALS['updates']);

			\$GLOBALS['updates'] = [];
			\$weeklyStale        = api_scheduler_is_time_to_start(['id' => 3, 'sched_type' => SCHEDULE_WEEKLY, 'recur_every' => 2, 'start_at' => \$pastWeekly, 'next_start' => \$pastWeekly, 'day_of_week' => '2,4']);
			\$weeklyNext         = strtotime(\$GLOBALS['updates'][0][0]);

			print json_encode([
				'hourly_zero_recur'     => \$hourlyZeroRecur,
				'hourly_next_in_future' => \$hourlyNext > \$now,
				'daily_zero_recur'      => \$dailyZeroRecur,
				'daily_next_in_future'  => \$dailyNext > \$now,
				'weekly_invalid_days'   => \$weeklyInvalidDays,
				'weekly_invalid_write'  => \$weeklyInvalidWrite,
				'weekly_stale'          => \$weeklyStale,
				'weekly_next_in_future' => \$weeklyNext > \$now,
			]);
		PHP);

		expect($result)->toBe([
			'hourly_zero_recur'     => true,
			'hourly_next_in_future' => true,
			'daily_zero_recur'      => true,
			'daily_next_in_future'  => true,
			'weekly_invalid_days'   => false,
			'weekly_invalid_write'  => 0,
			'weekly_stale'          => true,
			'weekly_next_in_future' => true,
		]);
	});
});

describe('automation templates, tree rules, and query counting', function () use ($repoRoot): void {
	$apiSource = (string) file_get_contents($repoRoot . '/lib/api_automation.php');

	it('passes the populated $suggested_values in automation_execute_graph_template()', function () use ($apiSource): void {
		$body = automation_reports_function_body($apiSource, 'function automation_execute_graph_template(');

		expect($body)->not->toContain('$suggested_vals')
			->and($body)->toContain("\$suggested_values[\$graph_template_id]['custom_data']")
			->and($body)->toContain('automation_create_graph($host_id, $graph_template_id, [], $suggested_values)');

		// automation_create_graph() serializes creation per device and forwards the same values
		$create = automation_reports_function_body($apiSource, 'function automation_create_graph(');

		expect($create)->toContain('create_complete_graph_from_template($graph_template_id, $host_id, $snmp_query_array, $suggested_values,');
	});

	it('scopes automation_match_rule_items cleanup by rule_type in automation_change_tree_rule_leaf_type()', function () use ($apiSource): void {
		$body = automation_reports_function_body($apiSource, 'function automation_change_tree_rule_leaf_type(');

		expect(substr_count($body, 'AND rule_type = ?'))->toBe(2)
			->and(substr_count($body, 'AUTOMATION_RULE_TYPE_TREE_MATCH'))->toBe(2);
	});

	it('does not wrap MySQL REGEXP patterns in literal slashes in automation_find_os()', function () use ($apiSource): void {
		$body = automation_reports_function_body($apiSource, 'function automation_find_os(');

		foreach (['sysDescr', 'sysOid', 'sysName'] as $col) {
			expect($body)->not->toContain("CONCAT('/', $col, '/')")
				->and($body)->toContain("($col != '' AND ? REGEXP $col)");
		}
	});

	it('counts matching rows in SQL instead of fetching every row into PHP', function () use ($apiSource): void {
		foreach (['function display_matching_hosts(', 'function display_new_graphs(', 'function display_matching_trees(', 'function automation_get_matching_device_sql('] as $needle) {
			$body = automation_reports_function_body($apiSource, $needle);

			expect($body)->not->toContain('cacti_sizeof(db_fetch_assoc($rows_query')
				->and($body)->not->toContain("cacti_sizeof(db_fetch_assoc(\$details['rows_query']");
		}

		$newGraphs = automation_reports_function_body($apiSource, 'function display_new_graphs(');

		expect($newGraphs)->toContain('SELECT COUNT(*) FROM (')
			->and($newGraphs)->not->toContain("gfrv('rows') * (gfrv('page') - 1)");
	});

	it('escapes the tree rule source field in the display_matching_trees() header', function () use ($apiSource): void {
		$body = automation_reports_function_body($apiSource, 'function display_matching_trees(');

		expect($body)->toContain("'display' => htmle(\$item['field'])");
	});
});

describe('poller_automation discovery, notifications, and task cleanup', function () use ($repoRoot): void {
	$pollerSource = (string) file_get_contents($repoRoot . '/poller_automation.php');

	it('uses db_fetch_row_prepared() when loading primary admin details for notifications', function () use ($pollerSource): void {
		$body = automation_reports_function_body($pollerSource, 'function reportNetworkStatus(');

		expect($body)->toContain("db_fetch_row_prepared('SELECT email_address AS notification_email, full_name")
			->and($body)->not->toContain("db_fetch_cell_prepared('SELECT email_address AS notification_email, full_name");
	});

	it('scopes clearTask() automation_ips deletion by both pid and network_id', function () use ($pollerSource): void {
		$body = automation_reports_function_body($pollerSource, 'function clearTask(');

		expect($body)->toMatch('/FROM automation_ips\s+WHERE pid = \?\s+AND network_id = \?\',\s+\[\$pid, \$network_id\]/');
	});

	it('removes off-by-one dot truncation and preserves the NetBIOS hostname in discoverDevices()', function () use ($pollerSource): void {
		$body = automation_reports_function_body($pollerSource, 'function discoverDevices(');

		expect($body)->not->toContain("strpos((string) \$hostname, '.') - 1")
			->and($body)->toContain("strstr(\$hostname, '.', true)")
			->and($body)->toContain('AND (hostname = ? OR hostname = ? OR hostname LIKE ?)')
			->and(substr_count($body, "[\$netbios, \$device['ip_address']]"))->toBe(2)
			->and(substr_count($body, "\$device['hostname']      = \$netbios;"))->toBe(2);
	});
});

describe('reports authorization, scheduling, and tree expansion', function () use ($repoRoot): void {
	$reportsSource = (string) file_get_contents($repoRoot . '/lib/reports.php');

	it('blocks unauthorized graphs in reports_add_graphs() before querying graph_local or inserting', function () use ($repoRoot): void {
		$constants   = var_export($repoRoot . '/include/global_constants.php', true);
		$reportsPath = var_export($repoRoot . '/lib/reports.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			require_once {$constants};
			\$_SESSION[SESS_USER_ID] = 7;
			\$GLOBALS['messages'] = [];
			\$GLOBALS['queries']  = [];
			\$GLOBALS['allowed']  = [101 => true, 202 => false];

			function cacti_sizeof(\$v) { return is_array(\$v) ? count(\$v) : 0; }
			function is_graph_allowed(int \$gid, int \$uid = 0) : bool { return !empty(\$GLOBALS['allowed'][\$gid]); }
			function raise_message(\$m) { \$GLOBALS['messages'][] = \$m; }
			function db_fetch_cell_prepared(\$sql, \$params) {
				if (str_contains(\$sql, 'SELECT user_id')) { return 7; }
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
				return true;
			}
			require_once {$reportsPath};

			\$denied             = reports_add_graphs(1, 202, 1, '1');
			\$queriesAfterDenied = count(\$GLOBALS['queries']);
			\$allowed            = reports_add_graphs(1, 101, 1, '1');

			print json_encode([
				'denied'               => \$denied,
				'queries_after_denied' => \$queriesAfterDenied,
				'allowed'              => \$allowed,
				'inserted'             => cacti_sizeof(preg_grep('/INSERT INTO reports_items/', \$GLOBALS['queries'])),
				'messages'             => \$GLOBALS['messages'],
			]);
		PHP);

		expect($result['denied'])->toBeFalse()
			->and($result['queries_after_denied'])->toBe(0)
			->and($result['allowed'])->toBeTrue()
			->and($result['inserted'])->toBe(1)
			->and($result['messages'])->toBe(['reports_graph_not_found']);
	});

	it('checks is_device_allowed() instead of is_tree_allowed() for REPORTS_ITEM_HOST', function () use ($reportsSource): void {
		$body = automation_reports_function_body($reportsSource, 'function reports_generate_html(');

		expect($body)->toContain("is_device_allowed(\$item['host_id'], \$report['user_id'])")
			->and($body)->not->toContain("is_tree_allowed(\$item['host_id']");
	});

	it('parses arbitrary-length <GRAPH:id:timespan> tags and computes monthly-weekday and stale intervals accurately', function () use ($repoRoot): void {
		$constants   = var_export($repoRoot . '/include/global_constants.php', true);
		$reportsPath = var_export($repoRoot . '/lib/reports.php', true);

		$result = automation_reports_run_isolated(<<<PHP
			require_once {$constants};
			define('REPORTS_DEBUG', 0);
			date_default_timezone_set('UTC');
			function cacti_log(\$m, \$o = false, \$e = '', \$l = 0) {}
			require_once {$reportsPath};

			\$jan31   = mktime(9, 0, 0, 1, 31, 2030);
			\$nowJan  = mktime(8, 0, 0, 1, 1, 2030);
			\$febNext = reports_interval_start(REPORTS_SCHED_INTVL_MONTH_WEEKDAY, 1, 120, \$jan31, \$nowJan);

			\$stale     = mktime(8, 30, 0, 1, 1, 2030);
			\$nowStale  = mktime(14, 15, 0, 1, 5, 2030);
			\$staleNext = reports_interval_start(REPORTS_SCHED_INTVL_DAY, 1, 0, \$stale, \$nowStale);

			print json_encode([
				'parsed'     => reports_parse_graph_tags('<GRAPH:1234567890:15> text <GRAPH:7:1> <GRAPH:9999999:24> <GRAPH:7:1> <GRAPH:broken'),
				'leading'    => reports_parse_graph_tags('<GRAPH:5:3>'),
				'not_string' => reports_parse_graph_tags(null),
				'feb_next'   => date('Y-m-d H:i:s', \$febNext),
				'stale_next' => date('Y-m-d H:i:s', \$staleNext),
				'unknown'    => reports_interval_start(999, 1, 0, \$stale, \$nowStale),
			]);
		PHP);

		expect($result['parsed'])->toBe([
			'1234567890:15' => '1234567890',
			'7:1'           => '7',
			'9999999:24'    => '9999999',
		])
			->and($result['leading'])->toBe(['5:3' => '5'])
			->and($result['not_string'])->toBe([])
			->and($result['feb_next'])->toBe('2030-02-28 09:02:00')
			->and($result['stale_next'])->toBe('2030-01-06 08:30:00')
			->and($result['unknown'])->toBe(0);
	});

	it('hoists the title regexp, filters the untemplated bucket, resets $snmp_index_to_graph, and avoids double-rendering', function () use ($reportsSource): void {
		$deviceBody = automation_reports_function_body($reportsSource, 'function reports_expand_device(');

		expect($deviceBody)->not->toContain("\$sql_where .= ' AND title_cache REGEXP '");

		$treeBody = automation_reports_function_body($reportsSource, 'function reports_expand_tree(');
		$key0Pos  = strpos($treeBody, "\$graph_templates[0] = __('(No Graph Template)')");
		$permPos  = strpos($treeBody, 'is_graph_template_allowed($id, $user)');

		expect($key0Pos)->not->toBeFalse()
			->and($permPos)->not->toBeFalse()
			->and($key0Pos < $permPos)->toBeTrue()
			->and($treeBody)->toContain('$snmp_index_to_graph = [];')
			->and($treeBody)->toContain('$nested_graphs = [];')
			->and($treeBody)->toContain('reports_graph_area($nested_graphs,');
	});
});

describe('html_reports validation, permissions, and pagination', function () use ($repoRoot): void {
	$htmlReportsSource = (string) file_get_contents($repoRoot . '/lib/html_reports.php');

	it('filters graph_local by host_id instead of id when validating graph_template_id', function () use ($htmlReportsSource): void {
		expect($htmlReportsSource)->toMatch('/WHERE graph_template_id = \?\s+AND host_id = \?\',\s+\[grv\(\'graph_template_id\'\), grv\(\'host_id\'\)\]/')
			->and($htmlReportsSource)->not->toMatch('/WHERE graph_template_id = \?\s+AND id = \?\',\s+\[grv\(\'graph_template_id\'\), grv\(\'host_id\'\)\]/');
	});

	it('includes the ? query delimiter and encodes the filter in the pagination URL', function () use ($htmlReportsSource): void {
		expect($htmlReportsSource)->toContain("html_nav_bar(get_reports_page() . '?filter=' . rawurlencode((string) grv('filter'))")
			->and($htmlReportsSource)->not->toContain("html_nav_bar(get_reports_page() . 'filter='");
	});

	it('allows reports administrators in reports_send()', function () use ($htmlReportsSource, $repoRoot): void {
		$body = automation_reports_function_body($htmlReportsSource, 'function reports_send(');

		// reports_send() asks the shared ownership check, which admits realm 21
		$check = automation_reports_function_body((string) file_get_contents($repoRoot . '/lib/reports.php'), 'function reports_owner_authorized(');

		expect($body)->toContain('reports_owner_authorized($report[\'user_id\'])')
			->and($check)->toContain('is_realm_allowed(21)');
	});
});

describe('reports standalone graph permissions', function () use ($repoRoot): void {
	it('keeps an allowed graph without a template when the report owner can see no graph templates', function () use ($repoRoot): void {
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
			function htmle($text) { return htmlspecialchars((string) $text); }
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

afterEach(function () : void {
	$this->restoreGlobals();
});
