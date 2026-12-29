<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 |
 | Integration test: output-escaping hardening.
 |   lib/functions.php  raise_message_javascript() JSON hex flags
 |   plugins.php        html_escape(author/version/requires), __esc(status)
 |   lib/functions.php  filter_value() link target restriction
 |   lib/functions.php  draw_navigation_text() html_escape(url)
 |   color.php          FILTER_SANITIZE_SPECIAL_CHARS on imported name
 |
 | A crafted marker must be entity-encoded (data), never emitted as live markup.
 |
 | Run: docker exec <php> php /var/www/html/cacti/tests/Integration/HardeningOutputEscapingIntegrationTest.php
 | Exit 0 on all assertions passing; exit 1 on first failure.
 +-------------------------------------------------------------------------+
*/

define('CACTI_CLI_ONLY', true);
$root = dirname(__DIR__, 2);
chdir($root);
require_once 'include/global.php';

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

/* The pages below run as admin (user 1), which ships with a pending forced
 * password change that include/auth.php would send to the change password
 * form, so clear it for the run and put it back afterwards. */
$admin_must_change = db_fetch_cell('SELECT must_change_password FROM user_auth WHERE id = 1');
db_execute("UPDATE user_auth SET must_change_password = '' WHERE id = 1");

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

/* ---- filter_value href scheme restriction ---- */
t_ok(stripos(filter_value('L', '', 'javascript:alert(1)'), 'javascript:') === false
	&& strpos(filter_value('L', '', 'javascript:alert(1)'), '<a ') === false,
	'filter_value drops a javascript: href');
t_ok(stripos(filter_value('L', '', 'data:text/html,<script>1</script>'), 'data:') === false,
	'filter_value drops a data: href');
t_ok(stripos(filter_value('L', '', "  java\tscript:alert(1)"), 'script:') === false
	|| strpos(filter_value('L', '', "  java\tscript:alert(1)"), '<a ') === false,
	'filter_value drops an obfuscated javascript: href');
$ent = filter_value('L', '', 'javascript&#58;alert(1)');
t_ok(strpos($ent, '<a ') === false || strpos($ent, 'javascript&#58;') === false,
	'filter_value drops an entity-encoded javascript scheme');
$ent2 = filter_value('L', '', '&#106;avascript:alert(1)');
t_ok(strpos($ent2, '<a ') === false,
	'filter_value drops a numeric-reference javascript scheme');
foreach (array('java&#13;script:alert(1)', 'java&#x0D;script:alert(1)', 'java&#9;script:alert(1)', '&#1;javascript:alert(1)', '&#x01;javascript:alert(1)') as $ctl) {
	t_ok(strpos(filter_value('L', '', $ctl), '<a ') === false,
		'filter_value drops a scheme spelled with a control character reference: ' . $ctl);
}
t_ok(strpos(filter_value('L', '', 'host.php?action=edit&id=5'), 'href="host.php?action=edit&amp;id=5"') !== false,
	'filter_value preserves a relative href (escaped)');
t_ok(strpos(filter_value('L', '', 'https://example.test/x'), 'href="https://example.test/x"') !== false,
	'filter_value preserves an https href');

/* ---- draw_navigation_text url escaping ---- */
$_SERVER['SCRIPT_NAME'] = '/zzprobe_nav.php';
$_SERVER['SCRIPT_FILENAME'] = $root . $_SERVER['SCRIPT_NAME'];
$_SERVER['REQUEST_URI'] = '/zzprobe_nav.php';
$_GET = array(); $_REQUEST = array();
$GLOBALS['navigation'] = array(
	'zzprobe_nav.php:' => array('title' => 'Probe Nav', 'mapping' => '', 'level' => 0,
		'url' => 'zzprobe_nav.php?x="><img src=x onerror=boom>'),
);
$nav = draw_navigation_text('url');
t_ok(strpos($nav, '"><img src=x onerror=boom>') === false && strpos($nav, '&gt;&lt;img') !== false,
	'draw_navigation_text entity-encodes the nav url (no attribute break-out)');

/* ---- the REAL plugins.php INFO row render ---- */
$pdir = $root . '/plugins/zzx10hard';
@mkdir($pdir, 0777, true);
file_put_contents($pdir . '/INFO', "[info]\nname = zzx10hard\nlongname = \"ZZ X10\"\nauthor = \"AUTH<img src=x onerror=x10mark>\"\nhomepage = \"http://e.test\"\nemail = \"x@e.test\"\ndescription = \"p\"\nversion = \"V1\"\ncompat = \"1.2.0\"\nrequires = \"REQ<u>x</u>\"\n");
file_put_contents($pdir . '/setup.php', "<?php\nfunction plugin_zzx10hard_install(){}\n");
db_execute("DELETE FROM plugin_config WHERE directory='zzx10hard'");
/* An installed plugin's row is rendered from plugin_config (whose author
 * and version were copied from INFO at install time), so seed the same
 * crafted author there. */
db_execute("INSERT INTO plugin_config (directory,name,status,author,webpage,version) VALUES ('zzx10hard','zzx10hard',4,'AUTH<img src=x onerror=x10mark>','http://e.test','V1')");
$x10 = render_sub(
	"chdir(" . var_export($root, true) . "); \$config=array();\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/plugins.php'; \$_SERVER['REQUEST_URI']='/plugins.php'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$_SERVER['SCRIPT_FILENAME']=getcwd() . \$_SERVER['SCRIPT_NAME'];\n" .
	"\$_GET=array('header'=>'false'); \$_REQUEST=\$_GET;\n" .
	"include('./include/global.php'); \$_SESSION['sess_user_id']=1;\n" .
	"ob_start(); include('./plugins.php'); echo ob_get_clean();\n"
);
t_ok($x10 !== '' && strpos($x10, 'AUTH<img src=x onerror=x10mark>') === false && strpos($x10, 'AUTH&lt;img src=x onerror=x10mark') !== false,
	'plugins.php INFO row escapes the plugin author (encoded, no live markup)', 'live or missing marker');
db_execute("DELETE FROM plugin_config WHERE directory='zzx10hard'");
@unlink($pdir . '/INFO'); @unlink($pdir . '/setup.php'); @rmdir($pdir);

/* ---- the REAL color.php CSV import name sanitiser ---- */
db_execute("DELETE FROM colors WHERE hex='a1b2c3'");
$d6 = render_sub(
	"chdir(" . var_export($root, true) . "); \$config=array();\n" .
	"\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['SCRIPT_NAME']='/color.php'; \$_SERVER['REQUEST_URI']='/color.php'; \$_SERVER['HTTP_HOST']='localhost';\n" .
	"\$_SERVER['SCRIPT_FILENAME']=getcwd() . \$_SERVER['SCRIPT_NAME'];\n" .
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
	'color import sanitises the stored colour name (FILTER_SANITIZE_SPECIAL_CHARS)', 'name not sanitised: ' . trim($d6));
db_execute("DELETE FROM colors WHERE hex='a1b2c3'");

/* ---- raise_message_javascript hex-escapes markup chars in the inline script ---- */
$x2tmp = tempnam(sys_get_temp_dir(), 'hardx2');
file_put_contents($x2tmp, "<?php chdir(" . var_export($root, true) . "); \$config = array(); include 'include/global.php'; raise_message_javascript(\"<>&'x2mark\", 'h', 'm');");
$x2out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=0 ' . escapeshellarg($x2tmp) . ' 2>/dev/null');
@unlink($x2tmp);
$bs = chr(92); // backslash, to match \uXXXX without a literal escape in source
t_ok(strpos($x2out, $bs . 'u003C') !== false && strpos($x2out, $bs . 'u0026') !== false && strpos($x2out, '<>&') === false,
	'raise_message_javascript hex-escapes < and & in the inline script', 'markup chars not hex-escaped');

ai_restore($ai_before);
db_execute_prepared('UPDATE user_auth SET must_change_password = ? WHERE id = 1', array($admin_must_change));

echo PHP_EOL . ($failures === 0 ? 'ALL PASS' : "FAILURES: $failures") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
