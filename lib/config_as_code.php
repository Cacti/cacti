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
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Recursively sort associative array keys for deterministic Git diffs.
 *
 * @param array<mixed, mixed> $data
 *
 * @return array<mixed, mixed>
 */
function config_as_code_normalize_array(array $data) : array {
	$isList = array_is_list($data);

	foreach ($data as $key => $value) {
		if (is_array($value)) {
			$data[$key] = config_as_code_normalize_array($value);
		}
	}

	if (!$isList) {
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
 * Encode a normalized config array as canonical YAML or JSON.
 *
 * @param array<string, mixed> $data
 */
function config_as_code_encode(array $data, string $format = 'yaml') : string {
	$normalized = config_as_code_normalize_array($data);
	$fmt        = strtolower(trim($format));

	if ($fmt === 'json') {
		return json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
	}

	if ($fmt === 'yaml' || $fmt === 'yml') {
		return Yaml::dump($normalized, 12, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
	}

	throw new InvalidArgumentException(sprintf("Unsupported config-as-code format '%s'.", $format));
}

/**
 * Decode YAML or JSON config content into a normalized array.
 *
 * @return array<string, mixed>
 */
function config_as_code_decode(string $content, string $format = 'auto') : array {
	$trimmed = ltrim($content);

	if ($trimmed === '') {
		throw new InvalidArgumentException('Config-as-code input is empty.');
	}

	$fmt = strtolower(trim($format));

	if ($fmt === 'auto') {
		$fmt = (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) ? 'json' : 'yaml';
	}

	if ($fmt === 'json') {
		try {
			$decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new InvalidArgumentException('Invalid JSON config: ' . $e->getMessage(), 0, $e);
		}
	} elseif ($fmt === 'yaml' || $fmt === 'yml') {
		try {
			$decoded = Yaml::parse($content, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
		} catch (ParseException $e) {
			throw new InvalidArgumentException('Invalid YAML config: ' . $e->getMessage(), 0, $e);
		}
	} else {
		throw new InvalidArgumentException(sprintf("Unsupported config-as-code format '%s'.", $format));
	}

	if (!is_array($decoded) || $decoded === []) {
		throw new InvalidArgumentException('Decoded config-as-code payload must be a non-empty object/map.');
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
 * Export a Cacti template or automation-supported object as YAML or JSON.
 */
function config_as_code_export_template(string $type, int $id, bool $followDeps = true, string $format = 'yaml') : string {
	if (!function_exists('get_item_xml')) {
		require_once __DIR__ . '/export.php';
	}

	$xml = get_item_xml($type, $id, $followDeps);

	if (trim($xml) === '') {
		throw new RuntimeException(sprintf('No XML exported for %s #%d.', $type, $id));
	}

	return config_as_code_encode(config_as_code_xml_to_array($xml), $format);
}

/**
 * Import YAML or JSON config via Cacti's import engine, defaulting to dry-run preview.
 *
 * @return array{ok: bool, dry_run: bool, info: mixed, messages: mixed}
 */
function config_as_code_import(string $content, string $format = 'auto', bool $dryRun = true,
	int $profileId = 1, bool $removeOrphans = false) : array {
	global $preview_only, $import_debug_info, $import_messages;

	if (!function_exists('import_xml_data')) {
		require_once __DIR__ . '/import.php';
	}

	$data = config_as_code_decode($content, $format);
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
		'ok'       => $result !== false,
		'dry_run'  => $dryRun,
		'info'     => $import_debug_info,
		'messages' => $import_messages,
	];
}
