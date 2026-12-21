<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * CactiTemplate wraps import_xml_data(), which takes its preview switch
 * and reports its reasons through global variables. These tests hold it to the
 * result it documents and to leaving those variables as it found them.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/CactiTemplate.php';
require_once dirname(__DIR__, 4) . '/lib/xml.php';
require_once dirname(__DIR__, 4) . '/lib/vdef.php';

// The bootstrap loads the hash code tables inside a function scope, so they
// are not globals here; import_xml_data() reads them as globals.
if (empty($GLOBALS['hash_type_codes'])) {
	[$GLOBALS['hash_type_codes'], $GLOBALS['cacti_version_codes']] = (static function () : array {
		require CACTI_PATH_INCLUDE . '/global_arrays.php';

		return [$hash_type_codes, $cacti_version_codes];
	})();
}

function cacti_template_import_document(string $type, string $body) : string {
	return '<cacti><hash_' . get_hash_version($type) . str_repeat('a', 32) . '>' . $body . '</hash_' . get_hash_version($type) . str_repeat('a', 32) . '></cacti>';
}

beforeEach(function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->session = "$database_hostname:$database_port:$database_default";
	$this->prior   = $database_sessions[$this->session] ?? null;
	$this->globals = [];

	$this->conn = new FakeMySQLPDO();

	foreach (['graph_templates', 'graph_templates_item', 'graph_template_input', 'data_template', 'data_template_rrd', 'host_template',
		'data_input', 'data_input_fields', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv',
		'graph_templates_gprint', 'cdef', 'cdef_items', 'vdef', 'vdef_items', 'data_source_profiles'] as $table) {
		$this->conn->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT DEFAULT '', name TEXT DEFAULT '', input_string TEXT DEFAULT '')");
	}

	$this->conn->exec('ALTER TABLE data_source_profiles ADD COLUMN `default` TEXT');
	$this->conn->exec("INSERT INTO data_source_profiles (id, name, `default`) VALUES (1, 'System Default', 'on'), (2, 'Other', '')");
	$this->conn->exec('CREATE TABLE data_source_profiles_rra (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');

	$database_sessions[$this->session] = $this->conn;

	foreach (['fields_host_template_edit', 'fields_data_query_edit', 'fields_data_query_item_edit', 'fields_data_input_edit',
		'fields_data_input_field_edit', 'fields_data_input_field_edit_1', 'fields_vdef_edit', 'preview_only', 'import_messages', 'messages'] as $name) {
		$this->globals[$name] = $GLOBALS[$name] ?? null;
	}

	$GLOBALS['fields_host_template_edit']      = ['name' => []];
	$GLOBALS['fields_data_query_edit']         = ['name' => []];
	$GLOBALS['fields_data_query_item_edit']    = ['name' => []];
	$GLOBALS['fields_data_input_edit']         = ['name' => [], 'input_string' => []];
	$GLOBALS['fields_data_input_field_edit']   = [];
	$GLOBALS['fields_data_input_field_edit_1'] = [];
	$GLOBALS['fields_vdef_edit']               = ['name' => []];
	$GLOBALS['preview_only']                   = 'before';
	$GLOBALS['import_messages']                = ['before'];
	$GLOBALS['messages']                       = [7 => ['message' => 'XML parse error.']];
});

afterEach(function (): void {
	global $database_sessions;

	if ($this->prior === null) {
		unset($database_sessions[$this->session]);
	} else {
		$database_sessions[$this->session] = $this->prior;
	}

	foreach ($this->globals as $name => $value) {
		$GLOBALS[$name] = $value;
	}
});

test('a preview reports what would change and saves nothing', function (): void {
	$result = CactiTemplate::previewImport(cacti_template_import_document('vdef', '<name>Vdef</name>'));

	expect($result->error)->toBeNull()
		->and($result->preview)->toBeTrue()
		->and($result->objects)->toBe([[
			'type' => 'vdef', 'hash' => str_repeat('a', 32), 'name' => 'Vdef', 'status' => 'new', 'failed' => false, 'unmet' => [],
		]])
		->and($this->conn->query('SELECT COUNT(*) FROM vdef')->fetchColumn())->toEqual(0);
});

test('an import saves the object, and a second one finds it unchanged', function (): void {
	$xml = cacti_template_import_document('vdef', '<name>Vdef</name>');

	$first  = CactiTemplate::import($xml);
	$second = CactiTemplate::import($xml);

	expect($first->error)->toBeNull()
		->and($first->preview)->toBeFalse()
		->and($first->objects[0]['status'])->toBe('new')
		->and($second->error)->toBeNull()
		->and($second->objects[0]['status'])->toBe('unchanged')
		->and($this->conn->query('SELECT name FROM vdef')->fetchAll(PDO::FETCH_COLUMN))->toBe(['Vdef']);
});

test('an object the importer reports as failed is an error, not a success', function (): void {
	$class = preg_replace('/^(<\?php|require_once .*)$/m', '', (string) file_get_contents(dirname(__DIR__, 4) . '/lib/CactiTemplate.php'));

	eval('namespace Cacti\\Test\\TemplateFailure; function import_xml_data(mixed ...$options) : array { return ["vdef" => [["hash" => str_repeat("a", 32), "title" => "Vdef", "type" => "new", "result" => "fail", "dep" => []]]]; }' . $class);

	$result = \Cacti\Test\TemplateFailure\CactiTemplate::import(cacti_template_import_document('vdef', '<name>Vdef</name>'));

	expect($result->error)->toBe('object_failed')
		->and($result->objects[0]['name'])->toBe('Vdef')
		->and($result->objects[0]['failed'])->toBeTrue();
});

test('a refused file gives a code and the reason the importer recorded', function (string $xml, ?int $profile, string $error, array $messages): void {
	$result = CactiTemplate::previewImport($xml, $profile);

	expect($result->error)->toBe($error)
		->and($result->messages)->toBe($messages)
		->and($result->objects)->toBe([]);
})->with([
	'nothing to read'         => [" \n", null, 'empty_document', ['The file has no XML to read.']],
	'an unknown profile'      => ['<cacti/>', 99, 'no_profile', ['The Data Source Profile does not exist.']],
	'XML that does not parse' => ['<broken', 1, 'rejected', ['XML parse error.']],
]);

test('a reason left by an earlier import is not reported', function (): void {
	$GLOBALS['import_messages'] = [7];

	expect(CactiTemplate::previewImport(cacti_template_import_document('vdef', '<name>Vdef</name>'))->messages)->toBe([]);
});

test('only the selected objects are imported', function (): void {
	$first  = cacti_template_import_document('vdef', '<name>First</name>');
	$second = str_replace([str_repeat('a', 32), 'First'], [str_repeat('b', 32), 'Second'], $first);
	$xml    = str_replace('</cacti><cacti>', '', $first . $second);

	$result = CactiTemplate::import($xml, hashes: [str_repeat('b', 32)]);

	expect(array_column($result->objects, 'name'))->toBe(['Second'])
		->and($this->conn->query('SELECT name FROM vdef')->fetchAll(PDO::FETCH_COLUMN))->toBe(['Second']);
});

test('every option reaches the importer', function (): void {
	// The class beside a stand-in importer, so each option is seen on its own.
	$class = preg_replace('/^(<\?php|require_once .*)$/m', '', (string) file_get_contents(dirname(__DIR__, 4) . '/lib/CactiTemplate.php'));

	eval('namespace Cacti\Test\TemplateOptions; function import_xml_data(mixed ...$options) : array { $GLOBALS["template_options"] = $options; return []; }' . $class);

	foreach ([[true, false, false], [false, true, false], [false, false, true]] as $options) {
		\Cacti\Test\TemplateOptions\CactiTemplate::import('<cacti/>', 2, ...[...$options, ['hash']]);

		expect($GLOBALS['template_options'])->toBe(['<cacti/>', $options[0], 2, $options[1], $options[2], ['hash']]);
	}

	unset($GLOBALS['template_options']);
});

test('the importer globals are put back', function (): void {
	CactiTemplate::import(cacti_template_import_document('vdef', '<name>Vdef</name>'));
	CactiTemplate::previewImport('<broken');

	expect($GLOBALS['preview_only'])->toBe('before')
		->and($GLOBALS['import_messages'])->toBe(['before']);
});

test('dependencies that nothing provides are listed by object', function (): void {
	$missing = 'hash_' . get_hash_version('gprint_preset') . str_repeat('b', 32);
	$method  = new ReflectionMethod(CactiTemplate::class, 'objects');

	$GLOBALS['ignorable_hashes'] = ['ignored'];

	$objects = $method->invoke(null, [
		'graph_template' => [['hash' => 'h', 'title' => 'CPU', 'type' => 'new', 'result' => 'preview', 'dep' => ['there' => 'met', 'ignored' => 'unmet', $missing => 'unmet']]],
		'files'          => ['scripts/cpu.php' => 'found'],
	]);

	expect($objects)->toHaveCount(1)->and($objects[0]['unmet'])->toBe([$missing]);
});

test('a preview reports a damaged object as failed, and saves nothing', function (): void {
	$saved                            = [$GLOBALS['fields_cdef_edit'] ?? null, $GLOBALS['fields_cdef_item_edit'] ?? null];
	$GLOBALS['fields_cdef_edit']      = ['name' => []];
	$GLOBALS['fields_cdef_item_edit'] = ['sequence' => [], 'type' => [], 'value' => []];
	$this->conn->exec('ALTER TABLE cdef_items ADD COLUMN cdef_id INTEGER');

	try {
		// An inherited CDEF item whose value is not a hash is damaged, in a preview as in an import.
		$item   = 'hash_' . get_hash_version('cdef_item') . str_repeat('b', 32);
		$result = CactiTemplate::previewImport(cacti_template_import_document('cdef', "<name>Cdef</name><items><$item><sequence>1</sequence><type>5</type><value>not a hash</value></$item></items>"));
	} finally {
		[$GLOBALS['fields_cdef_edit'], $GLOBALS['fields_cdef_item_edit']] = $saved;
	}

	expect($result->preview)->toBeTrue()
		->and($result->error)->toBe('object_failed')
		->and($result->objects[0]['failed'])->toBeTrue()
		->and($this->conn->query('SELECT COUNT(*) FROM cdef')->fetchColumn())->toEqual(0);
});
