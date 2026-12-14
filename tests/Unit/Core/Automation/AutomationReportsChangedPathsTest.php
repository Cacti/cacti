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
 * Drives the scheduling, report interval, DNS parsing and automation matching
 * fixes from #9021 in this process, against an in-memory database where SQL is
 * involved. AutomationAndReportsHardeningTest runs its cases in child
 * processes; these exercise the same functions where coverage can see them.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/database.php';
require_once dirname(__DIR__, 4) . '/lib/functions.php';
require_once dirname(__DIR__, 4) . '/lib/api_scheduler.php';
require_once dirname(__DIR__, 4) . '/lib/time.php';
require_once dirname(__DIR__, 4) . '/lib/reports.php';
require_once dirname(__DIR__, 4) . '/lib/api_automation.php';

if (!defined('CACTI_PATH_LOG')) {
	define('CACTI_PATH_LOG', sys_get_temp_dir());
}

/**
 * Runs $body with the default database session on an in-memory database that
 * understands the MySQL REGEXP operator and CONCAT() used by automation.
 *
 * @param array    $schema SQL statements that create and fill the tables.
 * @param callable $body   Receives the connection.
 */
function automation_changed_paths_database(array $schema, callable $body) : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$session = "$database_hostname:$database_port:$database_default";
	$prior   = $database_sessions[$session] ?? null;
	$conn    = new FakeMySQLPDO();

	// SQLite rewrites "x REGEXP y" as regexp(y, x)
	$conn->sqliteCreateFunction('regexp', static fn ($pattern, $value) : int => (int) preg_match('/' . str_replace('/', '\/', (string) $pattern) . '/', (string) $value), 2);
	$conn->sqliteCreateFunction('concat', static fn (...$parts) : string => implode('', $parts), -1);

	foreach ($schema as $statement) {
		$conn->exec($statement);
	}

	$database_sessions[$session] = $conn;

	try {
		$body($conn);
	} finally {
		if ($prior === null) {
			unset($database_sessions[$session]);
		} else {
			$database_sessions[$session] = $prior;
		}
	}
}

describe('api_scheduler_is_time_to_start()', function (): void {
	$schema = ['CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, next_start TEXT)', "INSERT INTO automation_networks VALUES (1, '')"];

	it('moves a stale hourly or daily schedule forward in whole intervals', function () use ($schema): void {
		automation_changed_paths_database($schema, function (PDO $conn): void {
			$start = date('Y-m-d H:i:s', time() - 10 * 86400 - 600);

			foreach ([[SCHEDULE_HOURLY, 3600], [SCHEDULE_DAILY, 86400]] as [$type, $unit]) {
				$schedule = ['id' => 1, 'sched_type' => $type, 'recur_every' => 0, 'start_at' => $start, 'next_start' => '0000-00-00 00:00:00'];

				expect(api_scheduler_is_time_to_start($schedule))->toBeTrue();

				// a recurrence of 0 is treated as 1, so the next run is within one unit
				$next = strtotime((string) $conn->query('SELECT next_start FROM automation_networks WHERE id = 1')->fetchColumn());
				expect($next)->toBeGreaterThan(time() - 60)
					->and($next)->toBeLessThanOrEqual(time() + $unit);
			}
		});
	});

	it('does not start a schedule whose next run is still ahead', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			$schedule = ['id' => 1, 'sched_type' => SCHEDULE_DAILY, 'recur_every' => 1, 'start_at' => date('Y-m-d H:i:s', time() - 86400), 'next_start' => date('Y-m-d H:i:s', time() + 3600)];

			expect(api_scheduler_is_time_to_start($schedule))->toBeFalse();
		});
	});

	it('finds the next selected weekday for a stale weekly schedule', function () use ($schema): void {
		automation_changed_paths_database($schema, function (PDO $conn): void {
			$schedule = ['id' => 1, 'sched_type' => SCHEDULE_WEEKLY, 'recur_every' => 1, 'day_of_week' => '2,4,9,x', 'start_at' => date('Y-m-d H:i:s', time() - 60 * 86400), 'next_start' => '0000-00-00 00:00:00'];

			expect(api_scheduler_is_time_to_start($schedule))->toBeTrue();

			$next = strtotime((string) $conn->query('SELECT next_start FROM automation_networks WHERE id = 1')->fetchColumn());
			expect($next)->toBeGreaterThan(time() - 60)
				->and(in_array((int) date('w', $next) + 1, [2, 4], true))->toBeTrue();
		});
	});

	it('does not start a schedule whose start time cannot be read', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			foreach ([SCHEDULE_DAILY, SCHEDULE_WEEKLY] as $type) {
				$schedule = ['id' => 1, 'sched_type' => $type, 'recur_every' => 1, 'day_of_week' => '2', 'start_at' => 'not a date', 'next_start' => '0000-00-00 00:00:00'];

				expect(api_scheduler_is_time_to_start($schedule))->toBeFalse();
			}
		});
	});

	it('does not start, or write next_start for, a schedule that has no start time (#9386)', function () use ($schema): void {
		automation_changed_paths_database($schema, function (PDO $conn): void {
			foreach (['0000-00-00 00:00:00', '0000-00-00', '0000-00-00 00:00', '', ' 0000-00-00 '] as $start) {
				foreach ([SCHEDULE_DAILY, SCHEDULE_WEEKLY, SCHEDULE_HOURLY] as $type) {
					$schedule = ['id' => 1, 'sched_type' => $type, 'recur_every' => 1, 'day_of_week' => '2', 'start_at' => $start, 'next_start' => '0000-00-00 00:00:00'];

					expect(api_scheduler_is_time_to_start($schedule))->toBeFalse();
				}
			}

			expect((string) $conn->query('SELECT next_start FROM automation_networks WHERE id = 1')->fetchColumn())->toBe('');
		});
	});

	it('still starts a schedule with a real past start time (#9386)', function () use ($schema): void {
		automation_changed_paths_database($schema, function (PDO $conn): void {
			$schedule = ['id' => 1, 'sched_type' => SCHEDULE_DAILY, 'recur_every' => 1, 'start_at' => date('Y-m-d H:i:s', time() - 10 * 86400), 'next_start' => '0000-00-00 00:00:00'];

			expect(api_scheduler_is_time_to_start($schedule))->toBeTrue();
			expect((string) $conn->query('SELECT next_start FROM automation_networks WHERE id = 1')->fetchColumn())->not->toBe('');
		});
	});

	it('refuses a weekly schedule without a valid day of the week', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			$schedule = ['id' => 1, 'sched_type' => SCHEDULE_WEEKLY, 'recur_every' => 0, 'day_of_week' => '0,8,', 'start_at' => date('Y-m-d H:i:s', time() - 86400), 'next_start' => '0000-00-00 00:00:00'];

			expect(api_scheduler_is_time_to_start($schedule))->toBeFalse();
		});
	});
});

describe('report schedule intervals', function (): void {
	$base = (int) mktime(9, 30, 0, 1, 31, 2030);

	it('advances each interval type past the reference time', function () use ($base): void {
		$now = $base + 5 * 86400;

		foreach ([REPORTS_SCHED_INTVL_MINUTE, REPORTS_SCHED_INTVL_HOUR, REPORTS_SCHED_INTVL_DAY, REPORTS_SCHED_INTVL_WEEK, REPORTS_SCHED_INTVL_MONTH_DAY, REPORTS_SCHED_INTVL_MONTH_WEEKDAY, REPORTS_SCHED_INTVL_YEAR] as $interval) {
			expect(reports_interval_start($interval, 1, 0, $base, $now))->toBeGreaterThan($now);
		}
	});

	it('moves a stale schedule forward in whole intervals', function () use ($base): void {
		$now  = $base + 1000 * 86400 + 60;
		$next = reports_interval_start(REPORTS_SCHED_INTVL_DAY, 1, 0, $base, $now);

		expect($next)->toBeGreaterThan($now)
			->and($next - $now)->toBeLessThanOrEqual(86400)
			->and(date('H:i', $next))->toBe('09:30');
	});

	it('steps back when the month estimate overshoots', function () use ($base): void {
		// eight years of 28 day estimates runs several months past the real date
		$now  = $base + 3000 * 86400;
		$next = reports_interval_start(REPORTS_SCHED_INTVL_MONTH_DAY, 1, 0, $base, $now);

		expect($next)->toBeGreaterThan($now)
			->and($next - $now)->toBeLessThanOrEqual(31 * 86400)
			->and(date('H:i', $next))->toBe('09:30');
	});

	it('keeps a monthly weekday schedule inside the target month', function () use ($base): void {
		// 31 Jan 2030 is the fifth Thursday; February has no fifth Thursday
		$next = reports_interval_month_weekday($base, 1, 0);

		expect(date('Y-m', $next))->toBe('2030-02')
			->and(date('w', $next))->toBe(date('w', $base))
			->and(date('H:i', $next))->toBe('09:30');
	});

	it('returns 0 for an unknown interval', function () use ($base): void {
		expect(reports_interval_start(999, 1, 0, $base, $base))->toBe(0)
			->and(reports_interval_step(999, 1, 0, $base))->toBe(0);
	});

	it('reads every graph tag from a report body', function (): void {
		expect(reports_parse_graph_tags('a<GRAPH:12:3>b<GRAPH:120:-1>c<GRAPH:x:1>'))->toBe(['12:3' => '12', '120:-1' => '120'])
			->and(reports_parse_graph_tags('no tags'))->toBe([])
			->and(reports_parse_graph_tags(null))->toBe([]);
	});
});

describe('automation_parse_dns_name()', function (): void {
	it('decodes plain and compressed names', function (): void {
		expect(automation_parse_dns_name("\x03www\x07example\x03com\x00", 0))->toBe('WWW.EXAMPLE.COM')
			->and(automation_parse_dns_name("\x07example\x03com\x00\x03www\xC0\x00", 13))->toBe('WWW.EXAMPLE.COM');
	});

	it('rejects malformed names', function (): void {
		$chain = '';

		for ($i = 0; $i < 18; $i++) {
			$chain .= "\xC0" . chr(($i + 1) * 2);
		}

		expect(automation_parse_dns_name("\x00", 0))->toBeFalse()
			->and(automation_parse_dns_name("\xC0\x00", 0))->toBeFalse()
			->and(automation_parse_dns_name("\xC0", 0))->toBeFalse()
			->and(automation_parse_dns_name("\xC0\x50", 0))->toBeFalse()
			->and(automation_parse_dns_name("\x40abc", 0))->toBeFalse()
			->and(automation_parse_dns_name("\x05ab", 0))->toBeFalse()
			->and(automation_parse_dns_name("\x03www", 0))->toBeFalse()
			->and(automation_parse_dns_name($chain . "\x01a\x00", 0))->toBeFalse();
	});
});

describe('automation SNMP credential columns', function (): void {
	$schema = [
		'CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, snmp_community TEXT, snmp_password TEXT)',
		'CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, leaf_type INTEGER)',
		'CREATE TABLE automation_tree_rule_items (id INTEGER PRIMARY KEY, rule_id INTEGER, field TEXT, search_pattern TEXT, replace_pattern TEXT)',
		'CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY, rule_id INTEGER, rule_type INTEGER, field TEXT, pattern TEXT)',
	];

	it('lists every credential column and refuses them as rule columns', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			expect(api_automation_sensitive_host_columns())->toHaveCount(8)
				->and(api_automation_column_exists('h.hostname', ['host']))->toBeTrue()
				->and(api_automation_column_exists('site_name', ['host']))->toBeTrue()
				->and(api_automation_column_exists('h.snmp_community', ['host']))->toBeFalse()
				->and(api_automation_column_exists('hostname;drop', ['host']))->toBeFalse()
				->and(api_automation_column_exists('nosuch', ['host']))->toBeFalse();
		});
	});

	it('leaves credential columns out of the host match fields', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			$fields = array_keys(get_query_fields('host', ['id']));

			expect($fields)->toContain('h.hostname')
				->and($fields)->not->toContain('h.snmp_community')
				->and($fields)->not->toContain('h.snmp_password');
		});
	});

	it('turns a rule item on a credential column into a false predicate', function (): void {
		$filter = build_rule_item_filter([['operation' => AUTOMATION_OPER_NULL, 'field' => 'h.snmp_community', 'operator' => 1, 'pattern' => 'public']], '');

		expect(trim($filter))->toBe('1 = 0');
	});

	it('removes only tree match items when a tree rule leaf becomes a device', function () use ($schema): void {
		automation_changed_paths_database($schema, function (PDO $conn): void {
			$conn->exec('INSERT INTO automation_tree_rules VALUES (5, 2)');
			$conn->exec("INSERT INTO automation_tree_rule_items VALUES (1, 5, 'gtg.title_cache', '', ''), (2, 5, 'h.hostname', '', '')");
			$conn->exec('INSERT INTO automation_match_rule_items VALUES '
				. '(1, 5, ' . AUTOMATION_RULE_TYPE_TREE_MATCH . ", 'gt.name', ''), "
				. '(2, 5, ' . AUTOMATION_RULE_TYPE_GRAPH_MATCH . ", 'gt.name', '')");

			automation_change_tree_rule_leaf_type('3', '5');

			expect($conn->query('SELECT leaf_type FROM automation_tree_rules WHERE id = 5')->fetchColumn())->toBe(3)
				->and($conn->query('SELECT id FROM automation_tree_rule_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([2])
				->and($conn->query('SELECT id FROM automation_match_rule_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([2]);
		});
	});
});

describe('automation_find_os()', function (): void {
	$schema = [
		'CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)',
		'CREATE TABLE automation_templates (id INTEGER PRIMARY KEY, host_template INTEGER, availability_method INTEGER, sysDescr TEXT, sysName TEXT, sysOid TEXT, sequence INTEGER)',
		"INSERT INTO host_template VALUES (1, 'Linux'), (2, 'Network')",
		"INSERT INTO automation_templates VALUES (1, 1, 0, '^Linux .*x86_64$', '', '', 1), (2, 2, 0, 'Juniper|Cisco', '', '^1\\.3\\.6\\.1\\.4\\.1\\.9', 2)",
	];

	it('matches rules written as regular expressions', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			$linux = automation_find_os('Linux host 5.14.0 x86_64', '', '');
			$cisco = automation_find_os('Cisco IOS Software', '1.3.6.1.4.1.9.1.1', '');

			expect($linux['name'] ?? null)->toBe('Linux')
				->and($cisco['name'] ?? null)->toBe('Network')
				->and(automation_find_os('FreeBSD 14', '', ''))->toBeFalse()
				->and(automation_find_os('', '', 'edge'))->toBeArray();
		});
	});
});

describe('automation data query fields', function (): void {
	$schema = [
		'CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER, field_name TEXT, field_value TEXT, snmp_index TEXT)',
		"INSERT INTO host_snmp_cache VALUES (1, 9, 'ifName', 'eth0', '1'), (1, 9, 'ifAlias', 'uplink', '1'), (1, 4, 'other', 'x', '1')",
		'CREATE TABLE automation_match_rule_items (id INTEGER PRIMARY KEY, rule_id INTEGER, rule_type INTEGER, sequence INTEGER, operation INTEGER, field TEXT, operator INTEGER, pattern TEXT)',
	];

	it('reads the field names of one data query and builds its pivot query', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			$names = array_column(get_field_names('9'), 'field_name');
			sort($names);

			expect($names)->toBe(['ifAlias', 'ifName'])
				->and(build_data_query_sql(['id' => 1, 'snmp_query_id' => '9 OR 1=1']))->toContain('WHERE snmp_query_id = 9');
		});
	});
});

/**
 * Starts a one-shot UDP responder in a child process. It answers the first
 * request with the request followed by $answer, or never answers when $answer
 * is null.
 *
 * @param string|null $answer Bytes appended to the echoed request.
 *
 * @return array The port, process handle and pipes.
 */
function automation_changed_paths_dns_responder(?string $answer) : array {
	$script = '$s = stream_socket_server("udp://127.0.0.1:0", $e, $m, STREAM_SERVER_BIND);'
		. 'echo explode(":", stream_socket_get_name($s, false))[1], "\n"; fflush(STDOUT);'
		. '$q = stream_socket_recvfrom($s, 512, 0, $peer);'
		. '$a = ' . var_export($answer === null ? null : base64_encode($answer), true) . ';'
		. 'if ($a !== null) { stream_socket_sendto($s, $q . base64_decode($a), 0, $peer); } else { usleep(1500000); }';

	$proc = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);

	return [(int) trim((string) fgets($pipes[1])), $proc, $pipes];
}

describe('automation_get_dns_from_ip()', function (): void {
	it('returns the PTR name from a reply', function (): void {
		// answer: pointer to the question name, type PTR, class IN, TTL, then the name
		$rdata                 = "\x04host\x07example\x00";
		[$port, $proc, $pipes] = automation_changed_paths_dns_responder("\xC0\x0C\x00\x0C\x00\x01\x00\x00\x0E\x10" . pack('n', strlen($rdata)) . $rdata);

		expect(automation_get_dns_from_ip('192.0.2.10', "127.0.0.1:$port", 2000))->toBe('HOST.EXAMPLE');

		fclose($pipes[1]);
		proc_close($proc);
	});

	it('returns the address when the reply is not a PTR record', function (): void {
		[$port, $proc, $pipes] = automation_changed_paths_dns_responder("\xC0\x0C\x00\x01\x00\x01\x00\x00\x0E\x10\x00\x04\xC0\x00\x02\x0A");

		expect(automation_get_dns_from_ip('192.0.2.10', "127.0.0.1:$port", 2000))->toBe('192.0.2.10');

		fclose($pipes[1]);
		proc_close($proc);
	});

	it('reports a timeout when the server does not answer', function (): void {
		[$port, $proc, $pipes] = automation_changed_paths_dns_responder(null);

		expect(automation_get_dns_from_ip('192.0.2.10', "127.0.0.1:$port", 200))->toBe('timed_out');

		fclose($pipes[1]);
		proc_close($proc);
	});
});

describe('ping_netbios_name()', function (): void {
	it('gives up after the timeout when no NetBIOS service answers', function (): void {
		$start = microtime(true);

		expect(ping_netbios_name('127.0.0.1', 200))->toBeFalse()
			->and(microtime(true) - $start)->toBeLessThan(5.0);
	});
});

describe('report expansion and graph additions', function (): void {
	$schema = [
		'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
		'CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)',
		'CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, reset_perms INTEGER)',
		// no user holds a realm here, so nobody is a reports administrator
		'CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER)',
		'CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT)',
		'CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)',
		'CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)',
		'CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, host_template_id INTEGER)',
		'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)',
		'CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT)',
		'CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INTEGER, title_cache TEXT)',
		'CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT)',
		'CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, graph_tree_id INTEGER, parent INTEGER, position INTEGER, title TEXT, local_graph_id INTEGER, host_id INTEGER, site_id INTEGER, host_grouping_type INTEGER, sort_children_type INTEGER, graph_regex TEXT, host_regex TEXT)',
		'CREATE TABLE reports (id INTEGER PRIMARY KEY, user_id INTEGER)',
		'CREATE TABLE reports_items (id INTEGER PRIMARY KEY, report_id INTEGER, item_type INTEGER, host_template_id INTEGER, host_id INTEGER, graph_template_id INTEGER, local_graph_id INTEGER, timespan INTEGER, align INTEGER, sequence INTEGER)',
		"INSERT INTO host VALUES (5, 'router', 0)",
		"INSERT INTO graph_tree VALUES (1, 'Network')",
		"INSERT INTO graph_tree_items VALUES (10, 1, 0, 1, '', 0, 5, 0, " . HOST_GROUPING_GRAPH_TEMPLATE . ", 0, '', '')",
		'INSERT INTO reports VALUES (1, 8)',
	];

	$item = ['graph_template_id' => -1, 'graph_name_regexp' => 'traffic', 'timespan' => GT_LAST_DAY, 'align' => 1, 'font_size' => 10, 'tree_id' => 1, 'branch_id' => 0, 'tree_cascade' => 'on'];

	it('expands a device and a tree without any graph template the owner can see', function () use ($schema, $item): void {
		automation_changed_paths_database($schema, function () use ($item): void {
			$report = ['id' => 1, 'user_id' => 7];
			$prior  = $_SESSION[OPTIONS_USER] ?? null;

			// the report owner's first day of the week, as a logged in session holds it
			$_SESSION[OPTIONS_USER] = ['first_weekdayid' => '1'];

			try {
				expect(reports_expand_device($report, $item, 5, REPORTS_OUTPUT_STDOUT, true, 'modern'))->toBe('')
					->and(reports_expand_tree($report, $item, 0, REPORTS_OUTPUT_STDOUT, true, 'modern'))->toBe('');
			} finally {
				if ($prior === null) {
					unset($_SESSION[OPTIONS_USER]);
				} else {
					$_SESSION[OPTIONS_USER] = $prior;
				}
			}
		});
	});

	it('refuses to add a graph to another owner\'s report or a graph the owner cannot see', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			// the ownership check asks the session whether the user administers reports
			$keys  = [SESS_USER_ID, SESS_USER_REALMS, SESS_USER_PERMS_KEY];
			$prior = array_intersect_key($_SESSION ?? [], array_flip($keys));

			try {
				unset($_SESSION[SESS_USER_REALMS], $_SESSION[SESS_USER_PERMS_KEY]);

				$_SESSION[SESS_USER_ID] = 7;
				expect(reports_add_graphs(1, 3, 1, '1'))->toBeFalse();

				$_SESSION[SESS_USER_ID] = 8;
				expect(reports_add_graphs(1, 3, 1, '1'))->toBeFalse();
			} finally {
				foreach ($keys as $key) {
					unset($_SESSION[$key]);
				}
				$_SESSION = $prior + ($_SESSION ?? []);
			}
		});
	});
});

describe('report preview markup', function (): void {
	$schema = [
		'CREATE TABLE reports (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, cformat TEXT, format_file TEXT, font_size INTEGER, alignment INTEGER)',
		"INSERT INTO reports VALUES (1, 1, 'Daily Network Report', '', '', 16, 0)",
		'CREATE TABLE reports_items (id INTEGER PRIMARY KEY, report_id INTEGER, item_type INTEGER, item_text TEXT, align INTEGER, font_size INTEGER, sequence INTEGER)',
		"INSERT INTO reports_items VALUES (1, 1, 2, 'Device: Adams NAS', 0, 10, 1)",
	];

	it('gives the unformatted preview a text colour with its light background, so no theme text colour lands on it', function () use ($schema): void {
		automation_changed_paths_database($schema, function (): void {
			global $alignment;

			$prior     = $_SESSION[OPTIONS_USER] ?? null;
			$priorAlign = $alignment;
			$request    = $_REQUEST;

			try {
				$_SESSION[OPTIONS_USER] = ['first_weekdayid' => 0];
				$alignment              = [0 => 'left'];
				unset($_REQUEST['style']);

				$preview = reports_generate_html(1, REPORTS_OUTPUT_STDOUT);
				$email   = reports_generate_html(1, REPORTS_OUTPUT_EMAIL);
			} finally {
				$_REQUEST   = $request;
				$alignment = $priorAlign;

				if ($prior === null) {
					unset($_SESSION[OPTIONS_USER]);
				} else {
					$_SESSION[OPTIONS_USER] = $prior;
				}
			}

			expect($preview)->toContain("<table class='report_table' style='background-color:#F9F9F9;color:#000000;'>")
				->and($preview)->toContain('Daily Network Report')
				->and($email)->toContain("<table class='report_table' >");
		});
	});
});