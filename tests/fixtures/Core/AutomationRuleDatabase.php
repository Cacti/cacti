<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the automation rule, import and preview functions of
 * lib/api_automation.php against the disposable cacti_dq_test MariaDB database
 * (CACTI_DQ_DB_*), with the tables of cacti.sql, and checks the rows they leave.
 * Only the PDO connection is replaced; no device is contacted.
 */

namespace Cacti\Tests\AutomationRuleDatabase;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

// "web" reports the import results as a page does
if (($argv[1] ?? '') === 'web') {
	define('CACTI_WEB', true);
	// include/global.php defines it again, and the notice would be sent before the session headers
	set_error_handler(static fn (int $level, string $message) : bool => str_contains($message, 'CACTI_WEB'), E_WARNING);
}

require $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/FixtureCoverage.php';

foreach (['api_automation', 'api_automation_tools', 'api_device', 'api_tree', 'data_query', 'html', 'html_filter', 'html_form', 'html_utility', 'poller', 'snmp', 'template', 'utility'] as $library) {
	require_once $root . '/lib/' . $library . '.php';
}

const TREE_HOST  = TREE_ITEM_TYPE_HOST;
const TREE_GRAPH = TREE_ITEM_TYPE_GRAPH;

$GLOBALS['passed'] = 0;

function check(mixed $actual, mixed $expected, string $label) : void {
	if ($actual !== $expected) {
		throw new \RuntimeException('Failed: ' . $label . "\nexpected " . json_encode($expected) . "\nactual   " . json_encode($actual));
	}

	$GLOBALS['passed']++;
}

function sql(string $query, array $params = []) : \PDOStatement {
	$statement = $GLOBALS['pdo']->prepare($query);
	$statement->execute($params);

	return $statement;
}

function column(string $query, array $params = []) : array {
	return array_map(strval(...), sql($query, $params)->fetchAll(\PDO::FETCH_COLUMN));
}

$database_default = getenv('CACTI_DQ_DB_NAME') ?: 'cacti_dq_test';

if (!preg_match('/^cacti_dq_test(?:_[a-z0-9]+)?$/D', $database_default)) {
	throw new \RuntimeException('Use a disposable cacti_dq_test database');
}

$database_hostname = getenv('CACTI_DQ_DB_HOST') ?: '127.0.0.1';
$database_port     = getenv('CACTI_DQ_DB_PORT') ?: '3306';
$pdo               = new \PDO("mysql:host=$database_hostname;port=$database_port;dbname=$database_default;charset=utf8mb4",
	getenv('CACTI_DQ_DB_USER') ?: 'root', getenv('CACTI_DQ_DB_PASSWORD') ?: '',
	[\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

// cacti.sql holds zero dates and columns without defaults, as a Cacti connection allows
$pdo->exec("SET SESSION sql_mode=''");

foreach (['database_default', 'database_hostname', 'database_port', 'pdo'] as $name) {
	$GLOBALS[$name] = $$name;
}

$GLOBALS['database_sessions'] = ["$database_hostname:$database_port:$database_default" => $pdo];

$schema = file_get_contents($root . '/cacti.sql');
$tables = ['automation_devices', 'automation_graph_rule_items', 'automation_graph_rules', 'automation_match_rule_items',
	'automation_networks', 'automation_snmp', 'automation_snmp_items', 'automation_templates', 'automation_templates_rules',
	'automation_tree_rule_items', 'automation_tree_rules', 'data_template', 'data_template_rrd', 'graph_local', 'graph_templates',
	'graph_templates_graph', 'graph_tree', 'graph_tree_items', 'host', 'host_snmp_cache', 'host_snmp_query', 'host_template',
	'settings', 'settings_user', 'sites', 'snmp_query', 'snmp_query_graph', 'data_local', 'plugin_hooks', 'plugin_config', 'poller', 'poller_item', 'poller_reindex', 'host_graph', 'host_template_graph', 'host_template_snmp_query',
	'data_template_data', 'data_input_data', 'data_input_fields', 'snmpagent_cache', 'snmpagent_cache_notifications', 'snmpagent_cache_textual_conventions'];

foreach ($tables as $table) {
	if (!preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $schema, $match)) {
		throw new \RuntimeException('Missing production schema for ' . $table);
	}

	$pdo->exec('DROP TABLE IF EXISTS ' . $table);
	$pdo->exec($match[0]);
}

foreach (['plugin_thold_host_template', 'thold_template'] as $table) {
	$pdo->exec('DROP TABLE IF EXISTS ' . $table);
}

$_SESSION[SESS_USER_ID] = 1;

// the checks below read what the library logs
$log = tempnam(sys_get_temp_dir(), 'cacti-automation-log-');
\set_config_option('path_cactilog', $log);

sql("INSERT INTO host_template (id, hash, name) VALUES (1, ?, 'Router'), (2, ?, 'Switch'), (3, ?, 'Server')", [md5('router'), md5('switch'), md5('server')]);
sql("INSERT INTO sites (id, name, disabled) VALUES (1, 'Closed', 'on')");
sql("INSERT INTO host (id, host_template_id, site_id, description, hostname, status) VALUES (3, 1, 1, 'device-a', '192.0.2.1', 3), (2, 2, 0, 'device-b', '192.0.2.2', 3), (1, 3, 0, 'device-c', '192.0.2.3', 3)");
sql("INSERT INTO graph_tree (id, name, enabled, user_id, sequence) VALUES (1, 'Default', 'on', 1, 1)");

/*
 * Device rules with associated rules.  The Router rule is listed twice, as two
 * device rules may name one Device Template, and one associated rule is off.
 */
sql('INSERT INTO automation_templates (id, hash, host_template, sequence) VALUES (10, ?, 1, 1), (11, ?, 2, 2), (12, ?, 1, 3)', [md5('dr10'), md5('dr11'), md5('dr12')]);

foreach ([[1, 'router rule', TREE_HOST, 'on'], [2, 'switch rule', TREE_HOST, 'on'], [3, 'general rule', TREE_HOST, 'on'], [4, 'router rule off', TREE_HOST, ''],
	[5, 'router graphs', TREE_GRAPH, 'on'], [6, 'switch graphs', TREE_GRAPH, 'on'], [7, 'router last', TREE_HOST, 'on']] as [$id, $name, $leaf, $enabled]) {
	sql('INSERT INTO automation_tree_rules (id, hash, name, tree_id, leaf_type, host_grouping_type, enabled) VALUES (?, ?, ?, 1, ?, 1, ?)', [$id, md5('tree' . $id), $name, $leaf, $enabled]);
	sql('INSERT INTO automation_tree_rule_items (hash, rule_id, sequence, field, search_pattern) VALUES (?, ?, 1, ?, ?)', [md5('item' . $id), $id, AUTOMATION_TREE_ITEM_TYPE_STRING, $name]);
	sql("INSERT INTO automation_match_rule_items (hash, rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (?, ?, 3, 1, 0, 'h.description', 1, 'device')", [md5('match' . $id), $id]);
}

sql("INSERT INTO automation_templates_rules (id, hash, template_id, rule_type, rule_id, sequence, exit_rules) VALUES
	(1, '1', 10, 2, 1, 1, '1'), (2, '2', 11, 2, 2, 1, '0'), (3, '3', 10, 2, 4, 2, '0'), (4, '4', 10, 2, 5, 3, '0'), (5, '5', 11, 2, 6, 2, '0'), (6, '6', 10, 2, 7, 4, '0')");

// A Device Template with associated Tree Rules runs only those; one without runs every enabled rule.
foreach ([3, 2, 1] as $host_id) {
	\automation_execute_device_create_tree($host_id);
}

$branches = 'SELECT p.title FROM graph_tree_items AS i INNER JOIN graph_tree_items AS p ON p.id = i.parent WHERE i.host_id = ? ORDER BY p.title';
check(column($branches, [3]), ['router rule'], 'a device runs the rules of its own Device Template and stops at Exit On Match');
check(column($branches, [2]), ['switch rule'], 'a device skips the rules of another Device Template');
check(column($branches, [1]), ['general rule', 'router last', 'router rule', 'switch rule'], 'a device without associated rules runs every enabled rule');

sql('INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (1, 1, 3), (2, 1, 1)');
sql("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (1, 1, 'Graph 1', 'Graph 1'), (2, 1, 'Graph 2', 'Graph 2')");
\automation_execute_graph_create_tree(1);
\automation_execute_graph_create_tree(2);

$branches = 'SELECT p.title FROM graph_tree_items AS i INNER JOIN graph_tree_items AS p ON p.id = i.parent WHERE i.local_graph_id = ? ORDER BY p.title';
check(column($branches, [1]), ['router graphs'], 'a graph runs the rules of its device\'s Device Template');
check(column($branches, [2]), ['router graphs', 'switch graphs'], 'a graph of a device without associated rules runs every enabled rule');

// Deleting a rule leaves its association behind, where the Device Rule page no longer shows it.
sql('INSERT INTO automation_templates (id, hash, host_template, sequence) VALUES (13, ?, 3, 4)', [md5('dr13')]);
sql("INSERT INTO automation_templates_rules (id, hash, template_id, rule_type, rule_id, sequence, exit_rules) VALUES (7, '7', 13, 2, 999, 1, '0')");
sql('DELETE FROM graph_tree_items');
\automation_execute_device_create_tree(1);
\automation_execute_graph_create_tree(2);
check(column($branches, [2]), ['router graphs', 'switch graphs'], 'an association with a deleted rule does not hold back the graph rules');
$branches = str_replace('i.local_graph_id = ?', 'i.host_id = ?', $branches);
check(column($branches, [1]), ['general rule', 'router last', 'router rule', 'switch rule'], 'an association with a deleted rule does not hold back the device rules');

// Two device rules may name one Device Template; their rules run in the order of the device rules.
sql('INSERT INTO automation_templates (id, hash, host_template, sequence) VALUES (14, ?, 3, 5)', [md5('dr14')]);
sql("INSERT INTO automation_templates_rules (id, hash, template_id, rule_type, rule_id, sequence, exit_rules) VALUES (8, '8', 13, 2, 3, 2, '0'), (9, '9', 14, 2, 7, 1, '1'), (10, '10', 14, 2, 1, 2, '0')");
sql('DELETE FROM graph_tree_items');
\automation_execute_device_create_tree(1);
check(column($branches, [1]), ['general rule', 'router last'], 'the rules of the first device rule run before those of the second');
sql('DELETE FROM automation_templates WHERE id IN (13, 14)');
sql('DELETE FROM automation_templates_rules WHERE id > 6');

/*
 * Graph Rules.  The rule of each device is told apart by the missing field its
 * item names, which create_dq_graphs() reports before it creates anything.
 */
sql('INSERT INTO host_snmp_query (host_id, snmp_query_id) VALUES (3, 1), (2, 1), (1, 1)');

foreach ([[1, 'router'], [2, 'switch'], [3, 'general']] as [$id, $name]) {
	sql("INSERT INTO automation_graph_rules (id, hash, name, snmp_query_id, graph_type_id, enabled) VALUES (?, ?, ?, 1, 1, 'on')", [$id, md5('graph' . $id), $name]);
	sql("INSERT INTO automation_graph_rule_items (hash, rule_id, sequence, operation, field, operator, pattern) VALUES (?, ?, 1, 0, ?, 1, 'x')", [md5('graphitem' . $id), $id, 'missing' . $name]);
	sql("INSERT INTO automation_match_rule_items (hash, rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (?, ?, 1, 1, 0, 'h.description', 1, 'device')", [md5('graphmatch' . $id), $id]);
}

sql("INSERT INTO automation_templates_rules (id, hash, template_id, rule_type, rule_id, sequence, exit_rules) VALUES (7, '7', 10, 1, 1, 1, '0'), (8, '8', 12, 1, 1, 1, '0'), (9, '9', 11, 1, 2, 1, '0'), (10, '10', 15, 1, 999, 1, '0')");
sql('INSERT INTO automation_templates (id, hash, host_template, sequence) VALUES (15, ?, 3, 6)', [md5('dr15')]);

foreach ([3 => ['missingrouter'], 2 => ['missingswitch'], 1 => ['missingrouter', 'missingswitch', 'missinggeneral']] as $host_id => $expected) {
	file_put_contents($log, '');
	\automation_execute_data_query($host_id, 1);
	preg_match_all('/SQL column (\w+) that/', file_get_contents($log), $matches);
	check($matches[1], $expected, 'Graph Rules run for device ' . $host_id);
}

// An import that is refused reports why, reports no success and leaves every row as it was.
$rows = static function () use ($pdo) : array {
	$present = $pdo->query('SHOW TABLES WHERE Tables_in_' . $GLOBALS['database_default'] . " REGEXP '^(automation_|graph_tree|thold_template|plugin_thold)'")->fetchAll(\PDO::FETCH_COLUMN);

	return array_map(static fn (string $table) : array => sql('SELECT * FROM ' . $table)->fetchAll(\PDO::FETCH_ASSOC), array_combine($present, $present));
};
$refused = static function (string $label, callable $import) use ($rows) : array {
	$before = $rows();
	$result = $import();

	check([isset($result['success']), cacti_sizeof($result['failure'] ?? []) + cacti_sizeof($result['errors'] ?? []) > 0], [false, true], $label . ' is reported');
	check($rows(), $before, $label . ' saves nothing');
	check($GLOBALS['pdo']->inTransaction(), false, $label . ' leaves no transaction open');

	return $result;
};

// An entry that ends in an error, or that finds no database, is not saved either.
$before = $rows();
$thrown = '';

try {
	\automation_import_entry(static function () : array {
		\sql_save(['id' => 0, 'hash' => md5('thrown'), 'name' => 'thrown'], 'automation_snmp');

		throw new \RuntimeException('expected');
	});
} catch (\RuntimeException $e) {
	$thrown = $e->getMessage();
}
check([$thrown, $pdo->inTransaction(), $rows()], ['expected', false, $before], 'an entry that ends in an error');

$sessions                     = $GLOBALS['database_sessions'];
$GLOBALS['database_sessions'] = [];
$result                       = \automation_import_entry(static fn () : array => ['success' => ['unexpected']]);
$GLOBALS['database_sessions'] = $sessions;
check(array_keys($result), ['failure'], 'an entry without a database connection');

// Two trees may hold branches with the same name.
$branch = [['title' => 'Core', 'host_grouping_type' => 1, 'sort_children_type' => 1], ['title' => 'Racks', 'host_grouping_type' => 1, 'sort_children_type' => 1]];
$north  = \automation_tree_rule_create_tree(['name' => 'North', 'sort_type' => 1], $branch);
$south  = \automation_tree_rule_create_tree(['name' => 'South', 'sort_type' => 1], $branch);
check(array_map(intval(...), \automation_tree_rule_create_tree(['name' => 'North', 'sort_type' => 1], $branch)), array_map(intval(...), $north), 'a second import reuses the branches');
check(column('SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = ?', [$south[0]]), ['2'], 'the second tree has its own branches');
check(column('SELECT graph_tree_id FROM graph_tree_items WHERE id = ?', [$south[1]]), [(string) $south[0]], 'the returned branch belongs to the second tree');

// SNMP options: the order of the keys does not matter, and nothing is saved without a hash.
$option = ['name' => 'Options', 'hash' => md5('options'), 'snmp_items' => [['hash' => md5('option item'), 'sequence' => 1, 'snmp_version' => 2, 'snmp_community' => 'fixture']]];
$result = \automation_snmp_option_import($option);
check([cacti_sizeof($result['success']), isset($result['failure'])], [2, false], 'SNMP options imported');
check(column('SELECT hash FROM automation_snmp'), [md5('options')], 'the option set keeps its hash');
$result = \automation_snmp_option_import(['snmp_items' => $option['snmp_items'], 'hash' => md5('options'), 'name' => 'Options']);
check(column('SELECT CONCAT(s.name, i.sequence) FROM automation_snmp AS s INNER JOIN automation_snmp_items AS i ON i.snmp_id = s.id'), ['Options1'], 'a second import updates the same rows');

foreach ([['name' => 'No hash'], ['hash' => md5('no name')], ['hash' => ['x'], 'name' => ['y']]] as $damaged) {
	$result = \automation_snmp_option_import($damaged + ['snmp_items' => $option['snmp_items']]);
	check([array_keys($result), column('SELECT COUNT(*) FROM automation_snmp'), column('SELECT COUNT(*) FROM automation_snmp_items')], [['failure'], ['1'], ['1']], 'damaged SNMP options are not saved');
}

$bad_option = ['hash' => md5('x'), 'unknown' => 1];
$refused('an option set with an option that cannot be saved', static fn () => \automation_snmp_option_import(['name' => 'New', 'hash' => md5('bad item'), 'snmp_items' => [['hash' => md5('y')] + $option['snmp_items'][0], $bad_option]]));
$refused('an update of an option set with an option that cannot be saved', static fn () => \automation_snmp_option_import(['name' => 'Renamed', 'snmp_items' => [['snmp_community' => 'changed'] + $option['snmp_items'][0], $bad_option]] + $option));

foreach (['x', null, 1, [], ['x']] as $damaged) {
	$refused('the SNMP option set ' . json_encode($damaged), static fn () => \automation_snmp_option_import($damaged));
}

foreach (['x', ['x'], [[]], [['hash' => ['x']]], [['snmp_community' => 'fixture']], [['hash' => md5('z'), 'snmp_community' => ['x']]]] as $damaged) {
	$refused('the SNMP options ' . json_encode($damaged), static fn () => \automation_snmp_option_import(['hash' => md5('z'), 'name' => 'z', 'snmp_items' => $damaged]));
}

sql('RENAME TABLE automation_snmp TO automation_snmp_away');
sql('CREATE TABLE automation_snmp AS SELECT id, hash FROM automation_snmp_away');
$result = \automation_snmp_option_import(['hash' => md5('unsaved')] + $option);
sql('DROP TABLE automation_snmp');
sql('RENAME TABLE automation_snmp_away TO automation_snmp');
check([array_keys($result), column('SELECT COUNT(*) FROM automation_snmp_items')], [['failure'], ['1']], 'the items of an option set that was not saved are not imported');

// Networks: a rejected network saves nothing and does not affect the next one.
$network = static fn (string $name, array $extra = []) : array => $extra + [
	'hash' => md5($name), 'name' => $name, 'subnet_range' => '192.0.2.0/30', 'enabled' => '', 'snmp_id' => md5('snmp ' . $name),
	'snmp' => ['hash' => md5('snmp ' . $name), 'name' => 'snmp ' . $name, 'snmp_items' => []]];
$no_options = $network('no options');
$no_name    = $network('bad options', ['snmp' => ['hash' => '', 'snmp_items' => []], 'snmp_id' => '']);
unset($no_options['snmp']);
$result = \automation_network_import(['network' => [$network('unknown column', ['nonsense' => 1]), $no_options, $network('no hash', ['hash' => null]), $no_name, $network('first'), $network('second')]]);
$names  = column('SELECT n.name FROM automation_networks AS n INNER JOIN automation_snmp AS s ON s.id = n.snmp_id ORDER BY n.id');
check($names, ['first', 'second'], 'valid networks are imported after rejected ones');
check(column("SELECT name FROM automation_snmp WHERE name LIKE 'snmp %' ORDER BY id"), ['snmp first', 'snmp second'], 'SNMP options of a rejected network are not imported');
check(cacti_sizeof($result['success']), 4, 'every imported network is reported');
check(str_contains(implode(' ', $result['success']), 'second'), true, 'a network is reported by its name');
check(cacti_sizeof($result['errors']), 4, 'every rejected network is reported');
check(str_contains(implode(' ', $result['failure']), 'bad options'), true, 'a network without usable SNMP options is reported by its name');
check(array_keys(\automation_network_import(false)), ['failure'], 'data that is not a network export is reported');

$items = [['hash' => md5('network item'), 'sequence' => 1, 'snmp_version' => 2, 'snmp_community' => 'fixture']];
$refused('a new network with a refused SNMP option', static fn () => \automation_network_import(['network' => [$network('partial', ['snmp' => ['hash' => md5('partial set'), 'name' => 'partial', 'snmp_items' => [$items[0], $bad_option]], 'snmp_id' => md5('partial set')])]]));
check(array_keys(\automation_network_import(['network' => [$network('first', ['snmp' => ['snmp_items' => $items] + $network('first')['snmp']])]])), ['success'], 'a network is updated');
$changed = ['hash' => md5('snmp first'), 'name' => 'renamed', 'snmp_items' => [['snmp_community' => 'changed'] + $items[0], $bad_option]];
$refused('an existing network with a refused SNMP option', static fn () => \automation_network_import(['network' => [$network('first', ['subnet_range' => '192.0.2.64/30', 'snmp' => $changed])]]));

foreach (['x', null, [], ['x']] as $damaged) {
	$refused('the network ' . json_encode($damaged), static fn () => \automation_network_import(['network' => [$damaged]]));
}

foreach ([['snmp_id', md5('gone')], ['snmp_id', ''], ['snmp_id', ['x']], ['name', ''], ['name', ['x']], ['hash', ['x']], ['subnet_range', ['x']], ['snmp', 'x'], ['snmp', ['x']]] as [$column, $value]) {
	$refused('the network column ' . json_encode([$column, $value]), static fn () => \automation_network_import(['network' => [$network('list', [$column => $value])]]));
}

foreach (['x', null, 1, []] as $damaged) {
	$refused('the network list ' . json_encode($damaged), static fn () => \automation_network_import(['network' => $damaged]));
}

// The option set and network that Cacti ships with have no hash until the Device Rules page gives them one.
$result = \automation_network_import(['network' => [$network('shipped', ['hash' => '', 'snmp' => ['hash' => '', 'name' => 'shipped options', 'snmp_items' => []], 'snmp_id' => ''])]]);
check(array_keys($result), ['success'], 'a network with an empty hash is imported');
check(column("SELECT s.name FROM automation_networks AS n INNER JOIN automation_snmp AS s ON s.id = n.snmp_id WHERE n.name = 'shipped'"), ['shipped options'], 'a network with an empty hash keeps its SNMP options');

// A rule that cannot be saved leaves no rule items behind, and the next rule is still imported.
sql("INSERT INTO snmp_query (id, hash, name) VALUES (1, ?, 'Query')", [md5('query')]);
sql("INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (1, ?, 1, 'Graph', 1)", [md5('query graph')]);

$items      = static fn (string $name, int $type) : array => [['hash' => md5($name . $type), 'rule_type' => $type, 'sequence' => 1, 'operation' => 0, 'field' => 'h.description', 'operator' => 1, 'pattern' => 'device']];
$graph_rule = static fn (string $name, array $extra = []) : array => $extra + [
	'hash'             => md5($name), 'name' => $name, 'snmp_query_id' => md5('query'), 'graph_type_id' => md5('query graph'), 'enabled' => '',
	'graph_rule_items' => [['hash' => md5($name . 'item'), 'sequence' => 1, 'operation' => 0, 'field' => 'ifName', 'operator' => 1, 'pattern' => 'x']], 'graph_match_items' => $items($name, 1)];
$tree_rule  = static fn (string $name, array $extra = []) : array => $extra + [
	'hash'            => md5($name), 'name' => $name, 'leaf_type' => TREE_HOST, 'host_grouping_type' => 1, 'enabled' => '',
	'tree_data'       => ['name' => 'Tree ' . $name, 'sort_type' => 1], 'tree_branch_data' => [$branch[0]],
	'tree_rule_items' => [['hash' => md5($name . 'item'), 'sequence' => 1, 'field' => 'h.description', 'search_pattern' => 'x', 'replace_pattern' => '']], 'tree_match_items' => $items($name, 3)];
$orphans    = static fn () : array => column('SELECT COUNT(*) FROM automation_match_rule_items WHERE rule_id = 0
	UNION ALL SELECT COUNT(*) FROM automation_graph_rule_items WHERE rule_id = 0
	UNION ALL SELECT COUNT(*) FROM automation_tree_rule_items WHERE rule_id = 0
	UNION ALL SELECT COUNT(*) FROM automation_templates_rules WHERE template_id = 0 OR rule_id = 0');

$result = \automation_graph_rule_import(['graph_rules' => [$graph_rule('bad graph rule', ['nonsense' => 1]), $graph_rule('good graph rule')]]);
check([cacti_sizeof($result['failure']), cacti_sizeof($result['success']), $orphans()], [1, 3, ['0', '0', '0', '0']], 'graph rule import');

$result = \automation_tree_rule_import(['tree_rules' => [$tree_rule('bad tree rule', ['nonsense' => 1]), $tree_rule('good tree rule')]], true);
check([cacti_sizeof($result['failure']), cacti_sizeof($result['success']), $orphans()], [1, 3, ['0', '0', '0', '0']], 'tree rule import');

// A rule with a refused item, tree or branch is not saved without it.
$bad_item = ['hash' => md5('refused item'), 'sequence' => 2, 'nonsense' => 1, 'field' => 'ifName'];
$existing = $graph_rule('good graph rule', ['name' => 'renamed']);

foreach ([$graph_rule('two conditions', ['enabled' => 'on']), $existing] as $rule) {
	foreach (['graph_rule_items', 'graph_match_items'] as $list) {
		$changed = [$list => array_merge($rule[$list], [$bad_item])] + $rule;
		$refused('a Graph Rule with a refused item in ' . $list, static fn () => \automation_graph_rule_import(['graph_rules' => [$changed]]));
	}
}

foreach ([['tree_rule_items' => [$bad_item]], ['tree_match_items' => [$bad_item]], ['nonsense' => 1], ['tree_data' => ['name' => 'Tree bad', 'sort_type' => 1, 'nonsense' => 1], 'tree_branch_data' => [$branch[0], ['title' => 'Bad', 'nonsense' => 1]]]] as $bad) {
	$refused('a Tree Rule with ' . json_encode($bad), static fn () => \automation_tree_rule_import(['tree_rules' => [$tree_rule('branches', $bad)]], true));
}

sql("CREATE TRIGGER refuse_rank BEFORE UPDATE ON graph_tree_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused rank'");

try {
	$rank = $tree_rule('ordering', ['tree_branch_data' => [['position' => 50] + $branch[0]]]);
	$refused('a failed branch ordering write', static fn () => \automation_tree_rule_import(['tree_rules' => [$rank]], true));
} finally {
	sql('DROP TRIGGER refuse_rank');
}

sql('RENAME TABLE graph_tree TO graph_tree_away');
sql('CREATE TABLE graph_tree AS SELECT id, name, sequence FROM graph_tree_away');
$refused('a Tree Rule whose tree cannot be saved', static fn () => \automation_tree_rule_import(['tree_rules' => [$tree_rule('no new tree')]], true));
sql('DROP TABLE graph_tree');
sql('RENAME TABLE graph_tree_away TO graph_tree');

$existing = $tree_rule('good tree rule', ['name' => 'renamed', 'tree_rule_items' => [$bad_item]]);
$refused('an update of a Tree Rule', static fn () => \automation_tree_rule_import(['tree_rules' => [$existing]], true));

// Entries of the wrong shape are refused before anything is read from them.
foreach (['graph_rules', 'tree_rules', 'device'] as $type) {
	$import = ['graph_rules' => \automation_graph_rule_import(...), 'tree_rules' => \automation_tree_rule_import(...), 'device' => \automation_template_import(...)][$type];

	foreach (['x', null, 1, [], ['x'], [null], [[]], [['x']], [['hash' => md5('nameless')]]] as $damaged) {
		$refused($type . ' ' . json_encode($damaged), static fn () => $import([$type => $damaged]));
	}
}

foreach ([['name', ['x']], ['hash', ['x']], ['snmp_query_id', ['x']], ['graph_rule_items', [['hash' => ['x'], 'field' => 'ifName']]], ['graph_rule_items', [['field' => 'ifName']]],
	['graph_match_items', [['hash' => md5('x'), 'field' => 'ifName', 'pattern' => ['x']]]]] as [$column, $value]) {
	$refused('the Graph Rule column ' . json_encode([$column, $value]), static fn () => \automation_graph_rule_import(['graph_rules' => [$graph_rule('list', [$column => $value])]]));
}

foreach ([['name', ['x']], ['hash', ['x']], ['leaf_type', ['x']], ['tree_data', 'x'], ['tree_data', ['sort_type' => 1]], ['tree_data', ['name' => ['x'], 'sort_type' => 1]],
	['tree_branch_data', 'x'], ['tree_branch_data', ['x']],
	['tree_branch_data', [['title' => ['x']]]], ['tree_branch_data', [['sort_children_type' => 1]]]] as [$column, $value]) {
	$refused('the Tree Rule column ' . json_encode([$column, $value]), static fn () => \automation_tree_rule_import(['tree_rules' => [$tree_rule('list', [$column => $value])]], true));
}

// A rule exported without a tree names none.
$result = \automation_tree_rule_import(['tree_rules' => [$tree_rule('no tree', ['tree_data' => false, 'tree_branch_data' => []])]], true);
check([array_keys($result), column("SELECT tree_id FROM automation_tree_rules WHERE name = 'no tree'")], [['success'], ['0']], 'a rule without a tree');

// Several device rules in one file, each with threshold templates of its own.
sql("INSERT INTO data_template (id, hash, name) VALUES (5, ?, 'Data')", [md5('data template')]);
sql('INSERT INTO data_template_rrd (id, hash) VALUES (6, ?)', [md5('data source')]);

$thold  = static fn (string $name, string $template, string $source = 'data source') : array => [
	'host_template_id' => md5($template), 'thold_template_id' => md5($name),
	'thold_template'   => ['hash' => md5($name), 'name' => $name, 'data_template_hash' => md5('data template'), 'data_source_hash' => md5($source)]];
$device = static fn (string $template, array $rules) : array => $rules + [
	'hash'         => md5('device ' . $template), 'host_template' => md5($template), 'sysDescr' => $template, 'sequence' => 9,
	'device_rules' => [], 'graph_rules' => [], 'tree_rules' => [], 'thold_rules' => []];
$link   = static fn (string $name, int $type, string $rule) : array => ['hash' => md5('link ' . $name), 'rule_type' => $type, 'rule_id' => md5($rule), 'sequence' => 1, 'exit_rules' => '0'];

// the plugin tables appear below, so do not let db_table_exists() remember that they are missing
define('IN_PLUGIN_INSTALL', 1);
$result = \automation_template_import(['device' => [$device('switch', ['thold_rules' => [$thold('switch threshold', 'switch')]])]]);
check([cacti_sizeof($result['success']), cacti_sizeof($result['failure'])], [1, 1], 'threshold templates are reported when the plugin is missing');
sql('DELETE FROM automation_templates WHERE hash = ?', [md5('device switch')]);

$pdo->exec('CREATE TABLE plugin_thold_host_template (host_template_id INT, thold_template_id INT, PRIMARY KEY (host_template_id, thold_template_id))');
$pdo->exec('CREATE TABLE thold_template (id INT AUTO_INCREMENT PRIMARY KEY, hash VARCHAR(32), name VARCHAR(100), data_template_id INT, data_template_hash VARCHAR(32), data_source_id INT)');

$result = \automation_template_import(['device' => [
	$device('router', [
		'graph_rules'  => [$graph_rule('router graph')],
		'tree_rules'   => [$tree_rule('router tree')],
		'device_rules' => [$link('a', 1, 'router graph'), $link('b', 2, 'router tree'), ['rule_id' => false] + $link('c', 2, 'deleted')],
		'thold_rules'  => [$thold('router threshold', 'router')],
	]),
	$device('server', ['nonsense' => 1, 'tree_rules' => [$tree_rule('server tree')]]),
	$device('switch', ['device_rules' => [$link('d', 2, 'router tree')], 'thold_rules' => [$thold('switch threshold', 'switch')]]),
]], true);

check($orphans(), ['0', '0', '0', '0'], 'device rule import leaves no unattached rows');
check(column('SELECT CONCAT(t.sysDescr, r.rule_type) FROM automation_templates AS t INNER JOIN automation_templates_rules AS r ON r.template_id = t.id WHERE t.sysDescr <> "" ORDER BY t.id, r.rule_type'), ['router1', 'router2', 'switch2'], 'associated rules');
check(column('SELECT COUNT(*) FROM automation_templates WHERE hash = ?', [md5('device server')]), ['0'], 'the rejected device rule is not saved');
check(column('SELECT CONCAT(p.host_template_id, t.name, t.data_template_id, t.data_source_id) FROM plugin_thold_host_template AS p INNER JOIN thold_template AS t ON t.id = p.thold_template_id ORDER BY 1'),
	['1router threshold56', '2switch threshold56'], 'threshold templates of every device rule');
$messages = html_entity_decode(implode("\n", array_merge($result['success'], $result['failure'])), ENT_QUOTES);
check([str_contains($messages, "Automation Device Rule Item 'Router' Imported!"), str_contains($messages, "Automation Device Rule Item 'Switch' Imported!")], [true, true], 'associated rules are reported by Device Template');
check(cacti_sizeof($result['failure']), 1, 'the rejected device rule is reported');

// Everything a file names by hash has to be on this system.
foreach (['snmp_query_id', 'graph_type_id'] as $column) {
	$unknown = $graph_rule('unknown', [$column => md5('unknown')]);
	$refused('a Graph Rule with an unknown ' . $column, static fn () => \automation_graph_rule_import(['graph_rules' => [$graph_rule('known'), $unknown]]));
	$refused('a Device Rule with an unknown ' . $column, static fn () => \automation_template_import(['device' => [$device('router', ['graph_rules' => [$unknown]])]]));
}

// A Device Rule is saved with all of its rules, associations and threshold templates or not at all.
sql('DELETE FROM automation_templates WHERE hash IN (?, ?)', [md5('device router'), md5('device server')]);

foreach ([
	['tree_rules' => [$tree_rule('only tree rule', ['nonsense' => 1])], 'device_rules' => [$link('only', 2, 'only tree rule')]],
	['graph_rules' => [$graph_rule('new graph rule'), $graph_rule('refused graph rule', ['nonsense' => 1])], 'device_rules' => [$link('new', 1, 'new graph rule')]],
	['tree_rules' => [$tree_rule('new tree rule')], 'device_rules' => [$link('new', 2, 'new tree rule'), $link('gone', 2, 'gone')]],
	['tree_rules' => [$tree_rule('new tree rule')], 'device_rules' => [$link('type', 3, 'new tree rule')]],
	['thold_rules' => [$thold('new threshold', 'router'), $thold('no source', 'router', 'gone')]],
	['thold_rules' => [$thold('router threshold', 'gone')]],
] as $rules) {
	$refused('the Device Rule with ' . json_encode($rules), static fn () => \automation_template_import(['device' => [$device('router', $rules)]], true));
}

$result = \automation_template_import(['device' => [$device('router', ['thold_rules' => [$thold('no source', 'router', 'gone')]]), $device('server', [])]]);
check([cacti_sizeof($result['success']), cacti_sizeof($result['failure']), column('SELECT hash FROM automation_templates WHERE hash IN (?, ?)', [md5('device router'), md5('device server')])], [1, 1, [md5('device server')]], 'a refused Device Rule does not hold back the next one');

foreach ([['host_template', ['x']], ['hash', ['x']], ['sysName', ['x']], ['graph_rules', 'x'], ['graph_rules', [[]]], ['tree_rules', ['x']], ['tree_rules', [[]]],
	['device_rules', 'x'], ['device_rules', ['x']],
	['device_rules', [['rule_id' => ['x']] + $link('x', 1, 'x')]], ['thold_rules', 'x'], ['thold_rules', ['x']],
	['thold_rules', [['thold_template' => 'x'] + $thold('x', 'router')]], ['thold_rules', [['thold_template' => ['name' => ['x']]] + $thold('x', 'router')]],
	['thold_rules', [['thold_template_id' => ['x']] + $thold('x', 'router')]]] as [$column, $value]) {
	$refused('the Device Rule column ' . json_encode([$column, $value]), static fn () => \automation_template_import(['device' => [$device('router', [$column => $value])]], true));
}

// An association with a rule that was deleted is left out of the export, so the file can be imported again.
sql('INSERT INTO automation_templates (id, hash, host_template, sequence) VALUES (40, ?, 3, 9)', [md5('dangling')]);
sql("INSERT INTO automation_templates_rules (id, hash, template_id, rule_type, rule_id, sequence, exit_rules) VALUES (40, 'a', 40, 1, 999, 1, '0'), (41, 'b', 40, 2, 999, 1, '0'), (42, 'c', 40, 2, 3, 2, '0')");
$export = json_decode(json_encode(\automation_device_rule_export([40])), true);
check(array_column($export['device'][0]['device_rules'], 'rule_id'), [md5('tree3')], 'associations exported');
check(array_keys(\automation_template_import($export)), ['success'], 'the export of a Device Rule with a deleted rule is imported');

// An uploaded file that is not a JSON document is refused rather than raising an error.
foreach (['{"device": [' => false, '12' => false, '{"device": []}' => ['device' => []]] as $content => $expected) {
	$upload = tempnam(sys_get_temp_dir(), 'cacti-automation-upload-');
	file_put_contents($upload, $content);
	$_FILES['import_file'] = ['name' => 'rules.json', 'type' => 'application/json', 'tmp_name' => $upload, 'error' => 0, 'size' => strlen($content)];
	check(\automation_validate_upload(), $expected, 'upload of ' . $content);
	unlink($upload);
}

// Rule item patterns are entered without delimiters.
check([\automation_string_replace('^(\w+)/(\d+)$', '\1\n\2', 'Gi0/1'), \automation_string_replace('^(.*)\/(.*)$', '\2', 'a/b'), \automation_string_replace('^DEV', 'x', 'device')],
	[['Gi0', '1'], ['b'], ['xice']], 'replacement patterns');

// A supplied description names the device; the system name, host name and address follow in that order.
$found = [
	'host_template'       => 0, 'snmp_sysName' => 'system-name', 'hostname' => 'host-name', 'snmp_community' => '', 'snmp_version' => 0, 'snmp_username' => '', 'snmp_password' => '',
	'snmp_port'           => 161, 'snmp_timeout' => 500, 'snmp_auth_protocol' => '', 'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_engine_id' => '',
	'availability_method' => 0, 'poller_id' => 1, 'site_id' => 0, 'ping_method' => 1, 'ping_port' => 23, 'ping_timeout' => 400, 'ping_retries' => 1];

foreach ([
	'supplied-name' => ['description' => 'supplied-name'],
	'unnamed'       => ['description' => 'unnamed', 'snmp_sysName' => ''],
	'system-name'   => ['description' => ''],
	'system-two'    => ['snmp_sysName' => 'system-two'],
	'host-name'     => ['snmp_sysName' => ''],
	'192.0.2.99'    => ['snmp_sysName' => '', 'hostname' => ''],
] as $name => $values) {
	ob_start();
	$id = \automation_add_device($values + ['ip' => $name === '192.0.2.99' ? $name : 'ip-' . $name] + $found);
	ob_end_clean();
	check(column('SELECT description FROM host WHERE id = ?', [$id]), [$name], 'description ' . $name);
}

// More closing than opening brackets is an invalid filter, not a fatal error.
$close = ['operation' => AUTOMATION_OPER_RIGHT_BRACKET, 'field' => '', 'operator' => 0, 'pattern' => ''];
check(substr_count(\build_rule_item_filter([$close, $close, $close]), ')'), 3, 'unbalanced brackets');

// A plugin after automation still receives the graph data.
\set_config_option('automation_tree_enabled', '');
check(\automation_hook_graph_create_tree(['id' => 1]), ['id' => 1], 'hook data while tree automation is off');

// A site that is already on the tree is reported by its own id.
\set_config_option('log_verbosity', (string) POLLER_VERBOSITY_MEDIUM);
$site = \create_site_node(1, 0, ['tree_id' => 1, 'host_grouping_type' => 1]);
file_put_contents($log, '');
check(\create_site_node(1, 0, ['tree_id' => 1, 'host_grouping_type' => 1]), $site, 'existing site');
check(str_contains(file_get_contents($log), 'Site[1] Tree Item - Already Exists'), true, 'existing site logged');

// Previews: the ID column sorts, and a device on a disabled site shows as disabled.
$_SERVER['SCRIPT_NAME']  = $_SERVER['PHP_SELF'] = '/automation_tree_rules.php';
$_SERVER['REQUEST_URI']  = '/automation_tree_rules.php';

foreach (['sort_column' => 'id', 'sort_direction' => 'ASC', 'page' => 1, 'rows' => 30, 'filter' => '', 'id' => 3] as $name => $value) {
	$_REQUEST[$name] = $_GET[$name] = $value;
}
$_SESSION['valid_sort_columns'][(string) \get_current_page(false)] = ['id', 'description'];

$preview = static function (callable $display) : string {
	ob_start();
	$display();

	return (string) ob_get_clean();
};
$output = $preview(static fn () => \display_matching_hosts(['id' => 3], AUTOMATION_RULE_TYPE_TREE_MATCH, 'automation_tree_rules.php'));
preg_match_all('/>(device-[abc])</', $output, $matches);
check($matches[1], ['device-c', 'device-b', 'device-a'], 'devices sorted by ID');
$output = $preview(static fn () => \display_matching_trees(3, AUTOMATION_RULE_TYPE_TREE_ACTION, ['field' => 'h.description', 'search_pattern' => 'x', 'replace_pattern' => 'y'], 'automation_tree_rules.php'));
preg_match_all('/>(device-[abc])</', $output, $matches);
check([array_values(array_unique($matches[1])), substr_count($output, 'deviceDisabled')], [['device-c', 'device-b', 'device-a'], 1], 'tree preview keeps the ID sort and shows a device on a disabled site');

foreach (array_merge($tables, ['plugin_thold_host_template', 'thold_template']) as $table) {
	$pdo->exec('DROP TABLE IF EXISTS ' . $table);
}

unlink($log);

print 'PASS: automation rules (' . $GLOBALS['passed'] . " checks)\n";
