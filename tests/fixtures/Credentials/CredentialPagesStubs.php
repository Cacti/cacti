<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * The I/O boundaries shared by the credential management page probes.  The
 * request, message, redirect, database and markup helpers are stubbed here in
 * the global namespace; the page functions themselves and the credential
 * library functions they call are loaded unchanged from the checked-in files.
 * The database is a small in-memory table store that answers the statements
 * the two pages issue and records every one of them.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';

use Cacti\Credentials\Providers\AbstractProvider;

const MESSAGE_LEVEL_INFO  = 1;
const MESSAGE_LEVEL_WARN  = 2;
const MESSAGE_LEVEL_ERROR = 3;
const MAX_DISPLAY_PAGES   = 21;

// the library functions are loaded without their use statements
foreach (['AbstractProvider', 'AwsSecretsManagerProvider', 'AzureKeyVaultProvider', 'ConjurProvider', 'CredentialProvider', 'DocumentProvider', 'GcpSecretManagerProvider', 'OpenBaoProvider', 'VaultProvider'] as $class) {
	class_alias('Cacti\\Credentials\\Providers\\' . $class, $class);
}

class CredentialPageRedirect extends RuntimeException {
	public function __construct(public string $path, public array $params) {
		parent::__construct('redirect to ' . $path);
	}
}

class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return "nonce='probe'";
	}
}

/** A secret store driver with one field of every kind the pages handle. */
class CredentialPagesFakeProvider extends AbstractProvider {
	protected function urlFields() : array {
		return ['endpoint'];
	}

	public array $testReturn = [true, 'Reached the fake store'];

	public function type() : string {
		return 'fakestore';
	}

	public function label() : string {
		return 'Fake Store';
	}

	public function description() : string {
		return 'An in-memory store.';
	}

	public function referenceLabel() : string {
		return 'Fake Path';
	}

	public function referenceHint() : string {
		return 'A fake path such as kv/app#key.';
	}

	public function configFields() : array {
		return [
			'endpoint'  => ['friendly_name' => 'Endpoint', 'method' => 'textbox', 'description' => 'URL', 'required' => true],
			'mode'      => ['friendly_name' => 'Mode', 'method' => 'drop_array', 'description' => 'Mode', 'array' => ['a' => 'A', 'b' => 'B'], 'default' => 'a'],
			'token'     => ['friendly_name' => 'Token', 'method' => 'textbox_password', 'description' => 'Token', 'secret' => true, 'required' => true],
			'token_opt' => ['friendly_name' => 'Spare Token', 'method' => 'textbox_password', 'description' => 'Spare', 'secret' => true],
			'cert'      => ['friendly_name' => 'Certificate', 'method' => 'textarea', 'description' => 'PEM', 'secret' => true, 'long' => true],
			'notes'     => ['friendly_name' => 'Notes', 'method' => 'textarea', 'description' => 'Notes'],
			'verify'    => ['friendly_name' => 'Verify', 'method' => 'checkbox', 'description' => 'Verify', 'default' => 'on'],
		];
	}

	public function test(array $config) : array {
		return $this->testReturn;
	}

	public function resolve(array $config, string $reference) : array {
		return [true, 'resolved', ''];
	}
}

function __($text, ...$args) {
	return $args === [] ? $text : vsprintf($text, $args);
}

function __esc($text, ...$args) {
	return htmlspecialchars(__($text, ...$args), ENT_QUOTES, 'UTF-8');
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function html_escape_attr($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['cp_log'][] = $message;
}

function cacti_redirect(string $path, array $params = []) : never {
	throw new CredentialPageRedirect($path, $params);
}

function raise_message($id, $message = '', $level = 0, $title = null) {
	$GLOBALS['cp_messages'][$id] = [$message, $level];

	return true;
}

function set_default_action($default = '') {
	if (!isset($_REQUEST['action'])) {
		$_REQUEST['action'] = $default;
	}
}

function get_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $_REQUEST[$name] ?? $default;
}

function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	if (isset($_REQUEST[$name]) && $_REQUEST[$name] !== '' && filter_var($_REQUEST[$name], FILTER_VALIDATE_INT) === false) {
		throw new RuntimeException('Validation error for ' . $name);
	}

	return $_REQUEST[$name] ?? '';
}

function isset_request_var($name) {
	return isset($_REQUEST[$name]);
}

function isempty_request_var($name) {
	return empty($_REQUEST[$name]);
}

function input_validate_input_number($value, $name = '') {
	if (!is_numeric($value)) {
		throw new RuntimeException('Validation error for ' . $name);
	}
}

function validate_store_request_vars(array $filters, string $prefix = '') {
	$GLOBALS['cp_session_prefix'] = $prefix;

	foreach ($filters as $name => $filter) {
		if (!isset($_REQUEST[$name])) {
			$_REQUEST[$name] = $filter['default'];
		}
	}
}

function read_config_option($name, $force = false) {
	return $name === 'num_rows_table' ? 30 : '';
}

function sanitize_unserialize_selected_items($items) {
	if ($items == '') {
		return false;
	}
	$decoded = @unserialize(stripslashes($items), ['allowed_classes' => false]);

	if (!is_array($decoded)) {
		return false;
	}

	foreach ($decoded as $item) {
		if (!is_numeric($item)) {
			return false;
		}
	}

	return $decoded;
}

function cacti_encrypt_secret($plaintext) {
	if (!empty($GLOBALS['cp_encrypt_fails'])) {
		throw new RuntimeException('The secret key is missing');
	}

	return 'enc:' . base64_encode($plaintext);
}

function cacti_decrypt_secret($ciphertext) {
	return str_starts_with($ciphertext, 'enc:') ? base64_decode(substr($ciphertext, 4), true) : false;
}

// credentials_encryption_available() only asks whether cacti_encrypt_secret()
// exists, which it always does here; the probes switch it off explicitly.
function credentials_encryption_available() : bool {
	return empty($GLOBALS['cp_no_encryption']);
}

/** Answer one statement from the in-memory tables and record it. */
function cp_db(string $kind, string $sql, array $params = []) {
	$sql                 = preg_replace('/\s+/', ' ', trim($sql));
	$GLOBALS['cp_sql'][] = [$sql, $params];
	$tables              = &$GLOBALS['cp_tables'];

	if (preg_match('/^SELECT (\*|id, enabled|type|name|id) FROM (credentials|credential_providers) WHERE id = \?( FOR UPDATE)?$/', $sql, $match)) {
		$row = $tables[$match[2]][(int) $params[0]] ?? null;

		if (($match[3] ?? '') !== '' && !empty($GLOBALS['cp_provider_vanishes'])) {
			$row = null;
		}

		if ($row === null) {
			return $kind === 'cell' ? false : [];
		}

		if ($match[1] !== '*') {
			$row = array_intersect_key($row, array_flip(explode(', ', $match[1])));
		}

		return $kind === 'cell' ? reset($row) : $row;
	}

	if ($sql === 'SELECT COUNT(*) FROM credentials WHERE provider_id = ?') {
		return count(array_filter($tables['credentials'], fn ($row) => (int) $row['provider_id'] === (int) $params[0]));
	}

	if (preg_match('/^SELECT COUNT\(\*\) FROM (credentials|credential_providers)\b/', $sql, $match)) {
		return count($tables[$match[1]]);
	}

	if (str_starts_with($sql, 'SELECT c.*, ua.username AS owner, cp.name AS provider')) {
		$rows = [];

		foreach ($tables['credentials'] as $row) {
			$row['owner']    = $GLOBALS['cp_users'][$row['user_id']] ?? null;
			$row['provider'] = $tables['credential_providers'][$row['provider_id']]['name'] ?? null;
			$rows[]          = $row;
		}

		return $rows;
	}

	if (str_starts_with($sql, 'SELECT id, name, type, enabled FROM credential_providers WHERE enabled = \'on\' OR id = ?')) {
		return array_values(array_filter($tables['credential_providers'], fn ($row) => $row['enabled'] == 'on' || (int) $row['id'] === (int) $params[0]));
	}

	if (str_starts_with($sql, 'SELECT * FROM credential_providers ')) {
		return array_values($tables['credential_providers']);
	}

	if (preg_match('/^DELETE FROM (credentials|credential_providers) WHERE id = \?$/', $sql, $match)) {
		unset($tables[$match[1]][(int) $params[0]]);

		return true;
	}

	if (preg_match('/^UPDATE (credentials|credential_providers) SET enabled = \'(on|)\' WHERE id = \?$/', $sql, $match)) {
		if (isset($tables[$match[1]][(int) $params[0]])) {
			$tables[$match[1]][(int) $params[0]]['enabled'] = $match[2];
		}

		return true;
	}

	if (in_array($sql, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) {
		return true;
	}

	throw new RuntimeException('Unexpected statement: ' . $sql);
}

function db_fetch_row_prepared($sql, $params = [], $log = true) {
	return cp_db('row', $sql, $params);
}

function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true) {
	return cp_db('cell', $sql, $params);
}

function db_fetch_assoc_prepared($sql, $params = [], $log = true) {
	return cp_db('assoc', $sql, $params);
}

function db_execute($sql, $log = true) {
	return cp_db('execute', $sql);
}

function db_execute_prepared($sql, $params = [], $log = true) {
	return cp_db('execute', $sql, $params);
}

function sql_save($save, $table) {
	$GLOBALS['cp_saved'] = [$table, $save];

	if (!empty($GLOBALS['cp_save_fails'])) {
		return 0;
	}
	$id                                = (int) $save['id'] > 0 ? (int) $save['id'] : max([0, ...array_keys($GLOBALS['cp_tables'][$table])]) + 1;
	$GLOBALS['cp_tables'][$table][$id] = array_merge($GLOBALS['cp_tables'][$table][$id] ?? [], $save, ['id' => $id]);

	return $id;
}

function top_header() {
	print '<!-- top_header -->';
}

function bottom_footer() {
	print '<!-- bottom_footer -->';
}

function html_start_box($title = '', ...$args) {
	print "<table class='box' data-title='" . html_escape_attr($title) . "'>";
}

function html_end_box(...$args) {
	print '</table>';
}

function html_nav_bar($page, $max, $current, $per_page, $total, $columns, $label, ...$args) {
	return "<nav data-total='$total' data-per-page='$per_page' data-page='$current'>" . html_escape($label) . '</nav>';
}

function html_header_sort_checkbox($columns, $sort_column, $sort_direction, ...$args) {
	$GLOBALS['cp_columns'] = $columns;
}

function form_start($action, $id = '') {
	print "<form id='$id' action='$action'>";
}

function form_end() {
	print '</form>';
}

function form_alternate_row($id = '', ...$args) {
	print "<tr id='$id'>";
}

function form_selectable_cell($contents, $id, ...$args) {
	print "<td>$contents</td>";
}

function form_checkbox_cell($title, $id, ...$args) {
	print "<td><input type='checkbox' id='chk_$id' title='" . html_escape_attr($title) . "'></td>";
}

function form_end_row() {
	print '</tr>';
}

function draw_actions_dropdown($actions, ...$args) {
	$GLOBALS['cp_actions'] = $actions;
}

function draw_edit_form($form) {
	$GLOBALS['cp_form'] = $form;
}

function form_save_button($return, $type = 'save', $key = 'id', ...$args) {
	print "<!-- save button $return -->";
}

function form_continue_confirmation($form_data, $hook = '', $save = []) {
	$GLOBALS['cp_confirmation'] = $form_data;
}

/** The credential type registry exactly as include/global_arrays.php ships it. */
function cp_load_credential_types(string $root) : array {
	require cacti_fixture_source_region($root . '/include/global_arrays.php', '/^(\$credential_types = \[\n.*?^\];\n)/ms', '');

	return $credential_types;
}

/** Records a replication to the collectors instead of contacting them. */
function credentials_replicate_config() : void {
	$GLOBALS['cp_replicated'] = ($GLOBALS['cp_replicated'] ?? 0) + 1;
}

/** Load the credential library functions the pages call, unchanged. */
function cp_load_library(string $root) : void {
	foreach (['credentials_encrypt', 'credentials_try_encrypt', 'credentials_cross_field_error', 'credentials_decrypt', 'credentials_properties', 'credentials_secret_is_set', 'credentials_types', 'credentials_type_options', 'credentials_get_type'] as $function) {
		cacti_fixture_source_function($root . '/lib/credentials.php', $function, '');
	}

	foreach (['credentials_provider_registry', 'credentials_provider_driver', 'credentials_provider_type_options', 'credentials_provider_properties', 'credentials_provider_get', 'credentials_provider_options', 'credentials_provider_test', 'credentials_provider_validate_config'] as $function) {
		cacti_fixture_source_function($root . '/lib/credential_providers.php', $function, '');
	}
	$GLOBALS['credential_types']           = cp_load_credential_types($root);
	$GLOBALS['__credentials_test_drivers'] = [new CredentialPagesFakeProvider()];
	unset($GLOBALS['__credentials_provider_registry']);
}

/** Start a request: reset the recorders and set the method and variables. */
function cp_request(array $variables, string $method = 'POST') : void {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_REQUEST                  = $variables;
	$_POST                     = $method === 'POST' ? $variables : [];
	$_GET                      = $method === 'GET' ? $variables : [];

	foreach (['cp_messages', 'cp_sql', 'cp_log'] as $recorder) {
		$GLOBALS[$recorder] = [];
	}

	foreach (['cp_saved', 'cp_form', 'cp_confirmation', 'cp_columns', 'cp_actions'] as $recorder) {
		$GLOBALS[$recorder] = null;
	}

	foreach (['cp_encrypt_fails', 'cp_no_encryption', 'cp_save_fails', 'cp_provider_vanishes'] as $switch) {
		$GLOBALS[$switch] = false;
	}
}

/** Run a page function that must end in a redirect, and return the redirect. */
function cp_expect_redirect(callable $page) : CredentialPageRedirect {
	try {
		$page();
	} catch (CredentialPageRedirect $redirect) {
		return $redirect;
	}

	throw new RuntimeException('The page did not redirect');
}

/** Run a page function and return what it printed. */
function cp_capture(callable $page) : string {
	ob_start();

	try {
		$page();
	} finally {
		$output = ob_get_clean();
	}

	return $output;
}

function cp_assert(bool $ok, string $message) : void {
	if (!$ok) {
		throw new RuntimeException('Assertion failed: ' . $message);
	}
	$GLOBALS['cp_passed'] = ($GLOBALS['cp_passed'] ?? 0) + 1;
}

function cp_statements() : array {
	return array_column($GLOBALS['cp_sql'], 0);
}

/*
 * A whole request through an unchanged page runs in a child process of its
 * probe: the page declares its functions globally and some requests end with
 * exit.  The child starts in page-root, whose include/auth.php stands in for
 * the authentication boundary the page requires, and CACTI_PATH_LIBRARY points
 * at page-root/lib, whose credentials.php marks the library as required (the
 * probe has already loaded the real library functions).  At shutdown the
 * child prints what the request produced as JSON.
 */
function cp_page_begin(string $request, string $method) : void {
	cp_request(json_decode($request, true, 512, JSON_THROW_ON_ERROR), $method);
	$_SESSION['sess_user_id'] = 7;
	define('CACTI_PATH_LIBRARY', __DIR__ . '/page-root/lib');
	chdir(__DIR__ . '/page-root');
	ob_start();
	register_shutdown_function(static function () : void {
		$output   = ob_get_clean();
		$redirect = $GLOBALS['cp_page_redirect'] ?? null;

		print json_encode([
			'auth'         => $GLOBALS['cp_auth_entered'] ?? false,
			'library'      => $GLOBALS['cp_library_entered'] ?? false,
			'output'       => $output,
			'redirect'     => $redirect === null ? null : [$redirect->path, $redirect->params],
			'confirmation' => $GLOBALS['cp_confirmation'],
			'form'         => $GLOBALS['cp_form'] !== null,
		], JSON_THROW_ON_ERROR);
	});
}

/** Run one request through the whole page in a child process and return its report. */
function cp_run_page(string $probe, array $request, string $method) : array {
	$command = [PHP_BINARY, '-d', 'memory_limit=2G'];

	if (getenv('CACTI_PR_XDEBUG_EXTENSION')) {
		array_push($command, '-d', 'zend_extension=' . getenv('CACTI_PR_XDEBUG_EXTENSION'));
	}
	array_push($command, $probe, 'page', json_encode($request, JSON_THROW_ON_ERROR), $method);
	$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = stream_get_contents($pipes[1]);
	$errors  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	cp_assert(proc_close($process) === 0, 'the page request ' . json_encode($request) . " exits cleanly: $errors $output");
	$report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
	cp_assert($report['auth'] === true && $report['library'] === true, 'the page entered the authentication boundary and required the library');

	return $report;
}
