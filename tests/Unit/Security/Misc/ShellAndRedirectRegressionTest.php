<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/**
 * Regression guards: ensure no backsliding on security hardening.
 * These run on every PR merge to develop.
 */

test('Regression: lib/ping.php does not use bare shell_exec with string concat', function () {
	$contents = file_get_contents(dirname(__DIR__, 4) . '/lib/ping.php');
	expect($contents)->not->toContain("shell_exec(cacti_escapeshellarg(\$fping) . '-q'");
});

test('Regression: scripts/sql.php does not pass password in argv', function () {
	$contents = file_get_contents(dirname(__DIR__, 4) . '/scripts/sql.php');
	expect($contents)->not->toContain("'-p' . cacti_escapeshellarg(\$database_password)");
	expect($contents)->not->toContain("'-p' . \$database_password");
});

test('Regression: lib/html_tree.php does not use bare RLIKE string concat', function () {
	$contents = file_get_contents(dirname(__DIR__, 4) . '/lib/html_tree.php');
	expect($contents)->not->toMatch("/RLIKE '\" \. grv/");
	expect($contents)->not->toMatch('/RLIKE \'" \. grv/');
});

test('Regression: aggregate_graphs.php starts every redirect with a fixed path', function () {
	$contents = file_get_contents(dirname(__DIR__, 4) . '/aggregate_graphs.php');

	preg_match_all("/header\\('Location: ([^;]+);/", $contents, $redirects);

	// A redirect that starts with a variable could leave the site, so the one that does is checked first.
	expect($redirects[1])->not->toBeEmpty()
		->each->toMatch('/^(\' \. (CACTI_PATH_URL|\$referer\))|aggregate_graphs\.php)/');
	expect($contents)->toContainInOrder("\$referer = validate_redirect_url(\$_SERVER['HTTP_REFERER'] ?? '', 'aggregate_graphs.php');", "header('Location: ' . \$referer);");
});

test('Regression: auth_changepassword.php uses validate_redirect_url', function () {
	$contents = file_get_contents(dirname(__DIR__, 4) . '/auth_changepassword.php');
	expect($contents)->toContain('validate_redirect_url(');
	expect($contents)->not->toContain("? \$_ref : 'index.php'");
});
