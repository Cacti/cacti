<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/DomainsLoginProcessHarness.php';

$authSource = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');

// --- GHSA-9ffc-rr2g-c8hh: Remote-User header gate ---

test('GHSA-9ffc-rr2g-c8hh: get_basic_auth_username checks auth_method before reading headers', function () use ($authSource) {
    // The fix gates all header reads behind a read_config_option('auth_method') == 2
    // check; without it any proxy can spoof arbitrary usernames.
    $start = strpos($authSource, 'function get_basic_auth_username(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 600);
    expect($body)->toContain("read_config_option('auth_method')");
});

test('GHSA-9ffc-rr2g-c8hh: auth_method guard compares against 2', function () use ($authSource) {
    $start = strpos($authSource, 'function get_basic_auth_username(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 600);
    // Must use != 2 (or == 2) to gate the Basic-Auth method specifically.
    expect($body)->toContain("read_config_option('auth_method') != 2");
});

test('GHSA-9ffc-rr2g-c8hh: function returns false when auth_method is not 2', function () use ($authSource) {
    $start = strpos($authSource, 'function get_basic_auth_username(');
    expect($start)->not->toBeFalse();

    // The guard block: if (read_config_option('auth_method') != 2) { return false; }
    // returnfalse is at ~336 chars into the function; use 400 to be safe.
    $body = substr($authSource, $start, 400);
    expect($body)->toContain('return false;');
});

test('GHSA-9ffc-rr2g-c8hh: header reads only appear after the auth_method gate', function () use ($authSource) {
    $start = strpos($authSource, 'function get_basic_auth_username(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 1200);

    $guardPos = strpos($body, "read_config_option('auth_method') != 2");

    // Use $_SERVER['...'] forms to skip the mention in the docblock comment.
    $remoteUserPos = strpos($body, "\$_SERVER['REMOTE_USER']");
    $phpAuthPos    = strpos($body, "\$_SERVER['PHP_AUTH_USER']");

    // Guard must exist and must come before every actual server-variable access.
    expect($guardPos)->not->toBeFalse();
    expect($remoteUserPos)->toBeGreaterThan($guardPos);
    expect($phpAuthPos)->toBeGreaterThan($guardPos);

    // The HTTP_-prefixed variants are forgeable request headers, not genuine
    // SAPI-set values; GHSA-qrm4-7q3w-qc3v removed them entirely.
    expect($body)->not->toContain("\$_SERVER['HTTP_REMOTE_USER']");
    expect($body)->not->toContain("\$_SERVER['HTTP_PHP_AUTH_USER']");
    expect($body)->not->toContain("\$_SERVER['HTTP_REDIRECT_REMOTE_USER']");
});

// --- GHSA-3jj2-v5ch-wmq5: LDAP realm boundary ---

test('GHSA-3jj2-v5ch-wmq5: a realm that is not an LDAP domain never signs a user in', function ($realm) {
    $result = cacti_test_run_domains_login_process_1_2(array(
        'request'       => array('realm' => $realm, 'login_password' => 'any'),
        'user_row'      => array('id' => 9, 'username' => 'attacker', 'realm' => $realm),
        'template_user' => 4,
        'template_row'  => array('id' => 4, 'username' => 'template'),
    ));

    // ldap_ok is the default, so only a refusal before the bind explains an error
    expect($result['error'])->toBeTrue()
        ->and($result['user'])->toBe(array())
        ->and($result['ldap_calls'])->toBe(0)
        ->and($result['copy_calls'])->toBe(0);
})->with(array(0, 1, 2, 3, 4, 999, 1000, 1002, -1));

test('GHSA-3jj2-v5ch-wmq5: a configured domain signs a user in only after the LDAP bind', function ($bind, $user) {
    $result = cacti_test_run_domains_login_process_1_2(array(
        'request'  => array('realm' => 1001, 'login_password' => 'any'),
        'ldap_ok'  => $bind,
        'user_row' => array('id' => 9, 'username' => 'attacker', 'realm' => 1001),
    ));

    expect($result['ldap_calls'])->toBe(2)
        ->and($result['error'])->toBe(!$bind)
        ->and($result['user'])->toBe($user);
})->with(array(
    'bind works'   => array(true, array('id' => 9, 'username' => 'attacker', 'realm' => 1001)),
    'bind refused' => array(false, array()),
));

// --- GHSA-2px8-gvmq-85f3: LDAP lockout call-site ---

test('GHSA-2px8-gvmq-85f3: only a refused password counts toward the lockout', function ($error_num, $lockouts) {
    $result = cacti_test_run_domains_login_process_1_2(array(
        'request'        => array('realm' => 1001, 'login_password' => 'wrong'),
        'ldap_ok'        => false,
        'auth_error_num' => $error_num,
    ));

    expect($result['error'])->toBeTrue()
        ->and($result['user'])->toBe(array())
        ->and($result['lockout_calls'])->toBe($lockouts);
})->with(array(
    'password refused'       => array(1, 1),
    'server does not answer' => array(2, 0),
));

test('GHSA-2px8-gvmq-85f3: error_text is not used in a numeric comparison inside domains_login_process', function () use ($authSource) {
    $start = strpos($authSource, 'function domains_login_process(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, strpos($authSource, "\n}\n", $start) - $start);
    // The pre-fix bug was 'error_text' == 1; that pattern must not exist.
    expect($body)->not->toContain("'error_text'] == 1");
});
