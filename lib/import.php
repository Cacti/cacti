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

/**
 * Handles the import XML data. Used as part of Cacti's lib functionality.
 *
 * @param mixed &$xml_data The XML data.
 * @param bool $import_as_new The import as new.
 * @param int $profile_id The profile ID.
 * @param bool $remove_orphans The remove orphans.
 * @param bool $replace_svalues The replace svalues.
 * @param array $import_hashes The import hashes.
 * @param string $class The class.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function import_xml_data(&$xml_data, $import_as_new, $profile_id, $remove_orphans = false, $replace_svalues = false, $import_hashes = array(), $class = '') {
	global $config, $hash_type_codes, $cacti_version_codes, $ignorable_hashes, $preview_only;
	global $import_debug_info, $import_messages, $legacy_template, $import_template_profiles;

	include_once($config['library_path'] . '/xml.php');

	$info_array       = array();
	$files            = array();
	$ignorable_hashes = array();

	/* parse_xml_hash() sets this for files made before 1.2.3 */
	$legacy_template = false;

	/* the Data Templates this file adds or updates, and the profile each refers to */
	$import_template_profiles = array();

	$xml_array = xml2array($xml_data);

	if (cacti_sizeof($xml_array) == 0) {
		$import_messages[] = 7; /* xml parse error */
		return false;
	}

	$host_template_data = array();

	foreach ($xml_array as $hash => $hash_array) {
		/* parse information from the hash */
		$parsed_hash = parse_xml_hash($hash);

		/* invalid/wrong hash */
		if ($parsed_hash == false) {
			return false;
		}

		/* an element with no content, or only text, is not a template */
		if (!is_array($hash_array)) {
			$import_messages[] = 7; /* xml parse error */

			return false;
		}

		/* checked here because the importers below write as they go */
		if (!import_nested_hashes_are_valid($hash_array)) {
			return false;
		}

		if ($parsed_hash['type'] == 'graph_template') {
			$host_template_data['graph_template'][$parsed_hash['hash']] = $hash_array['name'];
		} elseif ($parsed_hash['type'] == 'data_query') {
			$host_template_data['data_query'][$parsed_hash['hash']] = $hash_array['name'];
		}

		if (!cacti_sizeof($import_hashes) || in_array($parsed_hash['hash'], $import_hashes, true)) {
			if (isset($dep_hash_cache[$parsed_hash['type']])) {
				array_push($dep_hash_cache[$parsed_hash['type']], $parsed_hash);
			} else {
				$dep_hash_cache[$parsed_hash['type']] = array($parsed_hash);
			}
		}
	}

	// Populate the hash cache with preexisting objects.
	$hash_cache = array();

	$hash_types_to_db_info = array(
		'graph_template' => array(
			'table' => 'graph_templates',
		),
		'graph_template_item' => array(
			'table' => 'graph_templates_item',
		),
		'graph_template_input' => array(
			'table' => 'graph_template_input',
		),
		'data_template' => array(
			'table' => 'data_template',
		),
		'data_template_item' => array(
			'table' => 'data_template_rrd',
		),
		'host_template' => array(
			'table' => 'host_template',
		),
		'data_input_method' => array(
			'table' => 'data_input',
		),
		'data_input_field' => array(
			'table' => 'data_input_fields',
		),
		'data_query' => array(
			'table' => 'snmp_query',
		),
		'data_query_graph' => array(
			'table' => 'snmp_query_graph',
		),
		'data_query_sv_graph' => array(
			'table' => 'snmp_query_graph_sv',
		),
		'data_query_sv_data_source' => array(
			'table' => 'snmp_query_graph_rrd_sv',
		),
		'gprint_preset' => array(
			'table' => 'graph_templates_gprint',
		),
		'cdef' => array(
			'table' => 'cdef',
		),
		'cdef_item' => array(
			'table' => 'cdef_items',
		),
		'vdef' => array(
			'table' => 'vdef',
		),
		'vdef_item' => array(
			'table' => 'vdef_items',
		),
		'data_source_profiles' => array(
			'table' => 'data_source_profiles',
		),
		'data_source_profile_rra' => array(
			'table' => 'data_source_profiles_rra',
			'hash_field' => 'name',
		),
	);

	$hash_cache_sql_union_selects = array();

	foreach ($hash_types_to_db_info as $hash_type => $db_info) {
		$db_id_field = (
			isset($db_info['id_field'])
			? $db_info['id_field']
			: 'id'
		);
		$db_hash_field = (
			isset($db_info['hash_field'])
			? $db_info['hash_field']
			: 'hash'
		);
		$db_table = $db_info['table'];

		$hash_cache_sql_union_selects[] = "SELECT '$hash_type' AS type, $db_id_field AS id, $db_hash_field AS hash
			FROM `$db_table`
			WHERE $db_hash_field != ''";
	}

	$hash_cache_sql = implode(' UNION ALL ', $hash_cache_sql_union_selects);
	$hash_cache_results = db_fetch_assoc($hash_cache_sql);
	if (cacti_sizeof($hash_cache_results)) {
		foreach ($hash_cache_results as $hash_cache_row) {
			$hash_cache[$hash_cache_row['type']][$hash_cache_row['hash']] = $hash_cache_row['id'];
		}
	}

	/* a selective import also brings the new objects that the selected ones reference */
	if (cacti_sizeof($import_hashes)) {
		$wanted = array_flip($import_hashes);

		foreach (import_new_dependencies($xml_array, $import_hashes, $hash_cache) as $parsed_hash) {
			$wanted[$parsed_hash['hash']] = true;
		}

		/* keep the file order, which lists each object after the objects it uses */
		$dep_hash_cache = array();

		foreach ($xml_array as $hash => $hash_array) {
			$parsed_hash = parse_xml_hash($hash);

			if ($parsed_hash !== false && isset($wanted[$parsed_hash['hash']])) {
				$dep_hash_cache[$parsed_hash['type']][] = $parsed_hash;
			}
		}
	}

	$repair = 0;

	/**
	 * We will make two passes through the template array.
	 *
	 * In the first pass, we traverse the entire array
	 * and see what Data Input Methods are present and setup
	 * and ignore array for problems that have accumulated in
	 * Templates throughout the years, and in the second pass,
	 * we will process them.
	 */
	foreach ($hash_type_codes as $type => $code) {
		/* do we have any matches for this type? */
		if (isset($dep_hash_cache[$type])) {
			/* yes we do. loop through each match for this type */
			for ($i = 0; $i < cacti_count($dep_hash_cache[$type]); $i++) {
				if (!isset($cacti_version_codes[$dep_hash_cache[$type][$i]['version']])) {
					return false;
				}

				if (isset($xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $cacti_version_codes[$dep_hash_cache[$type][$i]['version']] . $dep_hash_cache[$type][$i]['hash']])) {
					$hash_array = $xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $cacti_version_codes[$dep_hash_cache[$type][$i]['version']] . $dep_hash_cache[$type][$i]['hash']];
				} elseif (isset($xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $dep_hash_cache[$type][$i]['hash']])) {
					$hash_array = $xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $dep_hash_cache[$type][$i]['hash']];
				} else {
					$import_messages[] = 7; /* xml parse error */
					return false;
				}

				if ($type == 'data_input_method') {
					if (xml_detect_ignorable_hash_cache($dep_hash_cache[$type][$i]['hash'], $hash_array)) {
						$repair++;
					}
				} elseif ($type == 'data_query' && !import_data_query_is_valid($hash_array)) {
					$import_messages[] = 7; /* xml parse error */

					return false;
				} elseif ($type == 'graph_template' && !graph_template_input_xml_preflight($hash_array)) {
					cacti_log('ERROR: Graph template import refused invalid input relationships before the write pass', false, 'SECURITY');

					return false;
				}
			}
		}
	}

	/**
	 * Second pass, we will actually perform the import of the entirety of the Template.
	 *
	 * The order of the $hash_type_codes array is ordered such that the items
	 * with the most dependencies are last and the items with no dependencies are first.
	 * this means dependencies will just magically work themselves out :)
	 */
	foreach (import_hash_type_order($hash_type_codes) as $type => $code) {
		/* do we have any matches for this type? */
		if (isset($dep_hash_cache[$type])) {
			/* yes we do. loop through each match for this type */
			for ($i = 0; $i < cacti_count($dep_hash_cache[$type]); $i++) {
				$import_debug_info = array();

				if (!isset($cacti_version_codes[$dep_hash_cache[$type][$i]['version']])) {
					return false;
				}

				cacti_log('$dep_hash_cache[$type][$i][\'type\']: ' . $dep_hash_cache[$type][$i]['type'], false, 'IMPORT', POLLER_VERBOSITY_HIGH);
				cacti_log('$dep_hash_cache[$type][$i][\'version\']: ' . $dep_hash_cache[$type][$i]['version'], false, 'IMPORT', POLLER_VERBOSITY_HIGH);
				cacti_log('$cacti_version_codes[$dep_hash_cache[$type][$i][\'version\']]: ' . $cacti_version_codes[$dep_hash_cache[$type][$i]['version']], false, 'IMPORT', POLLER_VERBOSITY_HIGH);
				cacti_log('$dep_hash_cache[$type][$i][\'hash\']: ' . $dep_hash_cache[$type][$i]['hash'], false, 'IMPORT', POLLER_VERBOSITY_HIGH);

				if (isset($xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $cacti_version_codes[$dep_hash_cache[$type][$i]['version']] . $dep_hash_cache[$type][$i]['hash']])) {
					$hash_array = $xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $cacti_version_codes[$dep_hash_cache[$type][$i]['version']] . $dep_hash_cache[$type][$i]['hash']];
				} elseif (isset($xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $dep_hash_cache[$type][$i]['hash']])) {
					$hash_array = $xml_array['hash_' . $hash_type_codes[$dep_hash_cache[$type][$i]['type']] . $dep_hash_cache[$type][$i]['hash']];
				} else {
					$import_messages[] = 7; /* xml parse error */
					return false;
				}

				/* an importer that returns false refused the object and the import stops */
				$cache_add = array();

				switch($type) {
					case 'graph_template':
						$transaction_started = $preview_only ? false : db_begin_transaction();

						if (!$preview_only && !$transaction_started) {
							return false;
						}

						$cache_add = xml_to_graph_template($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache, $dep_hash_cache[$type][$i]['version'], $remove_orphans);

						if ($cache_add === false) {
							if ($transaction_started) {
								db_rollback_transaction();
							}

							return false;
						}

						if ($transaction_started && !db_commit_transaction()) {
							db_rollback_transaction();

							return false;
						}

						break;
				case 'data_template':
					$cache_add = xml_to_data_template($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache, $import_as_new, $profile_id);
					$repair++;
					break;
				case 'host_template':
					$cache_add = xml_to_host_template($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache, $host_template_data, $class);
					break;
				case 'data_input_method':
					$cache_add = xml_to_data_input_method($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache);
					$repair++;
					break;
				case 'data_query':
					$cache_add = xml_to_data_query($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache, $files, $replace_svalues);
					break;
				case 'gprint_preset':
					$cache_add = xml_to_gprint_preset($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache);
					break;
				case 'cdef':
					$cache_add = xml_to_cdef($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache);
					break;
				case 'vdef':
					$cache_add = xml_to_vdef($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache);
					break;
				case 'data_source_profile':
					$cache_add = xml_to_data_source_profile($dep_hash_cache[$type][$i]['hash'], $hash_array, $hash_cache, $import_as_new, $profile_id);
					/* false means the profile was not imported and the selected one stays in use */
					if ($cache_add === false) {
						$cache_add = array();
					}
					break;
				case 'round_robin_archive':
					// Deprecated
					break;
				default:
					$param = array();
					$param['hash']       = $dep_hash_cache[$type][$i]['hash'];
					$param['xml_array']  = $hash_array;
					$param['hash_cache'] = $hash_cache;
					$param['type']       = $type;
					$param['version']    = $dep_hash_cache[$type][$i]['version'];
					$param = api_plugin_hook_function('import_action', $param);
					$hash_cache += $param['hash_cache'];
					break;
				}

				if ($cache_add === false) {
					cacti_log('ERROR: Import of ' . $type . ' with hash ' . $dep_hash_cache[$type][$i]['hash'] . ' failed', false, 'IMPORT');

					return false;
				}

				$hash_cache += $cache_add;

				if (cacti_sizeof($import_debug_info)) {
					if (isset($info_array[$type])) {
						$info_array[$type][cacti_count($info_array[$type])] = $import_debug_info;
					} else {
						$info_array[$type][0] = $import_debug_info;
					}
				}
			}
		}
	}

	if (cacti_sizeof($files)) {
		$info_array['files'] = $files;
	}

	/* a preview makes no changes */
	if ($repair && !$preview_only) {
		repair_system_data_input_methods();
	}

	return $info_array;
}

/**
 * Check the item hashes inside one object of a template file. parse_xml_hash()
 * logs and reports the one that is refused.
 *
 * @param array $items The object, or a part of it.
 *
 * @return bool False when an item has a hash of an unknown type or version.
 */
function import_nested_hashes_are_valid($items) {
	foreach ($items as $key => $value) {
		if (strpos((string) $key, 'hash_') === 0 && parse_xml_hash((string) $key) === false) {
			return false;
		}

		if (is_array($value) && !import_nested_hashes_are_valid($value)) {
			return false;
		}
	}

	return true;
}

/**
 * Check the lists inside a Data Query of a template file, which the importer
 * reads while it writes. An empty list is exported as an empty element.
 *
 * @param array $data_query The Data Query.
 *
 * @return bool False when a graph or an entry of one of its lists has no content.
 */
function import_data_query_is_valid($data_query) {
	$graphs = $data_query['graphs'] ?? '';

	if ($graphs === '') {
		return true;
	}

	if (!is_array($graphs)) {
		return false;
	}

	foreach ($graphs as $graph) {
		if (!is_array($graph)) {
			return false;
		}

		foreach (array('rrd', 'sv_graph', 'sv_data_source') as $list) {
			$entries = $graph[$list] ?? '';

			if ($entries !== '' && (!is_array($entries) || count($entries) !== count(array_filter($entries, 'is_array')))) {
				return false;
			}
		}
	}

	return true;
}

/**
 * Returns the hash types in the order the import processes them. The type
 * codes keep their historical order, but Graph Template items refer to VDEFs,
 * so VDEFs are moved ahead of Graph Templates.
 *
 * @param array $hash_type_codes The hash type codes, keyed by type.
 *
 * @return array The same codes, keyed by type, in import order.
 */
function import_hash_type_order($hash_type_codes) {
	$order = array();

	foreach ($hash_type_codes as $type => $code) {
		if ($type == 'graph_template') {
			$order += array_intersect_key($hash_type_codes, array('vdef' => true, 'vdef_item' => true));
		}

		$order += array($type => $code);
	}

	return $order;
}

/**
 * Determines whether cacti public key. Used as part of Cacti's lib functionality.
 *
 * @param string $public_key The public key.
 *
 * @return bool True on success, false otherwise.
 */
function is_cacti_public_key($public_key) {
	$public_key = trim($public_key);
	$keys[] = get_public_key_sha1();
	$keys[] = get_public_key_sha256();

	foreach($keys as $key) {
		if ($public_key === $key) {
			return true;
		}
	}

	return false;
}

/**
 * Retrieves the public key sha1. Used as part of Cacti's lib functionality.
 *
 * @return string The resulting string.
 */
function get_public_key_sha1() {
	return get_public_key();
}

/**
 * Retrieves the public key sha256. Used as part of Cacti's lib functionality.
 *
 * @return string The resulting string.
 */
function get_public_key_sha256() {
	$public_key = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEApH0rQ6cEYMCeHh5b7zCw\n5Mxzrj5N6PNW4NJE6YvjpzR40SE/B+vGnwpQZB+bmAVPJcn7TgUf5+ZnPoLL7BNn\nfFhDOREzQYhcTGTxTFQ/AD/DdgzyALdWsV14mwkaxKchnY3XZY1Jg/tm+AFOBrEX\n3Oa4pkOf7+V2HXVhbMhWrsoW5/tI8AQBQtzadqxXDGMpwlwKb6QNlUPk1slQFn3e\nk9rpWgq/84OxsJs2MVFyo/Nh6ehu8cE7OYHOJ/1qQ+8w99ro+zllwLqStY3/Z3Bl\nQmGcllo3/LfnWc10aqdtpFOxWcJwzkQ1vvjzAuWYPmW/fNbft3+pRuS7sa2jj/oN\nvQIDAQAB\n-----END PUBLIC KEY-----";

	return $public_key;
}

/**
 * Retrieves the public key. Used as part of Cacti's lib functionality.
 *
 * @return string The resulting string.
 */
function get_public_key() {
	$public_key = "-----BEGIN PUBLIC KEY-----\nMFwwDQYJKoZIhvcNAQEBBQADSwAwSAJBAMbPpuQfwmg93oOGjdLKrAqwEPwvvNjC\nbk2YZiDglh8lQJxNQI9glG1Z/ptvqprFO3iSx9rTP4vzZ0Ek2+EMYTMCAwEAAQ==\n-----END PUBLIC KEY-----";

    return $public_key;
}

/**
 * The largest decompressed Package, in bytes, that the import reads. A Package holds templates
 * and their scripts, which are far smaller. Used as part of Cacti's lib functionality.
 *
 * @return int The limit in bytes.
 */
function import_package_max_bytes() {
	return 64 * 1024 * 1024;
}

/**
 * Check that a Package decompresses to no more than the limit, reading it in chunks so an
 * oversized Package never has to fit in memory. Used as part of Cacti's lib functionality.
 *
 * @param string $xmlfile The Package file.
 * @param int|null $limit The limit in bytes, import_package_max_bytes() when null.
 *
 * @return bool True when the file is readable and within the limit.
 */
function import_package_within_size_limit($xmlfile, $limit = null) {
	if ($limit === null) {
		$limit = import_package_max_bytes();
	}

	$f = (is_file($xmlfile) && is_readable($xmlfile) ? gzopen($xmlfile, 'rb') : false);

	if ($f === false) {
		return false;
	}

	$total = 0;

	// gzread() returns false or an empty string on a damaged stream, so
	// either ends the read and fails the check.
	do {
		$chunk  = gzread($f, 1048576);
		$total += strlen((string) $chunk);
	} while ($chunk != '' && $total <= $limit);

	$ok = ($chunk !== false && gzeof($f) && $total <= $limit);

	gzclose($f);

	if (!$ok) {
		cacti_log('WARNING: Package ' . $xmlfile . ' is damaged or decompresses past ' . $limit . ' bytes', false, 'IMPORT');
	}

	return $ok;
}

/**
 * Describe why an uploaded import file can not be read, so the import pages can report it
 * instead of silently redirecting. Used as part of Cacti's lib functionality.
 *
 * @param array $file The entry of $_FILES for the upload.
 *
 * @return string The reason, or an empty string when the file can be read.
 */
function import_upload_error($file) {
	$code = (is_array($file) && isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE);

	if ($code == UPLOAD_ERR_INI_SIZE || $code == UPLOAD_ERR_FORM_SIZE) {
		return __('The file is larger than the upload limit of %s.', ini_get('upload_max_filesize'));
	} elseif ($code == UPLOAD_ERR_NO_FILE) {
		return __('No file was uploaded.');
	} elseif ($code != UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_readable($file['tmp_name'])) {
		return __('The file upload failed with error code %d.', $code);
	} elseif (filesize($file['tmp_name']) == 0) {
		return __('The file is empty.');
	}

	return '';
}

/**
 * Handles the import package get public key. Used as part of Cacti's lib functionality.
 *
 * @param string $xmlfile The xmlfile.
 *
 * @return string The resulting string.
 */
function import_package_get_public_key($xmlfile) {
	$data = import_package_get_details($xmlfile);

	/* a file that names no key has no signer, so it is never given the Cacti key */
	return $data['public_key'] ?? '';
}

/**
 * Handles the import package get name. Used as part of Cacti's lib functionality.
 *
 * @param string $xmlfile The xmlfile.
 *
 * @return string The resulting string.
 */
function import_package_get_name($xmlfile) {
	$data = import_package_get_details($xmlfile);

	if (isset($data['name'])) {
		return $data['name'];
	} else {
		return __('Unknown');
	}
}

/**
 * Handles the import package get details. Used as part of Cacti's lib functionality.
 *
 * @param string $xmlfile The xmlfile.
 *
 * @return array An array of results.
 */
function import_package_get_details($xmlfile) {
	// An unreadable Package names no key, rather than falling back to the
	// Cacti key below.
	if (!import_package_within_size_limit($xmlfile)) {
		return array('public_key' => '');
	}

	$filename = "compress.zlib://$xmlfile";

	$return = array();
	$data = file_get_contents($filename, 'r');

	/* SECURITY: Disable external entity loading to prevent XXE on PHP < 8.0 */
	$disable_entities = false;
	if (LIBXML_VERSION < 20900) {
		$disable_entities = libxml_disable_entity_loader(true);
	}

	libxml_use_internal_errors(true);
	$xmlget = simplexml_load_string($data, 'SimpleXMLElement', LIBXML_NONET);
	libxml_use_internal_errors(false);

	if (LIBXML_VERSION < 20900) {
		libxml_disable_entity_loader($disable_entities);
	}

	if ($xmlget === false) {
		cacti_log('FATAL: Unable to parse package XML structure.', true, 'IMPORT', POLLER_VERBOSITY_LOW);

		return array();
	}

	$pkgarr = xml_to_array($xmlget);

	/* a plain template export has no package information block */
	if (!isset($pkgarr['info']) || !is_array($pkgarr['info'])) {
		return array();
	}

	$return = $pkgarr['info'];

	// A Package that names no key has no signer, so it is not given the Cacti key.
	if (isset($pkgarr['publickey']) && is_string($pkgarr['publickey'])) {
		$return['public_key'] = base64_decode($pkgarr['publickey']);
	} else {
		$return['public_key'] = '';
	}

	if (isset($pkgarr['publickeyname']) && is_string($pkgarr['publickeyname'])) {
		$return['public_key_name'] = base64_decode($pkgarr['publickeyname']);
	}

	if (isset($pkgarr['class'])) {
		$return['class'] = $pkgarr['class'];
	}

	if (!isset($return['name']) || is_array($return['name'])) {
		$return['name'] = 'Unknown';
	}

	if (!isset($return['tags']) || is_array($return['tags'])) {
		$return['tags'] = '';
	}

	if (!isset($return['installation']) || is_array($return['installation'])) {
		$return['installation'] = '';
	}

	if (!isset($return['version']) || is_array($return['version'])) {
		$return['version'] = 'Prior to 1.2.23';
	}

	return $return;
}

/**
 * Report, as a strict boolean, whether a Package is * signed by a key Cacti trusts. The verdict
 * is the return value itself, so a * caller can not treat a populated result as a pass
 * (GHSA-274c-97hj-pv2v). A * Package that carries no key names no signer, so there is nothing to
 * trust. Used as part of Cacti's lib functionality.
 *
 * @param string $xmlfile The Package to check.
 *
 * @return bool True when the Package carries an official or an accepted key.
 */
function import_validate_signature($xmlfile) : bool {
	// Read the raw package details rather than the get-public-key helper: that
	// helper substitutes Cacti's official key when <publickey> is absent, which
	// would let a Package that names no signer validate as trusted.
	$data = import_package_get_details($xmlfile);

	if (!is_array($data) || !isset($data['public_key']) || trim((string) $data['public_key']) === '') {
		return false;
	}

	return is_cacti_public_key(trim((string) $data['public_key']));
}

/**
 * Handles the import read package data. Used as part of Cacti's lib functionality.
 *
 * @param string $xmlfile The xmlfile.
 * @param mixed &$public_key The public key.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function import_read_package_data($xmlfile, &$public_key) {
	if (!import_package_within_size_limit($xmlfile)) {
		return false;
	}

	$public_key = import_package_get_public_key($xmlfile);

	$filename = "compress.zlib://$xmlfile";

	if (!is_cacti_public_key($public_key)) {
		cacti_log('FATAL: Package Public Key is not Official Cacti Public Key for Package ' . $filename, true, 'IMPORT', POLLER_VERBOSITY_LOW);
		return false;
	}

	$f   = fopen($filename, 'r');
	$xml = '';

	if (is_resource($f)) {
		while (!feof($f)) {
			$x = fgets($f);

			/* the stream reports its end late when the size is a multiple of the read buffer */
			if ($x === false && feof($f)) {
				break;
			}

			if (strlen((string) $x) == 0) {
				cacti_log('FATAL: Unable to read Cacti Package ' . $filename, true, 'IMPORT', POLLER_VERBOSITY_LOW);
				fclose($f);
				return false;
			} elseif (strpos($x, '<signature>') !== FALSE) {
				/* the line is left out of the signed text, so it may hold nothing but the signature */
				if (!preg_match('#^\s*<signature>([A-Za-z0-9+/=]*)</signature>\s*$#', $x, $matches)) {
					cacti_log('FATAL: Package signature line is not valid for ' . $filename, true, 'IMPORT', POLLER_VERBOSITY_LOW);
					fclose($f);
					return false;
				}

				$binary_signature = base64_decode($matches[1]);
				$x = "   <signature></signature>\n";

				cacti_log('NOTE: Got Package Signature', false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
			}

			$xml .= "$x";
		}

		fclose($f);
	} else {
		cacti_log('FATAL: Unable to open file ' . $filename, true, 'IMPORT', POLLER_VERBOSITY_LOW);
		return false;
	}

	// Verify Signature
	/* SECURITY: Reject keys below 2048 bits before attempting signature verification.
	 * 512-bit RSA keys are practically factorable (GHSA-8w9r-xmpr-5q3v), allowing
	 * an attacker to forge signatures and achieve RCE via crafted package imports. */
	$pkey = openssl_pkey_get_public($public_key);
	if ($pkey === false) {
		cacti_log('SECURITY: Package rejected - public key is invalid or unparseable (GHSA-8w9r-xmpr-5q3v)', false, 'IMPORT');
		return false;
	}
	$key_details = openssl_pkey_get_details($pkey);
	if ($key_details === false || $key_details['bits'] < 2048) {
		cacti_log('SECURITY: Package rejected - signing key is ' . ($key_details ? $key_details['bits'] : 'unknown') . ' bits (minimum 2048 required). GHSA-8w9r-xmpr-5q3v', false, 'IMPORT');
		return false;
	}

	if (strlen($public_key) < 200) {
		$ok = openssl_verify($xml, $binary_signature, $public_key, OPENSSL_ALGO_SHA1);
	} else {
		$ok = openssl_verify($xml, $binary_signature, $public_key, OPENSSL_ALGO_SHA256);
	}

	if ($ok == 1) {
		cacti_log('NOTE: File is Signed Correctly', false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
	} elseif ($ok == 0) {
		cacti_log('FATAL: File has been Tampered with.', false, 'IMPORT', POLLER_VERBOSITY_LOW);
		return false;
	} else {
		cacti_log('FATAL: Could not Verify Signature.', false, 'IMPORT', POLLER_VERBOSITY_LOW);
		return false;
	}

	cacti_log('Loading Plugin Information from package', false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);

	/* SECURITY: Disable external entity loading to prevent XXE on PHP < 8.0 */
	$disable_entities = false;
	if (LIBXML_VERSION < 20900) {
		$disable_entities = libxml_disable_entity_loader(true);
	}

	libxml_use_internal_errors(true);
	$xmlget = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
	libxml_use_internal_errors(false);

	if (LIBXML_VERSION < 20900) {
		libxml_disable_entity_loader($disable_entities);
	}

	if ($xmlget === false) {
		cacti_log('FATAL: Unable to parse XML structure.', true, 'IMPORT', POLLER_VERBOSITY_LOW);

		return false;
	}

	return import_package_check_contents(xml_to_array($xmlget));
}

/**
 * Check that a package holds what the import reads, before any of it is used.
 *
 * @param mixed $data The package, as returned by xml_to_array().
 *
 * @return mixed The package with its files as a list, or false when it is damaged.
 */
function import_package_check_contents($data) {
	$files = is_array($data) && isset($data['files']) && is_array($data['files']) && isset($data['files']['file']) && is_array($data['files']['file']) ? $data['files']['file'] : array();

	/* a single file is not wrapped in a list */
	if (isset($files['name']) || isset($files['data'])) {
		$files = array($files);
	}

	$damaged = !cacti_sizeof($files) || !isset($data['info']) || !is_array($data['info']);

	foreach ($files as $index => $file) {
		/* an empty file is read as an empty array */
		if (is_array($file) && isset($file['data']) && $file['data'] === array()) {
			$files[$index]['data'] = $file['data'] = '';
		}

		if (!is_array($file) || !isset($file['name'], $file['data'], $file['filesignature'])
			|| !is_string($file['name']) || !is_string($file['data']) || !is_string($file['filesignature'])) {
			$damaged = true;
		}
	}

	if ($damaged) {
		cacti_log('FATAL: The Package is damaged, its information or file list is incomplete.', true, 'IMPORT', POLLER_VERBOSITY_LOW);

		return false;
	}

	$data['files']['file'] = $files;

	return $data;
}

/**
 * This function will selectively import some or all of the components of a Cacti, Provide a
 * preview of the import, or provide information about the Package depending upon the settings
 * provided below. This function can also read from the $_REQUEST environment certain overrides
 * for Graph Size, and Image format when importing through the GUI. Used as part of Cacti's lib
 * functionality.
 *
 * @param string $xmlfile The XML file to process.
 * @param int $profile_id The Data Source Profile to use for the packages.
 * @param bool $remove_orphans Boolean true to remove Graph Template orphans after import.
 * @param bool $replace_svalues Boolean that if true, all suggested values for Graph Templates and
 *   Data Templates will be replaced with the values in the package.
 * @param bool $preview If true, only generate a preview of what will be imported and the
 *   corresponding changes.
 * @param bool $info_only Return only the information about the package, not details.
 * @param bool $limitex Limit the execution time to 50 seconds to process for larger packages.
 * @param array $import_hashes The hashes to import from the package.
 * @param array $import_files The XML resource files and script files to import from the package.
 * @param string $class The Class of the Package in the case of a Device Template.
 * @param bool $keep_existing_files If true, script and resource files that already exist are
 *   left in place instead of being replaced by the copy embedded in the package.
 *
 * @return mixed The results of the import package.
 */
function import_package($xmlfile, $profile_id = 1, $remove_orphans = false, $replace_svalues = false,
	$preview = false, $info_only = false, $limitex = true, $import_hashes = array(), $import_files = array(), $class = '',
	$keep_existing_files = false) {

	global $config, $preview_only;

	$preview_only = $preview;
	$public_key   = '';
	$debug_data   = array();

	/* set new timeout and memory settings */
	if ($limitex) {
		ini_set('max_execution_time', '50');
		ini_set('memory_limit', '-1');
	}

	if (!import_validate_signature($xmlfile)) {
		cacti_log('FATAL: Package signature validation failed for ' . $xmlfile, true, 'IMPORT', POLLER_VERBOSITY_LOW);

		return false;
	}

	$data = import_read_package_data($xmlfile, $public_key);

	if (!$data) {
		return false;
	}

	$filestatus = array();

	if ($info_only) {
		return $data['info'];
	}

	cacti_log('Verifying each files signature', false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);

	foreach ($data['files']['file'] as $f) {
		$binary_signature = base64_decode($f['filesignature']);
		$fdata = base64_decode($f['data']);

		if (strlen($public_key) < 200) {
			$ok = openssl_verify($fdata, $binary_signature, $public_key, OPENSSL_ALGO_SHA1);
		} else {
			$ok = openssl_verify($fdata, $binary_signature, $public_key, OPENSSL_ALGO_SHA256);
		}

		if ($ok == 1) {
			cacti_log('NOTE: File OK: ' . $f['name'], false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
		} else {
			cacti_log('FATAL: Could not Verify Signature for file: ' . $f['name'], true, 'IMPORT', POLLER_VERBOSITY_LOW);
			return false;
		}
	}

	if (!$preview) {
		cacti_log('Processing Files for Import', false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
	} else {
		cacti_log('Processing Files for Preview', false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
	}

	foreach ($data['files']['file'] as $f) {
		$fdata = base64_decode($f['data']);
		$name = $f['name'];

		$normalized_name = str_replace('\\', '/', $name);

		/* A crafted package could write outside base_path via '..' in the file
		 * name; 'resource/../target.php' still contains 'resource/' and slipped
		 * past the check below (GHSA-vp35-4h28-r883). Reject traversal, NUL, and
		 * absolute paths before deriving the destination. */
		if (strpos($name, chr(0)) !== false || preg_match('#(^|/)\.\.(/|$)#', $normalized_name)) {
			cacti_log("WARNING: Skipping package file with path traversal attempt: $name", false, 'IMPORT');

			continue;
		}

		if (preg_match('#^([/\\\\]|[A-Za-z]:)#', $name)) {
			cacti_log("WARNING: Skipping package file with absolute path: $name", false, 'IMPORT');

			continue;
		}

		/* script and resource files are written only below those two directories */
		$is_install_file = preg_match('#^(scripts|resource)/#', $normalized_name);

		if (!$is_install_file && (strpos($normalized_name, 'scripts/') !== false || strpos($normalized_name, 'resource/') !== false)) {
			cacti_log("WARNING: Skipping package file outside the scripts and resource directories: $name", false, 'IMPORT');

			continue;
		}

		if ($is_install_file) {
			$filename = $config['base_path'] . "/$name";

			if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $name)) {
				cacti_log('FATAL: Stream wrapper rejected in import file name: ' . $name, true, 'IMPORT', POLLER_VERBOSITY_LOW);
				$filestatus[$filename] = __('stream wrapper rejected');
				continue;
			}

			$validated_path = validate_relative_path_within($name, $config['base_path']);

			if ($validated_path === false) {
				cacti_log('FATAL: Path traversal detected in import file name: ' . $name, true, 'IMPORT', POLLER_VERBOSITY_LOW);
				$filestatus[$filename] = __('path traversal rejected');
				continue;
			}

			$filename = $validated_path;

			if (!$preview) {
				if ($keep_existing_files && file_exists($filename)) {
					/* The installer imports the packages shipped with this release.  Their
					 * embedded copies of shared scripts and resource files can be older than
					 * the copies shipped alongside them, and replacing those would undo fixes
					 * made since the packages were built. */
					$filestatus[$filename] = __('kept existing');

					cacti_log('Keeping existing file: ' . $filename, false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
				} elseif (!cacti_sizeof($import_files) || in_array($name, $import_files)) {
					cacti_log('Writing file: ' . $filename, false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);

					if ((is_writeable(dirname($filename)) && !file_exists($filename)) || is_writable($filename)) {
						$file = fopen($filename, 'wb');

						if (is_resource($file)) {
							fwrite($file , $fdata, strlen($fdata));
							fclose($file);
							clearstatcache();
							$filestatus[$filename] = __('written');
						} else {
							$filestatus[$filename] = __('could not open');
						}

						if (!file_exists($filename)) {
							cacti_log('FATAL: Unable to create directory: ' . $filename, true, 'IMPORT', POLLER_VERBOSITY_LOW);

							$filestatus[$filename] = __('not exists');
						}
					} else {
						$filestatus[$filename] = __('not writable');
					}

					cacti_log('Write Status file: ' . $filename . ', with Status ' . $filestatus[$filename], false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
				}
			} else {
				cacti_log('Previewing file: ' . $filename, false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);

				$new = md5($fdata);

				if (file_exists($filename)) {
					$existing = md5_file($filename);
				}

				if (is_writeable(dirname($filename))) {
					if (file_exists($filename) && is_writable($filename)) {
						if ($new === $existing) {
							$filestatus[$filename] = 'writable, identical';
						} else {
							$filestatus[$filename] = 'writable, differences';
						}
					} elseif (file_exists($filename) && is_writeable($filename)) {
						$filestatus[$filename] = 'writable, new';
					} elseif (file_exists($filename) && !is_writeable($filename)) {
						if ($new === $existing) {
							$filestatus[$filename] = 'not writable, identical';
						} else {
							$filestatus[$filename] = 'not writable, differences';
						}
					} else {
						$filestatus[$filename] = 'writable, new';
					}
				} elseif (file_exists($filename)) {
					if ($new === $existing) {
						$filestatus[$filename] = 'not writable, identical';
					} else {
						$filestatus[$filename] = 'not writable, differences';
					}
				} else {
					$filestatus[$filename] = 'not writable, new';
				}
			}
		} else {
			if (!$preview) {
				cacti_log('Importing XML Data for ' . $name, false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
			} else {
				cacti_log('Previewing XML Data for ' . $name, false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
			}

			$result = import_xml_data($fdata, false, $profile_id, $remove_orphans, $replace_svalues, $import_hashes, $class);

			if ($result === false) {
				return false;
			}

			/* a Package can carry several template files, so keep the results of each */
			$debug_data = array_merge_recursive($debug_data, $result);
		}
	}

	if (!$preview) {
		cacti_log('File creation complete', false, 'IMPORT', POLLER_VERBOSITY_MEDIUM);
	}

	return array($debug_data, $filestatus);
}

/**
 * Handles the XML to graph template. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 * @param string $hash_version The hash version.
 * @param bool $remove_orphans The remove orphans.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_graph_template($hash, &$xml_array, &$hash_cache, $hash_version, $remove_orphans = false) {
	global $struct_graph, $struct_graph_item, $fields_graph_template_input_edit, $cacti_version_codes;
	global $preview_only, $graph_item_types, $import_debug_info;

	/* track changes */
	$status = 0;

	/* Validate every dynamic graph-item field before the import writes any
	 * template records. Import is a separate producer from the web form and must
	 * enforce the same invariant at the data handoff boundary. */
	$available_graph_item_hashes = array();

	if (isset($xml_array['items']) && is_array($xml_array['items'])) {
		foreach (array_keys($xml_array['items']) as $item_hash) {
			$parsed_item_hash = parse_xml_hash($item_hash);

			if ($parsed_item_hash === false) {
				cacti_log('ERROR: Graph template import refused an invalid Graph Item hash', false, 'SECURITY');

				return false;
			}

			$available_graph_item_hashes[$parsed_item_hash['hash']] = true;
		}
	}

	/* a Graph Template without inputs is exported with an empty element */
	if (isset($xml_array['inputs']) && $xml_array['inputs'] !== '' && !is_array($xml_array['inputs'])) {
		return false;
	}

	if (isset($xml_array['inputs']) && is_array($xml_array['inputs'])) {
		foreach ($xml_array['inputs'] as $item_array) {
			$column_name = is_array($item_array) && isset($item_array['column_name'])
				? xml_character_decode($item_array['column_name'])
				: null;

			if (!graph_template_input_column_is_allowed($column_name) || !isset($item_array['items']) || !is_string($item_array['items'])) {
				cacti_log('ERROR: Graph template import refused an invalid Graph Item Input field', false, 'SECURITY');

				return false;
			}

			foreach (array_filter(explode('|', $item_array['items']), 'strlen') as $item_hash) {
				$parsed_item_hash = parse_xml_hash($item_hash);

				if ($parsed_item_hash === false || !isset($available_graph_item_hashes[$parsed_item_hash['hash']])) {
					cacti_log('ERROR: Graph template import refused an unresolved Graph Item Input relationship', false, 'SECURITY');

					return false;
				}
			}
		}
	}

	/* import into: graph_templates */
	$_graph_template_id = db_fetch_cell_prepared('SELECT id
		FROM graph_templates
		WHERE hash = ?',
		array($hash));

	if (!empty($_graph_template_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM graph_templates
			WHERE id = ?',
			array($_graph_template_id));
	} else {
		$previous_data = array();
	}

	$save['id']   = (empty($_graph_template_id) ? '0' : $_graph_template_id);
	$save['hash'] = $hash;
	$save['name'] = $xml_array['name'];

	if (isset($xml_array['multiple'])) {
		$save['multiple'] = $xml_array['multiple'];
	}

	if (isset($xml_array['test_source'])) {
		$save['test_source'] = $xml_array['test_source'];
	} else {
		$save['test_source'] = read_config_option('default_test_source');
	}

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'graph_templates');

	if (!$preview_only) {
		$graph_template_id = sql_save($save, 'graph_templates');

		/* sql_save() returns no id when the row was not stored, so stop rather than write the rest against it */
		if (empty($graph_template_id)) {
			return false;
		}

		$hash_cache['graph_template'][$hash] = $graph_template_id;
	} else {
		$graph_template_id = $_graph_template_id;
		$hash_cache['graph_template'][$hash] = $graph_template_id;
	}

	/* import into: graph_templates_graph */
	unset($save);
	$save['id'] = (empty($_graph_template_id) ? '0' : db_fetch_cell_prepared('SELECT gtg.id
		FROM graph_templates AS gt
		INNER JOIN graph_templates_graph AS gtg
		ON gt.id = gtg.graph_template_id
		WHERE gt.id = ?
		AND gtg.local_graph_id = 0',
		array($graph_template_id)));

	if (!empty($_graph_template_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM graph_templates_graph
			WHERE id = ?',
			array($save['id']));
	} else {
		$previous_data = array();
	}

	$save['graph_template_id'] = $graph_template_id;

	foreach ($struct_graph as $field_name => $field_array) {
		/* make sure this field exists in the xml array first */
		if (isset($xml_array['graph']['t_' . $field_name])) {
			$save['t_' . $field_name] = $xml_array['graph']['t_' . $field_name];
		}

		/* make sure this field exists in the xml array first */
		if (isset($xml_array['graph'][$field_name])) {
			if ($field_name == 'unit_exponent_value' && $xml_array['graph'][$field_name] == '0') {
				$save[$field_name] = '';
			} elseif ($field_name == 'graph_width') {
				if (isset_request_var('graph_width') && !isempty_request_var('graph_width')) {
					$save[$field_name] = get_filter_request_var('graph_width');
				} else {
					$save[$field_name] = read_config_option('default_graph_width');
				}
			} elseif ($field_name == 'graph_height') {
				if (isset_request_var('graph_height') && !isempty_request_var('graph_height')) {
					$save[$field_name] = get_filter_request_var('graph_height');
				} else {
					$save[$field_name] = read_config_option('default_graph_height');
				}
			} elseif ($field_name == 'image_format_id') {
				if (isset_request_var('image_format') && !isempty_request_var('image_format')) {
					$save[$field_name] = get_filter_request_var('image_format');
				} else {
					$save[$field_name] = read_config_option('default_image_format');
				}
			} else {
				$save[$field_name] = xml_character_decode($xml_array['graph'][$field_name]);
			}
		}
	}

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'graph_templates_graph');

	if (!$preview_only) {
		$graph_template_graph_id = sql_save($save, 'graph_templates_graph');

		if (empty($graph_template_graph_id)) {
			return false;
		}
	} else {
		$graph_template_graph_id = $save['id'];
	}

	/* import into: graph_templates_item */
	if (is_array($xml_array['items'] ?? null)) {
		$new_items = array();

		if ($graph_template_id > 0) {
			$items = db_fetch_assoc_prepared('SELECT *
				FROM graph_templates_item
				WHERE graph_template_id = ?
				AND local_graph_id = 0',
				array($graph_template_id));

			if (cacti_sizeof($items)) {
				foreach($items as $item) {
					/* an item without a hash can not be matched against the file */
					if ($item['hash'] != '') {
						$orphaned_items[$item['hash']] = $item;
					}
				}
			}
		} else {
			$orphaned_items = array();
		}

		foreach ($xml_array['items'] as $item_hash => $item_array) {
			/* parse information from the hash */
			$parsed_hash = parse_xml_hash($item_hash);

			/* mark present hashes */
			if (isset($orphaned_items[$parsed_hash['hash']])) {
				unset($orphaned_items[$parsed_hash['hash']]);
			}

			/* invalid/wrong hash */
			if ($parsed_hash == false) {
				return false;
			}

			unset($save);
			$_graph_template_item_id = db_fetch_cell_prepared('SELECT id
				FROM graph_templates_item
				WHERE hash = ?
				AND graph_template_id = ?
				AND local_graph_id = 0',
				array($parsed_hash['hash'], $graph_template_id));

			if (!empty($_graph_template_item_id)) {
				$previous_data = db_fetch_row_prepared('SELECT *
					FROM graph_templates_item
					WHERE id = ?',
					array($_graph_template_item_id));
			} else {
				$previous_data = array();
			}

			$save['id']                = (empty($_graph_template_item_id) ? '0' : $_graph_template_item_id);
			$save['hash']              = $parsed_hash['hash'];
			$save['graph_template_id'] = $graph_template_id;

			foreach ($struct_graph_item as $field_name => $field_array) {
				/* make sure this field exists in the xml array first */
				if (isset($item_array[$field_name])) {
					/* is the value of this field a hash or not? */
					if (preg_match('/hash_([a-f0-9]{2})([a-f0-9]{4})([a-f0-9]{32})/', $item_array[$field_name])) {
						$save[$field_name] = resolve_hash_to_id($item_array[$field_name], $hash_cache, 'graph_templates_item');
					} elseif (($field_name == 'color_id') && (cacti_color_hex_valid($item_array[$field_name])) && (get_version_index($parsed_hash['version']) >= get_version_index('0.8.5'))) { /* treat the 'color' field differently */
						$color_id = db_fetch_cell_prepared('SELECT id
							FROM colors
							WHERE hex = ?',
							array($item_array[$field_name]));

						if (empty($color_id) && !$preview_only) {
							db_execute_prepared('INSERT INTO colors (
								hex) VALUES (?)',
								array($item_array[$field_name]));

							$color_id = db_fetch_insert_id();
						}

						if (empty($color_id) && $preview_only) {
							$color_id = $item_array[$field_name];
						}

						$save[$field_name] = $color_id;
					} else {
						$save[$field_name] = xml_character_decode($item_array[$field_name]);
					}
				}
			}

			if (!empty($_graph_template_id)) {
				if (!cacti_sizeof($previous_data)) {
					$new_items[$parsed_hash['hash']] = $save;
				}
			}

			/* check for status changes */
			$status += compare_data($save, $previous_data, 'graph_templates_item');

			if (!$preview_only) {
				$graph_template_item_id = sql_save($save, 'graph_templates_item');

				if (empty($graph_template_item_id)) {
					return false;
				}

				$hash_cache['graph_template_item'][$parsed_hash['hash']] = $graph_template_item_id;
			} else {
				$hash_cache['graph_template_item'][$parsed_hash['hash']] = $_graph_template_item_id;
			}
		}
	}

	/* import into: graph_template_input */
	if (is_array($xml_array['inputs'] ?? null)) {
		foreach ($xml_array['inputs'] as $item_hash => $item_array) {
			/* parse information from the hash */
			$parsed_hash = parse_xml_hash($item_hash);

			/* invalid/wrong hash */
			if ($parsed_hash == false) {
				return false;
			}

			unset($save);
			$_graph_template_input_id = db_fetch_cell_prepared('SELECT id
				FROM graph_template_input
				WHERE hash = ?
				AND graph_template_id = ?',
				array($parsed_hash['hash'], $graph_template_id));

			if (!empty($_graph_template_input_id)) {
				$previous_data = db_fetch_row_prepared('SELECT *
					FROM graph_template_input
					WHERE id = ?',
					array($_graph_template_input_id));
			} else {
				$previous_data = array();
			}

			$save['id']                = (empty($_graph_template_input_id) ? '0' : $_graph_template_input_id);
			$save['hash']              = $parsed_hash['hash'];
			$save['graph_template_id'] = $graph_template_id;

			foreach ($fields_graph_template_input_edit as $field_name => $field_array) {
				/* make sure this field exists in the xml array first */
				if (isset($item_array[$field_name])) {
					$save[$field_name] = xml_character_decode($item_array[$field_name]);
				}
			}

			/* check for status changes */
			$status += compare_data($save, $previous_data, 'graph_template_input');

			if (!$preview_only) {
				$graph_template_input_id = sql_save($save, 'graph_template_input');

				if (empty($graph_template_input_id)) {
					return false;
				}

				$hash_cache['graph_template_input'][$parsed_hash['hash']] = $graph_template_input_id;

				/* import into: graph_template_input_defs */
				$hash_items = explode('|', $item_array['items']);

				if (!empty($hash_items[0])) {
					for ($i=0; $i<cacti_count($hash_items); $i++) {
						/* parse information from the hash */
						$parsed_hash = parse_xml_hash($hash_items[$i]);

						/* invalid/wrong hash */
						if ($parsed_hash == false) {
							return false;
						}

						if (isset($hash_cache['graph_template_item'][$parsed_hash['hash']])) {
							db_execute_prepared('REPLACE INTO graph_template_input_defs
								(graph_template_input_id, graph_template_item_id)
								VALUES (?, ?)',
								array($graph_template_input_id, $hash_cache['graph_template_item'][$parsed_hash['hash']]));
						}
					}
				}
			}
		}
	}

	/* status information that will be presented to the user */
	$import_debug_info['type']   = (empty($_graph_template_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
	$import_debug_info['hash']   = $hash;
	$import_debug_info['title']  = $xml_array['name'];
	$import_debug_info['result'] = ($preview_only ? 'preview':(empty($graph_template_id) ? 'fail' : 'success'));

	if (isset($new_items) && cacti_sizeof($new_items)) {
		$new_text = array();

		foreach($new_items as $item) {
			$new_text[] = 'New Graph Items, Type: ' . $graph_item_types[$item['graph_type_id']] . ', Text Format: ' . $item['text_format'] . ', Value: ' . $item['value'];
		}

		$import_debug_info['new_items'] = $new_text;
	}

	if (isset($orphaned_items) && cacti_sizeof($orphaned_items)) {
		$orphan_text = array();

		foreach($orphaned_items as $item) {
			if (!$preview_only && $remove_orphans) {
				$orphan_text[] = 'Removed Orphaned Graph Items, Type: ' . $graph_item_types[$item['graph_type_id']] . ', Text Format: ' . $item['text_format'] . ', Value: ' . $item['value'];

				db_execute_prepared('DELETE FROM graph_templates_item
					WHERE id = ?
					AND graph_template_id = ?
					AND local_graph_id = 0',
					array($item['id'], $graph_template_id));

				db_execute_prepared('DELETE FROM graph_templates_item
					WHERE local_graph_template_item_id = ?',
					array($item['id']));
			} else {
				$orphan_text[] = 'Found Orphaned Graph Items, Type: ' . $graph_item_types[$item['graph_type_id']] . ', Text Format: ' . $item['text_format'] . ', Value: ' . $item['value'];
			}
		}

		$import_debug_info['orphans'] = $orphan_text;

		if (!$preview_only && $remove_orphans) {
			retemplate_graphs($graph_template_id);
		}
	}

	return $hash_cache;
}

/**
 * Handles the XML to data template. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 * @param bool $import_as_new The import as new.
 * @param int $profile_id The profile ID.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_data_template($hash, &$xml_array, &$hash_cache, $import_as_new, $profile_id) {
	global $struct_data_source, $struct_data_source_item, $import_template_profiles, $preview_only;
	global $ignorable_hashes, $import_debug_info, $legacy_template;

	/* track changes */
	$status = 0;

	/* import into: data_template */
	$_data_template_id = db_fetch_cell_prepared('SELECT id
		FROM data_template
		WHERE hash = ?',
		array($hash));

	if (!empty($_data_template_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM data_template
			WHERE id = ?',
			array($_data_template_id));
	} else {
		$previous_data = array();
	}

	$save['id']   = (empty($_data_template_id) ? '0' : $_data_template_id);
	$save['hash'] = $hash;
	$save['name'] = $xml_array['name'];

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'data_template');

	if (!$preview_only) {
		$data_template_id = sql_save($save, 'data_template');

		if (empty($data_template_id)) {
			return false;
		}

		$hash_cache['data_template'][$hash] = $data_template_id;
	} else {
		$data_template_id = $_data_template_id;

		$hash_cache['data_template'][$hash] = $_data_template_id;
	}

	/* import into: data_template_data */
	unset($save);
	$save['id'] = (empty($_data_template_id) ? '0' : db_fetch_cell_prepared('SELECT dtd.id
		FROM data_template AS dt
		INNER JOIN data_template_data AS dtd
		ON dt.id=dtd.data_template_id
		WHERE dt.id = ?
		AND dtd.local_data_id = 0',
		array($data_template_id)));

	if (!empty($save['id'])) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM data_template_data
			WHERE id = ?',
			array($save['id']));
	} else {
		$previous_data = array();
	}

	/* use the default profile when none was chosen */
	if ($profile_id <= 0) {
		$profile_id = (int) db_fetch_cell('SELECT id
			FROM data_source_profiles
			ORDER BY `default`
			DESC LIMIT 1');
	}

	$save['data_template_id'] = $data_template_id;
	$save['data_source_profile_id'] = $profile_id;

	foreach ($struct_data_source as $field_name => $field_array) {
		/* make sure this field exists in the xml array first */
		if (isset($xml_array['ds']['t_' . $field_name])) {
			$save['t_' . $field_name] = $xml_array['ds']['t_' . $field_name];
		}

		/* make sure this field exists in the xml array first */
		if (isset($xml_array['ds'][$field_name])) {
			/* is the value of this field a hash or not? */
			if ($field_name == 'data_source_profile_id') {
				$save[$field_name] = $profile_id;
			} elseif (preg_match('/hash_([a-f0-9]{2})([a-f0-9]{4})([a-f0-9]{32})/', $xml_array['ds'][$field_name])) {
				$save[$field_name] = resolve_hash_to_id($xml_array['ds'][$field_name], $hash_cache, 'data_template_data');
			} else {
				$save[$field_name] = xml_character_decode($xml_array['ds'][$field_name]);
			}
		}
	}

	/* set the rrd_step */
	$save['rrd_step'] = db_fetch_cell_prepared('SELECT step
		FROM data_source_profiles
		WHERE id = ?',
		array($profile_id));

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'data_template_data');

	if (!$preview_only) {
		$data_template_data_id = sql_save($save, 'data_template_data');

		if (empty($data_template_data_id)) {
			return false;
		}

		/* a new profile from this file is linked to the Data Templates that refer to it */
		$import_template_profiles[$data_template_data_id] = (string) ($xml_array['ds']['data_source_profile_id'] ?? '');
	}

	/* import into: data_template_rrd */
	if (is_array($xml_array['items'] ?? null)) {
		foreach ($xml_array['items'] as $item_hash => $item_array) {
			/* parse information from the hash */
			$parsed_hash = parse_xml_hash($item_hash);

			/* invalid/wrong hash */
			if ($parsed_hash == false) {
				return false;
			}

			unset($save);
			$_data_template_rrd_id = db_fetch_cell_prepared('SELECT id
				FROM data_template_rrd
				WHERE hash = ?
				AND data_template_id = ?
				AND local_data_id = 0',
				array($parsed_hash['hash'], $data_template_id));

			if (!empty($_data_template_rrd_id)) {
				$previous_data = db_fetch_row_prepared('SELECT *
					FROM data_template_rrd
					WHERE id = ?',
					array($_data_template_rrd_id));
			} else {
				$previous_data = array();
			}

			$save['id']               = (empty($_data_template_rrd_id) ? '0' : $_data_template_rrd_id);
			$save['hash']             = $parsed_hash['hash'];
			$save['data_template_id'] = $data_template_id;

			foreach ($struct_data_source_item as $field_name => $field_array) {
				/* make sure this field exists in the xml array first */
				if (isset($item_array['t_' . $field_name])) {
					$save['t_' . $field_name] = $item_array['t_' . $field_name];
				}

				/* make sure this field exists in the xml array first */
				if (isset($item_array[$field_name])) {
					/* is the value of this field a hash or not? */
					if (preg_match('/hash_([a-f0-9]{2})([a-f0-9]{4})([a-f0-9]{32})/', $item_array[$field_name])) {
						$save[$field_name] = resolve_hash_to_id($item_array[$field_name], $hash_cache, 'data_template_rrd');
					} else {
						$save[$field_name] = xml_character_decode($item_array[$field_name]);
					}
				}
			}

			/* setup the rrd_heartbeat based upon the profiles setting */
			if ($import_as_new === false) {
				$save['rrd_heartbeat'] = db_fetch_cell_prepared('SELECT heartbeat
					FROM data_source_profiles
					WHERE id = ?',
					array($profile_id));
			}

			if ($legacy_template) {
				if ($save['data_source_type_id'] == 1 || $save['data_source_type_id'] == 4) {
					if ($save['rrd_maximum'] == '0' && $save['rrd_minimum'] == '0') {
						$save['rrd_maximum'] = 'U';
					}
				} elseif ($save['data_source_type_id'] == 3 || $save['data_source_type_id'] == 7) {
					if ($save['rrd_maximum'] == '0' && $save['rrd_minimum'] == '0') {
						$save['rrd_maximum'] = 'U';
						$save['rrd_minimum'] = 'U';
					}
				}
			}

			/* check for status changes */
			$status += compare_data($save, $previous_data, 'data_template_rrd');

			if (!$preview_only) {
				$data_template_rrd_id = sql_save($save, 'data_template_rrd');

				if (empty($data_template_rrd_id)) {
					return false;
				}

				if ($legacy_template) {
					// Correct max values in templates and data sources: GAUGE/ABSOLUTE (1,4)
					db_execute_prepared("UPDATE data_template_rrd
						SET rrd_maximum='U'
						WHERE rrd_maximum = '0'
						AND rrd_minimum = '0'
						AND data_template_id = ?
						AND data_source_type_id IN(1,4)",
						array($data_template_id));

					// Correct min/max values in templates and data sources: DERIVE/DDERIVE (3,7)
					db_execute_prepared("UPDATE data_template_rrd
						SET rrd_maximum='U', rrd_minimum='U'
						WHERE (rrd_maximum = '0' OR rrd_minimum = '0')
						AND data_template_id = ?
						AND data_source_type_id IN(3,7)",
						array($data_template_id));
				}

				$hash_cache['data_template_item'][$parsed_hash['hash']] = $data_template_rrd_id;
			} else {
				$hash_cache['data_template_item'][$parsed_hash['hash']] = $_data_template_rrd_id;
			}
		}
	}

	/* import into: data_input_data */
	if (!$preview_only) {
		$data_input_id = db_fetch_cell_prepared('SELECT data_input_id
			FROM data_template_data
			WHERE id = ?',
			array($data_template_data_id));

		/* a field of another Data Input Method is never used, so drop rows a previous import left */
		db_execute_prepared('DELETE FROM data_input_data
			WHERE data_template_data_id = ?
			AND data_input_field_id NOT IN (
				SELECT id
				FROM data_input_fields
				WHERE data_input_id = ?
			)',
			array($data_template_data_id, $data_input_id));

		if (is_array($xml_array['data'] ?? null)) {
			foreach ($xml_array['data'] as $item_hash => $item_array) {
				if (!is_array($item_array) || !isset($item_array['data_input_field_id']) || !is_string($item_array['data_input_field_id'])) {
					continue;
				}

				$data_hash = parse_xml_hash($item_array['data_input_field_id']);

				if ($data_hash === false) {
					continue;
				}

				// Skip bad SNMP port hashes
				if (array_search($data_hash['hash'], $ignorable_hashes) !== false) {
					continue;
				}

				unset($save);
				$save['data_template_data_id'] = $data_template_data_id;
				$save['data_input_field_id']   = resolve_hash_to_id($item_array['data_input_field_id'], $hash_cache, 'data_input_data');

				/**
				 * fix legacy broken input fields for type_code (index_type, index_value, output_type) which
				 * should always be checked
				 */
				$field = db_fetch_row_prepared('SELECT type_code, data_input_id
					FROM data_input_fields
					WHERE id = ?',
					array($save['data_input_field_id']));

				/* the template may still list the fields of the Data Input Method it used before */
				if (cacti_sizeof($field) && $field['data_input_id'] != $data_input_id) {
					continue;
				}

				$type_code = $field['type_code'] ?? '';

				if ($type_code == 'index_type' || $type_code == 'index_value' || $type_code == 'output_type') {
					$save['t_value'] = 'on';
				} else {
					$save['t_value'] = $item_array['t_value'] ?? '';
				}

				$save['value'] = xml_character_decode($item_array['value'] ?? '');

				if (!empty($save['data_input_field_id'])) {
					sql_save($save, 'data_input_data', array('data_template_data_id', 'data_input_field_id'), false);
				} else {
					cacti_log('Import Error: Failed to insert into data_input_data table', false, POLLER_VERBOSITY_HIGH);
				}
			}
		}

		/* push out field mappings for the data collector */
		db_execute_prepared('REPLACE INTO poller_data_template_field_mappings
			SELECT dtr.data_template_id, dif.data_name,
			GROUP_CONCAT(DISTINCT dtr.data_source_name ORDER BY dtr.data_source_name) AS data_source_names,
			NOW() AS last_updated
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON gti.task_item_id = dtr.id
			INNER JOIN data_input_fields AS dif
			ON dtr.data_input_field_id = dif.id
			WHERE dtr.local_data_id = 0
			AND gti.local_graph_id = 0
			AND dtr.data_template_id = ?
			GROUP BY dtr.data_template_id, dif.data_name', array($data_template_id));
	}

	/* status information that will be presented to the user */
	$import_debug_info['type']   = (empty($_data_template_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
	$import_debug_info['hash']   = $hash;
	$import_debug_info['title']  = $xml_array['name'];
	$import_debug_info['result'] = ($preview_only ? 'preview':(empty($data_template_id) ? 'fail' : 'success'));

	return $hash_cache;
}

/**
 * Handles the XML to data query. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 * @param mixed &$files The files.
 * @param bool $replace_svalues The replace svalues.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_data_query($hash, &$xml_array, &$hash_cache, &$files, $replace_svalues = false) {
	global $config, $fields_data_query_edit, $fields_data_query_item_edit, $preview_only, $import_debug_info;

	/* track changes */
	$status = 0;

	/* import into: snmp_query */
	$_data_query_id = db_fetch_cell_prepared('SELECT id
		FROM snmp_query
		WHERE hash = ?',
		array($hash));

	if (!empty($_data_query_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM snmp_query
			WHERE id = ?',
			array($_data_query_id));
	} else {
		$previous_data = array();
	}

	$save['id']     = (empty($_data_query_id) ? '0' : $_data_query_id);
	$save['hash']   = $hash;

	foreach ($fields_data_query_edit as $field_name => $field_array) {
		/* make sure this field exists in the xml array first */
		if (isset($xml_array[$field_name])) {
			/* is the value of this field a hash or not? */
			if (preg_match('/hash_([a-f0-9]{2})([a-f0-9]{4})([a-f0-9]{32})/', $xml_array[$field_name])) {
				$save[$field_name] = resolve_hash_to_id($xml_array[$field_name], $hash_cache, 'snmp_query');
			} else {
				$save[$field_name] = xml_character_decode($xml_array[$field_name]);
			}
		}
	}

	if (isset($save['xml_path'])) {
		$path = str_replace('<path_cacti>', $config['base_path'], (string) $save['xml_path']);

		// GHSA-m67r-fcmw-gvv7: confine the imported path to the Cacti tree so it cannot probe arbitrary files.
		// Resolve only the trusted base; a lexical prefix/traversal check gates the attacker value so
		// realpath() never touches a UNC/remote path (which on Windows would initiate SMB access) before containment is proven.
		$allowed_base = realpath($config['base_path']);
		$base_norm    = ($allowed_base !== false) ? str_replace('\\', '/', $allowed_base) : false;
		$path_norm    = str_replace('\\', '/', $path);

		/* <path_cacti> is replaced with the configured base, which can be a symbolic link or differ in case from the resolved one */
		$config_norm = str_replace('\\', '/', $config['base_path']);

		$lexically_contained = ($base_norm !== false
			&& (strpos($path_norm, $base_norm . '/') === 0 || strpos($path_norm, $config_norm . '/') === 0)
			&& strpos($path_norm, '/../') === false
			&& substr($path_norm, -3) !== '/..');

		if (!$lexically_contained) {
			$files[$path] = 'missing';

			/* such a file is never read, so keep the stored path rather than this one */
			unset($save['xml_path']);
		} else {
			// Candidate is lexically inside the tree; canonicalize now to catch symlink escapes.
			$resolved = realpath($path);

			/* get_data_query_array() also reads a resource directory that is a symbolic link */
			$in_resource = cacti_path_is_within($path, $config['base_path'] . '/resource');

			if ($resolved === false || (!$in_resource && strpos(str_replace('\\', '/', $resolved) . '/', $base_norm . '/') !== 0)) {
				$files[$path] = 'missing';

				if ($resolved !== false) {
					unset($save['xml_path']);
				}
			} elseif (!is_readable($resolved)) {
				$files[$path] = 'notreadable';
			} else {
				$files[$path] = 'found';
			}
		}
	}

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'snmp_query');

	if (!$preview_only) {
		$data_query_id = sql_save($save, 'snmp_query');

		if (empty($data_query_id)) {
			return false;
		}

		$hash_cache['data_query'][$hash] = $data_query_id;

		update_replication_crc(0, 'poller_replicate_snmp_query_crc');
	} else {
		$data_query_id = $_data_query_id;

		$hash_cache['data_query'][$hash] = $_data_query_id;
	}

	/* import into: snmp_query_graph */
	if (is_array($xml_array['graphs'] ?? null)) {
		foreach ($xml_array['graphs'] as $item_hash => $item_array) {
			/* parse information from the hash */
			$parsed_hash = parse_xml_hash($item_hash);

			/* invalid/wrong hash */
			if ($parsed_hash == false) {
				return false;
			}

			unset($save);
			$_data_query_graph_id = db_fetch_cell_prepared('SELECT id
				FROM snmp_query_graph
				WHERE hash = ?
				AND snmp_query_id = ?',
				array($parsed_hash['hash'], $data_query_id));

			if (!empty($_data_query_graph_id)) {
				$previous_data = db_fetch_row_prepared('SELECT *
					FROM snmp_query_graph
					WHERE id = ?',
					array($_data_query_graph_id));
			} else {
				$previous_data = array();
			}

			$save['id']            = (empty($_data_query_graph_id) ? '0' : $_data_query_graph_id);
			$save['hash']          = $parsed_hash['hash'];
			$save['snmp_query_id'] = $data_query_id;

			foreach ($fields_data_query_item_edit as $field_name => $field_array) {
				/* make sure this field exists in the xml array first */
				if (isset($item_array[$field_name])) {
					/* is the value of this field a hash or not? */
					if (preg_match('/hash_([a-f0-9]{2})([a-f0-9]{4})([a-f0-9]{32})/', $item_array[$field_name])) {
						$save[$field_name] = resolve_hash_to_id($item_array[$field_name], $hash_cache, 'snmp_query_graph');
					} else {
						$save[$field_name] = xml_character_decode($item_array[$field_name]);
					}
				}
			}

			/* check for status changes */
			$status += compare_data($save, $previous_data, 'snmp_query_graph');

			if (!empty($_data_query_id)) {
				$status += compare_data_query_graph($item_array, $previous_data);
			}

			if (!$preview_only) {
				$data_query_graph_id = sql_save($save, 'snmp_query_graph');

				if (empty($data_query_graph_id)) {
					return false;
				}

				$hash_cache['data_query_graph'][$parsed_hash['hash']] = $data_query_graph_id;

				/* import into: snmp_query_graph_rrd */
				if (is_array($item_array['rrd'] ?? null)) {
					foreach ($item_array['rrd'] as $sub_item_hash => $sub_item_array) {
						unset($save);
						$save['snmp_query_graph_id']  = $data_query_graph_id;
						$save['data_template_id']     = resolve_hash_to_id($sub_item_array['data_template_id'] ?? '', $hash_cache, 'snmp_query_graph_rrd');
						$save['data_template_rrd_id'] = resolve_hash_to_id($sub_item_array['data_template_rrd_id'] ?? '', $hash_cache, 'snmp_query_graph_rrd');
						$save['snmp_field_name']      = $sub_item_array['snmp_field_name'];

						if (!empty($save['data_template_id']) && !empty($save['data_template_rrd_id'])) {
							sql_save($save, 'snmp_query_graph_rrd', array('snmp_query_graph_id', 'data_template_id', 'data_template_rrd_id'), false);
						} else {
							cacti_log('Import Error: inserting into snmp_query_graph_rrd', false, POLLER_VERBOSITY_HIGH);
						}
					}
				}
			} else {
				$data_query_graph_id = $_data_query_graph_id;

				$hash_cache['data_query_graph'][$parsed_hash['hash']] = $_data_query_graph_id;
			}

			/* import into: snmp_query_graph_sv */
			if (is_array($item_array['sv_graph'] ?? null)) {
				/* if the user choose to replace data query suggested values */
				if ($data_query_graph_id > 0 && $replace_svalues && cacti_sizeof($item_array['sv_graph'])) {
					if (!$preview_only) {
						db_execute_prepared('DELETE FROM snmp_query_graph_sv
							WHERE snmp_query_graph_id = ?',
							array($data_query_graph_id));
					}
				} elseif (!cacti_sizeof($item_array['sv_graph'])) {
					cacti_log('WARNING: Suggested Values Array for Graph Template Empty', false, 'IMPORT', POLLER_VERBOSITY_HIGH);
				}

				foreach ($item_array['sv_graph'] as $sub_item_hash => $sub_item_array) {
					/* parse information from the hash */
					$parsed_hash = parse_xml_hash($sub_item_hash);

					/* invalid/wrong hash */
					if ($parsed_hash == false) {
						return false;
					}

					unset($save);
					$_data_query_graph_sv_id = db_fetch_cell_prepared('SELECT id
						FROM snmp_query_graph_sv
						WHERE hash = ?
						AND snmp_query_graph_id = ?',
						array($parsed_hash['hash'], $data_query_graph_id));

					if (!empty($_data_query_graph_sv_id)) {
						$previous_data = db_fetch_row_prepared('SELECT *
							FROM snmp_query_graph_sv
							WHERE id = ?',
							array($_data_query_graph_sv_id));
					} else {
						$previous_data = array();
					}

					$save['id']                  = (empty($_data_query_graph_sv_id) ? '0' : $_data_query_graph_sv_id);
					$save['hash']                = $parsed_hash['hash'];
					$save['snmp_query_graph_id'] = $data_query_graph_id;
					$save['sequence']            = $sub_item_array['sequence'];
					$save['field_name']          = $sub_item_array['field_name'];
					$save['text']                = xml_character_decode($sub_item_array['text'] ?? '');

					/* check for status changes */
					$status += compare_data($save, $previous_data, 'snmp_query_graph_sv');

					if (!empty($_data_query_graph_id) && !cacti_sizeof($previous_data) && ($preview_only || !$replace_svalues)) {
						$import_debug_info['differences'][] = __('New Graph Suggested Value, Mapping: %s, Field: %s, Text: %s', html_escape(xml_character_decode($item_array['name'] ?? '')), html_escape($save['field_name']), html_escape($save['text']));
						$status++;
					}

					if (!$preview_only) {
						$data_query_graph_sv_id = sql_save($save, 'snmp_query_graph_sv');

						if (empty($data_query_graph_sv_id)) {
							return false;
						}

						$hash_cache['data_query_sv_graph'][$parsed_hash['hash']] = $data_query_graph_sv_id;
					} else {
						$hash_cache['data_query_sv_graph'][$parsed_hash['hash']] = $_data_query_graph_sv_id;
					}
				}
			}

			/* import into: snmp_query_graph_rrd_sv */
			if (is_array($item_array['sv_data_source'] ?? null)) {
				/* if the user choose to replace data query suggested values */
				if ($data_query_graph_id > 0 && $replace_svalues && cacti_sizeof($item_array['sv_data_source'])) {
					if (!$preview_only) {
						db_execute_prepared('DELETE FROM snmp_query_graph_rrd_sv
							WHERE snmp_query_graph_id = ?',
							array($data_query_graph_id));
					}
				} elseif (!cacti_sizeof($item_array['sv_data_source'])) {
					cacti_log('WARNING: Suggested Values Array for Data Template Empty', false, 'IMPORT', POLLER_VERBOSITY_HIGH);
				}

				foreach ($item_array['sv_data_source'] as $sub_item_hash => $sub_item_array) {
					/* parse information from the hash */
					$parsed_hash = parse_xml_hash($sub_item_hash);

					/* invalid/wrong hash */
					if ($parsed_hash == false) {
						return false;
					}

					unset($save);
					$_data_query_graph_rrd_sv_id = db_fetch_cell_prepared('SELECT id
						FROM snmp_query_graph_rrd_sv
						WHERE hash = ?
						AND snmp_query_graph_id = ?',
						array($parsed_hash['hash'], $data_query_graph_id));

					if (!empty($_data_query_graph_rrd_sv_id)) {
						$previous_data = db_fetch_row_prepared('SELECT *
							FROM snmp_query_graph_rrd_sv
							WHERE id = ?',
							array($_data_query_graph_rrd_sv_id));
					} else {
						$previous_data = array();
					}

					$save['id']                  = (empty($_data_query_graph_rrd_sv_id) ? '0' : $_data_query_graph_rrd_sv_id);
					$save['hash']                = $parsed_hash['hash'];
					$save['snmp_query_graph_id'] = $data_query_graph_id;
					$save['data_template_id']    = resolve_hash_to_id($sub_item_array['data_template_id'] ?? '', $hash_cache, 'snmp_query_graph_rrd_sv');
					$save['sequence']            = $sub_item_array['sequence'];
					$save['field_name']          = $sub_item_array['field_name'];
					$save['text']                = xml_character_decode($sub_item_array['text'] ?? '');

					/* check for status changes */
					$status += compare_data($save, $previous_data, 'snmp_query_graph_rrd_sv');

					if (!empty($_data_query_graph_id) && !cacti_sizeof($previous_data) && ($preview_only || !$replace_svalues)) {
						$import_debug_info['differences'][] = __('New Data Source Suggested Value, Mapping: %s, Field: %s, Text: %s', html_escape(xml_character_decode($item_array['name'] ?? '')), html_escape($save['field_name']), html_escape($save['text']));
						$status++;
					}

					if (!$preview_only) {
						if (!empty($save['data_template_id'])) {
							$data_query_graph_rrd_sv_id = sql_save($save, 'snmp_query_graph_rrd_sv');

							if (empty($data_query_graph_rrd_sv_id)) {
								return false;
							}

							$hash_cache['data_query_sv_data_source'][$parsed_hash['hash']] = $data_query_graph_rrd_sv_id;
						} else {
							cacti_log('Import Error: Error Importing into snmp_query_graph_rrd_sv table', false, POLLER_VERBOSITY_HIGH);
						}
					} else {
						$hash_cache['data_query_sv_data_source'][$parsed_hash['hash']] = $_data_query_graph_rrd_sv_id;
					}
				}
			}
		}
	}

	/* status information that will be presented to the user */
	$import_debug_info['type']   = (empty($_data_query_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
	$import_debug_info['hash']   = $hash;
	$import_debug_info['title']  = $xml_array['name'];
	$import_debug_info['result'] = ($preview_only ? 'preview':(empty($data_query_id) ? 'fail' : 'success'));

	return $hash_cache;
}

/**
 * Handles the XML to GPRINT preset. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_gprint_preset($hash, &$xml_array, &$hash_cache) {
	global $fields_grprint_presets_edit, $preview_only, $import_debug_info;

	/* track changes */
	$status = 0;

	/* import into: graph_templates_gprint */
	$_gprint_preset_id = db_fetch_cell_prepared('SELECT id
		FROM graph_templates_gprint
		WHERE hash = ?',
		array($hash));

	if (!empty($_gprint_preset_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM graph_templates_gprint
			WHERE id = ?',
			array($_gprint_preset_id));
	} else {
		$previous_data = array();
	}

	$save['id']   = (empty($_gprint_preset_id) ? '0' : $_gprint_preset_id);
	$save['hash'] = $hash;

	foreach ($fields_grprint_presets_edit as $field_name => $field_array) {
		/* make sure this field exists in the xml array first */
		if (isset($xml_array[$field_name])) {
			$save[$field_name] = xml_character_decode($xml_array[$field_name]);
		}
	}

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'graph_templates_gprint');

	if (!$preview_only) {
		$gprint_preset_id = sql_save($save, 'graph_templates_gprint');

		if (empty($gprint_preset_id)) {
			return false;
		}

		$hash_cache['gprint_preset'][$hash] = $gprint_preset_id;
	} else {
		$hash_cache['gprint_preset'][$hash] = $_gprint_preset_id;
	}

	/* status information that will be presented to the user */
	$import_debug_info['type']   = (empty($_gprint_preset_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
	$import_debug_info['hash']   = $hash;
	$import_debug_info['title']  = $xml_array['name'];
	$import_debug_info['result'] = ($preview_only ? 'preview':(empty($gprint_preset_id) ? 'fail' : 'success'));

	return $hash_cache;
}

/**
 * Handles the XML to data source profile. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 * @param bool $import_as_new The import as new.
 * @param int $profile_id The profile ID.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_data_source_profile($hash, &$xml_array, &$hash_cache, $import_as_new, $profile_id) {
	global $fields_profile_edit, $fields_profile_rra_edit, $import_template_profiles, $preview_only, $import_debug_info;

	if ($import_as_new == true) {
		$save['id']   = 0;
		$save['hash'] = get_hash_data_source_profile(0);
		$new_hash     = $save['hash'];

		foreach ($fields_profile_edit as $field_name => $field_array) {
			/* make sure this field exists in the xml array first */
			if (isset($xml_array[$field_name])) {
				$save[$field_name] = xml_character_decode($xml_array[$field_name]);
			}
		}

		// Give the Profile a new name
		$save['name'] .= ' (imported)';

		if (!$preview_only) {
			$dsp_id = sql_save($save, 'data_source_profiles');

			/* the Data Templates keep the profile that was selected for the import, and the report shows the failure */
			if (empty($dsp_id)) {
				$import_debug_info['type']   = 'new';
				$import_debug_info['hash']   = $new_hash;
				$import_debug_info['title']  = $xml_array['name'] . ' (imported)';
				$import_debug_info['result'] = 'fail';

				return false;
			}

			$step = $save['step'] ?? 300;

			/* import into: data_source_profiles_cf */
			$hash_items = explode('|', $xml_array['cf_items'] ?? '');

			if (!empty($hash_items[0])) {
				for ($i=0; $i<cacti_count($hash_items); $i++) {
					db_execute_prepared('REPLACE INTO data_source_profiles_cf
						(data_source_profile_id, consolidation_function_id)
						VALUES (?, ?)',
						array($dsp_id, $hash_items[$i]));
				}
			}

			/* import into: data_source_profiles_rra */
			if (is_array($xml_array['items'] ?? null)) {
				foreach ($xml_array['items'] as $item_name => $item_array) {
					unset($save);

					$save['id']                     = 0;
					$save['data_source_profile_id'] = $dsp_id;

					foreach ($fields_profile_rra_edit as $field_name => $field_array) {
						/* make sure this field exists in the xml array first */
						if (isset($item_array[$field_name])) {
							$save[$field_name] = xml_character_decode($item_array[$field_name]);
						}
					}

					$rra_id = sql_save($save, 'data_source_profiles_rra');

					/* the Data Templates keep their profile, because this one has no complete RRA list */
					if (empty($rra_id)) {
						$import_debug_info['type']   = 'new';
						$import_debug_info['hash']   = $new_hash;
						$import_debug_info['title']  = $xml_array['name'] . ' (imported)';
						$import_debug_info['result'] = 'fail';

						return false;
					}

					$hash_cache['data_source_profile_rra'][$item_name] = $rra_id;
				}
			}

			/* point the imported Data Templates at the profile only once all of it is saved */
			foreach ($import_template_profiles as $data_template_data_id => $profile_hash) {
				if (substr($profile_hash, -32) === $hash) {
					db_execute_prepared('UPDATE data_template_data
						SET data_source_profile_id = ?, rrd_step = ?
						WHERE id = ?',
						array($dsp_id, $step, $data_template_data_id));
				}
			}

			$hash_cache['data_source_profiles'][$hash] = $dsp_id;
		}

		/* status information that will be presented to the user */
		$import_debug_info['type']   = 'new';
		$import_debug_info['hash']   = $new_hash;
		$import_debug_info['title']  = $xml_array['name'] . ' (imported)';
		$import_debug_info['result'] = ($preview_only ? 'preview':(empty($dsp_id) ? 'fail' : 'success'));

		return $hash_cache;
	} else {
		return false;
	}

}

/**
 * Handles the XML to host template. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 * @param mixed &$host_template_data The host template data.
 * @param string $class The class.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_host_template($hash, &$xml_array, &$hash_cache, &$host_template_data, $class = '') {
	global $fields_host_template_edit, $preview_only, $import_debug_info, $device_classes;

	/* track changes */
	$status = 0;

	/* import into: graph_templates_gprint */
	$_host_template_id = db_fetch_cell_prepared('SELECT id
		FROM host_template
		WHERE hash = ?',
		array($hash));

	if (!empty($_host_template_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM host_template
			WHERE id = ?',
			array($_host_template_id));
	} else {
		$previous_data = array();
	}

	$save['id']   = (empty($_host_template_id) ? '0' : $_host_template_id);
	$save['hash'] = $hash;

	/* take the package class if available */
	if ($class != '' && db_column_exists('host_template', 'class')) {
		$save['class'] = $class;
	}

	foreach ($fields_host_template_edit as $field_name => $field_array) {
		/* make sure this field exists in the xml array first */
		if (isset($xml_array[$field_name])) {
			/* allow the package class to override the template */
			if ($field_name == 'class' && $xml_array[$field_name] == '') {
				continue;
			} else {
				$save[$field_name] = xml_character_decode($xml_array[$field_name]);
			}
		}
	}

	/* a class Cacti does not know cannot be shown or edited, so it becomes unassigned */
	if (isset($save['class']) && is_array($device_classes) && !isset($device_classes[$save['class']])) {
		$save['class'] = 'unassigned';
	}

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'host_template');

	if (cacti_sizeof($host_template_data)) {
		foreach ($host_template_data as $type => $data) {
			foreach ($data as $dhash => $dname) {
				if ($type == 'graph_template') {
					$exists1 = db_fetch_cell_prepared('SELECT id
						FROM graph_templates
						WHERE hash = ?',
						array($dhash));

					if (!$exists1) {
						$import_debug_info['differences'][] = __('New Graph Template: %s', html_escape($dname));
						$status++;
					} elseif ($save['id']) {
						// For existing, we have to perform two checks
						$exists2 = db_fetch_cell_prepared('SELECT COUNT(*)
							FROM host_template_graph
							WHERE host_template_id = ?
							AND graph_template_id = ?',
							array($save['id'], $exists1));

						if (!$exists2) {
							$data_query_id = db_fetch_cell_prepared('SELECT snmp_query_id
								FROM snmp_query_graph
								WHERE graph_template_id = ?',
								array($exists1));

							if (!$data_query_id) {
								$import_debug_info['differences'][] = __('New Graph Template: %s', html_escape($dname));
								$status++;
							}
						}
					}
				} elseif ($type == 'data_query') {
					$exists = db_fetch_cell_prepared('SELECT id
						FROM snmp_query
						WHERE hash = ?',
						array($dhash));

					if (!$exists) {
						$import_debug_info['differences'][] = __('New Data Query: %s', html_escape($dname));
						$status++;
					} elseif ($save['id']) {
						$exists = db_fetch_cell_prepared('SELECT COUNT(*)
							FROM host_template_snmp_query
							WHERE host_template_id = ?
							AND snmp_query_id = ?',
							array($save['id'], $exists));

						if (!$exists) {
							$import_debug_info['differences'][] = __('New Data Query: %s', html_escape($dname));
							$status++;
						}
					}
				}
			}
		}
	}

	if (!$preview_only) {
		$host_template_id = sql_save($save, 'host_template');

		if (empty($host_template_id)) {
			return false;
		}

		$hash_cache['host_template'][$hash] = $host_template_id;

		/* import into: host_template_graph */
		$hash_items = explode('|', $xml_array['graph_templates'] ?? '');

		if (!empty($hash_items[0])) {
			for ($i = 0; $i < cacti_count($hash_items); $i++) {
				/* parse information from the hash */
				$parsed_hash = parse_xml_hash($hash_items[$i]);

				/* invalid/wrong hash */
				if ($parsed_hash == false) {
					return false;
				}

				if (isset($hash_cache['graph_template'][$parsed_hash['hash']])) {
					db_execute_prepared('REPLACE INTO host_template_graph
						(host_template_id, graph_template_id)
						VALUES (?, ?)',
						array($host_template_id, $hash_cache['graph_template'][$parsed_hash['hash']]));
				}
			}
		}

		/* import into: host_template_snmp_query */
		$hash_items = explode('|', $xml_array['data_queries'] ?? '');

		if (!empty($hash_items[0])) {
			for ($i = 0; $i < cacti_count($hash_items); $i++) {
				/* parse information from the hash */
				$parsed_hash = parse_xml_hash($hash_items[$i]);

				/* invalid/wrong hash */
				if ($parsed_hash == false) {
					return false;
				}

				if (isset($hash_cache['data_query'][$parsed_hash['hash']])) {
					db_execute_prepared('REPLACE INTO host_template_snmp_query
						(host_template_id, snmp_query_id)
						VALUES (?, ?)',
						array($host_template_id, $hash_cache['data_query'][$parsed_hash['hash']]));
				}
			}
		}
	} else {
		$hash_cache['host_template'][$hash] = $_host_template_id;
	}

	/* status information that will be presented to the user */
	$import_debug_info['type']   = (empty($_host_template_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
	$import_debug_info['hash']   = $hash;
	$import_debug_info['title']  = $xml_array['name'];
	$import_debug_info['result'] = ($preview_only ? 'preview':(empty($host_template_id) ? 'fail' : 'success'));

	return $hash_cache;
}

/**
 * Handles the XML to CDEF. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_cdef($hash, &$xml_array, &$hash_cache) {
	global $fields_cdef_edit, $preview_only, $import_debug_info;

	/* track changes */
	$status = 0;

	$fields_cdef_item_edit = array(
		'sequence' => 'sequence',
		'type'     => 'type',
		'value'    => 'value'
	);

	/* import into: cdef */
	$_cdef_id = db_fetch_cell_prepared('SELECT id
		FROM cdef
		WHERE hash = ?',
		array($hash));

	if (!empty($_cdef_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM cdef
			WHERE id = ?',
			array($_cdef_id));
	} else {
		$previous_data = array();
	}

	$save['id']   = (empty($_cdef_id) ? '0' : $_cdef_id);
	$save['hash'] = $hash;

	foreach ($fields_cdef_edit as $field_name => $field_array) {
		/* make sure this field exists in the xml array first */
		if (isset($xml_array[$field_name])) {
			$save[$field_name] = xml_character_decode($xml_array[$field_name]);
		}
	}

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'cdef');

	if (!$preview_only) {
		$cdef_id = sql_save($save, 'cdef');

		if (empty($cdef_id)) {
			return false;
		}

		$hash_cache['cdef'][$hash] = $cdef_id;
	} else {
		$cdef_id = $_cdef_id;

		$hash_cache['cdef'][$hash] = $_cdef_id;
	}

	$damaged_items = false;

	/* import into: cdef_items */
	if (is_array($xml_array['items'] ?? null)) {
		foreach ($xml_array['items'] as $item_hash => $item_array) {
			$damaged_item = false;

			/* parse information from the hash */
			$parsed_hash = parse_xml_hash($item_hash);

			/* invalid/wrong hash */
			if ($parsed_hash == false) {
				return false;
			}

			unset($save);
			$_cdef_item_id = db_fetch_cell_prepared('SELECT id
				FROM cdef_items
				WHERE hash= ?
				AND cdef_id = ?',
				array($parsed_hash['hash'], $cdef_id));

			if (!empty($_cdef_item_id)) {
				$previous_data = db_fetch_row_prepared('SELECT *
					FROM cdef_items
					WHERE id = ?',
					array($_cdef_item_id));
			} else {
				$previous_data = array();
			}

			$save['id']      = (empty($_cdef_item_id) ? '0' : $_cdef_item_id);
			$save['hash']    = $parsed_hash['hash'];
			$save['cdef_id'] = $cdef_id;

			foreach ($fields_cdef_item_edit as $field_name => $field_array) {
				/* make sure this field exists in the xml array first */
				if (isset($item_array[$field_name])) {
					/* check, if an inherited cdef as to be decoded (value == 5)
					 * this whole procedure relies on the sequence during template export
					 * inherited cdef's must come first, this has to be taken care of during export
					 * so we do not have any specific dependency checks here */
					if (($field_name == 'value') && ($item_array['type'] == '5')) {
						/* parse information from the hash, which in this case
						 * is stored as a value of the current item being processed */
						$parsed_item_hash = parse_xml_hash($item_array['value']);

						/* invalid/wrong hash */
						if ($parsed_item_hash == false) {
							$damaged_item  = true;
							$damaged_items = true;
						}

						if (!$damaged_item) {
							/* an inherited CDEF imported earlier from this file is in the hash cache */
							$in_cache = array_key_exists($parsed_item_hash['hash'], $hash_cache['cdef'] ?? array());

							if ($in_cache) {
								$inherited_cdef_id = $hash_cache['cdef'][$parsed_item_hash['hash']];
							} else {
								$inherited_cdef_id = db_fetch_cell_prepared('SELECT id
									FROM cdef
									WHERE hash = ?',
									array($parsed_item_hash['hash']));
							}

							/* leave the stored item alone when the CDEF it needs is not here; a preview has no id for a new one */
							if (empty($inherited_cdef_id) && !($preview_only && $in_cache)) {
								$damaged_item  = true;
								$damaged_items = true;
							} else {
								$save[$field_name] = $inherited_cdef_id;
							}
						}
					} else {
						$save[$field_name] = xml_character_decode($item_array[$field_name]);
					}
				}
			}

			/* check for status changes */
			$status += compare_data($save, $previous_data, 'cdef_items');

			if (!$preview_only) {
				if (!$damaged_item) {
					$cdef_item_id = sql_save($save, 'cdef_items');

					if (empty($cdef_item_id)) {
						return false;
					}

					$hash_cache['cdef_item'][$parsed_hash['hash']] = $cdef_item_id;
				}
			} else {
				$hash_cache['cdef_item'][$parsed_hash['hash']] = $_cdef_item_id;
			}
		}
	}

	/* status information that will be presented to the user */
	if (!$damaged_items) {
		$import_debug_info['type']   = (empty($_cdef_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
		$import_debug_info['hash']   = $hash;
		$import_debug_info['title']  = $xml_array['name'];
		$import_debug_info['result'] = ($preview_only ? 'preview':(empty($cdef_id) ? 'fail' : 'success'));
	} else {
		$import_debug_info['type']   = 'damaged';
		$import_debug_info['hash']   = $hash;
		$import_debug_info['title']  = $xml_array['name'];
		$import_debug_info['result'] = 'fail';
	}

	return $hash_cache;
}

/**
 * Handles the XML to vdef. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_vdef($hash, &$xml_array, &$hash_cache) {
	global $config, $preview_only, $import_debug_info;

	include_once($config['library_path'] . '/vdef.php');

	/* track changes */
	$status = 0;

	/* import into: vdef */
	$_vdef_id = db_fetch_cell_prepared('SELECT id
		FROM vdef
		WHERE hash = ?',
		array($hash));

	if (!empty($_vdef_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM vdef
			WHERE id = ?',
			array($_vdef_id));
	} else {
		$previous_data = array();
	}

	$save['id']   = (empty($_vdef_id) ? '0' : $_vdef_id);
	$save['hash'] = $hash;

	$fields_vdef_edit = preset_vdef_form_list();
	foreach ($fields_vdef_edit as $field_name => $field_array) {
		/* make sure this field exists in the xml array first */
		if (isset($xml_array[$field_name])) {
			$save[$field_name] = xml_character_decode($xml_array[$field_name]);
		}
	}

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'vdef');

	if (!$preview_only) {
		$vdef_id = sql_save($save, 'vdef');

		if (empty($vdef_id)) {
			return false;
		}

		$hash_cache['vdef'][$hash] = $vdef_id;
	} else {
		$vdef_id = $_vdef_id;

		$hash_cache['vdef'][$hash] = $_vdef_id;
	}

	/* import into: vdef_items */
	if (is_array($xml_array['items'] ?? null)) {
		foreach ($xml_array['items'] as $item_hash => $item_array) {
			/* parse information from the hash */
			$parsed_hash = parse_xml_hash($item_hash);

			/* invalid/wrong hash */
			if ($parsed_hash == false) {
				return false;
			}

			unset($save);
			$_vdef_item_id = db_fetch_cell_prepared('SELECT id
				FROM vdef_items
				WHERE hash = ?
				AND vdef_id = ?',
				array($parsed_hash['hash'], $vdef_id));

			if (!empty($_vdef_item_id)) {
				$previous_data = db_fetch_row_prepared('SELECT *
					FROM vdef_items
					WHERE id = ?',
					array($_vdef_item_id));
			} else {
				$previous_data = array();
			}

			$save['id']      = (empty($_vdef_item_id) ? '0' : $_vdef_item_id);
			$save['hash']    = $parsed_hash['hash'];
			$save['vdef_id'] = $vdef_id;

			$fields_vdef_item_edit = preset_vdef_item_form_list();
			foreach ($fields_vdef_item_edit as $field_name => $field_array) {
				/* make sure this field exists in the xml array first */
				if (isset($item_array[$field_name])) {
					$save[$field_name] = xml_character_decode($item_array[$field_name]);
				}
			}

			/* check for status changes */
			$status += compare_data($save, $previous_data, 'vdef_items');

			if (!$preview_only) {
				$vdef_item_id = sql_save($save, 'vdef_items');

				if (empty($vdef_item_id)) {
					return false;
				}

				$hash_cache['vdef_item'][$parsed_hash['hash']] = $vdef_item_id;
			} else {
				$hash_cache['vdef_item'][$parsed_hash['hash']] = $_vdef_item_id;
			}
		}
	}

	/* status information that will be presented to the user */
	$import_debug_info['type']   = (empty($_vdef_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
	$import_debug_info['hash']   = $hash;
	$import_debug_info['title']  = $xml_array['name'];
	$import_debug_info['result'] = ($preview_only ? 'preview':(empty($vdef_id) ? 'fail' : 'success'));

	return $hash_cache;
}

/**
 * Handles the XML detect ignorable hash cache. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 *
 * @return bool True on success, false otherwise.
 */
function xml_detect_ignorable_hash_cache($hash, &$xml_array) {
	global $ignorable_hashes;

	$found = false;

	$system_hashes = array(
		'3eb92bb845b9660a7445cf9740726522', // Get SNMP Data
		'bf566c869ac6443b0c75d1c32b5a350e', // Get SNMP Data (Indexed)
		'80e9e4c4191a5da189ae26d0e237f015', // Get Script Data (Indexed)
		'332111d8b54ac8ce939af87a7eac0c06', // Get Script Server Data (Indexed)
	);

	$valid_snmp_port_hashes = array(
		'c1f36ee60c3dc98945556d57f26e475b',
		'fc64b99742ec417cc424dbf8c7692d36'
	);

	// Leave system data input methods alone; one without fields is exported with an empty element
	if (array_search($hash, $system_hashes) !== false && isset($xml_array['fields']) && is_array($xml_array['fields'])) {
		foreach($xml_array['fields'] as $input_hash => $field) {
			if (is_array($field) && isset($field['type_code']) && $field['type_code'] == 'snmp_port') {
				$parsed_hash = parse_xml_hash($input_hash);

				if ($parsed_hash === false) {
					continue;
				}

				$hash = $parsed_hash['hash'];
				if (array_search($hash, $valid_snmp_port_hashes) === false) {
					$ignorable_hashes[$input_hash] = $hash;
					$found = true;
				}
			}
		}
	}

	return $found;
}

/**
 * Handles the XML to data input method. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$xml_array The XML array.
 * @param mixed &$hash_cache The hash cache.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_data_input_method($hash, &$xml_array, &$hash_cache) {
	global $fields_data_input_edit, $fields_data_input_field_edit, $fields_data_input_field_edit_1;
	global $preview_only, $import_debug_info, $ignorable_hashes;

	/* track changes */
	$status = 0;

	/* aggregate field arrays */
	$fields_data_input_field_edit += $fields_data_input_field_edit_1;

	/* import into: data_input */
	$_data_input_id = db_fetch_cell_prepared('SELECT id
		FROM data_input
		WHERE hash = ?',
		array($hash));

	if (!empty($_data_input_id)) {
		$previous_data = db_fetch_row_prepared('SELECT *
			FROM data_input
			WHERE id = ?',
			array($_data_input_id));
	} else {
		$previous_data = array();
	}

	$save['id']   = (empty($_data_input_id) ? '0' : $_data_input_id);
	$save['hash'] = $hash;

	foreach ($fields_data_input_edit as $field_name => $field_array) {
		// Work around for templates exported during
		// period where there was a bug in 1.2.13-1.2.15
		if ($field_name == 'fname') {
			$field_name = 'name';
		}

		/* make sure this field exists in the xml array first */
		if (isset($xml_array[$field_name])) {
			if ($field_name == 'input_string' && import_is_base64_encoded($xml_array[$field_name])) {
				$save[$field_name] = base64_decode($xml_array[$field_name]);
			} else {
				$save[$field_name] = xml_character_decode($xml_array[$field_name]);

				/* fix issue with data input method importing and white spaces */
				if ($field_name == 'input_string') {
					$save[$field_name] = str_replace('><', '> <', $save[$field_name]);
					$save[$field_name] = str_replace('>""<', '>" "<', $save[$field_name]);
					$save[$field_name] = str_replace('>\'\'<', '>\' \'<', $save[$field_name]);
				}
			}

			/* The packaged Unix - Ping Host script cannot rely on PHP being in the poller's PATH. */
			if ($field_name == 'input_string' && $hash === '8bd153aeb06e3ff89efc73f35849a7a0'
				&& isset($xml_array['type_id']) && $xml_array['type_id'] == DATA_INPUT_TYPE_SCRIPT
				&& $save[$field_name] === '<path_cacti>/scripts/ss_ping.php <ip>') {
				$save[$field_name] = '<path_php_binary> -q ' . $save[$field_name];
			}

			/* Apply the same shell-metacharacter guard the GUI save path uses
			 * so a hostile XML/package cannot persist a command-injection
			 * payload that the UI would have rejected at data_input.php. */
			if ($field_name == 'input_string' && !cacti_input_string_is_safe($save[$field_name])) {
				cacti_log("ERROR: Refusing to import data input method '$hash' - input_string contains shell metacharacters", false, 'IMPORT');
				$import_debug_info['type']     = 'fail';
				$import_debug_info['unsafe']   = true;
				return false;
			}
		}
	}

	$input_string = $save['input_string'] ?? '';

	/* check for status changes */
	$status += compare_data($save, $previous_data, 'data_input');

	if (!$preview_only) {
		$data_input_id = sql_save($save, 'data_input');

		if (empty($data_input_id)) {
			return false;
		}

		$hash_cache['data_input_method'][$hash] = $data_input_id;

		update_replication_crc(0, 'poller_replicate_data_input_crc');
	} else {
		$data_input_id = $_data_input_id;

		$hash_cache['data_input_method'][$hash] = $_data_input_id;
	}

	/* import into: data_input_fields */
	if (is_array($xml_array['fields'] ?? null)) {
		foreach ($xml_array['fields'] as $item_hash => $item_array) {
			/* parse information from the hash */
			$parsed_hash = parse_xml_hash($item_hash);

			/* invalid/wrong hash */
			if ($parsed_hash == false) {
				return false;
			}

			/* bad snmp port hashes */
			if ($parsed_hash['hash'] == '5240353b8f7f259acaf30e6229bc14e7') {
				continue;
			} elseif ($parsed_hash['hash'] == 'd94caa7cc3733bd95ee00a3917fdcbb5') {
				continue;
			}

			unset($save);
			$_data_input_field_id = db_fetch_cell_prepared('SELECT id
				FROM data_input_fields
				WHERE hash= ?
				AND data_input_id = ?',
				array($parsed_hash['hash'], $data_input_id));

			if (!empty($_data_input_field_id)) {
				$previous_data = db_fetch_row_prepared('SELECT *
					FROM data_input_fields
					WHERE id = ?',
					array($_data_input_field_id));
			} else {
				$previous_data = array();
			}

			$save['id']            = (empty($_data_input_field_id) ? '0' : $_data_input_field_id);
			$save['hash']          = $parsed_hash['hash'];
			$save['data_input_id'] = $data_input_id;

			foreach ($fields_data_input_field_edit as $field_name => $field_array) {
				// Work around for templates exported during
				// period where there was a bug in 1.2.13-1.2.15
				if ($field_name == 'fname') {
					$field_name = 'name';
				}

				/* make sure this field exists in the xml array first */
				if (isset($item_array[$field_name])) {
					// Correct a nasty spelling error
					$item_array[$field_name] = str_replace('Authenticaion', 'Authentication', $item_array[$field_name]);

					$save[$field_name] = xml_character_decode($item_array[$field_name]);
				}
			}

			/* check for status changes */
			$status += compare_data($save, $previous_data, 'data_input_fields');

			if (!$preview_only) {
				$data_input_field_id = sql_save($save, 'data_input_fields');

				if (empty($data_input_field_id)) {
					return false;
				}

				$hash_cache['data_input_field'][$parsed_hash['hash']] = $data_input_field_id;

				update_replication_crc(0, 'poller_replicate_data_input_fields_crc');
			} else {
				$hash_cache['data_input_field'][$parsed_hash['hash']] = $_data_input_field_id;
			}
		}
	}

	/* order the fields as the input string uses them, which needs all of them stored */
	if (!$preview_only && $input_string != '' && !empty($data_input_id)) {
		generate_data_input_field_sequences($input_string, $data_input_id);
	}

	/* status information that will be presented to the user */
	$import_debug_info['type']   = (empty($_data_input_id) ? 'new' : ($status > 0 ? 'updated':'unchanged'));
	$import_debug_info['hash']   = $hash;
	$import_debug_info['title']  = $xml_array['name'];
	$import_debug_info['result'] = ($preview_only ? 'preview':(empty($data_input_id) ? 'fail' : 'success'));

	return $hash_cache;
}

/**
 * Handles the compare data. Used as part of Cacti's lib functionality.
 *
 * @param array $save The save.
 * @param array $previous_data The previous data.
 * @param string $table The table.
 *
 * @return int The resulting integer value.
 */
function compare_data($save, $previous_data, $table) {
	global $preview_only, $import_debug_info;

	if ($preview_only) {
		$ignores = array(
			'task_item_id',
			'gprint_id',
			'cdef_id',
			'vdef_id',
			'consolidation_function_id',
			'data_input_id',
			'graph_template_id',
			'data_template_id',
			'data_input_field_id'
		);
	} else {
		$ignores = array();
	}

	if (!cacti_sizeof($previous_data)) {
		return 0;
	} else {
		$different = 0;

		foreach($save as $column => $value) {
			if (array_search($column, $ignores) !== false) {
				continue;
			}

			if ($previous_data[$column] != $value) {
				$cols = db_get_table_column_types($table);

				if (strstr($cols[$column]['type'], 'int') !== false ||
					strstr($cols[$column]['type'], 'float') !== false ||
					strstr($cols[$column]['type'], 'decimal') !== false ||
					strstr($cols[$column]['type'], 'double') !== false) {

					if (empty($previous_data[$column]) && empty($value)) {
						continue;
					} elseif ($table == 'data_template_rrd' && $column == 'rrd_heartbeat') {
						continue;
					} elseif ($table == 'data_template_data' && $column == 'rrd_step') {
						continue;
					} elseif ($table == 'graph_templates_graph' && $column == 'image_format_id') {
						continue;
					} elseif ($table == 'graph_templates_graph' && $column == 'graph_width') {
						continue;
					} elseif ($table == 'graph_templates_graph' && $column == 'graph_height') {
						continue;
					}
				} elseif (empty($previous_data[$column]) && empty($value)) {
					continue;
				}

				if ($column == 'color_id') {
					$oldvalue = db_fetch_cell_prepared('SELECT hex FROM colors WHERE id = ?', array($previous_data[$column]));
					$oldvalue = html_escape($oldvalue);
					$oldvalue = '<span style="background-color:#' . $oldvalue . '">' . $oldvalue . '</span>';

					$newvalue = db_fetch_cell_prepared('SELECT hex FROM colors WHERE id = ?', array($value));

					if (empty($newvalue) && $preview_only) {
						$newvalue = html_escape($value);
					} else {
						$newvalue = html_escape($newvalue);
					}

					$newvalue = '<span style="background-color:#' . $newvalue . '">' . $newvalue . '</span>';
				} else {
					$oldvalue = html_escape($previous_data[$column]);
					$newvalue = html_escape($value);
				}

				$different++;

				$import_debug_info['differences'][] = 'Table: ' . $table . ', Column: ' . $column . ', New Value: ' . $newvalue . ', Old Value: ' . $oldvalue;
			}
		}

		return $different;
	}
}

/**
 * Returns the 32 character hash of a hash reference of a template file.
 *
 * @param string $value The hash reference, like hash_0001033f...
 *
 * @return string The hash, or an empty string when the value is not a hash.
 */
function import_hash_value($value) {
	if (preg_match('/^hash_[a-f0-9]{2}(?:[a-f0-9]{4})?([a-f0-9]{32})$/', (string) $value, $matches)) {
		return $matches[1];
	}

	return '';
}

/**
 * Returns the name of the object a hash reference points to for the import preview,
 * or the reference itself when the object does not exist yet.
 *
 * @param string $value The hash reference.
 *
 * @return string The escaped name.
 */
function import_hash_display_name($value) {
	if (import_hash_value($value) == '') {
		return html_escape($value);
	}

	$name = hash_to_friendly_name($value, false);

	return ($name != '' ? $name : html_escape($value));
}

/**
 * Reports the differences of a Data Query Graph Template mapping that compare_data()
 * does not see: a new mapping, a different Graph Template and new or changed
 * Data Source items.
 *
 * @param array $item_array    The mapping from the template file.
 * @param array $previous_data The snmp_query_graph row of the mapping, if it exists.
 *
 * @return int The number of differences.
 */
function compare_data_query_graph($item_array, $previous_data) {
	global $preview_only, $import_debug_info;

	$name = html_escape(xml_character_decode($item_array['name'] ?? ''));

	if (!cacti_sizeof($previous_data)) {
		$import_debug_info['differences'][] = __('New Graph Template Mapping: %s, Graph Template: %s', $name, import_hash_display_name($item_array['graph_template_id'] ?? ''));

		return 1;
	}

	$different = 0;

	/* compare_data() skips the Graph Template in a preview, where a new one has no id */
	if ($preview_only && isset($item_array['graph_template_id'])) {
		$old_hash = db_fetch_cell_prepared('SELECT hash
			FROM graph_templates
			WHERE id = ?',
			array($previous_data['graph_template_id']));

		if ($old_hash != import_hash_value($item_array['graph_template_id'])) {
			$old_name = db_fetch_cell_prepared('SELECT name
				FROM graph_templates
				WHERE id = ?',
				array($previous_data['graph_template_id']));

			$import_debug_info['differences'][] = 'Table: snmp_query_graph, Column: graph_template_id, New Value: ' . import_hash_display_name($item_array['graph_template_id']) . ', Old Value: ' . html_escape($old_name);

			$different++;
		}
	}

	/* the Data Source items have no hash, so they are matched on their Data Template and Data Source */
	if (isset($item_array['rrd']) && is_array($item_array['rrd'])) {
		$old_items = array();

		$rows = db_fetch_assoc_prepared('SELECT dt.hash AS dt_hash, dtr.hash AS dtr_hash, sqgr.snmp_field_name
			FROM snmp_query_graph_rrd AS sqgr
			INNER JOIN data_template AS dt
			ON dt.id = sqgr.data_template_id
			INNER JOIN data_template_rrd AS dtr
			ON dtr.id = sqgr.data_template_rrd_id
			WHERE sqgr.snmp_query_graph_id = ?',
			array($previous_data['id']));

		if (cacti_sizeof($rows)) {
			foreach ($rows as $row) {
				$old_items[$row['dt_hash'] . '/' . $row['dtr_hash']] = $row['snmp_field_name'];
			}
		}

		foreach ($item_array['rrd'] as $sub_item_array) {
			$item  = import_hash_value($sub_item_array['data_template_id'] ?? '') . '/' . import_hash_value($sub_item_array['data_template_rrd_id'] ?? '');
			$field = xml_character_decode($sub_item_array['snmp_field_name'] ?? '');

			if (!isset($old_items[$item])) {
				$import_debug_info['differences'][] = __('New Graph Template Mapping Data Source: %s, Mapping: %s, SNMP Field: %s', import_hash_display_name($sub_item_array['data_template_rrd_id'] ?? ''), $name, html_escape($field));

				$different++;
			} elseif ($old_items[$item] != $field) {
				$import_debug_info['differences'][] = 'Table: snmp_query_graph_rrd, Column: snmp_field_name, New Value: ' . html_escape($field) . ', Old Value: ' . html_escape($old_items[$item]);

				$different++;
			}
		}
	}

	return $different;
}

/**
 * Handles the hash to friendly name. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param bool $display_type_name The display type name.
 *
 * @return string The resulting string.
 */
function hash_to_friendly_name($hash, $display_type_name) {
	global $hash_type_names;

	/* parse information from the hash */
	$parsed_hash = parse_xml_hash($hash);

	/* invalid/wrong hash */
	if ($parsed_hash == false) {
		return __('Unknown Field');
	}

	if ($display_type_name == true) {
		$prepend = '(<em>' . ($hash_type_names[$parsed_hash['type']] ?? $parsed_hash['type']) . '</em>) ';
	} else {
		$prepend = '';
	}

	switch ($parsed_hash['type']) {
		case 'graph_template':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM graph_templates
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'data_template':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM data_template
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'data_template_item':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT data_source_name
			FROM data_template_rrd
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'host_template':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM host_template
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'data_input_method':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM data_input
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'data_input_field':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM data_input_fields
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'data_query':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM snmp_query
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'gprint_preset':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM graph_templates_gprint
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'cdef':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM cdef
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'vdef':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM vdef
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'data_source_profile':
			return $prepend . html_escape(db_fetch_cell_prepared('SELECT name
			FROM data_source_profiles
			WHERE hash = ?',
			array($parsed_hash['hash'])));
		case 'round_robin_archive':
			return $prepend;
		default:
			$param = array();
			$param['hash']    = $parsed_hash['hash'];
			$param['type']    = $parsed_hash['type'];
			$param['prepend'] = $prepend;

			api_plugin_hook_function('get_friendly_name', $param);

			/* the prefix is markup made above, so it is not encoded again */
			return $prepend;
	}
}

/**
 * Handles the resolve hash to ID. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 * @param mixed &$hash_cache_array The hash cache array.
 * @param string $table The table.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function resolve_hash_to_id($hash, &$hash_cache_array, $table) {
	global $import_debug_info;

	/* parse information from the hash */
	$parsed_hash = parse_xml_hash($hash);

	/* invalid/wrong hash */
	if ($parsed_hash == false) {
		return false;
	}

	if (isset($hash_cache_array[$parsed_hash['type']][$parsed_hash['hash']])) {
		$import_debug_info['dep'][$hash] = 'met';

		return $hash_cache_array[$parsed_hash['type']][$parsed_hash['hash']];
	} else {
		/* bad snmp port hashes */
		if ($parsed_hash['hash'] == '5240353b8f7f259acaf30e6229bc14e7') {
			return 0;
		} elseif ($parsed_hash['hash'] == 'd94caa7cc3733bd95ee00a3917fdcbb5') {
			return 0;
		} elseif ($parsed_hash['hash'] == 'cbbe5c1ddfb264a6e5d509ce1c78c95f') {
			return 0;
		} elseif ($parsed_hash['hash'] == '51bde3d899e12bde28ad979166985584') {
			return 0;
		}

		cacti_log("Import Error: Import found an invalid dependency hash of :" . $parsed_hash['hash'] . " for Table $table.  Please open bug on GitHub.");

		$import_debug_info['dep'][$hash] = 'unmet';

		return 0;
	}
}

/**
 * Finds the new objects of an import file that the objects selected for import reference,
 * directly or through another new object. Without them a selective import saves those
 * references as id 0.
 *
 * @param array $xml_array     The objects of the import file, keyed by their hash.
 * @param array $import_hashes The hashes of the objects selected for import.
 * @param array $hash_cache    The ids of the objects that already exist, by type and hash.
 *
 * @return array The parsed hashes of the new objects to import as well.
 */
function import_new_dependencies(&$xml_array, $import_hashes, $hash_cache) {
	$objects = array();

	foreach ($xml_array as $hash => $hash_array) {
		$parsed_hash = parse_xml_hash($hash);

		if ($parsed_hash !== false) {
			$objects[$parsed_hash['hash']] = array($hash, $parsed_hash);
		}
	}

	$selected = array_flip($import_hashes);
	$pending  = array_values(array_intersect_key($objects, $selected));
	$found    = array();

	/* the cache of existing objects keeps the profiles under the table name, not the hash type */
	$cache_types = array('data_source_profile' => 'data_source_profiles');

	while (cacti_sizeof($pending)) {
		$object = array_shift($pending);

		preg_match_all('/hash_[a-f0-9]{2}(?:[a-f0-9]{4})?([a-f0-9]{32})/', serialize($xml_array[$object[0]]), $matches);

		foreach (array_unique($matches[1]) as $reference) {
			if (!isset($objects[$reference]) || isset($selected[$reference])) {
				continue;
			}

			$type = $objects[$reference][1]['type'];
			$type = (isset($cache_types[$type]) ? $cache_types[$type] : $type);

			if (!isset($hash_cache[$type][$reference])) {
				$selected[$reference] = true;
				$pending[]            = $objects[$reference];
				$found[]              = $objects[$reference][1];
			}
		}
	}

	return $found;
}

/**
 * Parses the XML hash. Used as part of Cacti's lib functionality.
 *
 * @param string $hash The hash.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function parse_xml_hash($hash) {
	global $legacy_template, $import_messages;

	if (preg_match('/hash_([a-f0-9]{2})([a-f0-9]{4})([a-f0-9]{32})/', $hash, $matches)) {
		$parsed_hash['type']    = check_hash_type($matches[1]);
		$parsed_hash['version'] = check_hash_version($matches[2]);
		$parsed_hash['hash']    = $matches[3];

		/* an error has occurred */
		if (($parsed_hash['type'] === false) || ($parsed_hash['version'] === false)) {
			$import_messages[] = 7; /* xml parse error */

			cacti_log(__FUNCTION__ . ' ERROR type or version not found for hash: ' . $hash, false, 'IMPORT', POLLER_VERBOSITY_LOW);
			return false;
		}
	} elseif (preg_match('/hash_([a-f0-9]{2})([a-f0-9]{32})/', $hash, $matches)) {
		$parsed_hash['type']    = check_hash_type($matches[1]);
		$parsed_hash['version'] = check_hash_version('0101');
		$parsed_hash['hash']    = $matches[2];

		/* an error has occurred */
		if (($parsed_hash['type'] === false) || ($parsed_hash['version'] === false)) {
			$import_messages[] = 7; /* xml parse error */

			cacti_log(__FUNCTION__ . ' ERROR type or version not found for hash: ' . $hash, false, 'IMPORT', POLLER_VERBOSITY_LOW);
			return false;
		}
	} else {
		/* bad snmp port hashes */
		if ($hash == '5240353b8f7f259acaf30e6229bc14e7') {
			return false;
		} elseif ($hash == 'd94caa7cc3733bd95ee00a3917fdcbb5') {
			return false;
		}

		$import_messages[] = 7; /* xml parse error */

		cacti_log(__FUNCTION__ . ' ERROR wrong hash format for hash: ' . $hash, false, 'IMPORT', POLLER_VERBOSITY_LOW);

		return false;
	}

	if (cacti_version_compare($parsed_hash['version'], '1.2.3', '<')) {
		$legacy_template = true;
	}

	return $parsed_hash;
}

/**
 * Checks the hash type. Used as part of Cacti's lib functionality.
 *
 * @param string $hash_type The hash type.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function check_hash_type($hash_type) {
	global $hash_type_codes, $import_messages;

	/* lets not mess up the pointer for other people */
	$local_hash_type_codes = $hash_type_codes;

	foreach ($local_hash_type_codes as $type => $code) {
		if ($code == $hash_type) {
			$current_type = $type;
		}
	}

	if (!isset($current_type)) {
		$import_messages[] = 18; /* xml parse error */
		return false;
	}

	return $current_type;
}

/**
 * Checks the hash version. Used as part of Cacti's lib functionality.
 *
 * @param string $hash_version The hash version.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function check_hash_version($hash_version) {
	global $cacti_version_codes, $config, $import_messages;

	foreach ($cacti_version_codes as $version => $code) {
		if ($version == CACTI_VERSION) {
			$current_version_code = $code;
		}

		if ($code == $hash_version) {
			$hash_version_code = $code;
			$current_version = $version;
		}
	}

	if (!isset($current_version_code)) {
		cacti_log("ERROR: $hash_version Current Cacti Version does not exist!", false, 'IMPORT');
		$import_messages[] = 15; /* xml parse error */
		return false;
	} elseif (!isset($hash_version_code)) {
		cacti_log("ERROR: $hash_version hash version does not exist!", false, 'IMPORT');
		$import_messages[] = 16; /* xml parse error */
		return false;
	} elseif ($hash_version_code > $current_version_code) {
		cacti_log("ERROR: $hash_version_code > $current_version_code", false, 'IMPORT');
		cacti_log("ERROR: $hash_version hash version is for a newer Cacti!", false, 'IMPORT');
		$import_messages[] = 17; /* xml parse error */
		return false;
	}

	return $current_version;
}

/**
 * Retrieves the version index. Used as part of Cacti's lib functionality.
 *
 * @param string $string_version The string version.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function get_version_index($string_version) {
	global $cacti_version_codes;

	$i = 0;

	foreach ($cacti_version_codes as $version => $code) {
		if ($string_version == $version) {
			return $i;
		}

		$i++;
	}

	/* version index not found */
	return -1;
}

/**
 * Handles the XML character decode. Used as part of Cacti's lib functionality.
 *
 * @param string $text The text.
 *
 * @return string The resulting string.
 */
function xml_character_decode($text) {
	if (function_exists('html_entity_decode')) {
		return html_entity_decode($text, ENT_QUOTES, 'UTF-8');
	} else {
		$trans_tbl = get_html_translation_table(HTML_ENTITIES);
		$trans_tbl = array_flip($trans_tbl);
		return strtr($text, $trans_tbl);
	}
}

/**
 * Handles the import display results. Used as part of Cacti's lib functionality.
 *
 * @param array $import_debug_info The import debug info.
 * @param array $filestatus The filestatus.
 * @param bool $web The web.
 * @param bool $preview The preview.
 *
 * @return void No value is returned.
 */
function import_display_results($import_debug_info, $filestatus, $web = false, $preview = false) {
	global $hash_type_names, $ignorable_hashes;

	if (!cacti_sizeof($ignorable_hashes)) {
		$ignorable_hashes = array();
	}

	// Capture to a buffer
	ob_start();

	if (cacti_sizeof($import_debug_info)) {
		html_start_box(($preview ? __('Import Preview Results'):__('Import Results')), '100%', '', '3', 'center', '');

		if (cacti_sizeof($filestatus)) {
			if ($preview) {
				print "<tr class='odd'><td><p class='textArea'>" . __('Cacti would make the following changes if the Package was imported:') . '</p>' . PHP_EOL;
			} else {
				print "<tr class='odd'><td><p class='textArea'>" . __('Cacti has imported the following items for the Package:') . '</p>' . PHP_EOL;
			}

			print "<p><strong>" . __('Package Files') . "</strong></p>" . PHP_EOL;

			print '<ul>' . PHP_EOL;
			foreach($filestatus as $filename => $status) {
				print '<li>' . ($preview ? __("[preview] "):"") . html_escape($filename) . ' [' . $status . ']</li>' . PHP_EOL;
			}
			print '</ul>' . PHP_EOL;
		} else {
			if ($preview) {
				print "<tr class='odd'><td><p class='textArea'>" . __('Cacti would make the following changes if the Template was imported:') . '</p>' . PHP_EOL;
			} else {
				print "<tr class='odd'><td><p class='textArea'>" . __('Cacti has imported the following items for the Template:') . '</p>' . PHP_EOL;
			}
		}

		foreach ($import_debug_info as $type => $type_array) {
			if ($type == 'files') {
				continue;
			}

			$type_name = !empty($hash_type_names[$type]) ? $hash_type_names[$type] : "Unknown type: $type";

			print PHP_EOL . "<p><strong>" . $type_name . "</strong></p>" . PHP_EOL;

			foreach ($type_array as $index => $vals) {
				if ($vals['result'] == 'success') {
					$result_text = "<span class='success'>" . __('[success]') . '</span>';
				} elseif ($vals['result'] == 'fail') {
					$result_text = "<span class='failed'>" . __('[fail]') . '</span>';
				} else {
					$result_text = "<span class='success'>" . __('[preview]') . '</span>';
				}

				if ($vals['type'] == 'updated') {
					$type_text = "<span class='updateObject'>" . __('[updated]') . '</span>' . PHP_EOL;
				} elseif ($vals['type'] == 'new') {
					$type_text = "<span class='newObject'>" . __('[new]') . '</span>' . PHP_EOL;
				} else {
					$type_text = "<span class='deviceUp'>" . __('[unchanged]') . '</span>' . PHP_EOL;
				}

				print "<span class='monoSpace'>$result_text " . html_escape($vals['title']) . " $type_text</span><br>" . PHP_EOL;

				if (isset($vals['orphans'])) {
					print '<ul class="monoSpace">' . PHP_EOL;
					foreach($vals['orphans'] as $orphan) {
						print '<li>' . html_escape($orphan) . '</li>' . PHP_EOL;
					}
					print '</ul>' . PHP_EOL;
				}

				if (isset($vals['new_items'])) {
					print '<ul class="monoSpace">' . PHP_EOL;
					foreach($vals['new_items'] as $item) {
						print '<li>' . html_escape($item) . '</li>' . PHP_EOL;
					}
					print '</ul>' . PHP_EOL;
				}

				if (isset($vals['differences'])) {
					print '<ul class="monoSpace">' . PHP_EOL;
					foreach($vals['differences'] as $diff) {
						print '<li>' . $diff . '</li>' . PHP_EOL;
					}
					print '</ul>' . PHP_EOL;
				}

				if (!$preview) {
					$dep_text   = '';
					$dep_errors = false;

					if ((isset($vals['dep'])) && (cacti_sizeof($vals['dep']) > 0)) {
						foreach ($vals['dep'] as $dep_hash => $dep_status) {
							/* known bad hashes in old templates are not a problem to report */
							if (isset($ignorable_hashes[$dep_hash]) && $dep_status != 'met') {
								continue;
							}

							if ($dep_status == 'met') {
								$dep_status_text = "<span class='foundDependency'>" . __('Found Dependency:') . '</span>' . PHP_EOL;
							} else {
								$dep_status_text = "<span class='unmetDependency'>" . __('Unmet Dependency:') . '</span>' . PHP_EOL;
								$dep_errors = true;
							}

							$dep_text .= "<span class='monoSpace'>&nbsp;&nbsp;&nbsp;+ $dep_status_text " . hash_to_friendly_name($dep_hash, true) . "</span><br>" . PHP_EOL;
						}
					}

					/* only print out dependency details if they contain errors; otherwise it would get too long */
					if ($dep_errors == true) {
						print $dep_text;
					}
				}
			}
		}

		print '</td></tr>' . PHP_EOL;

		html_end_box();
	}

	if ($web) {
		print ob_get_clean();
	} else {
		$output = ob_get_clean();
		$output = explode("\n", $output);

		if (cacti_sizeof($output)) {
			foreach($output as $line) {
				$line = trim(str_replace('&nbsp;', '', strip_tags($line)));

				if ($line != '') {
					print $line . PHP_EOL;
				}
			}
		}
	}
}

/**
 * Handles the XML to array. Used as part of Cacti's lib functionality.
 *
 * @param mixed $data The data.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function xml_to_array($data) {
    if (is_object($data)) {
        $data = get_object_vars($data);
    }
    return (is_array($data)) ? array_map(__FUNCTION__,$data) : $data;
}

/**
 * Handles the import is base64 encoded. Used as part of Cacti's lib functionality.
 *
 * @param string $string The string.
 *
 * @return bool True on success, false otherwise.
 */
function import_is_base64_encoded($string) {
	$decoded = base64_decode($string, true);

	if ($decoded === false || base64_encode($decoded) !== $string) {
		return false;
	}

	/* a path such as /usr/bin/uptime uses the same characters, but does not decode to text; whether the text is allowed is for cacti_input_string_is_safe() to decide */
	return $decoded !== '' && preg_match('//u', $decoded) === 1;
}
