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

/* The fixtures use explicit high ids, which move AUTO_INCREMENT counters.
 * Snapshot them now and put back any that changed once cleanup is done, so
 * the database is left as it was found. */
function ai_snapshot() {
	$rows = db_fetch_assoc('SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE() AND AUTO_INCREMENT IS NOT NULL');
	return array_column($rows, 'AUTO_INCREMENT', 'TABLE_NAME');
}
function ai_restore($before) {
	foreach (ai_snapshot() as $table => $value) {
		if (isset($before[$table]) && $before[$table] != $value) {
			db_execute('ALTER TABLE `' . $table . '` AUTO_INCREMENT = ' . (int) $before[$table]);
		}
	}
}
$ai_before = ai_snapshot();

$php = PHP_BINARY;
$cli = $root . '/cli';

/* ---------------- fixture ----------------
 * Every explicit id fits its column on an upgraded schema: graph_tree.id is
 * smallint unsigned there (max 65535), host/snmp_query ids are mediumint. */
function seed_fixture() {
	db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id IN (99001,99002)');
	db_execute('DELETE FROM graph_local WHERE id IN (99001,99002)');
	db_execute("DELETE FROM graph_tree WHERE name LIKE 'zzhard%' OR id = 65000");
	db_execute('DELETE FROM host WHERE id = 99000');
	db_execute('DELETE FROM user_auth_perms WHERE item_id = 99000 AND type = 3');
	db_execute("INSERT INTO host (id, host_template_id, description, hostname, disabled, status)
		VALUES (99000, 0, 'hard host', '192.0.2.70', '', 3)");
	db_execute('INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (99001, 0, 99000), (99002, 0, 99000)');
	db_execute("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache, height, width)
		VALUES (99001, 0, 'hard graph one', 'hard graph one', 100, 100),
		       (99002, 0, 'hard graph two', 'hard graph two', 100, 100)");
	db_execute("INSERT INTO graph_tree (id, enabled, name, sequence, user_id) VALUES (65000, 'on', 'hard fixture tree', 60, 1)");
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
$tree_name = "zzhard' OR '1'='1";
$out = run_cli(array($php, "$cli/add_tree.php", '--type=tree', "--name=$tree_name", '--sort-method=manual'));
/* A literal name does not match the fixture tree, so the script creates a
 * tree with exactly that name rather than reporting "already exists" (which a
 * successful OR 1=1 break-out would trigger). */
$created = db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_tree WHERE name = ?', array($tree_name));
t_ok(strpos($out, 'already exists') === false && $created == 1,
	'S5 add_tree --name injection does not match an existing tree via OR 1=1', "trees named literally=$created; " . trim($out));
db_execute("DELETE FROM graph_tree WHERE name LIKE 'zzhard%'");

/* ---------------- S6 copy_user.php: username string sink ---------------- */
seed_fixture();
$out = run_cli(array($php, "$cli/copy_user.php", "nohard' OR '1'='1", 'hard_new_user'));
$copied_new = db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth WHERE username = ?', array('hard_new_user'));
t_ok($copied_new == 0, 'S6 copy_user template-user injection copies no user', "new users=$copied_new");

/* user_copy() is parameterised, so no user is copied either way, and the
 * script's own existence check cannot tell a match from a miss (an empty row
 * array still passes its isset() test), so the OR '1'='1' case above prints
 * the same output pre- and post-fix. What does differ is whether the argument
 * reaches the SQL text: a quote break-out followed by a marker token is a
 * syntax error that Cacti logs pre-fix, and a harmless literal post-fix. */
$cacti_log = read_config_option('path_cactilog');
if ($cacti_log == '') {
	$cacti_log = $root . '/log/cacti.log';
}
clearstatcache();
$log_offset = is_file($cacti_log) ? filesize($cacti_log) : 0;
/* Prove the log is being written before trusting an absence in it: with
 * file logging off or the file unwritable, no error could ever appear and the
 * check below would pass for the wrong reason. */
$probe = 'zzs6probe-' . bin2hex(random_bytes(6));
cacti_log('HARDENING TEST: ' . $probe, false, 'CMDPHP');
$out = run_cli(array($php, "$cli/copy_user.php", "nohard' zzs6mark", 'hard_new_user'));
clearstatcache();
$log_tail = is_file($cacti_log) ? (string) file_get_contents($cacti_log, false, null, $log_offset) : '';
if (strpos($log_tail, $probe) === false) {
	t_fail('S6 copy_user quote break-out check needs a writable cacti.log',
		"probe not found in $cacti_log (log_destination=" . read_config_option('log_destination') . ')');
} else {
	t_ok(strpos($log_tail, 'zzs6mark') === false,
		'S6 copy_user template-user quote break-out never reaches the SQL text', trim($log_tail));
}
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

/* The injected non-numeric host id must select nothing. Seed one data source
 * on a separate host so an OR 1=1 break-out has rows to select on any install
 * (host 99000 stays without data sources for the placeholder check above).
 * The script prints its SQL only when nothing matches, so assert on the
 * selection count it reports, not on the SQL text. */
seed_fixture();
db_execute('DELETE FROM data_template_data WHERE local_data_id = 99011');
db_execute('DELETE FROM data_local WHERE id = 99011');
db_execute('INSERT INTO data_local (id, data_template_id, host_id) VALUES (99011, 0, 99010)');
db_execute("INSERT INTO data_template_data (local_data_id, data_template_id, name, name_cache) VALUES (99011, 0, 'hard ds', 'hard ds')");
/* Control: the seeded host's own id selects exactly its one data source, so a
 * script that dies before reporting cannot pass the zero-count check below. */
$outv = run_cli(array($php, "$cli/poller_data_sources_reapply_names.php", '--debug', '--host-id=99010'));
t_ok(strpos($outv, "There are '1' Data Sources to rename") !== false,
	'S2 poller_data_sources valid host id selects only its own data source', trim($outv));
$out = run_cli(array($php, "$cli/poller_data_sources_reapply_names.php", '--debug', '--host-id=0 OR 1=1'));
$n = preg_match("/There are '(\\d+)' Data Sources to rename/", $out, $m) ? (int) $m[1] : 0;
t_ok($n === 0 && strpos($out, '0 OR 1=1') === false,
	'S2 poller_data_sources host-id injection selects no data sources (no OR 1=1 breakout)', "selected=$n");
db_execute('DELETE FROM data_template_data WHERE local_data_id = 99011');
db_execute('DELETE FROM data_local WHERE id = 99011');

/* ---------------- S1 + X9: the REAL graphs_new.php data-query pivot ----------------
 * Seed a device + data query + crafted host_snmp_cache rows, render graphs_new.php
 * as an authenticated admin with Cacti's own SQL logging on, and assert on the
 * snmp_index IN()/CASE statement the page actually built and executed. */
$HOST = 99090; $SQQ = 99099;   // dedicated ids; not the stock host 1 and not the S2-S6 fixture host 99000
db_execute_prepared('DELETE FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ?', array($HOST, $SQQ));
db_execute_prepared('DELETE FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ?', array($HOST, $SQQ));
db_execute_prepared('DELETE FROM snmp_query WHERE id = ?', array($SQQ));
db_execute_prepared('DELETE FROM host WHERE id = ?', array($HOST));
db_execute_prepared("INSERT INTO host (id, host_template_id, description, hostname, snmp_version, availability_method, disabled, status) VALUES (?, 0, 'POC Device', '127.0.0.1', 1, 0, '', 3)", array($HOST));
db_execute_prepared("INSERT INTO snmp_query (id, hash, xml_path, name, description, graph_template_id, data_input_id) VALUES (?, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', ?, 'Get SNMP Interfaces', 'poc', 0, 0)", array($SQQ, $root . '/resource/snmp_queries/interface.xml'));
db_execute_prepared("INSERT INTO host_snmp_query (host_id, snmp_query_id, sort_field, title_format, reindex_method) VALUES (?, ?, 'ifName', '|chosen_order_field|', 0)", array($HOST, $SQQ));
$crafted_index = "ZQZ') OR snmp_index=snmp_index-- -"; // breaks the IN() list out to an always-true OR
$crafted_field = "fx') OR '1'='1";                    // breaks the CASE/alias comparison out
foreach (array(
	array('ifName', 'POCMATCH', $crafted_index, '.1.1'),
	array('ifDescr', 'POCMATCH', $crafted_index, '.1.2'),
	array($crafted_field, 'POCMATCH', '777', '.3.1'),
) as $r) {
	db_execute_prepared('INSERT INTO host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present) VALUES (?,?,?,?,?,?,1)',
		array($HOST, $SQQ, $r[0], $r[1], $r[2], $r[3]));
}

/* Render the real page in an isolated subprocess (keeps the page include out of
 * this test's process) and read back the pivot statement it logged. */
$render = tempnam(sys_get_temp_dir(), 'hards1');
file_put_contents($render,
	"<?php error_reporting(E_ERROR); chdir(" . var_export($root, true) . ");\n" .
	"\$config = array();\n" .
	"\$_GET = array('host_id'=>'99090','graph_type'=>'99099','filter'=>'POCMATCH','action'=>'','rfilter'=>'');\n" .
	"\$_REQUEST = \$_GET;\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/graphs_new.php'; \$_SERVER['REQUEST_URI']='/graphs_new.php?host_id=99090'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$log = sys_get_temp_dir().'/cacti-sql.log'; @unlink(\$log);\n" .
	"include('./include/global.php'); \$_SESSION['sess_user_id']=1; \$config['DEBUG_SQL_CMD']=true;\n" .
	"ob_start(); include('./graphs_new.php'); ob_end_clean();\n" .
	"\$sql=@file_get_contents(\$log); foreach(explode(\"\\n\",\$sql) as \$l){ if(stripos(\$l,'snmp_index IN(')!==false){ echo \$l; break; } }\n"
);
$pivot = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=0 ' . escapeshellarg($render) . ' 2>/dev/null');
@unlink($render);
@unlink(sys_get_temp_dir() . '/cacti-sql.log');

$idx_escaped  = (strpos($pivot, "ZQZ\\') OR") !== false);
$idx_breakout = (strpos($pivot, "IN('ZQZ') OR") !== false);
$fn_escaped   = (strpos($pivot, "fx\\') OR") !== false);
$fn_breakout  = (strpos($pivot, "field_name='fx') OR '1'='1'") !== false);
t_ok($pivot !== '' && $idx_escaped && !$idx_breakout,
	'S1 graphs_new IN() pivot: the real page escapes the crafted snmp_index', trim($pivot));
t_ok($pivot !== '' && $fn_escaped && !$fn_breakout,
	'X9 graphs_new CASE/alias: the real page escapes the crafted field name', trim($pivot));

db_execute_prepared('DELETE FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ?', array($HOST, $SQQ));
db_execute_prepared('DELETE FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ?', array($HOST, $SQQ));
db_execute_prepared('DELETE FROM snmp_query WHERE id = ?', array($SQQ));
db_execute_prepared('DELETE FROM host WHERE id = ?', array($HOST));

/* cleanup fixture */
db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id IN (99001,99002)');
db_execute('DELETE FROM graph_local WHERE id IN (99001,99002)');
db_execute('DELETE FROM graph_tree WHERE id = 65000');
db_execute('DELETE FROM host WHERE id = 99000');

ai_restore($ai_before);

echo PHP_EOL . ($failures === 0 ? 'ALL PASS' : "FAILURES: $failures") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
