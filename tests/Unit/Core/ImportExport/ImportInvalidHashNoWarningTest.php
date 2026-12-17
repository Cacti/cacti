<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Issue #9224: import_xml_data() read $parsed_hash['type'] before it checked
 * parse_xml_hash() for false. A top-level element that is not an object hash,
 * such as the <info> block of a package file, logged two PHP warnings.
 */

require_once dirname(__DIR__, 4) . '/lib/import.php';
require_once dirname(__DIR__, 4) . '/lib/xml.php';

if (empty($GLOBALS['hash_type_codes'])) {
	[$GLOBALS['hash_type_codes'], $GLOBALS['cacti_version_codes']] = (static function () : array {
		require CACTI_PATH_INCLUDE . '/global_arrays.php';

		return [$hash_type_codes, $cacti_version_codes];
	})();
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('import_messages', 'preview_only');
});

test('a top-level element that is not an object hash raises no PHP warning (#9224)', function () {
	$GLOBALS['import_messages'] = [];
	$GLOBALS['preview_only']    = true;
	$warnings                   = [];

	$prior = set_error_handler(function (int $no, string $str) use (&$warnings) {
		$warnings[] = $str;

		return true;
	});

	try {
		$xml    = '<cacti><info><name>package</name></info></cacti>';
		$result = import_xml_data($xml, false, 1);
	} finally {
		restore_error_handler();
	}

	expect($warnings)->toBe([]);
	// A rejected template must stop installation rather than look like an empty success.
	expect($result)->toBeFalse();
});

afterEach(function () : void {
	$this->restoreGlobals();
});
