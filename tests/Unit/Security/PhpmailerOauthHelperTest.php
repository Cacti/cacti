<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The bundled mailer ships a command-line helper for fetching OAuth tokens.
 * Cacti never calls it, and a script of that kind has no place in the web tree.
 */
test('the mailer OAuth token helper is not shipped in the web tree', function () {
	$root = dirname(__DIR__, 3) . '/include/vendor/phpmailer';

	expect(is_dir($root))->toBeTrue()
		->and(file_exists($root . '/get_oauth_token.php'))->toBeFalse()
		->and(is_file($root . '/src/PHPMailer.php'))->toBeTrue();
});
