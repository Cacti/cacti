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

/*
 * End-to-end integration tests for the import/export and device export
 * hardening changes.
 *
 * Each test provisions an isolated staging workspace and file-backed SQLite
 * database, launches the built-in PHP HTTP server (`php -S`) against the
 * unchanged repository endpoints (`templates_import.php`, `package_import.php`,
 * `templates_export.php`, and `host.php`), and invokes `cli/import_template.php`
 * and `cli/import_package.php` as real CLI subprocesses.
 */

function _ie_e2e_repo_root() {
	return realpath(dirname(__DIR__, 2));
}

function _ie_e2e_router_path() {
	return realpath(__DIR__ . '/fixtures/import_export_hardening_router.php');
}

function _ie_e2e_find_free_port() {
	$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	if ($sock === false) {
		throw new RuntimeException('could not allocate free port: ' . $errstr);
	}

	$name = stream_socket_get_name($sock, false);
	fclose($sock);

	$parts = explode(':', $name);
	return (int) end($parts);
}

function _ie_e2e_generate_keypair() {
	$key = openssl_pkey_new(array(
		'private_key_bits' => 2048,
		'private_key_type' => OPENSSL_KEYTYPE_RSA,
	));

	if ($key === false) {
		throw new RuntimeException('openssl_pkey_new failed');
	}

	$details = openssl_pkey_get_details($key);
	if ($details === false || !isset($details['key'])) {
		throw new RuntimeException('openssl_pkey_get_details failed');
	}

	return array(
		'key'        => $key,
		'public_key' => $details['key'],
	);
}

function _ie_e2e_build_signed_package($key, $publicKey, array $files, array $info = array(), $tamper = null) {
	$info = array_merge(array(
		'name'      => 'Demo Package',
		'author'    => 'Cacti Tester',
		'homepage'  => 'https://example.invalid',
		'email'     => 'tester@example.invalid',
		'class'     => 'linux',
		'version'   => '1.2.32',
		'copyright' => 'GNU General Public License',
	), $info);

	$xml  = "<xml>\n   <info>\n";
	foreach ($info as $tag => $value) {
		$xml .= '     <' . $tag . '>' . htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</' . $tag . ">\n";
	}
	$xml .= "   </info>\n";
	$xml .= '   <publickey>' . base64_encode($publicKey) . "</publickey>\n   <files>\n";

	foreach ($files as $name => $content) {
		openssl_sign($content, $fileSig, $key, OPENSSL_ALGO_SHA256);

		$xml .= "       <file>\n";
		$xml .= '           <name>' . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</name>\n";
		$xml .= '           <filesignature>' . base64_encode($fileSig) . "</filesignature>\n";
		$xml .= '           <data>' . base64_encode($content) . "</data>\n";
		$xml .= "       </file>\n";
	}

	$xml .= "   </files>\n   <signature></signature>\n</xml>\n";

	openssl_sign($xml, $pkgSig, $key, OPENSSL_ALGO_SHA256);
	$xml = str_replace(
		"   <signature></signature>\n",
		'   <signature>' . base64_encode($pkgSig) . "</signature>\n",
		$xml
	);

	if (is_callable($tamper)) {
		$xml = $tamper($xml);
	}

	$file = tempnam(sys_get_temp_dir(), 'cacti-e2e-pkg-');
	file_put_contents($file, gzencode($xml));

	return $file;
}

function _ie_e2e_stage_import_lib($repoRoot, $stageDir, $trustedPublicKey) {
	$source = file_get_contents($repoRoot . '/lib/import.php');
	if ($source === false) {
		throw new RuntimeException('unable to read lib/import.php');
	}

	/* Substitute only the hardcoded SHA-256 official public key literal with
	 * this test's ephemeral 2048-bit RSA public key so real is_cacti_public_key(),
	 * real 2048-bit strength checks, and real openssl_verify() all execute. */
	$replacement = "function get_public_key_sha256() {\n\t\$public_key = "
		. var_export(trim($trustedPublicKey), true)
		. ";\n\n\treturn \$public_key;\n}";

	$count   = 0;
	$updated = preg_replace(
		'/function get_public_key_sha256\(\)\s*\{.*?^\}/ms',
		str_replace(array('\\', '$'), array('\\\\', '\\$'), $replacement),
		$source,
		1,
		$count
	);

	if ($updated === null || $count !== 1) {
		throw new RuntimeException('failed to stage test public key into lib/import.php');
	}

	file_put_contents($stageDir . '/lib/import.php', $updated);
}

function _ie_e2e_seed_sqlite($dbPath, $stageDir) {
	$pdo = new PDO('sqlite:' . $dbPath);
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$schema = array(
		"CREATE TABLE version (cacti TEXT DEFAULT '')",
		"CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT DEFAULT '')",
		"CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', step INTEGER DEFAULT 300, heartbeat INTEGER DEFAULT 600, x_files_factor REAL DEFAULT 0.5, `default` TEXT DEFAULT '')",
		"CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY AUTOINCREMENT, data_source_profile_id INTEGER DEFAULT 0, name TEXT DEFAULT '', steps INTEGER DEFAULT 1, rows INTEGER DEFAULT 600, timespan INTEGER DEFAULT 86400)",
		"CREATE TABLE host (id INTEGER PRIMARY KEY AUTOINCREMENT, poller_id INTEGER DEFAULT 1, site_id INTEGER DEFAULT 1, host_template_id INTEGER DEFAULT 0, description TEXT DEFAULT '', hostname TEXT DEFAULT '', location TEXT DEFAULT '', notes TEXT DEFAULT '', external_id TEXT DEFAULT '', snmp_community TEXT DEFAULT '', snmp_version INTEGER DEFAULT 2, snmp_username TEXT DEFAULT '', snmp_password TEXT DEFAULT '', snmp_auth_protocol TEXT DEFAULT '', snmp_priv_passphrase TEXT DEFAULT '', snmp_priv_protocol TEXT DEFAULT '', snmp_context TEXT DEFAULT '', snmp_engine_id TEXT DEFAULT '', snmp_port INTEGER DEFAULT 161, snmp_timeout INTEGER DEFAULT 500, snmp_sysDescr TEXT DEFAULT '', snmp_sysObjectID TEXT DEFAULT '', snmp_sysUpTimeInstance INTEGER DEFAULT 0, snmp_sysContact TEXT DEFAULT '', snmp_sysName TEXT DEFAULT '', snmp_sysLocation TEXT DEFAULT '', availability_method INTEGER DEFAULT 2, ping_method INTEGER DEFAULT 2, ping_port INTEGER DEFAULT 23, ping_timeout INTEGER DEFAULT 400, ping_retries INTEGER DEFAULT 1, max_oids INTEGER DEFAULT 10, bulk_walk_size INTEGER DEFAULT -1, device_threads INTEGER DEFAULT 1, deleted TEXT DEFAULT '', disabled TEXT DEFAULT '', status INTEGER DEFAULT 3, status_event_count INTEGER DEFAULT 0, status_fail_date TEXT DEFAULT '0000-00-00 00:00:00', status_rec_date TEXT DEFAULT '0000-00-00 00:00:00', status_last_error TEXT DEFAULT '', min_time REAL DEFAULT 0, max_time REAL DEFAULT 0, cur_time REAL DEFAULT 0, avg_time REAL DEFAULT 0, polling_time REAL DEFAULT 0, total_polls INTEGER DEFAULT 10, failed_polls INTEGER DEFAULT 0, availability REAL DEFAULT 100)",
		"CREATE TABLE graph_local (id INTEGER PRIMARY KEY AUTOINCREMENT, graph_template_id INTEGER DEFAULT 0, host_id INTEGER DEFAULT 0, snmp_query_id INTEGER DEFAULT 0, snmp_index TEXT DEFAULT '')",
		"CREATE TABLE data_local (id INTEGER PRIMARY KEY AUTOINCREMENT, data_template_id INTEGER DEFAULT 0, host_id INTEGER DEFAULT 0, snmp_query_id INTEGER DEFAULT 0, snmp_index TEXT DEFAULT '')",
		"CREATE TABLE host_template (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', class TEXT DEFAULT '')",
		"CREATE TABLE host_template_graph (host_template_id INTEGER DEFAULT 0, graph_template_id INTEGER DEFAULT 0, PRIMARY KEY (host_template_id, graph_template_id))",
		"CREATE TABLE host_template_snmp_query (host_template_id INTEGER DEFAULT 0, snmp_query_id INTEGER DEFAULT 0, PRIMARY KEY (host_template_id, snmp_query_id))",
		"CREATE TABLE graph_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', multiple TEXT DEFAULT '', test_source TEXT DEFAULT '')",
		"CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY AUTOINCREMENT, local_graph_template_graph_id INTEGER DEFAULT 0, local_graph_id INTEGER DEFAULT 0, graph_template_id INTEGER DEFAULT 0, t_image_format_id TEXT DEFAULT '', image_format_id INTEGER DEFAULT 1, t_title TEXT DEFAULT '', title TEXT DEFAULT '', title_cache TEXT DEFAULT '', t_height TEXT DEFAULT '', height INTEGER DEFAULT 200, t_width TEXT DEFAULT '', width INTEGER DEFAULT 700, t_upper_limit TEXT DEFAULT '', upper_limit TEXT DEFAULT '100', t_lower_limit TEXT DEFAULT '', lower_limit TEXT DEFAULT '0', t_vertical_label TEXT DEFAULT '', vertical_label TEXT DEFAULT '', t_slope_mode TEXT DEFAULT '', slope_mode TEXT DEFAULT 'on', t_auto_scale TEXT DEFAULT '', auto_scale TEXT DEFAULT 'on', t_auto_scale_opts TEXT DEFAULT '', auto_scale_opts INTEGER DEFAULT 2, t_auto_scale_log TEXT DEFAULT '', auto_scale_log TEXT DEFAULT '', t_scale_log_units TEXT DEFAULT '', scale_log_units TEXT DEFAULT '', t_auto_scale_rigid TEXT DEFAULT '', auto_scale_rigid TEXT DEFAULT '', t_auto_padding TEXT DEFAULT '', auto_padding TEXT DEFAULT 'on', t_base_value TEXT DEFAULT '', base_value INTEGER DEFAULT 1000, t_grouping TEXT DEFAULT '', grouping TEXT DEFAULT '', t_unit_value TEXT DEFAULT '', unit_value TEXT DEFAULT '', t_unit_exponent_value TEXT DEFAULT '', unit_exponent_value TEXT DEFAULT '', t_alt_y_grid TEXT DEFAULT '', alt_y_grid TEXT DEFAULT '', t_right_axis TEXT DEFAULT '', right_axis TEXT DEFAULT '', t_right_axis_label TEXT DEFAULT '', right_axis_label TEXT DEFAULT '', t_right_axis_format TEXT DEFAULT '', right_axis_format INTEGER DEFAULT 0, t_right_axis_formatter TEXT DEFAULT '', right_axis_formatter TEXT DEFAULT '', t_left_axis_formatter TEXT DEFAULT '', left_axis_formatter TEXT DEFAULT '', t_no_gridfit TEXT DEFAULT '', no_gridfit TEXT DEFAULT '', t_unit_length TEXT DEFAULT '', unit_length TEXT DEFAULT '', t_tab_width TEXT DEFAULT '', tab_width TEXT DEFAULT '', t_dynamic_labels TEXT DEFAULT '', dynamic_labels TEXT DEFAULT '', t_force_rules_legend TEXT DEFAULT '', force_rules_legend TEXT DEFAULT '', t_legend_position TEXT DEFAULT '', legend_position TEXT DEFAULT '', t_legend_direction TEXT DEFAULT '', legend_direction TEXT DEFAULT '')",
		"CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', local_graph_template_item_id INTEGER DEFAULT 0, local_graph_id INTEGER DEFAULT 0, graph_template_id INTEGER DEFAULT 0, task_item_id INTEGER DEFAULT 0, color_id INTEGER DEFAULT 0, alpha TEXT DEFAULT 'FF', graph_type_id INTEGER DEFAULT 0, line_width REAL DEFAULT 0, dashes TEXT DEFAULT '', dash_offset INTEGER DEFAULT 0, cdef_id INTEGER DEFAULT 0, vdef_id INTEGER DEFAULT 0, shift TEXT DEFAULT '', consolidation_function_id INTEGER DEFAULT 1, textalign TEXT DEFAULT '', text_format TEXT DEFAULT '', value TEXT DEFAULT '', hard_return TEXT DEFAULT '', gprint_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0)",
		"CREATE TABLE graph_template_input (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', graph_template_id INTEGER DEFAULT 0, name TEXT DEFAULT '', description TEXT DEFAULT '', column_name TEXT DEFAULT '')",
		"CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER DEFAULT 0, graph_template_item_id INTEGER DEFAULT 0, PRIMARY KEY (graph_template_input_id, graph_template_item_id))",
		"CREATE TABLE data_template (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
		"CREATE TABLE data_template_data (id INTEGER PRIMARY KEY AUTOINCREMENT, local_data_template_data_id INTEGER DEFAULT 0, local_data_id INTEGER DEFAULT 0, data_template_id INTEGER DEFAULT 0, data_input_id INTEGER DEFAULT 0, t_name TEXT DEFAULT '', name TEXT DEFAULT '', name_cache TEXT DEFAULT '', data_source_path TEXT DEFAULT '', t_active TEXT DEFAULT '', active TEXT DEFAULT 'on', t_rrd_step TEXT DEFAULT '', rrd_step INTEGER DEFAULT 300, t_data_source_profile_id TEXT DEFAULT '', data_source_profile_id INTEGER DEFAULT 1)",
		"CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', local_data_template_rrd_id INTEGER DEFAULT 0, local_data_id INTEGER DEFAULT 0, data_template_id INTEGER DEFAULT 0, t_rrd_maximum TEXT DEFAULT '', rrd_maximum TEXT DEFAULT 'U', t_rrd_minimum TEXT DEFAULT '', rrd_minimum TEXT DEFAULT '0', t_rrd_heartbeat TEXT DEFAULT '', rrd_heartbeat INTEGER DEFAULT 600, t_data_source_type_id TEXT DEFAULT '', data_source_type_id INTEGER DEFAULT 1, t_data_source_name TEXT DEFAULT '', data_source_name TEXT DEFAULT '')",
		"CREATE TABLE data_input (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', input_string TEXT DEFAULT '', type_id INTEGER DEFAULT 0)",
		"CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', data_input_id INTEGER DEFAULT 0, name TEXT DEFAULT '', data_name TEXT DEFAULT '', input_output TEXT DEFAULT '', update_rra TEXT DEFAULT '', sequence INTEGER DEFAULT 0, type_code TEXT DEFAULT '', regexp_match TEXT DEFAULT '', allow_nulls TEXT DEFAULT '')",
		"CREATE TABLE data_input_data (data_input_field_id INTEGER DEFAULT 0, data_template_data_id INTEGER DEFAULT 0, t_value TEXT DEFAULT '', value TEXT DEFAULT '', PRIMARY KEY (data_input_field_id, data_template_data_id))",
		"CREATE TABLE snmp_query (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', description TEXT DEFAULT '', xml_path TEXT DEFAULT '', data_input_id INTEGER DEFAULT 0)",
		"CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', snmp_query_id INTEGER DEFAULT 0, name TEXT DEFAULT '', graph_template_id INTEGER DEFAULT 0)",
		"CREATE TABLE snmp_query_graph_rrd (snmp_query_graph_id INTEGER DEFAULT 0, data_template_id INTEGER DEFAULT 0, data_template_rrd_id INTEGER DEFAULT 0, snmp_field_name TEXT DEFAULT '', PRIMARY KEY (snmp_query_graph_id, data_template_id, data_template_rrd_id))",
		"CREATE TABLE snmp_query_graph_sv (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', snmp_query_graph_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, field_name TEXT DEFAULT '', text TEXT DEFAULT '')",
		"CREATE TABLE snmp_query_graph_rrd_sv (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', snmp_query_graph_id INTEGER DEFAULT 0, data_template_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, field_name TEXT DEFAULT '', text TEXT DEFAULT '')",
		"CREATE TABLE cdef (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', system INTEGER DEFAULT 0, name TEXT DEFAULT '')",
		"CREATE TABLE cdef_items (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', cdef_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, type INTEGER DEFAULT 0, value TEXT DEFAULT '')",
		"CREATE TABLE vdef (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '')",
		"CREATE TABLE vdef_items (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', vdef_id INTEGER DEFAULT 0, sequence INTEGER DEFAULT 0, type INTEGER DEFAULT 0, value TEXT DEFAULT '')",
		"CREATE TABLE graph_templates_gprint (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', gprint_text TEXT DEFAULT '')",
		"CREATE TABLE colors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT DEFAULT '', hex TEXT DEFAULT '', read_only TEXT DEFAULT '')",
	);

	foreach ($schema as $ddl) {
		$pdo->exec($ddl);
	}

	$pdo->exec("INSERT INTO version (cacti) VALUES ('1.2.32')");

	$csrfSecret = bin2hex(random_bytes(32));
	$settings   = array(
		'csrf_secret'          => $csrfSecret,
		'log_destination'      => '1',
		'log_verbosity'        => '5',
		'path_cactilog'        => $stageDir . '/log/cacti.log',
		'poller_interval'      => '300',
		'default_image_format' => '3',
		'default_graph_height' => '200',
		'default_graph_width'  => '700',
		'num_rows_table'       => '30',
		'date_format'          => '1',
	);

	$stmt = $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
	foreach ($settings as $name => $value) {
		$stmt->execute(array($name, $value));
	}

	/* Seed Data Source Profiles. */
	$profileStmt = $pdo->prepare('INSERT INTO data_source_profiles (id, hash, name, `default`) VALUES (?, ?, ?, ?)');
	$profileStmt->execute(array(1, str_repeat('1', 32), 'System Default', 'on'));
	$profileStmt->execute(array(2, str_repeat('5', 32), 'High <Collection>', ''));

	/* Seed Devices with SNMP credentials and a CSV formula payload in description. */
	$hostStmt = $pdo->prepare(
		'INSERT INTO host (id, description, hostname, snmp_community, snmp_version, snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
	);
	$hostStmt->execute(array(1, 'core-router', '192.0.2.10', 'secret-community-123', 3, 'netmon', 'secret-auth-pass-456', 'SHA', 'secret-priv-pass-789', 'AES', 3));
	$hostStmt->execute(array(2, "=cmd|'/C calc'!A0", '192.0.2.11', 'other-community-999', 2, '', '', '', '', '', 3));

	/* Seed Graph Templates and items for orphan removal and XSS preview escaping checks. */
	$tplHash    = str_repeat('a', 32);
	$copyHash   = str_repeat('b', 32);
	$keptHash   = str_repeat('1', 32);
	$dropped    = str_repeat('2', 32);

	$tplStmt = $pdo->prepare('INSERT INTO graph_templates (id, hash, name) VALUES (?, ?, ?)');
	$tplStmt->execute(array(1, $tplHash, 'Traffic'));
	$tplStmt->execute(array(2, $copyHash, 'Traffic Copy'));
	$pdo->exec('INSERT INTO graph_templates_graph (id, graph_template_id, local_graph_id, title) VALUES (1, 1, 0, \'Traffic\')');

	$itemStmt = $pdo->prepare(
		'INSERT INTO graph_templates_item (id, hash, graph_template_id, local_graph_id, local_graph_template_item_id, graph_type_id, text_format, value, sequence) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
	);
	$itemStmt->execute(array(1, $keptHash, 1, 0, 0, 4, 'kept', '', 1));
	$itemStmt->execute(array(2, '', 1, 0, 0, 1, 'hashless', '', 2));
	$itemStmt->execute(array(3, $dropped, 1, 0, 0, 4, 'dropped <script>alert("orphan")</script>', '', 3));
	$itemStmt->execute(array(10, '', 1, 5, 1, 4, 'kept', '', 1));
	$itemStmt->execute(array(13, '', 1, 5, 3, 4, 'dropped', '', 2));
	$itemStmt->execute(array(11, '', 2, 6, 99, 4, 'other-graph', '', 1));
	$itemStmt->execute(array(12, $dropped, 2, 0, 0, 4, 'copy-template', '', 1));

	/* Seed Data Query with XML metacharacters in snmp_field_name for export escaping checks. */
	$pdo->prepare('INSERT INTO data_input (id, hash, name, type_id) VALUES (?, ?, ?, ?)')
		->execute(array(1, str_repeat('9', 32), 'Get SNMP Data (Indexed)', 3));
	$pdo->prepare('INSERT INTO data_template (id, hash, name) VALUES (?, ?, ?)')
		->execute(array(3, str_repeat('3', 32), 'Interface Traffic'));
	$pdo->prepare('INSERT INTO data_template_rrd (id, hash, data_template_id, data_source_name) VALUES (?, ?, ?, ?)')
		->execute(array(4, str_repeat('4', 32), 3, 'traffic_in'));
	$pdo->prepare('INSERT INTO snmp_query (id, hash, name, description, xml_path, data_input_id) VALUES (?, ?, ?, ?, ?, ?)')
		->execute(array(1, str_repeat('6', 32), 'Interfaces', 'SNMP Interfaces', '<path_cacti>/resource/snmp_queries/interface.xml', 1));
	$pdo->prepare('INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (?, ?, ?, ?, ?)')
		->execute(array(2, str_repeat('7', 32), 1, 'In/Out Bits', 1));

	$dqRrdStmt = $pdo->prepare('INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (?, ?, ?, ?)');
	$dqRrdStmt->execute(array(2, 3, 4, 'ifIn<Octets>&x'));

	return $pdo;
}

function _ie_e2e_setup() {
	$repoRoot = _ie_e2e_repo_root();
	$stageDir = sys_get_temp_dir() . '/cacti-ie-e2e-' . bin2hex(random_bytes(6));

	$dirs = array(
		'include',
		'lib',
		'cli',
		'log',
		'sessions',
		'scripts',
		'resource/snmp_queries',
		'plugins/demo/scripts',
		'lib/myresource',
	);

	foreach ($dirs as $dir) {
		if (!mkdir($stageDir . '/' . $dir, 0700, true)) {
			throw new RuntimeException('failed to create staging directory ' . $dir);
		}
	}

	$keypair = _ie_e2e_generate_keypair();
	$dbPath  = $stageDir . '/cacti_e2e.sqlite';
	$pdo     = _ie_e2e_seed_sqlite($dbPath, $stageDir);

	_ie_e2e_stage_import_lib($repoRoot, $stageDir, $keypair['public_key']);

	/* Staging bootstrap shims that delegate to the shared harness router. */
	file_put_contents(
		$stageDir . '/include/auth.php',
		"<?php\ndefine('CACTI_IE_E2E_BOOTSTRAP_MODE', 'web');\nrequire getenv('CACTI_IE_E2E_ROUTER');\n"
	);

	file_put_contents(
		$stageDir . '/include/cli_check.php',
		"<?php\nif (php_sapi_name() !== 'cli') { http_response_code(404); exit; }\ndefine('CACTI_CLI_ONLY', true);\ndefine('CACTI_IE_E2E_BOOTSTRAP_MODE', 'cli');\nrequire getenv('CACTI_IE_E2E_ROUTER');\n"
	);

	file_put_contents(
		$stageDir . '/include/top_header.php',
		"<?php\necho \"<!DOCTYPE html><html><head><title>Cacti E2E</title></head><body>\\n\";\n"
	);

	file_put_contents(
		$stageDir . '/include/bottom_footer.php',
		"<?php\necho \"\\n</body></html>\\n\";\n"
	);

	file_put_contents($stageDir . '/include/global_session.php', "<?php\n");

	/* Pass-through proxies for unchanged repository libraries included via ./lib/. */
	foreach (array('export.php', 'xml.php', 'vdef.php') as $libFile) {
		file_put_contents(
			$stageDir . '/lib/' . $libFile,
			"<?php\nrequire_once getenv('CACTI_IE_E2E_REPO') . '/lib/" . $libFile . "';\n"
		);
	}

	/* Lightweight stubs for auxiliary runtime libraries unrelated to import/export logic. */
	file_put_contents(
		$stageDir . '/lib/utility.php',
		"<?php\nif (!function_exists('update_replication_crc')) { function update_replication_crc(\$poller_id, \$variable) {} }\n"
	);

	file_put_contents(
		$stageDir . '/lib/template.php',
		"<?php\nif (!function_exists('retemplate_graphs')) { function retemplate_graphs(\$graph_template_id, \$local_graph_id = 0, \$sequence_only = false) {} }\n"
	);

	$emptyLibs = array(
		'poller.php',
		'api_automation.php',
		'api_data_source.php',
		'api_device.php',
		'api_graph.php',
		'api_tree.php',
		'data_query.php',
		'html_tree.php',
		'ping.php',
		'reports.php',
		'snmp.php',
	);

	foreach ($emptyLibs as $stubLib) {
		file_put_contents($stageDir . '/lib/' . $stubLib, "<?php\n");
	}

	/* Stage verbatim copies of the real CLI scripts so __DIR__ resolves ../include/cli_check.php cleanly. */
	copy($repoRoot . '/cli/import_template.php', $stageDir . '/cli/import_template.php');
	copy($repoRoot . '/cli/import_package.php', $stageDir . '/cli/import_package.php');

	return array(
		'repo'       => $repoRoot,
		'stage'      => $stageDir,
		'db_path'    => $dbPath,
		'pdo'        => $pdo,
		'key'        => $keypair['key'],
		'public_key' => $keypair['public_key'],
		'env'        => array_merge($_ENV, array(
			'CACTI_IE_E2E_REPO'   => $repoRoot,
			'CACTI_IE_E2E_STAGE'  => $stageDir,
			'CACTI_IE_E2E_DB'     => $dbPath,
			'CACTI_IE_E2E_ROUTER' => _ie_e2e_router_path(),
		)),
	);
}

function _ie_e2e_start_server(array $ctx) {
	$port   = _ie_e2e_find_free_port();
	$phpBin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
	$argv   = array(
		$phpBin,
		'-d',
		'display_errors=0',
		'-d',
		'log_errors=1',
		'-S',
		'127.0.0.1:' . $port,
		'-t',
		$ctx['stage'],
		_ie_e2e_router_path(),
	);

	$descriptors = array(
		0 => array('pipe', 'r'),
		1 => array('pipe', 'w'),
		2 => array('pipe', 'w'),
	);

	$proc = proc_open($argv, $descriptors, $pipes, $ctx['stage'], $ctx['env']);
	if (!is_resource($proc)) {
		throw new RuntimeException('proc_open failed for php -S');
	}

	$deadline = microtime(true) + 5.0;
	$ready    = false;
	set_error_handler(function () {
		return true;
	});
	try {
		while (microtime(true) < $deadline) {
			$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
			if ($probe !== false) {
				fclose($probe);
				$ready = true;
				break;
			}
			usleep(50000);
		}
	} finally {
		restore_error_handler();
	}

	if (!$ready) {
		$stderr = stream_get_contents($pipes[2]);
		proc_terminate($proc, 9);
		foreach ($pipes as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
		proc_close($proc);
		throw new RuntimeException('php -S failed to start on port ' . $port . ': ' . trim((string) $stderr));
	}

	return array(
		'proc'  => $proc,
		'port'  => $port,
		'pipes' => $pipes,
	);
}

function _ie_e2e_stop_server($server) {
	if (!is_array($server) || empty($server['proc'])) {
		return;
	}

	if (is_resource($server['proc'])) {
		proc_terminate($server['proc'], 15);
		foreach ($server['pipes'] as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
		proc_close($server['proc']);
	}
}

function _ie_e2e_rmdir($dir) {
	if (!is_dir($dir)) {
		return;
	}

	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($it as $path) {
		if ($path->isDir() && !$path->isLink()) {
			rmdir($path->getPathname());
		} else {
			unlink($path->getPathname());
		}
	}

	rmdir($dir);
}

function _ie_e2e_cleanup(array $ctx, $server = null, array $tempFiles = array()) {
	_ie_e2e_stop_server($server);

	foreach ($tempFiles as $file) {
		if (is_string($file) && is_file($file)) {
			@unlink($file);
		}
	}

	if (isset($ctx['stage'])) {
		_ie_e2e_rmdir($ctx['stage']);
	}
}

function _ie_e2e_http($port, $method, $path, array $options = array()) {
	$url = 'http://127.0.0.1:' . (int) $port . $path;
	$ch  = curl_init($url);

	curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
	curl_setopt($ch, CURLOPT_HEADER, true);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	curl_setopt($ch, CURLOPT_TIMEOUT, 10);

	if (!empty($options['cookie'])) {
		curl_setopt($ch, CURLOPT_COOKIE, $options['cookie']);
	}

	if (isset($options['multipart'])) {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $options['multipart']);
	} elseif (isset($options['form'])) {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($options['form']));
	}

	$raw = curl_exec($ch);
	if ($raw === false) {
		$err = curl_error($ch);
		unset($ch);
		throw new RuntimeException('curl failed: ' . $err);
	}

	$status     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	unset($ch);

	$rawHeaders = substr($raw, 0, $headerSize);
	$body       = substr($raw, $headerSize);

	$headers = array();
	$cookies = array();
	foreach (preg_split('/\r?\n/', trim($rawHeaders)) as $line) {
		if ($line === '' || strpos($line, 'HTTP/') === 0) {
			continue;
		}
		$pos = strpos($line, ':');
		if ($pos === false) {
			continue;
		}
		$name  = strtolower(trim(substr($line, 0, $pos)));
		$value = trim(substr($line, $pos + 1));
		if (!isset($headers[$name])) {
			$headers[$name] = array();
		}
		$headers[$name][] = $value;

		if ($name === 'set-cookie') {
			$semi = strpos($value, ';');
			$pair = ($semi === false) ? $value : substr($value, 0, $semi);
			$eq   = strpos($pair, '=');
			if ($eq !== false) {
				$cookies[trim(substr($pair, 0, $eq))] = trim(substr($pair, $eq + 1));
			}
		}
	}

	return array(
		'status'  => $status,
		'headers' => $headers,
		'cookies' => $cookies,
		'body'    => (string) $body,
	);
}

function _ie_e2e_cookie_header(array $cookies) {
	$parts = array();
	foreach ($cookies as $k => $v) {
		$parts[] = $k . '=' . $v;
	}

	return implode('; ', $parts);
}

function _ie_e2e_extract_csrf($html) {
	if (preg_match('/name=[\'"]__csrf_magic[\'"][^>]*value=[\'"]([^\'"]+)[\'"]/i', $html, $m)) {
		return $m[1];
	}

	if (preg_match('/var\s+csrfMagicToken\s*=\s*"([^"]+)"/', $html, $m)) {
		return $m[1];
	}

	throw new RuntimeException('could not extract __csrf_magic token from HTML response');
}

function _ie_e2e_last_messages(array $ctx) {
	$file = $ctx['stage'] . '/last_messages.json';
	if (!is_file($file)) {
		return array();
	}

	$decoded = json_decode((string) file_get_contents($file), true);
	return is_array($decoded) ? $decoded : array();
}

function _ie_e2e_log_contents(array $ctx) {
	$file = $ctx['stage'] . '/log/cacti.log';
	return is_file($file) ? (string) file_get_contents($file) : '';
}

function _ie_e2e_run_cli(array $ctx, $scriptRelativePath, array $args) {
	$phpBin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
	$argv   = array_merge(
		array($phpBin, '-d', 'display_errors=stderr', $ctx['stage'] . '/' . $scriptRelativePath),
		$args
	);

	$descriptors = array(
		0 => array('pipe', 'r'),
		1 => array('pipe', 'w'),
		2 => array('pipe', 'w'),
	);

	$proc = proc_open($argv, $descriptors, $pipes, $ctx['stage'], $ctx['env']);
	if (!is_resource($proc)) {
		throw new RuntimeException('proc_open failed for CLI script ' . $scriptRelativePath);
	}

	fclose($pipes[0]);
	$stdout = (string) stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	$exitCode = proc_close($proc);

	return array(
		'exit_code' => $exitCode,
		'stdout'    => $stdout,
		'stderr'    => $stderr,
	);
}

function _ie_e2e_graph_template_xml($name, $depHash) {
	$tplHash  = str_repeat('a', 32);
	$keptHash = str_repeat('1', 32);
	$escaped  = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');

	return "<cacti>\n"
		. "\t<hash_000103{$tplHash}>\n"
		. "\t\t<name>{$escaped}</name>\n"
		. "\t\t<graph>\n"
		. "\t\t\t<t_title></t_title>\n"
		. "\t\t\t<title>{$escaped}</title>\n"
		. "\t\t</graph>\n"
		. "\t\t<items>\n"
		. "\t\t\t<hash_100103{$keptHash}>\n"
		. "\t\t\t\t<graph_type_id>4</graph_type_id>\n"
		. "\t\t\t\t<text_format>kept</text_format>\n"
		. "\t\t\t\t<cdef_id>hash_050103{$depHash}</cdef_id>\n"
		. "\t\t\t\t<sequence>1</sequence>\n"
		. "\t\t\t</hash_100103{$keptHash}>\n"
		. "\t\t</items>\n"
		. "\t</hash_000103{$tplHash}>\n"
		. "</cacti>\n";
}

function _ie_e2e_host_template_xml($name) {
	$hash    = str_repeat('c', 32);
	$escaped = htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8');

	return "<cacti>\n"
		. "\t<hash_020103{$hash}>\n"
		. "\t\t<name>{$escaped}</name>\n"
		. "\t\t<graph_templates></graph_templates>\n"
		. "\t\t<data_queries></data_queries>\n"
		. "\t</hash_020103{$hash}>\n"
		. "</cacti>\n";
}

/* ---- Live HTTP E2E tests ---- */

test('package_import.php enforces POST and CSRF gates and HTML-escapes preview output over live HTTP', function () {
	$ctx       = _ie_e2e_setup();
	$server    = _ie_e2e_start_server($ctx);
	$tempFiles = array();

	try {
		$xssPayload = 'Evil <script>alert("pkg")</script> Author';
		$pkgFile    = _ie_e2e_build_signed_package(
			$ctx['key'],
			$ctx['public_key'],
			array(
				'scripts/ss_session.php' => "<?php\n// session package script\n",
				'Demo.xml'               => _ie_e2e_host_template_xml('Device <script>alert("tpl")</script>'),
			),
			array(
				'name'   => 'Session Demo',
				'author' => $xssPayload,
				'class'  => 'linux',
			)
		);
		$tempFiles[] = $pkgFile;

		/* 1. GET form to obtain a real session cookie and __csrf_magic token. */
		$formResp = _ie_e2e_http($server['port'], 'GET', '/package_import.php');
		expect($formResp['status'])->toBe(200)
			->and($formResp['cookies'])->toHaveKey('Cacti');

		$cookie = _ie_e2e_cookie_header($formResp['cookies']);
		expect(_ie_e2e_extract_csrf($formResp['body']))->not->toBe('');

		/* 2. POST without cookies or a CSRF token fails closed at csrf_check(). */
		$noCookieResp = _ie_e2e_http($server['port'], 'POST', '/package_import.php', array(
			'form' => array(
				'action'                => 'save',
				'save_component_import' => '1',
				'data_source_profile'   => '1',
			),
		));
		expect($noCookieResp['status'])->toBe(302)
			->and(is_file($ctx['stage'] . '/scripts/ss_session.php'))->toBeFalse();

		/* 3. POST with session cookie but missing CSRF token fails closed at csrf_check(). */
		$noCsrfResp = _ie_e2e_http($server['port'], 'POST', '/package_import.php', array(
			'cookie'    => $cookie,
			'multipart' => array(
				'action'                => 'save',
				'save_component_import' => '1',
				'data_source_profile'   => '1',
				'preview_only'          => '',
				'import_file'           => new CURLFile($pkgFile, 'application/gzip', 'demo.xml.gz'),
			),
		));
		expect($noCsrfResp['status'])->toBe(302)
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('csrf_timeout')
			->and(is_file($ctx['stage'] . '/scripts/ss_session.php'))->toBeFalse();

		/* Re-fetch CSRF token because csrf_error_callback() regenerates the session id. */
		$formResp2  = _ie_e2e_http($server['port'], 'GET', '/package_import.php');
		$cookie2    = _ie_e2e_cookie_header($formResp2['cookies']);
		$csrfToken2 = _ie_e2e_extract_csrf($formResp2['body']);

		/* 4. Valid CSRF POST preview stores package in session and HTML-escapes rendered fields. */
		$previewResp = _ie_e2e_http($server['port'], 'POST', '/package_import.php', array(
			'cookie'    => $cookie2,
			'multipart' => array(
				'__csrf_magic'          => $csrfToken2,
				'action'                => 'save',
				'save_component_import' => '1',
				'data_source_profile'   => '1',
				'preview_only'          => 'on',
				'import_file'           => new CURLFile($pkgFile, 'application/gzip', 'demo.xml.gz'),
			),
		));

		expect($previewResp['status'])->toBe(200)
			->and($previewResp['body'])->not->toContain('<script>alert("pkg")</script>')
			->and($previewResp['body'])->not->toContain('<script>alert("tpl")</script>')
			->and($previewResp['body'])->toContain('&lt;script&gt;alert(&quot;pkg&quot;)&lt;/script&gt;')
			->and($previewResp['body'])->toContain('&lt;script&gt;alert(&quot;tpl&quot;)&lt;/script&gt;')
			->and(is_file($ctx['stage'] . '/scripts/ss_session.php'))->toBeFalse();

		/* 5. GET save against the session-cached package is rejected with 405 Allow: POST. */
		$getSaveResp = _ie_e2e_http(
			$server['port'],
			'GET',
			'/package_import.php?action=save&save_component_import=1&data_source_profile=1&preview_only=',
			array('cookie' => $cookie2)
		);

		expect($getSaveResp['status'])->toBe(405)
			->and($getSaveResp['headers']['allow'][0])->toBe('POST')
			->and(is_file($ctx['stage'] . '/scripts/ss_session.php'))->toBeFalse();

		/* 6. Valid CSRF POST save imports the session-cached package and writes the script. */
		$postSaveResp = _ie_e2e_http($server['port'], 'POST', '/package_import.php', array(
			'cookie' => $cookie2,
			'form'   => array(
				'__csrf_magic'          => $csrfToken2,
				'action'                => 'save',
				'save_component_import' => '1',
				'data_source_profile'   => '1',
				'preview_only'          => '',
			),
		));

		expect($postSaveResp['status'])->toBe(302)
			->and($postSaveResp['headers']['location'][0])->toBe('package_import.php')
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('import_success')
			->and(is_file($ctx['stage'] . '/scripts/ss_session.php'))->toBeTrue();
	} finally {
		_ie_e2e_cleanup($ctx, $server, $tempFiles);
	}
});

test('package_import.php confines extracted files to scripts and resource and rejects tampered signature lines', function () {
	$ctx       = _ie_e2e_setup();
	$server    = _ie_e2e_start_server($ctx);
	$tempFiles = array();

	try {
		$formResp  = _ie_e2e_http($server['port'], 'GET', '/package_import.php');
		expect($formResp['status'])->toBe(200);
		$cookie    = _ie_e2e_cookie_header($formResp['cookies']);
		$csrfToken = _ie_e2e_extract_csrf($formResp['body']);
		expect($csrfToken)->not->toBe('');

		/* 1. Package mixing valid scripts/resource files with out-of-root paths. */
		$confinedPkg = _ie_e2e_build_signed_package(
			$ctx['key'],
			$ctx['public_key'],
			array(
				'scripts/ss_e2e_ok.php'        => "<?php\n// ok script\n",
				'resource/snmp_queries/ok.xml' => "<interface/>\n",
				'plugins/demo/scripts/evil.php' => "<?php\n// must not be written\n",
				'lib/myresource/evil.php'      => "<?php\n// must not be written\n",
				'Demo.xml'                     => _ie_e2e_host_template_xml('Linux Server'),
			),
			array('name' => 'Confined Pkg', 'class' => 'linux')
		);
		$tempFiles[] = $confinedPkg;

		$importResp = _ie_e2e_http($server['port'], 'POST', '/package_import.php', array(
			'cookie'    => $cookie,
			'multipart' => array(
				'__csrf_magic'          => $csrfToken,
				'action'                => 'save',
				'save_component_import' => '1',
				'data_source_profile'   => '1',
				'preview_only'          => '',
				'import_file'           => new CURLFile($confinedPkg, 'application/gzip', 'confined.xml.gz'),
			),
		));

		$hostTemplateClass = $ctx['pdo']->query("SELECT class FROM host_template WHERE name = 'Linux Server'")->fetchColumn();

		expect($importResp['status'])->toBe(302)
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('import_success')
			->and(is_file($ctx['stage'] . '/scripts/ss_e2e_ok.php'))->toBeTrue()
			->and(is_file($ctx['stage'] . '/resource/snmp_queries/ok.xml'))->toBeTrue()
			->and(is_file($ctx['stage'] . '/plugins/demo/scripts/evil.php'))->toBeFalse()
			->and(is_file($ctx['stage'] . '/lib/myresource/evil.php'))->toBeFalse()
			->and(_ie_e2e_log_contents($ctx))->toContain('outside the scripts and resource directories: plugins/demo/scripts/evil.php')
			->and(_ie_e2e_log_contents($ctx))->toContain('outside the scripts and resource directories: lib/myresource/evil.php')
			->and($hostTemplateClass)->toBe('linux');

		/* 2. Signed package with extra markup on the <signature> line is refused. */
		$tamperedPkg = _ie_e2e_build_signed_package(
			$ctx['key'],
			$ctx['public_key'],
			array('scripts/ss_tampered.php' => "<?php\n// tampered\n"),
			array('name' => 'Tampered Pkg'),
			function ($xml) {
				return str_replace('   <signature>', '   <class>other</class><signature>', $xml);
			}
		);
		$tempFiles[] = $tamperedPkg;

		$tamperedResp = _ie_e2e_http($server['port'], 'POST', '/package_import.php', array(
			'cookie'    => $cookie,
			'multipart' => array(
				'__csrf_magic'          => $csrfToken,
				'action'                => 'save',
				'save_component_import' => '1',
				'data_source_profile'   => '1',
				'preview_only'          => '',
				'import_file'           => new CURLFile($tamperedPkg, 'application/gzip', 'tampered.xml.gz'),
			),
		));

		expect($tamperedResp['status'])->toBe(302)
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('import_fail')
			->and(is_file($ctx['stage'] . '/scripts/ss_tampered.php'))->toBeFalse()
			->and(_ie_e2e_log_contents($ctx))->toContain('Package signature line is not valid');

		/* 3. Package signed with an untrusted key is rejected before import. */
		$untrusted    = _ie_e2e_generate_keypair();
		$untrustedPkg = _ie_e2e_build_signed_package(
			$untrusted['key'],
			$untrusted['public_key'],
			array('scripts/ss_untrusted.php' => "<?php\n// untrusted\n"),
			array('name' => 'Untrusted Pkg')
		);
		$tempFiles[] = $untrustedPkg;

		$untrustedResp = _ie_e2e_http($server['port'], 'POST', '/package_import.php', array(
			'cookie'    => $cookie,
			'multipart' => array(
				'__csrf_magic'          => $csrfToken,
				'action'                => 'save',
				'save_component_import' => '1',
				'data_source_profile'   => '1',
				'preview_only'          => '',
				'import_file'           => new CURLFile($untrustedPkg, 'application/gzip', 'untrusted.xml.gz'),
			),
		));

		expect($untrustedResp['status'])->toBe(302)
			->and($untrustedResp['headers']['location'][0])->toBe('package_import.php?package_location=0')
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('verify_warning')
			->and(is_file($ctx['stage'] . '/scripts/ss_untrusted.php'))->toBeFalse();
	} finally {
		_ie_e2e_cleanup($ctx, $server, $tempFiles);
	}
});

test('templates_import.php enforces CSRF, escapes preview HTML, preserves dependencies, scopes orphan deletion, and reports failed imports', function () {
	$ctx       = _ie_e2e_setup();
	$server    = _ie_e2e_start_server($ctx);
	$tempFiles = array();

	try {
		$unmetCdefHash = str_repeat('e', 32);
		$tplXmlFile    = tempnam(sys_get_temp_dir(), 'cacti-e2e-tpl-');
		file_put_contents($tplXmlFile, _ie_e2e_graph_template_xml('Traffic <script>alert("tpl")</script>', $unmetCdefHash));
		$tempFiles[] = $tplXmlFile;

		$badXmlFile = tempnam(sys_get_temp_dir(), 'cacti-e2e-bad-');
		file_put_contents($badXmlFile, '<cacti><not-closed>');
		$tempFiles[] = $badXmlFile;

		$formResp  = _ie_e2e_http($server['port'], 'GET', '/templates_import.php');
		expect($formResp['status'])->toBe(200);
		$cookie = _ie_e2e_cookie_header($formResp['cookies']);
		expect(_ie_e2e_extract_csrf($formResp['body']))->not->toBe('');

		/* 1. Missing CSRF token on POST is rejected before import runs. */
		$noCsrfResp = _ie_e2e_http($server['port'], 'POST', '/templates_import.php', array(
			'cookie'    => $cookie,
			'multipart' => array(
				'action'                     => 'save',
				'save_component_import'      => '1',
				'import_data_source_profile' => '1',
				'preview_only'               => 'false',
				'remove_orphans'             => 'on',
				'import_file'                => new CURLFile($tplXmlFile, 'application/xml', 'traffic.xml'),
			),
		));

		$itemCountAfterBlocked = (int) $ctx['pdo']->query('SELECT COUNT(*) FROM graph_templates_item')->fetchColumn();
		expect($noCsrfResp['status'])->toBe(302)
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('csrf_timeout')
			->and($itemCountAfterBlocked)->toBe(7);

		$formResp2  = _ie_e2e_http($server['port'], 'GET', '/templates_import.php');
		$cookie2    = _ie_e2e_cookie_header($formResp2['cookies']);
		$csrfToken2 = _ie_e2e_extract_csrf($formResp2['body']);

		/* 2. Preview renders HTML-escaped template/orphan text and populates Dependencies column without mutating SQLite. */
		$previewResp = _ie_e2e_http($server['port'], 'POST', '/templates_import.php?preview_only=true', array(
			'cookie'    => $cookie2,
			'multipart' => array(
				'__csrf_magic'               => $csrfToken2,
				'action'                     => 'save',
				'save_component_import'      => '1',
				'import_data_source_profile' => '1',
				'preview_only'               => 'true',
				'remove_orphans'             => 'on',
				'import_file'                => new CURLFile($tplXmlFile, 'application/xml', 'traffic.xml'),
			),
		));

		$itemCountAfterPreview = (int) $ctx['pdo']->query('SELECT COUNT(*) FROM graph_templates_item')->fetchColumn();
		expect($previewResp['status'])->toBe(200)
			->and($previewResp['body'])->not->toContain('<script>alert("tpl")</script>')
			->and($previewResp['body'])->not->toContain('<script>alert("orphan")</script>')
			->and($previewResp['body'])->toContain('&lt;script&gt;alert(&quot;tpl&quot;)&lt;/script&gt;')
			->and($previewResp['body'])->toContain('&lt;script&gt;alert(&quot;orphan&quot;)&lt;/script&gt;')
			->and($previewResp['body'])->toContain('Unmet: 1')
			->and($itemCountAfterPreview)->toBe(7);

		/* 3. Real import with remove_orphans=on deletes only template 1's dropped hashed item and its graph item. */
		$importResp = _ie_e2e_http($server['port'], 'POST', '/templates_import.php', array(
			'cookie'    => $cookie2,
			'multipart' => array(
				'__csrf_magic'               => $csrfToken2,
				'action'                     => 'save',
				'save_component_import'      => '1',
				'import_data_source_profile' => '1',
				'preview_only'               => 'false',
				'remove_orphans'             => 'on',
				'import_file'                => new CURLFile($tplXmlFile, 'application/xml', 'traffic.xml'),
			),
		));

		$remainingIds = array_map(
			'intval',
			$ctx['pdo']->query('SELECT id FROM graph_templates_item ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
		);
		expect($importResp['status'])->toBe(302)
			->and($importResp['headers']['location'][0])->toBe('templates_import.php')
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('import_success')
			->and($remainingIds)->toBe(array(1, 2, 10, 11, 12));

		/* 4. Failed XML import raises import_fail instead of import_success. */
		$failResp = _ie_e2e_http($server['port'], 'POST', '/templates_import.php', array(
			'cookie'    => $cookie2,
			'multipart' => array(
				'__csrf_magic'               => $csrfToken2,
				'action'                     => 'save',
				'save_component_import'      => '1',
				'import_data_source_profile' => '1',
				'preview_only'               => 'false',
				'import_file'                => new CURLFile($badXmlFile, 'application/xml', 'broken.xml'),
			),
		));

		$messages = _ie_e2e_last_messages($ctx);
		expect($failResp['status'])->toBe(302)
			->and($failResp['headers']['location'][0])->toBe('templates_import.php')
			->and($messages)->toHaveKey('import_fail')
			->and(_ie_e2e_log_contents($ctx))->toContain('ERROR: Import failed for XML file broken.xml!');
	} finally {
		_ie_e2e_cleanup($ctx, $server, $tempFiles);
	}
});

test('templates_export.php enforces CSRF, rejects invalid export types, and escapes exported XML and HTML previews', function () {
	$ctx    = _ie_e2e_setup();
	$server = _ie_e2e_start_server($ctx);

	try {
		$formResp  = _ie_e2e_http($server['port'], 'GET', '/templates_export.php');
		expect($formResp['status'])->toBe(200);
		$cookie = _ie_e2e_cookie_header($formResp['cookies']);
		expect(_ie_e2e_extract_csrf($formResp['body']))->not->toBe('');

		/* 1. POST without CSRF token fails closed. */
		$noCsrfResp = _ie_e2e_http($server['port'], 'POST', '/templates_export.php', array(
			'cookie' => $cookie,
			'form'   => array(
				'action'                => 'save',
				'save_component_export' => '1',
				'export_type'           => 'data_query',
				'export_item_id'        => '1',
				'output_format'         => '3',
			),
		));
		expect($noCsrfResp['status'])->toBe(302)
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('csrf_timeout');

		$formResp2  = _ie_e2e_http($server['port'], 'GET', '/templates_export.php');
		$cookie2    = _ie_e2e_cookie_header($formResp2['cookies']);
		$csrfToken2 = _ie_e2e_extract_csrf($formResp2['body']);

		/* 2. Unknown export_type is rejected before building XML. */
		$badTypeResp = _ie_e2e_http($server['port'], 'POST', '/templates_export.php', array(
			'cookie' => $cookie2,
			'form'   => array(
				'__csrf_magic'          => $csrfToken2,
				'action'                => 'save',
				'save_component_export' => '1',
				'export_type'           => 'nonexistent_type',
				'export_item_id'        => '1',
				'output_format'         => '3',
			),
		));
		expect($badTypeResp['status'])->toBe(302)
			->and($badTypeResp['headers']['location'][0])->toBe('templates_export.php')
			->and(_ie_e2e_last_messages($ctx))->toHaveKey('export_type')
			->and($badTypeResp['body'])->toBe('');

		/* 3. Valid Data Query export encodes XML metacharacters in snmp_field_name. */
		$xmlResp = _ie_e2e_http($server['port'], 'POST', '/templates_export.php', array(
			'cookie' => $cookie2,
			'form'   => array(
				'__csrf_magic'          => $csrfToken2,
				'action'                => 'save',
				'save_component_export' => '1',
				'export_type'           => 'data_query',
				'export_item_id'        => '1',
				'output_format'         => '3',
			),
		));

		$parsedXml = simplexml_load_string($xmlResp['body']);
		expect($xmlResp['status'])->toBe(200)
			->and($xmlResp['headers']['content-disposition'][0])->toContain('cacti_data_query_interfaces.xml')
			->and($parsedXml)->not->toBeFalse()
			->and((string) $parsedXml->xpath('//snmp_field_name')[0])->toBe('ifIn<Octets>&x');

		/* 4. Browser HTML output (format 1) HTML-escapes the XML payload inside <pre>. */
		$htmlResp = _ie_e2e_http($server['port'], 'POST', '/templates_export.php', array(
			'cookie' => $cookie2,
			'form'   => array(
				'__csrf_magic'          => $csrfToken2,
				'action'                => 'save',
				'save_component_export' => '1',
				'export_type'           => 'data_query',
				'export_item_id'        => '1',
				'output_format'         => '1',
			),
		));

		expect($htmlResp['status'])->toBe(200)
			->and($htmlResp['body'])->toContain('<pre>')
			->and($htmlResp['body'])->not->toContain('<snmp_field_name>')
			->and($htmlResp['body'])->toContain('&lt;snmp_field_name&gt;');
	} finally {
		_ie_e2e_cleanup($ctx, $server);
	}
});

test('host.php strips SNMP credential columns from device CSV export and gates mutating actions to POST', function () {
	$ctx    = _ie_e2e_setup();
	$server = _ie_e2e_start_server($ctx);

	try {
		/* 1. GET to a POST-gated host.php mutation returns 405 Allow: POST. */
		$reindexResp = _ie_e2e_http($server['port'], 'GET', '/host.php?action=reindex&host_id=1');
		expect($reindexResp['status'])->toBe(405)
			->and($reindexResp['headers']['allow'][0])->toBe('POST');

		/* 2. Device CSV export omits SNMP credential columns and secret values and neutralizes formula cells. */
		$exportResp = _ie_e2e_http($server['port'], 'GET', '/host.php?action=export');
		expect($exportResp['status'])->toBe(200)
			->and($exportResp['headers']['content-disposition'][0])->toContain('attachment; filename=cacti-devices-');

		$lines = explode("\n", trim($exportResp['body']));
		$rows  = array();
		foreach ($lines as $line) {
			$rows[] = str_getcsv($line, ',', '"', '');
		}

		$header = $rows[0];
		expect($header)->toContain('id')
			->and($header)->toContain('description')
			->and($header)->toContain('hostname')
			->and($header)->toContain('snmp_username')
			->and($header)->not->toContain('snmp_community')
			->and($header)->not->toContain('snmp_password')
			->and($header)->not->toContain('snmp_priv_passphrase')
			->and($exportResp['body'])->not->toContain('secret-community-123')
			->and($exportResp['body'])->not->toContain('secret-auth-pass-456')
			->and($exportResp['body'])->not->toContain('secret-priv-pass-789')
			->and($exportResp['body'])->not->toContain('other-community-999');

		$descIdx = array_search('description', $header, true);
		expect($descIdx)->not->toBeFalse();

		$descriptions = array();
		for ($i = 1; $i < count($rows); $i++) {
			$descriptions[] = $rows[$i][$descIdx];
		}

		expect($descriptions)->toContain('core-router')
			->and($descriptions)->toContain("'=cmd|'/C calc'!A0");
	} finally {
		_ie_e2e_cleanup($ctx, $server);
	}
});

/* ---- Real CLI subprocess E2E tests ---- */

test('cli/import_template.php handles valid imports, text previews, profile flag precedence, and rejected flags/files', function () {
	$ctx       = _ie_e2e_setup();
	$tempFiles = array();

	try {
		$validXml = tempnam(sys_get_temp_dir(), 'cacti-e2e-cli-tpl-');
		file_put_contents($validXml, _ie_e2e_host_template_xml('CLI Host Template'));
		$tempFiles[] = $validXml;

		$badXml = tempnam(sys_get_temp_dir(), 'cacti-e2e-cli-bad-');
		file_put_contents($badXml, '<cacti><broken');
		$tempFiles[] = $badXml;

		/* 1. --help includes newline before --replace-svalues. */
		$help = _ie_e2e_run_cli($ctx, 'cli/import_template.php', array('--help'));
		expect($help['exit_code'])->toBe(0)
			->and($help['stdout'])->toContain('in the new version of the template.' . PHP_EOL . '    --replace-svalues');

		/* 2. Unknown flag interpolates the actual argument name and exits non-zero. */
		$bogus = _ie_e2e_run_cli($ctx, 'cli/import_template.php', array('--bogus-flag'));
		expect($bogus['exit_code'])->toBe(1)
			->and($bogus['stdout'])->toContain('ERROR: Invalid Argument: (--bogus-flag)');

		/* 3. Missing file exits non-zero. */
		$missing = _ie_e2e_run_cli($ctx, 'cli/import_template.php', array('--filename=' . $ctx['stage'] . '/missing.xml'));
		expect($missing['exit_code'])->toBe(1)
			->and($missing['stdout'])->toContain('is not readable, or does not exist');

		/* 4. --preview prints CLI text preview (not HTML) and does not write to SQLite. */
		$preview = _ie_e2e_run_cli($ctx, 'cli/import_template.php', array('--filename=' . $validXml, '--preview'));
		$countAfterPreview = (int) $ctx['pdo']->query("SELECT COUNT(*) FROM host_template WHERE name = 'CLI Host Template'")->fetchColumn();
		expect($preview['exit_code'])->toBe(0)
			->and($preview['stdout'])->toContain('Import Preview Results')
			->and($preview['stdout'])->toContain('[preview]')
			->and($preview['stdout'])->not->toContain('<table')
			->and($countAfterPreview)->toBe(0);

		/* 5. Combining --with-profile and --profile-id=2 warns, keeps profile 2, and imports the template. */
		$import = _ie_e2e_run_cli($ctx, 'cli/import_template.php', array('--filename=' . $validXml, '--with-profile', '--profile-id=2'));
		$countAfterImport = (int) $ctx['pdo']->query("SELECT COUNT(*) FROM host_template WHERE name = 'CLI Host Template'")->fetchColumn();
		expect($import['exit_code'])->toBe(0)
			->and($import['stdout'])->toContain("Ignoring '--with-profile'")
			->and($import['stdout'])->not->toContain('FATAL')
			->and($countAfterImport)->toBe(1);

		/* 6. Malformed XML exits non-zero with validation error. */
		$failed = _ie_e2e_run_cli($ctx, 'cli/import_template.php', array('--filename=' . $badXml));
		expect($failed['exit_code'])->toBe(1)
			->and($failed['stdout'])->toContain('ERROR: Template XML validation failed');
	} finally {
		_ie_e2e_cleanup($ctx, null, $tempFiles);
	}
});

test('cli/import_package.php enforces flag validation, destination confinement, signature line rules, and package class propagation', function () {
	$ctx       = _ie_e2e_setup();
	$tempFiles = array();

	try {
		$pkgFile = _ie_e2e_build_signed_package(
			$ctx['key'],
			$ctx['public_key'],
			array(
				'scripts/ss_cli_ok.php'             => "<?php\n// cli ok\n",
				'resource/snmp_queries/cli_ok.xml'  => "<interface/>\n",
				'plugins/demo/scripts/cli_evil.php' => "<?php\n// cli evil\n",
				'lib/myresource/cli_evil.php'       => "<?php\n// cli evil\n",
				'CliDevice.xml'                     => _ie_e2e_host_template_xml('CLI Linux Device'),
			),
			array('name' => 'CLI Demo', 'class' => 'linux')
		);
		$tempFiles[] = $pkgFile;

		$tamperedPkg = _ie_e2e_build_signed_package(
			$ctx['key'],
			$ctx['public_key'],
			array('scripts/ss_cli_tampered.php' => "<?php\n// tampered\n"),
			array('name' => 'CLI Tampered', 'class' => 'linux'),
			function ($xml) {
				return str_replace('   <signature>', '   <class>other</class><signature>', $xml);
			}
		);
		$tempFiles[] = $tamperedPkg;

		/* 1. Rejected flags and paths. */
		$bogus = _ie_e2e_run_cli($ctx, 'cli/import_package.php', array('--bogus-flag'));
		expect($bogus['exit_code'])->toBe(1)
			->and($bogus['stdout'])->toContain('ERROR: Invalid Argument: (--bogus-flag)');

		$conflict = _ie_e2e_run_cli($ctx, 'cli/import_package.php', array('--with-profile', '--profile-id=2', '--filename=' . $pkgFile));
		expect($conflict['exit_code'])->toBe(1)
			->and($conflict['stdout'])->toContain('can not be used in conjunction');

		$badProfile = _ie_e2e_run_cli($ctx, 'cli/import_package.php', array('--profile-id=999', '--filename=' . $pkgFile));
		expect($badProfile['exit_code'])->toBe(1)
			->and($badProfile['stdout'])->toContain('FATAL: Data Source Profile ID 999 does not exist!');

		$dirTarget = _ie_e2e_run_cli($ctx, 'cli/import_package.php', array('--filename=' . $ctx['stage'] . '/scripts'));
		expect($dirTarget['exit_code'])->toBe(1)
			->and($dirTarget['stdout'])->toContain('is not readable, is a directory or does not exist');

		/* 2. --info outputs package metadata JSON without extracting files. */
		$info = _ie_e2e_run_cli($ctx, 'cli/import_package.php', array('--filename=' . $pkgFile, '--info'));
		$decodedInfo = json_decode(trim($info['stdout']), true);
		expect($info['exit_code'])->toBe(0)
			->and($decodedInfo)->toBeArray()
			->and($decodedInfo['name'])->toBe('CLI Demo')
			->and($decodedInfo['class'])->toBe('linux')
			->and(is_file($ctx['stage'] . '/scripts/ss_cli_ok.php'))->toBeFalse();

		/* 3. Valid package import writes only scripts/ and resource/, logs rejected paths, and propagates package class. */
		$import = _ie_e2e_run_cli($ctx, 'cli/import_package.php', array('--filename=' . $pkgFile, '--profile-id=1'));
		$class  = $ctx['pdo']->query("SELECT class FROM host_template WHERE name = 'CLI Linux Device'")->fetchColumn();

		expect($import['exit_code'])->toBe(0)
			->and($import['stdout'])->toContain('Read ' . filesize($pkgFile) . ' bytes of Package data')
			->and(is_file($ctx['stage'] . '/scripts/ss_cli_ok.php'))->toBeTrue()
			->and(is_file($ctx['stage'] . '/resource/snmp_queries/cli_ok.xml'))->toBeTrue()
			->and(is_file($ctx['stage'] . '/plugins/demo/scripts/cli_evil.php'))->toBeFalse()
			->and(is_file($ctx['stage'] . '/lib/myresource/cli_evil.php'))->toBeFalse()
			->and($class)->toBe('linux');

		/* 4. Tampered signature line fails closed and writes nothing. */
		$tampered = _ie_e2e_run_cli($ctx, 'cli/import_package.php', array('--filename=' . $tamperedPkg));
		expect($tampered['exit_code'])->toBe(1)
			->and($tampered['stdout'])->toContain('import process failed')
			->and(is_file($ctx['stage'] . '/scripts/ss_cli_tampered.php'))->toBeFalse();
	} finally {
		_ie_e2e_cleanup($ctx, null, $tempFiles);
	}
});
