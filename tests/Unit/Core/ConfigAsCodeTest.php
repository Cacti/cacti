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
 * JSON config-as-code on top of the template exporter and importer.
 *
 * The round-trip tests run the real get_item_xml() and import_xml_data()
 * against the sqlite copy of the template tables that the template exchange
 * tests use, so they pin what an export, edit and re-import actually does.
 */

require_once __DIR__ . '/Templates/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 3) . '/lib/export.php';
require_once dirname(__DIR__, 3) . '/lib/import.php';
require_once dirname(__DIR__, 3) . '/lib/xml.php';
require_once dirname(__DIR__, 3) . '/lib/utility.php';
require_once dirname(__DIR__, 3) . '/lib/config_as_code.php';

/**
 * Creates the tables get_item_xml() and import_xml_data() use for CDEFs and
 * data input methods.
 * Run after template_exchange_wire(), which loads the form arrays.
 */
function config_as_code_test_seed(PDO $conn) : void {
	global $fields_cdef_edit, $fields_data_query_edit, $fields_data_query_item_edit;
	global $fields_grprint_presets_edit, $fields_host_template_edit, $fields_profile_edit;
	global $fields_data_input_edit, $fields_data_input_field_edit, $fields_data_input_field_edit_1;

	// every table that import_xml_data() unions into its hash cache
	foreach (['graph_templates', 'graph_templates_item', 'graph_template_input', 'data_template',
		'data_template_rrd', 'snmp_query_graph_sv',
		'snmp_query_graph_rrd_sv', 'vdef', 'vdef_items'] as $table) {
		$conn->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, hash TEXT, name TEXT)");
	}

	$conn->exec('CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY, data_source_profile_id INTEGER, name TEXT, steps INTEGER)');
	$conn->exec('CREATE TABLE cdef_items (id INTEGER PRIMARY KEY, hash TEXT, cdef_id INTEGER, sequence INTEGER, type INTEGER, value TEXT)');

	template_exchange_table($conn, 'cdef', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_cdef_edit);
	template_exchange_table($conn, 'data_input', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_data_input_edit);
	template_exchange_table($conn, 'data_input_fields', ['id INTEGER PRIMARY KEY', 'hash TEXT', 'data_input_id INTEGER', 'name TEXT', 'sequence INTEGER NOT NULL DEFAULT 0'],
		$fields_data_input_field_edit + $fields_data_input_field_edit_1);
	template_exchange_table($conn, 'snmp_query', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_data_query_edit);
	template_exchange_table($conn, 'snmp_query_graph', ['id INTEGER PRIMARY KEY', 'hash TEXT', 'snmp_query_id INTEGER'], $fields_data_query_item_edit);
	template_exchange_table($conn, 'graph_templates_gprint', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_grprint_presets_edit);
	template_exchange_table($conn, 'host_template', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_host_template_edit);
	template_exchange_table($conn, 'data_source_profiles', ['id INTEGER PRIMARY KEY', 'hash TEXT'], $fields_profile_edit);
}

/**
 * Two CDEFs where 'Total Bits' inherits 'Bits & Bytes'.  An inherited CDEF
 * is written as the hash of the CDEF it names, so an import has to resolve it.
 */
function config_as_code_test_cdefs(PDO $conn) : void {
	$conn->exec("INSERT INTO cdef (id, hash, name) VALUES (1, 'ffffffffffffffffffffffffffffffff', 'Bits & Bytes')");
	$conn->exec("INSERT INTO cdef (id, hash, name) VALUES (2, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'Total Bits')");
	$conn->exec("INSERT INTO cdef_items (id, hash, cdef_id, sequence, type, value) VALUES
		(11, 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 1, 1, 4, 'CURRENT_DATA_SOURCE'),
		(12, 'dddddddddddddddddddddddddddddddd', 1, 2, 6, '8'),
		(13, 'cccccccccccccccccccccccccccccccc', 1, 3, 2, '3'),
		(21, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 2, 1, 5, '1'),
		(22, '99999999999999999999999999999999', 2, 2, 6, '2'),
		(23, '88888888888888888888888888888888', 2, 3, 2, '3')");
}

/**
 * A script data input method with two inputs and one output.  The import
 * renumbers the inputs from their order in input_string.
 */
function config_as_code_test_data_input(PDO $conn) : void {
	$conn->exec("INSERT INTO data_input (id, hash, name, type_id, input_string)
		VALUES (5, '77777777777777777777777777777777', 'Ping & Loss', 1, '<path_cacti>/scripts/ping.php <host> <count>')");
	$conn->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, update_rra, sequence, type_code, regexp_match, allow_nulls) VALUES
		(51, '66666666666666666666666666666666', 5, 'Hostname', 'host', 'in', '', 1, 'hostname', '', ''),
		(52, '55555555555555555555555555555555', 5, 'Count', 'count', 'in', '', 2, '', '^[0-9]+$', 'on'),
		(53, '44444444444444444444444444444444', 5, 'Loss', 'loss', 'out', 'on', 0, '', '', '')");
}

/**
 * @return array<int,array<string,mixed>> The data input method rows without their ids
 */
function config_as_code_test_dump_data_input(PDO $conn) : array {
	return $conn->query('SELECT d.hash, d.name, d.type_id, d.input_string, f.hash AS field_hash, f.name AS field_name,
			f.data_name, f.input_output, f.update_rra, f.sequence, f.type_code, f.regexp_match, f.allow_nulls
		FROM data_input d
		JOIN data_input_fields f ON f.data_input_id = d.id
		ORDER BY d.hash, f.hash')->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @return int The id of the CDEF with $hash
 */
function config_as_code_test_cdef_id(PDO $conn, string $hash) : int {
	$stmt = $conn->prepare('SELECT id FROM cdef WHERE hash = ?');
	$stmt->execute([$hash]);

	return (int) $stmt->fetchColumn();
}

/**
 * @return array<int,array<string,mixed>> The CDEF rows keyed by nothing but their content
 */
function config_as_code_test_dump(PDO $conn) : array {
	return $conn->query('SELECT c.hash, c.name, i.hash AS item_hash, i.sequence, i.type,
			CASE WHEN i.type = 5 THEN (SELECT p.hash FROM cdef p WHERE p.id = i.value) ELSE i.value END AS value
		FROM cdef c
		JOIN cdef_items i ON i.cdef_id = c.id
		ORDER BY c.hash, i.sequence')->fetchAll(PDO::FETCH_ASSOC);
}

beforeEach(function () {
	$this->conn    = new TemplateExchangePDO();
	$this->globals = template_exchange_wire($this->conn, ['preview_only', 'import_messages', 'import_debug_info', 'ignorable_hashes', 'export_errors']);

	config_as_code_test_seed($this->conn);

	$GLOBALS['preview_only']      = false;
	$GLOBALS['import_messages']   = [];
	$GLOBALS['import_debug_info'] = [];
	$GLOBALS['export_errors']     = 0;

	config_as_code_test_cdefs($this->conn);
});

afterEach(function () {
	template_exchange_restore($this->globals);
});

test('nested keys are sorted so key order in the source does not change the output', function () {
	$a = ['hash_050101abc' => ['z_field' => 'last', 'a_field' => 'first', 'nested' => ['b' => '2', 'a' => '1']]];
	$b = ['hash_050101abc' => ['nested' => ['a' => '1', 'b' => '2'], 'a_field' => 'first', 'z_field' => 'last']];

	expect(config_as_code_encode($a))->toBe(config_as_code_encode($b))
		->and(config_as_code_decode(config_as_code_encode($a)))->toBe(config_as_code_decode(config_as_code_encode($b)));
});

test('the top-level objects keep the export order the importer depends on', function () {
	$data = ['hash_05b' => ['name' => 'first'], 'hash_05a' => ['name' => 'second']];

	expect(array_keys(config_as_code_decode(config_as_code_encode($data))))->toBe(['hash_05b', 'hash_05a']);
});

test('an export holds the same objects as the XML export it was made from', function () {
	$xml  = get_item_xml('cdef', 1, true);
	$json = config_as_code_export_template('cdef', 1, true);

	expect($GLOBALS['export_errors'])->toBe(0)
		->and(json_decode($json, true, 512, JSON_THROW_ON_ERROR))->toBe(config_as_code_xml_to_array($xml))
		->and(config_as_code_xml_to_array(config_as_code_array_to_xml(config_as_code_decode($json))))->toBe(config_as_code_xml_to_array($xml))
		->and($json)->toContain('"name": "Bits & Bytes"')
		->and($json)->toContain('"value": "CURRENT_DATA_SOURCE"');
});

test('a dry-run import previews the object and writes nothing', function () {
	$json = config_as_code_export_template('cdef', 1, true);

	$this->conn->exec('DELETE FROM cdef_items');
	$this->conn->exec('DELETE FROM cdef');

	$result = config_as_code_import($json);

	expect($result['ok'])->toBeTrue()
		->and($result['dry_run'])->toBeTrue()
		->and($result['info']['cdef'][0])->toMatchArray(['title' => 'Bits & Bytes', 'type' => 'new', 'result' => 'preview'])
		->and((int) $this->conn->query('SELECT COUNT(*) FROM cdef')->fetchColumn())->toBe(0)
		->and($GLOBALS['preview_only'])->toBeFalse();
});

test('exporting, deleting and applying the imports restores the same CDEFs', function () {
	$before = config_as_code_test_dump($this->conn);
	$bits   = config_as_code_export_template('cdef', 1, true);
	$total  = config_as_code_export_template('cdef', 2, true);

	$this->conn->exec('DELETE FROM cdef_items');
	$this->conn->exec('DELETE FROM cdef');

	// the inherited CDEF first, as a full XML export would order them
	$first  = config_as_code_import($bits, false);
	$second = config_as_code_import($total, false);

	expect($first['ok'])->toBeTrue()
		->and($second['ok'])->toBeTrue()
		->and($second['dry_run'])->toBeFalse()
		->and(config_as_code_test_dump($this->conn))->toBe($before)
		->and(config_as_code_export_template('cdef', config_as_code_test_cdef_id($this->conn, 'ffffffffffffffffffffffffffffffff'), true))->toBe($bits)
		->and(config_as_code_export_template('cdef', config_as_code_test_cdef_id($this->conn, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'), true))->toBe($total);
});

test('exporting, deleting and applying the import restores the same data input method', function () {
	config_as_code_test_data_input($this->conn);

	$before = config_as_code_test_dump_data_input($this->conn);
	$json   = config_as_code_export_template('data_input_method', 5, true);

	$this->conn->exec('DELETE FROM data_input_fields');
	$this->conn->exec('DELETE FROM data_input');

	$result = config_as_code_import($json, false);
	$id     = (int) $this->conn->query("SELECT id FROM data_input WHERE hash = '77777777777777777777777777777777'")->fetchColumn();

	expect($GLOBALS['export_errors'])->toBe(0)
		->and($json)->toContain('"name": "Ping & Loss"')
		->and($result['ok'])->toBeTrue()
		->and($result['info']['data_input_method'][0])->toMatchArray(['title' => 'Ping & Loss', 'type' => 'new', 'result' => 'success'])
		->and(config_as_code_test_dump_data_input($this->conn))->toBe($before)
		->and(config_as_code_export_template('data_input_method', $id, true))->toBe($json);
});

test('an edited export shows up in the diff and is applied by the import', function () {
	$json   = config_as_code_export_template('cdef', 2, true);
	$edited = str_replace('"name": "Total Bits"', '"name": "Total Bits (edited)"', $json);
	$diff   = config_as_code_diff($json, $edited);

	expect(config_as_code_diff($json, $json))->toBe('')
		->and($diff)->toContain('-        "name": "Total Bits"')
		->and($diff)->toContain('+        "name": "Total Bits (edited)"');

	expect(config_as_code_import($edited, false)['ok'])->toBeTrue()
		->and($this->conn->query("SELECT name FROM cdef WHERE hash = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'")->fetchColumn())->toBe('Total Bits (edited)');
});

test('invalid input is rejected', function (callable $call, string $message) {
	expect($call)->toThrow(InvalidArgumentException::class, $message);
})->with([
	'empty xml'      => [fn () => config_as_code_xml_to_array(''), 'empty'],
	'empty json'     => [fn () => config_as_code_decode('   '), 'empty'],
	'broken json'    => [fn () => config_as_code_decode('{bad'), 'Invalid JSON'],
	'scalar json'    => [fn () => config_as_code_decode('"scalar"'), 'non-empty'],
	'bad element'    => [fn () => config_as_code_array_to_xml(['bad tag' => '1']), 'Invalid XML'],
	'unknown format' => [fn () => config_as_code_check_format('yaml'), "Unsupported config-as-code format 'yaml'"],
]);

test('cli/config_as_code.php prints its usage for --help', function () {
	$cli = dirname(__DIR__, 3) . '/cli/config_as_code.php';
	$out = [];
	$rc  = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --help', $out, $rc);

	expect($rc)->toBe(0)
		->and(implode("\n", $out))->toContain('usage: config_as_code.php')
		->and(implode("\n", $out))->toContain('--format=json');
});

test('cli/config_as_code.php answers every spelling of version and help', function (string $flag, string $expected) {
	$cli = dirname(__DIR__, 3) . '/cli/config_as_code.php';

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' ' . $flag, $out, $rc);

	expect($rc)->toBe(0)
		->and($out[0])->toStartWith($expected);
})->with([
	['--version', 'Cacti Config as Code Utility, Version '], ['-v', 'Cacti Config as Code Utility, Version '], ['-V', 'Cacti Config as Code Utility, Version '],
	['--help', 'usage: config_as_code.php'], ['-h', 'usage: config_as_code.php'], ['-H', 'usage: config_as_code.php'],
]);

test('cli/config_as_code.php refuses any format but json', function (string $format) {
	$cli = dirname(__DIR__, 3) . '/cli/config_as_code.php';
	$out = [];
	$rc  = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --action=export --id=1 --format=' . escapeshellarg($format) . ' 2>&1', $out, $rc);

	expect($rc)->toBe(1)
		->and(implode("\n", $out))->toContain("ERROR: Unsupported config-as-code format '$format'; only json is supported.");
})->with(['yaml', 'xml']);

test('cli/config_as_code.php refuses an option given more than once', function (string $args, string $option) {
	$cli = dirname(__DIR__, 3) . '/cli/config_as_code.php';
	$out = [];
	$rc  = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' ' . $args . ' 2>&1', $out, $rc);

	expect($rc)->toBe(1)
		->and(implode("\n", $out))->toContain("ERROR: Option --$option was given more than once.");
})->with([
	'value option' => ['--action=export --id=1 --id=2', 'id'],
	'format'       => ['--action=export --id=1 --format=json --format=json', 'format'],
	'flag'         => ['--action=import --file=x.json --apply --apply', 'apply'],
]);

test('cli/config_as_code.php names development, beta and release versions as Cacti does', function (string $stored, string $shown) {
	$root = sys_get_temp_dir() . '/cacti-version-' . bin2hex(random_bytes(6));
	mkdir($root . '/cli', 0700, true);
	mkdir($root . '/include');

	try {
		copy(dirname(__DIR__, 3) . '/cli/config_as_code.php', $root . '/cli/config_as_code.php');
		file_put_contents($root . '/include/cacti_version', $stored . "\n");
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/cli/config_as_code.php') . ' --version', $output, $status);
	} finally {
		array_map(unlink(...), glob($root . '/*/*') ?: []);
		rmdir($root . '/cli');
		rmdir($root . '/include');
		rmdir($root);
	}

	expect($status)->toBe(0)
		->and($output)->toBe(['Cacti Config as Code Utility, Version ' . $shown]);
})->with([['1.3.0.-1', '1.3.0 - Dev'], ['1.3.0.2', '1.3.0 - Beta 2'], ['1.3.0', '1.3.0']]);

/**
 * Run cli/config_as_code.php through tests/fixtures/Core/ConfigAsCodeCli.php, which needs no database.
 * The fixture gives the script a canned exporter and importer; the options, output and exit status are the script's own.
 *
 * @return array{0: int, 1: string, 2: string} exit status, output and error output
 */
function config_as_code_cli_fixture(string ...$words) : array {
	// The request coverage run keeps Xdebug on, so the script's lines are credited to cli/config_as_code.php.
	$xdebug  = getenv('CACTI_PR_RAW_COVERAGE') === false || getenv('CACTI_PR_RAW_COVERAGE') === '' ? ['-d', 'xdebug.mode=off'] : [];
	$process = proc_open([PHP_BINARY, ...$xdebug, dirname(__DIR__, 2) . '/fixtures/Core/ConfigAsCodeCli.php', ...$words], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$error   = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return [proc_close($process), $output, $error];
}

test('cli/config_as_code.php exports the template that it is asked for', function (array $words, string $deps, string $name) {
	[$status, $output, $error] = config_as_code_cli_fixture('--action=export', ...$words);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and(json_decode($output, true, 512, JSON_THROW_ON_ERROR))->toBe(['hash_0001' => ['deps' => $deps, 'name' => $name]]);
})->with([
	'a graph template with its dependencies' => [['--id=3'], 'yes', 'graph_template 3'],
	'another type'                           => [['--id=4', '--type=cdef'], 'yes', 'cdef 4'],
	'without dependencies'                   => [['--id=5', '--no-deps'], 'no', 'graph_template 5'],
	'a padded, capitalised format'           => [['--id=6', '--format= JSON'], 'yes', 'graph_template 6'],
]);

test('cli/config_as_code.php reports what it cannot export or read', function (array $words, string $message) {
	[$status, $output, $error] = config_as_code_cli_fixture(...$words);

	expect($status)->toBe(1)
		->and($output)->toBe('')
		->and($error)->toBe("ERROR: $message\n");
})->with([
	'no id to export'       => [['--action=export'], '--id must be a positive integer for export.'],
	'an id that is no id'   => [['--action=export', '--id=abc'], '--id must be a positive integer for export.'],
	'nothing exported'      => [['--action=export', '--id=3', '--type=nothing'], 'No XML exported for nothing #3.'],
	'no id to diff'         => [['--action=diff', '--file=' . __FILE__], '--id must be a positive integer for diff.'],
	'no file'               => [['--action=import'], '--file must point to an existing JSON file.'],
	'a file that is absent' => [['--action=import', '--file=/nonexistent/config.json'], '--file must point to an existing JSON file.'],
	'an unknown action'     => [['--action=restore', '--file=' . __FILE__], "Unknown action 'restore'."],
]);

test('cli/config_as_code.php diffs the file against the current export and imports it', function () {
	$file = tempnam(sys_get_temp_dir(), 'config-as-code-');

	try {
		file_put_contents($file, '{"hash_0001": {"name": "edited"}}');

		[$status, $output, $error] = config_as_code_cli_fixture('--action=diff', '--id=3', '--file=' . $file);

		expect($error)->toBe('')
			->and($status)->toBe(0)
			->and($output)->toContain('-        "name": "graph_template 3"')
			->and($output)->toContain('+        "name": "edited"');

		[$status, $output, $error] = config_as_code_cli_fixture('--action=import', '--file=' . $file);
		$preview                   = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($error)->toBe('')
			->and($status)->toBe(0)
			->and($preview['ok'])->toBeTrue()
			->and($preview['dry_run'])->toBeTrue()
			->and($preview['info']['cdef'])->toBe(['dry_run' => true, 'profile' => 1, 'bytes' => true]);

		[$status, $output] = config_as_code_cli_fixture('--action=import', '--file=' . $file, '--apply', '--profile-id=2');
		$applied           = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($status)->toBe(0)
			->and($applied['dry_run'])->toBeFalse()
			->and($applied['info']['cdef'])->toBe(['dry_run' => false, 'profile' => 2, 'bytes' => true]);

		// the option that names the default
		[, $output] = config_as_code_cli_fixture('--action=import', '--file=' . $file, '--dry-run');

		expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['dry_run'])->toBeTrue();

		file_put_contents($file, '{"hash_0001": {"name": "refused"}}');

		[$status, $output] = config_as_code_cli_fixture('--action=import', '--file=' . $file);

		expect($status)->toBe(1)
			->and(json_decode($output, true, 512, JSON_THROW_ON_ERROR))->toMatchArray(['ok' => false, 'info' => []]);
	} finally {
		unlink($file);
	}
});

test('cli/config_as_code.php answers version and help, and refuses a bad option, as the script does', function (array $words, int $status, string $out, string $err) {
	[$code, $output, $error] = config_as_code_cli_fixture(...$words);

	expect($code)->toBe($status)
		->and(str_starts_with($output, $out))->toBeTrue()
		->and(str_starts_with($error, $err))->toBeTrue();
})->with([
	'version' => [['-v'], 0, 'Cacti Config as Code Utility, Version ', ''],
	'help'    => [['--help'], 0, 'usage: config_as_code.php', ''],
	'twice'   => [['--id=1', '--id=2'], 1, '', 'ERROR: Option --id was given more than once.'],
	'format'  => [['--format=xml'], 1, '', "ERROR: Unsupported config-as-code format 'xml'; only json is supported."],
]);

test('the config-as-code library loads the parser, exporter and importer the first time they are needed', function (string $mode, string $message) {
	[$status, $output, $error] = config_as_code_cli_fixture($mode);

	expect($error)->toBe('')
		->and($status)->toBe(0)
		->and($output)->toBe($message . "\n");
})->with([
	'xml parser' => ['lazy-xml', 'Invalid or empty Cacti XML payload.'],
	'exporter'   => ['lazy-export', 'Invalid or empty Cacti XML payload.'],
	'importer'   => ['lazy-import', 'Config-as-code input is empty.'],
]);
