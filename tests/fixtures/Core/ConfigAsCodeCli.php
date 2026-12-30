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
 * Run cli/config_as_code.php, or the lazy loading of lib/config_as_code.php,
 * without a database.
 *
 *   php ConfigAsCodeCli.php --action=export --id=1
 *   php ConfigAsCodeCli.php lazy-export | lazy-import | lazy-xml
 *
 * The script ends in exit(), so each run is one process. Without a lazy mode
 * the fixture runs the checked-in script at its own line numbers, with only cli_check.php (it opens
 * the database) and the exporter and importer replaced: get_item_xml() returns
 * a small template and import_xml_data() reports what it was asked to do.
 * CONFIG_AS_CODE_POLLER_ID=2 runs the script as a collector, and
 * CONFIG_AS_CODE_OFFLINE=1 takes the main database away from it.
 * CONFIG_AS_CODE_STORED is the value that the system stores for its only field.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/vendor/autoload.php';

define('CACTI_PATH_LIBRARY', $root . '/lib');

// the helpers of lib/functions.php that the exporter and lib/xml.php call
function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return cacti_sizeof($value);
}

// Any other first word is an option of the script itself: getopt() stops at a
// word that is not an option, so the script's options follow the file name.
$mode = $argv[1] ?? '';

// The lazy modes run the real loaders; nothing but a function of the callee is faked.
if ($mode === 'lazy-xml') {
	require_once $root . '/lib/config_as_code.php';

	try {
		config_as_code_xml_to_array('');
	} catch (InvalidArgumentException $e) {
		print $e->getMessage() . "\n";
	}

	exit(0);
}

if ($mode === 'lazy-export') {
	require_once $root . '/lib/config_as_code.php';

	// An unknown type goes to the plugin hook, which has no plugin to answer it.
	function api_plugin_hook_function(string $hook, mixed $data = null) : mixed {
		return $data;
	}

	try {
		config_as_code_export_template('no_such_type', 1, false);
	} catch (InvalidArgumentException $e) {
		print $e->getMessage() . "\n";
	}

	exit(0);
}

if ($mode === 'lazy-import') {
	require_once $root . '/lib/config_as_code.php';

	try {
		config_as_code_import('');
	} catch (InvalidArgumentException $e) {
		print $e->getMessage() . "\n";
	}

	exit(0);
}

// declared only now: the lazy modes above need the real exporter and importer
if (true) {
	function get_item_xml(string $type, int $id, bool $follow_deps) : string {
		if ($type === 'nothing') {
			return '';
		}

		if ($type === 'secret') {
			return "<cacti><hash_010001><name>secret $id</name><data><item_000><data_input_field_id>hash_070001</data_input_field_id><value>S3cret</value></item_000></data></hash_010001></cacti>";
		}

		if ($type === 'method') {
			return "<cacti><hash_030001><name>method $id</name><input_string>" . base64_encode('x.pl --password=S3cret') . '</input_string></hash_030001></cacti>';
		}

		$type_id = "$type $id" . ($GLOBALS['fixture_uses_main'] ? ' from main' : '');

		return "<cacti><hash_0001><name>$type_id</name><deps>" . ($follow_deps ? 'yes' : 'no') . '</deps></hash_0001></cacti>';
	}

	// the only field is the SNMP community
	function db_fetch_assoc_prepared(string $sql, array $params) : array {
		if (str_contains($sql, 'data_input_data')) {
			$stored = getenv('CONFIG_AS_CODE_STORED');

			return is_string($stored) ? [['value' => $stored]] : [];
		}

		return [['name' => 'SNMP Community', 'data_name' => 'snmp_community', 'type_code' => 'snmp_community']];
	}

	// every profile that is asked for exists; the system default is profile 1
	function db_fetch_cell_prepared(string $sql, array $params) : string {
		return (string) $params[0];
	}

	function db_fetch_cell(string $sql) : string {
		return '1';
	}

	function db_switch_remote_to_main() : bool {
		return $GLOBALS['fixture_uses_main'] = true;
	}

	function import_xml_data(string $xml, bool $import_as_new, int $profile_id, bool $remove_orphans) : array|false {
		global $preview_only;

		if (str_contains($xml, 'refused')) {
			return false;
		}

		return ['cdef' => ['dry_run' => $preview_only, 'profile' => $profile_id, 'bytes' => strlen($xml) > 0]];
	}
}

require_once $root . '/lib/config_as_code.php';

$fixture_uses_main = false;
$remote_db_cnn_id  = getenv('CONFIG_AS_CODE_OFFLINE') === '1' ? false : new stdClass();
define('POLLER_ID', (int) (getenv('CONFIG_AS_CODE_POLLER_ID') ?: 1));

$script = $root . '/cli/config_as_code.php';
$lines  = file($script, FILE_IGNORE_NEW_LINES);
$swap   = [];

foreach ($lines as $number => $line) {
	// cli_check.php would load global.php and open the database
	if (str_contains($line, "include/cli_check.php'")) {
		$swap[$number + 1] = '$no_http_headers = true;';
	}

	// the lib is already loaded
	if (str_contains($line, "CACTI_PATH_LIBRARY . '/config_as_code.php'")) {
		$swap[$number + 1] = '$loaded = true;';
	}

	// a copy of the script has no include/ beside it
	if (str_contains($line, "__DIR__ . '/../include/cacti_version'")) {
		$swap[$number + 1] = str_replace("__DIR__ . '/../include/cacti_version'", var_export($root . '/include/cacti_version', true), $line);
	}
}

if (count($swap) !== 3) {
	throw new RuntimeException('cli/config_as_code.php no longer has the lines this fixture replaces');
}

// The script exits before cacti_fixture_map_require() can remove its copy.
// Coverage is recorded by earlier shutdown functions, so remove it last.
register_shutdown_function(static function () : void {
	foreach (array_keys($GLOBALS['cacti_fixture_source_map'] ?? []) as $temporary) {
		if (is_file($temporary)) {
			unlink($temporary);
		}
	}
});

cacti_fixture_map_require($script, $swap);
