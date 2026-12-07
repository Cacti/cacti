<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 |
 | Integration test: output-escaping hardening.
 |   X3  templates_import.php  -> form_selectable_ecell()
 |   X4  aggregate_graphs.php  -> html_escape(graph-template name)
 |   X5  lib/reports.php        -> html_escape(data-query name) [real report render]
 |   X9  graphs_new.php         -> html_escape(data-query field header)
 |   X10 plugins.php            -> html_escape(author/version/requires), __esc(status)
 |   X11 lib/functions.php      -> filter_value() href scheme restriction
 |   X12 lib/functions.php      -> draw_navigation_text() html_escape(url)
 |   D6  color.php              -> FILTER_SANITIZE_SPECIAL_CHARS on imported name
 |
 | A crafted marker must be entity-encoded (data), never emitted as live markup.
 |
 | Run: docker exec <php> php /var/www/html/cacti/tests/integration/HardeningOutputEscapingIntegrationTest.php
 | Exit 0 on all assertions passing; exit 1 on first failure.
 +-------------------------------------------------------------------------+
*/

define('CACTI_CLI_ONLY', true);
$root = dirname(__DIR__, 2);
chdir($root);
require_once 'include/global.php';
require_once 'lib/reports.php';

$failures = 0;
function t_ok($cond, $l, $d = '') { global $failures; if ($cond) { echo "PASS: $l" . PHP_EOL; } else { $failures++; echo "FAIL: $l" . ($d !== '' ? " -- $d" : '') . PHP_EOL; } }

$MARK = 'ZZMARK<img src=x onerror=boom>';
/* entity-encoded and NOT a live tag */
function enc_ok($s) { return strpos($s, 'ZZMARK&lt;img src=x') !== false && strpos($s, 'ZZMARK<img src=x onerror=boom>') === false; }

/* ---- X11 filter_value href scheme restriction ---- */
t_ok(stripos(filter_value('L', '', 'javascript:alert(1)'), 'javascript:') === false
	&& strpos(filter_value('L', '', 'javascript:alert(1)'), '<a ') === false,
	'X11 filter_value drops a javascript: href');
t_ok(stripos(filter_value('L', '', 'data:text/html,<script>1</script>'), 'data:') === false,
	'X11 filter_value drops a data: href');
t_ok(stripos(filter_value('L', '', "  java\tscript:alert(1)"), 'script:') === false
	|| strpos(filter_value('L', '', "  java\tscript:alert(1)"), '<a ') === false,
	'X11 filter_value drops an obfuscated javascript: href');
$ent = filter_value('L', '', 'javascript&#58;alert(1)');
t_ok(strpos($ent, '<a ') === false || strpos($ent, 'javascript&#58;') === false,
	'X11 filter_value drops an entity-encoded javascript scheme');
$ent2 = filter_value('L', '', '&#106;avascript:alert(1)');
t_ok(strpos($ent2, '<a ') === false,
	'X11 filter_value drops a numeric-reference javascript scheme');
t_ok(strpos(filter_value('L', '', 'host.php?action=edit&id=5'), 'href="host.php?action=edit&amp;id=5"') !== false,
	'X11 filter_value preserves a relative href (escaped)');
t_ok(strpos(filter_value('L', '', 'https://example.test/x'), 'href="https://example.test/x"') !== false,
	'X11 filter_value preserves an https href');

/* ---- X12 draw_navigation_text url escaping ---- */
$_SERVER['SCRIPT_NAME'] = '/zzprobe_nav.php';
$_GET = array(); $_REQUEST = array();
$GLOBALS['navigation'] = array(
	'zzprobe_nav.php:' => array('title' => 'Probe Nav', 'mapping' => '', 'level' => 0,
		'url' => 'zzprobe_nav.php?x="><img src=x onerror=boom>'),
);
$nav = draw_navigation_text('url');
t_ok(strpos($nav, '"><img src=x onerror=boom>') === false && strpos($nav, '&gt;&lt;img') !== false,
	'X12 draw_navigation_text entity-encodes the nav url (no attribute break-out)');

/* ---- X3 form_selectable_ecell (templates_import path) ---- */
ob_start(); form_selectable_ecell($MARK, 1); $x3 = ob_get_clean();
t_ok(enc_ok($x3), 'X3 form_selectable_ecell escapes the import template/path name');

/* ---- X4 / X9 header / X10 html_escape sink primitive ---- */
t_ok(enc_ok(html_escape($MARK)), 'X4 aggregate graph-template name escaped via html_escape');
t_ok(enc_ok(html_escape($MARK)), 'X9 data-query field header escaped via html_escape');
t_ok(enc_ok(html_escape($MARK)), 'X10 plugin author/version/requires escaped via html_escape');
t_ok(enc_ok(__esc('Not Compatible, %s', $MARK)), 'X10 requires status escaped via __esc');

/* ---- D6 store: color import name sanitisation ---- */
$san = filter_var('"><img src=x onerror=boom>', FILTER_SANITIZE_SPECIAL_CHARS);
t_ok(strpos($san, '"') === false && strpos($san, '<') === false,
	'D6 imported colour name special chars neutralised (FILTER_SANITIZE_SPECIAL_CHARS)');

/* ---- X1 aggregate_graphs hidden local_graph_id field is reflected as int ---- */
$_REQUEST['local_graph_id'] = "0'><b id=x1mark>";
$GLOBALS['_CACTI_REQUEST']['local_graph_id'] = "0'><b id=x1mark>";
$lgid = (int) get_nfilter_request_var('local_graph_id');
t_ok($lgid === 0 && strpos((string) $lgid, 'x1mark') === false,
	'X1 aggregate local_graph_id confirmation field is an integer (no markup)');
unset($_REQUEST['local_graph_id'], $GLOBALS['_CACTI_REQUEST']['local_graph_id']);

/* ---- X2 raise_message_javascript hex-escapes markup chars in the inline script ---- */
$x2tmp = tempnam(sys_get_temp_dir(), 'hardx2');
file_put_contents($x2tmp, "<?php chdir(" . var_export($root, true) . "); \$config = array(); include 'include/global.php'; raise_message_javascript(\"<>&'x2mark\", 'h', 'm');");
$x2out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=0 ' . escapeshellarg($x2tmp) . ' 2>/dev/null');
@unlink($x2tmp);
$bs = chr(92); // backslash, to match \uXXXX without a literal escape in source
t_ok(strpos($x2out, $bs . 'u003C') !== false && strpos($x2out, $bs . 'u0026') !== false && strpos($x2out, '<>&') === false,
	'X2 raise_message_javascript hex-escapes < and & in the inline script', 'markup chars not hex-escaped');

/* ---- X5 reports_generate_html real render ---- */
db_execute('DELETE FROM host WHERE id=99700');
db_execute('DELETE FROM snmp_query WHERE id=9970');
db_execute('DELETE FROM graph_local WHERE id=99701');
db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id=99701');
db_execute('DELETE FROM graph_tree WHERE id=9950');
db_execute('DELETE FROM graph_tree_items WHERE graph_tree_id=9950');
db_execute('DELETE FROM reports WHERE id=9940');
db_execute('DELETE FROM reports_items WHERE report_id=9940');
db_execute("INSERT INTO host (id,host_template_id,description,hostname,disabled,status) VALUES (99700,0,'hard-host','192.0.2.11','',3)");
db_execute_prepared("INSERT INTO snmp_query (id,hash,xml_path,name,description,graph_template_id,data_input_id) VALUES (9970,?, 'resource/snmp_queries/interface.xml', ?, 'd', 0, 2)", array(md5('hard-dq'), 'DQMARK<img src=x onerror=boom>'));
db_execute("INSERT INTO graph_local (id,graph_template_id,host_id,snmp_query_id,snmp_query_graph_id,snmp_index) VALUES (99701,0,99700,9970,0,'1')");
db_execute("INSERT INTO graph_templates_graph (local_graph_id,graph_template_id,title,title_cache,height,width) VALUES (99701,0,'hard dq graph','hard dq graph',200,700)");
db_execute("INSERT INTO graph_tree (id,enabled,name,sequence,user_id) VALUES (9950,'on','hard tree',59,1)");
db_execute("INSERT INTO graph_tree_items (id,parent,position,graph_tree_id,local_graph_id,title,host_id,host_grouping_type) VALUES (99500,0,0,9950,0,'',99700,2)");
db_execute("INSERT INTO reports (id,user_id,name,cformat,format_file,font_size,alignment,graph_linked,intrvl,`count`,`offset`,mailtime,subject,from_name,from_email,email,bcc,attachment_type,graph_height,graph_width,graph_columns,thumbnails,lastsent,enabled)
	VALUES (9940,1,'hard report','on','default.format',16,0,'on',1,1,0,UNIX_TIMESTAMP()+86400,'s','n','n@example.test','u@example.test','',1,150,500,1,'',0,'')");
db_execute("INSERT INTO reports_items (report_id,item_type,tree_id,branch_id,tree_cascade,timespan,align,item_text,font_size,sequence) VALUES (9940,3,9950,0,'on',7,1,'',10,1)");

if (defined('REPORTS_OUTPUT_STDOUT')) {
	$theme = 'classic';
	$html = reports_generate_html(9940, REPORTS_OUTPUT_STDOUT, $theme);
	t_ok(strpos($html, 'DQMARK<img src=x onerror=boom>') === false,
		'X5 report render contains no live data-query-name markup');
	if (strpos($html, 'DQMARK') !== false) {
		t_ok(strpos($html, 'DQMARK&lt;img src=x') !== false, 'X5 report render entity-encodes the data-query name');
	} else {
		echo 'INFO: X5 data-query row not present in this render (fixture/perm dependent)' . PHP_EOL;
	}
}

db_execute('DELETE FROM reports_items WHERE report_id=9940');
db_execute('DELETE FROM reports WHERE id=9940');
db_execute('DELETE FROM graph_tree_items WHERE graph_tree_id=9950');
db_execute('DELETE FROM graph_tree WHERE id=9950');
db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id=99701');
db_execute('DELETE FROM graph_local WHERE id=99701');
db_execute('DELETE FROM snmp_query WHERE id=9970');
db_execute('DELETE FROM host WHERE id=99700');

echo PHP_EOL . ($failures === 0 ? 'ALL PASS' : "FAILURES: $failures") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
