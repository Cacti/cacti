<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Saves an OpenID Connect provider through login_providers.php form_save()
 * against an in-memory database, and checks that turning Private Network or
 * an account linking setting on or off is written to the Cacti log with the
 * administrator's name, while a save that leaves them unchanged logs nothing.
 *
 * Usage: php OidcProviderSave.php
 *
 * This runs in its own process because it replaces the request helpers in
 * the Cacti\Auth namespace, where the provider classes resolve them first.
 */

namespace Cacti\Auth;

use RuntimeException;

$root = dirname(__DIR__, 4);
// Publishes Xdebug evidence to the changed-line gate, or to the request gate.
require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/tests/bootstrap-unit.php';
require $root . '/tests/Helpers/FakeMySQLPDO.php';
require $root . '/tests/Helpers/SourceSlice.php';

/**
 * Accept the request as a POST with a valid token.
 */
function csrf_require_post() : void {
}

/**
 * Tell whether the submitted form carries a field.
 *
 * @param string $name The field name.
 *
 * @return bool True when it was submitted.
 */
function isrv(string $name) : bool {
	return isset($GLOBALS['oidc_save_request'][$name]);
}

/**
 * Read a submitted field.
 *
 * @param string $name The field name.
 *
 * @return mixed The value, or '' when it was not submitted.
 */
function gnrv(string $name) : mixed {
	return $GLOBALS['oidc_save_request'][$name] ?? '';
}

/**
 * Accept a request field as already validated.
 *
 * @param string $name The field name.
 */
function gfrv(string $name) : void {
}

/**
 * Accept a form value as valid.
 *
 * @param mixed  $value      The submitted value.
 * @param string $name       The field name.
 * @param string $regex      The validation pattern.
 * @param bool   $allowNulls Whether blank is allowed.
 * @param int    $error      The error number.
 *
 * @return mixed The value unchanged.
 */
function form_input_validate(mixed $value, string $name, string $regex, bool $allowNulls, int $error) : mixed {
	return $value;
}

/**
 * Keep the stored secret, as a blank secret field does.
 *
 * @param string $name   The field name.
 * @param string $stored The stored value.
 *
 * @return string The stored value.
 */
function form_secret_value(string $name, string $stored) : string {
	return $stored;
}

/**
 * Report a form with no validation errors.
 *
 * @return bool Always false.
 */
function is_error_message() : bool {
	return false;
}

/**
 * Ignore the saved message.
 *
 * @param mixed ...$args The raise_message() arguments.
 */
function raise_message(mixed ...$args) : void {
	$GLOBALS['oidc_save_messages'][] = $args;
}

/**
 * A statement that fails on execute() when its SQL contains a marker, as a
 * statement stopped by MySQL's statement timeout (error 3024) would.
 */
final class OidcSaveFailingStatement extends \PDOStatement {
	/**
	 * Remember the marker.
	 *
	 * @param string $marker Text of the SQL that fails.
	 */
	protected function __construct(private string $marker) {
	}

	/**
	 * Fail when the SQL contains the marker, otherwise execute normally.
	 *
	 * @param array|null $params The bound values.
	 *
	 * @return bool The result.
	 */
	public function execute(?array $params = null) : bool {
		if (str_contains($this->queryString, $this->marker)) {
			// PDO itself sets the SQLSTATE as the code, which the constructor cannot.
			$failure            = new class('Query execution was interrupted, maximum statement execution time exceeded') extends \PDOException {
				protected $code = 'HY000';
			};
			$failure->errorInfo = ['HY000', 3024, 'Query execution was interrupted, maximum statement execution time exceeded'];

			throw $failure;
		}

		return parent::execute($params);
	}
}

/**
 * Ignore the redirect after the save.
 *
 * @param string $header The header line.
 */
function header(string $header) : void {
}

/**
 * Write the provider row and return its id as a string, as the real
 * sql_save() does, or false when the save is made to fail.
 *
 * @param array  $save  The row.
 * @param string $table The table name.
 * @param string $key   The key column.
 *
 * @return string|false The row id, or false when the row cannot be saved.
 */
function sql_save(array $save, string $table, string $key) : string|false {
	if (!empty($GLOBALS['oidc_save_fails'])) {
		return false;
	}

	$GLOBALS['oidc_save_database']->prepare('INSERT OR REPLACE INTO login_providers (id, name, parameters) VALUES (?, ?, ?)')
		->execute([(int) $save['id'], $save['name'], $save['parameters']]);

	// a new provider gets an id, its row is kept under 0 for the checks below
	return (string) ((int) $save['id'] ?: 9);
}

/**
 * Record log lines instead of writing them to the Cacti log.
 *
 * @param string $message The log message.
 * @param mixed  ...$rest The remaining cacti_log() arguments.
 */
function cacti_log(string $message, mixed ...$rest) : void {
	$GLOBALS['oidc_save_log'][] = $message;
}

$database = new \FakeMySQLPDO();
$database->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
$database->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, realm INTEGER, enabled TEXT DEFAULT 'on')");
$database->exec('CREATE TABLE login_providers (id INTEGER PRIMARY KEY, name TEXT, parameters TEXT)');
$database->exec('CREATE TABLE user_auth_identity_legacy (provider_id INTEGER, user_id INTEGER, PRIMARY KEY (provider_id, user_id))');
$database->exec("INSERT INTO user_auth (id, username, realm) VALUES (1, 'admin', 0), (2, 'template', 0), (5, 'olduser', 1004)");
$database_sessions["$database_hostname:$database_port:$database_default"] = $database;
$GLOBALS['oidc_save_database']                                            = $database;

cacti_fixture_source_function($root . '/login_providers.php', 'form_save', __NAMESPACE__);

$_SESSION[SESS_USER_ID] = 1;

/**
 * Save a provider with the given checkboxes ticked and return what was logged.
 *
 * @param array<int, string> $checked The checkbox fields to submit.
 * @param int                $id      The provider id, or 0 for a new provider.
 *
 * @return array<int, string> The log lines written by the save.
 */
function oidc_save_provider(array $checked, int $id = 4) : array {
	$GLOBALS['oidc_save_log']     = [];
	$GLOBALS['oidc_save_request'] = [
		'save_component_provider' => '1',
		'id'                      => $id,
		'type'                    => $GLOBALS['oidc_save_type'] ?? PROVIDER_TYPE_OPENID,
		'user_id'                 => 2,
		'name'                    => 'Corporate IdP',
		'client_id'               => 'cacti',
		'discovery_url'           => 'https://idp.corp.test',
	] + array_fill_keys($checked, 'on');

	form_save();

	return $GLOBALS['oidc_save_log'];
}

$stored = static fn () : string => (string) (json_decode((string) $database->query('SELECT parameters FROM login_providers WHERE id = 4')->fetchColumn(), true)['private_network'] ?? 'missing');

$line = static fn (string $state, string $label) : string => "SECURITY: User 'admin' turned $state '$label' for Login Provider 'Corporate IdP' (id 4)";

$checks = [
	'a new provider saved with all off logs nothing'       => oidc_save_provider([])                                         === [] && $stored() === '',
	'turning Private Network on is logged'                 => oidc_save_provider(['oidc_private_network'])                   === [$line('on', 'Allow a Private Network Address')] && $stored() === 'on',
	'saving it unchanged logs nothing'                     => oidc_save_provider(['oidc_private_network'])                   === [],
	'turning it off and the linking settings on logs each' => oidc_save_provider(['oidc_link_legacy', 'oidc_link_existing']) === [
		$line('off', 'Allow a Private Network Address'),
		$line('on', 'Link Accounts Created Before Identity Linking'),
		$line('on', 'Link Existing Accounts'),
	] && $stored() === '' && $database->query('SELECT provider_id, user_id FROM user_auth_identity_legacy')->fetchAll(\PDO::FETCH_NUM) === [[4, 5]],
];

// Turning legacy linking on again while its accounts cannot be recorded tells
// the administrator instead of reporting a plain save.
oidc_save_provider([]);
$database->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [OidcSaveFailingStatement::class, ['INSERT INTO user_auth_identity_legacy']]);
$GLOBALS['oidc_save_messages'] = [];
oidc_save_provider(['oidc_link_legacy']);
$database->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
$failureMessages = $GLOBALS['oidc_save_messages'];

// A provider saved for the first time cannot turn legacy linking on: accounts
// left in its realm would belong to a deleted provider that had its id.
$database->exec("INSERT INTO user_auth (id, username, realm) VALUES (6, 'leftover', 1000)");
$GLOBALS['oidc_save_messages'] = [];
oidc_save_provider(['oidc_link_legacy'], 0);
$newMessages = $GLOBALS['oidc_save_messages'];
$checks['a new provider is saved with legacy linking off'] = (json_decode((string) $database->query('SELECT parameters FROM login_providers WHERE id = 0')->fetchColumn(), true)['link_legacy'] ?? null) === ''
	&& (int) $database->query('SELECT COUNT(*) FROM user_auth_identity_legacy WHERE provider_id = 0')->fetchColumn()                                                                                        === 0;

$GLOBALS['oidc_save_fails']    = true;
$GLOBALS['oidc_save_messages'] = [];
$failedLog                     = oidc_save_provider(['oidc_private_network']);
unset($GLOBALS['oidc_save_fails']);
$checks['a provider that cannot be saved shows the save error and logs no change'] = $GLOBALS['oidc_save_messages'] === [[2]] && $failedLog === [];

$checks['a new provider saved with legacy linking ticked says when it can be turned on'] = cacti_sizeof($newMessages) === 2
	&& $newMessages[0][0] === 1
	&& $newMessages[1][0] === 'oidc_link_legacy'
	&& str_contains($newMessages[1][1], 'after the Login Provider has been created')
	&& ($newMessages[1][2] ?? null) === MESSAGE_LEVEL_WARN;

$GLOBALS['oidc_save_messages'] = [];
oidc_save_provider([], 0);
$checks['a new provider saved without it shows the plain message'] = $GLOBALS['oidc_save_messages'] === [[1]];

$GLOBALS['oidc_save_messages'] = [];
$GLOBALS['oidc_save_type']     = PROVIDER_TYPE_LDAP;
oidc_save_provider(['oidc_link_legacy'], 0);
unset($GLOBALS['oidc_save_type']);
$checks['a new provider of another type shows the plain message'] = $GLOBALS['oidc_save_messages'] === [[1]];

$GLOBALS['oidc_save_messages'] = [];
oidc_save_provider([]);
oidc_save_provider(['oidc_link_legacy']);
$checks['turning it on for an existing provider shows the plain message'] = $GLOBALS['oidc_save_messages'] === [[1], [1]];

$checks['a failure to record the accounts is shown as an error'] = cacti_sizeof($failureMessages) === 1
	&& $failureMessages[0][0]                                                                        === 'oidc_link_legacy'
	&& ($failureMessages[0][2] ?? null)                                                              === MESSAGE_LEVEL_ERROR;

foreach ($checks as $expectation => $held) {
	if (!$held) {
		throw new RuntimeException('form_save(): ' . $expectation . '.');
	}
}

print json_encode(['passed' => count($checks)]);
