<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

$repoRoot     = dirname(__DIR__, 4);
$ldapSource   = file_get_contents($repoRoot . '/lib/ldap.php');
$authSource   = file_get_contents($repoRoot . '/lib/auth.php');
$domainSource = file_get_contents($repoRoot . '/login_providers.php');

test('login_providers_login_process does not interpolate LDAP error_text into the login page', function () use ($authSource) {
	$start = strpos($authSource, 'function login_providers_login_process(');
	$body  = substr($authSource, $start, 9000);

	expect($body)->not->toContain("__('LDAP Search Error: %s'");
	expect($body)->not->toContain("__('Access Denied!  LDAP Error: %s'");
});

test('login_providers_login_process locks out via auth_process_lockout on failure', function () use ($authSource) {
	$start = strpos($authSource, 'function login_providers_login_process(');
	$body  = substr($authSource, $start, 9000);

	expect($body)->toContain('auth_process_lockout($username, $realm);');
});

test('login_providers_login_process fails when authenticated but the provider has no template and no user', function () use ($authSource) {
	$start = strpos($authSource, 'function login_providers_login_process(');
	$body  = substr($authSource, $start, 9000);

	expect($body)->toContain('Provider template is not configured');
});

test('Authenticate restores the Cacti handler on an empty password', function () use ($ldapSource) {
	$start = strpos($ldapSource, 'function Authenticate()');
	$body  = substr($ldapSource, $start, 8000);
	$empty = strpos($body, "password == ''");

	expect($empty)->not->toBeFalse();
	expect(substr($body, $empty, 400))->toContain('RestoreCactiHandler');
});

test('Getcn restores the Cacti handler on bind-only mode', function () use ($ldapSource) {
	$start = strpos($ldapSource, 'function Getcn()');
	$body  = substr($ldapSource, $start, 4000);
	$mode  = strpos($body, 'mode == 0');

	expect($mode)->not->toBeFalse();
	expect(substr($body, $mode, 400))->toContain('RestoreCactiHandler');
});

test('Getcn distinguishes no user from many users', function () use ($ldapSource) {
	$start = strpos($ldapSource, 'function Getcn()');
	$body  = substr($ldapSource, $start, 5000);

	expect($body)->toContain('LdapError::SearchFoundNoUser)');
	expect($body)->toContain('LdapError::SearchFoundMultiUser)');
});

test('username group membership looks the entry up by the name used for the bind', function () use ($ldapSource) {
	$start = strpos($ldapSource, 'function ResolveGroupMemberDn(');
	$body  = substr($ldapSource, $start, 3000);

	expect($body)->toContain("cacti_ldap_filter(\$template, ['dn' => \$this->dn, 'account' => \$account])");
	expect($body)->not->toContain('userPrincipalName=\' . $filter_dn');
});

test('isUserInLDAPGroup routes the nested-group filter through cacti_ldap_filter', function () use ($ldapSource) {
	$start = strpos($ldapSource, 'function isUserInLDAPGroup(');
	$body  = substr($ldapSource, $start, 800);

	expect($body)->toContain('cacti_ldap_filter(');
	expect($body)->not->toContain('distinguishedName=$ldapUser');
});

test('bind timeout is gated on LDAP_OPT_TIMEOUT', function () use ($ldapSource) {
	expect($ldapSource)->toContain("defined('LDAP_OPT_TIMEOUT')");
});

test('new LDAP domains demand a valid TLS certificate', function () use ($domainSource) {
	expect($domainSource)->toContain("'default'       => LDAP_OPT_X_TLS_DEMAND");
	expect($domainSource)->not->toContain("'default'       => LDAP_OPT_X_TLS_NEVER");
});
