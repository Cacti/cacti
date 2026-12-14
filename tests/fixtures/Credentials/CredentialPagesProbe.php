<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CredentialPages;

/*
 * Request coverage probe for credentials.php.  The page's dispatch block and
 * its functions are loaded unchanged and driven through the save, bulk
 * action, list and edit requests a browser sends, against an in-memory
 * credential store.  Every scenario asserts what the page stored, refused,
 * printed or redirected to; a failed assertion ends the probe with an error.
 */

require_once __DIR__ . '/CredentialPagesStubs.php';

$root = dirname(__DIR__, 3);
$page = $root . '/credentials.php';

\cp_load_library($root);

foreach (['form_save', 'form_actions', 'credentials_list', 'credentials_edit'] as $function) {
	\cacti_fixture_source_function($page, $function, __NAMESPACE__);
}
$dispatch = \cacti_fixture_source_region($page, '/^(\$actions = \[\n.*?^\}\n)/ms', __NAMESPACE__);

// A child process runs one whole request through the unchanged page.
if (($argv[1] ?? '') === 'page') {
	seed();
	\cp_page_begin($argv[2], $argv[3]);

	try {
		require $page;
	} catch (\CredentialPageRedirect $redirect) {
		$GLOBALS['cp_page_redirect'] = $redirect;
	}

	exit;
}

function seed() : void {
	$GLOBALS['cp_users']  = [3 => 'alice', 7 => 'admin'];
	$GLOBALS['cp_tables'] = [
		'credential_providers' => [
			1 => ['id' => 1, 'name' => 'Vault <prod>', 'description' => '', 'type' => 'fakestore', 'enabled' => 'on', 'properties' => '', 'last_updated' => '2026-01-01'],
			2 => ['id' => 2, 'name' => 'Retired', 'description' => '', 'type' => 'fakestore', 'enabled' => '', 'properties' => '', 'last_updated' => '2026-01-01'],
			3 => ['id' => 3, 'name' => 'Orphan', 'description' => '', 'type' => 'removed_driver', 'enabled' => 'on', 'properties' => '', 'last_updated' => '2026-01-01'],
		],
		'credentials' => [
			1 => ['id' => 1, 'name' => 'Router <a>', 'description' => 'core <b>', 'type' => 'userpass', 'provider_id' => 0, 'user_id' => 3, 'enabled' => 'on', 'properties' => json_encode(['username' => 'bob', 'password' => 'enc:' . base64_encode('old')]), 'last_updated' => '2026-02-01'],
			2 => ['id' => 2, 'name' => 'Switch', 'description' => '', 'type' => 'snmp_community', 'provider_id' => 0, 'user_id' => 3, 'enabled' => '', 'properties' => json_encode(['snmp_version' => '2', 'community' => 'enc:' . base64_encode('public'), 'write_community' => 'enc:' . base64_encode('private')]), 'last_updated' => '2026-02-01'],
			3 => ['id' => 3, 'name' => 'Vaulted', 'description' => '', 'type' => 'userpass', 'provider_id' => 1, 'user_id' => 0, 'enabled' => 'on', 'properties' => json_encode(['username' => 'svc', 'password' => 'kv/app#pw']), 'last_updated' => '2026-02-01'],
			4 => ['id' => 4, 'name' => 'Shell', 'description' => '', 'type' => 'ssh', 'provider_id' => 0, 'user_id' => 3, 'enabled' => 'on', 'properties' => json_encode(['username' => 'root', 'auth_method' => 'key', 'private_key' => 'enc:' . base64_encode('KEY')]), 'last_updated' => '2026-02-01'],
		],
	];
}

/** POST the edit form with the given fields; null drops a field. */
function save(array $fields, array $switches = []) : \CredentialPageRedirect {
	seed();
	\cp_request(array_filter(array_merge(['save_component_credential' => '1', 'id' => '0', 'name' => 'New', 'description' => 'd', 'enabled' => 'on'], $fields), fn ($value) => $value !== null));

	foreach ($switches as $switch) {
		$GLOBALS[$switch] = true;
	}

	return \cp_expect_redirect(fn () => form_save());
}

function refused(\CredentialPageRedirect $redirect, string $message, array $params) : void {
	\cp_assert(isset($GLOBALS['cp_messages'][$message]) && $GLOBALS['cp_messages'][$message][1] === MESSAGE_LEVEL_ERROR, "$message is raised as an error");
	\cp_assert($redirect->path === 'credentials.php' && $redirect->params === $params, "$message returns to " . json_encode($params) . ', not ' . json_encode($redirect->params));
	\cp_assert($GLOBALS['cp_saved'] === null, "$message saves nothing");
}

function saved() : array {
	\cp_assert(isset($GLOBALS['cp_messages']['cred_saved']), 'the save is reported');

	return $GLOBALS['cp_saved'][1] + ['props' => json_decode($GLOBALS['cp_saved'][1]['properties'], true)];
}

// The page dispatch routes every action; it also defines the bulk $actions.
foreach (['' => 'credentials_list', 'edit' => 'credentials_edit'] as $action => $expected) {
	seed();
	\cp_request($action === '' ? [] : ['action' => $action], 'GET');
	ob_start();
	require $dispatch;
	$html = ob_get_clean();
	\cp_assert(str_starts_with($html, '<!-- top_header -->') && str_ends_with($html, '<!-- bottom_footer -->') && ($expected === 'credentials_list' ? str_contains($html, 'applyFilter') : $GLOBALS['cp_form'] !== null), "the default dispatch renders $expected");
}

foreach (['save', 'actions'] as $action) {
	\cp_request(['action' => $action], 'GET');

	try {
		require $dispatch;

		throw new \RuntimeException("$action did not reach its handler");
	} catch (\CredentialPageRedirect $redirect) {
		\cp_assert($redirect->path === 'credentials.php' && $actions === [1 => 'Delete', 2 => 'Enable', 3 => 'Disable'], "the $action dispatch reaches its POST guard");
	}
}

$userpass = ['type' => 'userpass', 'username' => 'bob', 'password' => 'hunter2', 'password_confirm' => 'hunter2'];

// Saving only accepts a POST of the edit form.
seed();
\cp_request(['save_component_credential' => '1', 'type' => 'userpass'], 'GET');
$redirect = \cp_expect_redirect(fn () => form_save());
\cp_assert($redirect->params === [] && $GLOBALS['cp_sql'] === [], 'a GET save is refused before any query');

\cp_request(['type' => 'userpass']);
$redirect = \cp_expect_redirect(fn () => form_save());
\cp_assert($redirect->params === [] && $GLOBALS['cp_sql'] === [], 'a POST without the form marker is refused');

refused(save(['type' => 'bogus', 'id' => '1']), 'cred_badtype', ['action' => 'edit', 'id' => '1']);
refused(save($userpass + ['name' => '   ']), 'cred_noname', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
refused(save($userpass + ['provider_id' => '99']), 'cred_badprovider', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
refused(save($userpass + ['provider_id' => '2']), 'cred_disprovider', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
refused(save($userpass, ['cp_no_encryption']), 'cred_noenc', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);

// A new local credential stores the secret encrypted and stamps the owner.
$_SESSION['sess_user_id'] = 7;
$GLOBALS['cp_replicated'] = 0;
$redirect                 = save($userpass);
$row                      = saved();
\cp_assert($redirect->params === ['action' => 'edit', 'id' => 5], 'a new credential opens its edit page');
\cp_assert($row['props']['password'] !== 'hunter2' && \cacti_decrypt_secret($row['props']['password']) === 'hunter2', 'the password is stored encrypted');
\cp_assert(!str_contains($row['properties'], 'hunter2'), 'the plaintext never reaches the stored properties');
\cp_assert($row['user_id'] === 7 && $row['provider_id'] === 0 && $row['enabled'] === 'on' && $row['props']['username'] === 'bob', 'the new row carries owner, provider and fields');
\cp_assert(!in_array('START TRANSACTION', \cp_statements(), true), 'a local credential needs no provider lock');
\cp_assert($GLOBALS['cp_replicated'] === 1, 'a saved credential is replicated to the collectors');

refused(save(['password_confirm' => 'hunter3'] + $userpass), 'cred_mismatch', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
\cp_assert($GLOBALS['cp_replicated'] === 1, 'a refused save replicates nothing');

// A blank secret on an unchanged credential keeps the stored ciphertext and owner.
save(['id' => '1', 'password' => '', 'password_confirm' => '', 'enabled' => null] + $userpass);
$row = saved();
\cp_assert($row['props']['password'] === 'enc:' . base64_encode('old') && $row['user_id'] === 3 && $row['enabled'] === '', 'a blank password keeps the stored one and the owner');

// Clearing a required secret is refused; clearing an optional one empties it.
refused(save(['id' => '1', 'password' => '', 'password_confirm' => '', 'password_clear' => 'on'] + $userpass), 'cred_req_password', ['action' => 'edit', 'id' => '1', 'type' => 'userpass']);
save(['id' => '2', 'type' => 'snmp_community', 'snmp_version' => '9', 'community' => '', 'write_community' => '', 'write_community_clear' => 'on']);
$row = saved();
\cp_assert(!isset($row['props']['write_community']) && $row['props']['community'] === 'enc:' . base64_encode('public'), 'the optional secret is cleared and the required one kept');
\cp_assert($row['props']['snmp_version'] === '2', 'an undeclared drop-down value falls back to its default');

refused(save(['password' => '', 'password_confirm' => ''] + $userpass), 'cred_req_password', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
refused(save(['id' => '4', 'password' => '', 'password_confirm' => ''] + $userpass), 'cred_req_password', ['action' => 'edit', 'id' => '4', 'type' => 'userpass']);
refused(save($userpass, ['cp_encrypt_fails']), 'cred_encfail', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
\cp_assert(count($GLOBALS['cp_log']) === 1 && !str_contains($GLOBALS['cp_log'][0], 'hunter2'), 'the encryption failure is logged without the secret');
refused(save(['username' => ''] + $userpass), 'cred_req_username', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
refused(save(['type' => 'ssh', 'username' => 'root', 'auth_method' => 'key']), 'cred_cross', ['action' => 'edit', 'id' => null, 'type' => 'ssh']);
refused(save(['username' => "bad\xff"] + $userpass), 'cred_encode', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);

// A provider-backed credential stores the reference in clear under the provider lock.
save(['provider_id' => '1', 'password' => 'kv/db#pw', 'password_confirm' => null] + $userpass);
$row = saved();
\cp_assert($row['props']['password'] === 'kv/db#pw' && $row['provider_id'] === 1, 'the provider reference is stored as entered');
\cp_assert(array_values(array_intersect(\cp_statements(), ['START TRANSACTION', 'SELECT id, enabled FROM credential_providers WHERE id = ? FOR UPDATE', 'COMMIT'])) === ['START TRANSACTION', 'SELECT id, enabled FROM credential_providers WHERE id = ? FOR UPDATE', 'COMMIT'], 'the save runs under the provider row lock');

refused(save(['provider_id' => '1', 'password' => ''] + $userpass), 'cred_req_password', ['action' => 'edit', 'id' => null, 'type' => 'userpass', 'provider_id' => 1]);
refused(save(['provider_id' => '1', 'password' => 'kv/db#pw'] + $userpass, ['cp_provider_vanishes']), 'cred_provgone', ['action' => 'edit', 'id' => null, 'type' => 'userpass']);
\cp_assert(in_array('ROLLBACK', \cp_statements(), true), 'a provider removed before the lock rolls back');

$redirect = save($userpass, ['cp_save_fails']);
\cp_assert(isset($GLOBALS['cp_messages']['cred_savefail']) && $redirect->params === ['action' => 'edit', 'id' => null, 'type' => 'userpass'], 'a failed save is reported');

// Bulk actions: POST only, then delete, enable or disable the selection.
seed();
\cp_request(['selected_items' => serialize([1]), 'drp_action' => '1'], 'GET');
\cp_assert(\cp_expect_redirect(fn () => form_actions())->path === 'credentials.php' && isset($GLOBALS['cp_tables']['credentials'][1]), 'a GET bulk action changes nothing');

foreach (['1' => null, '2' => 'on', '3' => ''] as $action => $enabled) {
	seed();
	\cp_request(['selected_items' => serialize(['1', 2]), 'drp_action' => $action]);
	$GLOBALS['cp_replicated'] = 0;
	\cp_assert(\cp_expect_redirect(fn () => form_actions())->path === 'credentials.php', "bulk action $action returns to the list");
	$rows = $GLOBALS['cp_tables']['credentials'];
	\cp_assert($enabled === null ? !isset($rows[1]) && !isset($rows[2]) && isset($rows[3]) : $rows[1]['enabled'] === $enabled && $rows[2]['enabled'] === $enabled, "bulk action $action applies to exactly the selection");
	\cp_assert($GLOBALS['cp_replicated'] === 1, "bulk action $action is replicated to the collectors once");
}

seed();
\cp_request(['selected_items' => 'O:8:"stdClass":0:{}', 'drp_action' => '1']);
$GLOBALS['cp_replicated'] = 0;
\cp_expect_redirect(fn () => form_actions());
\cp_assert($GLOBALS['cp_sql'] === [] && $GLOBALS['cp_replicated'] === 0, 'an unreadable selection changes and replicates nothing');

\cp_request(['chk_1' => 'on', 'chk_404' => 'on', 'drp_action' => '1']);
form_actions();
$confirmation = $GLOBALS['cp_confirmation'];
\cp_assert($confirmation['general']['item_array'] === [1] && $confirmation['general']['item_list'] === '<li>Router &lt;a&gt;</li>', 'the confirmation lists existing selections escaped');
\cp_assert($confirmation['general']['page'] === 'credentials.php' && $confirmation['general']['actions'] === $actions && array_keys($confirmation['options']) === [1, 2, 3], 'the confirmation offers every bulk action');

// The list is filtered, sorted through the allow list and escaped.
seed();
\cp_request(['filter' => 'Rou', 'type' => 'userpass', 'sort_column' => 'bogus', 'sort_direction' => 'desc', 'rows' => '-1'], 'GET');
$html = \cp_capture(fn () => credentials_list());
$list = $GLOBALS['cp_sql'][1];
\cp_assert(str_contains($list[0], 'WHERE (c.name LIKE ? OR c.description LIKE ?) AND c.type = ?') && str_contains($list[0], 'ORDER BY c.name DESC LIMIT 0,4') && $list[1] === ['%Rou%', '%Rou%', 'userpass'], 'the list query is filtered and sorted by an allowed column');
\cp_assert(str_contains($html, 'Router &lt;a&gt;') && !str_contains($html, 'Router <a>') && str_contains($html, 'core &lt;b&gt;'), 'stored names are escaped');
\cp_assert(str_contains($html, 'Vault &lt;prod&gt;') && str_contains($html, 'Local Database') && str_contains($html, 'alice') && str_contains($html, 'N/A'), 'provider and owner columns are filled');
\cp_assert(str_contains($html, "<option value='userpass' selected>") && str_contains($html, "<option value='-1' selected>") && substr_count($html, '<nav ') === 2, 'the filter keeps its selection and the pager shows twice');
\cp_assert($GLOBALS['cp_session_prefix'] === 'sess_cred' && $GLOBALS['cp_actions'] === $actions && isset($GLOBALS['cp_columns']['provider']), 'the list stores its filter and offers the bulk actions');

\cp_request(['type' => 'bogus', 'sort_column' => 'owner', 'sort_direction' => 'ASC', 'rows' => '10', 'page' => '2'], 'GET');
\cp_capture(fn () => credentials_list());
\cp_assert(str_contains($GLOBALS['cp_sql'][1][0], 'ORDER BY owner ASC LIMIT 10,10') && !str_contains($GLOBALS['cp_sql'][1][0], 'c.type = ?'), 'an unknown type is not filtered and paging is applied');

$GLOBALS['cp_tables']['credentials'] = [];
\cp_request([], 'GET');
$html = \cp_capture(fn () => credentials_list());
\cp_assert(str_contains($html, 'No Credentials Found') && substr_count($html, '<nav ') === 1, 'an empty list says so');

// The edit form never echoes a secret and follows type and provider switches.
function edit(array $request) : array {
	seed();
	\cp_request($request, 'GET');
	$html = \cp_capture(fn () => credentials_edit());

	return [$GLOBALS['cp_form']['fields'], $html];
}

[$fields, $html] = edit([]);
\cp_assert($fields['type']['value'] === array_key_first(\credentials_type_options()) && $fields['id']['value'] === 0 && str_contains($html, "data-title='Credential [new]'"), 'a new credential starts with the first type');
\cp_assert(str_contains($html, 'credentialsInitTypeWarning();') && str_contains($html, "nonce='probe'"), 'the type warning script is emitted');

[$fields, $html] = edit(['id' => '1']);
\cp_assert($fields['password']['secret'] === true && $fields['password']['value'] === 'stored' && $fields['password']['form_id'] === 1, 'a stored password is only noted');
\cp_assert(!str_contains($html, 'enc:') && !str_contains(json_encode($fields), 'enc:'), 'the stored password is never printed');
\cp_assert($fields['username']['value'] === 'bob' && $fields['provider_id']['value'] === 0 && str_contains($html, 'Credential [edit: Router'), 'the stored values are shown');

[$fields] = edit(['id' => '4']);
\cp_assert(str_contains($fields['private_key']['description'], 'A value is currently stored') && $fields['private_key']['textarea_rows'] === 6, 'a stored key is described, not shown');
\cp_assert(str_contains($fields['passphrase']['description'], 'No value stored yet.') && $fields['auth_method']['default'] === 'password' && $fields['port']['value'] === '22', 'unset secrets and defaults are shown');

[$fields] = edit(['id' => '404']);
\cp_assert($fields['id']['value'] === 0 && $fields['name']['value'] === '', 'an unknown id opens a new credential');

[$fields] = edit(['id' => '1', 'type' => 'ssh']);
\cp_assert($fields['type']['value'] === 'ssh' && $fields['username']['value'] === '' && $fields['original_type']['value'] === 'userpass', 'a type switch drops the stored values');

[$fields] = edit(['id' => '1', 'provider_id' => '1']);
\cp_assert($fields['password']['method'] === 'textbox' && $fields['password']['value'] === '' && $fields['password']['max_length'] === 1024, 'a provider switch renders an empty reference box');
\cp_assert(str_contains($fields['password']['friendly_name'], '(Fake Path) *') && str_contains($fields['password']['description'], 'kv/app#key'), 'the reference box uses the driver label and hint');

[$fields] = edit(['id' => '3']);
\cp_assert($fields['password']['value'] === 'kv/app#pw' && $fields['provider_id']['value'] === 1, 'a stored reference is shown in clear');

[$fields] = edit(['id' => '1', 'provider_id' => '55']);
\cp_assert($fields['provider_id']['value'] === 0 && $fields['password']['method'] === 'textbox_password', 'an unknown provider falls back to the local store');

[$fields] = edit(['id' => '1', 'provider_id' => '3']);
\cp_assert(str_contains($fields['password']['friendly_name'], '(reference)'), 'a provider without a driver uses the generic label');

// Whole requests through the unchanged page, from the authentication boundary on.
$report = \cp_run_page(__FILE__, [], 'GET');
\cp_assert(str_starts_with($report['output'], '<!-- top_header -->') && str_contains($report['output'], 'Router &lt;a&gt;') && str_ends_with($report['output'], '<!-- bottom_footer -->'), 'a plain request lists the credentials');

$report = \cp_run_page(__FILE__, ['action' => 'edit', 'id' => '1'], 'GET');
\cp_assert($report['form'] && str_contains($report['output'], 'credentialsInitTypeWarning();'), 'the edit action renders the form');

$report = \cp_run_page(__FILE__, ['action' => 'save'], 'GET');
\cp_assert($report['redirect'] === ['credentials.php', []] && $report['output'] === '', 'a GET save is refused by the page');

$report = \cp_run_page(__FILE__, ['action' => 'actions', 'chk_1' => 'on', 'drp_action' => '2'], 'POST');
\cp_assert($report['redirect'] === null && $report['confirmation']['general']['item_array'] === [1] && $report['confirmation']['general']['actions'][2] === 'Enable', 'a bulk action asks for confirmation and ends the request');

$report = \cp_run_page(__FILE__, ['action' => 'actions', 'selected_items' => serialize([1]), 'drp_action' => '3'], 'POST');
\cp_assert($report['redirect'] === ['credentials.php', []], 'a confirmed bulk action returns to the list');

print json_encode(['passed' => $GLOBALS['cp_passed']], JSON_THROW_ON_ERROR) . "\n";
