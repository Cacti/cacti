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
 * Export a Cacti template or other exportable object as JSON.
 */
function config_as_code_export_template(string $type, int $id, bool $followDeps = true) : string {
	if (!function_exists('get_item_xml')) {
		require_once __DIR__ . '/export.php';
	}

	$xml = get_item_xml($type, $id, $followDeps);

	if (trim($xml) === '') {
		throw new RuntimeException(sprintf('No XML exported for %s #%d.', $type, $id));
	}

	return config_as_code_encode(config_as_code_xml_to_array($xml));
}

/**
 * Import JSON config through Cacti's import engine, defaulting to a dry-run preview.
 *
 * info holds the per-object results import_xml_data() returns, dependencies
 * the dependency check it records.
 *
 * @return array{ok: bool, dry_run: bool, info: array<mixed, mixed>, dependencies: mixed, messages: mixed}
 */
function config_as_code_import(string $content, bool $dryRun = true, int $profileId = 1, bool $removeOrphans = false) : array {
	global $preview_only, $import_debug_info, $import_messages;

	if (!function_exists('import_xml_data')) {
		require_once __DIR__ . '/import.php';
	}

	$data = config_as_code_decode($content);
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

	return [
		'ok'           => $result !== false,
		'dry_run'      => $dryRun,
		'info'         => is_array($result) ? $result : [],
		'dependencies' => $import_debug_info,
		'messages'     => $import_messages,
	];
}
