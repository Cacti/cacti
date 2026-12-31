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
require_once dirname(__DIR__, 2) . '/fixtures/Core/ConfigAsCodeTables.php';
require_once dirname(__DIR__, 3) . '/lib/export.php';
require_once dirname(__DIR__, 3) . '/lib/import.php';
require_once dirname(__DIR__, 3) . '/lib/xml.php';
require_once dirname(__DIR__, 3) . '/lib/utility.php';
require_once dirname(__DIR__, 3) . '/lib/config_as_code.php';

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
 * A data template whose stored input values include secrets.
 */
function config_as_code_test_data_template(PDO $conn) : void {
	global $struct_data_source, $struct_data_source_item;

	$conn->exec('DROP TABLE data_template_rrd');
	template_exchange_table($conn, 'data_template_data', ['id INTEGER PRIMARY KEY', 'data_template_id INTEGER', 'local_data_id INTEGER'], $struct_data_source);
	template_exchange_table($conn, 'data_template_rrd', ['id INTEGER PRIMARY KEY', 'hash TEXT', 'data_template_id INTEGER', 'local_data_id INTEGER'], $struct_data_source_item);
	$conn->exec('CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT)');
	$conn->exec("INSERT INTO data_template (id, hash, name) VALUES (7, '22222222222222222222222222222222', 'Database')");
	$conn->exec("INSERT INTO data_template_data (id, data_template_id, local_data_id, data_input_id, name) VALUES (70, 7, 0, 5, 'DB')");
	$conn->exec("INSERT INTO data_input (id, hash, name, type_id) VALUES (5, '77777777777777777777777777777777', 'Query', 1)");

	foreach ([
		// type_code, data_name, value; the last two are not secrets
		['snmp_community', 'community_field', 'S3cret-community'],
		['snmp_password', 'auth_field', 'S3cret-auth'],
		['snmp_priv_passphrase', 'priv_field', 'S3cret-priv'],
		['', 'db_password', 'S3cret-db'],
		['http_url', 'url', 'https://user:S3cret-url@example.com/'],
		['snmp_username', 'snmp_username', 'monitor'],
		['', 'community', '|host_snmp_community|'],
	] as $index => [$type_code, $data_name, $value]) {
		$id = 60 + $index;
		$conn->prepare('INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, type_code) VALUES (?, ?, 5, ?, ?, ?)')
			->execute([$id, str_repeat('0', 30) . $id, 'Field ' . $index, $data_name, $type_code]);
		$conn->prepare("INSERT INTO data_input_data VALUES (?, 70, 'on', ?)")->execute([$id, $value]);
	}
}

test('an export leaves stored secrets out unless they are asked for', function () {
	config_as_code_test_data_template($this->conn);

	$json = config_as_code_export_template('data_template', 7, false, false, $omitted);
	$full = config_as_code_export_template('data_template', 7, false, true, $none);

	expect($json)->not->toContain('S3cret')
		->and($json)->toContain('"value": "monitor"')
		->and($json)->toContain('"value": "|host_snmp_community|"')
		->and(substr_count($json, '"t_value": "on"'))->toBe(7)
		->and($omitted)->toBe(['Database: community_field', 'Database: auth_field', 'Database: priv_field', 'Database: db_password', 'Database: url'])
		->and(substr_count($full, 'S3cret'))->toBe(5)
		->and($none)->toBe([]);
});

test('an import of an export without secrets keeps the values this system stores', function () {
	config_as_code_test_data_template($this->conn);
	$this->conn->exec("UPDATE data_input_data SET value = 'a&amp;<b>' WHERE data_input_field_id = 61");

	$data   = config_as_code_decode(config_as_code_export_template('data_template', 7, false));
	$kept   = current(config_as_code_keep_stored_values($data))['data'];
	$values = array_map(fn (array $item) : string => xml_character_decode($item['value']), array_values($kept));

	expect($values)->toBe(['S3cret-community', 'a&amp;<b>', 'S3cret-priv', 'S3cret-db', 'https://user:S3cret-url@example.com/', 'monitor', '|host_snmp_community|']);

	// a system without the template has nothing to keep
	$this->conn->exec('DELETE FROM data_input_data');

	expect(array_column(current(config_as_code_keep_stored_values($data))['data'], 'value'))->toBe(['', '', '', '', '', 'monitor', '|host_snmp_community|']);
});

test('a value is left out when its field name says that it is a secret', function (string $data_name, string $value, bool $secret) {
	config_as_code_test_data_template($this->conn);
	$this->conn->prepare('UPDATE data_input_fields SET data_name = ? WHERE id = 65')->execute([$data_name]);
	$this->conn->prepare('UPDATE data_input_data SET value = ? WHERE data_input_field_id = 65')->execute([$value]);

	$items = current(config_as_code_decode(config_as_code_export_template('data_template', 7, false)))['data'];

	expect(isset($items['item_005']['value']))->toBe(!$secret);
})->with([
	'pass'                            => ['pass', 'hunter', true],
	'db_pass'                         => ['db_pass', 'hunter', true],
	'dbPass'                          => ['dbPass', 'hunter', true],
	'bearer'                          => ['bearer', 'hunter', true],
	'psk'                             => ['psk', 'hunter', true],
	'auth'                            => ['auth', 'hunter', true],
	'access_key'                      => ['access_key', 'hunter', true],
	'license_key'                     => ['license_key', 'hunter', true],
	'apiKey'                          => ['apiKey', 'hunter', true],
	'a key with a generated value'    => ['key', str_repeat('a1', 12), true],
	'a key that is an index'          => ['key', '12', false],
	'a key that is an interface'      => ['key', 'TenGigabitEthernet1/0/1', false], // gitleaks:allow
	'a key that is a long interface'  => ['key', 'HundredGigabitEthernet1/0/1', false], // gitleaks:allow
	'an authentication protocol'      => ['snmp_auth_protocol', 'SHA', false],
	'a name that only contains pass'  => ['bypass_mode', 'on', false],
	'pass_count'                      => ['pass_count', 'hunter', false],
	'token_count'                     => ['token_count', 'hunter', false],
	'tokenCount'                      => ['tokenCount', 'hunter', false],
	'cookie_count'                    => ['cookie_count', 'hunter', false],
	'sig_strength'                    => ['sig_strength', 'hunter', false],
	'signature_count'                 => ['signature_count', 'hunter', false],
	'private_key_path'                => ['private_key_path', 'hunter', false],
	'password_file'                   => ['password_file', 'hunter', false],
	'credential_type'                 => ['credential_type', 'hunter', false],
	'community_name'                  => ['community_name', 'hunter', false],
	'secretary'                       => ['secretary', 'hunter', false],
	'auth_protocol'                   => ['auth_protocol', 'hunter', false],
	'priv_protocol'                   => ['priv_protocol', 'hunter', false],
	'auth_type'                       => ['auth_type', 'hunter', false],
	'passive'                         => ['passive', 'hunter', false],
	'signal'                          => ['signal', 'hunter', false],
	'design'                          => ['design', 'hunter', false],
	'sort_key'                        => ['sort_key', 'hunter', false],
	'index_key'                       => ['index_key', 'hunter', false],
	'primary_key'                     => ['primary_key', 'hunter', false],
	'Password File (optional)'        => ['Password File (optional)', '/etc/x', false],
	'auth with a scheme'              => ['auth', 'basic', false],
	'cookie that is off'              => ['cookie', 'off', false],
	'password that reads as a scheme' => ['password', 'basic', true],
	'password that reads as a switch' => ['password', 'off', true],
	'password'                        => ['password', 'hunter', true],
	'file_password'                   => ['file_password', 'hunter', true],
	'API Key (v3)'                    => ['API Key (v3)', 'hunter', true],
	'client_secret'                   => ['client_secret', 'hunter', true],
	'a tag in a secret field'         => ['password', '|host_snmp_password|', false],
	'a field without a value'         => ['password', '', false],
]);

test('a value is left out when a part of it is a secret', function (string $value, bool $secret) {
	config_as_code_test_data_template($this->conn);
	$this->conn->prepare("UPDATE data_input_fields SET data_name = 'arguments' WHERE id = 65")->execute();
	$this->conn->prepare('UPDATE data_input_data SET value = ? WHERE data_input_field_id = 65')->execute([$value]);

	$items = current(config_as_code_decode(config_as_code_export_template('data_template', 7, false)))['data'];

	expect(isset($items['item_005']['value']))->toBe(!$secret);
})->with([
	'--name=value'                     => ['--host=a --password=hunter', true],
	'--name value'                     => ['--host a --password hunter', true],
	'-name value'                      => ['-password hunter', true],
	'name=value after another option'  => ['--data token=hunter', true],
	'a quoted value'                   => ['--password="hunter two"', true],
	'a header'                         => ['-H "Authorization: Token hunter"', true],
	'a bearer token'                   => ['--header Bearer hunter', true],
	'JSON'                             => ['{"password": "hunter"}', true],
	'a query parameter'                => ['https://h.example/x?id=1&api_key=hunter', true],
	'a generated key in a query'       => ['https://h.example/x?key=a1b2c3d4e5f6a7b8c9d0e1f2&id=1', true],
	'a token in front of the host'     => ['https://hunter@h.example/x', true],
	'an at sign in a password'         => ['ftp://user:hun@ter@h.example/x', true],
	'a tag and a literal'              => ['--password=|host_snmp_password|hunter', true],
	'curl -u'                          => ['-s -u monitor:hunter https://h.example/', true], // gitleaks:allow
	'curl -u without a space'          => ['-umonitor:hunter', true],
	'curl -u with quotes'              => ['-u "monitor:hunt er"', true],
	'curl --user'                      => ['--user monitor:hunter', true],
	'basic credentials'                => ['--auth "Basic ' . base64_encode('monitor:hunter') . '"', true],
	'an option after a harmless one'   => ['--auth=basic --password=hunter', true],
	'-u with tags'                     => ['-u |host_snmp_username|:|host_snmp_password|', false],
	'-u with a tag as the password'    => ['-u monitor:|host_snmp_password|', false],
	'-u with only a name'              => ['-u monitor --port 80', false],
	'-u with a path'                   => ['-u /status?at=12:30', false],
	'-u with a URL'                    => ['-u https://h.example:8080/x', false],
	'an authentication scheme'         => ['--auth=basic --count 5', false],
	'a bearer scheme before an option' => ['--auth bearer --count 5', false],
	'a token limit'                    => ['--token-limit=5', false],
	'a cookie switch'                  => ['cookie=off', false],
	'a password file'                  => ['--password-file /etc/x', false],
	'the word basic in a sentence'     => ['basic monitoring', false],
	'a tag as the password'            => ['--password |host_snmp_password| --count 5', false],
	'a tag as a named value'           => ['password=|host_snmp_password|,count=5', false],
	'tags as the login'                => ['https://|host_snmp_username|:|host_snmp_password|@h.example/', false],
	'a password option without value'  => ['--password= --count 5', false],
	'an address in the path'           => ['https://h.example/users/a@b.example', false],
	'an ordinary query'                => ['https://h.example:8080/x?key=eth0&id=1', false],
	'an OID'                           => ['.1.3.6.1.4.1.2021.10.1.3.1', false],
	'the word password in a sentence'  => ['no password here', false],
]);

test('a search that exceeds the PCRE limit cannot report a clean value', function (string $text) {
	$limit = ini_set('pcre.backtrack_limit', '0');

	try {
		config_as_code_find_secrets($text);
	} finally {
		ini_set('pcre.backtrack_limit', $limit);
	}
})->with(['ordinary text' => 'hello', 'template tag' => '<host>'])
	->throws(RuntimeException::class, 'A value could not be checked for secrets');

test('a long value is searched in reasonable time and memory', function (string $part, bool $secret) {
	$text = str_repeat($part, intdiv(1024 * 1024, strlen($part)));

	memory_reset_peak_usage();
	$before = memory_get_usage();
	$start  = hrtime(true);

	expect(config_as_code_find_secrets($text) !== [])->toBe($secret)
		->and(config_as_code_mask_secrets($text) !== $text)->toBe($secret)
		->and(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024)
		->and((hrtime(true) - $start) / 1e9)->toBeLessThan(20.0);
})->with([
	'names'           => ['a=', false],
	'options'         => ['--a b ', false],
	'keys'            => ['key=1,', false],
	'secrets'         => ['token=a ', true],
	'one long secret' => ['token=', true],
	'logins'          => ['://a@', true],
	'dashes'          => ['-', false],
]);

test('a secret in an input string is found and masked, and the placeholders stay', function () {
	config_as_code_test_data_input($this->conn);
	$export = fn (string $text) : array => [
		$this->conn->prepare('UPDATE data_input SET input_string = ? WHERE id = 5')->execute([$text]),
		config_as_code_decode(config_as_code_export_template('data_input_method', 5, false)),
	][1];

	$masked = config_as_code_mask_input_strings($export('perl x.pl --host=<host> --password=hunter --token abc <count>'), $found);

	expect($found)->toBe(['Ping & Loss: input_string'])
		->and(base64_decode(current($masked)['input_string'], true))->toBe('perl x.pl --host=<host> --password=*** --token *** <count>');

	$plain = $export('perl x.pl --host=<host> --password=<count>');

	expect(config_as_code_mask_input_strings($plain, $found))->toBe($plain)
		->and($found)->toBe([]);

	// a file written by hand may hold the text itself
	$masked = config_as_code_mask_input_strings(['hash_03x' => ['name' => 'M', 'input_string' => '/bin/x --password=hunter']]);

	expect($masked['hash_03x']['input_string'])->toBe('/bin/x --password=***');
});

test('an import does not print a secret of an input string', function (bool $dryRun) {
	config_as_code_test_data_input($this->conn);
	$this->conn->exec("UPDATE data_input SET input_string = 'x.pl --password=0ldS3cret <host> <count>'");

	$json = config_as_code_export_template('data_input_method', 5, false);
	$this->conn->exec("UPDATE data_input SET input_string = 'y.pl --password=N3wS3cret <host> <count>'");

	$result = config_as_code_import($json, $dryRun);
	$text   = json_encode($result['info'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

	expect($text)->not->toContain('S3cret')
		->and($text)->toContain('New Value: x.pl --password=*** &lt;host&gt; &lt;count&gt;, Old Value: y.pl --password=*** &lt;host&gt; &lt;count&gt;');
})->with(['dry run' => [true], 'apply' => [false]]);

test('a null value keeps the stored secret, and a field that stays empty is listed', function () {
	config_as_code_test_data_template($this->conn);

	$data = config_as_code_decode(config_as_code_export_template('data_template', 7, false));
	$hash = array_key_first($data);

	$data[$hash]['data']['item_000']['value'] = null;

	$kept = config_as_code_keep_stored_values($data, $empty, $own);

	expect($kept[$hash]['data']['item_000']['value'])->toBe('S3cret-community')
		->and($empty)->toBe([])
		->and($own)->toBe(['Database: community_field', 'Database: auth_field', 'Database: priv_field', 'Database: db_password', 'Database: url']);

	// this system's value can differ from the one in the exporting system, so the result says that it was kept
	expect(config_as_code_import(json_encode($data, JSON_THROW_ON_ERROR)))->toMatchArray(['empty' => [], 'kept' => $own]);

	$this->conn->exec('DELETE FROM data_input_data');

	expect(config_as_code_import(json_encode($data, JSON_THROW_ON_ERROR))['empty'])
		->toBe(['Database: community_field', 'Database: auth_field', 'Database: priv_field', 'Database: db_password', 'Database: url']);
});

test('a field that this system does not have is described by the file, or left out', function () {
	config_as_code_test_data_template($this->conn);

	$data = config_as_code_decode(config_as_code_export_template('data_template', 7, false, true))
		+ config_as_code_decode(config_as_code_export_template('data_input_method', 5, false, true));
	$this->conn->exec('DELETE FROM data_input_fields');

	config_as_code_remove_secrets($data, $omitted);
	expect($omitted)->toBe(['Database: community_field', 'Database: auth_field', 'Database: priv_field', 'Database: db_password', 'Database: url']);

	// nothing says what the field is, so its value is not shown
	$data = array_filter($data, fn (string $hash) : bool => str_starts_with($hash, 'hash_01'), ARRAY_FILTER_USE_KEY);

	config_as_code_remove_secrets($data, $omitted);
	expect($omitted)->toHaveCount(6)
		->and($omitted[0])->toBe('Database: unknown field ' . str_repeat('0', 30) . '60');
});

test('secrets are neither exported nor erased when the database cannot answer', function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	config_as_code_test_data_template($this->conn);

	$data = config_as_code_decode(config_as_code_export_template('data_template', 7, false));
	$full = config_as_code_decode(config_as_code_export_template('data_template', 7, false, true));

	// A query that the server refuses makes the lib/database.php helpers return false or an empty row.
	$database_sessions["$database_hostname:$database_port:$database_default"] = new class extends FakeMySQLPDO {
		public function prepare(string $query, array $options = []) : PDOStatement|false {
			return new class extends PDOStatement {
				public function execute(?array $params = null) : bool {
					throw new PDOException("Table doesn't exist", 1146);
				}

				public function closeCursor() : bool {
					return true;
				}
			};
		}
	};

	expect(fn () => config_as_code_remove_secrets($full))->toThrow(RuntimeException::class, 'could not be checked for secrets')
		->and(fn () => config_as_code_keep_stored_values($data))->toThrow(RuntimeException::class, 'could not be read');
});

test('the import result lists the dependencies of every object', function () {
	$file = 'hash_08' . '0104' . str_repeat('a', 32);
	$gone = 'hash_06' . '0104' . str_repeat('b', 32);
	$here = 'hash_18' . '0104' . str_repeat('c', 32);
	$info = [
		'graph_template' => [['dep' => [$file => 'unmet', $gone => 'unmet']], ['dep' => [$here => 'met', $gone => 'met']]],
		'host_template'  => [['title' => 'no dependencies']],
		'files'          => ['script.php' => 'written'],
	];

	// the file supplies $file itself, inside another object
	expect(config_as_code_dependencies($info, ['hash_01x' => ['items' => [$file => ['name' => 'x']]]]))
		->toBe([$file => 'met', $gone => 'unmet', $here => 'met']);
});

test('an import with a missing dependency is not ok', function () {
	config_as_code_test_data_template($this->conn);

	$json = config_as_code_export_template('data_template', 7, false);

	expect(config_as_code_import($json)['ok'])->toBeTrue();

	// the file does not hold the data input method that its Data Template uses
	$this->conn->exec('DELETE FROM data_input');

	$result = config_as_code_import($json);

	expect($result['ok'])->toBeFalse()
		->and(array_values($result['dependencies']))->toContain('unmet');
});

test('an import uses the system default for a Data Source Profile that does not exist', function () {
	$this->conn->exec("INSERT INTO data_source_profiles (id, hash, name, \"default\") VALUES (3, 'p3', 'Three', ''), (4, 'p4', 'Four', 'on')");

	expect(config_as_code_profile_id(3))->toBe(3)
		->and(config_as_code_profile_id(999))->toBe(4)
		->and(config_as_code_profile_id())->toBe(4);

	$this->conn->exec('DELETE FROM data_source_profiles');

	expect(fn () => config_as_code_profile_id(3))->toThrow(RuntimeException::class, 'No Data Source Profile');
});

/**
 * Run cli/config_as_code.php with the real cli_check.php and global.php, through
 * tests/fixtures/Core/ConfigAsCodeBootstrap.php. Only the connection is an sqlite one.
 *
 * @return array{0: int, 1: string, 2: string} exit status, output and error output
 */
function config_as_code_cli_bootstrap(string ...$words) : array {
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Core/ConfigAsCodeBootstrap.php', ...$words], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$error   = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return [proc_close($process), $output, $error];
}

test('cli/config_as_code.php imports and diffs a file after the real Cacti start-up', function () {
	config_as_code_test_data_input($this->conn);

	$file = tempnam(sys_get_temp_dir(), 'config-as-code-');
	$json = config_as_code_export_template('data_input_method', 5, true);

	try {
		file_put_contents($file, $json);

		[$status, $output, $error] = config_as_code_cli_bootstrap('--action=import', '--file=' . $file);
		$preview                   = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($status)->toBe(0)
			->and($preview['info']['data_input_method'][0])->toMatchArray(['title' => 'Ping & Loss', 'type' => 'new', 'result' => 'preview'])
			->and($error)->toBe("stored: []\n");

		[$status, $output, $error] = config_as_code_cli_bootstrap('--action=import', '--file=' . $file, '--apply', '--profile-id=999');
		$applied                   = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($status)->toBe(0)
			->and($applied['ok'])->toBeTrue()
			->and($applied['info']['data_input_method'][0])->toMatchArray(['type' => 'new', 'result' => 'success'])
			->and($error)->toBe("WARNING: Data Source Profile ID 999 not found. Using the system default, ID 1.\n"
				. 'stored: ' . json_encode(config_as_code_test_dump_data_input($this->conn)) . "\n");

		file_put_contents($file, str_replace('Ping & Loss', 'Ping only', $json));

		[$status, $output] = config_as_code_cli_bootstrap('--action=diff', '--type=data_input_method', '--id=5', '--file=' . $file, '--seeded');

		expect($status)->toBe(0)
			->and($output)->toContain('-        "name": "Ping & Loss"')
			->and($output)->toContain('+        "name": "Ping only"');

		// the candidate's secret is not printed
		$secret = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		$hash   = array_key_first($secret);

		$secret[$hash]['input_string'] = base64_encode('<path_cacti>/scripts/ping.php <host> <count> --password=S3cret');
		file_put_contents($file, json_encode($secret, JSON_THROW_ON_ERROR));

		[$status, $output, $error] = config_as_code_cli_bootstrap('--action=diff', '--type=data_input_method', '--id=5', '--file=' . $file, '--seeded');

		expect($status)->toBe(0)
			->and($output)->toContain('+        "input_string": "' . base64_encode('<path_cacti>/scripts/ping.php <host> <count> --password=***') . '"')
			->and($error)->toContain("WARNING: values that look like secrets were left out of the comparison (1); use --include-secrets to compare them.\n  Ping & Loss: input_string\n");

		[, $output] = config_as_code_cli_bootstrap('--action=diff', '--type=data_input_method', '--id=5', '--file=' . $file, '--seeded', '--include-secrets');

		expect($output)->toContain($secret[$hash]['input_string']);
	} finally {
		unlink($file);
	}
});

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

test('cli/config_as_code.php warns about the secrets it leaves out', function () {
	[$status, $output, $error] = config_as_code_cli_fixture('--action=export', '--id=3', '--type=secret');

	expect($status)->toBe(0)
		->and($output)->not->toContain('S3cret')
		->and($error)->toBe("WARNING: values that look like secrets were left out (1); use --include-secrets to export them.\n  secret 3: snmp_community\n"
			. "Secrets are found by field name and pattern, so check the file before you share it.\n");

	[$status, $output, $error] = config_as_code_cli_fixture('--action=export', '--id=3', '--type=secret', '--include-secrets');

	expect($status)->toBe(0)
		->and($output)->toContain('S3cret')
		->and($error)->toBe('');
});

test('cli/config_as_code.php warns about a secret that the export has to keep', function () {
	[$status, $output, $error] = config_as_code_cli_fixture('--action=export', '--id=3', '--type=method');

	expect($status)->toBe(0)
		->and($output)->toContain(base64_encode('x.pl --password=S3cret'))
		->and($error)->toBe("WARNING: the file contains what looks like a secret in these data input methods. It is part of the command, so it was not removed.\n  method 3: input_string\n"
			. "Secrets are found by field name and pattern, so check the file before you share it.\n");
});

test('cli/config_as_code.php compares files without their secrets', function () {
	$file = tempnam(sys_get_temp_dir(), 'config-as-code-');

	try {
		file_put_contents($file, str_replace('S3cret', '0therS3cret', config_as_code_cli_fixture('--action=export', '--id=3', '--type=secret', '--include-secrets')[1]));

		[$status, $output, $error] = config_as_code_cli_fixture('--action=diff', '--id=3', '--type=secret', '--file=' . $file);

		expect($status)->toBe(0)
			->and($output)->toBe('')
			->and($error)->toBe("WARNING: values that look like secrets were left out of the comparison (1); use --include-secrets to compare them.\n  secret 3: snmp_community\n");

		[, $output, $error] = config_as_code_cli_fixture('--action=diff', '--id=3', '--type=secret', '--include-secrets', '--file=' . $file);

		expect($output)->toContain('0therS3cret')
			->and($error)->toBe('');
	} finally {
		unlink($file);
	}
});

test('cli/config_as_code.php lists the fields that an import leaves empty', function (string $option, string $verb) {
	$file = tempnam(sys_get_temp_dir(), 'config-as-code-');

	try {
		file_put_contents($file, config_as_code_cli_fixture('--action=export', '--id=3', '--type=secret')[1]);

		[$status, , $error] = config_as_code_cli_fixture('--action=import', $option, '--file=' . $file);

		expect($status)->toBe(0)
			->and($error)->toBe("WARNING: the file has no value for these fields and this system stores none, so they $verb empty (1).\n  secret 3: snmp_community\n");
	} finally {
		unlink($file);
	}
})->with([['--dry-run', 'would be'], ['--apply', 'are']]);

test('cli/config_as_code.php lists the fields for which an import keeps the stored value', function (string $option, string $verb) {
	$file = tempnam(sys_get_temp_dir(), 'config-as-code-');

	putenv('CONFIG_AS_CODE_STORED=0therS3cret');

	try {
		file_put_contents($file, config_as_code_cli_fixture('--action=export', '--id=3', '--type=secret')[1]);

		[$status, $output, $error] = config_as_code_cli_fixture('--action=import', $option, '--file=' . $file);

		expect($status)->toBe(0)
			->and($output . $error)->not->toContain('S3cret')
			->and($error)->toBe("WARNING: the file has no value for these fields, so this system $verb its own, which may differ (1).\n  secret 3: snmp_community\n");
	} finally {
		putenv('CONFIG_AS_CODE_STORED');
		unlink($file);
	}
})->with([['--dry-run', 'would keep'], ['--apply', 'kept']]);

test('cli/config_as_code.php stops on a collector that cannot reach the main database', function () {
	putenv('CONFIG_AS_CODE_POLLER_ID=2');
	putenv('CONFIG_AS_CODE_OFFLINE=1');

	try {
		$result = config_as_code_cli_fixture('--action=export', '--id=3');
	} finally {
		putenv('CONFIG_AS_CODE_POLLER_ID');
		putenv('CONFIG_AS_CODE_OFFLINE');
	}

	expect($result)->toBe([1, '', "ERROR: The main Cacti database cannot be reached from this collector.\n"]);
});

test('cli/config_as_code.php uses the main database on a collector', function () {
	putenv('CONFIG_AS_CODE_POLLER_ID=2');

	try {
		[$status, $output] = config_as_code_cli_fixture('--action=export', '--id=3');
	} finally {
		putenv('CONFIG_AS_CODE_POLLER_ID');
	}

	expect($status)->toBe(0)
		->and($output)->toContain('"name": "graph_template 3 from main"')
		->and(config_as_code_cli_fixture('--action=export', '--id=3')[1])->toContain('"name": "graph_template 3"');
});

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

		// A missing profile falls back to the default even in an explicit dry run.
		[$status, $output, $error] = config_as_code_cli_fixture('--action=import', '--file=' . $file, '--dry-run', '--profile-id=0');
		$preview                   = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

		expect($status)->toBe(0)
			->and($preview['dry_run'])->toBeTrue()
			->and($preview['info']['cdef']['profile'])->toBe(1)
			->and($error)->toContain('Data Source Profile ID 0 not found. Using the system default, ID 1.');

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
