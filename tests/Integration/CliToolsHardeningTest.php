<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the cli/ maintenance tools as real subprocesses against the database
 * named in include/config.php (a disposable schema loaded from cacti.sql) and
 * checks that they validate their input, leave existing objects alone when
 * they refuse a request, and exit non-zero on errors.  Every object the test
 * creates is named with the clihard_ prefix and removed again afterwards.
 * When CACTI_PR_RAW_COVERAGE is set each tool records request coverage.
 */

const CLIHARD_PREFIX = 'clihard_';

function clihard_root(): string {
	return dirname(__DIR__, 2);
}

function clihard_pdo(): ?PDO {
	static $pdo = false;

	if ($pdo !== false) {
		return $pdo;
	}

	$pdo  = null;
	$file = clihard_root() . '/include/config.php';

	/* the tools repair, rewrite and delete data, so only a database marked disposable is used */
	if (getenv('CACTI_CLI_DISPOSABLE_DB') !== '1' || !is_readable($file)) {
		return null;
	}

	$settings = (static function (string $file): array {
		include $file;

		return get_defined_vars();
	})($file);

	if (!isset($settings['database_default'], $settings['database_hostname'], $settings['database_username'])) {
		return null;
	}

	try {
		$connection = new PDO(
			sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $settings['database_hostname'], $settings['database_port'] ?? '3306', $settings['database_default']),
			$settings['database_username'],
			$settings['database_password'] ?? '',
			array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC)
		);

		$connection->query('SELECT COUNT(*) FROM host')->fetchColumn();
		$connection->query('SELECT COUNT(*) FROM snmp_query_graph')->fetchColumn();
	} catch (Throwable $e) {
		return null;
	}

	$pdo = $connection;

	return $pdo;
}

/* with $late_coverage the coverage is written after the shutdown functions of the script ran */
function clihard_run(string $script, array $args = array(), string $stdin = '', bool $late_coverage = false): array {
	$root    = clihard_root();
	$command = array(PHP_BINARY);
	$raw     = getenv('CACTI_PR_RAW_COVERAGE');

	if ($raw !== false && $raw !== '') {
		$command[] = '-d';
		$command[] = 'auto_prepend_file=' . $root . ($late_coverage ? '/tests/fixtures/Core/LateRequestCoverage.php' : '/tests/Helpers/RequestCoverage.php');
	}

	$command[] = $root . '/' . $script;

	foreach ($args as $arg) {
		$command[] = $arg;
	}

	$process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes, $root);
	fwrite($pipes[0], $stdin);
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	fclose($pipes[1]);

	return array(proc_close($process), $output);
}

function clihard_cell(string $sql, array $params = array()) {
	$statement = clihard_pdo()->prepare($sql);
	$statement->execute($params);

	return $statement->fetchColumn();
}

function clihard_exec(string $sql, array $params = array()): void {
	clihard_pdo()->prepare($sql)->execute($params);
}

function clihard_insert(string $table, array $row): int {
	$columns = array_keys($row);

	clihard_exec('INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')', array_values($row));

	return (int) clihard_pdo()->lastInsertId();
}

function clihard_ids(string $sql, array $params = array()): array {
	$statement = clihard_pdo()->prepare($sql);
	$statement->execute($params);

	return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

function clihard_delete_in(string $table, string $column, array $ids): void {
	if (count($ids)) {
		clihard_exec("DELETE FROM $table WHERE $column IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
	}
}

function clihard_setting(string $name, ?string $value): void {
	if ($value === null) {
		clihard_exec('DELETE FROM settings WHERE name = ?', array($name));
	} else {
		clihard_exec('REPLACE INTO settings (name, value) VALUES (?, ?)', array($name, $value));
	}
}

function clihard_tmpdir(): string {
	static $dir = null;

	if ($dir === null) {
		$dir = clihard_root() . '/cache/' . CLIHARD_PREFIX . getmypid();

		if (!is_dir($dir)) {
			mkdir($dir, 0700, true);
		}
	}

	return $dir;
}

function clihard_add_device(array $args): array {
	return clihard_run('cli/add_device.php', array_merge(array('--avail=none', '--port=161', '--timeout=500'), $args));
}

function clihard_new_device(string $name, string $ip, array $args = array()): int {
	[$status, $output] = clihard_add_device(array_merge(array('--description=' . CLIHARD_PREFIX . $name, '--ip=' . $ip, '--template=0', '--version=2', '--community=public'), $args));

	if ($status !== 0 || !preg_match('/new device-id: \((\d+)\)/', $output, $matches)) {
		throw new RuntimeException('Unable to add the test device: ' . $output);
	}

	return (int) $matches[1];
}

/* Synthetic templates, a data query and devices shared by the cases below */
function clihard_fixture(): array {
	static $fixture = null;

	if ($fixture !== null) {
		return $fixture;
	}

	clihard_cleanup();

	$hash = static fn (): string => bin2hex(random_bytes(16));

	$fixture = array();

	$fixture['host_template'] = clihard_insert('host_template', array('hash' => $hash(), 'name' => CLIHARD_PREFIX . 'ht'));

	/* A plain graph template whose data source has a per-graph "oid" input */
	$fixture['dt_plain'] = clihard_insert('data_template', array('hash' => $hash(), 'name' => CLIHARD_PREFIX . 'dt_plain'));
	$dtd_plain           = clihard_insert('data_template_data', array('local_data_id' => 0, 'data_template_id' => $fixture['dt_plain'], 'data_input_id' => 1, 'name' => CLIHARD_PREFIX . 'dt_plain'));
	clihard_insert('data_input_data', array('data_input_field_id' => 6, 'data_template_data_id' => $dtd_plain, 't_value' => 'on', 'value' => ''));
	$dtr_plain           = clihard_insert('data_template_rrd', array('hash' => $hash(), 'local_data_id' => 0, 'data_template_id' => $fixture['dt_plain'], 'data_source_name' => 'clihard_plain'));
	$fixture['gt_plain'] = clihard_insert('graph_templates', array('hash' => $hash(), 'name' => CLIHARD_PREFIX . 'gt_plain'));
	clihard_insert('graph_templates_graph', array('local_graph_id' => 0, 'graph_template_id' => $fixture['gt_plain'], 'title' => '|host_description| - clihard plain'));
	clihard_insert('graph_templates_item', array('hash' => $hash(), 'local_graph_id' => 0, 'graph_template_id' => $fixture['gt_plain'], 'task_item_id' => $dtr_plain, 'graph_type_id' => 4));

	/* A data query graph template with one data source */
	$fixture['dt_dq'] = clihard_insert('data_template', array('hash' => $hash(), 'name' => CLIHARD_PREFIX . 'dt_dq'));
	clihard_insert('data_template_data', array('local_data_id' => 0, 'data_template_id' => $fixture['dt_dq'], 'data_input_id' => 2, 'name' => CLIHARD_PREFIX . 'dt_dq'));
	$dtr_dq           = clihard_insert('data_template_rrd', array('hash' => $hash(), 'local_data_id' => 0, 'data_template_id' => $fixture['dt_dq'], 'data_source_name' => 'clihard_dq'));
	$fixture['gt_dq'] = clihard_insert('graph_templates', array('hash' => $hash(), 'name' => CLIHARD_PREFIX . 'gt_dq'));
	clihard_insert('graph_templates_graph', array('local_graph_id' => 0, 'graph_template_id' => $fixture['gt_dq'], 'title' => '|host_description| - clihard dq'));
	clihard_insert('graph_templates_item', array('hash' => $hash(), 'local_graph_id' => 0, 'graph_template_id' => $fixture['gt_dq'], 'task_item_id' => $dtr_dq, 'graph_type_id' => 4));

	$fixture['dq']  = clihard_insert('snmp_query', array('hash' => $hash(), 'xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml', 'name' => CLIHARD_PREFIX . 'dq', 'data_input_id' => 2));
	$fixture['dqg'] = clihard_insert('snmp_query_graph', array('hash' => $hash(), 'snmp_query_id' => $fixture['dq'], 'name' => CLIHARD_PREFIX . 'dqg', 'graph_template_id' => $fixture['gt_dq']));

	$fixture['host'] = clihard_new_device('a', '192.0.2.10');

	clihard_insert('host_snmp_query', array('host_id' => $fixture['host'], 'snmp_query_id' => $fixture['dq'], 'sort_field' => 'ifName', 'reindex_method' => 0));

	foreach (array(1 => 'eth0', 2 => 'lo') as $index => $name) {
		clihard_insert('host_snmp_cache', array('host_id' => $fixture['host'], 'snmp_query_id' => $fixture['dq'], 'field_name' => 'ifName', 'field_value' => $name, 'snmp_index' => (string) $index, 'oid' => ''));
	}

	return $fixture;
}

function clihard_cleanup(): void {
	if (clihard_pdo() === null) {
		return;
	}

	$like  = CLIHARD_PREFIX . '%';
	$hosts = clihard_ids('SELECT id FROM host WHERE description LIKE ?', array($like));

	/* rows an unfixed tool leaves behind for the ids the cases use as missing */
	clihard_exec('DELETE FROM host_snmp_query WHERE host_id = 999999 OR snmp_query_id = 999999');
	clihard_exec('DELETE FROM host_graph WHERE host_id = 999999 OR graph_template_id = 999999');

	$orphans = clihard_ids('SELECT id FROM data_local WHERE host_id = 999999 OR data_template_id = 999999');
	clihard_delete_in('data_input_data', 'data_template_data_id', count($orphans) ? clihard_ids('SELECT id FROM data_template_data WHERE local_data_id IN (' . implode(',', array_fill(0, count($orphans), '?')) . ')', $orphans) : array());
	clihard_delete_in('data_template_data', 'local_data_id', $orphans);
	clihard_delete_in('data_template_rrd', 'local_data_id', $orphans);
	clihard_delete_in('poller_item', 'local_data_id', $orphans);
	clihard_delete_in('data_local', 'id', $orphans);

	if (count($hosts)) {
		$in     = implode(',', array_fill(0, count($hosts), '?'));
		$graphs = clihard_ids("SELECT id FROM graph_local WHERE host_id IN ($in)", $hosts);
		$data   = clihard_ids("SELECT id FROM data_local WHERE host_id IN ($in)", $hosts);
		$dtd    = count($data) ? clihard_ids('SELECT id FROM data_template_data WHERE local_data_id IN (' . implode(',', array_fill(0, count($data), '?')) . ')', $data) : array();

		clihard_delete_in('graph_templates_item', 'local_graph_id', $graphs);
		clihard_delete_in('graph_templates_graph', 'local_graph_id', $graphs);
		clihard_delete_in('graph_local', 'id', $graphs);
		clihard_delete_in('data_input_data', 'data_template_data_id', $dtd);
		clihard_delete_in('data_template_data', 'local_data_id', $data);
		clihard_delete_in('data_template_rrd', 'local_data_id', $data);
		clihard_delete_in('poller_item', 'local_data_id', $data);
		clihard_delete_in('data_local', 'id', $data);

		foreach (array('host_snmp_cache', 'host_snmp_query', 'host_graph', 'poller_item', 'poller_reindex', 'graph_tree_items') as $table) {
			clihard_delete_in($table, 'host_id', $hosts);
		}

		clihard_delete_in('host', 'id', $hosts);
	}

	$trees = clihard_ids('SELECT id FROM graph_tree WHERE name LIKE ?', array($like));
	clihard_delete_in('user_auth_perms', 'item_id', $trees);
	clihard_delete_in('graph_tree_items', 'graph_tree_id', $trees);
	clihard_delete_in('graph_tree', 'id', $trees);

	$users = clihard_ids("SELECT id FROM user_auth WHERE username LIKE ? OR username = ''", array($like));

	foreach (array('user_auth_realm', 'user_auth_perms', 'settings_user', 'user_auth_group_members') as $table) {
		clihard_delete_in($table, 'user_id', $users);
	}

	clihard_delete_in('user_auth', 'id', $users);

	$graph_templates = clihard_ids('SELECT id FROM graph_templates WHERE name LIKE ?', array($like));
	clihard_delete_in('graph_templates_item', 'graph_template_id', $graph_templates);
	clihard_delete_in('graph_templates_graph', 'graph_template_id', $graph_templates);
	clihard_delete_in('graph_templates', 'id', $graph_templates);

	$queries = clihard_ids('SELECT id FROM snmp_query WHERE name LIKE ?', array($like));
	clihard_delete_in('snmp_query_graph', 'snmp_query_id', $queries);
	clihard_delete_in('snmp_query', 'id', $queries);

	$data_templates = clihard_ids('SELECT id FROM data_template WHERE name LIKE ?', array($like));

	if (count($data_templates)) {
		$dtd = clihard_ids('SELECT id FROM data_template_data WHERE data_template_id IN (' . implode(',', array_fill(0, count($data_templates), '?')) . ')', $data_templates);
		clihard_delete_in('data_input_data', 'data_template_data_id', $dtd);
		clihard_delete_in('data_template_data', 'data_template_id', $data_templates);
		clihard_delete_in('data_template_rrd', 'data_template_id', $data_templates);
		clihard_delete_in('data_template', 'id', $data_templates);
	}

	clihard_exec('DELETE FROM host_template WHERE name LIKE ?', array($like));
	clihard_exec("DELETE FROM processes WHERE tasktype IN ('reindex', 'pushout')");

	$dir = clihard_root() . '/cache/' . CLIHARD_PREFIX . getmypid();

	if (is_dir($dir)) {
		foreach (glob($dir . '/*') as $file) {
			unlink($file);
		}

		rmdir($dir);
	}
}

beforeEach(function () {
	if (clihard_pdo() === null) {
		$this->markTestSkipped('set CACTI_CLI_DISPOSABLE_DB=1 and point include/config.php at a disposable database loaded from cacti.sql');
	}
});

afterAll(function () {
	clihard_cleanup();
});

test('add_device refuses duplicates without changing the existing devices', function () {
	$fixture = clihard_fixture();

	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 't', '--ip=192.0.2.11', '--template=' . $fixture['host_template'], '--version=0'));
	expect($status)->toBe(0, $output);
	$templated = (int) clihard_cell('SELECT id FROM host WHERE description = ?', array(CLIHARD_PREFIX . 't'));

	/* same description, different address */
	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 't', '--ip=192.0.2.12', '--template=' . $fixture['host_template'], '--version=0'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('already exists');
	expect(clihard_cell('SELECT hostname FROM host WHERE id = ?', array($templated)))->toBe('192.0.2.11');

	/* same address and SNMP agent, different description */
	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 'renamed', '--ip=192.0.2.10', '--template=0', '--version=2', '--community=public'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('This IP already exists');
	expect(clihard_cell('SELECT description FROM host WHERE id = ?', array($fixture['host'])))->toBe(CLIHARD_PREFIX . 'a');
	expect((int) clihard_cell('SELECT COUNT(*) FROM host WHERE description = ?', array(CLIHARD_PREFIX . 'renamed')))->toBe(0);

	/* devices without a device template are still found by description */
	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 'a', '--ip=192.0.2.30', '--template=0', '--version=0'));
	expect($status)->toBe(1, $output);
	expect((int) clihard_cell('SELECT COUNT(*) FROM host WHERE description = ?', array(CLIHARD_PREFIX . 'a')))->toBe(1);
});

test('add_device compares a new address with every device using it and checks the poller and site', function () {
	clihard_fixture();

	$first = clihard_new_device('p', '192.0.2.20');
	$v3    = array('--version=3', '--username=clihard', '--password=clihardpass', '--authproto=SHA', '--privproto=AES', '--privpass=clihardpriv');
	$proxy = clihard_new_device('q', '192.0.2.20', array_merge($v3, array('--proxy')));

	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 'r', '--ip=192.0.2.20', '--template=0', '--version=2', '--community=public'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain("device-id: ($first)");

	[$status, $output] = clihard_add_device(array_merge(array('--description=' . CLIHARD_PREFIX . 'r', '--ip=192.0.2.20', '--template=0'), $v3));
	expect($status)->toBe(1, $output)
		->and($output)->toContain("already exists in the database (192.0.2.20) device-id: ($proxy)");

	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 's', '--ip=192.0.2.40', '--template=0', '--version=0', '--poller=999999'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('invalid poller id');

	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 's', '--ip=192.0.2.40', '--template=0', '--version=0', '--site=999999'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('invalid site id');

	[$status, $output] = clihard_run('cli/add_device.php', array('--help'));
	expect($output)->toContain('[--template=[ID]] [--location=[S]]');
});

test('add_device validates threads, ping port and max oids and names the fields the save rejected', function () {
	clihard_fixture();

	$base  = array('--description=' . CLIHARD_PREFIX . 'range', '--ip=192.0.2.60', '--template=0', '--version=2', '--community=public');
	$cases = array(
		array('--threads=0', 'Invalid Device Threads: (0)'),
		array('--threads=11', 'Invalid Device Threads: (11)'),
		array('--ping_port=99999', 'Invalid Ping Port: (99999)'),
		array('--max_oids=100', 'Invalid Max OIDS: (100)'),
	);

	foreach ($cases as [$arg, $message]) {
		[$status, $output] = clihard_add_device(array_merge($base, array($arg)));
		expect($status)->toBe(1, $arg . "\n" . $output)
			->and($output)->toContain($message);
	}

	expect((int) clihard_cell('SELECT COUNT(*) FROM host WHERE description = ?', array(CLIHARD_PREFIX . 'range')))->toBe(0);

	[$status, $output] = clihard_add_device(array('--description=' . CLIHARD_PREFIX . 'v3', '--ip=192.0.2.61', '--template=0', '--version=3', '--username=clihard', '--password=short', '--authproto=SHA', '--privproto=AES', '--privpass=clihardpriv'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Invalid field(s): snmp_password');
});

test('add_graph_template and apply_automation_rules test SNMP data sources without a fatal error', function () {
	clihard_fixture();

	$hash = static fn (): string => bin2hex(random_bytes(16));
	$dt   = clihard_insert('data_template', array('hash' => $hash(), 'name' => CLIHARD_PREFIX . 'dt_snmp'));
	$dtd  = clihard_insert('data_template_data', array('local_data_id' => 0, 'data_template_id' => $dt, 'data_input_id' => 1, 'name' => CLIHARD_PREFIX . 'dt_snmp', 'active' => 'on'));
	clihard_insert('data_input_data', array('data_input_field_id' => 6, 'data_template_data_id' => $dtd, 't_value' => '', 'value' => '.1.3.6.1.2.1.1.3.0'));
	$dtr  = clihard_insert('data_template_rrd', array('hash' => $hash(), 'local_data_id' => 0, 'data_template_id' => $dt, 'data_source_name' => 'clihard_snmp'));
	$gt   = clihard_insert('graph_templates', array('hash' => $hash(), 'name' => CLIHARD_PREFIX . 'gt_snmp', 'test_source' => 'on'));
	clihard_insert('graph_templates_graph', array('local_graph_id' => 0, 'graph_template_id' => $gt, 'title' => '|host_description| - clihard snmp'));
	clihard_insert('graph_templates_item', array('hash' => $hash(), 'local_graph_id' => 0, 'graph_template_id' => $gt, 'task_item_id' => $dtr, 'graph_type_id' => 4));

	$host    = clihard_new_device('snmpt', '192.0.2.70', array('--timeout=100'));
	$enabled = clihard_cell("SELECT value FROM settings WHERE name = 'automation_graphs_enabled'");

	try {
		clihard_setting('automation_graphs_enabled', 'on');

		[$status, $output] = clihard_run('cli/add_graph_template.php', array('--host-id=' . $host, '--graph-template-id=' . $gt));
		expect($output)->not->toContain('cacti_snmp_session')
			->and($status)->toBe(0, $output)
			->and($output)->toContain('Success: Graph Template associated');

		[$status, $output] = clihard_run('cli/apply_automation_rules.php', array('--ids=' . $host));
		expect($output)->not->toContain('cacti_snmp_session')
			->and($status)->toBe(0, $output);
	} finally {
		clihard_setting('automation_graphs_enabled', $enabled === false ? null : $enabled);
	}
});

test('install_cacti keeps the installer state when nothing is installed', function () {
	$saved    = clihard_pdo()->query('SELECT name, value FROM settings')->fetchAll();
	$version  = trim(file_get_contents(clihard_root() . '/include/cacti_version'));
	$db_saved = clihard_cell('SELECT cacti FROM version');

	try {
		clihard_setting('install_step', '98');
		clihard_setting('install_version', $version);
		clihard_setting('install_complete', '1');
		clihard_setting('log_install_clihard', '1');

		[$status, $output] = clihard_run('cli/install_cacti.php', array('--help'));
		expect($status)->toBe(0, $output);
		expect(clihard_cell("SELECT value FROM settings WHERE name = 'log_install_clihard'"))->toBe('1');

		/* a finished install also records its version, and a completion step for another version is reset */
		clihard_exec('UPDATE version SET cacti = ?', array($version));

		[$status, $output] = clihard_run('cli/install_cacti.php');
		expect($status)->toBe(0, $output)
			->and($output)->toContain('Installation has now completed');
		expect(clihard_cell("SELECT value FROM settings WHERE name = 'install_step'"))->toBe('98');
		expect(clihard_cell("SELECT value FROM settings WHERE name = 'install_version'"))->toBe($version);
		expect(clihard_cell("SELECT value FROM settings WHERE name = 'log_install_clihard'"))->toBe('1');

		/* a system that still needs installing is checked but not installed */
		clihard_exec('UPDATE version SET cacti = ?', array($db_saved));
		clihard_exec("DELETE FROM settings WHERE name LIKE 'install%'");

		[$status, $output] = clihard_run('cli/install_cacti.php');
		expect($output)->toContain('Install not performed as --install not specified');
		expect(clihard_cell("SELECT value FROM settings WHERE name = 'log_install_clihard'"))->toBe('1');
	} finally {
		/* the status run records the detected paths and choices, so put everything back */
		clihard_exec('UPDATE version SET cacti = ?', array($db_saved));
		clihard_exec('DELETE FROM settings');

		foreach ($saved as $row) {
			clihard_setting($row['name'], $row['value']);
		}
	}
});

test('a database audit previews and repairs missing report retry columns at the current version', function () {
	$version = clihard_cell('SELECT cacti FROM version');
	$columns = "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
		AND table_name = 'reports' AND column_name IN ('retry_count', 'retry_time')";
	$collation = "SELECT table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'reports'";

	/* Keep the original reports intact, including any pending retries. */
	clihard_exec('CREATE TABLE clihard_reports LIKE reports');

	try {
		clihard_exec('ALTER TABLE clihard_reports DROP COLUMN retry_count, DROP COLUMN retry_time');
		clihard_exec("INSERT INTO clihard_reports (name, from_name, from_email, email, bcc) VALUES ('Weekly', '', '', '', '')");
		clihard_exec('RENAME TABLE reports TO clihard_original_reports, clihard_reports TO reports');

		try {
			clihard_exec('UPDATE version SET cacti = ?', array(trim(file_get_contents(clihard_root() . '/include/cacti_version'))));
			$original = clihard_cell($collation);

			[$status, $output] = clihard_run('cli/audit_database.php', array('--report'));
			expect($status)->toBe(1)
				->and($output)->toContain("Col: 'retry_count'", "Col: 'retry_time'");

			[$status, $output] = clihard_run('cli/audit_database.php', array('--alters'));
			expect($status)->toBe(0)
				->and($output)->toContain('ALTER TABLE `reports`', 'ADD COLUMN `retry_count`', 'ADD COLUMN `retry_time`')
				->and(substr_count($output, '-- Proposed '))->toBe(1)
				->and((int) clihard_cell($columns))->toBe(0);

			[$status, $output] = clihard_run('cli/audit_database.php', array('--repair'));
			expect($status)->toBe(0, $output)
				->and(clihard_cell($collation))->toBe($original)
				->and(clihard_cell('SELECT name FROM reports WHERE retry_count = 0 AND retry_time = 0'))->toBe('Weekly');

			[$status, $output] = clihard_run('cli/audit_database.php', array('--report'));
			expect($status)->toBe(0, $output)
				->and($output)->toContain('Audit was clean');
		} finally {
			clihard_exec('RENAME TABLE reports TO clihard_reports, clihard_original_reports TO reports');
			clihard_exec('UPDATE version SET cacti = ?', array($version));
		}
	} finally {
		clihard_exec('DROP TABLE clihard_reports');
	}
});

test('add_data_query, add_graph_template and add_datasource reject objects that do not exist', function () {
	$fixture = clihard_fixture();
	$host    = (string) $fixture['host'];

	$cases = array(
		array('cli/add_data_query.php', array('--host-id=999999', '--data-query-id=' . $fixture['dq'], '--reindex-method=1'), 'Unknown Host Id'),
		array('cli/add_data_query.php', array('--host-id=' . $host, '--data-query-id=999999', '--reindex-method=1'), 'Unknown Data Query Id'),
		array('cli/add_graph_template.php', array('--host-id=999999', '--graph-template-id=' . $fixture['gt_plain']), 'Unknown Host Id'),
		array('cli/add_graph_template.php', array('--host-id=' . $host, '--graph-template-id=999999'), 'Unknown Graph Template Id'),
		array('cli/add_graph_template.php', array('--host-id=' . $host, '--graph-template-id=' . $fixture['gt_dq']), 'belongs to a Data Query'),
		array('cli/add_graph_template.php', array('--host-id=' . $host), 'valid graph-template-id'),
		array('cli/add_datasource.php', array('--host-id=999999', '--data-template-id=' . $fixture['dt_plain']), 'Unknown Host Id'),
		array('cli/add_datasource.php', array('--host-id=' . $host, '--data-template-id=999999'), 'Unknown Data Template Id'),
	);

	foreach ($cases as [$script, $args, $message]) {
		[$status, $output] = clihard_run($script, $args);
		expect($status)->toBe(1, $script . ' ' . implode(' ', $args) . "\n" . $output)
			->and($output)->toContain($message);
	}

	expect((int) clihard_cell('SELECT COUNT(*) FROM host_snmp_query WHERE host_id = 999999 OR snmp_query_id = 999999'))->toBe(0);
	expect((int) clihard_cell('SELECT COUNT(*) FROM host_graph WHERE host_id IN (999999, ?) OR graph_template_id = 999999', array($host)))->toBe(0);
	expect((int) clihard_cell('SELECT COUNT(*) FROM data_local WHERE host_id = 999999 OR data_template_id = 999999'))->toBe(0);
});

test('add_graphs validates data query graph options before creating graphs', function () {
	$fixture = clihard_fixture();
	$base    = array('--host-id=' . $fixture['host'], '--snmp-query-id=' . $fixture['dq']);
	$ds      = array_merge($base, array('--graph-type=ds', '--graph-template-id=' . $fixture['gt_dq'], '--snmp-query-type-id=' . $fixture['dqg']));

	[$status, $output] = clihard_run('cli/add_graphs.php', array('--list-query-types'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('--snmp-query-id before');

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($base, array('--list-snmp-values', '--snmp-field=ifName')));
	expect($status)->toBe(0, $output)
		->and($output)->toContain('Known SNMP Values for Field ifName')
		->and($output)->toContain('eth0')
		->and($output)->not->toContain('Warning');

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($base, array('--list-snmp-values', '--snmp-field=nosuch')));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Unknown snmp-field nosuch for host')
		->and($output)->not->toContain('Array');

	[$status, $output] = clihard_run('cli/add_graphs.php', array('--list-input-fields', '--graph-template-id=abc'));
	expect($status)->toBe(1, $output);

	[$status, $output] = clihard_run('cli/add_graphs.php', array('--list-graph-templates', '--host-template-id=999999'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Try --list-graph-templates --host-template-id');

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($ds, array('--snmp-field=ifName', '--snmp-value=eth0', '--snmp-value-regex=eth')));
	expect($status)->toBe(1, $output)
		->and($output)->toContain("can't supply --snmp-value and --snmp-value-regex");

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($ds, array('--snmp-field=ifName')));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('You must supply a --snmp-value');

	[$status, $output] = clihard_run('cli/add_graphs.php', array('--graph-type=ds', '--host-id=999999', '--snmp-query-id=' . $fixture['dq'], '--graph-template-id=' . $fixture['gt_dq'], '--snmp-query-type-id=' . $fixture['dqg'], '--snmp-field=ifName', '--snmp-value=eth0'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Unknown Host ID (999999)');
	expect((int) clihard_cell('SELECT COUNT(*) FROM host_snmp_query WHERE host_id = 999999'))->toBe(0);

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($ds, array('--snmp-field=ifName', '--snmp-value=nosuch')));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Unknown snmp-value for field ifName - nosuch');

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($ds, array('--snmp-field=ifName', '--snmp-value-regex=^nosuch')));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Unknown snmp-value for field ifName - ^nosuch');

	expect((int) clihard_cell('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', array($fixture['host'])))->toBe(0);

	[$status, $output] = clihard_run('cli/add_graphs.php', array('--graph-type=cg', '--graph-template-id=' . $fixture['gt_plain'], '--host-id=' . $fixture['host'], '--input-fields=oid'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('You must supply a value for input-field (oid)');
	expect((int) clihard_cell('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', array($fixture['host'])))->toBe(0);
});

test('add_graphs ds mode only uses the graph template of the data query graph type', function () {
	$fixture = clihard_fixture();
	$base    = array('--graph-type=ds', '--host-id=' . $fixture['host'], '--snmp-query-id=' . $fixture['dq'], '--snmp-query-type-id=' . $fixture['dqg'], '--snmp-field=ifName');

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($base, array('--graph-template-id=' . $fixture['gt_plain'], '--snmp-value=eth0')));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('does not match the graph template (' . $fixture['gt_dq'] . ')');
	expect((int) clihard_cell('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', array($fixture['host'])))->toBe(0);

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($base, array('--graph-template-id=' . $fixture['gt_dq'], '--snmp-value=eth0')));
	expect($status)->toBe(0, $output)
		->and($output)->toMatch('/Graph Added - Graph\[\d+\] - DS\[\d+\]\n/');

	[$status, $output] = clihard_run('cli/add_graphs.php', array_merge($base, array('--graph-template-id=' . $fixture['gt_dq'], '--snmp-value-regex=^l')));
	expect($status)->toBe(0, $output)
		->and($output)->toMatch('/Graph Added - Graph\[\d+\] - DS\[\d+\]\n/');

	expect(clihard_ids('SELECT DISTINCT graph_template_id FROM graph_local WHERE host_id = ?', array($fixture['host'])))->toBe(array($fixture['gt_dq']));
	expect((int) clihard_cell('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', array($fixture['host'])))->toBe(2);
});

test('add_graphs cg mode rejects a graph template that belongs to a data query', function () {
	$fixture = clihard_fixture();
	$count   = static fn (): int => (int) clihard_cell('SELECT COUNT(*) FROM graph_local WHERE host_id = ?', array($fixture['host']));
	$before  = $count();

	[$status, $output] = clihard_run('cli/add_graphs.php', array('--graph-type=cg', '--graph-template-id=' . $fixture['gt_dq'], '--host-id=' . $fixture['host']));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('belongs to a Data Query, use --graph-type=ds');
	expect($count())->toBe($before);
});

test('copy_user requires a new user name and exits non-zero when it copies nothing', function () {
	clihard_fixture();

	foreach (array(array('admin'), array('admin', ''), array('admin', ' '), array(CLIHARD_PREFIX . 'nosuch', CLIHARD_PREFIX . 'u0')) as $args) {
		[$status, $output] = clihard_run('cli/copy_user.php', $args);
		expect($status)->toBe(1, implode(' ', $args) . "\n" . $output)
			->and($output)->toContain('Error:');
	}

	expect((int) clihard_cell("SELECT COUNT(*) FROM user_auth WHERE username = ''"))->toBe(0);

	[$status, $output] = clihard_run('cli/copy_user.php', array('guest', CLIHARD_PREFIX . 'u1'));
	expect($status)->toBe(0, $output)
		->and($output)->toContain('User copied');

	[$status, $output] = clihard_run('cli/copy_user.php', array('guest', CLIHARD_PREFIX . 'u1'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Error: User not copied');
});

test('add_tree validates the tree and parent node and reports nodes it did not add', function () {
	$fixture = clihard_fixture();

	[$status, $output] = clihard_run('cli/add_tree.php', array('--type=tree', '--name=' . CLIHARD_PREFIX . 'tree', '--sort-method=alpha'));
	expect($status)->toBe(0, $output);
	expect(preg_match('/tree-id: \((\d+)\)/', $output, $matches))->toBe(1);
	$tree = $matches[1];

	foreach (array('999999', 'abc') as $bad) {
		[$status, $output] = clihard_run('cli/add_tree.php', array('--type=node', '--node-type=header', '--tree-id=' . $bad, '--name=' . CLIHARD_PREFIX . 'hdr'));
		expect($status)->toBe(1, $output)
			->and($output)->toContain("No such tree-id ($bad)")
			->and($output)->not->toContain('<');
	}

	[$status, $output] = clihard_run('cli/add_tree.php', array('--type=node', '--node-type=header', '--tree-id=' . $tree, '--parent-node=999999', '--name=' . CLIHARD_PREFIX . 'hdr'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('parent-node 999999 does not exist');

	$node = array('--type=node', '--node-type=host', '--tree-id=' . $tree, '--host-id=' . $fixture['host']);
	[$status, $output] = clihard_run('cli/add_tree.php', $node);
	expect($status)->toBe(0, $output)
		->and($output)->toMatch('/Added Node node-id: \(\d+\)/');

	[$status, $output] = clihard_run('cli/add_tree.php', $node);
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Node not added');

	[$status, $output] = clihard_run('cli/add_tree.php', array('--list-nodes'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('You must supply a tree_id');

	expect((int) clihard_cell('SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = ?', array($tree)))->toBe(1);
});

test('add_tree refuses children under device nodes and lists site nodes', function () {
	$fixture = clihard_fixture();

	[$status, $output] = clihard_run('cli/add_tree.php', array('--type=tree', '--name=' . CLIHARD_PREFIX . 'leaftree', '--sort-method=manual'));
	expect(preg_match('/tree-id: \((\d+)\)/', $output, $matches))->toBe(1, $output);
	$tree = $matches[1];

	[$status, $output] = clihard_run('cli/add_tree.php', array('--type=node', '--node-type=host', '--tree-id=' . $tree, '--host-id=' . $fixture['host']));
	expect(preg_match('/node-id: \((\d+)\)/', $output, $matches))->toBe(1, $output);
	$leaf = $matches[1];

	[$status, $output] = clihard_run('cli/add_tree.php', array('--type=node', '--node-type=header', '--tree-id=' . $tree, '--parent-node=' . $leaf, '--name=' . CLIHARD_PREFIX . 'child'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain("parent-node $leaf is a Graph or Device node");

	$site = clihard_insert('sites', array('name' => CLIHARD_PREFIX . 'site'));

	try {
		[$status, $output] = clihard_run('cli/add_tree.php', array('--type=node', '--node-type=site', '--tree-id=' . $tree, '--site-id=' . $site));
		expect(preg_match('/node-id: \((\d+)\)/', $output, $matches))->toBe(1, $output);
		$node = $matches[1];

		[$status, $output] = clihard_run('cli/add_tree.php', array('--list-nodes', '--tree-id=' . $tree));
		expect($status)->toBe(0, $output)
			->and($output)->toContain("Site\t$node\tN/A\t" . CLIHARD_PREFIX . 'site');
	} finally {
		clihard_exec('DELETE FROM graph_tree_items WHERE site_id = ?', array($site));
		clihard_exec('DELETE FROM sites WHERE id = ?', array($site));
	}

	[$status, $output] = clihard_run('cli/add_tree.php', array('--list-nodes', '--tree-id=999999'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('No such tree-id (999999)');
});

test('add_perms reports the right ids, requires a user and lists with exit status 0', function () {
	clihard_fixture();

	[, $output] = clihard_run('cli/add_tree.php', array('--type=tree', '--name=' . CLIHARD_PREFIX . 'permtree'));
	expect(preg_match('/tree-id: \((\d+)\)/', $output, $matches))->toBe(1, $output);
	$tree = $matches[1];

	foreach (array('--list-users', '--list-trees', '--list-groups', '--list-hosts', '--list-graph-templates') as $list) {
		[$status, $output] = clihard_run('cli/add_perms.php', array($list));
		expect($status)->toBe(0, $list . "\n" . $output);
	}

	[$status, $output] = clihard_run('cli/add_perms.php', array('--list-graphs', '--host-id=' . clihard_fixture()['host']));
	expect($status)->toBe(0, $output);

	[$status, $output] = clihard_run('cli/add_perms.php', array('--item-type=tree', '--item-id=' . $tree));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('--user-id missing');

	[$status, $output] = clihard_run('cli/add_perms.php', array('--user-id=999999', '--item-type=tree', '--item-id=' . $tree));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('Invalid Userid: (999999)');

	[$status, $output] = clihard_run('cli/add_perms.php', array('--user-id=1', '--item-type=tree', '--item-id=' . $tree));
	expect($status)->toBe(0, $output)
		->and($output)->toContain("Success - Permission added for user-id (1) item-type (2) item-id ($tree)");

	foreach (array(array('--user-id=1', '--item-id=' . $tree . '.5'), array('--user-id=1;2', '--item-id=' . $tree)) as $args) {
		[$status, $output] = clihard_run('cli/add_perms.php', array_merge(array('--item-type=tree'), $args));
		expect($status)->toBe(1, $output)
			->and($output)->toContain('ERROR: Invalid --');
	}

	expect((int) clihard_cell('SELECT COUNT(*) FROM user_auth_perms WHERE type = 2 AND item_id = ?', array($tree + 1)))->toBe(0);
});

test('rebuild_poller_cache limits a rebuild to the requested device', function () {
	$fixture = clihard_fixture();

	[$status, $output] = clihard_run('cli/rebuild_poller_cache.php', array('--threads=0'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('valid Number of Treads');

	/* two devices so a rebuild of everything is distinguishable */
	clihard_new_device('pc', '192.0.2.50');

	[$status, $output] = clihard_run('cli/rebuild_poller_cache.php', array('--type=child', '--child=1', '--threads=1', '--host-id=' . $fixture['host'], '--host-template-id=0'));
	expect($status)->toBe(0, $output)
		->and($output)->toContain('with 1 hosts')
		->and($output)->not->toContain('Warning');

	$log        = clihard_root() . '/log/cacti.log';
	$log_start  = is_file($log) ? filesize($log) : 0;
	$php_binary = clihard_cell("SELECT value FROM settings WHERE name = 'path_php_binary'");
	$log_path   = clihard_cell("SELECT value FROM settings WHERE name = 'path_cactilog'");

	try {
		clihard_setting('path_php_binary', PHP_BINARY);
		clihard_setting('path_cactilog', $log);

		[$status, $output] = clihard_run('cli/rebuild_poller_cache.php', array('--host-id=' . $fixture['host'], '--threads=1'));
		expect($status)->toBe(0, $output)
			->and($output)->toContain('There are 1 hosts');
	} finally {
		clihard_setting('path_php_binary', $php_binary === false ? null : $php_binary);
		clihard_setting('path_cactilog', $log_path === false ? null : $log_path);
	}

	clearstatcache();

	if (is_readable($log)) {
		$appended = (string) file_get_contents($log, false, null, $log_start);
		expect($appended)->toContain('Child Started Process 1 with 1 hosts')
			->and($appended)->not->toContain('Deprecated script push_out_hosts.php');
	}
});

test('repair_database converts row formats with --dynamic without a fatal error', function () {
	clihard_fixture();

	/* give one base table a row format the option has to convert */
	clihard_exec('ALTER TABLE poller_time ROW_FORMAT=COMPACT');

	[$status, $output] = clihard_run('cli/repair_database.php', array('--tables', '--dynamic'));
	expect($status)->toBe(0, $output)
		->and($output)->not->toContain('Fatal')
		->and($output)->toContain("Changing table row format to Dynamic 'poller_time' Successful")
		->and($output)->toContain('Found');
	expect(clihard_cell('SELECT ROW_FORMAT FROM information_schema.TABLES WHERE TABLE_SCHEMA = SCHEMA() AND TABLE_NAME = ?', array('poller_time')))->toBe('Dynamic');

	[, $output] = clihard_run('cli/repair_database.php', array('--help'));
	expect($output)->toContain('Even without --force');
});

test('repair_database skips data sources whose device no longer exists', function () {
	$fixture = clihard_fixture();

	$local = clihard_insert('data_local', array('data_template_id' => $fixture['dt_plain'], 'host_id' => 999999, 'snmp_query_id' => 0, 'snmp_index' => ''));
	$dtd   = clihard_insert('data_template_data', array('local_data_template_data_id' => 0, 'local_data_id' => $local, 'data_template_id' => $fixture['dt_plain'], 'data_input_id' => 1, 'name' => CLIHARD_PREFIX . 'orphan'));
	clihard_insert('data_input_data', array('data_input_field_id' => 1, 'data_template_data_id' => $dtd, 't_value' => '', 'value' => ''));

	[$status, $output] = clihard_run('cli/repair_database.php');
	expect($status)->toBe(0, $output)
		->and($output)->toContain('Skipped 1 Data Sources entries whose Device no longer exists')
		->and($output)->not->toContain('Warning')
		->and($output)->not->toContain('Pushing out Device  ()');
});

test('repair_database reports invalid CDEFs and only checks the fields of the data input of a data source', function () {
	$fixture = clihard_fixture();

	/* a data source of Get SNMP Data (Indexed) that still has a row for the community field of Get SNMP Data */
	$local     = clihard_insert('data_local', array('data_template_id' => $fixture['dt_dq'], 'host_id' => $fixture['host'], 'snmp_query_id' => 0, 'snmp_index' => ''));
	$dtd       = clihard_insert('data_template_data', array('local_data_template_data_id' => 0, 'local_data_id' => $local, 'data_template_id' => $fixture['dt_dq'], 'data_input_id' => 2, 'name' => CLIHARD_PREFIX . 'stale'));
	$community = clihard_cell("SELECT id FROM data_input_fields WHERE data_input_id = 1 AND type_code = 'snmp_community'");
	$hostname  = clihard_cell("SELECT id FROM data_input_fields WHERE data_input_id = 1 AND type_code = 'hostname'");
	clihard_insert('data_input_data', array('data_input_field_id' => $community, 'data_template_data_id' => $dtd, 't_value' => '', 'value' => ''));
	clihard_insert('data_input_data', array('data_input_field_id' => $hostname, 'data_template_data_id' => $dtd, 't_value' => '', 'value' => ''));
	clihard_exec('INSERT INTO cdef_items (hash, cdef_id, sequence, type, value) VALUES (?, 999999, 1, 4, ?)', array(bin2hex(random_bytes(16)), 'CURRENT_DATA_SOURCE'));

	try {
		[$status, $output] = clihard_run('cli/repair_database.php');
	} finally {
		clihard_exec('DELETE FROM cdef_items WHERE cdef_id = 999999');
	}

	expect($status)->toBe(0, $output)
		->and($output)->toMatch('/NOTE: Found [1-9]\d* invalid CDEFs in Graph Templates\./')
		->and($output)->toContain('NOTE: Found 0 Device SNMP issues')
		->and($output)->not->toContain('Warning');
	expect(clihard_cell('SELECT value FROM data_input_data WHERE data_template_data_id = ? AND data_input_field_id = ?', array($dtd, $hostname)))->toBe('');
});

test('repair_database counts only the devices with SNMP issues and reports Data Templates of a missing Data Input', function () {
	$fixture = clihard_fixture();

	clihard_new_device('snmp_clean', '192.0.2.12');

	/* a Get SNMP Data data source whose community differs from the one of its device */
	$local     = clihard_insert('data_local', array('data_template_id' => $fixture['dt_plain'], 'host_id' => $fixture['host'], 'snmp_query_id' => 0, 'snmp_index' => ''));
	$dtd       = clihard_insert('data_template_data', array('local_data_template_data_id' => 0, 'local_data_id' => $local, 'data_template_id' => $fixture['dt_plain'], 'data_input_id' => 1, 'name' => CLIHARD_PREFIX . 'community'));
	$community = clihard_cell("SELECT id FROM data_input_fields WHERE data_input_id = 1 AND type_code = 'snmp_community'");
	$orphan    = clihard_insert('data_template_data', array('local_data_template_data_id' => 0, 'local_data_id' => 0, 'data_template_id' => $fixture['dt_plain'], 'data_input_id' => 999999, 'name' => CLIHARD_PREFIX . 'no_input'));
	clihard_insert('data_input_data', array('data_input_field_id' => $community, 'data_template_data_id' => $dtd, 't_value' => '', 'value' => 'stale'));

	try {
		[$status, $output]             = clihard_run('cli/repair_database.php');
		[$force_status, $force_output] = clihard_run('cli/repair_database.php', array('--force'));
	} finally {
		clihard_exec('DELETE FROM data_template_data WHERE id = ?', array($orphan));
	}

	expect($status)->toBe(0, $output)
		->and($output)->toContain('NOTE: Not repairing 1 Device SNMP issues in 1 Devices.')
		->and($output)->toMatch('/NOTE: Found [1-9]\d* invalid Data Inputs in Data Templates\./')
		->and($output)->not->toContain('Warning');
	expect($force_status)->toBe(0, $force_output)
		->and($force_output)->toContain('NOTE: Found and repaired 1 Device SNMP issues in 1 Devices.')
		->and($force_output)->not->toContain('Warning');
	expect(clihard_cell('SELECT value FROM data_input_data WHERE data_template_data_id = ? AND data_input_field_id = ?', array($dtd, $community)))->toBe('public');
});

test('poller_reindex_hosts releases only its own registration and fails on bad input', function () {
	clihard_fixture();

	clihard_exec("DELETE FROM processes WHERE tasktype = 'reindex'");

	[$status, $output] = clihard_run('cli/poller_reindex_hosts.php', array('--id=999999'));
	expect($status)->toBe(0, $output);
	expect((int) clihard_cell("SELECT COUNT(*) FROM processes WHERE tasktype = 'reindex'"))->toBe(0);

	/* another run, still alive, holds the registration */
	clihard_insert('processes', array('pid' => getmypid(), 'tasktype' => 'reindex', 'taskname' => 'master', 'taskid' => 0, 'timeout' => 86400));

	[$status, $output] = clihard_run('cli/poller_reindex_hosts.php', array('--id=999999', '--force'));
	expect($status)->toBe(0, $output);
	expect((int) clihard_cell("SELECT COUNT(*) FROM processes WHERE tasktype = 'reindex' AND pid = ?", array(getmypid())))->toBe(1);

	clihard_exec("DELETE FROM processes WHERE tasktype = 'reindex'");

	foreach (array(array('--id=abc'), array('--id=999999', '--qid=abc'), array('--id=' . clihard_fixture()['host'] . '.5'), array('--id=999999', '--qid=1.5')) as $args) {
		[$status, $output] = clihard_run('cli/poller_reindex_hosts.php', $args);
		expect($status)->toBe(1, $output);
	}
});

test('splice_rrd defaults the final file to the new RRDfile plus .new', function () {
	clihard_fixture();

	$rrdtool = trim((string) shell_exec('command -v rrdtool 2>/dev/null'));

	if ($rrdtool === '') {
		$this->markTestSkipped('rrdtool is not installed');
	}

	$dir = clihard_tmpdir();

	foreach (array('old', 'new') as $name) {
		exec(escapeshellarg($rrdtool) . ' create ' . escapeshellarg("$dir/$name.rrd") . ' --step 300 DS:value:GAUGE:600:U:U RRA:AVERAGE:0.5:1:12 2>&1', $ignored, $status);
		expect($status)->toBe(0);
	}

	clihard_setting('path_rrdtool', $rrdtool);

	/* the run leaves no working directory behind */
	if (!is_dir("$dir/tmp")) {
		mkdir("$dir/tmp", 0700);
	}

	putenv("TMPDIR=$dir/tmp");

	try {
		[$status, $output] = clihard_run('cli/splice_rrd.php', array("--oldrrd=$dir/old.rrd", "--newrrd=$dir/new.rrd", '--dryrun'), '', true);
		[$real_status, $real_output] = clihard_run('cli/splice_rrd.php', array("--oldrrd=$dir/old.rrd", "--newrrd=$dir/new.rrd"), '', true);
	} finally {
		putenv('TMPDIR');
		clihard_exec("DELETE FROM settings WHERE name = 'path_rrdtool'");

		$left = glob("$dir/tmp/*");
		exec('rm -rf ' . escapeshellarg("$dir/tmp"));
	}

	expect($status)->toBe(0, $output)
		->and($output)->toContain("$dir/new.rrd.new");
	expect($real_status)->toBe(0, $real_output)
		->and(file_exists("$dir/new.rrd.new"))->toBeTrue()
		->and($left)->toBe(array());

	[, $output] = clihard_run('cli/splice_rrd.php', array('--help'));
	expect($output)->toContain('--overwrite')
		->and($output)->not->toContain('timestamp');
});

test('reorder_data_query and host_update_template initialise their options', function () {
	$fixture = clihard_fixture();

	foreach (array(array('--host-id=999999'), array('--host-id=999999', '--qid=all')) as $args) {
		[$status, $output] = clihard_run('cli/reorder_data_query.php', $args);
		expect($status)->toBe(0, $output)
			->and($output)->not->toContain('Warning')
			->and($output)->not->toContain('ERROR');
	}

	foreach (array(array('--host-id=abc'), array('--host-id=999999', '--qid=abc')) as $args) {
		[$status, $output] = clihard_run('cli/reorder_data_query.php', $args);
		expect($status)->toBe(1, $output);
	}

	[$status, $output] = clihard_run('cli/host_update_template.php', array('--host-template=' . $fixture['host_template']));
	expect($status)->toBe(1, $output)
		->and($output)->not->toContain('Warning');

	[$status, $output] = clihard_run('cli/host_update_template.php', array('--host-id=' . $fixture['host'], '--host-template=' . $fixture['host_template']));
	expect($status)->toBe(0, $output)
		->and($output)->toContain('nothing was updated');
});

test('import tools explain empty files and template files given as packages', function () {
	clihard_fixture();

	$dir = clihard_tmpdir();

	file_put_contents("$dir/empty.xml", '');
	[$status, $output] = clihard_run('cli/import_template.php', array("--filename=$dir/empty.xml"));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('is empty');

	file_put_contents("$dir/plain.xml.gz", gzencode('<cacti><hash_0400000000000000000000000000000000000001><name>x</name></hash_0400000000000000000000000000000000000001></cacti>'));
	[$status, $output] = clihard_run('cli/import_package.php', array("--filename=$dir/plain.xml.gz"));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('is not a Cacti Package')
		->and($output)->not->toContain('Warning');
});

test('cli tools print the right banners and exit non-zero on errors', function () {
	clihard_fixture();

	[, $output] = clihard_run('cli/plugin_manage.php', array('--version'));
	expect($output)->toContain('Cacti Plugin Manage Utility');

	[, $output] = clihard_run('cli/refresh_csrf.php', array('--version'));
	expect($output)->toContain('Cacti Refresh CSRF Utility');

	[$status, $output] = clihard_run('cli/analyze_database.php');
	expect($status)->toBe(0, $output)
		->and($output)->toContain('Analyzing Tables for Local Database');

	$failures = array(
		array('cli/convert_tables.php', array(), 'Must select either'),
		array('cli/convert_tables.php', array('--table=' . CLIHARD_PREFIX . 'nosuch', '--innodb'), 'does not Exist'),
		array('cli/convert_tables.php', array('--table=host', '--skip-innodb=host'), 'at the same time'),
		array('cli/convert_tables.php', array('--skip-innodb=' . CLIHARD_PREFIX . 'nosuch', '--utf8'), 'does not Exist'),
		array('cli/structure_rra_paths.php', array(), 'Performance Booster required'),
		array('poller_boost.php', array('--bogus'), 'Invalid Parameter'),
		array('cli/poller_data_sources_reapply_names.php', array('--host-id=abc'), 'host_id'),
		array('cli/sqltable_to_php.php', array('--table=' . CLIHARD_PREFIX . 'nosuch'), 'does not exist'),
		array('cli/remove_device.php', array('--id=999999', '--confirm'), 'No matching devices'),
		array('cli/repair_graphs.php', array('--graph-template-id=1'), '--show-sql or --execute'),
		array('poller.php', array('--poller=999999'), 'Data Collector (999999) does not exist'),
		array('poller.php', array('--poller=abc'), 'Data Collector (abc) does not exist'),
		array('cli/plugin_manage.php', array('--plugin=' . CLIHARD_PREFIX . 'x', '--instal'), 'Invalid Argument: (--instal)'),
		array('cli/plugin_manage.php', array(), 'usage: plugin_manage.php'),
		array('cli/audit_database.php', array('--reprt'), 'Invalid Argument: (--reprt)'),
		array('cli/float_rrdfiles.php', array('--start=10', '--end=20', '--threads=0'), 'value of 0 for --threads is invalid'),
		array('cli/float_rrdfiles.php', array('--start=10', '--end=20', '--threads=abc'), 'value of abc for --threads is invalid'),
		array('cli/float_rrdfiles.php', array('--start=20', '--end=10'), 'equal to or greater than the End Time'),
	);

	$pollers = clihard_cell('SELECT COUNT(*) FROM poller');

	foreach ($failures as [$script, $args, $message]) {
		[$status, $output] = clihard_run($script, $args);
		expect($status)->toBe(1, $script . ' ' . implode(' ', $args) . "\n" . $output)
			->and($output)->toContain($message);
	}

	expect(clihard_cell('SELECT COUNT(*) FROM poller'))->toBe($pollers);

	[$status, $output] = clihard_run('cli/convert_tables.php', array('--table=' . CLIHARD_PREFIX . 'nosuch', '--utf8'));
	expect($output)->toContain('Converting Tables for Local Database');

	$boost = clihard_cell("SELECT value FROM settings WHERE name = 'boost_rrd_update_enable'");

	try {
		clihard_setting('boost_rrd_update_enable', 'on');

		foreach (array(array(array('--host-id=-1'), 'Device ID'), array(array('--host-template-id=-1'), 'Device Template ID'), array(array(), '--proceed')) as [$args, $message]) {
			[$status, $output] = clihard_run('cli/structure_rra_paths.php', $args);
			expect($status)->toBe(1, $output)
				->and($output)->toContain($message);
		}
	} finally {
		clihard_setting('boost_rrd_update_enable', $boost === false ? null : $boost);
	}
});

test('script_server reads the environment from --environ', function () {
	clihard_fixture();

	[, $output] = clihard_run('script_server.php', array('--environ=realtime', '--poller=1'), "quit\n");
	expect($output)->toContain('Parent is realtime');
});

test('batchgapfix and poller_recovery exit non-zero on invalid parameters', function () {
	clihard_fixture();

	foreach (array('cli/batchgapfix.php', 'poller_recovery.php') as $script) {
		[$status, $output] = clihard_run($script, array('--bogus'));
		expect($status)->toBe(1, $script . "\n" . $output)
			->and($output)->toContain('Invalid Parameter');
	}

	[, $output] = clihard_run('poller_recovery.php', array('--version'));
	expect($output)->toContain('Cacti Poller Recovery Utility')
		->and($output)->not->toContain('Boost');
});

test('removespikes prints plain text errors and accepts a path relative to the current directory', function () {
	clihard_fixture();

	$dir = clihard_tmpdir();

	[$status, $output] = clihard_run('cli/removespikes.php', array("--rrdfile=$dir/missing.rrd", '--dryrun'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain("FATAL: File '$dir/missing.rrd' does not exist.\n")
		->and($output)->not->toContain('&#039;');

	$name = CLIHARD_PREFIX . getmypid() . '.rrd';
	touch(clihard_root() . '/rra/' . $name);

	try {
		[, $output] = clihard_run('cli/removespikes.php', array('--rrdfile=rra/' . $name, '--dryrun'));
		expect($output)->not->toContain('outside the RRA directory');
	} finally {
		unlink(clihard_root() . '/rra/' . $name);
	}
});

test('poller_spikekill only checks the graph templates when a run is due', function () {
	clihard_fixture();

	$saved = array();

	foreach (array('spikekill_batch', 'spikekill_templates', 'spikekill_lastrun', 'spikekill_basetime') as $name) {
		$saved[$name] = clihard_cell('SELECT value FROM settings WHERE name = ?', array($name));
		clihard_setting($name, null);
	}

	try {
		[$status, $output] = clihard_run('poller_spikekill.php');
		expect($status)->toBe(0, $output)
			->and($output)->not->toContain('ERROR');

		[$status, $output] = clihard_run('poller_spikekill.php', array('--force'));
		expect($status)->toBe(1, $output)
			->and($output)->toContain('No valid Graph Templates selected');

		/* a scheduled run that fails validation must not use up the interval */
		clihard_setting('spikekill_batch', '1');
		clihard_setting('spikekill_basetime', date('H:i'));

		[$status, $output] = clihard_run('poller_spikekill.php');
		expect($status)->toBe(1, $output)
			->and($output)->toContain('No valid Graph Templates selected');
		expect(clihard_cell("SELECT value FROM settings WHERE name = 'spikekill_lastrun'"))->toBeFalse();

		clihard_setting('spikekill_templates', '999999');

		[$status, $output] = clihard_run('poller_spikekill.php');
		expect($status)->toBe(0, $output);
		expect((int) clihard_cell("SELECT value FROM settings WHERE name = 'spikekill_lastrun'"))->toBeGreaterThan(0);
	} finally {
		foreach ($saved as $name => $value) {
			clihard_setting($name, $value === false ? null : $value);
		}

		clihard_exec("DELETE FROM processes WHERE tasktype = 'spikekill'");
	}
});

test('poller_automation reports a network that does not exist', function () {
	clihard_fixture();

	[$status, $output] = clihard_run('poller_automation.php', array('--network=999999'));
	expect($status)->toBe(1, $output)
		->and($output)->toContain('The Network ID: 999999 does not exist')
		->and($output)->not->toContain('is disabled');
});
