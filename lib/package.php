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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

function get_export_hash(string $export_type, mixed $export_item_id) : mixed {
	switch($export_type) {
		case 'host_template':
			if (!empty($export_item_id)) {
				return db_fetch_cell_prepared('SELECT hash
					FROM host_template
					WHERE id = ?',
					[$export_item_id]);
			} else {
				return db_fetch_cell('SELECT hash
					FROM host_template
					ORDER BY name
					LIMIT 1');
			}
		case 'graph_template':
			if (!empty($export_item_id)) {
				return db_fetch_cell_prepared('SELECT hash
					FROM graph_templates
					WHERE id = ?',
					[$export_item_id]);
			} else {
				return db_fetch_cell('SELECT hash
					FROM graph_templates
					ORDER BY name
					LIMIT 1');
			}
		case 'data_query':
			if (!empty($export_item_id)) {
				return db_fetch_cell_prepared('SELECT hash
					FROM snmp_query
					WHERE id = ?',
					[$export_item_id]);
			} else {
				return db_fetch_cell('SELECT hash
					FROM snmp_query
					ORDER BY name
					LIMIT 1');
			}
		default:
			return '';
	}
}

function save_packager_metadata(string $hash, array $info) : bool {
	if (class_exists('SQLite3')) {
		$cnn = open_packager_metadata_table();

		if (!$cnn instanceof SQLite3) {
			return false;
		}

		$query = $cnn->prepare('REPLACE INTO package (hash, name, author, homepage, email, description, class, tags, installation, version, copyright)
			VALUES (:hash, :name, :author, :homepage, :email, :description, :class, :tags, :installation, :version, :copyright)');

		if ($query === false) {
			cacti_log('ERROR: Unable to save package details: ' . $cnn->lastErrorMsg(), false, 'PACKAGE');

			return false;
		}

		$query->bindValue(':hash', $hash, SQLITE3_TEXT);
		$query->bindValue(':name', $info['name'], SQLITE3_TEXT);
		$query->bindValue(':author', $info['author'], SQLITE3_TEXT);
		$query->bindValue(':homepage', $info['homepage'], SQLITE3_TEXT);
		$query->bindValue(':email', $info['email'], SQLITE3_TEXT);
		$query->bindValue(':description', $info['description'], SQLITE3_TEXT);
		$query->bindValue(':class', $info['class'], SQLITE3_TEXT);
		$query->bindValue(':tags', $info['tags'], SQLITE3_TEXT);
		$query->bindValue(':installation', $info['installation'], SQLITE3_TEXT);
		$query->bindValue(':version', $info['version'], SQLITE3_TEXT);
		$query->bindValue(':copyright', $info['copyright'], SQLITE3_TEXT);

		$result = $query->execute();

		if ($result !== false) {
			return true;
		} else {
			return false;
		}
	} else {
		set_config_option('package_export_' . $hash, json_encode($info));

		return true;
	}
}

function check_template_dependencies(string $export_type, int $template_id) : void {
	// FIX ME: This function is not used
	// $error_message .= ($error_message != '' ? '<br>':'') . __('Script or Resource File \'%s\' does not exist.  Please repackage after locating and installing this file', $file['file']);
}

function check_get_author_info() : mixed {
	if (file_exists(CACTI_PATH_PKI . '/package.info')) {
		// Raw mode keeps characters such as ( ! & that are INI syntax otherwise
		$info = parse_ini_file(CACTI_PATH_PKI . '/package.info', true, INI_SCANNER_RAW);

		if (!isset($info['info']) || !is_array($info['info'])) {
			raise_message('package_info', __('The file \'%s\' is not readable.  Run genkey.php with the --replace option to recreate it.', CACTI_PATH_PKI . '/package.info'), MESSAGE_LEVEL_ERROR);

			return false;
		}

		return $info['info'];
	} else {
		?>
		<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute(); ?>>
		var mixedReasonTitle = <?php print json_encode(__('Key Generation Required to Use Tool')); ?>;
		var mixedOnPage      = <?php print json_encode(__('Packaging Key Information Not Found')); ?>;

		var mixedMessage     = <?php print json_encode(__('In order to use this Packaging Tool, you must first run the <b><i class="deviceUp">genkey.php</i></b> script in the cli directory.  Once that is complete, you will have a public and private key used to sign your packages.')); ?>;

		// The page footer resets sessionMessage, so raise the notice once the page is ready.
		$(function() {
			raiseMessage(mixedReasonTitle, mixedOnPage, mixedMessage, MESSAGE_LEVEL_MIXED);
		});
		</script>
		<?php

		return false;
	}
}

function open_packager_metadata_table() : mixed {
	$db_file   = CACTI_PATH_PKI . '/package.db';
	$db_struct = 'CREATE TABLE IF NOT EXISTS package (
		hash char(32) NOT NULL,
		name char(40) NOT NULL,
		author char(40) NOT NULL,
		homepage char(60) NOT NULL,
		email char(60) NOT NULL,
		description char(128) NOT NULL,
		class char(20) NOT NULL,
		tags char(128) NOT NULL,
		installation char(1024) NOT NULL,
		version char(20) NOT NULL,
		copyright char(40) NOT NULL,
		PRIMARY KEY (hash))';

	if (is_writable(dirname($db_file))) {
		try {
			$cnn = new SQLite3($db_file);
		} catch (Exception $e) {
			cacti_log('ERROR: Unable to open the package details file: ' . $e->getMessage(), false, 'PACKAGE');

			return false;
		}

		if (!$cnn->exec($db_struct)) {
			cacti_log('ERROR: Unable to open the package details file: ' . $cnn->lastErrorMsg(), false, 'PACKAGE');

			return false;
		}

		return $cnn;
	} else {
		raise_message('package_nowrite', __('The Web Server must have write access to the \'%s\' directory', CACTI_PATH_PKI), MESSAGE_LEVEL_ERROR);
	}

	return false;
}

function get_packager_metadata(string $hash) : mixed {
	$cnn = open_packager_metadata_table();

	if ($cnn instanceof SQLite3) {
		$query = $cnn->prepare('SELECT * FROM package WHERE hash = :hash');

		if ($query === false) {
			return false;
		}

		$query->bindValue(':hash', $hash, SQLITE3_TEXT);

		$result = $query->execute();

		if ($result !== false) {
			return $result->fetchArray();
		} else {
			return false;
		}
	} else {
		raise_message('package_connection', __('Unable to initialize SQLite3'), MESSAGE_LEVEL_ERROR);
	}

	return false;
}

function get_package_contents(string $export_type, int $export_item_id, bool $include_deps = true) : string {
	global $export_errors;

	$types = [
		'host_template',
		'graph_template',
		'data_query'
	];

	$graph_templates       = [];
	$queries               = [];
	$query_graph_templates = [];

	switch($export_type) {
		case 'host_template':
			$graph_templates = db_fetch_assoc_prepared('SELECT gt.id, gt.name
				FROM host_template_graph AS htg
				INNER JOIN graph_templates AS gt
				ON gt.id = htg.graph_template_id
				WHERE host_template_id = ?',
				[$export_item_id]);

			$queries = db_fetch_assoc_prepared('SELECT sq.*
				FROM host_template_snmp_query AS htsq
				INNER JOIN snmp_query AS sq
				ON sq.id = htsq.snmp_query_id
				WHERE host_template_id = ?',
				[$export_item_id]);

			break;
		case 'data_query':
			$queries = db_fetch_assoc_prepared('SELECT *
				FROM snmp_query
				WHERE id = ?',
				[$export_item_id]);

			$query_graph_templates = db_fetch_assoc_prepared('SELECT graph_template_id, name
				FROM snmp_query_graph
				WHERE snmp_query_id = ?',
				[$export_item_id]);

			break;
		case 'graph_template':
			$graph_templates = db_fetch_assoc_prepared('SELECT *
				FROM graph_templates AS gt
				WHERE id = ?',
				[$export_item_id]);

			if (cacti_sizeof($graph_templates)) {
				$in = '';

				foreach ($graph_templates as $gt) {
					$in .= ($in != '' ? ',' : '') . $gt['id'];
				}

				$queries = db_fetch_assoc("SELECT sq.*
					FROM graph_templates AS gt
					INNER JOIN snmp_query_graph AS sqg
					ON gt.id = sqg.graph_template_id
					INNER JOIN snmp_query AS sq
					ON sq.id = sqg.snmp_query_id
					WHERE gt.id IN ($in)");
			}

			break;
	}

	// Determine what files are included
	$export_errors = 0;
	$xml_data      = get_item_xml($export_type, $export_item_id, $include_deps);
	$files         = [];

	if ($export_errors == 0) { // @phpstan-ignore-line - This values is set as a global in get_item_xml
		$files = find_dependent_files($xml_data, true);

		// search xml files for scripts
		if (cacti_sizeof($files)) {
			foreach ($files as $file) {
				if (str_contains($file['file'], '.xml')) {
					$files = array_merge($files, find_dependent_files((string) file_get_contents($file['file']), true));
				}
			}
		}
	} else {
		return __('Cacti Template has Errors.  Unable to parse entire template.');
	}

	/**
	 * When exporting Graph Templates, you have to check for data queries
	 * and process their XML files for additional scripts
	 */
	if ($export_type == 'graph_template' && cacti_sizeof($queries)) {
		foreach ($queries as $dq) {
			$xml_data = get_item_xml('data_query', $dq['id'], $include_deps);

			$nfiles = find_dependent_files($xml_data, true);

			// search xml files for scripts
			if (cacti_sizeof($nfiles)) {
				foreach ($nfiles as $file) {
					if (str_contains($file['file'], '.xml')) {
						$files = array_merge($files, find_dependent_files((string) file_get_contents($file['file']), true));
					}
				}
			}
		}
	}

	$output = '<div class="flexContainer cactiTable" style="justify-content:space-around;">';

	if (cacti_sizeof($graph_templates)) {
		$output .= '<div class="flexChild" style="vetical-align:top;width:24%;padding:0px 5px;">';

		$output .= '<div class="formHeader"><div class="formHeaderText">' . __('Graph Templates') . '</div></div>';

		foreach ($graph_templates as $t) {
			$output .= '<div class="formRow"><div class="formColumnLeft nowrap">' . htmle($t['name']) . '</div></div>';
		}

		$output .= '</div>';
	}

	if (cacti_sizeof($queries)) {
		$output .= '<div class="flexChild" style="vertical-align:top;width:24%;padding:0px 5px;">';
		$output .= '<div class="formHeader"><div class="formHeaderText">' . __('Data Queries') . '</div></div>';

		foreach ($queries as $q) {
			$output .= '<div class="formRow"><div class="formColumnLeft nowrap">' . htmle($q['name']) . '</div></div>';
		}

		$output .= '</div>';
	}

	if (cacti_sizeof($query_graph_templates)) {
		$output .= '<div class="flexChild" style="50%;vertical-align:top;width:24%;padding:0px 5px;">';
		$output .= '<div class="formHeader"><div class="formHeaderText">' . __('Data Query Graph Templates') . '</div></div>';

		foreach ($query_graph_templates as $t) {
			$output .= '<div class="formRow"><div class="formColumnLeft nowrap">' . htmle($t['name']) . '</div></div>';
		}

		$output .= '</div>';
	}

	if (cacti_sizeof($queries)) {
		$output .= '<div class="flexChild" style="vertical-align:top;width:24%;padding:0px 5px;">';
		$output .= '<div class="formHeader"><div class="formHeaderText">' . __('Resource Files') . '</div></div>';

		foreach ($queries as $q) {
			$file   = str_replace('<path_cacti>', CACTI_PATH_BASE, $q['xml_path']);
			$exists = file_exists($file);
			$output .= '<div class="formRow"><div class="formColumnLeft nowrap">' . htmle(basename($file)) . ($exists ? '<i class="fa-solid fa-circle-check deviceUp"></i>' : '<i class="ti ti-cross deviceDown"></i>') . '</div></div>';
		}

		$output .= '</div>';
	}

	if (cacti_sizeof($files)) {
		$output .= '<div class="flexChild" style="vertical-align:top;width:24%;padding:0px 5px;">';
		$output .= '<div class="formHeader"><div class="formHeaderText">' . __('Script Files') . '</div></div>';

		$found = [];

		foreach ($files as $file) {
			if (array_search($file, $found, true) === false) {
				if (!str_contains($file['file'], '/resource/')) {
					$exists = file_exists($file['file']);
					$output .= '<div class="formRow"><div class="formColumnLeft nowrap">' . htmle(basename($file['file'])) . ($exists ? '<i class="fa-solid fa-circle-check deviceUp"></i>' : '<i class="ti ti-cross deviceDown"></i>') . '</div></div>';
				}

				$found[] = $file;
			}
		}

		$output .= '</div>';
	}

	$output .= '</div>';

	return $output;
}

function get_package_private_key() : mixed {
	if (is_readable(CACTI_PATH_PKI . '/package.key')) {
		return 'file://' . CACTI_PATH_PKI . '/package.key';
	} else {
		return false;
	}
}

function get_package_public_key() : mixed {
	if (file_exists(CACTI_PATH_PKI . '/package.pem')) {
		$key = openssl_pkey_get_public('file://' . CACTI_PATH_PKI . '/package.pem');

		if ($key === false) {
			cacti_log('FATAL: Unable to extract Public Key from Pem File.');

			return false;
		} else {
			$keyData = openssl_pkey_get_details($key);

			return $keyData === false ? false : $keyData['key'];
		}
	} else {
		return false;
	}
}

function find_dependent_files(string $xml_data, bool $raise_message = false) : array {
	$files = [];
	$data  = explode("\n", $xml_data);

	foreach ($data as $line) {
		if (str_contains($line, '<xml_path>')) {
			$line = str_replace('<xml_path>', '', $line);
			$line = str_replace('</xml_path>', '', $line);

			$files = process_paths($line, $files, $raise_message);
		} elseif (str_contains($line, '<script_path>')) {
			$line  = str_replace('<script_path>', '', $line);
			$line  = str_replace('</script_path>', '', $line);
			$files = process_paths($line, $files, $raise_message);
		} elseif (str_contains($line, '<input_string>')) {
			$line  = str_replace('<input_string>', '', $line);
			$line  = str_replace('</input_string>', '', $line);
			$line  = base64_decode($line, true);
			$line  = xml_character_decode((string) $line);
			$line  = str_replace('><', '> <', $line);
			$line  = str_replace('>""<', '>" "<', $line);
			$line  = str_replace('>\'\'<', '>\' \'<', $line);
			$files = process_paths($line, $files, $raise_message);
		}
	}

	return $files;
}

function process_paths(string $line, array $files, bool $raise_message) : array {
	$paths = find_paths(trim($line));

	if (cacti_sizeof($paths['paths'])) {
		$files = array_merge($files, $paths['paths']);
	}

	if (cacti_sizeof($paths['missing_paths'])) {
		if ($raise_message) {
			foreach ($paths['missing_paths'] as $p) {
				raise_message('missing_' . $p['file'], __('A Critical Template file \'%s\' is missing.  Please locate this file before packaging', $p['file']), MESSAGE_LEVEL_ERROR);
			}
		}
	}

	return $files;
}

/**
 * types include
 * xml          => location found in template xml <xml_path>
 * script       => location found in xml <input_string>
 * resource_xml => location found in resource xml file
 *
 * @param string $input
 * @param string $type
 *
 * @return array
 */
/**
 * Return a private temporary directory for package assembly and import.  The
 * directory name carries an unpredictable token and is created with mode 0700,
 * so a local user cannot pre-create it or plant a symlink the web process would
 * then write through.  The token is kept in the session, when one exists, so the
 * same directory serves every step of one import or export flow.
 *
 * @return string The absolute directory path, without a trailing slash
 */
function package_private_tmpdir() : string {
	$persist = isset($_SESSION) && is_array($_SESSION);
	$token   = $persist ? ($_SESSION['sess_package_tmp_token'] ?? '') : '';
	$base    = rtrim(sys_get_temp_dir(), '/\\') . '/cacti-package-';

	if ($token !== '' && package_tmpdir_is_private($base . $token)) {
		return $base . $token;
	}

	// The first call, or a temp cleaner removed the directory during the session
	// and another account may have taken the name.  mkdir() fails on a name that
	// exists, so only a directory made here is used.
	for ($try = 0; $try < 3; $try++) {
		$token = bin2hex(random_bytes(16));
		$dir   = $base . $token;

		if (@mkdir($dir, 0700)) {
			if ($persist) {
				$_SESSION['sess_package_tmp_token'] = $token;
			}

			return $dir;
		}
	}

	cacti_log('ERROR: Unable to create private package temporary directory', false, 'IMPORT');

	return $dir;
}

/**
 * Report whether a package workspace is a real directory that only the account
 * running Cacti can use.
 *
 * @param string $dir The directory to check
 *
 * @return bool
 */
function package_tmpdir_is_private(string $dir) : bool {
	if (is_link($dir) || !is_dir($dir)) {
		return false;
	}

	// Windows reports neither an owner nor group and other permissions.
	if (!function_exists('posix_geteuid')) {
		return true;
	}

	return fileowner($dir) === posix_geteuid() && (fileperms($dir) & 0077) === 0;
}

function find_paths(string $input, string $type = 'cacti_xml') : array {
	$excluded_paths = [
		'/bin/',
		'/usr/bin/',
		'/usr/local/bin/'
	];

	$excluded_basenames = [
		'bash',
		'snmpwalk',
		'snmpget',
		'snmpbulkwalk',
		'csh',
		'tcsh',
		'ksh',
		'sh',
		'python',
		'perl',
		'php',
		'grep',
		'awk',
		'wc'
	];

	$paths     = [];
	$mpaths    = [];
	$real_base = realpath(CACTI_PATH_BASE);

	if ($real_base === false) {
		cacti_log('WARNING: Unable to resolve CACTI_PATH_BASE in find_paths()', false, 'IMPORT');

		return ['paths' => [], 'missing_paths' => []];
	}

	/* A package may legitimately carry only the data-query and script files that
	 * live under scripts/ and resource/.  Confining accepted paths to those two
	 * subtrees keeps unrelated in-tree files, such as include/config.php or the
	 * logs, out of a signed export. */
	$allowed_roots = [];

	foreach (['scripts', 'resource'] as $root) {
		$resolved = realpath($real_base . DIRECTORY_SEPARATOR . $root);

		if ($resolved !== false) {
			$allowed_roots[] = $resolved . DIRECTORY_SEPARATOR;
		}
	}

	$input = htmlspecialchars_decode($input);
	$parts = preg_split('/\s+/', $input);

	foreach (($parts ?: []) as $part) {
		$opath = htmlspecialchars($part);
		$part  = str_replace('<path_cacti>', CACTI_PATH_BASE, $part);
		$part  = str_replace('|path_cacti|', CACTI_PATH_BASE, $part);
		$part  = str_replace('|path_php_binary|', '', $part);

		if (trim($part) == '') {
			continue;
		}

		$valid = true;

		if (file_exists($part)) {
			$real_part   = realpath($part);
			$base_prefix = $real_base . DIRECTORY_SEPARATOR;
			$path_prefix = ($real_part === false ? '' : $real_part . DIRECTORY_SEPARATOR);

			if ($real_part === false || !str_starts_with($path_prefix, $base_prefix)) {
				$mpaths[] = ['opath' => $opath, 'file' => $part];
				cacti_log("WARNING: Skipping package path outside CACTI_PATH_BASE: $part", false, 'IMPORT');

				continue;
			}

			$within_allowed = false;

			foreach ($allowed_roots as $allowed_root) {
				if (str_starts_with($path_prefix, $allowed_root)) {
					$within_allowed = true;

					break;
				}
			}

			if (!$within_allowed) {
				$mpaths[] = ['opath' => $opath, 'file' => $part];
				cacti_log("WARNING: Skipping package path outside the scripts and resource directories: $part", false, 'IMPORT');

				continue;
			}

			foreach ($excluded_paths as $path) {
				if (str_contains($part, $path)) {
					$valid = false;

					break;
				}
			}

			if ($valid && in_array(basename($part), $excluded_basenames, true)) {
				$valid = false;
			}

			// An include directory, as in 'perl -I <path>', is not a file to package
			if ($valid && is_file($real_part)) {
				$paths[] = ['opath' => $opath, 'file' => $real_part];
			}
		} elseif (str_contains($part, '/') || str_contains($part, '\\')) {
			$mpaths[] = ['opath' => $opath, 'file' => $part];
		}
	}

	return ['paths' => $paths, 'missing_paths' => $mpaths];
}

/**
 * Escape a value for a text element of the package XML.  Existing entities are
 * escaped again so that the importer returns exactly what was entered.
 *
 * @param mixed $value The value to escape
 *
 * @return string
 */
function package_xml_text(mixed $value) : string {
	return htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
}

function package_template(string &$template, array &$info, array &$files, string &$debug) : bool {
	global $export_errors, $package_file;

	$binary_signature = '';
	$debug            = '';
	$private_key      = get_package_private_key();
	$public_key       = get_package_public_key();
	$my_base          = CACTI_PATH_BASE . '/';
	$package_file     = '';

	if ($private_key === false || $public_key === false) {
		$debug .= "ERROR: The package signing key is missing or not readable.  Run genkey.php to generate it.\n";

		return false;
	}

	// set new timeout and memory settings
	ini_set('max_execution_time', '0');
	ini_set('memory_limit', '-1');
	ini_set('zlib.output_compression', '0');

	// Establish a private temp directory (mode 0700, unpredictable name). The
	// archive name below is derived from caller-supplied metadata, so a shared,
	// predictably named temp location would let a local attacker pre-plant a
	// symlink at the archive path and redirect the write (CWE-377/CWE-59).
	$tmpdir = package_private_tmpdir();

	// write the template to disk
	$archive_name = basename((string) clean_up_name($info['name']));
	$xmlfile      = $tmpdir . '/' . $archive_name . '.xml';

	if (file_put_contents($xmlfile, $template) !== strlen($template)) {
		$debug .= "ERROR: Could not write the template to the temporary directory\n";

		package_remove_file($xmlfile);

		return false;
	}

	// create the package xml file
	$xml = "<xml>\n";
	$xml .= "   <info>\n";
	$xml .= '     <name>' . package_xml_text($info['name']) . "</name>\n";

	if (isset($info['author'])) {
		$xml .= '     <author>' . package_xml_text($info['author']) . "</author>\n";
		$debug .= ' Author     : ' . $info['author'] . "\n";
	}

	if (isset($info['homepage'])) {
		$xml .= '     <homepage>' . package_xml_text($info['homepage']) . "</homepage>\n";
		$debug .= ' Homepage   : ' . $info['homepage'] . "\n";
	}

	if (isset($info['email'])) {
		$xml .= '     <email>' . package_xml_text($info['email']) . "</email>\n";
		$debug .= ' Email      : ' . $info['email'] . "\n";
	}

	if (isset($info['description'])) {
		$xml .= '     <description>' . package_xml_text($info['description']) . "</description>\n";
		$debug .= ' Description: ' . $info['description'] . "\n";
	}

	if (isset($info['class'])) {
		$xml .= '     <class>' . package_xml_text($info['class']) . "</class>\n";
		$debug .= ' Class: ' . $info['class'] . "\n";
	}

	if (isset($info['tags'])) {
		$xml .= '     <tags>' . package_xml_text($info['tags']) . "</tags>\n";
		$debug .= ' Tags: ' . $info['tags'] . "\n";
	}

	if (isset($info['installation'])) {
		$xml .= '     <installation>' . package_xml_text($info['installation']) . "</installation>\n";
		$debug .= ' Instructions: ' . $info['installation'] . "\n";
	}

	if (isset($info['version'])) {
		$xml .= '     <version>' . package_xml_text($info['version']) . "</version>\n";
		$debug .= ' Version    : ' . $info['version'] . "\n";
	}

	if (isset($info['copyright'])) {
		$xml .= '     <copyright>' . package_xml_text($info['copyright']) . "</copyright>\n";
		$debug .= ' Copyright  : ' . $info['copyright'] . "\n";
	}

	$xml .= "   </info>\n";

	$debug .= "Packaging Dependent files....\n";

	$debug .= ' Files Specified: ' . count($files) . "\n";

	// calculate directories
	$directories = [];

	if (cacti_sizeof($files)) {
		foreach ($files as $file) {
			$directories[dirname($file['file'])] = dirname($file['file']);
		}
	}

	$debug .= ' Directories extracted: ' . count($directories) . "\n";

	$xml .= "   <directories>\n";

	if (cacti_sizeof($directories)) {
		foreach ($directories as $dir) {
			$debug .= "   Adding Directory: $dir\n";
			$xml .= '       <directory>' . package_xml_text(str_replace($my_base, '', $dir)) . "</directory>\n";
		}
	}
	$xml .= "   </directories>\n";

	$files['template'] = ['file' => $xmlfile, 'type' => 'template'];

	$xml .= "   <files>\n";

	$dupfiles = [];

	foreach ($files as $file) {
		$name = $file['file'];

		// Prevent doing a file twice
		if (isset($dupfiles[$name])) {
			continue;
		}
		$dupfiles[$name] = true;

		if (isset($file['opath'])) {
			$opath = $file['opath'];
		} else {
			$opath = '';
		}

		if (isset($file['type'])) {
			$type = $file['type'];
		} else {
			$type = '';
		}

		$debug .= "   Adding File: $name\n";

		$binary_signature = '';
		$xml .= "       <file>\n";

		if ($type != '') {
			$xml .= '           <name>' . package_xml_text(basename($name)) . "</name>\n";
		} else {
			$xml .= '           <name>' . package_xml_text(str_replace($my_base, '', $name)) . "</name>\n";
		}

		if ($opath != '') {
			$xml .= "           <opath>$opath</opath>\n";
		}

		if ($type != '') {
			$xml .= "           <type>template</type>\n";
		}

		$data = $type === 'template' ? $template : (is_readable($name) ? file_get_contents($name) : false);

		// A missing dependent file would otherwise be packaged as the text 'Not Found'.
		if ($data === false) {
			$debug .= "ERROR: Dependent file not found: $name\n";

			unlink($files['template']['file']);

			return false;
		}

		if (!openssl_sign($data, $binary_signature, $private_key, OPENSSL_ALGO_SHA256)) {
			$debug .= "ERROR: Could not sign: $name\n";

			unlink($files['template']['file']);

			return false;
		}

		$data = base64_encode($data);

		$xml .= "           <data>$data</data>\n";
		$xml .= '           <filesignature>' . base64_encode($binary_signature) . "</filesignature>\n";
		$xml .= "       </file>\n";
	}

	$xml .= "   </files>\n";
	$xml .= '   <publickeyname>' . package_xml_text($info['author'] ?? '') . "</publickeyname>\n";
	$xml .= '   <publickey>' . base64_encode($public_key) . "</publickey>\n";

	// get rid of the temp file
	unlink($files['template']['file']);

	$debug .= "NOTE: Signing Plugin using SHA256\n";
	$binary_signature = '';
	openssl_sign($xml . "   <signature></signature>\n</xml>", $binary_signature, $private_key, OPENSSL_ALGO_SHA256);

	$ok = openssl_verify($xml . "   <signature></signature>\n</xml>", $binary_signature, $public_key, OPENSSL_ALGO_SHA256);

	$debug .= "NOTE: Base 64 Encoding Files and SHA256 Signing each file\n";

	if ($ok == 1) {
		$basesig = base64_encode($binary_signature);
		$debug .= "NOTE: Signing Complete\n";
	} elseif ($ok == 0) {
		$basesig = '';
		$debug .= "ERROR: Could not sign\n";

		return false;
	} else {
		$basesig = '';
		$debug .= "ERROR: Could not sign\n";

		return false;
	}

	$xml .= '   <signature>' . $basesig . "</signature>\n</xml>";

	$debug .= 'NOTE: Creating compressed template xml "' . $archive_name . ".xml.gz\"\n";

	$f = fopen("compress.zlib://$tmpdir/" . $archive_name . '.xml.gz','wb');

	if (!is_resource($f)) {
		$debug .= "ERROR: Could not open package file for writing\n";

		return false;
	}

	// A full disk shows up as a short write, or only when the stream is closed
	$written = fwrite($f, $xml) === strlen($xml);
	$closed  = fclose($f);

	if (!$written || !$closed || !package_archive_matches("$tmpdir/$archive_name.xml.gz", $xml)) {
		$debug .= "ERROR: Could not write the complete package file\n";

		package_remove_file("$tmpdir/$archive_name.xml.gz");

		return false;
	}

	$package_file = $tmpdir . '/' . $archive_name . '.xml.gz';

	return true;
}

/**
 * Read an archive back, because zlib does not report every failed write.
 *
 * @param string $file     The compressed package
 * @param string $expected The package XML it must hold
 *
 * @return bool
 */
function package_archive_matches(string $file, string $expected) : bool {
	return is_file($file) && file_get_contents('compress.zlib://' . $file) === $expected;
}

function package_remove_file(string $file) : void {
	if (is_file($file) || is_link($file)) {
		unlink($file);
	}
}

function get_item_name(string $export_type, int $export_id) : string {
	$name = 'Unknown';

	return match ($export_type) {
		'host_template' => db_fetch_cell_prepared('SELECT name
			FROM host_template
			WHERE id = ?', [$export_id]),
		'graph_template' => db_fetch_cell_prepared('SELECT name
			FROM graph_templates
			WHERE id = ?',
			[$export_id]),
		'data_query' => db_fetch_cell_prepared('SELECT name
			FROM snmp_query
			WHERE id = ?',
			[$export_id]),
		default => $name,
	};
}
