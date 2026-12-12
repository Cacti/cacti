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

/**
 * Translated and configured text printed inside a quoted JavaScript string
 * ends that string at the first apostrophe. Several shipped catalogues use
 * apostrophes in these messages, which turned the surrounding inline script
 * into a syntax error. Each site now emits a JSON literal through
 * cacti_js_encode().
 *
 * @group regression
 */

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once CACTI_PATH_INCLUDE . '/global.php';

/**
 * Returns the PHP expression printed at the inline script site that follows
 * the given JavaScript prefix.
 *
 * @param string $path   Repository-relative file name
 * @param string $prefix JavaScript text that precedes the printed value
 *
 * @return \PhpParser\Node\Expr The printed expression
 */
function inline_script_printed_expression(string $path, string $prefix) : \PhpParser\Node\Expr {
	$source  = file_get_contents(CACTI_PATH_BASE . '/' . $path);
	$pattern = '/' . preg_quote($prefix, '/') . '\s*<\?php\s+print\s+(.*?);?\s*\?>/s';

	expect(preg_match_all($pattern, $source, $matches))->toBe(1);

	$parser     = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion();
	$statements = $parser->parse('<?php print ' . trim($matches[1][0]) . ';');

	return $statements[0]->expr->expr;
}

test('translated text inside inline scripts goes through the script encoder', function (string $path, string $prefix, string $helper) {
	$expression = inline_script_printed_expression($path, $prefix);

	expect($expression)->toBeInstanceOf(\PhpParser\Node\Expr\FuncCall::class);
	expect($expression->name->toString())->toBe('cacti_js_encode');

	// Replace every literal msgid with catalogue text that contains the
	// characters that used to end the string, then run the production
	// expression with the real translation helpers and encoder.
	$finder = new \PhpParser\NodeFinder();
	$calls  = $finder->find($expression, function (\PhpParser\Node $node) : bool {
		return $node instanceof \PhpParser\Node\Expr\FuncCall
			&& in_array($node->name->toString(), ['__', '__esc'], true);
	});

	expect($calls)->not->toBeEmpty();

	// Keep the helper each site used before: raw text for consumers that set
	// it as text, HTML-escaped text for consumers that set it as markup.
	foreach ($calls as $call) {
		expect($call->name->toString())->toBe($helper);
	}

	foreach ($calls as $call) {
		$call->args[0]->value = new \PhpParser\Node\Expr\Variable('catalogMessage');
	}

	$catalogMessage = "l'archive \\ \"x\" </script>\nnext\u{2028}";
	$current_user   = ['tfa_enabled' => ''];
	$printer        = new \PhpParser\PrettyPrinter\Standard();
	$encoded        = eval('return ' . $printer->prettyPrintExpr($expression) . ';');

	expect($encoded)->not->toContain("'")
		->and($encoded)->not->toContain('<')
		->and($encoded)->not->toContain("\n")
		->and($encoded)->not->toContain("\u{2028}");

	$decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
	expect($decoded)->toBe($helper === '__esc' ? __esc($catalogMessage) : $catalogMessage);
})->with([
	'graph template multiselect label' => ['lib/html.php', 'var allSelectedText =', '__'],
	'multiselect check-all label'      => ['lib/html.php', 'var allText =', '__esc'],
	'2FA state text'                   => ['auth_profile.php', 'var tfa_text =', '__'],
	'2FA enabling text'                => ['auth_profile.php', 'var tfa_enabling =', '__'],
	'2FA disabled text'                => ['auth_profile.php', 'set2FAText(', '__'],
	'profile reset link'               => ['auth_profile.php', ".attr('data-id', id).text(", '__'],
	'color item delete dialog'         => ['color_templates.php', "\$('#cdialog').dialog({\n\t\t\t\t\t\ttitle:", '__'],
	'package diff dialog'              => ['package_import.php', "\$('#dialog').dialog({\n\t\t\t\t\tautoOpen: true,\n\t\t\t\t\ttitle:", '__'],
]);

test('prebuilt markup and settings printed into inline scripts use the encoder', function (string $path, string $prefix, string $argument) {
	$expression = inline_script_printed_expression($path, $prefix);
	$printer    = new \PhpParser\PrettyPrinter\Standard();

	expect($expression)->toBeInstanceOf(\PhpParser\Node\Expr\FuncCall::class);
	expect($expression->name->toString())->toBe('cacti_js_encode');
	expect($printer->prettyPrintExpr($expression->args[0]->value))->toBe($argument);
})->with([
	'plugin archive form'      => ['plugins.php', 'var dialogForm     =', '$archive_form'],
	'poller test row'          => ['pollers.php', "\$('#row_spacertest').after(", '$row_html'],
	'SNMP auth protocol'       => ['lib/html.php', 'var defaultSNMPAuthProtocol =', "(string) read_config_option('snmp_auth_protocol')"],
	'SNMP privacy protocol'    => ['lib/html.php', 'var defaultSNMPPrivProtocol =', "(string) read_config_option('snmp_priv_protocol')"],
	'SNMP security level'      => ['lib/html.php', 'var defaultSNMPSecurityLevel =', "(string) read_config_option('snmp_security_level')"],
	'OAuth2 redirect address'  => ['settings.php', 'window.open(', "(string) read_config_option('settings_oauth2_redirect_uri')"],
	'profile theme'            => ['auth_profile.php', 'var currentTheme =', '(string) get_selected_theme()'],
	'profile language'         => ['auth_profile.php', 'var currentLang =', "(string) read_config_option('user_language')"],
	'profile auth method'      => ['auth_profile.php', 'var authMethod =', "(string) read_config_option('auth_method')"],
]);

test('the OAuth2 redirect window cannot reach its opener', function () {
	$source = file_get_contents(CACTI_PATH_BASE . '/settings.php');

	expect(preg_match("/window\\.open\\(<\\?php print cacti_js_encode\\(\\(string\\) read_config_option\\('settings_oauth2_redirect_uri'\\)\\); \\?>, '_blank', 'noopener'\\);/", $source))->toBe(1);
});

test('numeric settings are printed as integers', function (string $path, string $prefix) {
	$expression = inline_script_printed_expression($path, $prefix);

	expect($expression)->toBeInstanceOf(\PhpParser\Node\Expr\Cast\Int_::class);
})->with([
	'minimum password length' => ['lib/html.php', 'var passwordMinChars ='],
	'profile font method'     => ['auth_profile.php', 'var themeFonts ='],
]);

test('the encoder keeps markup with apostrophes inert inside a script', function () {
	$markup  = "<label for='archive_note'>Note d'archive</label>";
	$encoded = cacti_js_encode($markup);

	expect($encoded)->not->toContain("'")
		->and($encoded)->not->toContain('<')
		->and(json_decode($encoded, true, 512, JSON_THROW_ON_ERROR))->toBe($markup);
});
