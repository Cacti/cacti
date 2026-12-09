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

$MARK = 'ZZMARK<img src=x onerror=boom>';
/* entity-encoded and NOT a live tag */
function enc_ok($s) { return strpos($s, 'ZZMARK&lt;img src=x') !== false && strpos($s, 'ZZMARK<img src=x onerror=boom>') === false; }

/* Render a real Cacti page/sink in an isolated subprocess (keeps the page
 * include out of this test's process) and return its stdout. */
function render_sub($code) {
	$f = tempnam(sys_get_temp_dir(), 'hardr');
	file_put_contents($f, "<?php error_reporting(E_ERROR);\n" . $code);
	$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=0 -d display_errors=0 ' . escapeshellarg($f) . ' 2>/dev/null');
	@unlink($f);
	return $out;
}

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
$_SERVER['REQUEST_URI'] = '/zzprobe_nav.php';
$_GET = array(); $_REQUEST = array();
$GLOBALS['navigation'] = array(
	'zzprobe_nav.php:' => array('title' => 'Probe Nav', 'mapping' => '', 'level' => 0,
		'url' => 'zzprobe_nav.php?x="><img src=x onerror=boom>'),
);
$nav = draw_navigation_text('url');
t_ok(strpos($nav, '"><img src=x onerror=boom>') === false && strpos($nav, '&gt;&lt;img') !== false,
	'X12 draw_navigation_text entity-encodes the nav url (no attribute break-out)');

/* X9 (the data-query field name/header) is driven against the real graphs_new
 * page in HardeningCliSqlInjectionIntegrationTest. */

/* ---- X3: the REAL templates_import.php preview rows (display_template_data) ---- */
$x3 = render_sub(
	"chdir(" . var_export($root, true) . "); \$config=array();\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/templates_import.php'; \$_SERVER['REQUEST_URI']='/templates_import.php'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$_GET=array('action'=>''); \$_REQUEST=\$_GET;\n" .
	"include('./include/global.php'); \$_SESSION['sess_user_id']=1;\n" .
	"ob_start(); include('./templates_import.php'); ob_end_clean();\n" .
	"\$t=array('files'=>array('RESFILE<img src=x onerror=x3mark>'=>'notfound'), 'h1'=>array('status'=>'new','type'=>1,'type_name'=>'TY<img src=x onerror=x3mark>','name'=>'NM<img src=x onerror=x3mark>'));\n" .
	"ob_start(); display_template_data(\$t); echo ob_get_clean();\n"
);
t_ok($x3 !== '' && strpos($x3, '<img src=x onerror=x3mark>') === false && strpos($x3, '&lt;img src=x onerror=x3mark') !== false,
	'X3 templates_import preview rows escape the template/path names (encoded, no live markup)', 'live or missing marker');

/* ---- X4: the REAL aggregate_graphs form_actions migrate confirmation ---- */
db_execute('DELETE FROM graph_templates WHERE id=94500');
db_execute('DELETE FROM graph_templates_graph WHERE graph_template_id=94500 OR local_graph_id=94600');
db_execute('DELETE FROM graph_templates_item WHERE graph_template_id=94500 OR local_graph_id=94600');
db_execute('DELETE FROM graph_local WHERE id=94600');
db_execute('DELETE FROM aggregate_graphs WHERE local_graph_id=94600');
db_execute("INSERT INTO graph_templates (id,hash,name,multiple,test_source) VALUES (94500,MD5('x4gt'),'GT<img src=x onerror=x4mark>','','')");
db_execute("INSERT INTO graph_templates_graph (local_graph_id,graph_template_id,title,title_cache,height,width) VALUES (0,94500,'x4','x4',200,700)");
db_execute("INSERT INTO graph_templates_item (hash,local_graph_id,graph_template_id,task_item_id,graph_type_id,sequence) VALUES (MD5('x4gti'),0,94500,949999,4,1)");
db_execute("INSERT INTO graph_local (id,graph_template_id,host_id) VALUES (94600,0,0)");
db_execute("INSERT INTO graph_templates_graph (local_graph_id,graph_template_id,title,title_cache,height,width) VALUES (94600,0,'x4 legacy','x4 legacy',200,700)");
db_execute("INSERT INTO graph_templates_item (hash,local_graph_id,graph_template_id,task_item_id,graph_type_id,sequence) VALUES ('',94600,0,949999,4,1)");
db_execute("INSERT INTO aggregate_graphs (aggregate_template_id,template_propogation,local_graph_id,title_format,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) VALUES (0,'',94600,'x4 legacy',94500,'',4,0,0,'',0,1)");
$x4 = render_sub(
	"chdir(" . var_export($root, true) . "); \$config=array();\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/aggregate_graphs.php'; \$_SERVER['REQUEST_URI']='/aggregate_graphs.php'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$_GET=array(); \$_REQUEST=array();\n" .
	"include('./include/global.php'); \$_SESSION['sess_user_id']=1;\n" .
	"\$tok=function_exists('csrf_get_tokens')?csrf_get_tokens():'';\n" .
	"\$_POST=array('action'=>'actions','drp_action'=>'2','chk_94600'=>'on','local_graph_id'=>'0','__csrf_magic'=>\$tok);\n" .
	"\$_GET=array(); \$_REQUEST=\$_POST; \$_SERVER['REQUEST_METHOD']='POST';\n" .
	"ob_start(); include('./aggregate_graphs.php'); echo ob_get_clean();\n"
);
t_ok($x4 !== '' && strpos($x4, 'GT<img src=x onerror=x4mark>') === false && strpos($x4, 'GT&lt;img src=x onerror=x4mark') !== false,
	'X4 aggregate migrate confirmation escapes the graph template name (encoded, no live markup)', 'live or missing marker');
db_execute('DELETE FROM aggregate_graphs WHERE local_graph_id=94600');
db_execute('DELETE FROM graph_templates_item WHERE graph_template_id=94500 OR local_graph_id=94600');
db_execute('DELETE FROM graph_templates_graph WHERE graph_template_id=94500 OR local_graph_id=94600');
db_execute('DELETE FROM graph_local WHERE id=94600');
db_execute('DELETE FROM graph_templates WHERE id=94500');

/* ---- X10: the REAL plugins.php INFO row render ---- */
$pdir = $root . '/plugins/zzx10hard';
@mkdir($pdir, 0777, true);
file_put_contents($pdir . '/INFO', "[info]\nname = zzx10hard\nlongname = \"ZZ X10\"\nauthor = \"AUTH<img src=x onerror=x10mark>\"\nhomepage = \"http://e.test\"\nemail = \"x@e.test\"\ndescription = \"p\"\nversion = \"V1\"\ncompat = \"1.2.0\"\nrequires = \"REQ<u>x</u>\"\n");
file_put_contents($pdir . '/setup.php', "<?php\nfunction plugin_zzx10hard_install(){}\n");
db_execute("DELETE FROM plugin_config WHERE directory='zzx10hard'");
/* An installed plugin's row is rendered from plugin_config (whose author
 * and version were copied from INFO at install time), so seed the same
 * crafted author there. 1.2.31's plugin_config has no requires column. */
db_execute("INSERT INTO plugin_config (directory,name,status,author,webpage,version) VALUES ('zzx10hard','zzx10hard',4,'AUTH<img src=x onerror=x10mark>','http://e.test','V1')");
$x10 = render_sub(
	"chdir(" . var_export($root, true) . "); \$config=array();\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/plugins.php'; \$_SERVER['REQUEST_URI']='/plugins.php'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$_GET=array('header'=>'false'); \$_REQUEST=\$_GET;\n" .
	"include('./include/global.php'); \$_SESSION['sess_user_id']=1;\n" .
	"ob_start(); include('./plugins.php'); echo ob_get_clean();\n"
);
t_ok($x10 !== '' && strpos($x10, 'AUTH<img src=x onerror=x10mark>') === false && strpos($x10, 'AUTH&lt;img src=x onerror=x10mark') !== false,
	'X10 plugins.php INFO row escapes the plugin author (encoded, no live markup)', 'live or missing marker');
db_execute("DELETE FROM plugin_config WHERE directory='zzx10hard'");
@unlink($pdir . '/INFO'); @unlink($pdir . '/setup.php'); @rmdir($pdir);

/* ---- D6 store: the REAL color.php CSV import name sanitiser ---- */
db_execute("DELETE FROM colors WHERE hex='a1b2c3'");
$d6 = render_sub(
	"chdir(" . var_export($root, true) . "); \$config=array();\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/color.php'; \$_SERVER['REQUEST_URI']='/color.php'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$_GET=array('action'=>''); \$_REQUEST=\$_GET;\n" .
	"include('./include/global.php'); \$_SESSION['sess_user_id']=1;\n" .
	"ob_start(); include('./color.php'); ob_end_clean();\n" .
	"\$c=array('name,hex','x6mark<b>onerror,a1b2c3');\n" .
	"echo implode('|', color_import_processor(\$c));\n"
);
/* FILTER_SANITIZE_SPECIAL_CHARS turns the name's '<' into the numeric entity
 * &#60; before storage; the pre-fix code stores it raw (only &lt; appears at
 * display time). */
t_ok(strpos($d6, 'x6mark&#60;b') !== false,
	'D6 color import sanitises the stored colour name (FILTER_SANITIZE_SPECIAL_CHARS)', 'name not sanitised: ' . trim($d6));
db_execute("DELETE FROM colors WHERE hex='a1b2c3'");

/* ---- X1: the REAL aggregate_graphs action-confirmation local_graph_id ----
 * On the AJAX path (header=false) top_header() skips the navigation draw, so the
 * get_filter_request_var('local_graph_id') validation does NOT run and the raw
 * value reaches the confirmation hidden field. The (int) cast makes it inert.
 * Seed a legacy aggregate so form_actions() builds a selection and renders the
 * confirmation; POST a hostile local_graph_id with header=false. */
db_execute('DELETE FROM graph_templates WHERE id=94501');
db_execute('DELETE FROM graph_templates_graph WHERE graph_template_id=94501 OR local_graph_id=94601');
db_execute('DELETE FROM graph_templates_item WHERE graph_template_id=94501 OR local_graph_id=94601');
db_execute('DELETE FROM graph_local WHERE id=94601');
db_execute('DELETE FROM aggregate_graphs WHERE local_graph_id=94601');
db_execute("INSERT INTO graph_templates (id,hash,name,multiple,test_source) VALUES (94501,MD5('x1gt'),'x1 gt','','')");
db_execute("INSERT INTO graph_templates_graph (local_graph_id,graph_template_id,title,title_cache,height,width) VALUES (0,94501,'x1','x1',200,700)");
db_execute("INSERT INTO graph_templates_item (hash,local_graph_id,graph_template_id,task_item_id,graph_type_id,sequence) VALUES (MD5('x1gti'),0,94501,941999,4,1)");
db_execute("INSERT INTO graph_local (id,graph_template_id,host_id) VALUES (94601,0,0)");
db_execute("INSERT INTO graph_templates_graph (local_graph_id,graph_template_id,title,title_cache,height,width) VALUES (94601,0,'x1 legacy','x1 legacy',200,700)");
db_execute("INSERT INTO graph_templates_item (hash,local_graph_id,graph_template_id,task_item_id,graph_type_id,sequence) VALUES ('',94601,0,941999,4,1)");
db_execute("INSERT INTO aggregate_graphs (aggregate_template_id,template_propogation,local_graph_id,title_format,graph_template_id,gprint_prefix,graph_type,total,total_type,total_prefix,order_type,user_id) VALUES (0,'',94601,'x1 legacy',94501,'',4,0,0,'',0,1)");
$x1 = render_sub(
	"chdir(" . var_export($root, true) . "); \$config=array();\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/aggregate_graphs.php'; \$_SERVER['REQUEST_URI']='/aggregate_graphs.php'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$_GET=array(); \$_REQUEST=array();\n" .
	"include('./include/global.php'); \$_SESSION['sess_user_id']=1;\n" .
	"\$tok=function_exists('csrf_get_tokens')?csrf_get_tokens():'';\n" .
	"\$_POST=array('action'=>'actions','drp_action'=>'1','chk_94601'=>'on','local_graph_id'=>\"0'><b id=x1mark>\",'header'=>'false','__csrf_magic'=>\$tok);\n" .
	"\$_GET=array('header'=>'false'); \$_REQUEST=\$_POST; \$_SERVER['REQUEST_METHOD']='POST';\n" .
	"ob_start(); include('./aggregate_graphs.php'); echo ob_get_clean();\n"
);
t_ok(strpos($x1, "name='local_graph_id' value='0'") !== false && strpos($x1, "'><b id=x1mark>") === false,
	'X1 aggregate confirmation reflects local_graph_id as an integer (no live markup)', 'field: ' . (preg_match("/name='local_graph_id' value='[^']*'/", $x1, $mm) ? $mm[0] : 'not rendered'));
db_execute('DELETE FROM aggregate_graphs WHERE local_graph_id=94601');
db_execute('DELETE FROM graph_templates_item WHERE graph_template_id=94501 OR local_graph_id=94601');
db_execute('DELETE FROM graph_templates_graph WHERE graph_template_id=94501 OR local_graph_id=94601');
db_execute('DELETE FROM graph_local WHERE id=94601');
db_execute('DELETE FROM graph_templates WHERE id=94501');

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
$query_name = 'DQMARK Research <West> & East';
db_execute_prepared("INSERT INTO snmp_query (id,hash,xml_path,name,description,graph_template_id,data_input_id) VALUES (9970,?, 'resource/snmp_queries/interface.xml', ?, 'd', 0, 2)", array('e57cd0a9b6b7494dbd266e88d57f2221', $query_name));
db_execute("INSERT INTO graph_local (id,graph_template_id,host_id,snmp_query_id,snmp_query_graph_id,snmp_index) VALUES (99701,0,99700,9970,0,'1')");
db_execute("INSERT INTO graph_templates_graph (local_graph_id,graph_template_id,title,title_cache,height,width) VALUES (99701,0,'hard dq graph','hard dq graph',200,700)");
db_execute("INSERT INTO graph_tree (id,enabled,name,sequence,user_id) VALUES (9950,'on','hard tree',59,1)");
db_execute("INSERT INTO graph_tree_items (id,parent,position,graph_tree_id,local_graph_id,title,host_id,host_grouping_type) VALUES (99500,0,0,9950,0,'',99700,2)");
db_execute("INSERT INTO reports (id,user_id,name,cformat,format_file,font_size,alignment,graph_linked,intrvl,`count`,`offset`,mailtime,subject,from_name,from_email,email,bcc,attachment_type,graph_height,graph_width,graph_columns,thumbnails,lastsent,enabled)
	VALUES (9940,1,'hard report','on','default.format',16,0,'on',1,1,0,UNIX_TIMESTAMP()+86400,'s','n','n@example.test','u@example.test','',1,150,500,1,'',0,'')");
db_execute("INSERT INTO reports_items (report_id,item_type,tree_id,branch_id,tree_cascade,timespan,align,item_text,font_size,sequence) VALUES (9940,3,9950,0,'on',7,1,'',10,1)");

$theme = 'classic';
$html = defined('REPORTS_OUTPUT_STDOUT') ? reports_generate_html(9940, REPORTS_OUTPUT_STDOUT, $theme) : '';
/* The data-query row must actually render (else the test is not exercising the
 * sink), and when it does its name must be entity-encoded, not live markup. */
t_ok(strpos($html, 'DQMARK') !== false, 'X5 report render includes the data-query row', 'DQMARK row not rendered');
t_ok(strpos($html, 'DQMARK Research &lt;West&gt; &amp; East') !== false && strpos($html, $query_name) === false,
	'X5 report render entity-encodes the data-query name (no live markup)');

db_execute('DELETE FROM reports_items WHERE report_id=9940');
db_execute('DELETE FROM reports WHERE id=9940');
db_execute('DELETE FROM graph_tree_items WHERE graph_tree_id=9950');
db_execute('DELETE FROM graph_tree WHERE id=9950');
db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id=99701');
db_execute('DELETE FROM graph_local WHERE id=99701');
db_execute('DELETE FROM snmp_query WHERE id=9970');
db_execute('DELETE FROM host WHERE id=99700');

ai_restore($ai_before);

echo PHP_EOL . ($failures === 0 ? 'ALL PASS' : "FAILURES: $failures") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
