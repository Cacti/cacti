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

use Jfcherng\Diff\DiffHelper;

/** The type codes of the SNMP input fields that hold a secret. */
const CONFIG_AS_CODE_SECRET_TYPES = ['snmp_community', 'snmp_password', 'snmp_priv_passphrase'];

/** Names that custom data input methods commonly give a field that holds a secret. */
const CONFIG_AS_CODE_SECRET_NAMES = '/passw|passphrase|pwd|secret|token|community|credential|(api|private|auth)[_ -]?key/i';

/**
 * Recursively sort associative array keys for deterministic Git diffs.
 *
 * The top level is left in export order: import_xml_data() imports objects
 * of one type in file order, and an inherited CDEF has to come before the
 * CDEF that uses it.
 *
 * @param array<mixed, mixed> $data
 *
 * @return array<mixed, mixed>
 */
function config_as_code_normalize_array(array $data, bool $sortKeys = false) : array {
	foreach ($data as $key => $value) {
		if (is_array($value)) {
			$data[$key] = config_as_code_normalize_array($value, true);
		}
	}

	if ($sortKeys && !array_is_list($data)) {
		ksort($data, SORT_STRING);
	}

	return $data;
}

/**
 * Parse Cacti template XML into a deterministic normalized array.
 *
 * @return array<string, mixed>
 */
function config_as_code_xml_to_array(string $xml) : array {
	if (!function_exists('xml2array')) {
		require_once __DIR__ . '/xml.php';
	}

	$parsed = xml2array($xml);

	if (!is_array($parsed) || $parsed === []) {
		throw new InvalidArgumentException('Invalid or empty Cacti XML payload.');
	}

	return config_as_code_normalize_array($parsed);
}

/**
 * Serialize a normalized template array back into Cacti <cacti> XML.
 *
 * @param array<string, mixed> $data
 */
function config_as_code_array_to_xml(array $data) : string {
	$xml  = "<cacti>\n";
	$xml .= config_as_code_encode_xml_nodes($data, 1);
	$xml .= "</cacti>\n";

	return $xml;
}

/**
 * @param array<mixed, mixed> $nodes
 */
function config_as_code_encode_xml_nodes(array $nodes, int $depth) : string {
	$indent = str_repeat("\t", $depth);
	$out    = '';

	foreach ($nodes as $tag => $value) {
		$tagName = (string) $tag;

		if (preg_match('/^[A-Za-z_][A-Za-z0-9._:-]*$/', $tagName) !== 1) {
			throw new InvalidArgumentException(sprintf("Invalid XML element name '%s'.", $tagName));
		}

		if (is_array($value)) {
			$out .= $indent . '<' . $tagName . ">\n";
			$out .= config_as_code_encode_xml_nodes($value, $depth + 1);
			$out .= $indent . '</' . $tagName . ">\n";
		} else {
			$escaped = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
			$out .= $indent . '<' . $tagName . '>' . $escaped . '</' . $tagName . ">\n";
		}
	}

	return $out;
}

/**
 * Reject any format but JSON, the only one config-as-code reads and writes.
 */
function config_as_code_check_format(string $format) : void {
	if (strtolower(trim($format)) !== 'json') {
		throw new InvalidArgumentException(sprintf("Unsupported config-as-code format '%s'; only json is supported.", $format));
	}
}

/**
 * Encode a normalized config array as canonical JSON.
 *
 * @param array<string, mixed> $data
 */
function config_as_code_encode(array $data) : string {
	return json_encode(config_as_code_normalize_array($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
}

/**
 * Decode JSON config content into a normalized array.
 *
 * @return array<string, mixed>
 */
function config_as_code_decode(string $content) : array {
	if (trim($content) === '') {
		throw new InvalidArgumentException('Config-as-code input is empty.');
	}

	try {
		$decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
	} catch (JsonException $e) {
		throw new InvalidArgumentException('Invalid JSON config: ' . $e->getMessage(), 0, $e);
	}

	if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
		throw new InvalidArgumentException('Decoded config-as-code payload must be a non-empty JSON object.');
	}

	return config_as_code_normalize_array($decoded);
}

/**
 * Compute a unified diff between two serialized config documents.
 */
function config_as_code_diff(string $before, string $after) : string {
	return DiffHelper::calculate($before, $after, 'Unified', [
		'context' => 3,
	]);
}

/**
 * Leave the stored secrets of Data Templates out of an export.
 *
 * Only the value is removed. The rest of the item stays, so an import still
 * sets whether each Data Source may use its own value. A value that is only a
 * replacement tag, such as |host_snmp_community|, is not a secret.
 *
 * @param array<string, mixed> $data
 * @param list<string>|null    $omitted receives 'Data Template name: field name' for each value removed
 *
 * @param-out list<string> $omitted
 *
 * @return array<string, mixed>
 */
function config_as_code_remove_secrets(array $data, ?array &$omitted = null) : array {
	$omitted = [];

	foreach ($data as $hash => $object) {
		// 01 is the type code of a Data Template, the only object that stores input values
		if (!str_starts_with((string) $hash, 'hash_01') || !is_array($object) || !is_array($object['data'] ?? null)) {
			continue;
		}

		foreach ($object['data'] as $key => $item) {
			$value = is_array($item) ? ($item['value'] ?? '') : '';

			if (!is_string($value) || $value === '' || preg_match('/^\|[a-z0-9_:]+\|$/iD', $value) === 1) {
				continue;
			}

			$field = db_fetch_row_prepared('SELECT name, data_name, type_code
				FROM data_input_fields
				WHERE hash = ?',
				[substr((string) $item['data_input_field_id'], -32)]);

			// the export read this field a moment ago, so no row means that the query failed
			if (empty($field)) {
				throw new RuntimeException('The data input fields could not be checked for secrets.');
			}

			$name      = (string) ($field['data_name'] ?? '');
			$has_login = preg_match('~://[^/\s:@]*:[^/\s@]+@~', $value) === 1;

			if ($has_login || in_array($field['type_code'] ?? '', CONFIG_AS_CODE_SECRET_TYPES, true)
				|| preg_match(CONFIG_AS_CODE_SECRET_NAMES, $name . ' ' . ($field['name'] ?? '')) === 1) {
				unset($data[$hash]['data'][$key]['value']);
				$omitted[] = ($object['name'] ?? $hash) . ': ' . $name;
			}
		}
	}

	return $data;
}

/**
 * Give each data item without a value the one this system already stores.
 *
 * The importer writes an empty string for a missing value, which would erase
 * the secret that an export left out. A field with no stored value stays empty.
 *
 * @param array<string, mixed> $data
 *
 * @return array<string, mixed>
 */
function config_as_code_keep_stored_values(array $data) : array {
	foreach ($data as $hash => $object) {
		if (!str_starts_with((string) $hash, 'hash_01') || !is_array($object) || !is_array($object['data'] ?? null)) {
			continue;
		}

		foreach ($object['data'] as $key => $item) {
			if (!is_array($item) || array_key_exists('value', $item) || !is_string($item['data_input_field_id'] ?? null)) {
				continue;
			}

			$stored = db_fetch_assoc_prepared('SELECT did.value
				FROM data_input_data AS did
				INNER JOIN data_input_fields AS dif
				ON dif.id = did.data_input_field_id
				INNER JOIN data_template_data AS dtd
				ON dtd.id = did.data_template_data_id
				INNER JOIN data_template AS dt
				ON dt.id = dtd.data_template_id
				WHERE dtd.local_data_id = 0
				AND dt.hash = ?
				AND dif.hash = ?',
				[substr((string) $hash, -32), substr($item['data_input_field_id'], -32)]);

			if (!is_array($stored)) {
				throw new RuntimeException('The stored Data Template values could not be read.');
			}

			// the importer decodes entities once more than the XML parser does
			$data[$hash]['data'][$key]['value'] = htmlspecialchars((string) ($stored[0]['value'] ?? ''), ENT_QUOTES, 'UTF-8');
		}
	}

	return $data;
}

/**
 * Collect every object's dependencies from an import result.
 *
 * A preview writes nothing, so an object that the file itself supplies counts
 * as met.
 *
 * @param array<mixed, mixed>  $info the per-object results of import_xml_data()
 * @param array<string, mixed> $data the imported configuration
 *
 * @return array<string, string> 'met' or 'unmet' by hash
 */
function config_as_code_dependencies(array $info, array $data) : array {
	$supplied = [];

	$collect = static function (array $nodes) use (&$collect, &$supplied) : void {
		foreach ($nodes as $key => $value) {
			if (str_starts_with((string) $key, 'hash_')) {
				$supplied[substr((string) $key, 5, 2) . substr((string) $key, -32)] = true;
			}

			if (is_array($value)) {
				$collect($value);
			}
		}
	};

	$collect($data);

	$dependencies = [];

	foreach ($info as $objects) {
		foreach (is_array($objects) ? $objects : [] as $object) {
			foreach (is_array($object) ? ($object['dep'] ?? []) : [] as $hash => $state) {
				$met = $state === 'met' || isset($supplied[substr((string) $hash, 5, 2) . substr((string) $hash, -32)]);

				$dependencies[$hash] = $met && ($dependencies[$hash] ?? 'met') === 'met' ? 'met' : 'unmet';
			}
		}
	}

	return $dependencies;
}

/**
 * The Data Source Profile an import uses: the requested one, or the system
 * default when it does not exist, as cli/import_template.php does.
 */
function config_as_code_profile_id(int $profileId = 0) : int {
	$id = $profileId > 0 ? db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE id = ?', [$profileId]) : 0;

	if (empty($id)) {
		$id = db_fetch_cell('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1');
	}

	if (empty($id)) {
		throw new RuntimeException('No Data Source Profile was found on the system.');
	}

	return (int) $id;
}

/**
 * Export a Cacti template or other exportable object as JSON.
 *
 * Stored secrets are left out and listed in $omitted unless $includeSecrets is set.
 *
 * @param list<string>|null $omitted
 *
 * @param-out list<string> $omitted
 */
function config_as_code_export_template(string $type, int $id, bool $followDeps = true, bool $includeSecrets = false, ?array &$omitted = null) : string {
	if (!function_exists('get_item_xml')) {
		require_once __DIR__ . '/export.php';
	}

	$xml = get_item_xml($type, $id, $followDeps);

	if (trim($xml) === '') {
		throw new RuntimeException(sprintf('No XML exported for %s #%d.', $type, $id));
	}

	$data    = config_as_code_xml_to_array($xml);
	$omitted = [];

	if (!$includeSecrets) {
		$data = config_as_code_remove_secrets($data, $omitted);
	}

	return config_as_code_encode($data);
}

/**
 * Import JSON config through Cacti's import engine, defaulting to a dry-run preview.
 *
 * info holds the per-object results import_xml_data() returns, dependencies
 * whether each object they refer to was found. ok is false when the import was
 * refused or a dependency is missing.
 *
 * @return array{ok: bool, dry_run: bool, info: array<mixed, mixed>, dependencies: array<string, string>, messages: mixed}
 */
function config_as_code_import(string $content, bool $dryRun = true, int $profileId = 1, bool $removeOrphans = false) : array {
	global $preview_only, $import_debug_info, $import_messages;

	if (!function_exists('import_xml_data')) {
		require_once __DIR__ . '/import.php';
	}

	// lib/import.php calls update_replication_crc() but does not load it
	if (!function_exists('update_replication_crc')) {
		require_once __DIR__ . '/utility.php';
	}

	$data = config_as_code_keep_stored_values(config_as_code_decode($content));
	$xml  = config_as_code_array_to_xml($data);

	$prevPreview       = $preview_only ?? false;
	$preview_only      = $dryRun;
	$import_debug_info = [];
	$import_messages   = [];

	try {
		$result = import_xml_data($xml, false, $profileId, $removeOrphans);
	} finally {
		$preview_only = $prevPreview;
	}

	$info         = is_array($result) ? $result : [];
	$dependencies = config_as_code_dependencies($info, $data);

	return [
		'ok'           => $result !== false && !in_array('unmet', $dependencies, true),
		'dry_run'      => $dryRun,
		'info'         => $info,
		'dependencies' => $dependencies,
		'messages'     => $import_messages,
	];
}
