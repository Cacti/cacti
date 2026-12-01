<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

if (!function_exists('_backport9056_run_php_script')) {
	function _backport9056_run_php_script($code) {
		$tmpFile = tempnam(sys_get_temp_dir(), 'cacti_9056_int_');
		if ($tmpFile === false) {
			throw new RuntimeException('Failed to create temporary PHP script');
		}

		file_put_contents($tmpFile, "<?php\n" . $code);

		$phpBin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
		$cmd    = escapeshellarg($phpBin) . ' -d display_errors=1 -d error_reporting=' . (E_ALL & ~E_DEPRECATED) . ' ' . escapeshellarg($tmpFile);

		$descriptors = array(
			0 => array('pipe', 'r'),
			1 => array('pipe', 'w'),
			2 => array('pipe', 'w'),
		);

		$proc = proc_open($cmd, $descriptors, $pipes);
		if (!is_resource($proc)) {
			@unlink($tmpFile);
			throw new RuntimeException('proc_open failed for PHP integration subprocess');
		}

		fclose($pipes[0]);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		$exitCode = proc_close($proc);
		@unlink($tmpFile);

		return array(
			'exit'   => $exitCode,
			'stdout' => (string) $stdout,
			'stderr' => (string) $stderr,
		);
	}
}

$repoRoot = dirname(__DIR__, 2);

test('include/global_arrays.php and api_device_change_options() mass-update bulk_walk_size in SQLite', function () use ($repoRoot) {
	$repoExport = var_export($repoRoot, true);

	$script = <<<PHP
\$repo = {$repoExport};
\$pdo = new PDO('sqlite::memory:');
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT "")');
\$pdo->exec('CREATE TABLE host (
	id INTEGER PRIMARY KEY,
	poller_id INTEGER NOT NULL DEFAULT 1,
	bulk_walk_size INTEGER NOT NULL DEFAULT -1,
	max_oids INTEGER NOT NULL DEFAULT 10,
	deleted TEXT NOT NULL DEFAULT ""
)');
\$pdo->exec('INSERT INTO host (id, poller_id, bulk_walk_size, max_oids, deleted) VALUES
	(101, 1, -1, 10, ""),
	(102, 1, -1, 10, ""),
	(103, 1, -1, 10, "")');

\$config = array(
	'base_path'       => \$repo,
	'rra_path'        => sys_get_temp_dir(),
	'cacti_server_os' => 'unix',
	'include_path'    => \$repo . '/include',
	'library_path'    => \$repo . '/lib',
	'cacti_version'   => '1.2.31',
	'is_web'          => false,
	'url_path'        => '/',
	'poller_id'       => 1,
	'connection'      => 'online',
);

\$_REQUEST['bulk_walk_size'] = '25';
\$_POST['bulk_walk_size']    = '25';

function __(\$t) { return \$t; }
function __x(\$c, \$t) { return \$t; }
function __esc(\$t) { return htmlspecialchars((string) \$t, ENT_QUOTES, 'UTF-8'); }
function api_plugin_hook(\$n) {}
function api_plugin_hook_function(\$n, \$d = array()) { return \$d; }
function get_auth_realms() { return array(); }
function push_out_host(\$host_id, \$local_data_id = 0, \$data_template_id = 0) {}
function db_fetch_assoc(\$sql) { return array(); }
function db_fetch_cell_prepared(\$sql, \$params = array()) {
	global \$pdo;
	\$stmt = \$pdo->prepare(\$sql);
	\$stmt->execute(\$params);
	\$val = \$stmt->fetchColumn();
	return \$val === false ? '' : \$val;
}
function db_execute_prepared(\$sql, \$params = array()) {
	global \$pdo;
	if (stripos(\$sql, 'ON DUPLICATE KEY UPDATE') !== false && stripos(\$sql, 'INSERT INTO settings') !== false) {
		\$stmt = \$pdo->prepare('INSERT OR REPLACE INTO settings (name, value) VALUES (?, ?)');
		return \$stmt->execute(array(\$params[0], \$params[1]));
	}
	\$stmt = \$pdo->prepare(\$sql);
	return \$stmt->execute(\$params);
}
function db_table_exists(\$t) { return true; }

require_once \$repo . '/include/global_constants.php';
require_once \$repo . '/lib/functions.php';
require_once \$repo . '/lib/html_utility.php';
require \$repo . '/include/global_arrays.php';
require_once \$repo . '/lib/api_device.php';

\$fields_host_edit = array(
	'bulk_walk_size' => array('method' => 'drop_array'),
	'max_oids'       => array('method' => 'textbox'),
);

\$matchedBulkWalk = api_device_change_field_match('bulk_walk_size');
\$matchedMaxOids  = api_device_change_field_match('max_oids');
\$matchedUnknown  = api_device_change_field_match('disallowed_custom_field');

api_device_change_options(
	array(101, 102),
	array(
		't_bulk_walk_size' => 'on',
		'bulk_walk_size'   => '25',
	)
);

\$rows = \$pdo->query('SELECT id, bulk_walk_size FROM host ORDER BY id ASC')->fetchAll(PDO::FETCH_KEY_PAIR);

echo json_encode(array(
	'in_match_field'    => in_array('bulk_walk_size', \$device_change_fields['match_field'], true),
	'matched_bulk_walk' => \$matchedBulkWalk,
	'matched_max_oids'  => \$matchedMaxOids,
	'matched_unknown'   => \$matchedUnknown,
	'rows'              => \$rows,
));
PHP;

	$res = _backport9056_run_php_script($script);
	expect($res['stderr'])->toBe('');
	expect($res['exit'])->toBe(0);

	$data = json_decode($res['stdout'], true);
	expect($data)->toBeArray();
	expect($data['in_match_field'])->toBeTrue();
	expect($data['matched_bulk_walk'])->toBeTrue();
	expect($data['matched_max_oids'])->toBeTrue();
	expect($data['matched_unknown'])->toBeFalse();
	expect((int) $data['rows'][101])->toBe(25);
	expect((int) $data['rows'][102])->toBe(25);
	expect((int) $data['rows'][103])->toBe(-1);
});

test('lib/dsdebug.php resolves RRD path through get_data_source_path() and guards missing files in SQLite', function () use ($repoRoot) {
	$repoExport = var_export($repoRoot, true);

	$script = <<<PHP
\$repo = {$repoExport};
\$tmpBase = sys_get_temp_dir() . '/cacti_dsdebug_int_' . uniqid('', true);
\$rraDir  = \$tmpBase . '/rra';
\$logDir  = \$tmpBase . '/log';
if (!mkdir(\$rraDir, 0775, true) || !mkdir(\$logDir, 0775, true)) {
	fwrite(STDERR, 'Failed to create temp dirs');
	exit(2);
}

\$logFile      = \$logDir . '/cacti.log';
\$existingFile = \$rraDir . '/existing_ds_9056.rrd';
file_put_contents(\$existingFile, 'placeholder');

\$pdo = new PDO('sqlite::memory:');
\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
\$pdo->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT "")');
\$pdo->exec('CREATE TABLE data_local (
	id INTEGER PRIMARY KEY,
	host_id INTEGER NOT NULL DEFAULT 1,
	snmp_query_id INTEGER NOT NULL DEFAULT 0,
	snmp_index TEXT NOT NULL DEFAULT "",
	data_template_id INTEGER NOT NULL DEFAULT 1
)');
\$pdo->exec('CREATE TABLE data_template_data (
	id INTEGER PRIMARY KEY AUTOINCREMENT,
	local_data_id INTEGER NOT NULL,
	name TEXT NOT NULL,
	name_cache TEXT NOT NULL DEFAULT "",
	data_source_path TEXT NOT NULL,
	active TEXT NOT NULL,
	rrd_step INTEGER NOT NULL DEFAULT 300
)');
\$pdo->exec('CREATE TABLE data_debug (
	id INTEGER PRIMARY KEY,
	started INTEGER NOT NULL,
	done INTEGER NOT NULL DEFAULT 0,
	info TEXT NOT NULL,
	issue TEXT NOT NULL DEFAULT "",
	user INTEGER NOT NULL DEFAULT 1,
	datasource INTEGER NOT NULL
)');

\$insSet = \$pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
\$insSet->execute(array('log_verbosity', '5'));
\$insSet->execute(array('log_destination', '1'));
\$insSet->execute(array('path_cactilog', \$logFile));
\$insSet->execute(array('boost_rrd_update_enable', ''));

\$baseInfo = serialize(array(
	'rrd_folder_writable' => '',
	'rrd_exists'          => '',
	'rrd_writable'        => '',
	'active'              => '',
	'owner'               => '',
	'runas_poller'        => '',
	'runas_website'       => 'tester',
	'last_result'         => '',
	'valid_data'          => '',
	'rra_timestamp'       => '',
	'rra_timestamp2'      => '',
	'rrd_match'           => '',
));

// Bare filenames without <path_rra>/ require get_data_source_path() normalization inside rra_path.
\$insDl = \$pdo->prepare('INSERT INTO data_local (id, host_id, snmp_query_id, snmp_index, data_template_id) VALUES (?, 1, 0, "", 1)');
\$insDl->execute(array(501));
\$insDl->execute(array(502));
\$insDtd = \$pdo->prepare('INSERT INTO data_template_data (local_data_id, name, name_cache, data_source_path, active, rrd_step) VALUES (?, ?, ?, ?, ?, 300)');
\$insDtd->execute(array(501, 'Missing DS', 'Missing DS', 'missing_ds_9056.rrd', 'on'));
\$insDtd->execute(array(502, 'Existing DS', 'Existing DS', 'existing_ds_9056.rrd', 'on'));

\$now = time();
\$insDbg = \$pdo->prepare('INSERT INTO data_debug (id, started, done, info, issue, user, datasource) VALUES (?, ?, 0, ?, "", 1, ?)');
\$insDbg->execute(array(1, \$now, \$baseInfo, 501));
\$insDbg->execute(array(2, \$now, \$baseInfo, 502));

\$config = array(
	'base_path'       => \$repo,
	'rra_path'        => \$rraDir,
	'cacti_server_os' => 'unix',
	'include_path'    => \$repo . '/include',
	'library_path'    => \$repo . '/lib',
	'cacti_version'   => '1.2.31',
	'is_web'          => false,
	'url_path'        => '/',
	'poller_id'       => 1,
	'connection'      => 'online',
);

function __(\$t) { return \$t; }
function db_table_exists(\$t) { return \$t === 'data_debug'; }
function db_fetch_assoc(\$sql) {
	global \$pdo;
	return \$pdo->query(\$sql)->fetchAll(PDO::FETCH_ASSOC);
}
function db_fetch_row_prepared(\$sql, \$params = array()) {
	global \$pdo;
	\$stmt = \$pdo->prepare(\$sql);
	\$stmt->execute(\$params);
	\$row = \$stmt->fetch(PDO::FETCH_ASSOC);
	return \$row === false ? array() : \$row;
}
function db_fetch_cell_prepared(\$sql, \$params = array()) {
	global \$pdo;
	\$stmt = \$pdo->prepare(\$sql);
	\$stmt->execute(\$params);
	\$val = \$stmt->fetchColumn();
	return \$val === false ? '' : \$val;
}
function db_execute_prepared(\$sql, \$params = array()) {
	global \$pdo;
	if (stripos(\$sql, 'ON DUPLICATE KEY UPDATE') !== false && stripos(\$sql, 'INSERT INTO settings') !== false) {
		\$stmt = \$pdo->prepare('INSERT OR REPLACE INTO settings (name, value) VALUES (?, ?)');
		return \$stmt->execute(array(\$params[0], \$params[1]));
	}
	\$stmt = \$pdo->prepare(\$sql);
	return \$stmt->execute(\$params);
}
function rrdtool_function_info(\$local_data_id) {
	return array();
}

require_once \$repo . '/include/global_constants.php';
require_once \$repo . '/lib/functions.php';
require_once \$repo . '/lib/dsdebug.php';

ob_start();
dsdebug_poller_bottom();
\$pollerStdout = ob_get_clean();

\$rows = \$pdo->query('SELECT datasource, done, info, issue FROM data_debug ORDER BY datasource ASC')->fetchAll(PDO::FETCH_ASSOC);
\$out = array();
foreach (\$rows as \$row) {
	\$out[(int) \$row['datasource']] = array(
		'done'  => (int) \$row['done'],
		'issue' => \$row['issue'],
		'info'  => unserialize(\$row['info'], array('allowed_classes' => false)),
	);
}

\$expectedOwner = '';
if (function_exists('posix_getpwuid') && function_exists('posix_getgrgid')) {
	\$pw = posix_getpwuid(fileowner(\$existingFile));
	\$gr = posix_getgrgid(filegroup(\$existingFile));
	\$expectedOwner = \$pw['name'] . ':' . \$gr['name'];
}

\$logContents = file_exists(\$logFile) ? (string) file_get_contents(\$logFile) : '';

@unlink(\$existingFile);
@unlink(\$logFile);
@rmdir(\$rraDir);
@rmdir(\$logDir);
@rmdir(\$tmpBase);

echo json_encode(array(
	'rows'           => \$out,
	'expected_owner' => \$expectedOwner,
	'has_progerr'    => strpos(\$logContents, 'PROGERR:') !== false,
	'log'            => \$logContents,
));
PHP;

	$res = _backport9056_run_php_script($script);
	expect($res['stderr'])->toBe('');
	expect($res['exit'])->toBe(0);

	$data = json_decode($res['stdout'], true);
	expect($data)->toBeArray();
	expect($data['has_progerr'])->toBeFalse();

	// Missing RRD file: normalized into writable rra_path, owner guarded as empty string without warning.
	// Cacti's is_resource_writable() probes parent directory writability for non-existent files.
	$missing = $data['rows'][501];
	expect($missing['info']['rrd_folder_writable'])->toBe(1);
	expect($missing['info']['rrd_exists'])->toBe(0);
	expect($missing['info']['rrd_writable'])->toBe(1);
	expect($missing['info']['owner'])->toBe('');
	expect($missing['issue'])->toContain('RRDfile not created yet');

	// Existing RRD file: normalized into writable rra_path, exists/writable detected, POSIX owner populated.
	$existing = $data['rows'][502];
	expect($existing['info']['rrd_folder_writable'])->toBe(1);
	expect($existing['info']['rrd_exists'])->toBe(1);
	expect($existing['info']['rrd_writable'])->toBe(1);
	if ($data['expected_owner'] !== '') {
		expect($existing['info']['owner'])->toBe($data['expected_owner']);
	}
});

test('templates_import.php display_template_data() escapes orphan item names before rendering HTML', function () use ($repoRoot) {
	$repoExport = var_export($repoRoot, true);

	$script = <<<PHP
\$repo = {$repoExport};
\$workDir = sys_get_temp_dir() . '/cacti_tpl_import_int_' . uniqid('', true);
mkdir(\$workDir . '/include', 0775, true);
symlink(\$repo . '/lib', \$workDir . '/lib');
file_put_contents(\$workDir . '/include/top_header.php', "<?php\n");
file_put_contents(\$workDir . '/include/bottom_footer.php', "<?php\n");
file_put_contents(\$workDir . '/include/global_session.php', "<?php\n");

\$authShim = <<<'AUTH'
<?php
\$config = array(
	'base_path'       => WORK_DIR_9056,
	'rra_path'        => sys_get_temp_dir(),
	'cacti_server_os' => 'unix',
	'include_path'    => WORK_DIR_9056 . '/include',
	'library_path'    => REPO_ROOT_9056 . '/lib',
	'cacti_version'   => '1.2.31',
	'is_web'          => true,
	'url_path'        => '/',
	'poller_id'       => 1,
	'connection'      => 'online',
);
\$_SESSION = array();
\$_REQUEST = array();
\$_POST    = array();
\$_SERVER['SCRIPT_NAME'] = '/templates_import.php';
\$_SERVER['PHP_SELF']    = '/templates_import.php';
\$_SERVER['REQUEST_METHOD'] = 'GET';

require_once REPO_ROOT_9056 . '/include/vendor/autoload.php';
require_once REPO_ROOT_9056 . '/include/global_constants.php';
require_once REPO_ROOT_9056 . '/lib/functions.php';
require_once REPO_ROOT_9056 . '/lib/headers_secure.php';
require_once REPO_ROOT_9056 . '/lib/html.php';
require_once REPO_ROOT_9056 . '/lib/html_form.php';
require_once REPO_ROOT_9056 . '/lib/html_utility.php';
require_once REPO_ROOT_9056 . '/lib/variables.php';

function __(\$t) { return \$t; }
function __x(\$c, \$t) { return \$t; }
function __esc(\$t) { return html_escape(\$t); }
function is_realm_allowed(\$realm) { return true; }
function get_auth_realms() { return array(); }
function api_plugin_hook(\$n) {}
function api_plugin_hook_function(\$n, \$d = array()) { return \$d; }
function db_fetch_assoc(\$sql) { return array(); }
function db_fetch_cell(\$sql) { return ''; }
function db_fetch_cell_prepared(\$sql, \$params = array()) { return ''; }
function db_fetch_row_prepared(\$sql, \$params = array()) { return array(); }
function db_execute_prepared(\$sql, \$params = array()) { return true; }
function db_table_exists(\$t) { return false; }
function db_close() {}

require REPO_ROOT_9056 . '/include/global_arrays.php';
require REPO_ROOT_9056 . '/include/global_form.php';
AUTH;

\$authShim = str_replace('REPO_ROOT_9056', var_export(\$repo, true), \$authShim);
\$authShim = str_replace('WORK_DIR_9056', var_export(\$workDir, true), \$authShim);
file_put_contents(\$workDir . '/include/auth.php', \$authShim);

chdir(\$workDir);
ob_start();
require \$repo . '/templates_import.php';
ob_end_clean();

\$importInfo = array(
	'graph_template' => array(
		array(
			'hash'    => 'abcdef0123456789abcdef0123456789',
			'type'    => 'updated',
			'title'   => 'Test Graph Template',
			'result'  => 'success',
			'orphans' => array(
				'Found Orphaned Graph Items, Text Format: <img src=x onerror=alert(9056)>',
				'Found Orphaned Graph Items, Value: <script>alert("xss")</script>',
			),
		),
	),
);

\$templates = prepare_template_display(\$importInfo);
ob_start();
display_template_data(\$templates);
\$rendered = ob_get_clean();

@unlink(\$workDir . '/include/auth.php');
@unlink(\$workDir . '/include/top_header.php');
@unlink(\$workDir . '/include/bottom_footer.php');
@unlink(\$workDir . '/include/global_session.php');
@unlink(\$workDir . '/lib');
@rmdir(\$workDir . '/include');
@rmdir(\$workDir);

echo \$rendered;
PHP;

	$res = _backport9056_run_php_script($script);
	expect($res['stderr'])->toBe('');
	expect($res['exit'])->toBe(0);

	$html = $res['stdout'];
	expect($html)->toContain('Orphans');
	expect($html)->not->toContain('<img src=x onerror=alert(9056)>');
	expect($html)->not->toContain('<script>alert("xss")</script>');
	expect($html)->toContain('&lt;img src=x onerror=alert(9056)&gt;');
	expect($html)->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;');
});

test('SECURITY.md defines supported branches, repository scope, and private reporting channels', function () use ($repoRoot) {
	$policy = (string) file_get_contents($repoRoot . '/SECURITY.md');

	expect($policy)->toContain('## Supported Versions');
	expect($policy)->toContain('`develop`');
	expect($policy)->toContain('`1.2.x`');
	expect($policy)->toContain('Cacti/cacti');
	expect($policy)->toContain('Cacti/spine');
	expect($policy)->toContain('https://github.com/Cacti/cacti/security/advisories/new');
	expect($policy)->toContain('developers@cacti.net');
});
