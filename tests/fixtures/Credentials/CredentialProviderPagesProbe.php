<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\CredentialProviderPages;

/*
 * Request coverage probe for credential_providers.php.  The page's dispatch
 * block and its functions are loaded unchanged and driven through the save,
 * bulk action, list, edit and connection test requests a browser sends,
 * against an in-memory provider store.  The connection test ends its request
 * with exit, so each of its cases runs in a child process of this probe.
 */

require_once __DIR__ . '/CredentialPagesStubs.php';

$root = dirname(__DIR__, 3);
$page = $root . '/credential_providers.php';

\cp_load_library($root);

foreach (['form_save', 'form_actions', 'provider_ajax_test', 'provider_list', 'provider_edit'] as $function) {
	\cacti_fixture_source_function($page, $function, __NAMESPACE__);
}
$dispatch = \cacti_fixture_source_region($page, '/^(\$actions = \[\n.*?^\}\n)/ms', __NAMESPACE__);

function seed() : void {
	$secret               = fn (string $value) => 'enc:' . base64_encode($value);
	$GLOBALS['cp_tables'] = [
		'credential_providers' => [
			1 => ['id' => 1, 'name' => 'Vault <prod>', 'description' => 'main <b>', 'type' => 'fakestore', 'enabled' => 'on', 'properties' => json_encode(['endpoint' => 'https://vault', 'mode' => 'b', 'token' => $secret('root-token'), 'token_opt' => $secret('spare'), 'cert' => $secret('PEM'), 'notes' => 'n', 'verify' => '']), 'create_date' => '2026-01-01', 'last_updated' => '2026-01-01'],
			2 => ['id' => 2, 'name' => 'Spare', 'description' => '', 'type' => 'fakestore', 'enabled' => '', 'properties' => '', 'create_date' => '2026-01-01', 'last_updated' => '2026-01-01'],
			3 => ['id' => 3, 'name' => 'Orphan', 'description' => '', 'type' => 'removed_driver', 'enabled' => 'on', 'properties' => '', 'create_date' => '2026-01-01', 'last_updated' => '2026-01-01'],
		],
		'credentials' => [
			1 => ['id' => 1, 'name' => 'Vaulted', 'type' => 'userpass', 'provider_id' => 1, 'enabled' => 'on', 'properties' => ''],
		],
	];
}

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

/** The connection test prints its JSON answer and ends the request. */
function ajax(string $method, string $id) : array {
	$report = \cp_run_page(__FILE__, ['action' => 'ajax_test', 'id' => $id], $method);

	return json_decode($report['output'], true, 512, JSON_THROW_ON_ERROR);
}

/** POST the edit form with the given fields; null drops a field. */
function save(array $fields, array $switches = []) : \CredentialPageRedirect {
	seed();
	\cp_request(array_filter(array_merge(['save_component_provider' => '1', 'id' => '0', 'name' => 'New', 'description' => 'd', 'type' => 'fakestore', 'enabled' => 'on'], $fields), fn ($value) => $value !== null));

	foreach ($switches as $switch) {
		$GLOBALS[$switch] = true;
	}

	return \cp_expect_redirect(fn () => form_save());
}

function refused(\CredentialPageRedirect $redirect, string $message, array $params) : void {
	\cp_assert(isset($GLOBALS['cp_messages'][$message]) && $GLOBALS['cp_messages'][$message][1] === MESSAGE_LEVEL_ERROR, "$message is raised as an error");
	\cp_assert($redirect->path === 'credential_providers.php' && $redirect->params === $params, "$message returns to " . json_encode($params) . ', not ' . json_encode($redirect->params));
	\cp_assert($GLOBALS['cp_saved'] === null, "$message saves nothing");
}

function saved() : array {
	\cp_assert(isset($GLOBALS['cp_messages']['prov_saved']), 'the save is reported');

	return $GLOBALS['cp_saved'][1] + ['props' => json_decode($GLOBALS['cp_saved'][1]['properties'], true)];
}

// The page dispatch routes every action; it also defines the bulk $actions.
foreach (['' => 'provider_list', 'edit' => 'provider_edit'] as $action => $expected) {
	seed();
	\cp_request($action === '' ? [] : ['action' => $action], 'GET');
	ob_start();
	require $dispatch;
	$html = ob_get_clean();
	\cp_assert(str_starts_with($html, '<!-- top_header -->') && str_ends_with($html, '<!-- bottom_footer -->') && ($expected === 'provider_list' ? str_contains($html, 'applyFilter') : $GLOBALS['cp_form'] !== null), "the default dispatch renders $expected");
}

foreach (['save', 'actions'] as $action) {
	\cp_request(['action' => $action], 'GET');

	try {
		require $dispatch;

		throw new \RuntimeException("$action did not reach its handler");
	} catch (\CredentialPageRedirect $redirect) {
		\cp_assert($redirect->path === 'credential_providers.php' && $actions === [1 => 'Delete', 2 => 'Enable', 3 => 'Disable'], "the $action dispatch reaches its POST guard");
	}
}

$fake = ['endpoint' => 'https://store', 'mode' => 'b', 'token' => 't0k', 'token_confirm' => 't0k', 'cert' => 'PEM DATA', 'notes' => 'n', 'verify' => 'on'];

// Saving only accepts a POST of the edit form.
seed();
\cp_request(['save_component_provider' => '1', 'type' => 'fakestore'], 'GET');
\cp_assert(\cp_expect_redirect(fn () => form_save())->params === [] && $GLOBALS['cp_sql'] === [], 'a GET save is refused before any query');
\cp_request(['type' => 'fakestore']);
\cp_assert(\cp_expect_redirect(fn () => form_save())->params === [] && $GLOBALS['cp_sql'] === [], 'a POST without the form marker is refused');

refused(save(['type' => 'bogus', 'id' => '1']), 'prov_badtype', ['action' => 'edit', 'id' => '1']);
refused(save(['name' => ' '] + $fake), 'prov_noname', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);
refused(save($fake, ['cp_no_encryption']), 'prov_noenc', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);

// A new provider stores its secrets encrypted and constrains its drop-downs.
$GLOBALS['cp_replicated'] = 0;
$redirect = save(['mode' => 'zzz'] + $fake);
$row      = saved();
\cp_assert($redirect->params === ['action' => 'edit', 'id' => 4], 'a new provider opens its edit page');
\cp_assert(\cacti_decrypt_secret($row['props']['token']) === 't0k' && \cacti_decrypt_secret($row['props']['cert']) === 'PEM DATA' && !str_contains($row['properties'], 't0k'), 'secrets are stored encrypted');
\cp_assert($row['props']['mode'] === 'a' && $row['props']['endpoint'] === 'https://store' && !isset($row['props']['token_opt']) && $row['enabled'] === 'on', 'an undeclared mode falls back to its default');

\cp_assert($GLOBALS['cp_replicated'] === 1, 'a saved provider is replicated to the collectors');
refused(save(['token_confirm' => 'other'] + $fake), 'prov_mismatch', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);
\cp_assert($GLOBALS['cp_replicated'] === 1, 'a refused save replicates nothing');

// A blank secret keeps the stored one; clearing an optional one empties it.
save(['id' => '1', 'endpoint' => 'https://vault', 'token' => '', 'token_confirm' => '', 'cert' => '', 'token_opt_clear' => 'on', 'enabled' => null] + $fake);
$row = saved();
\cp_assert($row['props']['token'] === 'enc:' . base64_encode('root-token') && $row['props']['cert'] === 'enc:' . base64_encode('PEM') && !isset($row['props']['token_opt']) && $row['enabled'] === '', 'blank secrets are kept and the cleared one dropped');

refused(save(['id' => '1', 'token' => '', 'token_confirm' => '', 'token_clear' => 'on'] + $fake), 'prov_req_token', ['action' => 'edit', 'id' => '1', 'type' => 'fakestore']);

// A stored secret never follows the provider to a new destination: changing
// the endpoint with a secret left blank is refused, and re-entering every
// stored secret (or clearing the optional one) saves.
refused(save(['id' => '1', 'endpoint' => 'https://elsewhere', 'token' => '', 'token_confirm' => '', 'cert' => ''] + $fake), 'prov_reenter_token', ['action' => 'edit', 'id' => '1', 'type' => 'fakestore']);
save(['id' => '1', 'endpoint' => 'https://elsewhere', 'token' => 'n3w', 'token_confirm' => 'n3w', 'cert' => 'NEW PEM', 'token_opt_clear' => 'on'] + $fake);
$row = saved();
\cp_assert($row['props']['endpoint'] === 'https://elsewhere' && \cacti_decrypt_secret($row['props']['token']) === 'n3w' && \cacti_decrypt_secret($row['props']['cert']) === 'NEW PEM' && !isset($row['props']['token_opt']), 'secrets entered again with the new endpoint are saved');
refused(save(['token' => '', 'token_confirm' => ''] + $fake), 'prov_req_token', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);
refused(save($fake, ['cp_encrypt_fails']), 'prov_encfail', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);
refused(save(['endpoint' => ''] + $fake), 'prov_req_endpoint', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);
refused(save(['endpoint' => 'http://store'] + $fake), 'prov_invalid_endpoint', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);
refused(save(['notes' => "bad\xff"] + $fake), 'prov_encode', ['action' => 'edit', 'id' => null, 'type' => 'fakestore']);

// A provider switched to another type does not inherit the old secrets.
refused(save(['id' => '3', 'token' => '', 'token_confirm' => ''] + $fake), 'prov_req_token', ['action' => 'edit', 'id' => '3', 'type' => 'fakestore']);

$redirect = save($fake, ['cp_save_fails']);
\cp_assert(isset($GLOBALS['cp_messages']['prov_savefail']) && $redirect->params === ['action' => 'edit', 'id' => null, 'type' => 'fakestore'], 'a failed save is reported');

// Bulk actions: POST only; a provider still in use is never deleted.
seed();
\cp_request(['selected_items' => serialize([2]), 'drp_action' => '1'], 'GET');
\cp_expect_redirect(fn () => form_actions());
\cp_assert(isset($GLOBALS['cp_tables']['credential_providers'][2]) && $GLOBALS['cp_sql'] === [], 'a GET bulk action changes nothing');

seed();
\cp_request(['selected_items' => serialize([1, '2']), 'drp_action' => '1']);
$GLOBALS['cp_replicated'] = 0;
\cp_assert(\cp_expect_redirect(fn () => form_actions())->path === 'credential_providers.php', 'the delete returns to the list');
\cp_assert($GLOBALS['cp_replicated'] === 1, 'the bulk delete is replicated to the collectors once');
$providers = $GLOBALS['cp_tables']['credential_providers'];
\cp_assert(isset($providers[1]) && !isset($providers[2]) && isset($providers[3]), 'only the unused provider is deleted');
\cp_assert(isset($GLOBALS['cp_messages']['prov_inuse_1']) && $GLOBALS['cp_messages']['prov_inuse_1'][1] === MESSAGE_LEVEL_WARN && !isset($GLOBALS['cp_messages']['prov_inuse_2']), 'the provider in use is reported');
\cp_assert(array_values(array_filter(\cp_statements(), fn ($sql) => in_array($sql, ['START TRANSACTION', 'ROLLBACK', 'COMMIT'], true))) === ['START TRANSACTION', 'ROLLBACK', 'START TRANSACTION', 'COMMIT'], 'each delete runs in its own transaction');

foreach (['2' => 'on', '3' => ''] as $action => $enabled) {
	seed();
	\cp_request(['selected_items' => serialize([1, 2]), 'drp_action' => $action]);
	\cp_expect_redirect(fn () => form_actions());
	$providers = $GLOBALS['cp_tables']['credential_providers'];
	\cp_assert($providers[1]['enabled'] === $enabled && $providers[2]['enabled'] === $enabled && $providers[3]['enabled'] === 'on', "bulk action $action applies to exactly the selection");
}

seed();
\cp_request(['selected_items' => 'not serialized', 'drp_action' => '1']);
$GLOBALS['cp_replicated'] = 0;
\cp_expect_redirect(fn () => form_actions());
\cp_assert($GLOBALS['cp_sql'] === [] && $GLOBALS['cp_replicated'] === 0, 'an unreadable selection changes and replicates nothing');

\cp_request(['chk_1' => 'on', 'chk_404' => 'on', 'drp_action' => '1']);
form_actions();
$confirmation = $GLOBALS['cp_confirmation'];
\cp_assert($confirmation['general']['item_array'] === [1] && $confirmation['general']['item_list'] === '<li>Vault &lt;prod&gt;</li>', 'the confirmation lists existing selections escaped');
\cp_assert($confirmation['general']['page'] === 'credential_providers.php' && $confirmation['general']['actions'] === $actions && array_keys($confirmation['options']) === [1, 2, 3], 'the confirmation offers every bulk action');

// The list is filtered, sorted through the allow list and escaped.
seed();
\cp_request(['filter' => 'Va', 'sort_column' => 'bogus', 'sort_direction' => 'desc', 'rows' => '-1'], 'GET');
$html = \cp_capture(fn () => provider_list());
$list = $GLOBALS['cp_sql'][1];
\cp_assert(str_contains($list[0], 'WHERE (name LIKE ? OR description LIKE ?) ORDER BY name DESC LIMIT 0,3') && $list[1] === ['%Va%', '%Va%'], 'the list query is filtered and sorted by an allowed column');
\cp_assert(str_contains($html, 'Vault &lt;prod&gt;') && !str_contains($html, 'Vault <prod>') && str_contains($html, 'main &lt;b&gt;'), 'stored names are escaped');
\cp_assert(str_contains($html, '<td>Fake Store</td>') && str_contains($html, '<td>removed_driver</td>') && str_contains($html, '<td>Yes</td>') && str_contains($html, '<td>No</td>'), 'type and state columns are filled');
\cp_assert(str_contains($html, "<option value='-1' selected>") && substr_count($html, '<nav ') === 2 && $GLOBALS['cp_session_prefix'] === 'sess_credprov' && $GLOBALS['cp_actions'] === $actions, 'the filter keeps its selection and offers the bulk actions');

\cp_request(['sort_column' => 'last_updated', 'sort_direction' => 'ASC', 'rows' => '10', 'page' => '3'], 'GET');
\cp_capture(fn () => provider_list());
\cp_assert(str_contains($GLOBALS['cp_sql'][1][0], 'ORDER BY last_updated ASC LIMIT 20,10') && !str_contains($GLOBALS['cp_sql'][1][0], 'LIKE'), 'paging and sorting are applied without a filter');

$GLOBALS['cp_tables']['credential_providers'] = [];
\cp_request([], 'GET');
$html = \cp_capture(fn () => provider_list());
\cp_assert(str_contains($html, 'No Secret Providers Found') && substr_count($html, '<nav ') === 1, 'an empty list says so');

// The edit form never echoes a secret and follows type switches.
function edit(array $request) : array {
	seed();
	\cp_request($request, 'GET');
	$html = \cp_capture(fn () => provider_edit());

	return [$GLOBALS['cp_form']['fields'], $html];
}

$types = \credentials_provider_type_options();

[$fields, $html] = edit([]);
\cp_assert($fields['type']['value'] === array_key_first($types) && $fields['id']['value'] === 0 && str_contains($html, "data-title='Secret Provider [new]'") && !str_contains($html, "id='provider_test'"), 'a new provider starts with the first type and no test button');

[$fields, $html] = edit(['id' => '1']);
\cp_assert($fields['token']['secret'] === true && $fields['token']['value'] === 'stored' && $fields['token']['form_id'] === '1', 'a stored token is only noted');
\cp_assert(str_contains($fields['cert']['description'], 'A value is currently stored') && $fields['cert']['value'] === '' && $fields['cert']['textarea_rows'] === 8 && $fields['notes']['textarea_rows'] === 4, 'a stored certificate is described, not shown');
\cp_assert($fields['token_opt']['value'] === 'stored' && $fields['token_opt']['secret'] === true, 'the spare token is only noted');
\cp_assert($fields['verify']['value'] === '' && $fields['verify']['default'] === 'on' && $fields['mode']['value'] === 'b' && $fields['mode']['default'] === 'a' && $fields['endpoint']['max_length'] === 255, 'stored settings are shown');
\cp_assert(str_contains($fields['type']['description'], 'An in-memory store.') && str_contains($html, "id='provider_test'") && !str_contains($html, 'root-token') && !str_contains($html, 'enc:'), 'the type is described, the test offered and no secret printed');

[$fields] = edit(['id' => '2']);
\cp_assert(str_contains($fields['token']['description'], 'No value stored yet.') && $fields['verify']['value'] === 'on' && $fields['mode']['value'] === 'a', 'an unconfigured provider shows defaults');

[$fields] = edit(['id' => '404']);
\cp_assert($fields['id']['value'] === 0 && $fields['name']['value'] === '', 'an unknown id opens a new provider');

[$fields] = edit(['id' => '3']);
\cp_assert($fields['type']['value'] === array_key_first($types) && $fields['original_type']['value'] === 'removed_driver', 'a provider of a removed type opens with the first type');

foreach (array_keys($types) as $type) {
	[$fields] = edit(['id' => '1', 'type' => $type]);
	$expected = array_keys(\credentials_provider_driver($type)->configFields());
	\cp_assert($fields['type']['value'] === $type && array_slice(array_keys($fields), 4, count($expected)) === $expected, "the $type form lists its configuration fields");

	foreach (\credentials_provider_driver($type)->configFields() as $name => $field) {
		\cp_assert($type === 'fakestore' || empty($field['secret']) || $fields[$name]['value'] === '', "$type does not carry another type's $name over");
	}
}

// The connection test answers in JSON and only to a POST of a saved provider.
\cp_assert(ajax('GET', '1') === ['ok' => false, 'message' => 'Invalid request method.'], 'a GET connection test is refused');
\cp_assert(ajax('POST', '0') === ['ok' => false, 'message' => 'Save the provider before testing it.'], 'an unsaved provider is not tested');
\cp_assert(ajax('POST', '1') === ['ok' => true, 'message' => 'Reached the fake store'], 'a saved provider reports its test result');
\cp_assert(ajax('POST', '3') === ['ok' => false, 'message' => 'The provider could not be found or its type is unknown.'], 'a provider of a removed type cannot be tested');

// Whole requests through the unchanged page, from the authentication boundary on.
$report = \cp_run_page(__FILE__, [], 'GET');
\cp_assert(str_starts_with($report['output'], '<!-- top_header -->') && str_contains($report['output'], 'Vault &lt;prod&gt;') && str_ends_with($report['output'], '<!-- bottom_footer -->'), 'a plain request lists the providers');

$report = \cp_run_page(__FILE__, ['action' => 'edit', 'id' => '1'], 'GET');
\cp_assert($report['form'] && str_contains($report['output'], "id='provider_test'"), 'the edit action renders the form');

$report = \cp_run_page(__FILE__, ['action' => 'save'], 'GET');
\cp_assert($report['redirect'] === ['credential_providers.php', []] && $report['output'] === '', 'a GET save is refused by the page');

$report = \cp_run_page(__FILE__, ['action' => 'actions', 'chk_2' => 'on', 'drp_action' => '1'], 'POST');
\cp_assert($report['redirect'] === null && $report['confirmation']['general']['item_array'] === [2], 'a bulk action asks for confirmation and ends the request');

print json_encode(['passed' => $GLOBALS['cp_passed']], JSON_THROW_ON_ERROR) . "\n";
