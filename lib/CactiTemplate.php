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

require_once __DIR__ . '/import.php';
require_once __DIR__ . '/poller.php';
require_once __DIR__ . '/template.php';
require_once __DIR__ . '/utility.php';

/**
 * The outcome of one template import or preview.
 *
 * $error is null when every object in the file was accepted, or one of the codes
 * CactiTemplate documents. $details is the importer's own structure, for
 * Cacti's display functions; other callers read $objects.
 */
final readonly class CactiTemplateImportResult {
	/**
	 * @param bool                                                                                                     $preview  Whether nothing was saved.
	 * @param string|null                                                                                              $error    A stable error code.
	 * @param list<array{type: string, hash: string, name: string, status: string, failed: bool, unmet: list<string>}> $objects  The objects in the order they were read.
	 * @param array<string, string>                                                                                    $files    Script and resource files the objects name, with whether each was found.
	 * @param list<string>                                                                                             $messages Translated reasons for a refusal.
	 * @param array<string, array<mixed>>                                                                              $details  @internal What import_xml_data() returned.
	 */
	public function __construct(
		public bool $preview,
		public ?string $error = null,
		public array $objects = [],
		public array $files = [],
		public array $messages = [],
		public array $details = []
	) {
	}
}

/**
 * Preview or import a Cacti template file.
 *
 * import_xml_data() does the work. It takes its preview switch, and reports its
 * reasons, through global variables; this class sets them for one call, puts them
 * back, and returns what happened as a value.
 *
 * Error codes:
 *   empty_document  there is no XML to read
 *   no_profile      the Data Source Profile does not exist
 *   rejected        the importer refused the file
 *   object_failed   at least one object could not be saved; see 'failed' in $objects
 *
 * $messages gives the reason for the first two, and for 'rejected' when the importer gave one.
 *
 * An import is not atomic. The importer saves one object after another, so a
 * 'rejected' or 'object_failed' import can leave the objects saved before it.
 * The caller checks that the user may import templates.
 */
final class CactiTemplate {
	/**
	 * Report what an import would change.
	 *
	 * @param string       $xml             The template XML.
	 * @param int|null     $profile_id      The Data Source Profile for new Data Templates, null for the default.
	 * @param bool         $import_as_new   Add the Data Source Profiles in the file as new ones, each time.
	 * @param bool         $remove_orphans  Remove Graph Template items the file no longer has.
	 * @param bool         $replace_svalues Replace the suggested values of Data Queries.
	 * @param list<string> $hashes          Import only these objects, all when empty.
	 *
	 * @return CactiTemplateImportResult The result, with $preview set.
	 */
	public static function previewImport(string $xml, ?int $profile_id = null, bool $import_as_new = false, bool $remove_orphans = false, bool $replace_svalues = false, array $hashes = []) : CactiTemplateImportResult {
		return self::run(true, $xml, $profile_id, $import_as_new, $remove_orphans, $replace_svalues, $hashes);
	}

	/**
	 * Import the objects in a template file.
	 *
	 * @param string       $xml             The template XML.
	 * @param int|null     $profile_id      The Data Source Profile for new Data Templates, null for the default.
	 * @param bool         $import_as_new   Add the Data Source Profiles in the file as new ones, each time.
	 * @param bool         $remove_orphans  Remove Graph Template items the file no longer has.
	 * @param bool         $replace_svalues Replace the suggested values of Data Queries.
	 * @param list<string> $hashes          Import only these objects, all when empty.
	 *
	 * @return CactiTemplateImportResult The result.
	 */
	public static function import(string $xml, ?int $profile_id = null, bool $import_as_new = false, bool $remove_orphans = false, bool $replace_svalues = false, array $hashes = []) : CactiTemplateImportResult {
		return self::run(false, $xml, $profile_id, $import_as_new, $remove_orphans, $replace_svalues, $hashes);
	}

	/**
	 * @param list<string> $hashes Import only these objects, all when empty.
	 */
	private static function run(bool $preview, string $xml, ?int $profile_id, bool $import_as_new, bool $remove_orphans, bool $replace_svalues, array $hashes) : CactiTemplateImportResult {
		if (trim($xml) === '') {
			return new CactiTemplateImportResult($preview, 'empty_document', messages: [__('The file has no XML to read.')]);
		}

		$profile_id = (int) ($profile_id === null
			? db_fetch_cell('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1')
			: db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE id = ?', [$profile_id]));

		if ($profile_id <= 0) {
			return new CactiTemplateImportResult($preview, 'no_profile', messages: [__('The Data Source Profile does not exist.')]);
		}

		$previous = [$GLOBALS['preview_only'] ?? null, $GLOBALS['import_messages'] ?? null];

		$GLOBALS['preview_only']    = $preview;
		$GLOBALS['import_messages'] = [];

		try {
			$details  = import_xml_data($xml, $import_as_new, $profile_id, $remove_orphans, $replace_svalues, $hashes);
			$messages = self::messages($GLOBALS['import_messages']);
		} finally {
			[$GLOBALS['preview_only'], $GLOBALS['import_messages']] = $previous;
		}

		if (!is_array($details)) {
			return new CactiTemplateImportResult($preview, 'rejected', messages: $messages);
		}

		$objects = self::objects($details);
		$failed  = in_array(true, array_column($objects, 'failed'), true);

		return new CactiTemplateImportResult($preview, $failed ? 'object_failed' : null, $objects, $details['files'] ?? [], $messages, $details);
	}

	/**
	 * @param array<string, array<mixed>> $details What import_xml_data() returned.
	 *
	 * @return list<array{type: string, hash: string, name: string, status: string, failed: bool, unmet: list<string>}>
	 */
	private static function objects(array $details) : array {
		$ignorable = $GLOBALS['ignorable_hashes'] ?? [];
		$objects   = [];

		unset($details['files']);

		foreach ($details as $type => $rows) {
			foreach ($rows as $row) {
				$unmet = array_map(strval(...), array_keys($row['dep'] ?? [], 'unmet', true));

				$objects[] = [
					'type'   => $type,
					'hash'   => (string) $row['hash'],
					'name'   => (string) $row['title'],
					'status' => (string) $row['type'],
					'failed' => $row['result'] === 'fail',
					'unmet'  => array_values(array_diff($unmet, $ignorable)),
				];
			}
		}

		return $objects;
	}

	/**
	 * @param array<int> $codes Keys of the global message list.
	 *
	 * @return list<string>
	 */
	private static function messages(array $codes) : array {
		$texts = [];

		foreach (array_unique($codes) as $code) {
			if (isset($GLOBALS['messages'][$code]['message'])) {
				$texts[] = $GLOBALS['messages'][$code]['message'];
			}
		}

		return $texts;
	}
}
