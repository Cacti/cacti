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

function package_import_store_state(array $selected_items, array $selected_hashes, array $selected_files, array $context) : string {
	$state_limit = 10;
	$token       = generate_hash();

	if (!isset($_SESSION['sess_package_import_state']) || !is_array($_SESSION['sess_package_import_state'])) {
		$_SESSION['sess_package_import_state'] = [];
	}

	$_SESSION['sess_package_import_state'][$token] = [
		'selected_items'      => $selected_items,
		'selected_hashes'     => $selected_hashes,
		'selected_files'      => $selected_files,
		'package_location'    => $context['package_location'],
		'data_source_profile' => $context['data_source_profile'],
		'remove_orphans'      => $context['remove_orphans'],
		'replace_svalues'     => $context['replace_svalues'],
	];

	while (cacti_sizeof($_SESSION['sess_package_import_state']) > $state_limit) {
		array_shift($_SESSION['sess_package_import_state']);
	}

	return $token;
}

function package_import_take_state(string $token) : array|false {
	if ($token === '' || !isset($_SESSION['sess_package_import_state'][$token]) || !is_array($_SESSION['sess_package_import_state'][$token])) {
		return false;
	}

	$import_state = $_SESSION['sess_package_import_state'][$token];

	unset($_SESSION['sess_package_import_state'][$token]);

	if (
		!isset($import_state['selected_items']) ||
		!isset($import_state['selected_hashes']) ||
		!isset($import_state['selected_files']) ||
		!is_array($import_state['selected_items']) ||
		!is_array($import_state['selected_hashes']) ||
		!is_array($import_state['selected_files']) ||
		!isset($import_state['package_location']) ||
		!isset($import_state['data_source_profile']) ||
		!array_key_exists('remove_orphans', $import_state) ||
		!array_key_exists('replace_svalues', $import_state)
	) {
		return false;
	}

	return $import_state;
}

function get_repo_file(string $repo_id, string $filename = 'package.manifest', bool $javascript = false) : mixed {
	// The manifest is not signed, so a file name taken from it must name a
	// file directly inside the repository.
	if (!package_repo_filename_valid($filename)) {
		cacti_log('WARNING: Package Repository file name rejected: ' . $filename, false, 'IMPORT');

		return false;
	}

	$repo = db_fetch_row_prepared('SELECT *
		FROM package_repositories
		WHERE id = ?',
		[$repo_id]);

	if (is_array($repo) && cacti_sizeof($repo)) {
		if ($repo['repo_type'] == 0) { // GitHub
			$repoloc = str_replace('github.com', 'raw.githubusercontent.com', $repo['repo_location']);
			$file    = $repoloc . '/' . $repo['repo_branch'] . '/' . $filename;

			if ($repo['repo_api_key'] != '') {
				$http_options = ['headers' => ['Authorization: Bearer ' . $repo['repo_api_key']]];
			} else {
				$http_options = [];
			}

			$result = cacti_http('GET', $file, $http_options);

			$data = ($result['success'] ? $result['body'] : '');

			if ($data != '') {
				return $data;
			}

			if (!$javascript) {
				raise_message('repo_missing', __('The Repo \'%s\' is NOT Reachable on GitHub or the \'%s\' file is missing or it could be an invalid branch.  Valid Package Locations are normally: https://github.com/Author/RepoName/.', $repo['name'], $filename), MESSAGE_LEVEL_ERROR);
			}
		} elseif ($repo['repo_type'] == 2) { // Direct URL
			$file = $repo['repo_location'] . '/' . $filename;

			$result = cacti_http('GET', $file);

			$data = ($result['success'] ? $result['body'] : '');

			if ($data != '') {
				return $data;
			}

			if (!$javascript) {
				raise_message('repo_missing', __('The Repo \'%s\' is NOT Reachable at the URL Location or the package.manifest file is missing.', $repo['name']), MESSAGE_LEVEL_ERROR);
			}
		} else { // Server Directory
			// Symlinks are allowed as long as the resolved file stays inside the repository directory.
			$base = realpath($repo['repo_location']);
			$file = ($base === false || str_contains($filename, "\0")) ? false : realpath($base . '/' . $filename);

			if ($file !== false && !cacti_path_is_within($file, $base)) {
				$file = false;
			}

			if ($file !== false && is_file($file)) {
				$data = file_get_contents($file);

				if ($data != '') {
					return $data;
				}

				if (!$javascript) {
					raise_message('repo_exists', __('The Repo \'%s\' is Reachable on the Local Cacti Server.  But not data returned from the manifest file.', $repo['name']), MESSAGE_LEVEL_ERROR);
				}
			} elseif (!$javascript) {
				raise_message('repo_missing', __('The Repo \'%s\' is NOT Reachable on the Local Cacti Server or the package.manifest file is missing.', $repo['name']), MESSAGE_LEVEL_ERROR);
			}
		}
	}

	return false;
}

function get_repo_manifest_file(string $repo_id) : string {
	return get_repo_file($repo_id, 'package.manifest');
}

function package_prepare_import_array(array &$templates, array &$files, string $package_name, string $package_filename, array $import_info) : void {
	global $hash_type_names;

	/**
	 * This function will create an array of item types and their status
	 * the user will have an option to import select items based upon
	 * these values.
	 *
	 * $templates['template_hash'] = array(
	 *    'package'      => 'some_package_name',
	 *    'package_file' => 'some_package_filename',
	 *    'type'         => 'some_type',
	 *    'type_name'    => 'some_type_name',
	 *    'name'         => 'some_name',
	 *    'status'       => 'some_status'
	 * );
	 *
	 * $files[$package_filename|$package_name] = array(
	 *    'filename' => 'somefilename'
	 * );
	 */

	if (cacti_sizeof($import_info)) {
		if (cacti_sizeof($import_info[1])) {
			foreach ($import_info[1] as $filename => $status) {
				$files["$package_filename|$package_name"][$filename] = $status;
			}
		}

		foreach ($import_info[0] as $type => $type_array) {
			if ($type == 'files') {
				continue;
			}

			foreach ($type_array as $vals) {
				$hash = $vals['hash'];

				if (!isset($templates[$hash])) {
					$templates[$hash]['package']      = $package_name;
					$templates[$hash]['package_file'] = $package_filename;
					$templates[$hash]['status']       = $vals['type'];
				} else {
					$templates[$hash]['package'] .= '<br>' . $package_name;
					$templates[$hash]['package_file'] .= '<br>' . $package_filename;
					$templates[$hash]['status'] .= '<br>' . $vals['type'];
				}

				$templates[$hash]['type']      = $type;
				$templates[$hash]['type_name'] = $hash_type_names[$type];
				$templates[$hash]['name']      = $vals['title'];

				unset($vals['title']);
				unset($vals['result']);
				unset($vals['hash']);
				unset($vals['type']);

				if (isset($vals['dep'])) {
					unset($vals['dep']);
				}

				if (cacti_sizeof($vals)) {
					$templates[$hash]['vals'][$package_name] = $vals;
				}
			}
		}
	}
}
