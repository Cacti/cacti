<?php
declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs lib/import.php against an in-memory database and packages signed here.
 * Run one case by name; it prints PASS or throws.
 */

namespace Cacti\Test\ImportRobustness;

use FakeMySQLPDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';
require_once $root . '/tests/Helpers/ReplicationCrcStub.php';
require_once $root . '/lib/graph_template_input.php';
require_once $root . '/lib/import.php';
require_once $root . '/lib/vdef.php';
require_once $root . '/lib/xml.php';

if (empty($GLOBALS['hash_type_codes'])) {
	[$GLOBALS['hash_type_codes'], $GLOBALS['cacti_version_codes'], $GLOBALS['hash_type_names']] = (static function () : array {
		require CACTI_PATH_INCLUDE . '/global_arrays.php';

		return [$hash_type_codes, $cacti_version_codes, $hash_type_names];
	})();
}

$GLOBALS['registered_cacti_names'] = ['path_cacti'];
$GLOBALS['preview_only']           = false;
$GLOBALS['ignorable_hashes']       = [];

// A warning is how most of these defects showed up
set_error_handler(static function (int $level, string $message, string $file, int $line) : bool {
	if ((error_reporting() & $level) === 0) {
		return false;
	}

	throw new RuntimeException("Unexpected warning: $message in " . basename($file) . ":$line");
});

function check(bool $ok, string $message) : void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

function database(array $tables, ?FakeMySQLPDO $conn = null) : FakeMySQLPDO {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$conn ??= new FakeMySQLPDO();

	foreach ($tables + ['settings' => 'name TEXT PRIMARY KEY, value TEXT'] as $table => $columns) {
		$conn->exec("CREATE TABLE $table ($columns)");
	}

	$database_sessions["$database_hostname:$database_port:$database_default"] = $conn;

	return $conn;
}

function template_tables(array $replace = []) : array {
	$tables = [];

	foreach (['graph_templates', 'graph_templates_item', 'graph_template_input', 'data_template', 'data_template_rrd', 'host_template',
		'data_input', 'data_input_fields', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv',
		'graph_templates_gprint', 'cdef', 'cdef_items', 'vdef', 'vdef_items', 'data_source_profiles'] as $table) {
		$tables[$table] = "id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT ''";
	}

	$tables['data_source_profiles_rra'] = 'id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT';

	return $replace + $tables;
}

function object_hash(string $type, string $digit) : string {
	return 'hash_' . \get_hash_version($type) . str_repeat($digit, 32);
}

function package(string $files, string $info = '<name>Demo</name>', int $size = 0, bool $newline = false) : string {
	static $key = null;

	$key ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
	$public = openssl_pkey_get_details($key)['key'];

	$build = static function (string $padding) use ($files, $info, $public, $newline) : string {
		return "<xml>\n<info>$info</info>\n<publickey>" . base64_encode($public) . "</publickey>\n<publickeyname>" . base64_encode('Test') . "</publickeyname>\n<pad>$padding</pad>\n$files\n   <signature></signature>\n</xml>" . ($newline ? "\n" : '');
	};

	// A 2048 bit signature is 344 characters of base64
	$xml = $build($size > 0 ? str_repeat('p', $size - strlen($build('')) - 344) : '');

	openssl_sign($xml, $signature, $key, OPENSSL_ALGO_SHA256);

	$file = (string) tempnam(sys_get_temp_dir(), 'import-robust-');
	file_put_contents($file, gzencode(str_replace('<signature></signature>', '<signature>' . base64_encode($signature) . '</signature>', $xml)));

	$GLOBALS['package_key'] = $key;

	return $file;
}

function package_file(string $name, string $bytes) : string {
	openssl_sign($bytes, $signature, $GLOBALS['package_key'], OPENSSL_ALGO_SHA256);

	return "<file><name>$name</name><data>" . base64_encode($bytes) . '</data><filesignature>' . base64_encode($signature) . '</filesignature></file>';
}

function preview(string $file) : mixed {
	try {
		return \import_package($file, 1, false, false, true, false, false);
	} finally {
		unlink($file);
	}
}

$cases = [];

$cases['package-shape'] = function () : void {
	database(template_tables());
	unlink(package('<files></files>'));

	$good = package_file('scripts/robust_empty.sh', '');

	$result = preview(package("<files>$good</files>"));
	check(is_array($result) && count($result[1]) === 1, 'A package with one empty script was refused');

	foreach ([
		'no files element'   => '',
		'empty files'        => '<files/>',
		'file without data'  => '<files><file><name>scripts/a</name><filesignature>eA==</filesignature></file></files>',
		'nested data'        => "<files>$good<file><name>scripts/a</name><data><x>1</x></data><filesignature>eA==</filesignature></file></files>",
		'nested signature'   => "<files>$good<file><name>scripts/a</name><data>eA==</data><filesignature><x>1</x></filesignature></file></files>",
		'empty signature'    => "<files>$good<file><name>scripts/a</name><data>eA==</data><filesignature/></file></files>",
		'empty name'         => "<files>$good<file><name/><data>eA==</data><filesignature>eA==</filesignature></file></files>",
	] as $label => $files) {
		check(preview(package($files)) === false, "A package with $label was not refused");
	}
};

$cases['package-details'] = function () : void {
	foreach (['<xml><info><name>Test</name></info><publickey/><publickeyname>!</publickeyname></xml>', '', 'not a package', '<xml><info>text</info></xml>', '<xml><info/><publickey/><publickeyname/></xml>'] as $bytes) {
		$file = (string) tempnam(sys_get_temp_dir(), 'import-robust-');
		file_put_contents($file, $bytes);

		try {
			$details = \import_package_get_details($file);
			if (str_contains($bytes, '>!</publickeyname>')) {
				check($details['public_key_name'] === '', 'Invalid key name did not yield an empty string');
			}

			check(($details['public_key'] ?? null) === '', 'A package without a usable key was given one');
			\import_get_package_info($file);
			check(\import_validate_signature($file) === false, 'A package without a key was trusted');
		} finally {
			unlink($file);
		}
	}
};

$cases['package-size'] = function () : void {
	database(template_tables());
	unlink(package('<files></files>'));
	$files = '<files>' . package_file('scripts/robust_size.sh', 'x') . '</files>';

	foreach ([8191, 8192, 8193, 16384] as $size) {
		$file = package($files, '<name>Demo</name>', $size);
		check(strlen((string) gzdecode((string) file_get_contents($file))) === $size, 'The test package has the wrong size');
		check(is_array(preview($file)), "A package of $size bytes was refused");
	}

	// A final newline at the read boundary leaves EOF unset until the next fgets().
	$file = package($files, '<name>Demo</name>', 8192, true);
	check(is_array(preview($file)), 'A package ending in a newline at the buffer boundary was refused');
};

$cases['object-shape'] = function () : void {
	database(template_tables());

	foreach (['graph_template', 'data_query', 'cdef', 'host_template'] as $type) {
		$hash = object_hash($type, 'a');

		foreach (["<$hash/>", "<$hash>text</$hash>"] as $body) {
			$xml = "<cacti>$body</cacti>";
			check(\import_xml_data($xml, false, 1) === false, "An empty $type was not refused");
		}
	}

	foreach (['', 'hello', '<cacti><hash_zz>1</hash_zz></cacti>'] as $xml) {
		check(\import_xml_data($xml, false, 1) === false, 'A file that is not a template was reported as imported');
	}
};

foreach (['cdef', 'vdef', 'data_template'] as $type) {
	$cases['rollback-' . $type] = function () use ($type) : void {
		$conn = database(template_tables([
			'cdef_items' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT, cdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT',
			'vdef_items' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT, vdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT',
			'data_template_rrd' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0',
			'data_template_data'   => 'id INTEGER PRIMARY KEY AUTOINCREMENT, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0, data_source_profile_id INTEGER, rrd_step INTEGER',
			'data_source_profiles' => "id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '', step INTEGER, heartbeat INTEGER, `default` TEXT DEFAULT ''",
		]));
		$GLOBALS['fields_cdef_edit']        = ['name' => []];
		$GLOBALS['struct_data_source']      = ['data_source_profile_id' => []];
		$GLOBALS['struct_data_source_item'] = [];
		$hash = object_hash($type, 'a');
		$ds   = $type === 'data_template' ? '<ds><data_source_profile_id>1</data_source_profile_id></ds><data/>' : '';
		$GLOBALS['preview_only'] = true;
		$xml = "<cacti><$hash><name>Demo</name>$ds</$hash></cacti>";
		$preview = \import_xml_data($xml, false, 1);
		check(($preview[$type][0]['title'] ?? '') === 'Demo', "Missing $type preview without items");
		check((int) $conn->query("SELECT COUNT(*) FROM $type")->fetchColumn() === 0, "Preview persisted a $type");
		$GLOBALS['preview_only'] = false;

		$xml  = "<cacti><$hash><name>Demo</name>$ds<items><item_000><sequence>1</sequence><type>4</type><value>CURRENT</value></item_000></items></$hash></cacti>";

		check(\import_xml_data($xml, false, 1) === false, "A broken $type was accepted");
		check((int) $conn->query("SELECT COUNT(*) FROM $type")->fetchColumn() === 0, "A broken $type left a parent record");
		check(!$conn->inTransaction(), "A broken $type left a transaction open");

		$child = object_hash($type . '_item', 'c');
		$xml   = str_replace('item_000', $child, $xml);
		$tables = $type === 'data_template' ? [$type, 'data_template_data', 'data_template_rrd'] : [$type, $type . '_items'];

		foreach ($tables as $table) {
			// Before PHP 8.4, PDO SQLite still reports an active transaction after
			// RAISE(ROLLBACK). Refuse the statement and let the importer roll it back.
			$action = $table === $type || PHP_VERSION_ID < 80400 ? 'ABORT' : 'ROLLBACK';
			$conn->exec("CREATE TRIGGER refuse BEFORE INSERT ON $table BEGIN SELECT RAISE($action, 'write refused'); END");
			check(\import_xml_data($xml, false, 1) === false, "A failed $table write was accepted");
			check(!$conn->inTransaction(), "Failed $table write left a transaction open");
			check((int) $conn->query("SELECT COUNT(*) FROM $type")->fetchColumn() === 0, "A failed $table write left a parent record");
			$conn->exec('DROP TRIGGER refuse');
		}

		if ($type === 'data_template') {
			$GLOBALS['preview_only'] = true;
			check(is_array(\import_xml_data($xml, false, 1)), 'Valid Data Template preview failed');
			check((int) $conn->query('SELECT COUNT(*) FROM data_template')->fetchColumn() === 0, 'Preview wrote a template');
			$GLOBALS['preview_only'] = false;
		} else {
			check(is_array(\import_xml_data($xml, false, 1)), "A valid $type retry failed");
			check((int) $conn->query("SELECT COUNT(*) FROM $type")->fetchColumn() === 1, "A valid $type retry did not commit");
		}
	};
}

$cases['transaction-owner'] = function () : void {
	$conn = database(template_tables(), new class extends FakeMySQLPDO {
		public function commit() : bool {
			return false;
		}
	});
	$GLOBALS['fields_cdef_edit'] = ['name' => []];
	$hash = object_hash('cdef', 'a');
	$xml = "<cacti><$hash><name>Demo</name><items/></$hash></cacti>";

	$conn->beginTransaction();
	$GLOBALS['preview_only'] = true;
	check(is_array(\import_xml_data($xml, false, 1)), 'A preview required a nested transaction');
	$GLOBALS['preview_only'] = false;
	check(\import_xml_data($xml, false, 1) === false, 'The importer ran inside an unmanaged transaction');
	check($conn->inTransaction(), 'The importer closed an unrelated transaction');
	$conn->rollBack();

	check(\import_xml_data($xml, false, 1) === false, 'The importer reported a failed commit as successful');
	check(!$conn->inTransaction(), 'The failed commit left a transaction open');
	check((int) $conn->query('SELECT COUNT(*) FROM cdef')->fetchColumn() === 0, 'The failed commit left an object');
};

$cases['nested-hash'] = function () : void {
	$conn                        = database(template_tables());
	$GLOBALS['fields_cdef_edit'] = ['name' => []];

	$hash = object_hash('cdef', 'a');
	$item = 'hash_14ffff' . str_repeat('b', 32);
	$xml  = "<cacti><$hash><name>Demo</name><items><$item><sequence>1</sequence><type>4</type><value>CURRENT</value></$item></items></$hash></cacti>";

	check(\import_xml_data($xml, false, 1) === false, 'A CDEF with an item of an unknown version was reported as imported');
	check((int) $conn->query('SELECT COUNT(*) FROM cdef')->fetchColumn() === 0, 'A refused file was partly imported');

	// An unversioned item key reaches the CDEF reader during preview.
	$GLOBALS['preview_only'] = true;
	$xml                     = str_replace($item, 'item_000', $xml);
	check(\import_xml_data($xml, false, 1) === false, 'A CDEF with an unversioned item was accepted in preview');
	$GLOBALS['preview_only'] = false;
};

$cases['data-query-shape'] = function () : void {
	$conn                                   = database(template_tables());
	$GLOBALS['fields_data_query_edit']      = ['name' => []];
	$GLOBALS['fields_data_query_item_edit'] = ['name' => []];

	$hash  = object_hash('data_query', 'a');
	$graph = object_hash('data_query_graph', 'b');
	$sv    = object_hash('data_query_sv_graph', 'c');

	foreach (['text', "<$graph/>", "<$graph><rrd>text</rrd></$graph>", "<$graph><rrd><item_000/></rrd></$graph>", "<$graph><rrd/><sv_graph><$sv/></sv_graph></$graph>"] as $graphs) {
		$xml = "<cacti><$hash><name>Demo</name><graphs>$graphs</graphs></$hash></cacti>";

		check(\import_xml_data($xml, false, 1) === false, "A damaged Data Query was not refused: $graphs");
		check((int) $conn->query('SELECT COUNT(*) FROM snmp_query')->fetchColumn() === 0, 'A damaged Data Query was partly imported');
	}

	check(\import_data_query_is_valid(['graphs' => [$graph => ['rrd' => '', 'sv_graph' => '', 'sv_data_source' => '']]]), 'A Data Query with empty lists was refused');
	check(\import_data_query_is_valid(['name' => 'Demo', 'graphs' => '']), 'A Data Query without graphs was refused');
};

$cases['device-template-lists'] = function () : void {
	$conn = database(template_tables([
		'host_template_graph'      => 'host_template_id INTEGER, graph_template_id INTEGER',
		'host_template_snmp_query' => 'host_template_id INTEGER, snmp_query_id INTEGER',
	]));
	$GLOBALS['fields_cdef_edit']          = ['name' => []];
	$GLOBALS['fields_host_template_edit'] = ['name' => []];

	$cdef   = object_hash('cdef', 'a');
	$device = object_hash('host_template', 'b');
	$file   = static fn (string $graphs, string $queries) : string => "<cacti><$cdef><name>Demo</name><items></items></$cdef>"
		. "<$device><name>Device</name><graph_templates>$graphs</graph_templates><data_queries>$queries</data_queries></$device></cacti>";
	$count = static fn (string $table) : int => (int) $conn->query("SELECT COUNT(*) FROM $table")->fetchColumn();
	$good  = object_hash('graph_template', 'c');

	foreach (['hash_00ffff' . str_repeat('d', 32), 'hash_damaged', '', '<item>text</item>'] as $bad) {
		foreach (["$good|$bad", $bad] as $list) {
			if ($list !== '') {
				foreach ([$file($list, ''), $file('', $list)] as $xml) {
					check(\import_xml_data($xml, false, 1) === false, "A Device Template with a damaged list was not refused: $list");
					check($count('cdef') === 0 && $count('host_template') === 0, "A Device Template with a damaged list was partly imported: $list");
				}
			}
		}
	}

	$xml = $file($good, object_hash('data_query', 'e'));
	check(is_array(\import_xml_data($xml, false, 1)), 'A Device Template with valid lists was refused');
	check($count('cdef') === 1 && $count('host_template') === 1, 'A Device Template with valid lists was not imported');

	$xml = $file('', '');
	check(is_array(\import_xml_data($xml, false, 1)), 'A Device Template with empty lists was refused');
};

$cases['hash-version'] = function () : void {
	check(\parse_xml_hash('hash_05ffff' . str_repeat('a', 32)) === false, 'An unknown template version was accepted');
	check(\parse_xml_hash(object_hash('cdef', 'a'))['hash'] === str_repeat('a', 32), 'A current hash was refused');
	check(\hash_to_friendly_name('hash_05ffff' . str_repeat('a', 32), true) === __('Unknown Field'), 'An unknown version was named');
};

$cases['legacy-reset'] = function () : void {
	database(template_tables(['cdef' => "id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT ''"]));
	$GLOBALS['fields_cdef_edit'] = ['name' => []];
	$GLOBALS['legacy_template']  = true;

	$hash = object_hash('cdef', 'a');
	$xml  = "<cacti><$hash><name>Current</name><items></items></$hash></cacti>";

	check(is_array(\import_xml_data($xml, false, 1)), 'The CDEF was not imported');
	check($GLOBALS['legacy_template'] === false, 'A current template was treated as a legacy one');
};

$cases['no-inputs'] = function () : void {
	check(\graph_template_input_xml_preflight(['name' => 'x', 'items' => '', 'inputs' => '']), 'An export without inputs was refused');
	check(!\graph_template_input_xml_preflight(['name' => 'x', 'items' => '', 'inputs' => 'text']), 'Text in place of inputs was accepted');

	database(template_tables([
		'graph_templates_graph' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, graph_template_id INTEGER, local_graph_id INTEGER DEFAULT 0',
	]));
	$GLOBALS['struct_graph']                     = [];
	$GLOBALS['struct_graph_item']                = [];
	$GLOBALS['fields_graph_template_input_edit'] = [];
	$GLOBALS['preview_only']                     = true;

	$hash  = str_repeat('a', 32);
	$cache = [];
	$xml   = ['name' => 'No Inputs', 'graph' => [], 'items' => '', 'inputs' => ''];

	check(is_array(\xml_to_graph_template($hash, $xml, $cache, CACTI_VERSION)), 'A Graph Template without inputs was refused');
};

$cases['input-string'] = function () : void {
	foreach (['/usr/bin/myscript', '/usr/bin/abcdefg', 'uptime', 'myscript'] as $plain) {
		check(!\import_is_base64_encoded($plain), "$plain was taken for base64");
	}

	// A control character is still decoded, so that the command check sees and refuses it
	foreach (['<path_cacti>/scripts/a.pl <host>', "perl a.pl\t<x>", 'uptime', 'Überwachung <x>', "run\0<x>"] as $text) {
		check(\import_is_base64_encoded(base64_encode($text)), 'An exported input string was not recognised');
	}

	$conn = database(template_tables([
		'data_input'        => "id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', input_string TEXT DEFAULT ''",
		'data_input_fields' => "id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', data_input_id INTEGER, name TEXT DEFAULT '', data_name TEXT DEFAULT '', input_output TEXT DEFAULT '', sequence INTEGER DEFAULT 0",
	]));
	// SQLite keeps an id of 0, so give every row one already
	$conn->exec("INSERT INTO data_input (id, hash) VALUES (5, '" . str_repeat('a', 32) . "')");
	$conn->exec("INSERT INTO data_input_fields (id, hash, data_input_id) VALUES (1, '" . str_repeat('b', 32) . "', 5), (2, '" . str_repeat('c', 32) . "', 5)");
	$GLOBALS['preview_only']                   = false;
	$GLOBALS['fields_data_input_edit']         = ['name' => [], 'input_string' => []];
	$GLOBALS['fields_data_input_field_edit']   = ['data_name' => [], 'input_output' => []];
	$GLOBALS['fields_data_input_field_edit_1'] = [];

	$cache = [];
	$xml   = ['name' => 'Method', 'input_string' => base64_encode('run <path_cacti> <beta> <alpha>'), 'fields' => [
		object_hash('data_input_field', 'b') => ['name' => 'A', 'data_name' => 'alpha', 'input_output' => 'in'],
		object_hash('data_input_field', 'c') => ['name' => 'B', 'data_name' => 'beta', 'input_output' => 'in'],
	]];

	check(is_array(\xml_to_data_input_method(str_repeat('a', 32), $xml, $cache)), 'The Data Input Method was not imported');

	$sequence = $conn->query('SELECT data_name, sequence FROM data_input_fields')->fetchAll(\PDO::FETCH_KEY_PAIR);
	check((int) $sequence['beta'] === 1 && (int) $sequence['alpha'] === 2, 'Input fields were not put in the order of the input string');
};

$cases['xml-path'] = function () : void {
	$conn = database(template_tables([
		'snmp_query' => "id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', xml_path TEXT DEFAULT ''",
	]));
	$GLOBALS['fields_data_query_edit'] = ['name' => [], 'xml_path' => []];
	$GLOBALS['preview_only']           = false;

	foreach (['a' => ['/outside/query.xml', ''], 'b' => ['<path_cacti>/resource/../../query.xml', ''], 'c' => ['<path_cacti>/resource/not_installed_yet.xml', '<path_cacti>/resource/not_installed_yet.xml']] as $digit => [$path, $saved]) {
		$cache = [];
		$files = [];
		$xml   = ['name' => 'Query', 'xml_path' => $path, 'graphs' => ''];

		check(is_array(\xml_to_data_query(str_repeat($digit, 32), $xml, $cache, $files)), 'The Data Query was not imported');
		check(array_values($files) === ['missing'], 'The missing file was not reported');

		$stored = $conn->query("SELECT xml_path FROM snmp_query WHERE hash = '" . str_repeat($digit, 32) . "'")->fetchColumn();
		check($stored === $saved, "Unexpected stored path for $path: " . var_export($stored, true));
	}

	// Give the reader a disposable root so a real symlink can be tested without writing to the checkout.
	$dir = sys_get_temp_dir() . '/cacti-query-' . bin2hex(random_bytes(8));
	mkdir($dir . '/base', 0700, true);
	touch($dir . '/query.xml');

	try {
		symlink($dir . '/query.xml', $dir . '/base/link.xml');
		define(__NAMESPACE__ . '\\CACTI_PATH_BASE', $dir . '/base');
		require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
		\cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/import.php', 'xml_to_data_query', __NAMESPACE__);

		$cache = [];
		$files = [];
		$xml   = ['name' => 'Linked query', 'xml_path' => '<path_cacti>/link.xml', 'graphs' => ''];
		check(is_array(xml_to_data_query(str_repeat('d', 32), $xml, $cache, $files)), 'The linked Data Query was not imported');
		check(array_values($files) === ['missing'], 'The linked file outside the base was reported as available');
		check($conn->query("SELECT xml_path FROM snmp_query WHERE name = 'Linked query'")->fetchColumn() === '', 'An outside link was saved');
	} finally {
		if (is_link($dir . '/base/link.xml')) {
			unlink($dir . '/base/link.xml');
		}

		unlink($dir . '/query.xml');
		rmdir($dir . '/base');
		rmdir($dir);
	}
};

$cases['cdef-inherit'] = function () : void {
	$conn = database(template_tables([
		'cdef_items' => "id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', cdef_id INTEGER, sequence INTEGER DEFAULT 0, type INTEGER DEFAULT 0, value TEXT DEFAULT ''",
	]));
	$conn->exec("INSERT INTO cdef (id, hash, name) VALUES (7, '" . str_repeat('d', 32) . "', 'Inner')");
	$GLOBALS['fields_cdef_edit'] = ['name' => []];
	$GLOBALS['preview_only']     = false;

	$import = static function (string $inner, array $cache = []) : string {
		$xml   = ['name' => 'Outer', 'items' => [object_hash('cdef_item', 'e') => ['sequence' => '1', 'type' => '5', 'value' => object_hash('cdef', $inner)]]];

		check(is_array(\xml_to_cdef(str_repeat('c', 32), $xml, $cache)), 'The CDEF was not imported');

		return $GLOBALS['import_debug_info']['type'];
	};

	check($import('d') === 'new', 'A new CDEF was not reported as new');
	check((string) $conn->query('SELECT value FROM cdef_items')->fetchColumn() === '7', 'The inherited CDEF was not linked');
	check($import('f') === 'damaged' && $GLOBALS['import_debug_info']['result'] === 'fail', 'An unknown inherited CDEF was not reported');
	check((string) $conn->query('SELECT value FROM cdef_items')->fetchColumn() === '7', 'An unknown inherited CDEF replaced the stored one');

	$GLOBALS['preview_only'] = true;
	check($import('f', ['cdef' => [str_repeat('f', 32) => 0]]) !== 'damaged', 'A CDEF previewed earlier in this file has no ID yet');
	check($GLOBALS['import_debug_info']['result'] === 'preview', 'An inherited CDEF preview was not successful');
	$GLOBALS['preview_only'] = false;
};

$cases['cdef-damaged-file'] = function () : void {
	$outer   = object_hash('cdef', 'c');
	$item    = object_hash('cdef_item', 'e');
	$missing = object_hash('cdef', 'f');

	foreach (['preview' => true, 'import' => false] as $mode => $preview) {
		$conn = database(template_tables([
			'cdef_items' => "id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', cdef_id INTEGER, sequence INTEGER DEFAULT 0, type INTEGER DEFAULT 0, value TEXT DEFAULT ''",
		]));
		$GLOBALS['fields_cdef_edit'] = ['name' => []];
		$GLOBALS['preview_only']     = $preview;
		$GLOBALS['import_messages']  = [];

		// the inherited CDEF is in neither the file nor the database
		$xml = "<cacti><$outer><name>Outer</name><items><$item><sequence>1</sequence><type>5</type><value>$missing</value></$item></items></$outer></cacti>";

		check(\import_xml_data($xml, false, 1) === false, "The $mode accepted a CDEF whose inherited CDEF is missing");
		check(in_array(46, $GLOBALS['import_messages'], true), "The $mode did not say why it refused the file");
		check((int) $conn->query('SELECT COUNT(*) FROM cdef')->fetchColumn() === 0, "The $mode left the damaged CDEF behind");
	}

	$GLOBALS['preview_only'] = false;
};

$cases['object-save-failed'] = function () : void {
	// a Graph Template whose row cannot be saved is neither damaged nor an XML parse error
	$hash = object_hash('graph_template', 'a');
	database(template_tables([
		'graph_templates'       => "id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '' CHECK (name = 'never')",
		'graph_templates_graph' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, graph_template_id INTEGER, local_graph_id INTEGER DEFAULT 0',
	]));
	$GLOBALS['struct_graph']                     = [];
	$GLOBALS['struct_graph_item']                = [];
	$GLOBALS['fields_graph_template_input_edit'] = [];
	$GLOBALS['preview_only']                     = false;
	$GLOBALS['import_messages']                  = [];

	$xml = "<cacti><$hash><name>Demo</name><graph></graph><items></items><inputs></inputs></$hash></cacti>";

	check(\import_xml_data($xml, false, 1) === false, 'An object that could not be saved was accepted');
	check(in_array(47, $GLOBALS['import_messages'], true), 'The import did not say that the object could not be saved: ' . json_encode($GLOBALS['import_messages']));
	check(!in_array(7, $GLOBALS['import_messages'], true), 'The import called a save failure an XML parse error');
};

$cases['default-profile'] = function () : void {
	$conn = database(template_tables([
		'data_source_profiles'                => "id INTEGER PRIMARY KEY, hash TEXT DEFAULT '', name TEXT DEFAULT '', step INTEGER, heartbeat INTEGER, `default` TEXT DEFAULT ''",
		'data_template_data'                  => 'id INTEGER PRIMARY KEY AUTOINCREMENT, data_template_id INTEGER, local_data_id INTEGER DEFAULT 0, data_source_profile_id INTEGER, rrd_step INTEGER',
		'data_input_fields'                   => 'id INTEGER PRIMARY KEY, hash TEXT, type_code TEXT',
		'data_input_data'                     => 'data_template_data_id INTEGER, data_input_field_id INTEGER, data_template_id INTEGER, local_data_id INTEGER, host_id INTEGER, t_value TEXT, value TEXT, PRIMARY KEY (data_template_data_id, data_input_field_id)',
		'poller_data_template_field_mappings' => 'data_template_id INTEGER PRIMARY KEY, data_name TEXT, data_source_names TEXT, last_updated TEXT',
	]));
	$conn->exec("INSERT INTO data_source_profiles VALUES (3, 'x', 'Other', 300, 600, ''), (4, 'y', 'Default', 60, 120, 'on')");
	$GLOBALS['struct_data_source']      = ['data_source_profile_id' => []];
	$GLOBALS['struct_data_source_item'] = [];
	$GLOBALS['preview_only']            = true;
	$GLOBALS['import_debug_info']       = [];

	$cache = [];
	$xml   = ['name' => 'Data', 'ds' => ['data_source_profile_id' => 'x'], 'items' => '', 'data' => ''];
	check(is_array(\xml_to_data_template(str_repeat('a', 32), $xml, $cache, false, 0)), 'The Data Template was not previewed');

	$xml['ds']['data_source_profile_id'] = ['unexpected' => 'nested'];

	// A malformed field must not prevent a later valid input from being stored.
	$conn->exec("INSERT INTO data_input_fields VALUES (8, '" . str_repeat('b', 32) . "', 'custom')");
	$cache['data_input_field'][str_repeat('b', 32)] = 8;
	$xml['data']                                    = [
		['data_input_field_id' => []],
		['data_input_field_id' => 'invalid'],
		['data_input_field_id' => object_hash('data_input_field', 'b'), 'value' => 'saved']
	];
	$GLOBALS['preview_only'] = false;

	try {
		\xml_to_data_template(str_repeat('a', 32), $xml, $cache, false, 0);
	} catch (\PDOException $e) {
		// The final collector mapping query needs the full MySQL schema and ordered GROUP_CONCAT.
		if (!str_contains($e->getMessage(), 'dtr.data_template_id') && !str_contains($e->getMessage(), 'near "ORDER"')) {
			throw $e;
		}
	}

	check(array_values($GLOBALS['import_template_profiles']) === [''], 'Nested profile was used as a hash');
	$row = $conn->query('SELECT data_source_profile_id, rrd_step FROM data_template_data')->fetch(\PDO::FETCH_NUM);
	check(is_array($row) && (int) $row[0] === 4 && (int) $row[1] === 60, 'The default profile was not stored: ' . json_encode($row));
	check($conn->query('SELECT data_input_field_id, value FROM data_input_data')->fetchAll(\PDO::FETCH_KEY_PAIR) === [8 => 'saved'], 'Unexpected Data Template inputs were saved');
};

$cases['new-profile'] = function () : void {
	$conn = database([
		'data_template_data'      => 'id INTEGER PRIMARY KEY, data_source_profile_id INTEGER, rrd_step INTEGER',
		// Not a key: SQLite would keep the id of 0 a new row is saved with, and here the row number stands in for it
		'data_source_profiles'    => "id INTEGER, hash TEXT, name TEXT DEFAULT '', step INTEGER",
		'data_source_profiles_cf' => 'data_source_profile_id INTEGER, consolidation_function_id INTEGER',
	]);
	$conn->exec('INSERT INTO data_template_data VALUES (1, 9, 300), (2, 9, 300), (3, 9, 300)');

	$hash = str_repeat('a', 32);

	$GLOBALS['fields_profile_edit']     = ['name' => [], 'step' => []];
	$GLOBALS['fields_profile_rra_edit'] = [];
	$GLOBALS['preview_only']            = false;

	// The first two Data Templates of the file use this profile and the third another one
	$GLOBALS['import_template_id']       = 2;
	$GLOBALS['import_template_profiles'] = [1 => object_hash('data_source_profile', 'a'), 2 => object_hash('data_source_profile', 'a'), 3 => object_hash('data_source_profile', 'b')];

	$cache = [];
	$xml   = ['name' => 'Fast', 'step' => '60', 'cf_items' => '1', 'items' => ''];
	\xml_to_data_source_profile($hash, $xml, $cache, true, 0);

	$new  = (int) $conn->query("SELECT rowid FROM data_source_profiles WHERE name = 'Fast (imported)'")->fetchColumn();
	$rows = $conn->query('SELECT data_source_profile_id, rrd_step FROM data_template_data ORDER BY id')->fetchAll(\PDO::FETCH_NUM);

	check(array_map(static fn (array $row) : array => array_map('intval', $row), $rows) === [[$new, 60], [$new, 60], [9, 300]], 'The new profile was not given to the Data Templates that use it: ' . json_encode($rows));
};

$cases['friendly-names'] = function () : void {
	database(template_tables());

	foreach (['data_query_graph', 'round_robin_archive', 'data_query_sv_graph'] as $type) {
		check(str_starts_with(\hash_to_friendly_name(object_hash($type, 'a'), true), '(<em>'), "$type has no name");
	}

	check(!str_contains(\hash_to_friendly_name(object_hash('cdef_item', 'a'), true), '&lt;em&gt;'), 'The type name was encoded twice');
};

$cases['ignorable'] = function () : void {
	database(template_tables());
	$ignored = object_hash('data_input_field', 'a');
	$met     = object_hash('data_input_field', 'b');
	$unmet   = object_hash('data_input_field', 'c');

	$GLOBALS['ignorable_hashes'] = [];
	$xml                         = ['fields' => ['invalid' => ['type_code' => 'snmp_port'], $ignored => ['type_code' => 'snmp_port']]];
	check(\xml_detect_ignorable_hash_cache('3eb92bb845b9660a7445cf9740726522', $xml), 'The legacy port field was not found');
	check($GLOBALS['ignorable_hashes'] === [$ignored => str_repeat('a', 32)], 'An invalid field entered the ignored hash cache');

	$show = static function (array $dependencies) : string {
		ob_start();
		\import_display_results(['data_template' => [['type' => 'new', 'title' => 'T', 'result' => 'success', 'dep' => $dependencies]]], [], true);

		return (string) ob_get_clean();
	};

	check(!str_contains($show([$ignored => 'unmet']), 'unmetDependency'), 'An ignored dependency was reported as unmet');

	$text = $show([$unmet => 'unmet', $ignored => 'unmet', $met => 'met']);
	check(substr_count($text, 'unmetDependency') === 1 && substr_count($text, 'foundDependency') === 1, 'An ignored dependency took the status of the one before it');
};

$cases['order'] = function () : void {
	$order = array_keys(\import_hash_type_order($GLOBALS['hash_type_codes']));

	check(array_search('vdef', $order, true) < array_search('graph_template', $order, true), 'VDEFs are imported after the Graph Templates that use them');
	check(count($order) === count($GLOBALS['hash_type_codes']), 'A type was lost from the import order');
};

$case = $argv[1] ?? 'all';

if (!isset($cases[$case]) && $case !== 'all') {
	throw new RuntimeException('Unknown case ' . $case);
}

foreach ($cases as $name => $run) {
	if ($case === 'all' || $case === $name) {
		// A previewed package leaves this on for the next case
		$GLOBALS['preview_only'] = false;

		$run();
		print "PASS: $name\n";
	}
}
