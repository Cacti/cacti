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

require_once CACTI_PATH_LIBRARY . '/csrf.php';

mutates(CactiCsrfGuard::class);

use Cacti\Csrf\SessionSecretStore;
use Cacti\Csrf\TokenManager;

/*
 * The rewriter is the contract third-party plugins depend on: they never opt
 * in, they just get a hidden field and a patched XHR.  These assertions pin
 * the field name, the JS globals and the script tag, because changing any of
 * them silently breaks every plugin that posts.
 */
function csrf_test_rewrite_guard() : CactiCsrfGuard {
	$_SESSION = [];

	$guard = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()), true);

	$guard->setScriptUrl('/cacti/include/js/csrf.js');

	return $guard;
}

test('a POST form gets the hidden token field', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer("<html><head></head><body><form method='post'></form></body></html>");

	expect($out)->toContain("name='__csrf_magic'");
	expect($out)->toMatch('#<form[^>]*>\s*<input#');
});

test('a GET form is left alone', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer("<html><head></head><body><form method='get'></form></body></html>");

	/*
	 * The head script is injected unconditionally (it also serves pages
	 * whose only POST comes from AJAX, with no <form> at all), so it
	 * legitimately carries the field name.  What must NOT happen is the
	 * hidden field landing inside the GET form itself.
	 */
	expect($out)->not->toContain("name='__csrf_magic'");
});

test('the JS globals and script tag are injected into head', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer('<html><head></head><body></body></html>');

	expect($out)->toContain('var csrfMagicToken');
	expect($out)->toContain('var csrfMagicName');
	expect($out)->toContain('/cacti/include/js/csrf.js');
	expect($out)->toContain('CsrfMagic.end();');
});

/*
 * The JS globals sit inside a <script> string literal, a context
 * htmlspecialchars() does not protect.  json_encode() is what makes the
 * token correct by construction there.  token() re-mints a new random
 * encoding on every call (BREACH mitigation), so the embedded value is
 * pulled back out of the rendered output rather than compared against a
 * second, necessarily different call to token().
 */
test('the JS globals are valid JavaScript string literals carrying the right values', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer('<html><head></head><body></body></html>');

	preg_match('#var csrfMagicToken = "([^"]+)";#', $out, $matches);

	expect($matches)->toHaveCount(2);
	expect($guard->validate($matches[1]))->toBeTrue();
	expect($out)->toContain('var csrfMagicName = "__csrf_magic";');
});

test('a non-HTML buffer is returned untouched', function () {
	$guard  = csrf_test_rewrite_guard();
	$buffer = '{"error":"csrf_timeout"}';

	expect($guard->rewriteBuffer($buffer))->toBe($buffer);
});

test('the frame breaker is not injected', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer('<html><head></head><body></body></html>');

	expect($out)->not->toContain('top.location.href');
});

test('a nonce is emitted on injected scripts when one is set', function () {
	$guard = csrf_test_rewrite_guard();
	$guard->setNonce('abc123');

	$out = $guard->rewriteBuffer('<html><head></head><body></body></html>');

	expect($out)->toContain('nonce="abc123"');
});

test('no nonce attribute appears when none is set', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer('<html><head></head><body></body></html>');

	expect($out)->not->toContain('nonce=');
});

test('a guard without a script URL only decorates POST forms', function () {
	$_SESSION = [];

	$guard   = new CactiCsrfGuard(new TokenManager(new SessionSecretStore()), true);
	$out     = $guard->rewriteBuffer("<html><head></head><body><form method='post'></form></body></html>");

	expect($out)->toContain("name='__csrf_magic'")
		->and($out)->not->toContain('CsrfMagic.end()');
});

test('the end hook is appended when an HTML chunk has no closing body', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer('<html><head></head><main>content</main>');

	expect($out)->toEndWith('<script type="text/javascript">CsrfMagic.end();</script>');
});

test('a disabled guard does not rewrite', function () {
	$guard  = new CactiCsrfGuard(null, false);
	$buffer = "<html><head></head><body><form method='post'></form></body></html>";

	expect($guard->rewriteBuffer($buffer))->toBe($buffer);
});

test('the hidden field and the JS global carry different masks of valid tokens', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer("<html><head></head><body><form method='post'></form></body></html>");

	preg_match('#name=\'__csrf_magic\' value="([^"]+)"#', $out, $field);
	preg_match('#var csrfMagicToken = "([^"]+)";#', $out, $global);

	expect($field)->toHaveCount(2)
		->and($global)->toHaveCount(2)
		->and($field[1])->not->toBe($global[1])
		->and($guard->validate($field[1]))->toBeTrue()
		->and($guard->validate($global[1]))->toBeTrue();
});

test('a later chunk of an HTML response is still decorated', function () {
	$guard = csrf_test_rewrite_guard();
	$guard->rewriteBuffer('<html><head></head><body>');

	expect($guard->rewriteBuffer("<form method='post'></form></body></html>"))->toContain("name='__csrf_magic'");
});

test('a POST form is matched regardless of case and quoting', function (string $form) {
	$out = csrf_test_rewrite_guard()->rewriteBuffer('<html><head></head><body>' . $form . '</form></body></html>');

	expect($out)->toContain("name='__csrf_magic'");
})->with([
	'single quotes' => ["<form method='post'>"],
	'double quotes' => ['<form method="POST">'],
	'spaced equals' => ["<FORM id='x' method = 'Post' action='a.php'>"],
]);

test('script values are escaped for their context', function () {
	$guard = csrf_test_rewrite_guard();
	$guard->setScriptUrl('/cacti/include/js/csrf.js?a=1&b="2"');
	$guard->setNonce('n"1');

	$out = $guard->rewriteBuffer('<html><head></head><body></body></html>');

	expect($out)->toContain('src="/cacti/include/js/csrf.js?a=1&amp;b=&quot;2&quot;"')
		->and($out)->toContain('nonce="n&quot;1"');
});

test('two POST forms in one response carry different valid tokens', function () {
	$guard = csrf_test_rewrite_guard();
	$out   = $guard->rewriteBuffer("<html><head></head><body><form method='post'></form><form method='post'></form></body></html>");

	preg_match_all('#name=\'__csrf_magic\' value="([^"]+)"#', $out, $fields);

	expect($fields[1])->toHaveCount(2)
		->and($fields[1][0])->not->toBe($fields[1][1])
		->and($guard->validate($fields[1][0]))->toBeTrue()
		->and($guard->validate($fields[1][1]))->toBeTrue();
});

test('the injected head and end scripts have exactly the expected shape', function () {
	$guard = csrf_test_rewrite_guard();
	$guard->setNonce('n1');

	$out = $guard->rewriteBuffer('<html><HEAD></HEAD><BODY></BODY></html>');

	expect($out)->toMatch('#^<html><HEAD><script type="text/javascript" nonce="n1">var csrfMagicToken = "ct1\.[A-Za-z0-9_-]{107}";var csrfMagicName = "__csrf_magic";</script><script src="/cacti/include/js/csrf.js" type="text/javascript" nonce="n1"></script></head><BODY><script type="text/javascript" nonce="n1">CsrfMagic.end\(\);</script></body></html>$#D');
});

test('a chunk without a closing body gets the end hook appended once', function () {
	$out = csrf_test_rewrite_guard()->rewriteBuffer('<html><main>content</main>');

	expect($out)->toBe('<html><main>content</main><script type="text/javascript">CsrfMagic.end();</script>');
});

test('a regular expression failure leaves the forms of a chunk unchanged', function () {
	$jit   = ini_get('pcre.jit');
	$limit = ini_get('pcre.backtrack_limit');

	ini_set('pcre.jit', '0');
	ini_set('pcre.backtrack_limit', '1');

	try {
		$out = csrf_test_rewrite_guard()->rewriteBuffer("<html><head></head><body><form method='post'></form></body></html>");
	} finally {
		ini_set('pcre.jit', (string) $jit);
		ini_set('pcre.backtrack_limit', (string) $limit);
	}

	expect($out)->toContain("<form method='post'></form>")
		->and($out)->not->toContain("name='__csrf_magic'")
		->and($out)->toContain('CsrfMagic.end();');
});
