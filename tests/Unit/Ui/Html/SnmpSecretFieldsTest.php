<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The Device, SNMP Option and SNMP Notification Receiver forms draw the SNMPv3
 * passphrases as secret fields. The page does not hold a stored passphrase, a
 * blank field keeps it, and a passphrase whose protocol is not used is dropped.
 * The unchanged edit and save functions of the three pages run here; only
 * redirects, page layout and the final write are replaced.
 */

namespace Cacti\Test\SnmpSecretFields;

use FakeMySQLPDO;
use InvalidArgumentException;
use PHPUnit\Framework\Assert as Check;
use RuntimeException;

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once CACTI_PATH_LIBRARY . '/CactiForm.php';
require_once CACTI_PATH_LIBRARY . '/CactiValidator.php';
require_once CACTI_PATH_LIBRARY . '/api_device.php';
require_once CACTI_PATH_LIBRARY . '/snmp.php';

/** Ends a page function where the real page redirects, or after its form is drawn. */
class PageEnd extends RuntimeException {
}

const PAGES = [
	'host'       => ['file' => 'host.php', 'edit' => 'host_edit', 'table' => 'host', 'id' => 'id', 'fields' => 'fields_host_edit'],
	'automation' => ['file' => 'automation_snmp.php', 'edit' => 'automation_snmp_item_edit', 'table' => 'automation_snmp_items', 'id' => 'item_id', 'fields' => 'fields_snmp_item_with_retry'],
	'managers'   => ['file' => 'managers.php', 'edit' => 'manager_edit', 'table' => 'snmpagent_managers', 'id' => 'id', 'fields' => 'fields_manager_edit'],
];

const SNMP = [
	'snmp_version'       => '3',
	'snmp_community'     => 'public',
	'snmp_username'      => 'monitor',
	'snmp_auth_protocol' => 'SHA',
	'snmp_priv_protocol' => 'AES',
	'snmp_engine_id'     => '80001f8880',
	'snmp_port'          => '161',
	'snmp_timeout'       => '500',
	'snmp_retries'       => '3',
	'max_oids'           => '10',
	'bulk_walk_size'     => '-1',
];

function load_page(string $page) : string {
	$namespace = __NAMESPACE__ . '\\' . ucfirst($page);

	if (function_exists($namespace . '\\form_save')) {
		return $namespace;
	}

	foreach (['NotBlank', 'Regex', 'Type', 'Range', 'Choice', 'GreaterThan', 'GreaterThanOrEqual'] as $constraint) {
		class_alias('Symfony\\Component\\Validator\\Constraints\\' . $constraint, $namespace . '\\Assert\\' . $constraint);
	}

	foreach (['CactiForm', 'CactiValidator'] as $class) {
		class_alias($class, $namespace . '\\' . $class);
	}

	eval('namespace ' . $namespace . ';
		use Cacti\Test\SnmpSecretFields\PageEnd;
		class CactiTableFilter {
			public function __construct(...$args) {}
			public function __call($name, $args) {}
		}
		function header(...$args) { throw new PageEnd("redirect"); }
		function cacti_redirect(...$args) { throw new PageEnd("redirect"); }
		function form_save_button(...$args) { throw new PageEnd("drawn"); }
		function device_javascript(...$args) { throw new PageEnd("drawn"); }
		function csrf_require_post() {}
		function api_plugin_hook(...$args) {}
		function create_host_edit_filter(...$args) { return []; }
		function html_start_box(...$args) {}
		function html_end_box(...$args) {}
		function form_start(...$args) {}
		function get_hash_automation(...$args) { return "hash"; }
		function get_sequence(...$args) { return 1; }
		function api_plugin_hook_function($name, $data = null) { return $data; }
		function sql_save($save, $table) {
			$GLOBALS["snmp_secret_saved"] = $save;

			return $save["id"] > 0 ? $save["id"] : 9;
		}
		function api_device_save(...$args) {
			if (is_error_message()) {
				return 0;
			}

			$GLOBALS["snmp_secret_saved"] = ["snmp_password" => $args[7], "snmp_priv_passphrase" => $args[18]];

			return 9;
		}');

	$file = dirname(__DIR__, 4) . '/' . PAGES[$page]['file'];

	foreach ([PAGES[$page]['edit'], 'form_save'] as $function) {
		\cacti_fixture_source_function($file, $function, $namespace);
	}

	return $namespace;
}

/** Runs a page function for a new request and returns what it printed. */
function request(string $page, string $function, array $request) : string {
	$namespace                 = load_page($page);
	$GLOBALS['_CACTI_REQUEST'] = [];
	$_REQUEST                  = $request;

	ob_start();

	try {
		($namespace . '\\' . $function)();
	} catch (PageEnd) {
		// the page is complete
	} finally {
		$html = (string) ob_get_clean();
	}

	return $html;
}

/** Opens the edit page. Returns the page and the values that its form would submit. */
function open(string $page, int $id) : array {
	$html = request($page, PAGES[$page]['edit'], ($page === 'automation' ? ['id' => '2'] : []) + ($id > 0 || $page !== 'automation' ? [PAGES[$page]['id'] => (string) $id] : []));
	Check::assertStringContainsString("name='snmp_password'", $html);

	preg_match_all("/<input[^>]*? name='([^']+)'[^>]*? value='([^']*)'/", $html, $inputs, PREG_SET_ORDER);

	return [$html, array_intersect_key(array_column($inputs, 2, 1), array_flip([
		'snmp_password', 'snmp_password_confirm', 'snmp_password_retype',
		'snmp_priv_passphrase', 'snmp_priv_passphrase_confirm', 'snmp_priv_passphrase_retype'
	]))];
}

/** Submits the form. Returns the saved passphrases, or null when nothing was saved. */
function submit(string $page, int $id, array $change) : ?array {
	unset($GLOBALS['snmp_secret_saved']);
	unset($_SESSION[SESS_ERROR_FIELDS], $_SESSION['cacti_messages']);

	$base = SNMP + ['description' => 'Router', 'hostname' => 'router.example'];
	$base += match ($page) {
		'host'       => ['save_component_host' => '1', 'id' => (string) $id, 'host_template_id' => '0', 'disabled' => '', 'notes' => '', 'external_id' => ''],
		'automation' => ['save_component_automation_snmp_item' => '1', 'item_id' => (string) $id, 'id' => '2', 'sequence' => '1'],
		'managers'   => ['id' => (string) $id, 'max_log_size' => '31', 'disabled' => '', 'snmp_message_type' => '1', 'notes' => ''],
	};

	request($page, 'form_save', $change + $base);

	$saved = $GLOBALS['snmp_secret_saved'] ?? null;

	return $saved === null ? null : [$saved['snmp_password'], $saved['snmp_priv_passphrase']];
}

/** The values of both passphrase fields, typed and confirmed. */
function passphrases(string $auth, string $priv) : array {
	return ['snmp_password' => $auth, 'snmp_password_confirm' => $auth, 'snmp_priv_passphrase' => $priv, 'snmp_priv_passphrase_confirm' => $priv];
}

beforeEach(function () : void {
	global $config, $fields_host_edit, $fields_snmp_item_with_retry, $fields_manager_edit;

	$this->before = [$_REQUEST, $_SESSION ?? [], $GLOBALS['database_sessions'] ?? [], $config, $fields_host_edit, $fields_snmp_item_with_retry, $fields_manager_edit, $GLOBALS['_CACTI_REQUEST'] ?? []];
	$_SESSION     = [];

	$key                                = $GLOBALS['database_hostname'] . ':' . $GLOBALS['database_port'] . ':' . $GLOBALS['database_default'];
	$db                                 = new FakeMySQLPDO();
	$GLOBALS['database_sessions'][$key] = $db;

	$db->exec('CREATE TABLE settings (name TEXT, value TEXT)');
	$db->exec('CREATE TABLE automation_snmp (id INTEGER, name TEXT)');
	$db->exec("INSERT INTO automation_snmp VALUES (2, 'Options')");

	foreach (PAGES as $page) {
		$db->exec('CREATE TABLE ' . $page['table'] . ' (id INTEGER, snmp_id INTEGER, description TEXT, availability_method INTEGER, snmp_version INTEGER, snmp_auth_protocol TEXT, snmp_priv_protocol TEXT, snmp_password TEXT, snmp_priv_passphrase TEXT)');
		$db->exec('INSERT INTO ' . $page['table'] . " VALUES (7, 2, 'Router', 0, 3, 'SHA', 'AES', 'stored-auth', 'stored-priv')");
	}

	$option                          = CACTI_WEB ? '_SESSION' : 'config';
	$option_key                      = CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI;
	$GLOBALS[$option][$option_key]   = ['snmp_password' => 'global-auth', 'snmp_priv_passphrase' => 'global-priv'] + ($GLOBALS[$option][$option_key] ?? []);

	$GLOBALS['snmp_versions']        = [0 => 'Not In Use', 1 => 'Version 1', 2 => 'Version 2', 3 => 'Version 3'];
	$GLOBALS['snmp_auth_protocols']  = ['[None]' => '[None]', 'MD5' => 'MD5', 'SHA' => 'SHA'];
	$GLOBALS['snmp_priv_protocols']  = ['[None]' => '[None]', 'DES' => 'DES', 'AES' => 'AES'];
	$GLOBALS['snmp_security_levels'] = ['noAuthNoPriv' => 'noAuthNoPriv', 'authNoPriv' => 'authNoPriv', 'authPriv' => 'authPriv'];

	require CACTI_PATH_INCLUDE . '/global_form.php';

	// the other Device fields need lists from more tables
	$fields_host_edit = array_filter($fields_host_edit, static fn (string $name) : bool => str_starts_with($name, 'snmp_')
		|| in_array($name, ['description', 'hostname', 'disabled', 'notes', 'external_id', 'id'], true), ARRAY_FILTER_USE_KEY);

	// host.php adds the validation rules of its form when it loads
	$fields_host_edit = \cacti_fixture_source_block(dirname(__DIR__, 4) . '/host.php', __NAMESPACE__,
		'/^(\$fields_host_edit\[\'description\'\]\[\'validate\'\].*?^\$fields_host_edit\[\'snmp_context\'\]\[\'validate\'\][^\n]*\n)/ms',
		['fields_host_edit' => $fields_host_edit])['fields_host_edit'];

	foreach (['fields_host_edit', 'fields_snmp_item_with_retry', 'fields_manager_edit'] as $fields) {
		$GLOBALS[$fields]['snmp_password']['default']        = 'global-auth';
		$GLOBALS[$fields]['snmp_priv_passphrase']['default'] = 'global-priv';
	}
});

afterEach(function () : void {
	global $config, $fields_host_edit, $fields_snmp_item_with_retry, $fields_manager_edit;

	[$_REQUEST, $_SESSION, $GLOBALS['database_sessions'], $config, $fields_host_edit, $fields_snmp_item_with_retry, $fields_manager_edit, $GLOBALS['_CACTI_REQUEST']] = $this->before;
	unset($GLOBALS['snmp_secret_saved']);
});

test('the edit page does not hold the stored passphrases', function (string $page) : void {
	[$html, $form] = open($page, 7);

	expect($html)->not->toContain('stored-auth')
		->and($html)->not->toContain('stored-priv')
		->and($html)->toContain("name='snmp_password_clear'")
		->and($html)->toContain("name='snmp_priv_passphrase_clear'")
		->and($form)->toBe(passphrases('', ''));
})->with(array_keys(PAGES));

test('the page of a new record does not hold the global passphrases', function (string $page) : void {
	[$html, $form] = open($page, 0);

	expect($html)->not->toContain('global-auth')
		->and($html)->not->toContain('global-priv')
		->and($html)->toContain('A value is stored.')
		->and($form)->toBe(passphrases('', ''));
})->with(array_keys(PAGES));

test('a save keeps, replaces or empties the stored passphrases', function (string $page, array $change, array $expected) : void {
	// an SNMP Option needs both passphrases of the protocols that it uses
	if ($page === 'automation' && isset($change['snmp_priv_passphrase_clear'])) {
		$expected = null;
	}

	expect(submit($page, 7, $change + passphrases('', '')))->toBe($expected);
})->with(array_keys(PAGES))->with([
	'blank keeps both'                   => [[], ['stored-auth', 'stored-priv']],
	'typed values replace'               => [passphrases('typed-auth', 'typed-priv'), ['typed-auth', 'typed-priv']],
	'clear empties the privacy one'      => [['snmp_priv_passphrase_clear' => 'on'], ['stored-auth', '']],
	'no privacy protocol'                => [['snmp_priv_protocol' => '[None]'], ['stored-auth', '']],
	'neither protocol'                   => [['snmp_auth_protocol' => '[None]', 'snmp_priv_protocol' => '[None]'], ['', '']],
	'typed for a protocol that is unset' => [['snmp_auth_protocol' => '', 'snmp_priv_protocol' => ''] + passphrases('typed-auth', 'typed-priv'), ['', '']],
]);

test('a new record that leaves the passphrases blank gets the global ones that its form offered', function (string $page) : void {
	[, $form] = open($page, 0);

	expect(submit($page, 0, $form))->toBe(['global-auth', 'global-priv']);
})->with(array_keys(PAGES));

test('a new record whose typed passphrases were lost with a refused save asks for them again', function (string $page) : void {
	$refused = ['snmp_port' => ''];

	expect(submit($page, 0, $refused + passphrases('typed-auth', 'typed-priv')))->toBeNull();

	// a second refused save must not bring the offer of the global passphrases back
	foreach ([$refused, []] as $change) {
		[$html, $form] = open($page, 0);

		expect($html)->not->toContain('A value is stored.')
			->and($html)->not->toContain('typed-')
			->and($html)->toMatch("/txtErrorTextBox'[^>]* name='snmp_password'/")
			->and($html)->toMatch("/txtErrorTextBox'[^>]* name='snmp_priv_passphrase'/")
			->and(submit($page, 0, $change + $form))->toBeNull()
			->and(array_keys($_SESSION[SESS_ERROR_FIELDS]))->toContain('snmp_password', 'snmp_priv_passphrase');
	}

	[, $form] = open($page, 0);

	expect(submit($page, 0, passphrases('second-auth', 'second-priv') + $form))->toBe(['second-auth', 'second-priv']);
})->with(array_keys(PAGES));

test('an existing record whose typed passphrases were lost with a refused save asks for them again', function (string $page) : void {
	$change = ['snmp_auth_protocol' => 'MD5'];

	expect(submit($page, 7, ['snmp_port' => ''] + $change + passphrases('typed-auth', '')))->toBeNull();

	[$html, $form] = open($page, 7);

	expect($html)->not->toContain('typed-')
		->and($html)->not->toContain("name='snmp_password_clear'")
		->and($html)->toContain("name='snmp_priv_passphrase_clear'")
		->and($html)->toMatch("/txtErrorTextBox'[^>]* name='snmp_password'/")
		->and(submit($page, 7, $change + $form))->toBeNull();

	[, $form] = open($page, 7);

	expect(submit($page, 7, $change + passphrases('second-auth', '') + $form))->toBe(['second-auth', 'stored-priv']);

	// after the save, and on the form of another record, nothing is asked again
	[$html] = open($page, 7);

	expect($html)->toContain("name='snmp_password_clear'")
		->and($html)->not->toContain('_retype');
})->with(array_keys(PAGES));

test('a refused save does not ask for a passphrase on the form of another record', function (string $page) : void {
	submit($page, 7, ['snmp_port' => ''] + passphrases('typed-auth', 'typed-priv'));

	expect(open($page, 0)[0])->not->toContain('_retype');
})->with(array_keys(PAGES));

test('a passphrase that was cleared stays cleared after a refused save', function (string $page, int $id) : void {
	$clear = ['snmp_priv_passphrase_clear' => 'on'] + passphrases('typed-auth', '');

	expect(submit($page, $id, ['snmp_port' => ''] + $clear))->toBeNull();

	[$html] = open($page, $id);

	expect($html)->toMatch("/name='snmp_priv_passphrase_clear'[^>]* checked/")
		->and($html)->not->toMatch("/name='snmp_password_clear'[^>]* checked/");
})->with(array_keys(PAGES))->with([0, 7]);

test('a refused save does not ask for passphrases that the new record does not use', function (string $page) : void {
	submit($page, 0, ['snmp_port' => ''] + passphrases('typed-auth', 'typed-priv'));
	[, $form] = open($page, 0);

	expect(submit($page, 0, ['snmp_priv_protocol' => '[None]'] + passphrases('second-auth', '') + $form))->toBe(['second-auth', ''])
		->and(submit($page, 0, ['snmp_version' => '2'] + $form))->not->toBeNull();
})->with(array_keys(PAGES));

test('every SNMPv3 protocol of the list is accepted', function (string $page) : void {
	foreach (['MD5', 'SHA', 'SHA224', 'SHA256', 'SHA384', 'SHA512'] as $protocol) {
		$GLOBALS['snmp_auth_protocols'][$protocol] = $protocol;

		expect(submit($page, 7, ['snmp_auth_protocol' => $protocol] + passphrases('', '')))->toBe(['stored-auth', 'stored-priv'], $protocol);
	}

	expect(submit('managers', 7, ['snmp_auth_protocol' => 'SHA392'] + passphrases('', '')))->toBeNull();
})->with(array_keys(PAGES));

test('the help of add_device.php names the protocols that a Device accepts', function () : void {
	eval('namespace ' . __NAMESPACE__ . '\\Cli; function display_version() {}');
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/cli/add_device.php', 'display_help', __NAMESPACE__ . '\\Cli');

	ob_start();
	Cli\display_help();

	expect((string) ob_get_clean())->toContain('[None]|MD5|SHA|SHA224|SHA256|SHA384|SHA512');
});

test('a mismatched confirmation is refused and does not lead to the global passphrases', function (string $page) : void {
	expect(submit($page, 0, ['snmp_password_confirm' => 'other-auth'] + passphrases('typed-auth', 'typed-priv')))->toBeNull();

	[$html, $form] = open($page, 0);

	expect($html)->not->toContain('A value is stored.')
		->and(submit($page, 0, $form))->toBeNull();
})->with(array_keys(PAGES));

test('an SNMP Option refuses mismatched and short passphrases of the protocols that it uses', function () : void {
	foreach ([
		['snmp_password', 'snmp_password_confirm', ['snmp_auth_protocol' => '[None]'], ['', 'typed-priv']],
		['snmp_priv_passphrase', 'snmp_priv_passphrase_confirm', ['snmp_priv_protocol' => '[None]'], ['typed-auth', '']],
	] as [$field, $confirm, $unused, $saved]) {
		foreach ([[$confirm => 'other-value'], [$field => 'short', $confirm => 'short'], [$field => '1e1', $confirm => '10']] as $change) {
			$change += passphrases('typed-auth', 'typed-priv');

			expect(submit('automation', 7, $change))->toBeNull()
				->and(array_keys($_SESSION[SESS_ERROR_FIELDS]))->toBe([$field])
				->and(submit('automation', 7, $unused + $change))->toBe($saved)
				->and(submit('automation', 7, ['snmp_version' => '2'] + $change))->not->toBeNull();
		}
	}
});

test('an SNMP Option without a stored passphrase does not offer to keep one after the length error', function (int $id, string $stored, string $typed) : void {
	db_execute("UPDATE automation_snmp_items SET snmp_password = $stored, snmp_priv_passphrase = $stored");

	if ($id === 0) {
		foreach (['snmp_password', 'snmp_priv_passphrase'] as $field) {
			$GLOBALS[CACTI_WEB ? '_SESSION' : 'config'][CACTI_WEB ? OPTIONS_WEB : OPTIONS_CLI][$field] = '';
			$GLOBALS['fields_snmp_item_with_retry'][$field]['default']                                 = '';
		}
	}

	// the second save is refused for the page that the first one led to
	foreach ([$typed, ''] as $value) {
		expect(submit('automation', $id, passphrases($value, $value) + ($form ?? [])))->toBeNull()
			->and(array_keys($_SESSION[SESS_ERROR_FIELDS]))->toBe(['snmp_password', 'snmp_priv_passphrase']);

		[$html, $form] = open('automation', $id);

		expect($html)->not->toContain('A value is stored.')
			->and($html)->not->toContain('_clear');
	}
})->with([
	'empty'                      => [7, "''", ''],
	'null'                       => [7, 'NULL', ''],
	'empty, short one typed'     => [7, "''", 'short'],
	'new, no global passphrases' => [0, "''", ''],
]);

test('a passphrase that is not text is refused and the stored one is kept', function () : void {
	$_REQUEST                  = ['snmp_version' => '3', 'snmp_auth_protocol' => 'SHA', 'snmp_password' => ['x']];
	$GLOBALS['_CACTI_REQUEST'] = [];

	expect(form_snmp_secret_value('snmp_password', 'host', 7))->toBe('stored-auth')
		->and($_SESSION[SESS_ERROR_FIELDS])->toHaveKey('snmp_password');
});

test('Change Device Settings does not hold the global passphrases', function () : void {
	global $fields_host_edit, $device_change_fields;

	$rules                = $device_change_fields;
	$device_change_fields = ['preg_field' => ['/^snmp_/']];

	$vars = \cacti_fixture_source_block(dirname(__DIR__, 4) . '/host.php', __NAMESPACE__,
		'/^(\t\t\t\$form_array = \[\];\n\n\t\t\tforeach \(\$fields_host_edit as .*?^\t\t\t\})\n/ms',
		['fields_host_edit' => array_intersect_key($fields_host_edit, array_flip(['snmp_password', 'snmp_priv_passphrase', 'snmp_username']))]);

	$device_change_fields = $rules;

	ob_start();
	draw_edit_form(['config' => ['no_form_tag' => true], 'fields' => $vars['form_array']]);
	$html = (string) ob_get_clean();

	expect($html)->toContain("name='snmp_password'")
		->and($html)->toContain("name='t_snmp_password'")
		->and($html)->toMatch("/<input(?![^>]*disabled)[^>]* name='snmp_password_confirm'/")
		->and($html)->toMatch("/<input(?![^>]*disabled)[^>]* name='snmp_priv_passphrase_confirm'/")
		->and($html)->not->toContain('global-');
});

test('a form that has only one of the passphrase fields gets no other field', function () {
	$fields = ['snmp_password' => ['method' => 'textbox_password']];
	form_snmp_secret_fields($fields, 7);

	expect(array_keys($fields))->toBe(['snmp_password'])
		->and($fields['snmp_password']['secret'])->toBeTrue();
});

test('only the SNMP passphrase fields of the three SNMP forms can be read', function (string $field, string $table) {
	expect(fn () => form_snmp_secret_value($field, $table, 7))->toThrow(InvalidArgumentException::class);
})->with([
	'another field' => ['snmp_community', 'host'],
	'another table' => ['snmp_password', 'user_auth'],
]);
