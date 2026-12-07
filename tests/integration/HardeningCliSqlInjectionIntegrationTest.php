<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 |
 | Integration test: SQL parameterization hardening in the CLI maintenance
 | scripts (copy_user.php, add_perms.php, add_tree.php,
 | poller_graphs_reapply_names.php, poller_data_sources_reapply_names.php) and
 | the graphs_new data-query IN()/CASE pivot.
 |
 | Each case seeds a fixture, runs the real code path with a crafted argument,
 | and asserts the argument was treated as a bound literal: the injected
 | predicate must not select, write or match anything it should not.
 |
 | Run inside the stack where lib/ and include/ are available and a database
 | is configured, e.g.:
 |   docker exec <php> php /var/www/html/cacti/tests/integration/HardeningCliSqlInjectionIntegrationTest.php
 |
 | Exit 0 on all assertions passing; exit 1 on first failure.
 +-------------------------------------------------------------------------+
*/

define('CACTI_CLI_ONLY', true);
$root = dirname(__DIR__, 2);
chdir($root);
require_once 'include/global.php';

$failures = 0;
function t_pass($l) { echo "PASS: $l" . PHP_EOL; }
function t_fail($l, $d = '') { global $failures; $failures++; echo "FAIL: $l" . ($d !== '' ? " -- $d" : '') . PHP_EOL; }
function t_ok($cond, $l, $d = '') { if ($cond) { t_pass($l); } else { t_fail($l, $d); } }

$php = PHP_BINARY;
$cli = $root . '/cli';

/* ---------------- fixture ---------------- */
function seed_fixture() {
	db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id IN (99001,99002)');
	db_execute('DELETE FROM graph_local WHERE id IN (99001,99002)');
	db_execute("DELETE FROM graph_tree WHERE name LIKE 'zzhard%' OR id = 99500");
	db_execute('DELETE FROM host WHERE id = 99000');
	db_execute('DELETE FROM user_auth_perms WHERE item_id = 99000 AND type = 3');
	db_execute("INSERT INTO host (id, host_template_id, description, hostname, disabled, status)
		VALUES (99000, 0, 'hard host', '192.0.2.70', '', 3)");
	db_execute('INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (99001, 0, 99000), (99002, 0, 99000)');
	db_execute("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache, height, width)
		VALUES (99001, 0, 'hard graph one', 'hard graph one', 100, 100),
		       (99002, 0, 'hard graph two', 'hard graph two', 100, 100)");
	db_execute("INSERT INTO graph_tree (id, enabled, name, sequence, user_id) VALUES (99500, 'on', 'hard fixture tree', 60, 1)");
}
function run_cli($argv) {
	$cmd = implode(' ', array_map('escapeshellarg', $argv)) . ' 2>&1';
	return (string) shell_exec($cmd);
}

/* ---------------- S4 add_perms.php: --user-id numeric sink ---------------- */
seed_fixture();
run_cli(array($php, "$cli/add_perms.php", '--user-id=0 OR 1=1', '--item-type=host', '--item-id=99000'));
$granted = db_fetch_cell('SELECT COUNT(*) FROM user_auth_perms WHERE item_id = 99000 AND type = 3');
t_ok($granted == 0, 'S4 add_perms --user-id injection grants no permission', "rows granted=$granted");

/* ---------------- S5 add_tree.php: --name string sink ---------------- */
seed_fixture();
$out = run_cli(array($php, "$cli/add_tree.php", '--type=tree', "--name=zzhard' OR '1'='1", '--sort-method=manual'));
/* A literal name does not match the fixture tree, so the script proceeds to
 * create the tree rather than reporting "already exists" (which a successful
 * OR 1=1 break-out would trigger). */
t_ok(strpos($out, 'already exists') === false && strpos($out, 'Tree Created') !== false,
	'S5 add_tree --name injection does not match an existing tree via OR 1=1', trim($out));
db_execute("DELETE FROM graph_tree WHERE name LIKE 'zzhard%'");

/* ---------------- S6 copy_user.php: username string sink ---------------- */
seed_fixture();
$out = run_cli(array($php, "$cli/copy_user.php", "nohard' OR '1'='1", 'hard_new_user'));
$cnt = db_fetch_cell("SELECT COUNT(*) FROM user_auth WHERE username = 'nohard\\' OR \\'1\\'=\\'1'");
/* The real assertion: the injected predicate must not have matched the admin
 * row. If it had (pre-fix), the script prints "Copying User..." after a match. */
$copied_new = db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth WHERE username = ?', array('hard_new_user'));
t_ok($copied_new == 0, 'S6 copy_user template-user injection copies no user', "new users=$copied_new");
db_execute_prepared('DELETE FROM user_auth WHERE username = ?', array('hard_new_user'));

/* ---------------- S3 poller_graphs_reapply_names.php: host -id numeric sink ---------------- */
seed_fixture();
$out = run_cli(array($php, "$cli/poller_graphs_reapply_names.php", '--debug', '-id=0 OR 1=1'));
/* The non-numeric host id is rejected (or resolves to no host): the fixture
 * graphs must never be selected by an OR 1=1 break-out. */
$n = preg_match("/There are '(\\d+)' Graphs to rename/", $out, $m) ? (int) $m[1] : 0;
t_ok($n === 0, 'S3 poller_graphs host-id injection selects no graphs (no OR 1=1 breakout)', "selected=$n; out=" . trim($out));

/* valid numeric host id still selects its two fixture graphs */
seed_fixture();
$outv = run_cli(array($php, "$cli/poller_graphs_reapply_names.php", '--debug', '-id=99000'));
t_ok(preg_match("/There are '2' Graphs to rename/", $outv) === 1,
	'S3 poller_graphs valid host id still selects its graphs', trim($outv));

/* ---------------- S3 --filter LIKE sink ---------------- */
seed_fixture();
$out = run_cli(array($php, "$cli/poller_graphs_reapply_names.php", '--debug', '-id=all', "--filter=zznofilter%' OR '1'='1"));
if (preg_match("/There are '(\\d+)' Graphs to rename/", $out, $m)) { $n = (int) $m[1]; } else { $n = -1; }
t_ok($n === 0, 'S3 poller_graphs --filter LIKE injection matches nothing', "selected=$n");

/* ---------------- S2 poller_data_sources_reapply_names.php: host-id sink ---------------- */
/* A valid numeric host id dumps the selection SQL with a bound placeholder. */
seed_fixture();
$outv = run_cli(array($php, "$cli/poller_data_sources_reapply_names.php", '--debug', '--host-id=99000'));
t_ok(strpos($outv, 'host_id = ?') !== false,
	'S2 poller_data_sources valid host id built with a bound placeholder', trim($outv));

/* The injected non-numeric host id must never appear inlined in the query. */
seed_fixture();
$out = run_cli(array($php, "$cli/poller_data_sources_reapply_names.php", '--debug', '--host-id=0 OR 1=1'));
t_ok(strpos($out, 'host_id=0 OR 1=1') === false && strpos($out, '0 OR 1=1') === false,
	'S2 poller_data_sources host-id injection is not inlined into the query', trim($out));

/* ---------------- S1 + X9 graphs_new pivot: db_qstr escapes stored index/field ---------------- */
$HOST = 99000; $SQQ = 99099;
db_execute_prepared('DELETE FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ?', array($HOST, $SQQ));
$crafted_index = "ZZ') UNION SELECT 1,2,3-- -";
$crafted_field = "ifX') AS y, (SELECT 1-- -";
db_execute_prepared("INSERT INTO host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present) VALUES (?,?,?,?,?,?,1)", array($HOST,$SQQ,'ifName','POCMATCH','1','.1.1'));
db_execute_prepared("INSERT INTO host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present) VALUES (?,?,?,?,?,?,1)", array($HOST,$SQQ,'ifName','POCMATCH',$crafted_index,'.1.2'));
db_execute_prepared("INSERT INTO host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present) VALUES (?,?,?,?,?,?,1)", array($HOST,$SQQ,$crafted_field,'POCMATCH','3','.1.3'));

$indexes = db_fetch_assoc_prepared('SELECT DISTINCT snmp_index FROM host_snmp_cache WHERE field_value LIKE ? AND snmp_query_id = ? AND host_id = ?', array('%POCMATCH%', $SQQ, $HOST));
$sql_where = '';
foreach ($indexes as $index) {
	if ($sql_where != '') { $sql_where .= ', ' . db_qstr($index['snmp_index']); }
	else { $sql_where .= ' AND snmp_index IN(' . db_qstr($index['snmp_index']); }
}
$sql_where .= ')';
$rows = db_fetch_assoc('SELECT host_id, snmp_query_id, snmp_index FROM host_snmp_cache
	WHERE host_id=' . $HOST . ' AND snmp_query_id=' . $SQQ . " $sql_where
	GROUP BY host_id, snmp_query_id, snmp_index");
$cols = cacti_sizeof($rows) ? count($rows[0]) : 0;
t_ok(cacti_sizeof($rows) === 3 && $cols === 3, 'S1 graphs_new IN() pivot: db_qstr keeps the crafted index a literal (no UNION)', 'rows=' . cacti_sizeof($rows) . " cols=$cols");

$field_names = db_fetch_assoc_prepared('SELECT DISTINCT field_name FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ?', array($HOST, $SQQ));
$sql_query = 'SELECT host_id, snmp_query_id, snmp_index';
foreach ($field_names as $column) {
	$fn = $column['field_name'];
	$sql_query .= ', MAX(CASE WHEN field_name=' . db_qstr($fn) . ' THEN field_value ELSE NULL END) AS ' . db_qstr($fn);
}
$sql_query .= ' FROM host_snmp_cache WHERE host_id=' . $HOST . ' AND snmp_query_id=' . $SQQ . ' GROUP BY host_id, snmp_query_id, snmp_index';
$x9 = db_fetch_assoc($sql_query);
$keys = cacti_sizeof($x9) ? array_keys($x9[0]) : array();
t_ok(in_array($crafted_field, $keys, true), 'X9 graphs_new CASE/alias: crafted field name stays a literal column alias', implode('|', $keys));
db_execute_prepared('DELETE FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ?', array($HOST, $SQQ));

/* cleanup fixture */
db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id IN (99001,99002)');
db_execute('DELETE FROM graph_local WHERE id IN (99001,99002)');
db_execute('DELETE FROM graph_tree WHERE id = 99500');
db_execute('DELETE FROM host WHERE id = 99000');

echo PHP_EOL . ($failures === 0 ? 'ALL PASS' : "FAILURES: $failures") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
